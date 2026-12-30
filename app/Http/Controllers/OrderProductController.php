<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\FactoryPerformanceSetting;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemService;
use App\Models\Product;
use App\Models\Subcontractor;
use App\Models\User;
use App\Services\FactoryLaborBudget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;

class OrderProductController extends Controller
{
    private const PRODUCT_STATUSES = ['None', 'Produksi', 'Proses Kirim', 'Distribusi', 'Dalam Perjalanan', 'Service', 'Finishing', 'Packing', 'Ready'];

    public function processShipping(Request $request): View
    {
        abort_unless(
            $request->user()->canAccessUnit(User::UNIT_FACTORY)
                && (! $request->user()->isOwner() || $request->user()->activeBusinessUnit() === User::UNIT_FACTORY),
            403,
        );
        $request->merge(['status' => 'Proses Kirim']);

        return $this->index($request);
    }

    public function customerShipping(Request $request): View
    {
        abort_unless(
            $request->user()->canAccessUnit(User::UNIT_BALI)
                && (! $request->user()->isOwner() || $request->user()->activeBusinessUnit() === User::UNIT_BALI),
            403,
        );

        return $this->index($request);
    }

    public function index(Request $request): View
    {
        $user = $request->user();
        $isProcessShipping = $request->routeIs('process-shipping.index');
        $isCustomerShipping = $request->routeIs('customer-shipping.index');
        $isShippingQueue = $isProcessShipping || $isCustomerShipping;
        $statuses = $this->queueStatusesFor($user);
        $factoryUser = $user->isFactoryWorkflow();
        $statusOptions = $factoryUser
            ? array_values(array_diff($statuses, ['None', 'Packing']))
            : [...$statuses, 'Produksi'];
        $productStatuses = $this->editableStatusesFor($user);
        $canAssignSubcontractors = $factoryUser
            && ! $isShippingQueue
            && ($user->isOwner() || $user->canAccessMenu('subcontractors'));

        abort_if($statuses === [], 403);

        $search = trim((string) $request->query('search', ''));
        $statusFilter = $isProcessShipping
            ? 'Proses Kirim'
            : ($isCustomerShipping ? '' : (string) $request->query('status', ''));
        $stagnantCutoff = now()->subDays(7);

        if (! in_array($statusFilter, $statusOptions, true)) {
            $statusFilter = '';
        }

        $itemsQuery = OrderItem::query()
            ->with([
                'category:id,name',
                'catalogProduct:id,name,factory_mockup,factory_sale_price',
                'services' => fn ($query) => $query
                    ->where('status', 'Service')
                    ->orderBy('id'),
                'activeSubcontractorAssignments.subcontractor:id,name,is_active',
                'pieceworkAssignments' => fn ($query) => $query
                    ->with('employee:id,full_name,employee_type')
                    ->withSum('pieceworkItems as produced_quantity', 'quantity'),
                'finishingAssignments' => fn ($query) => $query
                    ->whereNull('completed_at')
                    ->whereNull('cancelled_at')
                    ->with('employee:id,full_name'),
                'order:id,order_id,deadline,factory_deadline,status,last_edit,is_stock_order',
            ])
            ->withSum('activeSubcontractorAssignments as active_subcontracted_quantity', 'assigned_quantity')
            ->when(
                $factoryUser,
                fn (Builder $query) => $query->where(function (Builder $query) use ($statuses): void {
                    $query->where(function (Builder $activeQuery) use ($statuses): void {
                        $activeQuery->whereIn('factory_status', array_diff($statuses, ['None']))
                            ->where(function (Builder $drawingQuery): void {
                                $drawingQuery->where('factory_status', 'Service')
                                    ->orWhere(function (Builder $requiredDrawingQuery): void {
                                        $requiredDrawingQuery->whereNotNull('factory_drawing_image')
                                            ->where('factory_drawing_image', '!=', '');
                                    });
                            })
                            ->where(function (Builder $priceQuery): void {
                                $priceQuery->where('source', 'Stock')
                                    ->orWhereNotIn('factory_status', ['Siap Produksi', 'Produksi'])
                                    ->orWhereNotNull('factory_sale_price');
                            });
                    })->orWhere('factory_status', 'Distribusi')
                        ->orWhere(function (Builder $stockReviewQuery): void {
                            $stockReviewQuery->where('source', 'Stock')
                                ->where('stock_review_status', OrderItem::STOCK_REVIEW_PENDING_FACTORY);
                        });
                })
                    ->where(function (Builder $query) use ($isProcessShipping): void {
                        if ($isProcessShipping) {
                            $query->where('packed_quantity', '>', 0);

                            return;
                        }

                        $query->where('factory_status', 'Distribusi')
                            ->orWhereRaw(
                                'order_items.qty > COALESCE((SELECT SUM(subcontractor_assignments.assigned_quantity) FROM subcontractor_assignments WHERE subcontractor_assignments.order_item_id = order_items.id AND subcontractor_assignments.cancelled_at IS NULL), 0)',
                            );
                    }),
                fn (Builder $query) => $query->when(
                    $isCustomerShipping,
                    fn (Builder $customerShippingQuery) => $customerShippingQuery
                        ->where(function (Builder $pendingQuery): void {
                            $pendingQuery->whereColumn(
                                'order_items.quality_good_quantity',
                                '>',
                                'order_items.customer_shipped_quantity',
                            )->orWhere(function (Builder $legacyReadyQuery): void {
                                $legacyReadyQuery->where('order_items.status', 'Ready')
                                    ->whereRaw(
                                        'order_items.qty > COALESCE(order_items.quality_short_quantity, 0) + COALESCE(order_items.quality_damaged_quantity, 0) + COALESCE(order_items.customer_shipped_quantity, 0)',
                                    );
                            });
                        })
                        ->whereHas('order', fn (Builder $orderQuery) => $orderQuery->where('status', '!=', 'Cancel')),
                    fn (Builder $queueQuery) => $queueQuery->where(function (Builder $queueQuery) use ($statuses): void {
                        $queueQuery->whereIn('status', $statuses)
                            ->orWhereHas('services', fn (Builder $serviceQuery) => $serviceQuery->where('status', 'Service'))
                            ->orWhere(fn (Builder $stockQuery) => $this->applyStockPendingQualityFilter($stockQuery));
                    }),
                ),
            )
            ->when($isProcessShipping, fn (Builder $query) => $query->where('packed_quantity', '>', 0))
            ->when($statusFilter !== '' && ! $isShippingQueue, function (Builder $query) use ($factoryUser, $statusFilter): void {
                if (! $factoryUser && $statusFilter === 'Produksi') {
                    $this->applyStockPendingQualityFilter($query);

                    return;
                }

                $query->where($factoryUser ? 'factory_status' : 'status', $statusFilter);
            })
            ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $query) use ($search): void {
                $query->where('product', 'like', "%{$search}%")
                    ->orWhereHas('order', fn (Builder $orderQuery) => $orderQuery->where('order_id', 'like', "%{$search}%"));
            }));

        $factoryQuantitySql = 'order_items.qty - COALESCE((SELECT SUM(subcontractor_assignments.assigned_quantity) FROM subcontractor_assignments WHERE subcontractor_assignments.order_item_id = order_items.id AND subcontractor_assignments.cancelled_at IS NULL), 0)';
        $incompleteFactoryWorkSql = "{$factoryQuantitySql} > order_items.qty_completed";
        $stagnantItemId = null;
        if ($factoryUser) {
            $stagnantItemId = (clone $itemsQuery)
                ->whereRaw($incompleteFactoryWorkSql)
                ->where('factory_status', '!=', 'Distribusi')
                ->where('factory_status', '!=', 'None')
                ->where('qty_progress_updated_at', '<=', $stagnantCutoff)
                ->orderBy('qty_progress_updated_at')
                ->orderBy('id')
                ->value('id');
        }

        $items = $itemsQuery
            ->when(
                $isCustomerShipping,
                fn (Builder $query) => $query->orderBy('pb_accepted_at')->orderBy('id'),
                fn (Builder $query) => $query
                    ->when(
                        $factoryUser,
                        fn (Builder $query) => $query->orderByRaw(
                            "CASE WHEN {$incompleteFactoryWorkSql} AND factory_status NOT IN ('Distribusi', 'None') AND qty_progress_updated_at <= ? THEN 0 ELSE 1 END",
                            [$stagnantCutoff],
                        ),
                        fn (Builder $query) => $query->orderByRaw(
                            "CASE WHEN qty_completed < qty AND status != 'Distribusi' AND qty_progress_updated_at <= ? THEN 0 ELSE 1 END",
                            [$stagnantCutoff],
                        ),
                    )
                    ->orderByRaw('CASE WHEN id = ? THEN 0 ELSE 1 END', [$stagnantItemId ?? 0])
                    ->orderByRaw('CASE WHEN '.($factoryUser ? 'factory_status' : 'status')." = 'Distribusi' THEN 1 ELSE 0 END")
                    ->orderByDesc('id'),
            )
            ->paginate(20)
            ->withQueryString();
        foreach ($items->getCollection()->pluck('order')->filter()->unique('id') as $order) {
            $order->synchronizeProductionStatusFromItems();
        }

        $subcontractors = $canAssignSubcontractors
            ? Subcontractor::query()
                ->withActiveCapacity()
                ->orderBy('name')
                ->get(['id', 'name', 'is_active', 'employee_count'])
            : collect();
        $monthlyCapacityPerEmployee = $canAssignSubcontractors
            ? FactoryPerformanceSetting::current()->monthly_capacity_per_employee
            : 0;
        $factoryEmployees = $factoryUser
            ? Employee::query()
                ->where('business_unit', User::UNIT_FACTORY)
                ->where('status', 'Aktif')
                ->where('employee_type', 'Borongan')
                ->orderBy('full_name')
                ->get(['id', 'full_name'])
            : collect();
        $canAssignFactoryAttendance = $factoryUser && ! $isShippingQueue && $user->canAccessMenu('attendance');
        $dailyEmployees = $canAssignFactoryAttendance
            ? Employee::query()
                ->where('business_unit', User::UNIT_FACTORY)
                ->where('status', 'Aktif')
                ->where('employee_type', 'Harian')
                ->orderBy('full_name')
                ->get(['id', 'full_name'])
            : collect();
        $tukangEmployees = $factoryUser
            ? Employee::query()
                ->where('business_unit', User::UNIT_FACTORY)
                ->where('status', 'Aktif')
                ->where('employee_type', 'Tukang')
                ->orderBy('full_name')
                ->get(['id', 'full_name'])
            : collect();

        return view('order-products.index', compact(
            'items',
            'search',
            'statusFilter',
            'statuses',
            'statusOptions',
            'productStatuses',
            'factoryUser',
            'canAssignSubcontractors',
            'subcontractors',
            'factoryEmployees',
            'tukangEmployees',
            'dailyEmployees',
            'canAssignFactoryAttendance',
            'isProcessShipping',
            'isCustomerShipping',
            'stagnantItemId',
            'monthlyCapacityPerEmployee',
        ));
    }

    public function update(Request $request, OrderItem $orderItem): RedirectResponse
    {
        $user = $request->user();
        abort_if($orderItem->source === 'Stock', 403);
        $isStockOrder = (bool) $orderItem->order?->is_stock_order;
        $queueStatuses = $this->queueStatusesFor($user);
        $factoryWorkflow = $user->isFactoryWorkflow();
        $queuedStatus = $factoryWorkflow ? $orderItem->factory_status : $orderItem->status;
        $maximumQuantity = $factoryWorkflow ? $orderItem->factory_quantity : (int) $orderItem->qty;

        abort_unless(in_array($queuedStatus, $queueStatuses, true), 403);
        abort_if($factoryWorkflow && $maximumQuantity === 0, 403);

        if ($factoryWorkflow && $request->input("items.{$orderItem->id}.status") === 'Proses Kirim') {
            throw ValidationException::withMessages([
                "items.{$orderItem->id}.status" => 'Pengiriman ke PB hanya dapat dicatat dari menu Proses Kirim.',
            ]);
        }

        $rules = [
            "items.{$orderItem->id}.status" => [
                'required',
                Rule::in($isStockOrder && $user->isFactoryWorkflow()
                    ? ['None', 'Siap Produksi', 'Produksi', 'Finishing']
                    : $this->editableStatusesFor($user)),
            ],
            "items.{$orderItem->id}.comment" => [
                $queuedStatus === 'Distribusi'
                    && $request->input("items.{$orderItem->id}.status") === 'Produksi'
                    ? 'required'
                    : 'nullable',
                'string',
                'max:2000',
            ],
            "items.{$orderItem->id}.status_image" => [
                'nullable',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:5120',
            ],
            "items.{$orderItem->id}.status_images" => [
                'nullable',
                'array',
                'min:1',
                'max:10',
            ],
            "items.{$orderItem->id}.status_images.*" => [
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:5120',
            ],
        ];

        $validated = $request->validate($rules);
        $submittedItem = $request->input("items.{$orderItem->id}", []);
        if (is_array($submittedItem) && array_key_exists('qty_completed', $submittedItem)) {
            throw ValidationException::withMessages([
                "items.{$orderItem->id}.qty_completed" => 'Jumlah yang sedang dikerjakan dicatat otomatis dari hasil kerja karyawan.',
            ]);
        }

        $itemInput = $validated['items'][$orderItem->id];

        DB::transaction(function () use ($request, $orderItem, $queueStatuses, $itemInput, $factoryWorkflow): void {
            $order = Order::query()->lockForUpdate()->findOrFail($orderItem->order_id);
            $item = OrderItem::query()->lockForUpdate()->findOrFail($orderItem->id);
            $queuedStatus = $factoryWorkflow ? $item->factory_status : $item->status;

            abort_unless(in_array($queuedStatus, $queueStatuses, true), 403);

            if ($factoryWorkflow && $order->status === 'Cancel') {
                throw ValidationException::withMessages([
                    "items.{$item->id}.status" => 'Order yang dibatalkan tidak dapat diubah oleh Pilar Factory.',
                ]);
            }

            if ($item->cancellationRequests()->where('decision', 'pending')->exists()) {
                throw ValidationException::withMessages([
                    "items.{$item->id}.status" => 'Ada permintaan pembatalan yang menunggu PF. Jangan lanjutkan produksi sampai keputusan disimpan.',
                ]);
            }

            $completed = (int) $item->qty_completed;

            $maximumQuantity = $factoryWorkflow ? $item->factory_quantity : (int) $item->qty;
            if ($completed > $maximumQuantity) {
                throw ValidationException::withMessages([
                    "items.{$item->id}.qty_completed" => 'Jumlah yang sudah dikerjakan tidak boleh melebihi jumlah yang tersedia untuk unit ini.',
                ]);
            }

            $previousOverallStatus = $item->status;
            $previousStatus = $factoryWorkflow ? $item->factory_status : $item->status;
            $previousCompleted = (int) $item->qty_completed;
            $status = $itemInput['status'];
            $statusPhotos = $this->statusPhotosFromRequest($request, "items.{$item->id}");
            $reworkComment = trim((string) ($itemInput['comment'] ?? ''));
            $isReturningToProduction = $previousStatus === 'Distribusi' && $status === 'Produksi';

            if ($factoryWorkflow
                && $order->is_stock_order
                && (int) $item->stock_reserved_quantity > 0
                && ($status !== $previousStatus || $completed !== $previousCompleted)) {
                throw ValidationException::withMessages([
                    "items.{$item->id}.status" => 'Order stock yang sedang dikerjakan Borongan diselesaikan melalui tugas finishing dan setel.',
                ]);
            }

            if (
                $factoryWorkflow
                && $previousStatus === 'Service'
                && ($status !== 'Service' || $completed !== $previousCompleted)
            ) {
                throw ValidationException::withMessages([
                    "items.{$item->id}.status" => 'Pekerjaan Service hanya dapat diselesaikan melalui penugasan karyawan Harian.',
                ]);
            }

            if ($isReturningToProduction) {
                if ($reworkComment === '') {
                    throw ValidationException::withMessages([
                        "items.{$item->id}.comment" => 'Komentar wajib diisi saat produk dikembalikan ke Produksi.',
                    ]);
                }

                $completed = 0;
            }

            if (
                $factoryWorkflow
                && $status === 'Siap Produksi'
                && ! $this->hasRequiredFactoryProductionData($item)
            ) {
                throw ValidationException::withMessages([
                    "items.{$item->id}.status" => 'Status Siap Produksi memerlukan gambar kerja PF dan harga jual ke PB.',
                ]);
            }

            if (
                $factoryWorkflow
                && $status === 'Produksi'
                && ! $this->hasRequiredFactoryProductionData($item)
            ) {
                throw ValidationException::withMessages([
                    "items.{$item->id}.status" => 'Status Produksi memerlukan gambar kerja PF dan harga jual ke PB.',
                ]);
            }

            if ($factoryWorkflow && ! $isReturningToProduction && ! $order->is_stock_order) {
                if ($status === 'Produksi' && $completed === $maximumQuantity) {
                    $status = 'Proses Kirim';
                } elseif (
                    $status === 'Proses Kirim'
                    && $completed < $maximumQuantity
                    && $previousStatus === 'Proses Kirim'
                ) {
                    $status = 'Produksi';
                }

                if (
                    in_array($status, ['Proses Kirim', 'Distribusi'], true)
                    && $completed < $maximumQuantity
                ) {
                    throw ValidationException::withMessages([
                        "items.{$item->id}.status" => 'Selesaikan semua jumlah produk sebelum melanjutkan ke proses kirim.',
                    ]);
                }

                if (
                    $status === 'Distribusi'
                    && $status !== $previousStatus
                    && $previousStatus !== 'Proses Kirim'
                ) {
                    throw ValidationException::withMessages([
                        "items.{$item->id}.status" => 'Ubah status ke Proses Kirim sebelum melanjutkan ke Distribusi.',
                    ]);
                }
            }

            if (
                ! $factoryWorkflow
                &&
                in_array($status, OrderItem::STATUSES_REQUIRING_PHOTO, true)
                && $status !== $previousStatus
                && $statusPhotos === []
            ) {
                throw ValidationException::withMessages([
                    "items.{$item->id}.status_images" => 'Mockup produk wajib diunggah saat status diubah ke Produksi atau Distribusi.',
                ]);
            }

            $recordsFactoryHandover = $status === 'Distribusi'
                && $item->source !== 'Stock'
                && $item->factory_handover_at === null;

            if ($recordsFactoryHandover && $item->factory_sale_price === null) {
                throw ValidationException::withMessages([
                    "items.{$item->id}.status" => 'Tentukan harga jual ke PB saat mengunggah gambar kerja PF sebelum produk diserahkan.',
                ]);
            }

            if ($recordsFactoryHandover && $completed < $maximumQuantity) {
                throw ValidationException::withMessages([
                    "items.{$item->id}.status" => 'Selesaikan jumlah produk sebelum mencatat penyerahan dari PF ke PB.',
                ]);
            }

            if ($previousStatus === $status
                && $previousCompleted === $completed
                && $statusPhotos === []
                && ! $recordsFactoryHandover) {
                return;
            }

            $statusImagePaths = $item->status_evidence_images;
            if ($statusPhotos !== []) {
                $this->deleteStatusImages($statusImagePaths);
                $statusImagePaths = $this->storeStatusPhotos($statusPhotos);
            }
            $statusImagePath = $statusImagePaths[0] ?? null;

            $progressUpdatedAt = $item->qty_progress_updated_at;
            if ($status === 'Produksi' && $previousStatus !== 'Produksi' && $previousCompleted === $completed) {
                $progressUpdatedAt = now();
            }

            $item->qty_progress_updated_at = $progressUpdatedAt;
            $itemUpdates = [
                'factory_status' => $factoryWorkflow ? $status : $item->factory_status,
                'status' => $factoryWorkflow && ! $order->is_stock_order ? $item->status : $status,
                'status_image' => $statusImagePath,
                'status_images' => $statusImagePaths ?: null,
                'factory_handover_at' => $recordsFactoryHandover ? now() : $item->factory_handover_at,
            ];
            if ($isReturningToProduction) {
                $itemUpdates['qty_completed'] = 0;
            }
            $item->update($itemUpdates);
            if ($factoryWorkflow && $order->is_stock_order) {
                $item->refresh()->addInternalStockOutput($request->user());
            }
            if ($factoryWorkflow && ! $order->is_stock_order) {
                $item->synchronizeStatusFromWorkAllocations();
            } elseif (! $factoryWorkflow && ! $item->activeSubcontractorAssignments()->exists()) {
                $item->update(['factory_status' => $status]);
            }
            $item->refresh();
            $order->update(['last_edit' => now()]);

            $currentWorkflowStatus = $factoryWorkflow ? $item->factory_status : $item->status;
            if ($previousStatus !== $currentWorkflowStatus) {
                $order->events()->create([
                    'order_item_id' => $item->id,
                    'type' => $factoryWorkflow ? 'item_factory_status_changed' : 'item_status_changed',
                    'title' => 'Status produk berubah',
                    'description' => "{$order->order_id} - {$item->product}: {$previousStatus} -> {$currentWorkflowStatus}",
                    'occurred_at' => now(),
                ]);
            }

            if ($previousCompleted !== $completed) {
                $order->events()->create([
                    'order_item_id' => $item->id,
                    'type' => 'item_progress_changed',
                    'title' => 'Progres produk diperbarui',
                    'description' => "{$order->order_id} - {$item->product}: {$previousCompleted} -> {$completed} dari {$maximumQuantity} dikerjakan",
                    'occurred_at' => now(),
                ]);
            }

            if ($previousOverallStatus !== $item->status) {
                $order->events()->create([
                    'order_item_id' => $item->id,
                    'type' => 'item_status_changed',
                    'title' => 'Status keseluruhan produk berubah',
                    'description' => "{$order->order_id} - {$item->product}: {$previousOverallStatus} -> {$item->status}",
                    'occurred_at' => now(),
                ]);
            }

            if ($isReturningToProduction) {
                $order->events()->create([
                    'order_item_id' => $item->id,
                    'type' => 'item_rework_requested',
                    'title' => 'Produk dikembalikan ke Produksi',
                    'description' => $reworkComment,
                    'occurred_at' => now(),
                ]);
            }

            $order->synchronizeProductionStatusFromItems();
        });

        return back()->with('success', 'Status dan progres produk berhasil diperbarui.');
    }

    public function updateFactoryDrawing(
        Request $request,
        OrderItem $orderItem,
        FactoryLaborBudget $laborBudget,
    ): JsonResponse|RedirectResponse {
        $user = $request->user();
        abort_unless($user->isFactoryWorkflow() && $user->canAccessMenu('order_products'), 403);
        $this->normalizeMoney($request, 'factory_sale_price');
        $validated = $request->validate([
            'factory_drawing_images' => ['nullable', 'array', 'max:10'],
            'factory_drawing_images.*' => [
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:5120',
            ],
            'factory_drawing_image' => [
                'nullable',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:5120',
            ],
            'factory_sale_price' => ['nullable', 'numeric', 'min:0'],
        ], [
            'factory_drawing_images.max' => 'Maksimal 10 foto PF.',
        ]);
        $uploadedDrawings = array_values($validated['factory_drawing_images'] ?? []);
        if (($legacyDrawing = $validated['factory_drawing_image'] ?? null) instanceof UploadedFile) {
            $uploadedDrawings[] = $legacyDrawing;
        }
        if (count($uploadedDrawings) > 10) {
            throw ValidationException::withMessages([
                'factory_drawing_images' => 'Maksimal 10 foto PF.',
            ]);
        }
        $hasUploadedDrawings = $uploadedDrawings !== [];
        $previousPaths = [];
        $newPaths = [];
        $previousCatalogMockupPath = null;
        $newCatalogMockupPath = null;
        $reusedCatalogMockup = false;
        $hasSalePriceInput = isset($validated['factory_sale_price']);

        DB::transaction(function () use (
            $validated,
            $orderItem,
            $uploadedDrawings,
            $hasUploadedDrawings,
            $hasSalePriceInput,
            $laborBudget,
            &$previousPaths,
            &$newPaths,
            &$previousCatalogMockupPath,
            &$newCatalogMockupPath,
            &$reusedCatalogMockup,
        ): void {
            $order = Order::query()->lockForUpdate()->findOrFail($orderItem->order_id);
            $item = OrderItem::query()->lockForUpdate()->findOrFail($orderItem->id);
            $hasFactoryWorkStarted = (int) $item->qty_completed > 0
                || (int) $item->packed_quantity > 0
                || (int) $item->factory_shipped_quantity > 0
                || $item->factory_handover_at !== null
                || $item->activeSubcontractorAssignments()->exists()
                || $item->pieceworkAssignments()->whereNull('cancelled_at')->exists()
                || $item->finishingAssignments()->whereNull('completed_at')->whereNull('cancelled_at')->exists();
            $isLegacyIncompleteFactoryProduction = $item->factory_status === 'Produksi'
                && $item->source !== 'Stock'
                && ! $this->hasRequiredFactoryProductionData($item)
                && ! $hasFactoryWorkStarted;

            $isWaitingForFactoryStart = $item->source === 'Stock'
                ? (int) $item->quality_damaged_quantity > 0
                    && in_array($item->status, ['Distribusi', 'Produksi'], true)
                    && in_array($item->factory_status, ['None', 'Siap Produksi'], true)
                : $item->status === 'Produksi'
                    && (in_array($item->factory_status, ['None', 'Siap Produksi'], true)
                        || $isLegacyIncompleteFactoryProduction);

            $isExistingFactoryProduction = in_array($item->factory_status, ['Produksi', 'Siap Produksi'], true)
                && ($item->status === 'Produksi'
                    || ($item->source === 'Stock'
                        && (int) $item->quality_damaged_quantity > 0
                        && in_array($item->status, ['Distribusi', 'Produksi'], true)));
            $isExistingFactoryWork = $item->source !== 'Stock'
                && $item->factory_handover_at === null
                && in_array($item->factory_status, ['Finishing', 'Packing', 'Proses Kirim'], true)
                && in_array($item->status, ['Produksi', 'Finishing', 'Packing', 'Proses Kirim', 'Dalam Perjalanan'], true);
            $isReturnedFactoryService = $item->status === 'Service'
                && $item->factory_status === 'Service'
                && $item->source !== 'Stock';
            $isFactoryService = $item->factory_status === 'Service'
                && (int) $item->quality_damaged_quantity > 0;
            $isStockCatalogUpdate = $item->source === 'Stock';
            $isPhotoOnlyAppend = $hasUploadedDrawings && ! $hasSalePriceInput;

            if (
                $order->status === 'Cancel'
                || (! $isWaitingForFactoryStart
                    && ! $isExistingFactoryProduction
                    && ! $isExistingFactoryWork
                    && ! $isReturnedFactoryService
                    && ! $isFactoryService
                    && ! $isStockCatalogUpdate
                    && ! $isPhotoOnlyAppend)
            ) {
                throw ValidationException::withMessages([
                    'factory_drawing_image' => 'Data PF hanya dapat diperbarui setelah produk masuk antrean Produksi PF atau Service yang kembali dari PB.',
                ]);
            }

            $catalogProduct = $item->catalogProduct()->lockForUpdate()->first();
            $previousPaths = $item->factory_drawing_image_paths;
            $catalogSalePrice = $catalogProduct?->factory_sale_price;
            $existingDrawingCount = count($previousPaths);
            if ($existingDrawingCount === 0 && filled($catalogProduct?->factory_mockup)) {
                $existingDrawingCount = 1;
            }

            if ($hasUploadedDrawings && $existingDrawingCount + count($uploadedDrawings) > 10) {
                throw ValidationException::withMessages([
                    'factory_drawing_images' => 'Maksimal 10 foto PF.',
                ]);
            }

            if (
                ! $hasUploadedDrawings
                && ! $hasSalePriceInput
                && $previousPaths === []
                && blank($catalogProduct?->factory_mockup)
            ) {
                throw ValidationException::withMessages([
                    'factory_sale_price' => 'Unggah gambar kerja atau isi harga jual ke PB.',
                ]);
            }

            if ($hasUploadedDrawings) {
                $newPaths = $previousPaths;
                if ($newPaths === [] && filled($catalogProduct?->factory_mockup)) {
                    $newPaths[] = $this->copyCatalogFactoryMockupToOrder($catalogProduct->factory_mockup);
                    $reusedCatalogMockup = true;
                }

                foreach ($uploadedDrawings as $uploadedDrawing) {
                    $storedPath = $uploadedDrawing->store('orders/factory-drawings', 'public');
                    if (! is_string($storedPath)) {
                        throw new RuntimeException('Gambar kerja Pilar Factory gagal disimpan.');
                    }

                    $newPaths[] = $storedPath;
                }

                if ($catalogProduct instanceof Product && blank($catalogProduct->factory_mockup) && $newPaths !== []) {
                    $previousCatalogMockupPath = $catalogProduct->factory_mockup;
                    $newCatalogMockupPath = $this->copyFactoryMockupToCatalog($newPaths[0]);
                    $catalogProduct->update(['factory_mockup' => $newCatalogMockupPath]);
                }
            } elseif ($previousPaths === [] && filled($catalogProduct?->factory_mockup)) {
                $newPaths = [$this->copyCatalogFactoryMockupToOrder($catalogProduct->factory_mockup)];
                $reusedCatalogMockup = true;
            } elseif ($previousPaths !== []) {
                $newPaths = $previousPaths;
            } elseif ($isFactoryService) {
                $newPaths = [];
            } elseif ($isStockCatalogUpdate) {
                $newPaths = $previousPaths;
            } elseif ($item->status_evidence_images !== []) {
                $newPaths = $previousPaths;
            } elseif ($isWaitingForFactoryStart && $item->source !== 'Stock') {
                $newPaths = [];
            } else {
                throw ValidationException::withMessages([
                    'factory_drawing_image' => 'Unggah gambar kerja atau pastikan mockup PF tersedia di katalog produk.',
                ]);
            }

            if ($catalogProduct instanceof Product && $hasSalePriceInput) {
                $catalogProduct->update(['factory_sale_price' => $validated['factory_sale_price']]);
            }

            $nextSalePrice = $validated['factory_sale_price'] ?? $item->factory_sale_price ?? $catalogSalePrice;
            if ($nextSalePrice !== null) {
                $laborBudget->ensureSalePriceCoversCommittedCost(
                    $item,
                    (float) $nextSalePrice,
                    'factory_sale_price',
                );
            }
            $hasRequiredFactoryData = $newPaths !== []
                && ($item->source === 'Stock' || $nextSalePrice !== null);
            $updates = [
                'factory_status' => $isWaitingForFactoryStart && $hasRequiredFactoryData
                    ? 'Siap Produksi'
                    : ($isWaitingForFactoryStart ? 'None' : $item->factory_status),
                'factory_drawing_image' => $newPaths[0] ?? null,
                'factory_drawing_images' => $newPaths ?: null,
            ];
            if ($hasSalePriceInput || $item->factory_sale_price === null) {
                $updates['factory_sale_price'] = $nextSalePrice;
            }
            $item->update($updates);
            if ($hasUploadedDrawings || $reusedCatalogMockup || $hasSalePriceInput) {
                $order->events()->create([
                    'order_item_id' => $item->id,
                    'type' => $hasUploadedDrawings || $reusedCatalogMockup
                        ? 'factory_drawing_uploaded'
                        : 'factory_sale_price_updated',
                    'title' => $hasUploadedDrawings
                        ? 'Gambar kerja Pilar Factory diperbarui'
                        : ($reusedCatalogMockup
                            ? 'Mockup PF katalog digunakan'
                            : 'Harga jual Pilar Factory diperbarui'),
                    'description' => "{$order->order_id} - {$item->product}".($reusedCatalogMockup ? ' (mockup PF katalog digunakan)' : ''),
                    'occurred_at' => now(),
                ]);
            }
            $order->synchronizeProductionStatusFromItems();
        });

        foreach (array_diff($previousPaths, $newPaths) as $previousPath) {
            Storage::disk('public')->delete($previousPath);
        }

        if ($previousCatalogMockupPath !== null && $previousCatalogMockupPath !== $newCatalogMockupPath) {
            Storage::disk('public')->delete($previousCatalogMockupPath);
        }

        $updatedItem = $orderItem->fresh();
        if (
            $updatedItem->source !== 'Stock'
            && $updatedItem->factory_status === 'None'
        ) {
            $successMessage = 'Perubahan PF tersimpan. Status tetap New sampai gambar kerja dan harga jual ke PB sama-sama tersedia.';
        } elseif ($hasUploadedDrawings) {
            $successMessage = 'Gambar kerja Pilar Factory berhasil diperbarui dan disimpan ke katalog produk.';
        } elseif ($hasSalePriceInput) {
            $successMessage = $reusedCatalogMockup
                ? 'Mockup PF dari katalog digunakan dan harga jual berhasil diperbarui.'
                : 'Harga jual Pilar Factory berhasil diperbarui.';
        } else {
            $successMessage = 'Gambar kerja yang sudah ada tetap digunakan.';
        }

        if ($request->expectsJson()) {
            return response()->json($this->factoryItemResponseData($updatedItem, $successMessage));
        }

        return back()->with('success', $successMessage);
    }

    public function updatePbImages(Request $request, OrderItem $orderItem): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->isSalesWorkflow() && $user->canAccessMenu('orders'), 403);

        $validated = $request->validate([
            'pb_images' => ['required', 'array', 'min:1', 'max:10'],
            'pb_images.*' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ], [
            'pb_images.max' => 'Maksimal 10 foto PB per produk.',
        ]);

        DB::transaction(function () use ($validated, $orderItem): void {
            $order = Order::query()->lockForUpdate()->findOrFail($orderItem->order_id);
            $item = OrderItem::query()->lockForUpdate()->findOrFail($orderItem->id);

            if ($order->status === 'Cancel') {
                throw ValidationException::withMessages([
                    'pb_images' => 'Foto pada order yang dibatalkan tidak dapat diperbarui.',
                ]);
            }

            $existingOrderImages = $item->status_evidence_images;
            $uploadedImages = array_values($validated['pb_images']);
            if (count($existingOrderImages) + count($uploadedImages) > 10) {
                throw ValidationException::withMessages([
                    'pb_images' => 'Maksimal 10 foto PB per produk.',
                ]);
            }

            $catalogProduct = $item->catalogProduct()->lockForUpdate()->first();
            $disk = Storage::disk('public');
            $newOrderImages = [];
            $newCatalogImages = [];

            foreach ($uploadedImages as $uploadedImage) {
                $orderImagePath = $uploadedImage->store('orders/status', 'public');
                if (! is_string($orderImagePath)) {
                    throw new RuntimeException('Foto PB gagal disimpan ke order.');
                }

                $newOrderImages[] = $orderImagePath;

                if ($catalogProduct instanceof Product) {
                    $extension = pathinfo($orderImagePath, PATHINFO_EXTENSION);
                    $catalogImagePath = 'catalog/mockups/'.Str::uuid().($extension !== '' ? '.'.$extension : '');
                    if (! $disk->copy($orderImagePath, $catalogImagePath)) {
                        throw new RuntimeException('Foto PB gagal disalin ke katalog produk.');
                    }

                    $newCatalogImages[] = $catalogImagePath;
                }
            }

            $allOrderImages = [...$existingOrderImages, ...$newOrderImages];
            $item->update([
                'status_images' => $allOrderImages,
                'status_image' => $allOrderImages[0] ?? null,
            ]);

            if ($catalogProduct instanceof Product) {
                $allCatalogImages = [...$catalogProduct->mockupPaths(), ...$newCatalogImages];
                $catalogProduct->update([
                    'mockup' => $allCatalogImages[0] ?? null,
                    'mockups' => $allCatalogImages ?: null,
                ]);
            }

            $order->update(['last_edit' => now()]);
        });

        return back()->with('success', 'Foto PB berhasil ditambahkan ke order dan katalog produk.');
    }

    public function destroyImage(
        Request $request,
        OrderItem $orderItem,
        string $imageRole,
        int $imageIndex,
    ): JsonResponse|RedirectResponse {
        $user = $request->user();
        if ($imageRole === 'pb') {
            abort_unless($user->isSalesWorkflow() && $user->canAccessMenu('orders'), 403);
        } else {
            abort_unless($imageRole === 'pf'
                && $user->isFactoryWorkflow()
                && $user->canAccessMenu('order_products'), 403);
        }

        $pathsToDelete = [];
        DB::transaction(function () use ($orderItem, $imageRole, $imageIndex, &$pathsToDelete): void {
            $order = Order::query()->lockForUpdate()->findOrFail($orderItem->order_id);
            $item = OrderItem::query()->lockForUpdate()->findOrFail($orderItem->id);

            if ($order->status === 'Cancel') {
                throw ValidationException::withMessages([
                    'image' => 'Foto pada order yang dibatalkan tidak dapat dihapus.',
                ]);
            }

            $catalogProduct = $item->catalogProduct()->lockForUpdate()->first();
            if ($imageRole === 'pb') {
                $images = $item->status_evidence_images;
                if (! array_key_exists($imageIndex, $images)) {
                    throw ValidationException::withMessages([
                        'image' => 'Foto PB tidak ditemukan. Muat ulang halaman dan coba lagi.',
                    ]);
                }

                $hasProductionStarted = (int) $item->qty_completed > 0
                    || (int) $item->packed_quantity > 0
                    || (int) $item->factory_shipped_quantity > 0
                    || (int) $item->quality_good_quantity > 0
                    || (int) $item->quality_damaged_quantity > 0
                    || (int) $item->quality_short_quantity > 0
                    || $item->factory_handover_at !== null
                    || $item->activeSubcontractorAssignments()->exists()
                    || $item->pieceworkAssignments()->whereNull('cancelled_at')->exists()
                    || $item->finishingAssignments()->whereNull('completed_at')->whereNull('cancelled_at')->exists();

                $removedImage = $images[$imageIndex];
                $remainingImages = array_values(array_filter(
                    $images,
                    fn (string $image, int $index): bool => $index !== $imageIndex,
                    ARRAY_FILTER_USE_BOTH,
                ));
                $pathsToDelete[] = $removedImage;

                if ($catalogProduct instanceof Product) {
                    $catalogImage = $this->matchingCatalogMockup($catalogProduct->mockupPaths(), $removedImage);
                    $catalogImages = $catalogProduct->mockupPaths();
                    if ($catalogImage === null && isset($catalogImages[$imageIndex])) {
                        $catalogImage = $catalogImages[$imageIndex];
                    }
                    if ($catalogImage !== null) {
                        $remainingCatalogImages = array_values(array_filter(
                            $catalogImages,
                            fn (string $image): bool => $image !== $catalogImage,
                        ));
                        $catalogProduct->update([
                            'mockup' => $remainingCatalogImages[0] ?? null,
                            'mockups' => $remainingCatalogImages ?: null,
                        ]);
                        $pathsToDelete[] = $catalogImage;
                    }
                }

                $updates = [
                    'status_images' => $remainingImages ?: null,
                    'status_image' => $remainingImages[0] ?? null,
                ];
                if ($remainingImages === [] && $item->source !== 'Stock' && ! $hasProductionStarted) {
                    $updates['status'] = 'None';
                    $updates['factory_status'] = 'None';
                } elseif ($remainingImages !== [] && $item->status === 'None' && $item->source !== 'Stock') {
                    $updates['status'] = 'Produksi';
                }

                $item->update($updates);
            } else {
                $catalogImage = $catalogProduct?->factory_mockup;
                $images = $item->factory_drawing_image_paths;
                $removedImage = $images[$imageIndex] ?? ($imageIndex === 0 ? $catalogImage : null);
                if (blank($removedImage)) {
                    throw ValidationException::withMessages([
                        'image' => 'Gambar kerja PF tidak ditemukan. Muat ulang halaman dan coba lagi.',
                    ]);
                }
                $remainingImages = array_values(array_filter(
                    $images,
                    fn (string $image, int $index): bool => $index !== $imageIndex,
                    ARRAY_FILTER_USE_BOTH,
                ));

                $isService = $item->factory_status === 'Service'
                    && (int) $item->quality_damaged_quantity > 0;
                $hasFactoryWorkStarted = (int) $item->qty_completed > 0
                    || (int) $item->packed_quantity > 0
                    || (int) $item->factory_shipped_quantity > 0
                    || $item->factory_handover_at !== null
                    || $item->activeSubcontractorAssignments()->exists()
                    || $item->pieceworkAssignments()->whereNull('cancelled_at')->exists()
                    || $item->finishingAssignments()->whereNull('completed_at')->whereNull('cancelled_at')->exists();

                $pathsToDelete[] = $removedImage;
                if ($catalogProduct instanceof Product && $imageIndex === 0) {
                    $newCatalogImage = $remainingImages !== []
                        ? $this->copyFactoryMockupToCatalog($remainingImages[0])
                        : null;
                    $catalogProduct->update(['factory_mockup' => $newCatalogImage]);
                    if (filled($catalogImage) && $catalogImage !== $newCatalogImage) {
                        $pathsToDelete[] = $catalogImage;
                    }
                }

                $item->update([
                    'factory_drawing_image' => $remainingImages[0] ?? null,
                    'factory_drawing_images' => $remainingImages ?: null,
                    'factory_status' => $remainingImages !== [] || $isService || $hasFactoryWorkStarted
                        ? $item->factory_status
                        : 'None',
                ]);
            }

            $order->update(['last_edit' => now()]);
            $order->synchronizeProductionStatusFromItems();
        });

        foreach (array_unique($pathsToDelete) as $path) {
            $disk = Storage::disk('public');
            if ($disk->exists($path) && ! $disk->delete($path)) {
                throw new RuntimeException('Foto produk gagal dihapus dari penyimpanan.');
            }
        }

        $successMessage = $imageRole === 'pb'
            ? 'Foto PB dihapus dari order dan katalog produk.'
            : 'Gambar PF dihapus dari order dan katalog produk.';

        if ($request->expectsJson() && $imageRole === 'pf') {
            return response()->json($this->factoryItemResponseData($orderItem->fresh(), $successMessage));
        }

        return back()->with('success', $successMessage);
    }

    /**
     * @return array{
     *     item_id: int,
     *     message: string,
     *     factory_drawing_url: ?string,
     *     factory_drawing_urls: list<string>,
     *     factory_drawing_delete_urls: list<string>,
     *     factory_drawing_count: int,
     *     factory_drawing_remaining: int,
     *     factory_drawing_empty_label: string,
     *     factory_status_label: string,
     *     factory_sale_price_label: string,
     *     factory_total_price_label: string
     * }
     */
    private function factoryItemResponseData(OrderItem $item, string $message): array
    {
        $item->loadMissing('catalogProduct:id,factory_mockup,factory_sale_price');
        $factoryImagePaths = $item->factory_drawing_image_paths;
        if ($factoryImagePaths === [] && filled($item->catalogProduct?->factory_mockup)) {
            $factoryImagePaths = [$item->catalogProduct->factory_mockup];
        }
        $factoryImageUrls = array_map(
            fn (string $path): string => asset('storage/'.$path),
            $factoryImagePaths,
        );
        $factorySalePrice = $item->factory_sale_price ?? $item->catalogProduct?->factory_sale_price;
        $hasRequiredFactoryData = $item->source === 'Stock'
            || ($factoryImagePaths !== [] && $factorySalePrice !== null);
        $hasFactoryWorkStarted = (int) $item->overall_qty_completed > 0
            || (int) $item->packed_quantity > 0
            || (int) $item->factory_shipped_quantity > 0
            || $item->factory_handover_at !== null;
        $isNewFactoryItem = ! $hasFactoryWorkStarted
            && ($item->factory_status === 'None'
                || ($item->source !== 'Stock'
                    && ! $hasRequiredFactoryData
                    && in_array($item->factory_status, ['Produksi', 'Siap Produksi'], true)));
        $factoryStatusLabel = $item->source !== 'Stock'
            && $hasRequiredFactoryData
            && ! $hasFactoryWorkStarted
            && in_array($item->factory_status, ['None', 'Siap Produksi'], true)
                ? 'Siap Produksi'
                : ($isNewFactoryItem
                    ? 'New'
                    : ($item->factory_status === 'Ready'
                        ? 'Selesai'
                        : ($item->factory_status === 'None'
                            ? ($item->overall_qty_completed >= (int) $item->qty ? 'Finishing' : 'Produksi')
                            : $item->factory_status)));
        $factorySalePriceLabel = $factorySalePrice !== null
            ? 'Rp '.number_format((float) $factorySalePrice, 0, ',', '.')
            : 'Belum diisi';
        $factoryQuantity = $item->source === 'Stock'
            ? min((int) $item->stock_factory_quantity, (int) $item->qty)
            : (int) $item->qty;

        return [
            'item_id' => $item->id,
            'message' => $message,
            'factory_drawing_url' => $factoryImageUrls[0] ?? null,
            'factory_drawing_urls' => $factoryImageUrls,
            'factory_drawing_delete_urls' => array_map(
                fn (int $imageIndex): string => route('order-products.images.destroy', [$item, 'pf', $imageIndex]),
                array_keys($factoryImagePaths),
            ),
            'factory_drawing_count' => count($factoryImagePaths),
            'factory_drawing_remaining' => max(0, 10 - count($factoryImagePaths)),
            'factory_drawing_empty_label' => $item->factory_status === 'Service'
                ? 'Tidak wajib untuk Service.'
                : 'Belum ada gambar PF.',
            'factory_status_label' => $factoryStatusLabel,
            'factory_sale_price_label' => $factorySalePriceLabel,
            'factory_total_price_label' => $factorySalePrice === null || $factoryQuantity === 0
                ? '—'
                : 'Rp '.number_format((float) $factorySalePrice * $factoryQuantity, 0, ',', '.'),
        ];
    }

    /**
     * @param  list<string>  $catalogImages
     */
    private function matchingCatalogMockup(array $catalogImages, string $orderImage): ?string
    {
        foreach ($catalogImages as $catalogImage) {
            if ($this->imagesMatch($catalogImage, $orderImage)) {
                return $catalogImage;
            }
        }

        return null;
    }

    private function imagesMatch(string $firstPath, string $secondPath): bool
    {
        $disk = Storage::disk('public');
        if (! $disk->exists($firstPath) || ! $disk->exists($secondPath)) {
            return false;
        }

        return hash_equals(
            hash('sha256', $disk->get($firstPath)),
            hash('sha256', $disk->get($secondPath)),
        );
    }

    private function copyFactoryMockupToCatalog(string $factoryDrawingPath): string
    {
        $disk = Storage::disk('public');
        $extension = pathinfo($factoryDrawingPath, PATHINFO_EXTENSION);
        $catalogMockupPath = 'catalog/mockups/'.Str::uuid().($extension !== '' ? '.'.$extension : '');

        if (! $disk->copy($factoryDrawingPath, $catalogMockupPath)) {
            throw new RuntimeException('Mockup PF gagal disalin ke katalog produk.');
        }

        return $catalogMockupPath;
    }

    private function copyCatalogFactoryMockupToOrder(string $catalogMockupPath): string
    {
        $disk = Storage::disk('public');
        if (! $disk->exists($catalogMockupPath)) {
            throw ValidationException::withMessages([
                'factory_drawing_image' => 'Mockup PF di katalog tidak ditemukan. Unggah gambar kerja baru.',
            ]);
        }

        $extension = pathinfo($catalogMockupPath, PATHINFO_EXTENSION);
        $orderDrawingPath = 'orders/factory-drawings/'.Str::uuid().($extension !== '' ? '.'.$extension : '');
        if (! $disk->copy($catalogMockupPath, $orderDrawingPath)) {
            throw new RuntimeException('Mockup PF katalog gagal disalin ke order.');
        }

        return $orderDrawingPath;
    }

    public function recordFactoryShippingCheck(Request $request, OrderItem $orderItem): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->isFactoryWorkflow(), 403);

        $validated = $request->validate([
            'result' => ['required', Rule::in(['Bagus', 'Rusak Kirim', 'Rusak', 'Hancur'])],
            'quantity' => ['required', 'integer', 'min:1'],
            'evidence' => ['nullable', 'required_if:result,Rusak Kirim,Rusak,Hancur', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($request, $orderItem, $validated): void {
            $order = Order::query()->lockForUpdate()->findOrFail($orderItem->order_id);
            $item = OrderItem::query()->lockForUpdate()->findOrFail($orderItem->id);

            if ($order->status === 'Cancel') {
                throw ValidationException::withMessages([
                    'result' => 'Order yang dibatalkan tidak dapat diperiksa pengirimannya.',
                ]);
            }

            $quantity = (int) $validated['quantity'];
            $availableQuantity = (int) $item->packed_quantity;
            if ($quantity > $availableQuantity) {
                throw ValidationException::withMessages([
                    'quantity' => "Jumlah melebihi barang finishing yang menunggu daftar kirim ({$availableQuantity}).",
                ]);
            }

            $item->packed_quantity = max(0, (int) $item->packed_quantity - $quantity);
            $result = $validated['result'];
            $evidencePath = null;
            if ($request->hasFile('evidence')) {
                $evidencePath = $request->file('evidence')->store('order-events/quality', 'public');
            }

            if (in_array($result, ['Bagus', 'Rusak Kirim'], true)) {
                $item->factory_shipped_quantity = (int) $item->factory_shipped_quantity + $quantity;
                $item->status = 'Dalam Perjalanan';
                $item->factory_status = 'Packing';
                $item->factory_handover_at = $item->factory_handover_at ?? now();
            } elseif ($result === 'Rusak') {
                $item->quality_damaged_quantity = (int) $item->quality_damaged_quantity + $quantity;
                $item->status = 'Finishing';
                $item->factory_status = 'Finishing';
            } else {
                $item->quality_damaged_quantity = (int) $item->quality_damaged_quantity + $quantity;
                $item->qty_completed = max(0, (int) $item->qty_completed - $quantity);
                $item->status = 'Produksi';
                $item->factory_status = 'Produksi';
            }

            $item->save();
            $item->synchronizeWorkflowStatuses();
            $item->order->events()->create([
                'order_item_id' => $item->id,
                'type' => 'factory_shipping_checked',
                'title' => 'Hasil pemeriksaan daftar kirim PF',
                'description' => "{$item->product}: {$quantity} unit — {$result}.",
                'occurred_at' => now(),
                'image_path' => $evidencePath,
            ]);
        });

        return back()->with('success', 'Hasil pemeriksaan daftar kirim PF berhasil disimpan.');
    }

    public function recordCustomerShipping(Request $request, OrderItem $orderItem): RedirectResponse
    {
        $user = $request->user();
        abort_unless(
            $user->canAccessUnit(User::UNIT_BALI)
                && (! $user->isOwner() || $user->activeBusinessUnit() === User::UNIT_BALI),
            403,
        );

        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:1'],
        ]);

        DB::transaction(function () use ($orderItem, $validated): void {
            $order = Order::query()->lockForUpdate()->findOrFail($orderItem->order_id);
            $item = OrderItem::query()->lockForUpdate()->findOrFail($orderItem->id);
            $quantity = (int) $validated['quantity'];
            $availableQuantity = $item->customer_shipping_available_quantity;

            if ($order->status === 'Cancel') {
                throw ValidationException::withMessages([
                    'quantity' => 'Order yang dibatalkan tidak dapat dicatat sebagai sudah dikirim.',
                ]);
            }

            if ($quantity > $availableQuantity) {
                throw ValidationException::withMessages([
                    'quantity' => "Jumlah melebihi produk yang siap dikirim ke tamu ({$availableQuantity}).",
                ]);
            }

            $item->customer_shipped_quantity = (int) $item->customer_shipped_quantity + $quantity;
            $item->save();
            $order->events()->create([
                'order_item_id' => $item->id,
                'type' => 'customer_shipped',
                'title' => 'Produk dikirim ke tamu',
                'description' => "{$order->order_id} - {$item->product}: {$quantity} unit dikirim ke tamu.",
                'quantity' => $quantity,
                'occurred_at' => now(),
            ]);
        });

        return back()->with('success', 'Jumlah produk yang dikirim ke tamu berhasil dicatat.');
    }

    public function recordQuality(Request $request, OrderItem $orderItem): RedirectResponse
    {
        $user = $request->user();
        $this->authorizeStockQualityManagement($user);
        $severityRules = $orderItem->source === 'Stock'
            ? ['nullable', 'required_if:result,Rusak', Rule::in(['Ringan', 'Parah'])]
            : ['nullable', Rule::in(['Ringan', 'Parah'])];
        $validated = $request->validate([
            'result' => ['required', Rule::in(['Bagus', 'Rusak', 'Kurang'])],
            'quantity' => ['required', 'integer', 'min:1'],
            'severity' => $severityRules,
            'note' => ['nullable', 'string', 'max:1000'],
            'evidence' => ['nullable', 'required_if:result,Rusak,Kurang', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        DB::transaction(function () use ($orderItem, $validated): void {
            $order = Order::query()->lockForUpdate()->findOrFail($orderItem->order_id);
            $item = OrderItem::query()->lockForUpdate()->findOrFail($orderItem->id);
            $quantity = (int) $validated['quantity'];
            $result = $validated['result'];
            $isStockAtDistribution = $item->source === 'Stock'
                && in_array($item->status, ['Distribusi', 'Produksi'], true)
                && $item->quality_unchecked_quantity > 0;
            $isStockInTransit = $item->source === 'Stock' && $item->status === 'Dalam Perjalanan';
            $isOrderInTransit = $item->source !== 'Stock'
                && in_array($item->status, ['Dalam Perjalanan', 'Proses Kirim'], true);
            $isStockReadinessCheck = $isStockAtDistribution || $isStockInTransit;
            $availableQuantity = $isStockAtDistribution
                ? $item->quality_unchecked_quantity
                : $item->quality_inspection_available_quantity;

            if ($order->status === 'Cancel' || (! $isOrderInTransit && ! $isStockAtDistribution && ! $isStockInTransit)) {
                throw ValidationException::withMessages([
                    'result' => 'Pemeriksaan kualitas hanya tersedia untuk produk Stock di PB atau produk yang sedang dalam perjalanan.',
                ]);
            }

            if ($quantity > $availableQuantity) {
                throw ValidationException::withMessages([
                    'quantity' => 'Jumlah yang diperiksa melebihi produk selesai finishing yang tersedia untuk pemeriksaan.',
                ]);
            }

            if ($result === 'Kurang') {
                $missingQuantity = $isStockAtDistribution
                    ? $item->quality_unchecked_quantity
                    : ($isStockReadinessCheck
                        ? (int) $item->packed_quantity
                        : ($isOrderInTransit
                            ? (int) $item->factory_shipped_quantity
                            : min($item->quality_shortage_available, $availableQuantity)));

                if ($quantity > $missingQuantity) {
                    throw ValidationException::withMessages([
                        'quantity' => "Jumlah kurang melebihi produk yang tidak sedang dikerjakan ({$missingQuantity}).",
                    ]);
                }
            }

            if ($result === 'Bagus') {
                if (! $isStockAtDistribution) {
                    if ($isOrderInTransit) {
                        $item->factory_shipped_quantity = (int) $item->factory_shipped_quantity - $quantity;
                    } else {
                        $item->packed_quantity = (int) $item->packed_quantity - $quantity;
                    }
                }
                $item->quality_good_quantity = (int) $item->quality_good_quantity + $quantity;
                $item->pb_accepted_at = now();
                if ($isStockReadinessCheck && ! $isStockAtDistribution) {
                    $item->quality_damaged_quantity = max(0, (int) $item->quality_damaged_quantity - $quantity);
                }
            } elseif ($result === 'Rusak') {
                if (! $isStockAtDistribution) {
                    if ($isOrderInTransit) {
                        $item->factory_shipped_quantity = (int) $item->factory_shipped_quantity - $quantity;
                    } else {
                        $item->packed_quantity = (int) $item->packed_quantity - $quantity;
                    }
                }
                if ($isStockReadinessCheck) {
                    $item->services()->create([
                        'quantity' => $quantity,
                        'status' => 'Produksi',
                        'severity' => $validated['severity'],
                        'note' => $validated['note'] ?? null,
                    ]);
                }
                $item->quality_damaged_quantity += $quantity;
                if ($item->source !== 'Stock') {
                    $item->qty_completed = max(0, (int) $item->qty_completed - $quantity);
                }
                $item->status = 'Produksi';
                $item->factory_status = 'Service';
            } else {
                if (! $isStockAtDistribution) {
                    if ($isOrderInTransit) {
                        $item->factory_shipped_quantity = max(0, (int) $item->factory_shipped_quantity - $quantity);
                    } else {
                        $item->packed_quantity = max(0, (int) $item->packed_quantity - $quantity);
                    }
                }
                $item->quality_short_quantity = (int) $item->quality_short_quantity + $quantity;
                if ($isStockReadinessCheck && ! $isStockAtDistribution) {
                    $item->quality_damaged_quantity = max(0, (int) $item->quality_damaged_quantity - $quantity);
                }
            }

            if ($isStockReadinessCheck) {
                $hasUnitsAwaitingQuality = $isStockAtDistribution
                    ? $item->quality_unchecked_quantity > 0
                    : (int) $item->packed_quantity > 0;

                if ($result === 'Rusak') {
                    $item->save();
                } elseif ($hasUnitsAwaitingQuality) {
                    if ((int) $item->quality_damaged_quantity > 0) {
                        $item->factory_status = 'Service';
                    }

                    $item->save();
                } elseif ((int) $item->quality_damaged_quantity > 0) {
                    $item->update([
                        'status' => 'Produksi',
                        'factory_status' => 'Service',
                    ]);
                } elseif (
                    (int) $item->quality_good_quantity + (int) $item->quality_short_quantity >= (int) $item->qty
                    && (int) $item->quality_damaged_quantity === 0
                    && (int) $item->packed_quantity === 0
                    && (int) $item->service_quantity === 0
                ) {
                    $item->update([
                        'status' => 'Ready',
                        'factory_status' => 'Ready',
                    ]);
                } else {
                    if ((int) $item->service_quantity > 0 && (int) $item->packed_quantity === 0) {
                        $item->status = 'Distribusi';
                    }

                    $item->save();
                }
            } elseif ($result === 'Rusak' && $item->source !== 'Stock') {
                $item->save();
            } else {
                $item->save();
                $item->synchronizeWorkflowStatuses();
            }

            $order->synchronizeProductionStatusFromItems();
            $order->events()->create([
                'order_item_id' => $item->id,
                'type' => 'item_quality_checked',
                'title' => 'Hasil pemeriksaan kualitas dicatat',
                'description' => "{$order->order_id} - {$item->product}: {$quantity} {$result}"
                    .(filled($validated['severity'] ?? null) ? " ({$validated['severity']})" : '')
                    .(filled($validated['note'] ?? null) ? ' · '.$validated['note'] : ''),
                'image_path' => $this->storeQualityEvidence($validated['evidence'] ?? null),
                'occurred_at' => now(),
            ]);
        });

        return back()->with('success', 'Hasil pemeriksaan kualitas berhasil dicatat.');
    }

    public function recordServiceResult(Request $request, OrderItemService $orderItemService): RedirectResponse
    {
        $user = $request->user();
        $this->authorizeStockQualityManagement($user);
        $validated = $request->validate([
            'result' => ['required', Rule::in(['Bagus', 'Rusak'])],
            'quantity' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:1000'],
            'evidence' => ['nullable', 'required_if:result,Rusak', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        DB::transaction(function () use ($orderItemService, $validated): void {
            $orderItemId = (int) $orderItemService->order_item_id;
            $orderId = OrderItem::query()->whereKey($orderItemId)->value('order_id');
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);
            $item = OrderItem::query()->lockForUpdate()->findOrFail($orderItemId);
            $service = OrderItemService::query()
                ->where('order_item_id', $item->id)
                ->lockForUpdate()
                ->findOrFail($orderItemService->id);
            $quantity = (int) $validated['quantity'];

            if ($order->status === 'Cancel' || $item->source !== 'Stock' || $service->status !== 'Service') {
                throw ValidationException::withMessages([
                    'result' => 'Hasil Service hanya dapat dicatat untuk produk Stock yang masih berstatus Service.',
                ]);
            }

            if ($quantity > (int) $service->quantity) {
                throw ValidationException::withMessages([
                    'quantity' => 'Jumlah yang diproses melebihi produk yang tersedia di Service.',
                ]);
            }

            $remainingQuantity = (int) $service->quantity - $quantity;
            $serviceSeverity = $service->severity;
            $resultingStatus = $validated['result'] === 'Bagus' ? 'Ready' : 'Produksi';
            $service->update([
                'quantity' => $quantity,
                'status' => $resultingStatus,
                'severity' => $validated['result'] === 'Rusak' ? 'Parah' : $serviceSeverity,
            ]);

            if ($remainingQuantity > 0) {
                $item->services()->create([
                    'quantity' => $remainingQuantity,
                    'status' => 'Service',
                    'severity' => $serviceSeverity,
                    'note' => $service->note,
                ]);
            }

            if ($validated['result'] === 'Bagus') {
                $item->quality_good_quantity += $quantity;
                $item->pb_accepted_at = now();
            } else {
                $item->quality_damaged_quantity += $quantity;
                $item->status = 'Produksi';
                $item->factory_status = $this->hasRequiredFactoryProductionData($item)
                    ? 'Siap Produksi'
                    : 'None';
            }

            if ($validated['result'] === 'Bagus') {
                if ((int) $item->quality_damaged_quantity > 0) {
                    $item->status = 'Produksi';
                    $item->factory_status = $this->hasRequiredFactoryProductionData($item)
                        ? 'Siap Produksi'
                        : 'None';
                } elseif (
                    $item->quality_unchecked_quantity === 0
                    && (int) $item->quality_good_quantity + (int) $item->quality_short_quantity >= (int) $item->qty
                    && (int) $item->packed_quantity === 0
                    && (int) $item->service_quantity === 0
                ) {
                    $item->status = 'Ready';
                    $item->factory_status = 'Ready';
                } elseif ((int) $item->packed_quantity > 0) {
                    $item->status = 'Dalam Perjalanan';
                } elseif ($item->quality_unchecked_quantity === 0) {
                    $item->status = 'Distribusi';
                }
            }

            $item->save();
            $order->synchronizeProductionStatusFromItems();
            $order->events()->create([
                'order_item_id' => $item->id,
                'type' => 'item_service_result_recorded',
                'title' => 'Hasil Service produk dicatat',
                'description' => "{$order->order_id} - {$item->product}: {$quantity} {$validated['result']}"
                    .(filled($validated['note'] ?? null) ? ' · '.$validated['note'] : ''),
                'image_path' => $this->storeQualityEvidence($validated['evidence'] ?? null),
                'occurred_at' => now(),
            ]);
        });

        return back()->with('success', 'Hasil Service berhasil dicatat.');
    }

    /**
     * @return list<UploadedFile>
     */
    private function statusPhotosFromRequest(Request $request, string $itemKey): array
    {
        $statusPhotos = $request->file("{$itemKey}.status_images", []);
        $statusPhotos = is_array($statusPhotos) ? $statusPhotos : ($statusPhotos ? [$statusPhotos] : []);
        $legacyStatusPhoto = $request->file("{$itemKey}.status_image");

        if ($legacyStatusPhoto !== null) {
            $statusPhotos[] = $legacyStatusPhoto;
        }

        return array_values(array_filter($statusPhotos));
    }

    /**
     * @param  list<UploadedFile>  $statusPhotos
     * @return list<string>
     */
    private function storeStatusPhotos(array $statusPhotos): array
    {
        return array_values(array_map(
            fn ($statusPhoto): string => $statusPhoto->store('orders/status', 'public'),
            $statusPhotos,
        ));
    }

    private function storeQualityEvidence(?UploadedFile $evidence): ?string
    {
        if ($evidence === null) {
            return null;
        }

        $path = $evidence->store('orders/quality-checks', 'public');
        if (! is_string($path)) {
            throw new RuntimeException('Foto bukti pemeriksaan kualitas gagal disimpan.');
        }

        return $path;
    }

    /**
     * @param  list<string>  $statusImages
     */
    private function deleteStatusImages(array $statusImages): void
    {
        foreach ($statusImages as $statusImage) {
            Storage::disk('public')->delete($statusImage);
        }
    }

    private function authorizeStockQualityManagement(User $user): void
    {
        abort_unless($user->canAccessMenu('order_products') && $user->canAccessUnit(User::UNIT_BALI), 403);
        abort_unless(! $user->isOwner() || $user->activeBusinessUnit() === User::UNIT_BALI, 404);
    }

    private function hasRequiredFactoryProductionData(OrderItem $item): bool
    {
        return $item->source === 'Stock'
            || ($item->factory_drawing_image_paths !== []
                && $item->factory_sale_price !== null);
    }

    /**
     * @return list<string>
     */
    private function queueStatusesFor(User $user): array
    {
        if ($user->isOwner()) {
            return $user->activeBusinessUnit() === User::UNIT_FACTORY
                ? ['None', 'Service', 'Siap Produksi', 'Produksi', 'Proses Kirim', 'Distribusi', 'Finishing', 'Packing']
                : ['Dalam Perjalanan', 'Proses Kirim', 'Distribusi'];
        }

        $statuses = [];

        if ($user->canAccessUnit(User::UNIT_BALI)) {
            $statuses = array_merge($statuses, ['Dalam Perjalanan', 'Proses Kirim', 'Distribusi']);
        }

        if ($user->canAccessUnit(User::UNIT_FACTORY)) {
            $statuses = array_merge($statuses, ['None', 'Service', 'Siap Produksi', 'Produksi', 'Proses Kirim', 'Distribusi', 'Finishing', 'Packing']);
        }

        return array_values(array_unique($statuses));
    }

    /**
     * @return list<string>
     */
    private function editableStatusesFor(User $user): array
    {
        if ($user->isFactoryWorkflow()) {
            return ['Service', 'Siap Produksi', 'Produksi', 'Proses Kirim', 'Distribusi', 'Finishing', 'Packing'];
        }

        if ($user->isOwner()) {
            return ['None', 'Produksi', 'Proses Kirim', 'Distribusi'];
        }

        if ($user->isSalesWorkflow() && ! $user->isOwner()) {
            return ['Dalam Perjalanan', 'Distribusi', 'Ready'];
        }

        return self::PRODUCT_STATUSES;
    }

    private function applyStockPendingQualityFilter(Builder $query): Builder
    {
        return $query->where('source', 'Stock')
            ->where('status', 'Produksi')
            ->where('quality_damaged_quantity', '>', 0)
            ->where(function (Builder $pendingQuery): void {
                $pendingQuery->whereRaw(
                    "order_items.qty > COALESCE(order_items.quality_good_quantity, 0) + COALESCE(order_items.quality_damaged_quantity, 0) + COALESCE(order_items.quality_short_quantity, 0) + COALESCE((SELECT SUM(order_item_services.quantity) FROM order_item_services WHERE order_item_services.order_item_id = order_items.id AND order_item_services.status = 'Service'), 0)",
                )->orWhereHas('services', fn (Builder $serviceQuery) => $serviceQuery->where('status', 'Service'));
            });
    }

    private function normalizeMoney(Request $request, string $field): void
    {
        $value = $request->input($field);
        if (! is_string($value)) {
            return;
        }

        $value = trim($value);
        if (preg_match('/\A\d{1,3}(?:,\d{3})+(?:\.\d{1,2})?\z/', $value) === 1) {
            $request->merge([$field => str_replace(',', '', $value)]);
        }
    }
}
