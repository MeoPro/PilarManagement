<?php

namespace App\Models;

use Database\Factories\StockEntryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockEntry extends Model
{
    public const SOURCE_FACTORY = 'factory';

    public const SOURCE_SUBCONTRACTOR = 'subcontractor';

    /** @use HasFactory<StockEntryFactory> */
    use HasFactory;

    protected $fillable = [
        'reference_number',
        'product_id',
        'source_type',
        'subcontractor_id',
        'source_name',
        'business_unit',
        'stock_stage',
        'quantity',
        'hpp_unit_cost',
        'sale_price_to_bali',
        'occurred_at',
        'note',
        'created_by_id',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'hpp_unit_cost' => 'decimal:2',
            'sale_price_to_bali' => 'decimal:2',
            'occurred_at' => 'date',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function subcontractor(): BelongsTo
    {
        return $this->belongsTo(Subcontractor::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }
}
