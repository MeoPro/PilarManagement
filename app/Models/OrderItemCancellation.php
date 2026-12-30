<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItemCancellation extends Model
{
    protected $fillable = [
        'order_item_id',
        'quantity',
        'approved_quantity',
        'refund_amount',
        'refunded_by_id',
        'refunded_at',
        'decision',
        'requested_by_id',
        'decided_by_id',
        'stock_factory_quantity',
        'stock_business_unit',
        'stock_stage',
        'decision_note',
        'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'approved_quantity' => 'integer',
            'refund_amount' => 'decimal:2',
            'refunded_at' => 'datetime',
            'stock_factory_quantity' => 'integer',
            'decided_at' => 'datetime',
        ];
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_id');
    }
}
