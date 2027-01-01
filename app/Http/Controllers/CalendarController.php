<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\PieceworkAssignment;
use App\Models\SubcontractorAssignment;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CalendarController extends Controller
{
    public function index(Request $request): View
    {
        $timezone = $request->user()->timezone();
        $localNow = now($timezone);
        $validated = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
        ]);

        $monthParameter = $validated['month'] ?? $localNow->format('Y-m');
        $today = $localNow->toDateString();
        $monthStart = Carbon::parse($monthParameter, $timezone)->startOfMonth();
        $monthEnd = $monthStart->copy()->endOfMonth();
        $calendarStart = $monthStart->copy()->startOfWeek(Carbon::SUNDAY);
        $calendarEnd = $monthEnd->copy()->endOfWeek(Carbon::SATURDAY);
        $rangeStart = $calendarStart->copy()->startOfDay();
        $rangeEnd = $calendarEnd->copy()->endOfDay();
        $rangeStartDate = $rangeStart->toDateString();
        $rangeEndDate = $rangeEnd->toDateString();

        $calendarDays = [];
        $calendarDay = $rangeStart->copy();

        while ($calendarDay->lte($rangeEnd)) {
            $calendarDays[] = $calendarDay->copy();
            $calendarDay->addDay();
        }

        $calendarEvents = collect();
        $canOpenOrders = $request->user()->canAccessMenu('orders');

        $deliveryOrders = Order::query()
            ->whereBetween('deadline', [$rangeStartDate, $rangeEndDate])
            ->where('deadline', '>=', $today)
            ->whereNotIn('status', ['Cancel', 'Selesai'])
            ->whereNull('completed_at')
            ->orderBy('deadline')
            ->get(['id', 'order_id', 'deadline']);

        foreach ($deliveryOrders as $order) {
            $deliveryDate = $order->deadline->toDateString();
            $calendarEvents->push([
                'date' => $deliveryDate,
                'dateTime' => $deliveryDate.' 00:00:00',
                'time' => null,
                'type' => 'delivery_target',
                'style' => 'delivery-target',
                'label' => 'Target kirim',
                'summary' => $order->order_id,
                'description' => "Target pengiriman: {$order->order_id}",
                'url' => $canOpenOrders ? route('orders.show', $order) : null,
            ]);
        }

        $activeOrderItem = static function (Builder $query): void {
            $query->where('status', '!=', 'Cancel')
                ->whereHas('order', fn (Builder $orderQuery) => $orderQuery
                    ->whereNotIn('status', ['Cancel', 'Selesai'])
                    ->whereNull('completed_at'));
        };

        $pieceworkAssignments = PieceworkAssignment::query()
            ->with([
                'employee:id,employee_type',
                'orderItem:id,order_id,product',
                'orderItem.order:id,order_id',
            ])
            ->whereNull('completed_at')
            ->whereNull('cancelled_at')
            ->whereNotNull('target_deadline')
            ->whereBetween('target_deadline', [$rangeStartDate, $rangeEndDate])
            ->where('target_deadline', '>=', $today)
            ->where(function (Builder $query) use ($activeOrderItem): void {
                $query->whereDoesntHave('orderItem')
                    ->orWhereHas('orderItem', $activeOrderItem);
            })
            ->orderBy('target_deadline')
            ->get(['id', 'employee_id', 'order_item_id', 'product_name', 'target_deadline']);

        foreach ($pieceworkAssignments as $assignment) {
            $isProduction = $assignment->employee->employee_type === 'Tukang';
            $eventType = $isProduction ? 'production_deadline' : 'piecework_deadline';
            $eventStyle = $isProduction ? 'production-deadline' : 'piecework-deadline';
            $eventLabel = $isProduction ? 'Deadline produksi' : 'Deadline borongan';
            $deadlineDate = $assignment->target_deadline->toDateString();
            $order = $assignment->orderItem?->order;
            $eventSummary = $order
                ? "{$order->order_id} · {$assignment->product_name}"
                : $assignment->product_name;

            $calendarEvents->push([
                'date' => $deadlineDate,
                'dateTime' => $deadlineDate.' 00:00:00',
                'time' => null,
                'type' => $eventType,
                'style' => $eventStyle,
                'label' => $eventLabel,
                'summary' => $eventSummary,
                'description' => "{$eventLabel}: {$eventSummary}",
                'url' => $canOpenOrders && $order ? route('orders.show', $order) : null,
            ]);
        }

        $subcontractorAssignments = SubcontractorAssignment::query()
            ->with([
                'subcontractor:id,name',
                'orderItem:id,order_id,product',
                'orderItem.order:id,order_id',
            ])
            ->whereNull('cancelled_at')
            ->whereColumn('qty_completed', '<', 'assigned_quantity')
            ->whereNotNull('target_deadline')
            ->whereBetween('target_deadline', [$rangeStartDate, $rangeEndDate])
            ->where('target_deadline', '>=', $today)
            ->whereHas('orderItem', $activeOrderItem)
            ->orderBy('target_deadline')
            ->get([
                'id',
                'order_item_id',
                'subcontractor_id',
                'assigned_quantity',
                'qty_completed',
                'target_deadline',
            ]);

        foreach ($subcontractorAssignments as $assignment) {
            $deadlineDate = $assignment->target_deadline->toDateString();
            $order = $assignment->orderItem->order;
            $eventSummary = "{$order->order_id} · {$assignment->orderItem->product} · {$assignment->subcontractor->name}";

            $calendarEvents->push([
                'date' => $deadlineDate,
                'dateTime' => $deadlineDate.' 00:00:00',
                'time' => null,
                'type' => 'subcontractor_deadline',
                'style' => 'subcontractor-deadline',
                'label' => 'Deadline subkon',
                'summary' => $eventSummary,
                'description' => "Deadline subkon: {$eventSummary}",
                'url' => $canOpenOrders ? route('orders.show', $order) : null,
            ]);
        }

        $calendarEvents = $calendarEvents
            ->sortBy('dateTime')
            ->values();

        $monthlyEvents = $calendarEvents->filter(
            fn (array $event): bool => $event['date'] >= $monthStart->toDateString()
                && $event['date'] <= $monthEnd->toDateString(),
        );

        $eventsByDate = $calendarEvents->groupBy('date');
        $upcomingEvents = $monthlyEvents
            ->filter(fn (array $event): bool => $event['date'] >= $today)
            ->sortBy('dateTime')
            ->take(8)
            ->values();

        $summary = [
            'delivery' => $monthlyEvents->where('type', 'delivery_target')->count(),
            'production' => $monthlyEvents->where('type', 'production_deadline')->count(),
            'piecework' => $monthlyEvents->where('type', 'piecework_deadline')->count(),
            'subcontractor' => $monthlyEvents->where('type', 'subcontractor_deadline')->count(),
        ];

        $monthNames = [
            'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
            'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
        ];
        $monthLabel = $monthNames[$monthStart->month - 1].' '.$monthStart->year;
        $weekdays = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];
        $legend = [
            ['style' => 'delivery-target', 'label' => 'Target kirim'],
            ['style' => 'production-deadline', 'label' => 'Deadline produksi'],
            ['style' => 'piecework-deadline', 'label' => 'Deadline borongan'],
            ['style' => 'subcontractor-deadline', 'label' => 'Deadline subkon'],
        ];

        return view('calendar.index', [
            'calendarDays' => $calendarDays,
            'eventsByDate' => $eventsByDate,
            'legend' => $legend,
            'monthLabel' => $monthLabel,
            'monthParameter' => $monthStart->format('Y-m'),
            'nextMonth' => $monthStart->copy()->addMonth()->format('Y-m'),
            'previousMonth' => $monthStart->copy()->subMonth()->format('Y-m'),
            'summary' => $summary,
            'today' => $today,
            'timezone' => $timezone,
            'upcomingEvents' => $upcomingEvents,
            'weekdays' => $weekdays,
        ]);
    }
}
