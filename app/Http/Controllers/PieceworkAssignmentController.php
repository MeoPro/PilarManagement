<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\EmployeeDamageEvent;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PieceworkAssignment;
use App\Models\PieceworkItem;
use App\Models\User;
use App\Services\FactoryLaborBudget;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PieceworkAssignmentController extends Controller
{
    public function storeForEmployee(Request $request, Employee $employee): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->canAccessMenu('attendance'), 403);
        abort_unless($employee->business_unit === User::UNIT_BALI, 404);
        abort_unless($user->canAccessUnit($employee->business_unit), 404);
        $this->normalizeUnitPrice($request);

        $validated = $request->validate([
            'product_name' => ['required', 'string', 'max:255'],
            'target_quantity' => ['required', 'integer', 'min:1'],
            'unit_price' => ['required', 'numeric', 'min:0', 'max:9999999999999.99'],
            'target_deadline' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.now($user->timezone())->toDateString()],
        ]);

        if ($employee->status !== 'Aktif' || ! $employee->supportsWorkType('Borongan')) {
            throw ValidationException::withMessages([
                'employee_id' => 'Pilih karyawan aktif berjenis kerja Borongan.',
            ]);
        }

        PieceworkAssignment::create([
            'employee_id' => $employee->id,
            'assigned_by_id' => $user->id,
            'product_name' => $validated['product_name'],
            'target_quantity' => $validated['target_quantity'],
            'unit_price' => $validated['unit_price'],
            'target_deadline' => $validated['target_deadline'],
            'completed_at' => null,
            'completed_by_id' => null,
        ]);

        return redirect()
            ->route('admin.attendance.index', ['work_type' => 'Borongan'])
            ->with('success', 'Tugas borongan berhasil ditambahkan.');
    }

    public function store(
        Request $request,
        OrderItem $orderItem,
        FactoryLaborBudget $laborBudget,
    ): RedirectResponse {
        $user = $request->user();
        abort_unless(
            $user->isFactoryWorkflow()
                && $user->canAccessMenu('order_products')
                && $user->canAccessUnit(User::UNIT_FACTORY)
                && (! $user->isOwner() || $user->activeBusinessUnit() === User::UNIT_FACTORY),
            403,
        );
        $this->normalizeUnitPrice($request);

        $validated = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'work_type' => ['nullable', 'in:Tukang,Borongan'],
            'target_quantity' => ['required', 'integer', 'min:1'],
            'unit_price' => ['required', 'numeric', 'min:0', 'max:9999999999999.99'],
            'target_deadline' => [
                'required',
                'date_format:Y-m-d',
                'after_or_equal:'.now($user->timezone())->toDateString(),
            ],
        ]);
        $employeeType = $validated['work_type'] ?? 'Tukang';
        $employee = Employee::query()
            ->whereKey($validated['employee_id'])
            ->where('business_unit', User::UNIT_FACTORY)
            ->where('employee_type', $employeeType)
            ->where('status', 'Aktif')
            ->firstOrFail();

        DB::transaction(function () use ($orderItem, $employee, $user, $employeeType, $validated, $laborBudget): void {
            $initialItem = OrderItem::query()->findOrFail($orderItem->id);
            $order = Order::query()->lockForUpdate()->findOrFail($initialItem->order_id);
            $lockedItem = OrderItem::query()
                ->whereKey($orderItem->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->createFactoryPieceworkAssignment(
                $order,
                $lockedItem,
                $employee,
                $user,
                $employeeType,
                (int) $validated['target_quantity'],
                (float) $validated['unit_price'],
                $validated['target_deadline'],
                'target_quantity',
                $laborBudget,
            );
        });

        return back()->with('success', "Tugas berhasil ditugaskan kepada {$employeeType}.");
    }

    public function storeForOrder(Request $request, Order $order): RedirectResponse
    {
        abort(403, 'Penugasan borongan produk hanya dapat dibuat melalui absensi.');
    }

    private function createFactoryPieceworkAssignment(
        Order $order,
        OrderItem $orderItem,
        Employee $employee,
        User $user,
        string $employeeType,
        int $targetQuantity,
        float $unitPrice,
        string $targetDeadline,
        string $quantityErrorKey,
        FactoryLaborBudget $laborBudget,
    ): void {
        if ($order->status === 'Cancel') {
            throw ValidationException::withMessages([
                $quantityErrorKey => "Order yang dibatalkan tidak dapat ditugaskan kepada {$employeeType} PF.",
            ]);
        }

        if ($orderItem->activeSubcontractorAssignments()->exists()) {
            throw ValidationException::withMessages([
                $quantityErrorKey => "Produk ini sudah dialokasikan ke Subcon dan tidak dapat ditugaskan kepada {$employeeType} PF.",
            ]);
        }

        $catalogProduct = $orderItem->catalogProduct;
        $factoryDrawing = filled($orderItem->factory_drawing_image)
            ? $orderItem->factory_drawing_image
            : $catalogProduct?->factory_mockup;
        $factorySalePrice = $orderItem->factory_sale_price ?? $catalogProduct?->factory_sale_price;

        $eligibleWork = $employeeType === 'Tukang'
            ? $orderItem->allowsRegularProductionAssignment()
            : ! in_array($orderItem->factory_status, ['None', 'New'], true)
                && $orderItem->borongan_finishing_quantity_available > 0;

        if (! $eligibleWork || blank($factoryDrawing) || $factorySalePrice === null) {
            throw ValidationException::withMessages([
                $quantityErrorKey => $employeeType === 'Tukang'
                    ? 'Produk hanya dapat ditugaskan kepada Tukang sebelum produksi dimulai, setelah Gambar 2 PF dan harga PF tersedia.'
                    : 'Produk hanya dapat ditugaskan kepada Borongan setelah produksi tersedia untuk finishing serta memiliki Gambar 2 PF dan harga PF.',
            ]);
        }

        if ($employeeType === 'Tukang' &&
            $orderItem->source === 'Stock'
            && ((int) $orderItem->quality_unchecked_quantity > 0
                || (int) $orderItem->service_quantity > 0
                || (int) $orderItem->packed_quantity > 0
                || (int) $orderItem->factory_shipped_quantity > 0)
        ) {
            throw ValidationException::withMessages([
                $quantityErrorKey => 'Selesaikan pemeriksaan PB untuk seluruh Stock sebelum menugaskan produk kepada Tukang PF.',
            ]);
        }

        $openAssignments = PieceworkAssignment::query()
            ->where('order_item_id', $orderItem->id)
            ->whereNull('completed_at')
            ->whereNull('cancelled_at')
            ->where('is_rework', false)
            ->whereHas('employee', fn ($query) => $query->where('employee_type', $employeeType))
            ->withSum('pieceworkItems as produced_quantity', 'quantity')
            ->get(['id', 'target_quantity', 'completed_quantity', 'cancelled_quantity', 'is_rework']);
        $reservedQuantity = $openAssignments->sum(
            fn (PieceworkAssignment $assignment): int => max(
                (int) $assignment->target_quantity
                    - (int) ($assignment->produced_quantity ?? 0)
                    - (int) $assignment->completed_quantity
                    - (int) $assignment->cancelled_quantity,
                0,
            ),
        );
        $workQuantityAvailable = $employeeType === 'Tukang'
            ? $orderItem->factory_production_qty_remaining
            : $orderItem->borongan_finishing_quantity_available;
        $availableQuantity = max($workQuantityAvailable - $reservedQuantity, 0);

        if ($targetQuantity > $availableQuantity) {
            throw ValidationException::withMessages([
                $quantityErrorKey => "Jumlah penugasan melebihi jumlah pekerjaan yang tersedia ({$availableQuantity}).",
            ]);
        }

        $laborBudget->ensureCanCommit(
            $orderItem,
            $targetQuantity * $unitPrice,
            'unit_price',
        );

        PieceworkAssignment::create([
            'employee_id' => $employee->id,
            'order_item_id' => $orderItem->id,
            'assigned_by_id' => $user->id,
            'product_name' => $orderItem->product,
            'target_quantity' => $targetQuantity,
            'unit_price' => $unitPrice,
            'target_deadline' => $targetDeadline,
            'is_rework' => false,
            'completed_at' => null,
            'completed_by_id' => null,
        ]);
        if ($employeeType === 'Tukang' && $orderItem->factory_status !== 'Service') {
            $orderItem->update([
                'status' => 'Produksi',
                'factory_status' => 'Produksi',
            ]);
        }

        if ($orderItem->factory_status !== 'Service') {
            $orderItem->refresh()->synchronizeWorkflowStatuses();
        }

        $order->synchronizeProductionStatusFromItems();
    }

    public function update(
        Request $request,
        PieceworkAssignment $pieceworkAssignment,
    ): RedirectResponse {
        $user = $request->user();
        $employee = $pieceworkAssignment->employee;
        abort_unless($user->isFactoryWorkflow() && $user->canAccessMenu('order_products'), 403);
        abort_if($employee === null || $employee->business_unit !== User::UNIT_FACTORY, 404);
        throw ValidationException::withMessages([
            'assignment' => 'Data tugas tidak dapat diubah setelah diberikan. Batalkan sisa tugas dan buat tugas baru jika perlu.',
        ]);
    }

    public function updateRate(
        Request $request,
        PieceworkAssignment $pieceworkAssignment,
        FactoryLaborBudget $laborBudget,
    ): RedirectResponse {
        $user = $request->user();
        abort_unless($user->isFactoryWorkflow() && $user->canAccessMenu('order_products'), 403);
        abort_if(
            $pieceworkAssignment->order_item_id === null
                || $pieceworkAssignment->employee?->business_unit !== User::UNIT_FACTORY,
            404,
        );
        $this->normalizeUnitPrice($request);

        $validated = $request->validate([
            'unit_price' => ['nullable', 'numeric', 'min:0', 'max:9999999999999.99'],
        ]);

        DB::transaction(function () use ($pieceworkAssignment, $validated, $laborBudget): void {
            $initialItem = OrderItem::query()->findOrFail($pieceworkAssignment->order_item_id);
            Order::query()->lockForUpdate()->findOrFail($initialItem->order_id);
            $orderItem = OrderItem::query()
                ->lockForUpdate()
                ->findOrFail($initialItem->id);
            $lockedAssignment = PieceworkAssignment::query()
                ->lockForUpdate()
                ->findOrFail($pieceworkAssignment->id);
            $completedQuantity = (int) $lockedAssignment->completed_quantity;

            if ($completedQuantity < 1) {
                throw ValidationException::withMessages([
                    'unit_price' => 'Tidak ada jumlah selesai yang perlu dicatat ke penggajian.',
                ]);
            }

            $unitPrice = $lockedAssignment->unit_price;
            if ($unitPrice === null) {
                if (! filled($validated['unit_price'] ?? null)) {
                    throw ValidationException::withMessages([
                        'unit_price' => 'Harga borongan wajib diisi untuk penugasan lama yang belum memiliki harga.',
                    ]);
                }

                $unitPrice = (float) $validated['unit_price'];
            } elseif (filled($validated['unit_price'] ?? null)
                && (float) $validated['unit_price'] !== (float) $unitPrice) {
                throw ValidationException::withMessages([
                    'unit_price' => 'Harga tugas yang sudah diberikan tidak dapat diubah.',
                ]);
            }

            $laborBudget->ensureCanCommit(
                $orderItem,
                max((int) $lockedAssignment->target_quantity - (int) $lockedAssignment->cancelled_quantity, 0)
                    * (float) $unitPrice,
                'unit_price',
                $lockedAssignment->id,
            );

            if ($lockedAssignment->unit_price === null) {
                $lockedAssignment->update(['unit_price' => $unitPrice]);
            }
            $this->recordPieceworkPayment($lockedAssignment, $completedQuantity, 'Bagus');
            $lockedAssignment->update(['completed_quantity' => 0]);
        });

        return redirect()
            ->route('orders.show', $pieceworkAssignment->orderItem->order_id)
            ->with('success', 'Upah borongan berhasil dicatat ke penggajian.');
    }

    public function updateFromAttendance(
        Request $request,
        PieceworkAssignment $pieceworkAssignment,
    ): RedirectResponse {
        $this->ensureAttendanceAccess($request->user(), $pieceworkAssignment);

        throw ValidationException::withMessages([
            'assignment' => 'Data tugas tidak dapat diubah setelah diberikan. Batalkan sisa tugas dan buat tugas baru jika perlu.',
        ]);
    }

    public function cancelQuantity(Request $request, PieceworkAssignment $pieceworkAssignment): RedirectResponse
    {
        $user = $request->user();
        $employee = $this->ensureAttendanceAccess($user, $pieceworkAssignment);
        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:1'],
            'cancellation_reason' => ['required', 'in:kesalahan_input,tidak_hadir,pengerjaan_lama'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($pieceworkAssignment, $user, $validated, $employee): void {
            $lockedItem = null;
            $lockedOrder = null;
            if ($employee->business_unit === User::UNIT_FACTORY) {
                $initialItem = OrderItem::query()->findOrFail($pieceworkAssignment->order_item_id);
                $lockedOrder = Order::query()->lockForUpdate()->findOrFail($initialItem->order_id);
                $lockedItem = OrderItem::query()
                    ->whereKey($pieceworkAssignment->order_item_id)
                    ->lockForUpdate()
                    ->firstOrFail();
            }
            $lockedAssignment = PieceworkAssignment::query()
                ->lockForUpdate()
                ->findOrFail($pieceworkAssignment->id);

            if ($lockedAssignment->completed_at !== null || $lockedAssignment->cancelled_at !== null) {
                throw ValidationException::withMessages([
                    'quantity' => 'Tugas yang sudah ditutup tidak dapat dibatalkan.',
                ]);
            }

            $alreadyProduced = (int) $lockedAssignment->pieceworkItems()->sum('quantity');
            $completedQuantity = (int) $lockedAssignment->completed_quantity;
            $cancelledQuantity = (int) $lockedAssignment->cancelled_quantity;
            $remainingQuantity = max(
                (int) $lockedAssignment->target_quantity
                    - $alreadyProduced
                    - $completedQuantity
                    - $cancelledQuantity,
                0,
            );
            $quantityToCancel = (int) $validated['quantity'];

            if ($quantityToCancel > $remainingQuantity) {
                throw ValidationException::withMessages([
                    'quantity' => "Jumlah yang dibatalkan melebihi sisa target ({$remainingQuantity}).",
                ]);
            }

            $newCancelledQuantity = $cancelledQuantity + $quantityToCancel;
            $newIssueCancelledQuantity = (int) $lockedAssignment->cancelled_quantity_with_issue
                + ($validated['cancellation_reason'] === 'kesalahan_input' ? 0 : $quantityToCancel);
            $updates = [
                'cancelled_quantity' => $newCancelledQuantity,
                'cancelled_quantity_with_issue' => $newIssueCancelledQuantity,
                'cancellation_note' => $validated['note'] ?? null,
                'cancellation_reason' => $validated['cancellation_reason'],
            ];
            if ($alreadyProduced + $completedQuantity + $newCancelledQuantity >= (int) $lockedAssignment->target_quantity) {
                $updates['cancelled_at'] = now();
                $updates['cancelled_by_id'] = $user->id;
            }

            $lockedAssignment->update($updates);

            if (
                $lockedItem !== null
                && ! $lockedAssignment->is_rework
                && $alreadyProduced === 0
                && $completedQuantity === 0
                && $lockedItem->qty_completed === 0
                && $lockedItem->factory_status === 'Produksi'
                && $alreadyProduced + $completedQuantity + $newCancelledQuantity >= (int) $lockedAssignment->target_quantity
                && ! PieceworkAssignment::query()
                    ->where('order_item_id', $lockedItem->id)
                    ->whereKeyNot($lockedAssignment->id)
                    ->whereNull('completed_at')
                    ->whereNull('cancelled_at')
                    ->where('is_rework', false)
                    ->whereHas('employee', fn ($query) => $query
                        ->where('business_unit', User::UNIT_FACTORY)
                        ->where('employee_type', 'Tukang'))
                    ->exists()
            ) {
                $lockedItem->update(['factory_status' => 'Siap Produksi']);
                $lockedOrder?->synchronizeProductionStatusFromItems();
            }
        });

        return back()->with('success', 'Jumlah target Borongan berhasil dibatalkan.');
    }

    public function markDamaged(Request $request, PieceworkAssignment $pieceworkAssignment): RedirectResponse
    {
        $user = $request->user();
        $employee = $this->ensureAttendanceAccess($user, $pieceworkAssignment);
        abort_unless(
            $employee->employee_type === 'Borongan'
                || ($employee->business_unit === User::UNIT_FACTORY
                    && $employee->employee_type === 'Tukang'
                    && $pieceworkAssignment->order_item_id !== null),
            404,
        );

        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'in:1'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($pieceworkAssignment, $employee, $validated, $user): void {
            $item = null;
            $order = null;
            if ($pieceworkAssignment->order_item_id !== null) {
                $initialItem = OrderItem::query()->findOrFail($pieceworkAssignment->order_item_id);
                $order = Order::query()->lockForUpdate()->findOrFail($initialItem->order_id);
                $item = OrderItem::query()
                    ->whereKey($initialItem->id)
                    ->lockForUpdate()
                    ->firstOrFail();
            }
            $assignment = PieceworkAssignment::query()
                ->lockForUpdate()
                ->findOrFail($pieceworkAssignment->id);

            if ($assignment->completed_at !== null || $assignment->cancelled_at !== null) {
                throw ValidationException::withMessages([
                    'piecework_assignment' => 'Tugas yang sudah ditutup tidak dapat mencatat produk rusak.',
                ]);
            }

            $remainingQuantity = max(
                (int) $assignment->target_quantity
                    - (int) $assignment->pieceworkItems()->sum('quantity')
                    - (int) $assignment->completed_quantity
                    - (int) $assignment->cancelled_quantity,
                0,
            );

            if ($remainingQuantity === 0) {
                throw ValidationException::withMessages([
                    'piecework_assignment' => 'Tidak ada sisa tugas untuk mencatat produk rusak.',
                ]);
            }

            $occurredAt = now();
            $productName = $item?->product ?? $assignment->product_name;
            $description = "{$productName}: {$employee->full_name} melaporkan 1 unit rusak untuk penilaian.";
            if (filled($validated['note'] ?? null)) {
                $description .= " Catatan: {$validated['note']}";
            }

            $orderEvent = $order?->events()->create([
                'order_item_id' => $item?->id,
                'employee_id' => $employee->id,
                'type' => 'piecework_item_damaged',
                'title' => 'Produk rusak (penilaian karyawan)',
                'description' => $description,
                'occurred_at' => $occurredAt,
            ]);

            EmployeeDamageEvent::create([
                'employee_id' => $employee->id,
                'order_id' => $order?->id,
                'order_item_id' => $item?->id,
                'piecework_assignment_id' => $assignment->id,
                'order_event_id' => $orderEvent?->id,
                'recorded_by_id' => $user->id,
                'product_name' => $productName,
                'quantity' => (int) $validated['quantity'],
                'note' => $validated['note'] ?? null,
                'occurred_at' => $occurredAt,
            ]);
        });

        return back()->with('success', 'Produk rusak tercatat untuk penilaian; jumlah dan progres tugas tidak berubah.');
    }

    public function complete(Request $request, PieceworkAssignment $pieceworkAssignment): RedirectResponse
    {
        $user = $request->user();
        $employee = $pieceworkAssignment->employee;
        abort_unless($employee, 404);
        if ($employee->business_unit === User::UNIT_FACTORY) {
            abort_unless(
                ($user->isFactoryWorkflow() && $user->canAccessMenu('order_products'))
                    || ($user->canAccessMenu('attendance') && $user->canAccessUnit(User::UNIT_FACTORY)),
                403,
            );
            abort_if($pieceworkAssignment->order_item_id === null, 404);
        } else {
            abort_unless($employee->business_unit === User::UNIT_BALI, 404);
            abort_unless($user->canAccessMenu('attendance') && $user->canAccessUnit($employee->business_unit), 403);
        }

        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:0'],
            'quality_result' => $employee->business_unit === User::UNIT_FACTORY
                && $employee->supportsWorkType('Tukang')
                ? ['required', 'in:Bagus,Kurang']
                : ['nullable', 'in:Bagus,Kurang'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($pieceworkAssignment, $user, $validated, $employee): void {
            $lockedItem = null;
            $lockedOrder = null;
            if ($employee->business_unit === User::UNIT_FACTORY) {
                $initialItem = OrderItem::query()->findOrFail($pieceworkAssignment->order_item_id);
                $lockedOrder = Order::query()->lockForUpdate()->findOrFail($initialItem->order_id);
                $lockedItem = OrderItem::query()
                    ->whereKey($pieceworkAssignment->order_item_id)
                    ->lockForUpdate()
                    ->firstOrFail();
            }
            $lockedAssignment = PieceworkAssignment::query()
                ->lockForUpdate()
                ->findOrFail($pieceworkAssignment->id);

            if ($lockedAssignment->cancelled_at !== null) {
                throw ValidationException::withMessages([
                    'piecework_assignment' => 'Tugas yang dibatalkan tidak dapat ditandai selesai.',
                ]);
            }

            $alreadyProduced = (int) $lockedAssignment->pieceworkItems()->sum('quantity');
            $completedQuantity = (int) $lockedAssignment->completed_quantity;
            $cancelledQuantity = (int) $lockedAssignment->cancelled_quantity;
            $remainingQuantity = max(
                (int) $lockedAssignment->target_quantity
                    - $alreadyProduced
                    - $completedQuantity
                    - $cancelledQuantity,
                0,
            );
            $quantityToComplete = (int) $validated['quantity'];

            if ($quantityToComplete > $remainingQuantity) {
                throw ValidationException::withMessages([
                    'quantity' => "Jumlah yang diselesaikan melebihi sisa target ({$remainingQuantity}).",
                ]);
            }

            if ($remainingQuantity > 0 && $quantityToComplete === 0) {
                throw ValidationException::withMessages([
                    'quantity' => 'Jumlah yang diselesaikan minimal 1.',
                ]);
            }

            if (($completedQuantity > 0 || $quantityToComplete > 0) && $lockedAssignment->unit_price === null) {
                throw ValidationException::withMessages([
                    'quantity' => 'Isi harga borongan per unit pada penugasan sebelum mencatat hasil selesai.',
                ]);
            }

            if ($lockedAssignment->completed_at === null) {
                $updates = [
                    'completed_quantity' => 0,
                    'completion_note' => $validated['note'] ?? $lockedAssignment->completion_note,
                ];

                if ($alreadyProduced + $completedQuantity + $quantityToComplete + $cancelledQuantity >= (int) $lockedAssignment->target_quantity) {
                    $updates['completed_at'] = now();
                    $updates['completed_by_id'] = $user->id;
                }

                $lockedAssignment->update($updates);
                $qualityResult = $validated['quality_result'] ?? 'Bagus';
                $this->recordPieceworkPayment($lockedAssignment, $completedQuantity, $qualityResult);
                $this->recordPieceworkPayment($lockedAssignment, $quantityToComplete, $qualityResult);

                if ($lockedItem !== null) {
                    $hasFactoryDrawing = $lockedItem->factory_drawing_image_paths !== []
                        || filled($lockedItem->catalogProduct?->factory_mockup);

                    if ($employee->employee_type === 'Borongan' && ! $lockedAssignment->is_rework) {
                        if ($quantityToComplete > 0
                            && (in_array($lockedItem->factory_status, ['None', 'New'], true) || ! $hasFactoryDrawing)) {
                            throw ValidationException::withMessages([
                                'quantity' => 'Produk tidak lagi dapat diselesaikan karena status atau gambar kerja tidak valid.',
                            ]);
                        }

                        if ($quantityToComplete > $lockedItem->borongan_finishing_quantity_available) {
                            throw ValidationException::withMessages([
                                'quantity' => 'Jumlah selesai melebihi hasil produksi yang tersedia untuk finishing Borongan.',
                            ]);
                        }

                        if ($quantityToComplete > 0) {
                            $lockedItem->increment('borongan_finished_quantity', $quantityToComplete);
                        }
                    } else {
                        $canCompleteRegularProduction = $lockedItem->allowsRegularProductionAssignment()
                            && (! $lockedAssignment->is_rework || $lockedItem->factory_status !== 'Service');

                        if ($quantityToComplete > 0 && (! $canCompleteRegularProduction || ! $hasFactoryDrawing)) {
                            throw ValidationException::withMessages([
                                'quantity' => 'Produk tidak lagi dapat diselesaikan karena status atau gambar kerja tidak valid.',
                            ]);
                        }

                        if ($lockedAssignment->is_rework
                            && $quantityToComplete > (int) $lockedItem->quality_damaged_quantity) {
                            throw ValidationException::withMessages([
                                'quantity' => 'Jumlah selesai melebihi produk rusak yang tersedia untuk produksi ulang.',
                            ]);
                        }

                        if (! $lockedAssignment->is_rework
                            && $quantityToComplete > $lockedItem->factory_production_qty_remaining) {
                            throw ValidationException::withMessages([
                                'quantity' => 'Jumlah selesai melebihi sisa pekerjaan Factory.',
                            ]);
                        }

                        if ($quantityToComplete > 0) {
                            $lockedItem->increment('qty_completed', $quantityToComplete);
                            if ($lockedAssignment->is_rework) {
                                $lockedItem->decrement('quality_damaged_quantity', $quantityToComplete);
                            }
                        }
                    }

                    $lockedItem->refresh()->addInternalStockOutput($user);
                    $lockedItem->refresh()->synchronizeWorkflowStatuses();
                    $lockedOrder?->synchronizeProductionStatusFromItems();
                }
            }
        });

        return back()->with(
            'success',
            $employee->business_unit === User::UNIT_FACTORY
                ? 'Jumlah penugasan borongan berhasil ditandai selesai.'
                : 'Jumlah tugas borongan berhasil ditandai selesai.',
        );
    }

    private function ensureAttendanceAccess(User $user, PieceworkAssignment $pieceworkAssignment): Employee
    {
        $employee = $pieceworkAssignment->employee;
        abort_unless($employee, 404);
        abort_unless($user->canAccessMenu('attendance'), 403);
        abort_unless(
            in_array($employee->business_unit, [User::UNIT_BALI, User::UNIT_FACTORY], true)
                && $user->canAccessUnit($employee->business_unit),
            404,
        );

        return $employee;
    }

    private function normalizeUnitPrice(Request $request): void
    {
        $request->merge([
            'unit_price' => $this->normalizePriceValue($request->input('unit_price')),
        ]);
    }

    private function normalizeAssignmentUnitPrices(Request $request): void
    {
        $assignments = $request->input('assignments');

        if (! is_array($assignments)) {
            return;
        }

        foreach ($assignments as $index => $assignment) {
            if (is_array($assignment)) {
                $assignments[$index]['unit_price'] = $this->normalizePriceValue($assignment['unit_price'] ?? null);
            }
        }

        $request->merge(['assignments' => $assignments]);
    }

    private function normalizePriceValue(mixed $price): mixed
    {
        if (! is_string($price)) {
            return $price;
        }

        $price = trim($price);

        return preg_match('/\A\d{1,3}(?:,\d{3})+(?:\.\d{1,2})?\z/', $price) === 1
            ? str_replace(',', '', $price)
            : $price;
    }

    private function recordPieceworkPayment(PieceworkAssignment $assignment, int $quantity, string $qualityResult): void
    {
        if ($quantity < 1) {
            return;
        }

        $unitPrice = (float) $assignment->unit_price;
        PieceworkItem::create([
            'employee_id' => $assignment->employee_id,
            'order_item_id' => $assignment->order_item_id,
            'piecework_assignment_id' => $assignment->id,
            'product_name' => $assignment->product_name,
            'quantity' => $quantity,
            'quality_result' => $qualityResult,
            'unit_price' => $unitPrice,
            'line_total' => round($quantity * $unitPrice, 2),
            'target_deadline' => $assignment->target_deadline,
        ]);
    }
}
