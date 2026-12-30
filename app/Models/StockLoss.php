<?php

namespace App\Models;

use Database\Factories\StockLossFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockLoss extends Model
{
    /** @use HasFactory<StockLossFactory> */
    use HasFactory;

    public const LOSS_TYPES = [
        'Hilang',
        'Rusak',
        'Cacat',
        'Lainnya',
    ];

    protected $fillable = [
        'reference_number',
        'product_id',
        'business_unit',
        'stock_stage',
        'quantity',
        'loss_type',
        'occurred_at',
        'note',
        'created_by_id',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'occurred_at' => 'date',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }
}
