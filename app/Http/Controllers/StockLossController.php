<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductStock;
use App\Models\StockLoss;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class StockLossController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $unit = $user->activeBusinessUnit();
        abort_unless(
            $user->canAccessMenu('stock_losses')
                && $unit !== null
                && $user->canAccessUnit($unit),
            403,
        );

        $losses = StockLoss::query()
            ->with(['product:id,name,sku', 'createdBy:id,name'])
            ->where('business_unit', $unit)
            ->latest('occurred_at')
            ->latest('id')
            ->paginate(20);

        $products = Product::query()
            ->whereHas('stockBalances', fn ($query) => $query
                ->where('business_unit', $unit)
                ->where('quantity', '>', 0))
            ->with(['stockBalances' => fn ($query) => $query
                ->where('business_unit', $unit)
                ->where('quantity', '>', 0)])
            ->orderBy('name')
            ->get();

        return view('stock-losses.index', [
            'losses' => $losses,
            'products' => $products,
            'lossTypes' => StockLoss::LOSS_TYPES,
            'selectedUnit' => $unit,
            'today' => now($user->timezone())->toDateString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $unit = $user->activeBusinessUnit();
        abort_unless(
            $user->canAccessMenu('stock_losses')
                && $unit !== null
                && $user->canAccessUnit($unit),
            403,
        );

        $validated = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'stock_stage' => ['required', Rule::in([ProductStock::STAGE_RAW, ProductStock::STAGE_FINISHED])],
            'quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'loss_type' => ['required', Rule::in(StockLoss::LOSS_TYPES)],
            'occurred_at' => ['required', 'date'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($user, $unit, $validated): void {
            $stock = ProductStock::query()
                ->where('product_id', $validated['product_id'])
                ->where('business_unit', $unit)
                ->where('stock_stage', $validated['stock_stage'])
                ->lockForUpdate()
                ->first();
            $quantity = (int) $validated['quantity'];
            $available = (int) ($stock?->quantity ?? 0);

            if ($stock === null || $available < 1) {
                throw ValidationException::withMessages([
                    'stock_stage' => 'Kondisi stok yang dipilih tidak tersedia untuk produk ini.',
                ]);
            }

            if ($available < $quantity) {
                throw ValidationException::withMessages([
                    'quantity' => "Saldo stok tersedia {$available} unit; jumlah kerugian yang diminta {$quantity} unit.",
                ]);
            }

            $referenceNumber = 'KRG-'.now($user->timezone())->format('Ymd').'-'.Str::upper(Str::random(6));

            $stock->update([
                'quantity' => $available - $quantity,
                'updated_by_id' => $user->id,
            ]);

            StockLoss::create([
                'reference_number' => $referenceNumber,
                'product_id' => $validated['product_id'],
                'business_unit' => $unit,
                'stock_stage' => $validated['stock_stage'],
                'quantity' => $quantity,
                'loss_type' => $validated['loss_type'],
                'occurred_at' => $validated['occurred_at'],
                'note' => filled($validated['note'] ?? null) ? trim($validated['note']) : null,
                'created_by_id' => $user->id,
            ]);
        });

        return redirect()
            ->route('stock-losses.index')
            ->with('success', 'SPK kerugian berhasil dicatat dan stok dikurangi.');
    }
}
