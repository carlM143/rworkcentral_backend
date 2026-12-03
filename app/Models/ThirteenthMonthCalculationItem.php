<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One employee's 13th month pay inside a saved calculation. */
class ThirteenthMonthCalculationItem extends Model
{
    protected $fillable = [
        'thirteenth_month_calculation_id', 'employee_id',
        'emp_id', 'employee', 'active', 'department_id', 'department', 'position',
        'payrolls', 'months', 'last_cutoff',
        'basic_pay', 'deductions', 'earned_basic', 'thirteenth_month', 'taxable_excess', 'breakdown',
    ];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'department_id' => 'integer',
            'payrolls' => 'integer',
            'months' => 'integer',
            'last_cutoff' => 'date:Y-m-d',
            'basic_pay' => 'float',
            'deductions' => 'float',
            'earned_basic' => 'float',
            'thirteenth_month' => 'float',
            'taxable_excess' => 'float',
            'breakdown' => 'array',
        ];
    }

    public function calculation(): BelongsTo
    {
        return $this->belongsTo(ThirteenthMonthCalculation::class, 'thirteenth_month_calculation_id');
    }
}
