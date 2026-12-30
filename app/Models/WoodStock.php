<?php

namespace App\Models;

use Database\Factories\WoodStockFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class WoodStock extends Model
{
    public const LOCATION_FACTORY = 'PF';

    public const LOCATION_JANGKAR = 'Jangkar';

    /** @use HasFactory<WoodStockFactory> */
    use HasFactory;

    protected $fillable = [
        'wood_type',
        'diameter',
        'quantity',
        'unit_price',
        'location',
    ];

    protected function casts(): array
    {
        return [
            'diameter' => 'decimal:2',
            'quantity' => 'integer',
            'unit_price' => 'decimal:2',
        ];
    }
}
