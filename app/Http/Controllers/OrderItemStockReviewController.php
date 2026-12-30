<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductStock;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OrderItemStockReviewController extends Controller
{
    public function factory(Request $request, OrderItem $orderItem): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->isFactoryWorkflow() && $user->canAccessMenu('order_products'), 403);

        return $this->reviewStockAvailability($request, $orderItem, $user);
    }

    public function respond(Request $request, OrderItem $orderItem): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->isSalesWorkflow() && $user->canAccessMenu('orders'), 403);

        return $this->respondToStockProposal($request, $orderItem, $user);
    }

    private function reviewStockAvailability(Request $request, OrderItem $orderItem, User $user): RedirectResponse
    {
        $action = (string) $request->input('action');
        $validated = $request->validate([
            'action' => ['required', Rule::in(['confirm', 'decline'])],
            'available_quantity' => [
                Rule::requiredIf($action === 'confirm'),
                'nullable',
                'integer',
                'min:0',
                'max:1000000',
            ],
        ]);

        DB::transaction(function () use ($orderItem, $user, $validated): void {
            $initialItem = OrderItem::query()->findOrFail($orderItem->id);
            $order = Order::query()->lockForUpdate()->findOrFail($initialItem->order_id);
            $item = OrderItem::query()
                ->where('order_id', $order->id)
                ->lockForUpdate()
                ->findOrFail($initialItem->id);

            if (
                $order->is_stock_order
                || $order->status === 'Cancel'
                || $item->source !== 'Stock'
                || $item->stock_review_status !== OrderItem::STOCK_REVIEW_PENDING_FACTORY
            ) {
                throw ValidationException::withMessages([
                    'action' => 'Permintaan konfirmasi stok ini sudah diproses atau tidak lagi aktif.',
                ]);
            }

            $availableQuantity = $validated['action'] === 'confirm'
                ? (int) $validated['available_quantity']
                : 0;

            if ($availableQuantity > (int) $item->qty) {
                throw ValidationException::withMessages([
                    'available_quantity' => 'Jumlah stok fisik tidak boleh melebihi jumlah yang diminta PB.',
                ]);
            }

            if ($availableQuantity === 0) {
                $item->update([
                    'stock_review_status' => OrderItem::STOCK_REVIEW_PENDING_BALI,
                    'stock_confirmed_quantity' => 0,
                ]);
                $order->events()->create([
                    'order_item_id' => $item->id,
                    'type' => 'stock_review_proposed',
                    'title' => 'PF tidak menemukan Stock; menunggu keputusan PB',
                    'description' => "{$order->order_id} - {$item->product}: PF tidak menemukan Stock fisik. Menunggu PB menerima atau menolak saran produksi.",
                    'occurred_at' => now(),
                ]);

                return;
            }

            $balances = ProductStock::query()
                ->where('product_id', $item->product_id)
                ->whereIn('business_unit', [User::UNIT_BALI, User::UNIT_FACTORY])
                ->where('stock_stage', $item->stock_stage)
                ->orderBy('business_unit')
                ->lockForUpdate()
                ->get()
                ->keyBy('business_unit');
            $recordedQuantity = (int) $balances->sum('quantity');

            if ($availableQuantity > $recordedQuantity) {
                throw ValidationException::withMessages([
                    'available_quantity' => "Jumlah stok yang dikonfirmasi melebihi catatan stok ({$recordedQuantity} unit). Catat stok terlebih dahulu.",
                ]);
            }

            $baliQuantity = min(
                (int) ($balances->get(User::UNIT_BALI)?->quantity ?? 0),
                $availableQuantity,
            );
            $factoryQuantity = $availableQuantity - $baliQuantity;

            if ($baliQuantity > 0) {
                $balances->get(User::UNIT_BALI)->decrement(
                    'quantity',
                    $baliQuantity,
                    ['updated_by_id' => $user->id],
                );
            }
            if ($factoryQuantity > 0) {
                $balances->get(User::UNIT_FACTORY)->decrement(
                    'quantity',
                    $factoryQuantity,
                    ['updated_by_id' => $user->id],
                );
            }

            $fullQuantityConfirmed = $availableQuantity === (int) $item->qty;
            $item->update([
                'stock_review_status' => $fullQuantityConfirmed
                    ? OrderItem::STOCK_REVIEW_APPROVED
                    : OrderItem::STOCK_REVIEW_PENDING_BALI,
                'stock_confirmed_quantity' => $availableQuantity,
                'stock_business_unit' => $baliQuantity > 0 && $factoryQuantity > 0
                    ? 'mixed'
                    : ($factoryQuantity > 0 ? User::UNIT_FACTORY : User::UNIT_BALI),
                'stock_bali_quantity' => $baliQuantity,
                'stock_factory_quantity' => $factoryQuantity,
                'status' => $fullQuantityConfirmed ? 'Distribusi' : $item->status,
                'factory_handover_at' => $fullQuantityConfirmed ? now() : $item->factory_handover_at,
            ]);

            $order->events()->create([
                'order_item_id' => $item->id,
                'type' => $fullQuantityConfirmed ? 'stock_review_approved' : 'stock_review_proposed',
                'title' => $fullQuantityConfirmed
                    ? 'Stok dikonfirmasi PF'
                    : 'Konfirmasi jumlah stok dikirim ke PB',
                'description' => $fullQuantityConfirmed
                    ? "{$order->order_id} - {$item->product}: PF mengonfirmasi seluruh {$availableQuantity} unit tersedia."
                    : "{$order->order_id} - {$item->product}: PF mengonfirmasi {$availableQuantity} dari {$item->qty} unit. Menunggu keputusan PB untuk sisa stok.",
                'occurred_at' => now(),
            ]);

            if ($fullQuantityConfirmed) {
                $order->synchronizeProductionStatusFromItems();
            }
        });

        return back()->with('success', 'Konfirmasi jumlah stok berhasil disimpan.');
    }

    private function respondToStockProposal(Request $request, OrderItem $orderItem, User $user): RedirectResponse
    {
        $decision = (string) $request->input('decision');
        $validated = $request->validate([
            'decision' => ['required', Rule::in(['accept', 'reject'])],
            'produce_remainder' => ['nullable', 'boolean'],
        ]);

        DB::transaction(function () use ($orderItem, $user, $validated): void {
            $initialItem = OrderItem::query()->findOrFail($orderItem->id);
            $order = Order::query()->lockForUpdate()->findOrFail($initialItem->order_id);
            $item = OrderItem::query()
                ->where('order_id', $order->id)
                ->lockForUpdate()
                ->findOrFail($initialItem->id);

            if (
                $order->is_stock_order
                || $order->status === 'Cancel'
                || $item->source !== 'Stock'
                || $item->stock_review_status !== OrderItem::STOCK_REVIEW_PENDING_BALI
            ) {
                throw ValidationException::withMessages([
                    'decision' => 'Konfirmasi stok PF ini sudah diputuskan atau tidak lagi aktif.',
                ]);
            }

            $requestedQuantity = (int) $item->qty;
            $confirmedQuantity = (int) $item->stock_confirmed_quantity;
            $remainderQuantity = $requestedQuantity - $confirmedQuantity;

            if ($validated['decision'] === 'reject') {
                $this->restoreReservedStock($item, $user);
                $item->update([
                    'qty' => 0,
                    'status' => 'Cancel',
                    'factory_status' => 'Cancel',
                    'stock_review_status' => OrderItem::STOCK_REVIEW_DECLINED,
                    'stock_confirmed_quantity' => 0,
                    'stock_business_unit' => null,
                    'stock_bali_quantity' => 0,
                    'stock_factory_quantity' => 0,
                ]);
                $order->update([
                    'total_order' => max(0, (float) $order->total_order - ((float) $item->price * $requestedQuantity)),
                ]);
                $order->events()->create([
                    'order_item_id' => $item->id,
                    'type' => 'stock_review_rejected_by_bali',
                    'title' => 'PB menolak stok yang dikonfirmasi PF',
                    'description' => "{$order->order_id} - {$item->product}: PB menolak {$confirmedQuantity} unit; item dibatalkan.",
                    'occurred_at' => now(),
                ]);
                $order->synchronizeProductionStatusFromItems();

                return;
            }

            if ($confirmedQuantity === 0) {
                $this->moveItemToRegularOrder($order, $item);
                $order->events()->create([
                    'order_item_id' => $item->id,
                    'type' => 'stock_review_order_accepted',
                    'title' => 'PB menerima saran produksi setelah Stock tidak ditemukan',
                    'description' => "{$order->order_id} - {$item->product}: PB menerima saran untuk memproses {$requestedQuantity} unit sebagai Order.",
                    'occurred_at' => now(),
                ]);

                return;
            }

            $produceRemainder = (bool) ($validated['produce_remainder'] ?? false);
            $item->update([
                'qty' => $confirmedQuantity,
                'status' => 'Distribusi',
                'factory_status' => 'None',
                'stock_review_status' => OrderItem::STOCK_REVIEW_APPROVED,
                'factory_handover_at' => now(),
            ]);

            if ($produceRemainder && $remainderQuantity > 0) {
                $this->createProductionRemainder($order, $item, $remainderQuantity);
            } elseif ($remainderQuantity > 0) {
                $order->update([
                    'total_order' => max(0, (float) $order->total_order - ((float) $item->price * $remainderQuantity)),
                ]);
            }

            $order->events()->create([
                'order_item_id' => $item->id,
                'type' => 'stock_review_approved_by_bali',
                'title' => $produceRemainder
                    ? 'PB menerima stok dan meneruskan sisa ke produksi'
                    : 'PB menerima stok; sisa jumlah tidak diperlukan',
                'description' => "{$order->order_id} - {$item->product}: PB menerima {$confirmedQuantity} unit stok."
                    .($produceRemainder && $remainderQuantity > 0
                        ? " {$remainderQuantity} unit dibuat sebagai produk Order."
                        : ($remainderQuantity > 0 ? " {$remainderQuantity} unit tidak dilanjutkan." : '')),
                'occurred_at' => now(),
            ]);
            $order->synchronizeProductionStatusFromItems();
        });

        return back()->with('success', 'Keputusan PB atas jumlah stok berhasil disimpan.');
    }

    private function moveItemToRegularOrder(Order $order, OrderItem $item): void
    {
        $hasPbMockup = $item->status_evidence_images !== [];
        $status = $hasPbMockup ? 'Produksi' : 'None';
        $factoryStatus = $status === 'Produksi'
            && filled($item->factory_drawing_image)
            && $item->factory_sale_price !== null
            ? 'Siap Produksi'
            : 'None';

        $item->update([
            'source' => 'Order',
            'stock_stage' => ProductStock::STAGE_FINISHED,
            'stock_review_status' => OrderItem::STOCK_REVIEW_DECLINED,
            'stock_confirmed_quantity' => 0,
            'stock_business_unit' => null,
            'stock_bali_quantity' => 0,
            'stock_factory_quantity' => 0,
            'status' => $status,
            'factory_status' => $factoryStatus,
            'factory_handover_at' => null,
        ]);

        $order->synchronizeProductionStatusFromItems();
    }

    private function restoreReservedStock(OrderItem $item, User $user): void
    {
        foreach ([
            User::UNIT_BALI => (int) $item->stock_bali_quantity,
            User::UNIT_FACTORY => (int) $item->stock_factory_quantity,
        ] as $unit => $quantity) {
            if ($quantity === 0) {
                continue;
            }

            $stock = ProductStock::query()
                ->where('product_id', $item->product_id)
                ->where('business_unit', $unit)
                ->where('stock_stage', $item->stock_stage)
                ->lockForUpdate()
                ->first();

            if ($stock === null) {
                throw ValidationException::withMessages([
                    'decision' => 'Stok yang ditahan tidak ditemukan sehingga keputusan tidak dapat disimpan.',
                ]);
            }

            $stock->increment('quantity', $quantity, ['updated_by_id' => $user->id]);
        }
    }

    private function createProductionRemainder(Order $order, OrderItem $stockItem, int $quantity): void
    {
        $hasPbMockup = $stockItem->status_evidence_images !== [];
        $status = $hasPbMockup ? 'Produksi' : 'None';
        $factoryStatus = $status === 'Produksi'
            && filled($stockItem->factory_drawing_image)
            && $stockItem->factory_sale_price !== null
            ? 'Siap Produksi'
            : 'None';

        $order->items()->create([
            'product' => $stockItem->product,
            'product_id' => $stockItem->product_id,
            'sku' => $stockItem->sku,
            'dimensions' => $stockItem->dimensions,
            'category_id' => $stockItem->category_id,
            'qty' => $quantity,
            'price' => $stockItem->price,
            'color' => $stockItem->color,
            'source' => 'Order',
            'stock_stage' => ProductStock::STAGE_FINISHED,
            'status' => $status,
            'factory_status' => $factoryStatus,
            'image' => $stockItem->image,
            'status_image' => $stockItem->status_image,
            'status_images' => $stockItem->status_images,
            'factory_drawing_image' => $stockItem->factory_drawing_image,
            'factory_drawing_images' => $stockItem->factory_drawing_image_paths ?: null,
            'factory_sale_price' => $stockItem->factory_sale_price,
        ]);
    }
}
