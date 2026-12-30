<?php

namespace App\Models;

use Database\Factories\SubcontractorFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Subcontractor extends Model
{
    /** @use HasFactory<SubcontractorFactory> */
    use HasFactory;

    protected $attributes = [
        'employee_count' => 0,
    ];

    protected $fillable = [
        'name',
        'phone',
        'email',
        'address',
        'employee_count',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'employee_count' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(SubcontractorAssignment::class);
    }

    #[Scope]
    protected function withActiveCapacity(Builder $query): void
    {
        $query->addSelect([
            'active_capacity' => SubcontractorAssignment::query()
                ->whereColumn('subcontractor_assignments.subcontractor_id', 'subcontractors.id')
                ->whereNull('subcontractor_assignments.cancelled_at')
                ->whereColumn('subcontractor_assignments.assigned_quantity', '>', 'subcontractor_assignments.qty_completed')
                ->selectRaw('COALESCE(SUM((subcontractor_assignments.assigned_quantity - subcontractor_assignments.qty_completed) * COALESCE(subcontractor_assignments.unit_price, 0)), 0)'),
        ]);
    }

    public function getSuccessPercentageAttribute(): float
    {
        $assignedQuantity = (int) ($this->assigned_quantity ?? 0);

        if ($assignedQuantity === 0) {
            return 0;
        }

        $completedQuantity = min(
            $assignedQuantity,
            max(0, (int) ($this->completed_quantity ?? 0)),
        );

        return round($completedQuantity / $assignedQuantity * 100, 1);
    }
}
