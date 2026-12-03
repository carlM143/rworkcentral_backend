<?php

namespace App\Services;

use App\Models\ThirteenthMonthCalculation;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * 13th month pay calculation (PD 851 and its revised guidelines).
 *
 *   13th month pay = total basic salary EARNED in the calendar year ÷ 12
 *
 * Earned basic salary = basic pay − late, undertime, unpaid leave and unpaid holiday deductions.
 * Not included: allowances, overtime, holiday pay and premiums (not part of basic salary).
 *
 * The amounts come from generated payroll; a payroll belongs to the year of its pay period's
 * cutoff end. Finalized payroll is official; draft payroll can be included as a preview.
 * Separated employees are included: they are owed the pro-rated amount.
 */
class ThirteenthMonthService
{
    /** Tax-exempt ceiling for the 13th month pay and other benefits (TRAIN law). */
    public const TAX_EXEMPT_CEILING = 90000;

    /**
     * @return array{rows: Collection, coverage: array}
     */
    public function calculate(int $year, ?int $companyId = null, ?int $payrollGroupId = null, bool $includeDraft = true): array
    {
        $from = "{$year}-01-01";
        $to = "{$year}-12-31";

        $lines = DB::table('payrolls')
            ->join('payroll_periods', 'payroll_periods.id', '=', 'payrolls.payroll_period_id')
            ->whereBetween('payroll_periods.cutoff_end', [$from, $to])
            ->where('payroll_periods.status', '!=', 'cancelled')
            ->when($companyId, fn ($q) => $q->where('payroll_periods.company_id', $companyId))
            ->when($payrollGroupId, fn ($q) => $q->where('payrolls.payroll_group_id', $payrollGroupId))
            ->when(! $includeDraft, fn ($q) => $q->where('payrolls.status', 'finalized'))
            ->get([
                'payrolls.employee_id',
                'payrolls.status',
                'payrolls.basic_pay',
                'payrolls.late_deduction',
                'payrolls.undertime_deduction',
                'payrolls.unpaid_leave_deduction',
                'payrolls.unpaid_holiday_deduction',
                'payroll_periods.cutoff_end',
            ])
            ->groupBy('employee_id');

        return [
            'rows' => $lines->isEmpty() ? collect() : $this->rows($lines),
            'coverage' => $this->coverage($from, $to, $companyId, $payrollGroupId, $includeDraft),
        ];
    }

    /** The saved calculation for a company + year + payroll group (null = all groups), if any. */
    public function saved(int $year, int $companyId, ?int $payrollGroupId): ?ThirteenthMonthCalculation
    {
        return ThirteenthMonthCalculation::query()
            ->with(['company', 'payrollGroup'])
            ->where('year', $year)
            ->where('company_id', $companyId)
            ->when($payrollGroupId, fn ($q) => $q->where('payroll_group_id', $payrollGroupId), fn ($q) => $q->whereNull('payroll_group_id'))
            ->latest('id')
            ->first();
    }

    /**
     * Save the calculation from FINALIZED payroll (draft payroll is never saved).
     * Replaces the earlier save of the same company + year + payroll group.
     */
    public function save(int $year, int $companyId, ?int $payrollGroupId, User $user): ThirteenthMonthCalculation
    {
        ['rows' => $rows, 'coverage' => $coverage] = $this->calculate($year, $companyId, $payrollGroupId, false);

        if ($rows->isEmpty()) {
            throw ValidationException::withMessages([
                'year' => "There is no finalized payroll for {$year} to save. Finalize the payroll first.",
            ]);
        }

        return DB::transaction(function () use ($year, $companyId, $payrollGroupId, $user, $rows, $coverage) {
            // Saving again replaces the earlier calculation of the same scope
            ThirteenthMonthCalculation::query()
                ->where('year', $year)
                ->where('company_id', $companyId)
                ->when($payrollGroupId, fn ($q) => $q->where('payroll_group_id', $payrollGroupId), fn ($q) => $q->whereNull('payroll_group_id'))
                ->get()
                ->each(function (ThirteenthMonthCalculation $old) {
                    $old->items()->delete();
                    $old->delete();
                });

            $calculation = ThirteenthMonthCalculation::create([
                'company_id' => $companyId,
                'payroll_group_id' => $payrollGroupId,
                'year' => $year,
                'employees' => $rows->count(),
                'basic_pay' => round($rows->sum('basic_pay'), 2),
                'deductions' => round($rows->sum('deductions'), 2),
                'earned_basic' => round($rows->sum('earned_basic'), 2),
                'thirteenth_month' => round($rows->sum('thirteenth_month'), 2),
                'taxable_excess' => round($rows->sum('taxable_excess'), 2),
                'covered_until' => $coverage['covered_until'] ? substr((string) $coverage['covered_until'], 0, 10) : null,
                'year_complete' => $coverage['year_complete'],
                'coverage' => collect($coverage)->except('periods')->all(),
                'saved_by' => $user->id,
                'saved_by_name' => $user->name,
                'saved_at' => now(),
            ]);

            $calculation->items()->createMany($rows->map(fn (array $r) => [
                'employee_id' => $r['employee_id'],
                'emp_id' => $r['emp_id'],
                'employee' => $r['employee'],
                'active' => $r['active'],
                'department_id' => $r['department_id'],
                'department' => $r['department'],
                'position' => $r['position'],
                'payrolls' => $r['payrolls'],
                'months' => $r['months'],
                'last_cutoff' => $r['last_cutoff'] ? substr($r['last_cutoff'], 0, 10) : null,
                'basic_pay' => $r['basic_pay'],
                'deductions' => $r['deductions'],
                'earned_basic' => $r['earned_basic'],
                'thirteenth_month' => $r['thirteenth_month'],
                'taxable_excess' => $r['taxable_excess'],
                'breakdown' => $r['breakdown']->all(),
            ])->all());

            return $calculation->load(['company', 'payrollGroup']);
        });
    }

