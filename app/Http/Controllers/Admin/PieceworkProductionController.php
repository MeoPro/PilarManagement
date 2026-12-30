<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PieceworkAssignment;
use App\Models\PieceworkItem;
use App\Models\User;
use App\Services\FactoryLaborBudget;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PieceworkProductionController extends Controller
{
    public function store(
        Request $request,
        Employee $employee,
        FactoryLaborBudget $laborBudget,
    ): RedirectResponse {
        if ($employee->business_unit === User::UNIT_FACTORY && $employee->employee_type === 'Borongan') {
            return $this->storeFactoryFinishing($request, $employee, $laborBudget);
        }

        if ($employee->business_unit === User::UNIT_BALI) {
            return $this->storeBaliProduction($request, $employee);
        }

        $user = $request->user();
        abort_unless($user->isFactoryWorkflow() && $user->canAccessMenu('attendance'), 403);
        abort_unless(
            $employee->business_unit === User::UNIT_FACTORY
                && $user->canAccessUnit($employee->business_unit)
                && (! $user->isOwner() || $employee->business_unit === $user->activeBusinessUnit()),
            404,
        );
        if ($employee->supportsWorkType('Tukang')) {
            throw ValidationException::withMessages([
                'piecework_items' => 'Tukang PF hanya dapat mencatat hasil melalui penyelesaian tugas aktif dan pemeriksaan QC.',
            ]);
        }

        $this->normalizePieceworkPrices($request);

        $validated = $request->validate([
            'piecework_items' => ['required', 'array', 'min:1'],
            'piecework_items.*' => ['required', 'array:order_id,order_item_id,assignment_id,product_name,quantity,quality_result,unit_price,target_deadline'],
            'piecework_items.*.order_id' => ['required', 'integer', 'exists:orders,id'],
            'piecework_items.*.order_item_id' => ['required', 'integer', 'exists:order_items,id'],
            'piecework_items.*.assignment_id' => ['nullable', 'integer', 'exists:piecework_assignments,id'],
            'piecework_items.*.product_name' => ['required', 'string', 'max:255'],
            'piecework_items.*.quantity' => ['required', 'integer', 'min:1'],
            'piecework_items.*.quality_result' => ['nullable', 'in:Bagus,Kurang'],
            'piecework_items.*.unit_price' => ['required', 'numeric', 'min:0', 'max:9999999999999.99'],
            'piecework_items.*.target_deadline' => ['required', 'date_format:Y-m-d'],
        ]);

        if ($employee->status !== 'Aktif' || ! $employee->supportsWorkType('Tukang')) {
            throw ValidationException::withMessages([
                'employee_id' => 'Pilih karyawan Pilar Factory aktif berjenis kerja Tukang.',
            ]);
        }

        DB::transaction(function () use ($employee, $validated, $request, $laborBudget): void {
            $pieceworkItems = collect($validated['piecework_items']);
            $orderIds = $pieceworkItems->pluck('order_id')->unique()->sort()->values();
            $orderItemIds = $pieceworkItems->pluck('order_item_id')->unique()->sort()->values();
            $assignmentIds = $pieceworkItems->pluck('assignment_id')->filter()->unique()->sort()->values();
            $ordersById = Order::query()
                ->whereKey($orderIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id', 'status'])
                ->keyBy('id');
            $orderItemsById = OrderItem::query()
                ->whereKey($orderItemIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $assignmentsById = PieceworkAssignment::query()
                ->whereKey($assignmentIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $producedByAssignment = PieceworkItem::query()
                ->whereIn('piecework_assignment_id', $assignmentIds)
                ->select('piecework_assignment_id')
                ->selectRaw('SUM(quantity) AS produced_quantity')
                ->groupBy('piecework_assignment_id')
                ->pluck('produced_quantity', 'piecework_assignment_id');
            $newQuantitiesByItem = $pieceworkItems
                ->groupBy('order_item_id')
                ->map(fn (Collection $items): int => $items->sum(fn (array $item): int => (int) $item['quantity']));
            $newQuantitiesByAssignment = $pieceworkItems
                ->filter(fn (array $item): bool => filled($item['assignment_id'] ?? null))
                ->groupBy('assignment_id')
                ->map(fn (Collection $items): int => $items->sum(fn (array $item): int => (int) $item['quantity']));
            $newReworkQuantitiesByItem = $pieceworkItems
                ->filter(function (array $item) use ($assignmentsById): bool {
                    $assignment = filled($item['assignment_id'] ?? null)
                        ? $assignmentsById->get((int) $item['assignment_id'])
                        : null;

                    return $assignment?->is_rework === true;
                })
                ->groupBy('order_item_id')
                ->map(fn (Collection $items): int => $items->sum(fn (array $item): int => (int) $item['quantity']));

            foreach ($pieceworkItems as $index => $item) {
                $order = $ordersById->get((int) $item['order_id']);
                $orderItem = $orderItemsById->get((int) $item['order_item_id']);
                $assignment = filled($item['assignment_id'] ?? null)
                    ? $assignmentsById->get((int) $item['assignment_id'])
                    : null;

                if (! $order || ! $orderItem || (int) $orderItem->order_id !== (int) $order->id) {
                    throw ValidationException::withMessages([
                        "piecework_items.{$index}.order_item_id" => 'Produk tidak sesuai dengan SPK yang dipilih.',
                    ]);
                }

                if ($orderItem->activeSubcontractorAssignments()->exists()) {
                    throw ValidationException::withMessages([
                        "piecework_items.{$index}.order_item_id" => 'Produk ini sudah dialokasikan ke Subcon dan tidak dapat dikerjakan oleh Tukang PF.',
                    ]);
                }

                $catalogProduct = $orderItem->catalogProduct;
                $factoryDrawing = filled($orderItem->factory_drawing_image)
                    ? $orderItem->factory_drawing_image
                    : $catalogProduct?->factory_mockup;
                $factorySalePrice = $orderItem->factory_sale_price ?? $catalogProduct?->factory_sale_price;
                $canRecordRegularProduction = in_array($orderItem->factory_status, ['Siap Produksi', 'Produksi'], true)
                    && $orderItem->factory_production_qty_remaining > 0;
                $canRecordServiceProduction = $orderItem->factory_status === 'Service'
                    && $orderItem->source !== 'Stock'
                    && (int) $orderItem->quality_damaged_quantity > 0;

                if ($order->status === 'Cancel'
                    || (! $canRecordRegularProduction && ! $canRecordServiceProduction)
                    || blank($factoryDrawing)
                    || $factorySalePrice === null) {
                    throw ValidationException::withMessages([
                        "piecework_items.{$index}.order_item_id" => 'Produk hanya dapat diproduksi setelah bukan berstatus New dan memiliki Gambar 2 PF serta harga PF.',
                    ]);
                }

                if (filled($item['assignment_id'] ?? null)
                    && (! $assignment
                        || (int) $assignment->employee_id !== (int) $employee->id
                        || $assignment->completed_at !== null
                        || $assignment->cancelled_at !== null
                        || (int) $assignment->order_item_id !== (int) $orderItem->id)) {
                    throw ValidationException::withMessages([
                        "piecework_items.{$index}.assignment_id" => 'Penugasan tidak berlaku untuk karyawan atau produk ini.',
                    ]);
                }

                if ($assignment?->is_rework && (int) $orderItem->quality_damaged_quantity === 0) {
                    throw ValidationException::withMessages([
                        "piecework_items.{$index}.assignment_id" => 'Penugasan Service tidak lagi memiliki produk rusak yang tersedia.',
                    ]);
                }

                if ($employee->employee_type === 'Tukang'
                    && $assignment === null
                    && $orderItem->pieceworkAssignments()
                        ->whereNull('completed_at')
                        ->whereNull('cancelled_at')
                        ->whereHas('employee', fn ($query) => $query
                            ->where('business_unit', User::UNIT_FACTORY)
                            ->where('employee_type', 'Tukang'))
                        ->exists()) {
                    throw ValidationException::withMessages([
                        "piecework_items.{$index}.order_item_id" => 'Produk ini sudah ditugaskan kepada Tukang. Pilih tugas yang sesuai untuk mencatat hasilnya.',
                    ]);
                }
            }

            foreach ($newQuantitiesByAssignment as $assignmentId => $newQuantity) {
                $assignment = $assignmentsById->get((int) $assignmentId);
                $alreadyProduced = (int) ($producedByAssignment->get($assignmentId) ?? 0);

                if ($alreadyProduced
                    + (int) $assignment->completed_quantity
                    + (int) $assignment->cancelled_quantity
                    + $newQuantity > $assignment->target_quantity) {
                    throw ValidationException::withMessages([
                        'piecework_items' => 'Jumlah melebihi target penugasan borongan untuk '.$assignment->product_name.'.',
                    ]);
                }
            }

            foreach ($newQuantitiesByItem as $orderItemId => $newQuantity) {
                $orderItem = $orderItemsById->get((int) $orderItemId);
                $reworkQuantity = (int) ($newReworkQuantitiesByItem->get((int) $orderItemId) ?? 0);
                $regularQuantity = (int) $newQuantity - $reworkQuantity;

                if ($reworkQuantity > (int) $orderItem->quality_damaged_quantity) {
                    throw ValidationException::withMessages([
                        'piecework_items' => "Jumlah produksi ulang melebihi produk rusak yang tersedia untuk {$orderItem->product}.",
                    ]);
                }

                if ($regularQuantity > $orderItem->factory_production_qty_remaining) {
                    throw ValidationException::withMessages([
                        'piecework_items' => "Jumlah produksi Tukang melebihi sisa produk Factory untuk {$orderItem->product}.",
                    ]);
                }
            }

            $directCostsByItem = $pieceworkItems
                ->filter(fn (array $item): bool => blank($item['assignment_id'] ?? null))
                ->groupBy('order_item_id')
                ->map(fn (Collection $items): float => $items->sum(
                    fn (array $item): float => (int) $item['quantity'] * (float) $item['unit_price'],
                ));
            foreach ($directCostsByItem as $orderItemId => $cost) {
                $laborBudget->ensureCanCommit(
                    $orderItemsById->get((int) $orderItemId),
                    $cost,
                    'piecework_items',
                );
            }

            foreach ($pieceworkItems as $item) {
                $orderItem = $orderItemsById->get((int) $item['order_item_id']);
                $assignment = filled($item['assignment_id'] ?? null)
                    ? $assignmentsById->get((int) $item['assignment_id'])
                    : null;
                $unitPrice = $assignment?->unit_price ?? $item['unit_price'];
                $quantity = (int) $item['quantity'];

                PieceworkItem::create([
                    'employee_id' => $employee->id,
                    'employee_attendance_id' => null,
                    'order_item_id' => $orderItem->id,
                    'work_stage' => 'production',
                    'piecework_assignment_id' => $assignment?->id,
                    'product_name' => $assignment?->product_name ?? $orderItem->product,
                    'quantity' => $quantity,
                    'quality_result' => $item['quality_result'] ?? 'Bagus',
                    'unit_price' => $unitPrice,
                    'line_total' => round($quantity * (float) $unitPrice, 2),
                    'target_deadline' => $assignment?->target_deadline ?? $item['target_deadline'],
                ]);
            }

            foreach ($newQuantitiesByItem as $orderItemId => $newQuantity) {
                $orderItem = $orderItemsById->get((int) $orderItemId);
                $reworkQuantity = (int) ($newReworkQuantitiesByItem->get((int) $orderItemId) ?? 0);
                if ($orderItem->factory_status === 'Siap Produksi') {
                    $orderItem->update(['factory_status' => 'Produksi']);
                }
                $orderItem->increment('qty_completed', $newQuantity);
                if ($reworkQuantity > 0) {
                    $orderItem->decrement('quality_damaged_quantity', $reworkQuantity);
                }
                $orderItem->refresh()->synchronizeWorkflowStatuses();
                $orderItem->refresh()->addInternalStockOutput($request->user());

                $ordersById->get((int) $orderItem->order_id)?->synchronizeProductionStatusFromItems();
            }
        });

        return redirect()
            ->route('admin.attendance.index', ['work_type' => 'Tukang'])
            ->with('success', 'Hasil produksi Tukang berhasil dicatat.');
    }

    private function storeFactoryFinishing(
        Request $request,
        Employee $employee,
        FactoryLaborBudget $laborBudget,
    ): RedirectResponse {
        $user = $request->user();
        abort_unless($user->isFactoryWorkflow() && $user->canAccessMenu('attendance'), 403);
        abort_unless($employee->status === 'Aktif', 404);
        $this->normalizePieceworkPrices($request);

        $validated = $request->validate([
            'piecework_items' => ['required', 'array', 'min:1'],
            'piecework_items.*' => ['required', 'array:assignment_id,order_id,order_item_id,product_name,quantity,quality_result,unit_price,target_deadline'],
            'piecework_items.*.assignment_id' => ['nullable', 'integer', 'exists:piecework_assignments,id'],
            'piecework_items.*.order_id' => ['required', 'integer', 'exists:orders,id'],
            'piecework_items.*.order_item_id' => ['required', 'integer', 'exists:order_items,id'],
            'piecework_items.*.product_name' => ['required', 'string', 'max:255'],
            'piecework_items.*.quantity' => ['required', 'integer', 'min:1'],
            'piecework_items.*.quality_result' => ['nullable', 'in:Bagus,Kurang'],
            'piecework_items.*.unit_price' => ['required', 'numeric', 'min:0', 'max:9999999999999.99'],
            'piecework_items.*.target_deadline' => ['required', 'date_format:Y-m-d'],
        ]);

        DB::transaction(function () use ($employee, $validated, $laborBudget): void {
            foreach ($validated['piecework_items'] as $index => $input) {
                $order = Order::query()->whereKey($input['order_id'])->lockForUpdate()->firstOrFail();
                $item = OrderItem::query()->whereKey($input['order_item_id'])->lockForUpdate()->firstOrFail();
                $quantity = (int) $input['quantity'];
                $assignment = filled($input['assignment_id'] ?? null)
                    ? PieceworkAssignment::query()->lockForUpdate()->find((int) $input['assignment_id'])
                    : null;

                if ($item->order_id !== $order->id || $order->status === 'Cancel') {
                    throw ValidationException::withMessages([
                        "piecework_items.{$index}.order_item_id" => 'Produk tidak sesuai dengan SPK aktif.',
                    ]);
                }

                if (filled($input['assignment_id'] ?? null)
                    && (! $assignment
                        || (int) $assignment->employee_id !== (int) $employee->id
                        || (int) $assignment->order_item_id !== (int) $item->id
                        || $assignment->is_rework
                        || $assignment->completed_at !== null
                        || $assignment->cancelled_at !== null)) {
                    throw ValidationException::withMessages([
                        "piecework_items.{$index}.assignment_id" => 'Penugasan Borongan tidak berlaku untuk karyawan atau produk ini.',
                    ]);
                }

                if ($assignment === null && $item->pieceworkAssignments()
                    ->whereNull('completed_at')
                    ->whereNull('cancelled_at')
                    ->whereHas('employee', fn ($query) => $query
                        ->where('business_unit', User::UNIT_FACTORY)
                        ->where('employee_type', 'Borongan'))
                    ->exists()) {
                    throw ValidationException::withMessages([
                        "piecework_items.{$index}.order_item_id" => 'Produk ini sudah ditugaskan kepada Borongan. Pilih tugas yang sesuai untuk mencatat hasilnya.',
                    ]);
                }

                $catalogProduct = $item->catalogProduct;
                $factoryDrawing = filled($item->factory_drawing_image)
                    ? $item->factory_drawing_image
                    : $catalogProduct?->factory_mockup;
                $factorySalePrice = $item->factory_sale_price ?? $catalogProduct?->factory_sale_price;

                if (in_array($item->factory_status, ['None', 'New'], true)
                    || blank($factoryDrawing)
                    || $factorySalePrice === null) {
                    throw ValidationException::withMessages([
                        "piecework_items.{$index}.order_item_id" => 'Produk finishing harus bukan berstatus New dan memiliki Gambar 2 PF serta harga PF.',
                    ]);
                }

                if ($item->activeSubcontractorAssignments()->exists()) {
                    throw ValidationException::withMessages([
                        "piecework_items.{$index}.order_item_id" => 'Produk yang sedang dikerjakan Subcon tidak dapat diambil untuk finishing Borongan PF.',
                    ]);
                }

                if ($quantity > $item->borongan_finishing_quantity_available) {
                    throw ValidationException::withMessages([
                        "piecework_items.{$index}.quantity" => "Jumlah melebihi hasil produksi yang siap finishing ({$item->borongan_finishing_quantity_available}).",
                    ]);
                }

                if ($assignment !== null) {
                    $alreadyProduced = (int) $assignment->pieceworkItems()->sum('quantity');
                    if ($alreadyProduced
                        + (int) $assignment->completed_quantity
                        + (int) $assignment->cancelled_quantity
                        + $quantity > (int) $assignment->target_quantity) {
                        throw ValidationException::withMessages([
                            "piecework_items.{$index}.quantity" => 'Jumlah melebihi target tugas Borongan yang tersisa.',
                        ]);
                    }
                }

                if ($assignment === null) {
                    $laborBudget->ensureCanCommit(
                        $item,
                        $quantity * (float) $input['unit_price'],
                        "piecework_items.{$index}.unit_price",
                    );
                }

                PieceworkItem::create([
                    'employee_id' => $employee->id,
                    'order_item_id' => $item->id,
                    'work_stage' => 'finishing',
                    'piecework_assignment_id' => $assignment?->id,
                    'product_name' => $assignment?->product_name ?? $item->product,
                    'quantity' => $quantity,
                    'quality_result' => $input['quality_result'] ?? 'Bagus',
                    'unit_price' => $assignment?->unit_price ?? $input['unit_price'],
                    'line_total' => round($quantity * (float) ($assignment?->unit_price ?? $input['unit_price']), 2),
                    'target_deadline' => $assignment?->target_deadline ?? $input['target_deadline'],
                ]);
                $item->increment('borongan_finished_quantity', $quantity);
                $item->refresh();
                if ($item->order?->is_stock_order) {
                    $item->factory_status = 'Finishing';
                    $item->status = 'Finishing';
                    $item->save();
                } else {
                    $item->synchronizeWorkflowStatuses();
                }
                $order->synchronizeProductionStatusFromItems();
            }
        });

        return redirect()->route('admin.attendance.index', ['work_type' => 'Borongan'])
            ->with('success', 'Hasil finishing Borongan berhasil dicatat.');
    }

    private function storeBaliProduction(Request $request, Employee $employee): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->canAccessMenu('attendance'), 403);
        abort_unless(
            $user->canAccessUnit(User::UNIT_BALI)
                && (! $user->isOwner() || $user->activeBusinessUnit() === User::UNIT_BALI),
            404,
        );
        $this->normalizePieceworkPrices($request);

        $validated = $request->validate([
            'piecework_items' => ['required', 'array', 'min:1'],
            'piecework_items.*' => ['required', 'array:assignment_id,product_name,quantity,quality_result,unit_price,target_deadline'],
            'piecework_items.*.assignment_id' => ['nullable', 'integer', 'exists:piecework_assignments,id'],
            'piecework_items.*.product_name' => ['required', 'string', 'max:255'],
            'piecework_items.*.quantity' => ['required', 'integer', 'min:1'],
            'piecework_items.*.quality_result' => ['nullable', 'in:Bagus,Kurang'],
            'piecework_items.*.unit_price' => ['required', 'numeric', 'min:0', 'max:9999999999999.99'],
            'piecework_items.*.target_deadline' => ['required', 'date_format:Y-m-d'],
        ]);

        if ($employee->status !== 'Aktif' || ! $employee->supportsWorkType('Borongan')) {
            throw ValidationException::withMessages([
                'employee_id' => 'Pilih karyawan Pilar Bali aktif berjenis kerja Borongan.',
            ]);
        }

        DB::transaction(function () use ($employee, $validated): void {
            $items = collect($validated['piecework_items']);
            $assignmentIds = $items->pluck('assignment_id')->filter()->unique()->sort()->values();
            $assignmentsById = PieceworkAssignment::query()
                ->whereKey($assignmentIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $newQuantitiesByAssignment = $items
                ->filter(fn (array $item): bool => filled($item['assignment_id'] ?? null))
                ->groupBy('assignment_id')
                ->map(fn (Collection $assignmentItems): int => $assignmentItems
                    ->sum(fn (array $item): int => (int) $item['quantity']));

            foreach ($items as $index => $item) {
                if (blank($item['assignment_id'] ?? null)) {
                    continue;
                }

                $assignment = $assignmentsById->get((int) $item['assignment_id']);
                if (! $assignment
                    || (int) $assignment->employee_id !== (int) $employee->id
                    || $assignment->completed_at !== null
                    || $assignment->cancelled_at !== null
                    || $assignment->order_item_id !== null) {
                    throw ValidationException::withMessages([
                        "piecework_items.{$index}.assignment_id" => 'Penugasan tidak berlaku untuk karyawan ini.',
                    ]);
                }
            }

            foreach ($newQuantitiesByAssignment as $assignmentId => $newQuantity) {
                $assignment = $assignmentsById->get((int) $assignmentId);
                $alreadyProduced = (int) $assignment->pieceworkItems()->sum('quantity');

                if ($alreadyProduced
                    + (int) $assignment->completed_quantity
                    + (int) $assignment->cancelled_quantity
                    + $newQuantity > $assignment->target_quantity) {
                    throw ValidationException::withMessages([
                        'piecework_items' => 'Jumlah melebihi target penugasan borongan untuk '.$assignment->product_name.'.',
                    ]);
                }
            }

            foreach ($items as $item) {
                $assignment = filled($item['assignment_id'] ?? null)
                    ? $assignmentsById->get((int) $item['assignment_id'])
                    : null;
                $unitPrice = $assignment?->unit_price ?? $item['unit_price'];
                $quantity = (int) $item['quantity'];

                PieceworkItem::create([
                    'employee_id' => $employee->id,
                    'piecework_assignment_id' => $assignment?->id,
                    'product_name' => $assignment?->product_name ?? $item['product_name'],
                    'quantity' => $quantity,
                    'quality_result' => $item['quality_result'] ?? 'Bagus',
                    'unit_price' => $unitPrice,
                    'line_total' => round($quantity * (float) $unitPrice, 2),
                    'target_deadline' => $assignment?->target_deadline ?? $item['target_deadline'],
                ]);
            }
        });

        return redirect()
            ->route('admin.attendance.index', ['work_type' => 'Borongan'])
            ->with('success', 'Hasil borongan Pilar Bali berhasil dicatat tanpa membuat absensi.');
    }

    public function updateStandalone(
        Request $request,
        Employee $employee,
        PieceworkItem $pieceworkItem,
    ): RedirectResponse {
        $user = $request->user();
        abort_unless($user->canAccessMenu('attendance'), 403);
        abort_unless(
            $employee->business_unit === User::UNIT_BALI
                && $user->canAccessUnit(User::UNIT_BALI)
                && (! $user->isOwner() || $user->activeBusinessUnit() === User::UNIT_BALI),
            404,
        );
        abort_unless(
            (int) $pieceworkItem->employee_id === (int) $employee->id
                && $pieceworkItem->employee_attendance_id === null
                && $pieceworkItem->order_item_id === null
                && $pieceworkItem->piecework_assignment_id === null,
            404,
        );

        $this->normalizeUnitPrice($request);
        $validated = $request->validate([
            'product_name' => ['required', 'string', 'max:255'],
            'quantity' => ['required', 'integer', 'min:1'],
            'unit_price' => ['required', 'numeric', 'min:0', 'max:9999999999999.99'],
            'target_deadline' => ['required', 'date_format:Y-m-d'],
        ]);
        $lineTotal = round((int) $validated['quantity'] * (float) $validated['unit_price'], 2);

        $pieceworkItem->update([
            'product_name' => $validated['product_name'],
            'quantity' => $validated['quantity'],
            'unit_price' => $validated['unit_price'],
            'line_total' => $lineTotal,
            'target_deadline' => $validated['target_deadline'],
        ]);

        return redirect()
            ->route('admin.employees.attendance-history', $employee)
            ->with('success', 'Barang Borongan berhasil diperbarui.');
    }

    private function normalizeUnitPrice(Request $request): void
    {
        $price = $request->input('unit_price');
        if (! is_string($price)) {
            return;
        }

        $price = trim($price);
        if (preg_match('/\A\d{1,3}(?:,\d{3})+(?:\.\d{1,2})?\z/', $price) === 1) {
            $request->merge(['unit_price' => str_replace(',', '', $price)]);
        }
    }

    private function normalizePieceworkPrices(Request $request): void
    {
        $items = $request->input('piecework_items');
        if (! is_array($items)) {
            return;
        }

        foreach ($items as $index => $item) {
            if (is_array($item) && is_string($item['unit_price'] ?? null)) {
                $price = trim($item['unit_price']);
                if (preg_match('/\A\d{1,3}(?:,\d{3})+(?:\.\d{1,2})?\z/', $price) === 1) {
                    $items[$index]['unit_price'] = str_replace(',', '', $price);
                }
            }
        }

        $request->merge(['piecework_items' => $items]);
    }
}
