<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductStock;
use App\Models\StockEntry;
use App\Models\Subcontractor;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class StockEntryController extends Controller
{
    public function index(Request $request): View
    {
        $user = $this->authorizeFactoryAccess($request);

        $entries = StockEntry::query()
            ->with([
                'product:id,name,sku',
                'subcontractor:id,name',
                'createdBy:id,name',
            ])
            ->latest('occurred_at')
            ->latest('id')
            ->paginate(20);

        return view('stock-entries.index', [
            'entries' => $entries,
            'products' => Product::query()->orderBy('name')->get(['id', 'name', 'sku']),
            'subcontractors' => Subcontractor::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name']),
            'selectedProductId' => old('product_id', $request->integer('product_id')),
            'today' => now($user->timezone())->toDateString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $this->authorizeFactoryAccess($request);
        $validated = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'source_type' => ['required', Rule::in([
                StockEntry::SOURCE_FACTORY,
                StockEntry::SOURCE_SUBCONTRACTOR,
            ])],
            'subcontractor_id' => [
                'nullable',
                'required_if:source_type,'.StockEntry::SOURCE_SUBCONTRACTOR,
                'integer',
                Rule::exists('subcontractors', 'id')->where('is_active', true),
            ],
            'business_unit' => ['required', Rule::in([
                User::UNIT_BALI,
                User::UNIT_FACTORY,
            ])],
            'stock_stage' => ['required', Rule::in([
                ProductStock::STAGE_RAW,
                ProductStock::STAGE_FINISHED,
            ])],
            'quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'hpp_unit_cost' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999999.99'],
            'occurred_at' => ['required', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:2000'],
        ], [
            'product_id.required' => 'Pilih produk untuk SPK Stock.',
            'source_type.in' => 'Pilih sumber stok yang valid.',
            'subcontractor_id.required_if' => 'Pilih subcon sebagai sumber stok.',
            'subcontractor_id.exists' => 'Subcon yang dipilih tidak aktif atau tidak ditemukan.',
            'business_unit.in' => 'Pilih lokasi tujuan stok yang valid.',
            'stock_stage.in' => 'Pilih kondisi stok yang valid.',
            'quantity.min' => 'Jumlah stok harus minimal 1 unit.',
            'quantity.max' => 'Jumlah stok tidak boleh melebihi 1.000.000 unit.',
            'hpp_unit_cost.required' => 'Masukkan Harga Satuan per unit.',
            'occurred_at.date_format' => 'Masukkan tanggal SPK yang valid.',
        ]);

        DB::transaction(function () use ($validated, $user): void {
            $product = Product::query()->lockForUpdate()->findOrFail($validated['product_id']);
            $stock = ProductStock::query()
                ->where('product_id', $product->id)
                ->where('business_unit', $validated['business_unit'])
                ->where('stock_stage', $validated['stock_stage'])
                ->lockForUpdate()
                ->first();
            $quantity = (int) $validated['quantity'];
            $currentQuantity = (int) ($stock?->quantity ?? 0);

            if ($currentQuantity + $quantity > 1000000) {
                throw ValidationException::withMessages([
                    'quantity' => 'Jumlah stok pada lokasi tujuan tidak boleh melebihi 1.000.000 unit.',
                ]);
            }

            $subcontractor = null;
            if ($validated['source_type'] === StockEntry::SOURCE_SUBCONTRACTOR) {
                $subcontractor = Subcontractor::query()
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->find($validated['subcontractor_id']);

                if ($subcontractor === null) {
                    throw ValidationException::withMessages([
                        'subcontractor_id' => 'Subcon yang dipilih tidak aktif atau tidak ditemukan.',
                    ]);
                }
            }

            StockEntry::create([
                'reference_number' => 'SPK-STK-'.now($user->timezone())->format('Ymd').'-'.Str::upper(Str::random(6)),
                'product_id' => $product->id,
                'source_type' => $validated['source_type'],
                'subcontractor_id' => $subcontractor?->id,
                'source_name' => $subcontractor?->name ?? 'PF',
                'business_unit' => $validated['business_unit'],
                'stock_stage' => $validated['stock_stage'],
                'quantity' => $quantity,
                'hpp_unit_cost' => $validated['hpp_unit_cost'],
                'occurred_at' => $validated['occurred_at'],
                'note' => filled($validated['note'] ?? null) ? trim($validated['note']) : null,
                'created_by_id' => $user->id,
            ]);

            if ($stock === null) {
                ProductStock::create([
                    'product_id' => $product->id,
                    'business_unit' => $validated['business_unit'],
                    'stock_stage' => $validated['stock_stage'],
                    'quantity' => $quantity,
                    'updated_by_id' => $user->id,
                ]);
            } else {
                $stock->update([
                    'quantity' => $currentQuantity + $quantity,
                    'updated_by_id' => $user->id,
                ]);
            }

        });

        return redirect()
            ->route('stock-entries.index')
            ->with('success', 'SPK Stock berhasil dicatat dan stok ditambahkan. Harga jual PF ke PB diisi saat order dibuat.');
    }

    private function authorizeFactoryAccess(Request $request): User
    {
        $user = $request->user();

        if (! ($user instanceof User)
            || ! $user->canAccessMenu('stock_entries')
            || ! $user->canAccessUnit(User::UNIT_FACTORY)
            || $user->activeBusinessUnit() !== User::UNIT_FACTORY) {
            abort(403);
        }

        return $user;
    }
}
