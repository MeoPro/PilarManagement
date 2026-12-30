<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeDamageEvent extends Model
{
    protected $fillable = [
        'employee_id',
        'order_id',
        'order_item_id',
        'piecework_assignment_id',
        'finishing_assignment_id',
        'order_event_id',
        'recorded_by_id',
        'product_name',
        'quantity',
        'note',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'occurred_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    public function pieceworkAssignment(): BelongsTo
    {
        return $this->belongsTo(PieceworkAssignment::class);
    }

    public function finishingAssignment(): BelongsTo
    {
        return $this->belongsTo(FinishingAssignment::class);
    }

    public function orderEvent(): BelongsTo
    {
        return $this->belongsTo(OrderEvent::class);
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_id');
    }
}
