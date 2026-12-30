<?php

namespace App\Models;

use Database\Factories\EmployeeDepartureFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeDeparture extends Model
{
    /** @use HasFactory<EmployeeDepartureFactory> */
    use HasFactory;

    protected $fillable = [
        'employee_id',
        'employee_name',
        'business_unit',
        'employee_type',
        'reason',
        'left_at',
        'created_by_id',
    ];

    protected $casts = [
        'left_at' => 'date',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }
}
