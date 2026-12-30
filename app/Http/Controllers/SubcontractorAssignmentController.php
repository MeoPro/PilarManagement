<?php

namespace App\Http\Controllers;

use App\Models\FactoryPerformanceSetting;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Subcontractor;
use App\Models\SubcontractorAssignment;
use App\Services\FactoryLaborBudget;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SubcontractorAssignmentController extends Controller
{
    public function store(
        Request $request,
        OrderItem $orderItem,
        FactoryLaborBudget $laborBudget,
    ): RedirectResponse {
        abort_unless($request->user()->isFactoryWorkflow(), 403);

        $this->normalizeAllocationPrices($request);
        $this->normalizeUnitPrices($request);
        $unitPrice = $request->input('unit_price');
        if (is_string($unitPrice)) {
            $request->merge([
                'unit_price' => str_replace([',', ' '], ['', ''], $unitPrice),
            ]);
        }
        $validated = $request->validate([
            'subcontractor_id' => ['required', 'integer', 'exists:subcontractors,id'],
            'quantity' => ['nullable', 'integer', 'min:1'],
            'unit_price' => ['nullable', 'numeric', 'min:0', 'max:9999999999999.99'],
            'target_deadline' => ['nullable', 'date'],
            'allocations' => ['required_without:quantity', 'array', 'min:1'],
            'allocations.*.quantity' => ['required_with:allocations', 'integer', 'min:1'],
            'allocations.*.unit_price' => ['required_with:allocations', 'numeric', 'min:0', 'max:9999999999999.99'],
        ]);

        DB::transaction(function () use ($request, $orderItem, $validated, $laborBudget): void {
            $order = Order::query()->lockForUpdate()->findOrFail($orderItem->order_id);
            $item = OrderItem::query()->lockForUpdate()->findOrFail($orderItem->id);

            if ($order->status === 'Cancel') {
                throw ValidationException::withMessages([
                    'subcontractor_id' => 'Order yang dibatalkan tidak dapat dialokasikan ke subcon.',
                ]);
            }

            if ($item->pieceworkAssignments()->whereNull('cancelled_at')->exists()) {
                throw ValidationException::withMessages([
                    'subcontractor_id' => 'Produk ini sudah ditugaskan ke karyawan borongan. Pilih subcon untuk produk lain secara terpisah.',
                ]);
            }

            if (! in_array($item->factory_status, ['Siap Produksi', 'Produksi'], true)) {
                throw ValidationException::withMessages([
                    'subcontractor_id' => 'Produk hanya dapat dialokasikan setelah berstatus Siap Produksi.',
                ]);
            }

            if ($item->source === 'Stock' && (int) $item->quality_damaged_quantity === 0) {
                throw ValidationException::withMessages([
                    'subcontractor_id' => 'Produk Stock hanya dapat dialokasikan setelah masuk ke pekerjaan PF.',
                ]);
            }

            if ($item->source === 'Stock'
                && (blank($item->factory_drawing_image)
                    || ! in_array($item->factory_status, ['Siap Produksi', 'Produksi'], true)
                    || (int) $item->quality_unchecked_quantity > 0
                    || (int) $item->service_quantity > 0
                    || (int) $item->packed_quantity > 0
                    || (int) $item->factory_shipped_quantity > 0)) {
                throw ValidationException::withMessages([
                    'subcontractor_id' => 'Selesaikan pemeriksaan PB dan pastikan gambar kerja serta status Produksi PF tersedia sebelum alokasi.',
                ]);
            }

            $this->validateSubcontractorProductRequirements($item);

            $subcontractor = Subcontractor::query()->lockForUpdate()->findOrFail($validated['subcontractor_id']);
            if (! $subcontractor->is_active) {
                throw ValidationException::withMessages([
                    'subcontractor_id' => 'Subcon nonaktif tidak dapat menerima pekerjaan baru.',
                ]);
            }

            if (in_array($item->factory_status, ['Distribusi', 'Ready', 'Finishing', 'Packing'], true)) {
                throw ValidationException::withMessages([
                    'quantity' => 'Produk yang sudah selesai di Factory tidak dapat dialokasikan lagi.',
                ]);
            }

            $availableQuantity = $item->factory_qty_remaining;
            $allocations = filled($request->input('allocations'))
                ? $validated['allocations']
                : [[
                    'quantity' => (int) $validated['quantity'],
                    'unit_price' => $validated['unit_price'] ?? null,
                ]];
            $allocatedQuantity = collect($allocations)->sum(fn (array $allocation): int => (int) $allocation['quantity']);
            if ($allocatedQuantity > $availableQuantity) {
                throw ValidationException::withMessages([
                    'quantity' => "Jumlah melebihi sisa pekerjaan Factory ({$availableQuantity}).",
                ]);
            }

            if (collect($allocations)->contains(fn (array $allocation): bool => $allocation['unit_price'] === null)) {
                throw ValidationException::withMessages([
                    'unit_price' => 'Harga per unit Subcon wajib diisi sebelum produk dialokasikan.',
                ]);
            }

            $requestedCapacity = collect($allocations)->sum(
                fn (array $allocation): float => (int) $allocation['quantity'] * (float) $allocation['unit_price'],
            );
            $this->validateSubcontractorCapacity($subcontractor, $requestedCapacity);
            $laborBudget->ensureCanCommit(
                $item,
                $requestedCapacity,
                'allocations',
            );

            $previousStatus = $item->status;
            foreach ($allocations as $allocation) {
                $assignment = $item->subcontractorAssignments()->create([
                    'subcontractor_id' => $subcontractor->id,
                    'created_by_id' => $request->user()->id,
                    'assigned_quantity' => (int) $allocation['quantity'],
                    'unit_price' => $allocation['unit_price'] ?? null,
                    'target_deadline' => $validated['target_deadline'] ?? $order->deadline,
                    'qty_completed' => 0,
                    'status' => 'Produksi',
                    'is_rework' => (int) $item->quality_damaged_quantity > 0,
                ]);
                $order->events()->create([
                    'order_item_id' => $item->id,
                    'type' => 'item_subcontractor_assigned',
                    'title' => 'Jumlah produk dialokasikan ke subcon',
                    'description' => "{$order->order_id} - {$item->product}: {$assignment->assigned_quantity} unit"
                        .($assignment->unit_price !== null ? ' @ Rp '.number_format((float) $assignment->unit_price, 0, ',', '.') : '')
                        ." ke {$subcontractor->name}",
                    'occurred_at' => now(),
                ]);
            }
            $item->update(['factory_status' => 'Produksi']);
            $item->synchronizeStatusFromWorkAllocations();
            $item->refresh();
            $order->update(['last_edit' => now()]);

            if ($previousStatus !== $item->status) {
                $this->recordItemStatusEvent($order, $item, $previousStatus, $item->status);
            }

            $order->synchronizeProductionStatusFromItems();
        });

        return back()->with('success', 'Jumlah produk berhasil dialokasikan ke subcon.');
    }

    public function storeOrder(
        Request $request,
        Order $order,
        FactoryLaborBudget $laborBudget,
    ): RedirectResponse {
        abort_unless(
            $request->user()->isFactoryWorkflow()
                && $request->user()->canAccessMenu('subcontractors'),
            403,
        );

        $this->normalizeUnitPrices($request);
        $validated = $request->validate([
            'subcontractor_id' => ['required', 'integer', 'exists:subcontractors,id'],
            'unit_prices' => ['nullable', 'array'],
            'unit_prices.*' => ['required', 'numeric', 'min:0', 'max:9999999999999.99'],
            'target_deadline' => ['nullable', 'date'],
        ]);

        DB::transaction(function () use ($request, $order, $validated, $laborBudget): void {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($lockedOrder->status === 'Cancel') {
                throw ValidationException::withMessages([
                    'subcontractor_id' => 'Order yang dibatalkan tidak dapat dialokasikan ke subcon.',
                ]);
            }

            $subcontractor = Subcontractor::query()->lockForUpdate()->findOrFail($validated['subcontractor_id']);
            if (! $subcontractor->is_active) {
                throw ValidationException::withMessages([
                    'subcontractor_id' => 'Subcon nonaktif tidak dapat menerima pekerjaan baru.',
                ]);
            }

            $items = $lockedOrder->items()
                ->withSum(['services as pending_service_quantity' => fn ($query) => $query->where('status', 'Service')], 'quantity')
                ->with('catalogProduct:id,factory_mockup,factory_sale_price')
                ->lockForUpdate()
                ->get();

            $hasEmployeePieceworkAssignments = OrderItem::query()
                ->whereIn('id', $items->modelKeys())
                ->whereHas('pieceworkAssignments', fn ($query) => $query->whereNull('cancelled_at'))
                ->exists();
            if ($hasEmployeePieceworkAssignments) {
                throw ValidationException::withMessages([
                    'subcontractor_id' => 'Salah satu produk SPK sudah ditugaskan ke karyawan borongan. Pilih subcon satu per satu melalui daftar Produk Order.',
                ]);
            }

            /** @var list<array{item: OrderItem, quantity: int, unit_price: float, is_rework: bool}> $pendingAssignments */
            $pendingAssignments = [];
            $requestedCapacity = 0.0;
            $unitPrices = $validated['unit_prices'] ?? [];
            foreach ($items as $item) {
                $availableQuantity = $item->factory_qty_remaining;
                if ($availableQuantity === 0) {
                    continue;
                }

                if (! in_array($item->factory_status, ['Siap Produksi', 'Produksi'], true)) {
                    throw ValidationException::withMessages([
                        'subcontractor_id' => "Produk {$item->product} belum berstatus Siap Produksi atau Produksi sehingga sisa SPK tidak dapat dialokasikan penuh.",
                    ]);
                }

                if ($item->source === 'Stock'
                    && ((int) $item->quality_damaged_quantity === 0
                        || blank($item->factory_drawing_image)
                        || (int) $item->quality_unchecked_quantity > 0
                        || (int) $item->service_quantity > 0
                        || (int) $item->packed_quantity > 0
                        || (int) $item->factory_shipped_quantity > 0)) {
                    throw ValidationException::withMessages([
                        'subcontractor_id' => "Selesaikan pemeriksaan PB untuk produk {$item->product} dan pastikan gambar kerja tersedia sebelum seluruh sisa SPK dialokasikan.",
                    ]);
                }

                $this->validateSubcontractorProductRequirements($item);
                if (! array_key_exists($item->id, $unitPrices)) {
                    throw ValidationException::withMessages([
                        'unit_prices' => "Masukkan harga per unit Subcon untuk produk {$item->product}.",
                    ]);
                }
                $unitPrice = (float) $unitPrices[$item->id];
                $laborBudget->ensureCanCommit(
                    $item,
                    $availableQuantity * $unitPrice,
                    "unit_prices.{$item->id}",
                );

                $pendingAssignments[] = [
                    'item' => $item,
                    'quantity' => $availableQuantity,
                    'unit_price' => $unitPrice,
                    'is_rework' => (int) $item->quality_damaged_quantity > 0,
                ];
                $requestedCapacity += $availableQuantity * $unitPrice;
            }

            if ($pendingAssignments === []) {
                throw ValidationException::withMessages([
                    'subcontractor_id' => 'Tidak ada sisa produk Factory yang dapat dialokasikan ke subcon.',
                ]);
            }

            $this->validateSubcontractorCapacity($subcontractor, $requestedCapacity);

            foreach ($pendingAssignments as $pendingAssignment) {
                $item = $pendingAssignment['item'];
                $assignment = $item->subcontractorAssignments()->create([
                    'subcontractor_id' => $subcontractor->id,
                    'created_by_id' => $request->user()->id,
                    'assigned_quantity' => $pendingAssignment['quantity'],
                    'unit_price' => $pendingAssignment['unit_price'],
                    'target_deadline' => $validated['target_deadline'] ?? $lockedOrder->deadline,
                    'qty_completed' => 0,
                    'status' => 'Produksi',
                    'is_rework' => $pendingAssignment['is_rework'],
                ]);
                $item->update(['factory_status' => 'Produksi']);
                $item->synchronizeStatusFromWorkAllocations();
                $lockedOrder->events()->create([
                    'order_item_id' => $item->id,
                    'type' => 'item_subcontractor_assigned',
                    'title' => 'Jumlah produk dialokasikan ke subcon',
                    'description' => "{$lockedOrder->order_id} - {$item->product}: {$assignment->assigned_quantity} unit"
                        .' @ Rp '.number_format((float) $assignment->unit_price, 0, ',', '.')
                        ." ke {$subcontractor->name}",
                    'occurred_at' => now(),
                ]);
            }

            $lockedOrder->update(['last_edit' => now()]);
            $lockedOrder->synchronizeProductionStatusFromItems();
        });

        return back()->with('success', 'Seluruh sisa SPK berhasil dialokasikan ke satu subcon.');
    }

    public function update(Request $request, SubcontractorAssignment $subcontractorAssignment): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->isFactoryWorkflow(), 403);

        $validated = $request->validate([
            'qty_completed' => ['required', 'integer', 'min:0'],
            'status' => ['required', Rule::in(['Produksi', 'Proses Kirim', 'Distribusi'])],
            'comment' => ['nullable', 'string', 'max:2000'],
            'target_deadline' => ['nullable', 'date'],
        ]);

        DB::transaction(function () use ($subcontractorAssignment, $validated, $user): void {
            $orderId = OrderItem::query()
                ->whereKey($subcontractorAssignment->order_item_id)
                ->value('order_id');
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);
            $item = OrderItem::query()->lockForUpdate()->findOrFail($subcontractorAssignment->order_item_id);
            $assignment = SubcontractorAssignment::query()
                ->lockForUpdate()
                ->findOrFail($subcontractorAssignment->id);

            if ($assignment->cancelled_at !== null) {
                throw ValidationException::withMessages([
                    'status' => 'Alokasi yang sudah dibatalkan tidak dapat diubah.',
                ]);
            }

            if ($order->status === 'Cancel') {
                throw ValidationException::withMessages([
                    'status' => 'Order yang dibatalkan tidak dapat diubah.',
                ]);
            }

            $completed = (int) $validated['qty_completed'];
            if ($completed > (int) $assignment->assigned_quantity) {
                throw ValidationException::withMessages([
                    'qty_completed' => 'Progres tidak boleh melebihi jumlah yang dialokasikan.',
                ]);
            }

            $previousOverallStatus = $item->status;
            $previousStatus = $assignment->status;
            $previousCompleted = (int) $assignment->qty_completed;
            $previousDeadline = $assignment->target_deadline?->toDateString();
            $targetDeadline = array_key_exists('target_deadline', $validated)
                ? $validated['target_deadline']
                : $previousDeadline;
            $nextStatus = $validated['status'];
            $reworkComment = trim((string) ($validated['comment'] ?? ''));
            $isReturningToProduction = $previousStatus === 'Distribusi' && $nextStatus === 'Produksi';

            if ($isReturningToProduction) {
                if ($reworkComment === '') {
                    throw ValidationException::withMessages([
                        'comment' => 'Komentar wajib diisi saat produk dikembalikan ke Produksi.',
                    ]);
                }

                $completed = 0;
                if ($assignment->is_rework) {
                    $item->increment('quality_damaged_quantity', (int) $assignment->assigned_quantity);
                    $item->decrement('qty_completed', (int) $assignment->assigned_quantity);
                }
            }

            if (! $isReturningToProduction) {
                if ($nextStatus === 'Produksi' && $completed === (int) $assignment->assigned_quantity) {
                    $nextStatus = 'Proses Kirim';
                } elseif (
                    $nextStatus === 'Proses Kirim'
                    && $completed < (int) $assignment->assigned_quantity
                    && $previousStatus === 'Proses Kirim'
                ) {
                    $nextStatus = 'Produksi';
                }

                if (
                    in_array($nextStatus, ['Proses Kirim', 'Distribusi'], true)
                    && $completed < (int) $assignment->assigned_quantity
                ) {
                    throw ValidationException::withMessages([
                        'qty_completed' => 'Selesaikan semua jumlah alokasi sebelum melanjutkan ke proses kirim.',
                    ]);
                }

                if (
                    $assignment->is_rework
                    && $nextStatus === 'Distribusi'
                    && $previousStatus !== 'Distribusi'
                ) {
                    if ((int) $item->quality_damaged_quantity < (int) $assignment->assigned_quantity) {
                        throw ValidationException::withMessages([
                            'qty_completed' => 'Jumlah yang dikirim melebihi produk rusak yang tersedia untuk produksi ulang.',
                        ]);
                    }

                    $item->decrement('quality_damaged_quantity', (int) $assignment->assigned_quantity);
                    $item->increment('qty_completed', (int) $assignment->assigned_quantity);
                }

                if (
                    $nextStatus === 'Distribusi'
                    && $nextStatus !== $previousStatus
                    && $previousStatus !== 'Proses Kirim'
                ) {
                    throw ValidationException::withMessages([
                        'status' => 'Ubah status ke Proses Kirim sebelum melanjutkan ke Distribusi.',
                    ]);
                }
            }

            if (
                $previousStatus === $nextStatus
                && $previousCompleted === $completed
                && $previousDeadline === $targetDeadline
            ) {
                return;
            }

            $assignment->update([
                'qty_completed' => $completed,
                'status' => $nextStatus,
                'target_deadline' => $targetDeadline,
            ]);
            if ($order->is_stock_order) {
                $item->refresh()->addInternalStockOutput($user);
            }
            $item->synchronizeStatusFromWorkAllocations();
            $item->refresh();
            $order->update(['last_edit' => now()]);

            if ($previousStatus !== $nextStatus) {
                $order->events()->create([
                    'order_item_id' => $item->id,
                    'type' => 'item_subcontractor_status_changed',
                    'title' => 'Status pekerjaan subcon berubah',
                    'description' => "{$order->order_id} - {$item->product} ({$assignment->subcontractor->name}): {$previousStatus} -> {$nextStatus}",
                    'occurred_at' => now(),
                ]);
            }

            if ($previousCompleted !== $completed) {
                $order->events()->create([
                    'order_item_id' => $item->id,
                    'type' => 'item_subcontractor_progress_changed',
                    'title' => 'Progres subcon diperbarui',
                    'description' => "{$order->order_id} - {$item->product} ({$assignment->subcontractor->name}): {$previousCompleted} -> {$completed} dari {$assignment->assigned_quantity}",
                    'occurred_at' => now(),
                ]);
            }

            if ($previousDeadline !== $targetDeadline) {
                $order->events()->create([
                    'order_item_id' => $item->id,
                    'type' => 'item_subcontractor_deadline_changed',
                    'title' => 'Deadline pekerjaan subcon diperbarui',
                    'description' => "{$order->order_id} - {$item->product} ({$assignment->subcontractor->name}): "
                        .($previousDeadline ?? 'Tanpa deadline').' -> '.($targetDeadline ?? 'Tanpa deadline'),
                    'occurred_at' => now(),
                ]);
            }

            if ($isReturningToProduction) {
                $order->events()->create([
                    'order_item_id' => $item->id,
                    'type' => 'item_rework_requested',
                    'title' => 'Pekerjaan subcon dikembalikan ke Produksi',
                    'description' => $reworkComment,
                    'occurred_at' => now(),
                ]);
            }

            if ($previousOverallStatus !== $item->status) {
                $this->recordItemStatusEvent($order, $item, $previousOverallStatus, $item->status);
            }

            $order->synchronizeProductionStatusFromItems();
        });

        return back()->with('success', 'Progres pekerjaan subcon berhasil diperbarui.');
    }

    public function cancel(SubcontractorAssignment $subcontractorAssignment): RedirectResponse
    {
        abort_unless(request()->user()->isFactoryWorkflow(), 403);

        DB::transaction(function () use ($subcontractorAssignment): void {
            $orderId = OrderItem::query()
                ->whereKey($subcontractorAssignment->order_item_id)
                ->value('order_id');
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);
            $item = OrderItem::query()->lockForUpdate()->findOrFail($subcontractorAssignment->order_item_id);
            $assignment = SubcontractorAssignment::query()
                ->lockForUpdate()
                ->findOrFail($subcontractorAssignment->id);

            if ($assignment->cancelled_at !== null) {
                throw ValidationException::withMessages([
                    'assignment' => 'Alokasi ini sudah dibatalkan.',
                ]);
            }

            if ($order->status === 'Cancel') {
                throw ValidationException::withMessages([
                    'assignment' => 'Order yang dibatalkan tidak dapat mengubah alokasi.',
                ]);
            }

            if (
                $assignment->status !== 'Produksi'
                || $assignment->qty_completed >= $assignment->assigned_quantity
            ) {
                throw ValidationException::withMessages([
                    'assignment' => 'Sisa alokasi hanya dapat dikembalikan saat subcon masih dalam Produksi.',
                ]);
            }

            $previousOverallStatus = $item->status;
            $returnedQuantity = (int) $assignment->assigned_quantity - (int) $assignment->qty_completed;
            if ($assignment->qty_completed === 0) {
                $assignment->update(['cancelled_at' => now()]);
            } else {
                $assignment->update([
                    'assigned_quantity' => $assignment->qty_completed,
                    'status' => 'Proses Kirim',
                ]);
            }
            $item->synchronizeStatusFromWorkAllocations();
            $item->refresh();
            $order->update(['last_edit' => now()]);
            $order->events()->create([
                'order_item_id' => $item->id,
                'type' => 'item_subcontractor_quantity_returned',
                'title' => 'Sisa produk dikembalikan ke Factory',
                'description' => "{$order->order_id} - {$item->product}: {$returnedQuantity} unit dikembalikan dari {$assignment->subcontractor->name} ke Factory",
                'occurred_at' => now(),
            ]);

            if ($previousOverallStatus !== $item->status) {
                $this->recordItemStatusEvent($order, $item, $previousOverallStatus, $item->status);
            }

            $order->synchronizeProductionStatusFromItems();
        });

        return back()->with('success', 'Sisa jumlah berhasil dikembalikan ke antrean Factory.');
    }

    private function normalizeAllocationPrices(Request $request): void
    {
        $allocations = $request->input('allocations');
        if (! is_array($allocations)) {
            return;
        }

        foreach ($allocations as $index => $allocation) {
            if (! is_array($allocation) || ! is_string($allocation['unit_price'] ?? null)) {
                continue;
            }

            $allocations[$index]['unit_price'] = str_replace([',', ' '], ['', ''], $allocation['unit_price']);
        }

        $request->merge(['allocations' => $allocations]);
    }

    private function normalizeUnitPrices(Request $request): void
    {
        $unitPrices = $request->input('unit_prices');
        if (! is_array($unitPrices)) {
            return;
        }

        foreach ($unitPrices as $itemId => $unitPrice) {
            if (is_string($unitPrice)) {
                $unitPrices[$itemId] = str_replace([',', ' '], ['', ''], $unitPrice);
            }
        }

        $request->merge(['unit_prices' => $unitPrices]);
    }

    private function validateSubcontractorCapacity(Subcontractor $subcontractor, float $additionalCapacity): void
    {
        $capacityLimit = (int) $subcontractor->employee_count
            * (int) FactoryPerformanceSetting::current()->monthly_capacity_per_employee;
        $activeCapacity = (float) $subcontractor->assignments()
            ->whereNull('cancelled_at')
            ->whereColumn('assigned_quantity', '>', 'qty_completed')
            ->sum(DB::raw('(assigned_quantity - qty_completed) * COALESCE(unit_price, 0)'));

        if (round($activeCapacity + $additionalCapacity, 2) > $capacityLimit) {
            $availableCapacity = max(0, $capacityLimit - $activeCapacity);
            throw ValidationException::withMessages([
                'subcontractor_id' => 'Kapasitas produksi Subcon tidak mencukupi. Sisa kapasitas Rp '
                    .number_format($availableCapacity, 0, ',', '.').'.',
            ]);
        }
    }

    private function recordItemStatusEvent(Order $order, OrderItem $item, string $previousStatus, string $nextStatus): void
    {
        $order->events()->create([
            'order_item_id' => $item->id,
            'type' => 'item_status_changed',
            'title' => 'Status produk berubah',
            'description' => "{$order->order_id} - {$item->product}: {$previousStatus} -> {$nextStatus}",
            'occurred_at' => now(),
        ]);
    }

    private function validateSubcontractorProductRequirements(OrderItem $item): void
    {
        $hasFactoryPhoto = filled($item->factory_drawing_image)
            || filled($item->catalogProduct?->factory_mockup);

        if (! $hasFactoryPhoto) {
            throw ValidationException::withMessages([
                'subcontractor_id' => 'Unggah gambar kerja PF atau pastikan Mockup PF (gambar kedua) tersedia sebelum produk dialokasikan ke subcon.',
            ]);
        }

        $catalogSalePrice = $item->catalogProduct?->factory_sale_price;
        if ($item->source !== 'Stock' && $item->factory_sale_price === null && $catalogSalePrice !== null) {
            $item->update(['factory_sale_price' => $catalogSalePrice]);
        }

        if ($item->source !== 'Stock' && $item->factory_sale_price === null) {
            throw ValidationException::withMessages([
                'subcontractor_id' => 'Harga jual per unit ke PB wajib disimpan sebelum produk dialokasikan ke subcon.',
            ]);
        }
    }
}
