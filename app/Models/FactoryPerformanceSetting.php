<?php

namespace App\Models;

use Database\Factories\FactoryPerformanceSettingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FactoryPerformanceSetting extends Model
{
    /** @use HasFactory<FactoryPerformanceSettingFactory> */
    use HasFactory;

    public const DEFAULT_MONTHLY_CAPACITY_PER_EMPLOYEE = 7000000;

    protected $fillable = [
        'monthly_capacity_per_employee',
    ];

    protected function casts(): array
    {
        return [
            'monthly_capacity_per_employee' => 'integer',
        ];
    }

    public static function current(): self
    {
        return self::query()->findOrFail(1);
    }
}