    private function rows(Collection $lines): Collection
    {
        $employees = DB::table('employees')
            ->leftJoin('employments', function ($join) {
                $join->on('employments.employee_id', '=', 'employees.id')
                    ->whereRaw('employments.id = (SELECT MAX(e2.id) FROM employments e2 WHERE e2.employee_id = employees.id)');
            })
            ->leftJoin('departments', 'departments.id', '=', 'employments.department_id')
            ->leftJoin('positions', 'positions.id', '=', 'employments.position_id')
            ->whereIn('employees.id', $lines->keys())
            ->get([
                'employees.id', 'employees.emp_id', 'employees.firstname', 'employees.lastname', 'employees.status',
                'employments.department_id', 'departments.department_name', 'positions.position',
            ])
            ->keyBy('id');

        $n = fn ($v) => (float) ($v ?? 0);
        $deduction = fn ($i) => $n($i->late_deduction) + $n($i->undertime_deduction)
            + $n($i->unpaid_leave_deduction) + $n($i->unpaid_holiday_deduction);

        return $lines->map(function (Collection $items, $employeeId) use ($employees, $n, $deduction) {
            $e = $employees->get($employeeId);

            // Month by month, for checking the amounts against the payslips
            $months = $items->groupBy(fn ($i) => (int) substr((string) $i->cutoff_end, 5, 2))
                ->map(function (Collection $m, int $month) use ($n, $deduction) {
                    $basic = round($m->sum(fn ($i) => $n($i->basic_pay)), 2);
                    $deductions = round($m->sum($deduction), 2);

                    return [
                        'month' => $month,
                        'payrolls' => $m->count(),
                        'draft_payrolls' => $m->where('status', 'draft')->count(),
                        'basic_pay' => $basic,
                        'deductions' => $deductions,
                        'earned_basic' => max(0, round($basic - $deductions, 2)),
                    ];
                })
                ->sortKeys()
                ->values();

            $basic = round($months->sum('basic_pay'), 2);
            $deductions = round($months->sum('deductions'), 2);
            $earned = max(0, round($basic - $deductions, 2));
            $thirteenth = round($earned / 12, 2);

            return [
                'employee_id' => (int) $employeeId,
                'employee' => $e ? trim($e->firstname.' '.$e->lastname) : 'Unknown',
                'emp_id' => (string) ($e->emp_id ?? ''),
                'active' => (bool) ($e->status ?? false),
                'department_id' => $e?->department_id ? (int) $e->department_id : null,
                'department' => $e->department_name ?? '—',
                'position' => $e->position ?? '—',
                'payrolls' => $items->count(),
                'months' => $months->count(),
                'draft_payrolls' => $items->where('status', 'draft')->count(),
                'last_cutoff' => (string) $items->max('cutoff_end'),
                'basic_pay' => $basic,
                'deductions' => $deductions,
                'earned_basic' => $earned,
                'thirteenth_month' => $thirteenth,
                // Simplified: other benefits are not tracked yet, so only the 13th month pay is checked
                'taxable_excess' => round(max(0, $thirteenth - self::TAX_EXEMPT_CEILING), 2),
                'breakdown' => $months,
            ];
        })->sortBy('employee')->values();
    }

    /** Which pay periods of the year are counted, still in draft, or not generated yet. */
    private function coverage(string $from, string $to, ?int $companyId, ?int $payrollGroupId, bool $includeDraft): array
    {
        $periods = DB::table('payroll_periods')
            ->whereBetween('cutoff_end', [$from, $to])
            ->where('status', '!=', 'cancelled')
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->orderBy('cutoff_end')
            ->get(['id', 'period_name', 'cutoff_start', 'cutoff_end', 'status']);

        $payrollCounts = DB::table('payrolls')
            ->whereIn('payroll_period_id', $periods->pluck('id'))
            ->when($payrollGroupId, fn ($q) => $q->where('payroll_group_id', $payrollGroupId))
            ->selectRaw("payroll_period_id, COUNT(*) AS total, SUM(CASE WHEN status = 'finalized' THEN 1 ELSE 0 END) AS finalized")
            ->groupBy('payroll_period_id')
            ->get()
            ->keyBy('payroll_period_id');

        $list = $periods->map(function ($p) use ($payrollCounts, $includeDraft) {
            $c = $payrollCounts->get($p->id);
            $total = (int) ($c->total ?? 0);
            $finalized = (int) ($c->finalized ?? 0);
            $state = match (true) {
                $total === 0 => 'not_generated',
                $finalized === $total => 'finalized',
                default => 'draft',
            };

            return [
                'id' => (int) $p->id,
                'name' => $p->period_name,
                'cutoff_start' => (string) $p->cutoff_start,
                'cutoff_end' => (string) $p->cutoff_end,
                'state' => $state,
                'counted' => $state === 'finalized' || ($state === 'draft' && $includeDraft),
            ];
        })->values();

        $counted = $list->where('counted', true);

        return [
            'periods' => $list,
            'finalized' => $list->where('state', 'finalized')->count(),
            'draft' => $list->where('state', 'draft')->count(),
            'not_generated' => $list->where('state', 'not_generated')->count(),
            'covered_until' => $counted->max('cutoff_end'),
            // Payroll counted up to the end of the year (the last cutoff may end before Dec 31)
            'year_complete' => $counted->isNotEmpty() && $list->count() === $counted->count()
                && (string) $counted->max('cutoff_end') >= substr($to, 0, 8).'01',
        ];
    }
}
