<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Color;
use App\Models\Product;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use RuntimeException;

class ProductController extends Controller
{
    public function index(Request $request): View
    {
        $stockFilter = $request->query('stock', 'all');
        if (! in_array($stockFilter, ['all', 'available', 'empty'], true)) {
            $stockFilter = 'all';
        }

        $products = Product::query()
            ->with(['category:id,name', 'stockBalances'])
            ->when($stockFilter === 'available', fn ($query) => $query->whereHas(
                'stockBalances',
                fn ($stockQuery) => $stockQuery->where('quantity', '>', 0),
            ))
            ->when($stockFilter === 'empty', fn ($query) => $query->whereDoesntHave(
                'stockBalances',
                fn ($stockQuery) => $stockQuery->where('quantity', '>', 0),
            ))
            ->orderBy('name')
            ->paginate(20)
            ->withQueryString();

        return view('products.index', [
            'products' => $products,
            'showFactorySalePrice' => $request->user()->isOwner(),
            'stockFilter' => $stockFilter,
        ]);
    }

    public function create(Request $request): View
    {
        return view('products.create', [
            ...$this->formData(),
            'showFactorySalePrice' => $request->user()->isOwner(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->normalizePrice($request);
        if ($request->user()->isOwner()) {
            $this->normalizeFactorySalePrice($request);
        }
        $this->normalizeDimensions($request);
        $rules = $this->validationRules();
        if (! $request->user()->isOwner()) {
            unset($rules['factory_sale_price']);
        }
        $validated = $request->validate($rules);
        $assets = $this->storeProductAssets($request);
        $sku = trim((string) ($validated['sku'] ?? ''));

        Product::create([
            'name' => trim($validated['name']),
            'sku' => $sku === '' ? null : $sku,
            'category_id' => $validated['category_id'],
            'price' => $validated['price'],
            'factory_sale_price' => $request->user()->isOwner()
                ? ($validated['factory_sale_price'] ?? null)
                : null,
            'dimensions' => $validated['dimensions'],
            'colors' => $this->normalizeColors($validated['colors'] ?? []),
            'image' => $assets['image'],
            'mockup' => $assets['mockups'][0] ?? null,
            'mockups' => $assets['mockups'] ?: null,
            'factory_mockup' => $assets['factory_mockup'],
        ]);

        return redirect()
            ->route('products.index')
            ->with('success', 'Produk katalog berhasil ditambahkan.');
    }

    public function storeFromProductStock(Request $request): RedirectResponse
    {
        $user = $request->user();
        $unit = $user->activeBusinessUnit();
        abort_unless(
            $user->canAccessMenu('product_stock')
                && in_array($unit, [User::UNIT_FACTORY, User::UNIT_BALI], true)
                && $user->canAccessUnit($unit),
            403,
        );

        $priceField = $unit === User::UNIT_FACTORY ? 'factory_sale_price' : 'price';
        if ($priceField === 'price') {
            $this->normalizePrice($request);
        } else {
            $this->normalizeFactorySalePrice($request);
        }
        $this->normalizeDimensions($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'dimensions' => ['required', 'string', 'max:100', 'regex:'.Product::DIMENSIONS_PATTERN],
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'mockups' => ['nullable', 'array', 'max:1'],
            'mockups.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'factory_mockup' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            $priceField => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999999.99'],
        ], [
            'image.required' => 'Unggah foto utama produk.',
        ]);
        $assets = $this->storeProductAssets($request);

        Product::create([
            'name' => trim($validated['name']),
            'sku' => null,
            'category_id' => null,
            'price' => $validated['price'] ?? null,
            'factory_sale_price' => $unit === User::UNIT_FACTORY
                ? ($validated['factory_sale_price'] ?? null)
                : null,
            'dimensions' => $validated['dimensions'],
            'colors' => [],
            'image' => $assets['image'],
            'mockup' => $assets['mockups'][0] ?? null,
            'mockups' => $assets['mockups'] ?: null,
            'factory_mockup' => $assets['factory_mockup'],
        ]);

        return redirect()
            ->route('product-stock.index', ['availability' => 'all'])
            ->with('success', 'Produk berhasil ditambahkan ke katalog tanpa menambah stok.');
    }

    public function edit(Request $request, Product $product): View
    {
        return view('products.edit', [
            ...$this->formData(),
            'product' => $product,
            'showFactorySalePrice' => $request->user()->isOwner(),
        ]);
    }

    public function show(Request $request, Product $product): View
    {
        $product->load(['category:id,name', 'stockBalances']);
        $fromProductStock = $request->routeIs('product-stock.products.show');

        return view('products.show', [
            'product' => $product,
            'showFactorySalePrice' => $request->user()->isOwner(),
            'fromProductStock' => $fromProductStock,
        ]);
    }

    public function update(Request $request, Product $product): RedirectResponse
    {
        $this->normalizePrice($request);
        if ($request->user()->isOwner()) {
            $this->normalizeFactorySalePrice($request);
        }
        $this->normalizeDimensions($request);
        $rules = $this->validationRules();
        $rules['mockups'] = ['prohibited'];
        $rules['factory_mockup'] = ['prohibited'];
        if (! $request->user()->isOwner()) {
            unset($rules['factory_sale_price']);
        }
        $validated = $request->validate($rules, [
            'mockups.prohibited' => 'Gambar 1 hanya dapat diubah melalui detail order.',
            'factory_mockup.prohibited' => 'Gambar 2 hanya dapat diubah melalui detail order.',
        ]);
        $imagePath = $product->image;
        $previousImagePath = null;
        $mockupPaths = $product->mockupPaths();
        $previousMockupPaths = [];
        $factoryMockupPath = $product->factory_mockup;
        $previousFactoryMockupPath = null;
        $sku = trim((string) ($validated['sku'] ?? ''));

        if ($request->hasFile('image')) {
            $imagePath = $request->file('image')->store('catalog/products', 'public');
            if (! is_string($imagePath)) {
                throw new RuntimeException('Foto produk gagal disimpan.');
            }

            $previousImagePath = $product->image;
        }

        if ($request->hasFile('mockups')) {
            $previousMockupPaths = $product->mockupPaths();
            $mockupPaths = $this->storeMockups($this->mockupFilesFromRequest($request));
        }

        if ($request->hasFile('factory_mockup')) {
            $previousFactoryMockupPath = $product->factory_mockup;
            $factoryMockupPath = $this->storeFactoryMockup($request);
        }

        $product->update([
            'name' => trim($validated['name']),
            'sku' => array_key_exists('sku', $validated)
                ? ($sku === '' ? null : $sku)
                : $product->sku,
            'category_id' => $validated['category_id'],
            'price' => $validated['price'],
            'factory_sale_price' => $request->user()->isOwner()
                && array_key_exists('factory_sale_price', $validated)
                ? $validated['factory_sale_price']
                : $product->factory_sale_price,
            'dimensions' => $validated['dimensions'],
            'colors' => $this->normalizeColors($validated['colors'] ?? []),
            'image' => $imagePath,
            'mockup' => $mockupPaths[0] ?? null,
            'mockups' => $mockupPaths ?: null,
            'factory_mockup' => $factoryMockupPath,
        ]);

        if ($previousImagePath !== null) {
            Storage::disk('public')->delete($previousImagePath);
        }

        foreach ($previousMockupPaths as $previousMockupPath) {
            Storage::disk('public')->delete($previousMockupPath);
        }

        if ($previousFactoryMockupPath !== null) {
            Storage::disk('public')->delete($previousFactoryMockupPath);
        }

        return redirect()
            ->route('products.index')
            ->with('success', 'Produk katalog berhasil diperbarui.');
    }

    public function destroy(Product $product): RedirectResponse
    {
        $imagePath = $product->image;
        $mockupPaths = $product->mockupPaths();
        $factoryMockupPath = $product->factory_mockup;
        $product->delete();

        if ($imagePath !== null) {
            Storage::disk('public')->delete($imagePath);
        }

        foreach ($mockupPaths as $mockupPath) {
            Storage::disk('public')->delete($mockupPath);
        }

        if ($factoryMockupPath !== null) {
            Storage::disk('public')->delete($factoryMockupPath);
        }

        return redirect()
            ->route('products.index')
            ->with('success', 'Produk katalog berhasil dihapus.');
    }

    /**
     * @return array{categories: \Illuminate\Database\Eloquent\Collection<int, Category>, colors: Collection<int, string>}
     */
    private function formData(): array
    {
        return [
            'categories' => Category::query()->orderBy('name')->get(['id', 'name']),
            'colors' => Color::query()->orderBy('name')->pluck('name'),
        ];
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function validationRules(): array
    {
        return [
            'name' => [
                'required',
                'string',
                'max:255',
            ],
            'sku' => ['nullable', 'string', 'max:100'],
            'category_id' => ['required', 'integer', 'exists:categories,id'],
            'price' => ['required', 'numeric', 'min:0'],
            'factory_sale_price' => ['nullable', 'numeric', 'min:0'],
            'dimensions' => ['required', 'string', 'max:100', 'regex:'.Product::DIMENSIONS_PATTERN],
            'colors' => ['nullable', 'array', 'max:2'],
            'colors.*' => ['nullable', 'string', 'max:255'],
            'image' => ['nullable', 'image', 'max:5120'],
            'mockups' => ['nullable', 'array', 'max:10'],
            'mockups.*' => ['image', 'max:5120'],
            'factory_mockup' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ];
    }

    private function storeFactoryMockup(Request $request): ?string
    {
        if (! $request->hasFile('factory_mockup')) {
            return null;
        }

        $factoryMockupPath = $request->file('factory_mockup')->store('catalog/mockups', 'public');
        if (! is_string($factoryMockupPath)) {
            throw new RuntimeException('Mockup PF gagal disimpan ke katalog.');
        }

        return $factoryMockupPath;
    }

    /**
     * @return array{image: ?string, mockups: list<string>, factory_mockup: ?string}
     */
    private function storeProductAssets(Request $request): array
    {
        $mockupPaths = $this->storeMockups($this->mockupFilesFromRequest($request));
        $factoryMockupPath = $this->storeFactoryMockup($request);
        $imagePath = null;

        if ($request->hasFile('image')) {
            $imagePath = $request->file('image')->store('catalog/products', 'public');
            if (! is_string($imagePath)) {
                throw new RuntimeException('Foto produk gagal disimpan.');
            }
        }

        return [
            'image' => $imagePath,
            'mockups' => $mockupPaths,
            'factory_mockup' => $factoryMockupPath,
        ];
    }

    /**
     * @return list<UploadedFile>
     */
    private function mockupFilesFromRequest(Request $request): array
    {
        $mockupFiles = $request->file('mockups', []);
        $mockupFiles = is_array($mockupFiles) ? $mockupFiles : [$mockupFiles];

        return array_values(array_filter(
            $mockupFiles,
            fn ($mockupFile): bool => $mockupFile instanceof UploadedFile,
        ));
    }

    /**
     * @param  list<UploadedFile>  $mockupFiles
     * @return list<string>
     */
    private function storeMockups(array $mockupFiles): array
    {
        $mockupPaths = [];

        foreach ($mockupFiles as $mockupFile) {
            $mockupPath = $mockupFile->store('catalog/mockups', 'public');
            if (! is_string($mockupPath)) {
                throw new RuntimeException('Mockup produk gagal disimpan.');
            }

            $mockupPaths[] = $mockupPath;
        }

        return $mockupPaths;
    }

    private function normalizePrice(Request $request): void
    {
        $price = $request->input('price');

        if (! is_string($price)) {
            return;
        }

        $price = trim($price);

        if (preg_match('/\A\d{1,3}(?:,\d{3})+(?:\.\d{1,2})?\z/', $price) === 1) {
            $request->merge(['price' => str_replace(',', '', $price)]);
        }
    }

    private function normalizeFactorySalePrice(Request $request): void
    {
        $price = $request->input('factory_sale_price');

        if (! is_string($price)) {
            return;
        }

        $price = trim($price);

        if (preg_match('/\A\d{1,3}(?:,\d{3})+(?:\.\d{1,2})?\z/', $price) === 1) {
            $request->merge(['factory_sale_price' => str_replace(',', '', $price)]);
        }
    }

    private function normalizeDimensions(Request $request): void
    {
        $dimensions = $request->input('dimensions');

        if (is_string($dimensions)) {
            $request->merge([
                'dimensions' => Product::normalizeDimensions($dimensions),
            ]);
        }
    }

    /**
     * @param  array<int, string|null>  $colors
     * @return list<string>
     */
    private function normalizeColors(array $colors): array
    {
        $normalizedColors = [];

        foreach ($colors as $color) {
            $color = trim((string) $color);
            if ($color === '') {
                continue;
            }

            $key = mb_strtolower($color);
            $normalizedColors[$key] ??= $color;
        }

        return array_values($normalizedColors);
    }
}
