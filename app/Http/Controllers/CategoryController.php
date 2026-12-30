<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\OrderItem;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CategoryController extends Controller
{
    public function index(): View
    {
        $categories = Category::query()
            ->orderByRaw('LOWER(name)')
            ->orderBy('id')
            ->get();

        return view('categories.index', compact('categories'));
    }

    public function popularProducts(Request $request): View
    {
        $period = $this->popularProductsPeriod($request);
        $purchasedOrders = $this->purchasedOrders($period);
        $purchasedItems = fn (Builder $query): Builder => $query->whereHas('order', $purchasedOrders);

        $categories = Category::query()
            ->whereHas('orderItems', $purchasedItems)
            ->withSum(['orderItems as units_sold' => $purchasedItems], 'qty')
            ->orderByDesc('units_sold')
            ->orderBy('name')
            ->get();

        return view('categories.popular', [
            'categories' => $categories,
            ...$period,
        ]);
    }

    public function showPopularCategory(Category $category, Request $request): View
    {
        $period = $this->popularProductsPeriod($request);

        $products = OrderItem::query()
            ->where('category_id', $category->id)
            ->whereHas('order', $this->purchasedOrders($period))
            ->select('product')
            ->selectRaw('SUM(order_items.qty) as units_sold')
            ->groupBy('product')
            ->orderByDesc('units_sold')
            ->orderBy('product')
            ->paginate(25)
            ->withQueryString();

        return view('categories.popular-show', [
            'category' => $category,
            'products' => $products,
            ...$period,
        ]);
    }

    /**
     * @return array{
     *     period: 'month'|'year',
     *     month: ?string,
     *     year: ?int,
     *     start_at: Carbon,
     *     end_at: Carbon,
     *     period_label: string,
     *     period_query: array{period: 'month', month: string}|array{period: 'year', year: int}
     * }
     */
    private function popularProductsPeriod(Request $request): array
    {
        $timezone = $request->user()->timezone();
        $currentMonth = now($timezone)->format('Y-m');
        $currentYear = (int) now($timezone)->format('Y');
        $validated = $request->validate([
            'period' => ['nullable', Rule::in(['month', 'year'])],
            'month' => ['nullable', 'date_format:Y-m'],
            'year' => ['nullable', 'integer', 'digits:4', 'min:2000', 'max:'.$currentYear],
        ]);

        $selectedPeriod = $validated['period'] ?? 'month';

        if ($selectedPeriod === 'month') {
            $month = $validated['month'] ?? $currentMonth;
            abort_if($month > $currentMonth, 422, 'Periode bulan tidak boleh di masa depan.');

            $start = Carbon::createFromFormat('!Y-m-d', $month.'-01', $timezone);
            $end = $start->copy()->addMonth();

            return [
                'period' => $selectedPeriod,
                'month' => $month,
                'year' => null,
                'start_at' => $start->copy()->setTimezone(config('app.timezone')),
                'end_at' => $end->copy()->setTimezone(config('app.timezone')),
                'period_label' => $start->locale('id')->translatedFormat('F Y'),
                'period_query' => ['period' => $selectedPeriod, 'month' => $month],
            ];
        }

        $year = (int) ($validated['year'] ?? $currentYear);
        $start = Carbon::createFromFormat('!Y-m-d', $year.'-01-01', $timezone);
        $end = $start->copy()->addYear();

        return [
            'period' => $selectedPeriod,
            'month' => null,
            'year' => $year,
            'start_at' => $start->copy()->setTimezone(config('app.timezone')),
            'end_at' => $end->copy()->setTimezone(config('app.timezone')),
            'period_label' => (string) $year,
            'period_query' => ['period' => $selectedPeriod, 'year' => $year],
        ];
    }

    /**
     * @param  array{start_at: Carbon, end_at: Carbon}  $period
     */
    private function purchasedOrders(array $period): Closure
    {
        return fn (Builder $query): Builder => $query
            ->where('status', '!=', 'Cancel')
            ->where('created_at', '>=', $period['start_at'])
            ->where('created_at', '<', $period['end_at']);
    }

    public function create()
    {
        return view('categories.create');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:categories,name',
        ]);

        $category = Category::create($validated);

        // Untuk AJAX dari Order
        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Category berhasil ditambahkan.',
                'category' => $category,
            ]);
        }

        return redirect()
            ->route('categories.index')
            ->with('success', 'Category berhasil ditambahkan.');
    }

    public function edit(Category $category)
    {
        return view('categories.edit', compact('category'));
    }

    public function update(Request $request, Category $category)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:categories,name,'.$category->id,
        ]);

        $category->update($validated);

        return redirect()
            ->route('categories.index')
            ->with('success', 'Category berhasil diperbarui.');
    }

    public function destroy(Category $category)
    {
        $category->delete();

        return redirect()
            ->route('categories.index')
            ->with('success', 'Category berhasil dihapus.');
    }
}
