<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductStock;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;

class ProductStockController extends Controller
{
    public function sendRawStockToFinishing(Request $request, Product $product): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->canAccessMenu('product_stock')
            && $user->canAccessUnit(User::UNIT_FACTORY)
            && $user->activeBusinessUnit() === User::UNIT_FACTORY, 403);
        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
        ]);

        DB::transaction(function () use ($product, $user, $validated): void {
            $lockedProduct = Product::query()->lockForUpdate()->findOrFail($product->id);
            $rawStock = ProductStock::query()
                ->where('product_id', $lockedProduct->id)
                ->where('business_unit', User::UNIT_FACTORY)
                ->where('stock_stage', ProductStock::STAGE_RAW)
                ->lockForUpdate()
                ->first();
            $quantity = (int) $validated['quantity'];
            if ($rawStock === null || (int) $rawStock->quantity < $quantity) {
                throw ValidationException::withMessages([
                    'quantity' => 'Jumlah melebihi saldo stok mentah PF yang tersedia.',
                ]);
            }

            $orderIds = Order::query()->where('is_stock_order', true)->lockForUpdate()->pluck('order_id');
            $sequence = $orderIds->reduce(function (int $highest, string $orderId): int {
                return preg_match('/^STOCK(\d+)$/', $orderId, $matches) === 1
                    ? max($highest, (int) $matches[1])
                    : $highest;
            }, 0) + 1;
            $order = Order::create([
                'order_id' => 'STOCK'.$sequence,
                'guest_name' => 'Stok Internal PF',
                'total_order' => 0,
                'paid_amount' => 0,
                'deadline' => null,
                'last_edit' => now(),
                'status' => 'Finishing',
                'note' => 'Stok mentah PF dialokasikan ke finishing Borongan.',
                'is_stock_order' => true,
            ]);
            $order->items()->create([
                'product' => $lockedProduct->name,
                'product_id' => $lockedProduct->id,
                'sku' => $lockedProduct->sku,
                'category_id' => $lockedProduct->category_id,
                'qty' => $quantity,
                'qty_completed' => $quantity,
                'borongan_finished_quantity' => 0,
                'price' => 0,
                'dimensions' => $lockedProduct->dimensions,
                'source' => 'Order',
                'status' => 'Finishing',
                'factory_status' => 'Finishing',
                'factory_drawing_image' => $lockedProduct->factory_mockup,
                'factory_sale_price' => $lockedProduct->factory_sale_price,
                'stock_stage' => ProductStock::STAGE_RAW,
                'stock_added_quantity' => 0,
                'stock_reserved_quantity' => $quantity,
            ]);
            $rawStock->update([
                'quantity' => (int) $rawStock->quantity - $quantity,
                'updated_by_id' => $user->id,
            ]);
        });

        return back()->with('success', "{$validated['quantity']} unit stok mentah dipindahkan ke order finishing Borongan.");
    }

    public function index(Request $request): View
    {
        $user = $request->user();
        $unit = $user->activeBusinessUnit();
        abort_unless(
            $user->canAccessMenu('product_stock')
                && $unit !== null
                && $user->canAccessUnit($unit),
            403,
        );

        $showAllProducts = $request->query('availability') === 'all';
        $priceColumn = $unit === User::UNIT_BALI ? 'price' : 'factory_sale_price';
        $products = Product::query()
            ->select(['id', 'name', 'sku', 'image', 'category_id', 'dimensions', $priceColumn])
            ->when(! $showAllProducts, fn ($query) => $query->whereHas(
                'stockBalances',
                fn ($stockQuery) => $stockQuery->where('quantity', '>', 0),
            ))
            ->with([
                'category:id,name',
                'stockBalances' => fn ($query) => $query->whereIn('business_unit', [
                    User::UNIT_BALI,
                    User::UNIT_FACTORY,
                ]),
            ])
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString();

        return view('product-stock.index', [
            'products' => $products,
            'showAllProducts' => $showAllProducts,
            'showBaliPrice' => $unit === User::UNIT_BALI,
            'showFactoryPrice' => $unit === User::UNIT_FACTORY,
        ]);
    }

    public function updateImage(Request $request, Product $product): RedirectResponse
    {
        $user = $request->user();
        $unit = $user->activeBusinessUnit();
        abort_unless(
            $user->canAccessMenu('product_stock')
                && $unit !== null
                && $user->canAccessUnit($unit),
            403,
        );

        $validated = $request->validate([
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);
        $uploadedImage = $validated['image'];
        if (! $uploadedImage instanceof UploadedFile) {
            throw new RuntimeException('Foto produk gagal divalidasi.');
        }

        $previousImagePath = null;
        DB::transaction(function () use ($product, $uploadedImage, &$previousImagePath): void {
            $lockedProduct = Product::query()->lockForUpdate()->findOrFail($product->id);
            $imagePath = $uploadedImage->store('catalog/products', 'public');
            if (! is_string($imagePath)) {
                throw new RuntimeException('Foto produk gagal disimpan.');
            }

            $previousImagePath = $lockedProduct->image;
            $lockedProduct->update(['image' => $imagePath]);
        });

        if (
            $previousImagePath !== null
            && str_starts_with($previousImagePath, 'catalog/products/')
            && Storage::disk('public')->exists($previousImagePath)
            && ! Storage::disk('public')->delete($previousImagePath)
        ) {
            throw new RuntimeException('Foto produk lama gagal dihapus.');
        }

        return back()->with('success', 'Foto produk berhasil diperbarui.');
    }

    public function transfer(Request $request, Product $product): RedirectResponse
    {
        $user = $request->user();
        $unit = $user->activeBusinessUnit();
        abort_unless(
            $user->canAccessMenu('product_stock')
                && $unit !== null
                && $user->canAccessUnit($unit),
            403,
        );

        $validated = $request->validate([
            'source_business_unit' => ['required', 'in:bali,factory'],
            'destination_business_unit' => ['required', 'in:bali,factory'],
            'stock_stage' => ['nullable', 'in:raw,finished'],
            'destination_stock_stage' => ['nullable', 'in:raw,finished'],
            'quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
        ]);
        $sourceStockStage = $validated['stock_stage'] ?? ProductStock::STAGE_FINISHED;
        $destinationStockStage = $validated['destination_stock_stage'] ?? $sourceStockStage;
        if (
            $validated['source_business_unit'] === $validated['destination_business_unit']
            && $sourceStockStage === $destinationStockStage
        ) {
            throw ValidationException::withMessages([
                'destination_stock_stage' => 'Pilih lokasi atau kondisi stok tujuan yang berbeda.',
            ]);
        }

        DB::transaction(function () use ($product, $user, $validated, $sourceStockStage, $destinationStockStage): void {
            $lockedProduct = Product::query()->lockForUpdate()->findOrFail($product->id);
            if ($lockedProduct->factory_sale_price === null) {
                throw ValidationException::withMessages([
                    'quantity' => 'Isi harga Factory di katalog sebelum memindahkan stok produk.',
                ]);
            }

            $source = ProductStock::query()
                ->where('product_id', $lockedProduct->id)
                ->where('business_unit', $validated['source_business_unit'])
                ->where('stock_stage', $sourceStockStage)
                ->lockForUpdate()
                ->first();
            $quantity = (int) $validated['quantity'];
            if ($source === null || (int) $source->quantity < $quantity) {
                $sourceLabel = $validated['source_business_unit'] === User::UNIT_FACTORY ? 'Factory' : 'Bali';
                $availableQuantity = (int) ($source?->quantity ?? 0);

                throw ValidationException::withMessages([
                    'quantity' => "Saldo stok {$sourceLabel} hanya {$availableQuantity} unit; jumlah yang diminta {$quantity} unit.",
                ]);
            }

            $destination = ProductStock::query()
                ->where('product_id', $lockedProduct->id)
                ->where('business_unit', $validated['destination_business_unit'])
                ->where('stock_stage', $destinationStockStage)
                ->lockForUpdate()
                ->first();
            $destinationQuantity = (int) ($destination?->quantity ?? 0);
            if ($destinationQuantity + $quantity > 1000000) {
                throw ValidationException::withMessages([
                    'quantity' => 'Jumlah stok pada lokasi tujuan tidak boleh melebihi 1.000.000 unit.',
                ]);
            }

            $source->update([
                'quantity' => (int) $source->quantity - $quantity,
                'updated_by_id' => $user->id,
            ]);

            if ($destination === null) {
                ProductStock::create([
                    'product_id' => $lockedProduct->id,
                    'business_unit' => $validated['destination_business_unit'],
                    'stock_stage' => $destinationStockStage,
                    'quantity' => $quantity,
                    'updated_by_id' => $user->id,
                ]);

                return;
            }

            $destination->update([
                'quantity' => $destinationQuantity + $quantity,
                'updated_by_id' => $user->id,
            ]);
        });

        return back()->with('success', "Stok {$product->name} berhasil dipindahkan.");
    }
}
