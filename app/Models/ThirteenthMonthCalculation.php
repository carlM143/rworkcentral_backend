<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A saved 13th month pay calculation: one per company + year + payroll group (null = all). */
class ThirteenthMonthCalculation extends Model
{
    protected $fillable = [
        'company_id', 'payroll_group_id', 'year',
        'employees', 'basic_pay', 'deductions', 'earned_basic', 'thirteenth_month', 'taxable_excess',
        'covered_until', 'year_complete', 'coverage',
        'saved_by', 'saved_by_name', 'saved_at',
    ];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'employees' => 'integer',
            'basic_pay' => 'float',
            'deductions' => 'float',
            'earned_basic' => 'float',
            'thirteenth_month' => 'float',
            'taxable_excess' => 'float',
            'covered_until' => 'date:Y-m-d',
            'year_complete' => 'boolean',
            'coverage' => 'array',
            'saved_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(ThirteenthMonthCalculationItem::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function payrollGroup(): BelongsTo
    {
        return $this->belongsTo(PayrollGroup::class);
    }

    /** Short description for lists: who saved it, when, and the totals. */
    public function summary(): array
    {
        return [
            'id' => $this->id,
            'year' => $this->year,
            'company_id' => $this->company_id,
            'company' => $this->company?->company_name ?? '—',
            'payroll_group_id' => $this->payroll_group_id,
            'payroll_group' => $this->payrollGroup?->group_name ?? 'All payroll groups',
            'employees' => $this->employees,
            'earned_basic' => $this->earned_basic,
            'thirteenth_month' => $this->thirteenth_month,
            'covered_until' => $this->covered_until?->toDateString(),
            'year_complete' => $this->year_complete,
            'saved_by' => $this->saved_by_name,
            'saved_at' => $this->saved_at?->toIso8601String(),
        ];
    }
}
