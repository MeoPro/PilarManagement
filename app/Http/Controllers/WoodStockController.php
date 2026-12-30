<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\WoodStock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class WoodStockController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorizeFactoryAccess($request);

        return view('wood-stocks.index', [
            'woodStocks' => WoodStock::query()
                ->orderBy('location')
                ->orderBy('wood_type')
                ->orderBy('diameter')
                ->paginate(20),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $this->authorizeFactoryAccess($request);
        $unitPrice = $request->input('unit_price');

        if (is_string($unitPrice)) {
            $request->merge(['unit_price' => str_replace(',', '', trim($unitPrice))]);
        }

        $validated = $request->validate([
            'wood_type' => ['required', 'string', 'max:255'],
            'diameter' => ['required', 'numeric', 'gt:0', 'max:99999999.99'],
            'quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'unit_price' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999999.99'],
        ], [
            'wood_type.required' => 'Masukkan jenis kayu.',
            'diameter.required' => 'Masukkan diameter kayu.',
            'diameter.gt' => 'Diameter kayu harus lebih besar dari 0.',
            'quantity.min' => 'Jumlah kayu harus minimal 1 batang.',
        ]);

        WoodStock::create([
            'wood_type' => trim($validated['wood_type']),
            'diameter' => $validated['diameter'],
            'quantity' => $validated['quantity'],
            'unit_price' => $validated['unit_price'] ?? null,
            'location' => WoodStock::LOCATION_FACTORY,
        ]);

        return back()->with('success', 'Stok kayu berhasil ditambahkan di PF.');
    }

    public function transferToJangkar(Request $request, WoodStock $woodStock): RedirectResponse
    {
        $this->authorizeFactoryAccess($request);

        DB::transaction(function () use ($woodStock): void {
            $lockedWoodStock = WoodStock::query()->lockForUpdate()->findOrFail($woodStock->id);

            if ($lockedWoodStock->location !== WoodStock::LOCATION_FACTORY) {
                throw ValidationException::withMessages([
                    'wood_stock' => 'Stok kayu ini sudah berada di Jangkar.',
                ]);
            }

            $lockedWoodStock->update(['location' => WoodStock::LOCATION_JANGKAR]);
        });

        return back()->with('success', 'Stok kayu berhasil dipindahkan ke Jangkar untuk dipotong.');
    }

    private function authorizeFactoryAccess(Request $request): User
    {
        $user = $request->user();

        if (! ($user instanceof User)
            || ! $user->canAccessMenu('wood_stock')
            || ! $user->canAccessUnit(User::UNIT_FACTORY)
            || $user->activeBusinessUnit() !== User::UNIT_FACTORY) {
            abort(403);
        }

        return $user;
    }
}
