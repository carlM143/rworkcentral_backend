<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\ThirteenthMonthCalculation;
use App\Models\ThirteenthMonthCalculationItem;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Reports › 13th Month Pay (read-only).
 *
 *   GET /admin/reports/thirteenth-month?year=&company_id=&calculation_id=&department_id=&search=
 *
 * Shows the calculations SAVED in Payroll › 13th Month Pay; nothing is calculated here.
 * A saved calculation is per company + year + payroll group. Without calculation_id the
 * company's "all payroll groups" calculation is shown first, otherwise the latest one.
 */
class ThirteenthMonthReportController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'company_id' => ['nullable', 'integer'],
            'calculation_id' => ['nullable', 'integer'],
            'department_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $years = ThirteenthMonthCalculation::query()->distinct()->orderByDesc('year')->pluck('year')->map(fn ($y) => (int) $y)->values();
        $year = (int) ($validated['year'] ?? $years->first() ?? today()->year);

        $calculations = ThirteenthMonthCalculation::query()
            ->with(['company', 'payrollGroup'])
            ->where('year', $year)
            ->get()
            ->sortBy(fn ($c) => [$c->company?->company_name ?? '', $c->payroll_group_id ? 1 : 0, $c->payrollGroup?->group_name ?? ''])
            ->values();

        $selected = isset($validated['calculation_id'])
            ? $calculations->firstWhere('id', (int) $validated['calculation_id'])
            : null;
        if (! $selected) {
            $pool = isset($validated['company_id'])
                ? $calculations->where('company_id', (int) $validated['company_id'])
                : $calculations;
            $selected = $pool->firstWhere('payroll_group_id', null) ?? $pool->sortByDesc('saved_at')->first();
        }

        $items = $selected
            ? $selected->items()->orderBy('employee')->get()
            : collect();

        $search = mb_strtolower(trim((string) ($validated['search'] ?? '')));
        $rows = $items
            ->when($validated['department_id'] ?? null, fn ($c, $id) => $c->where('department_id', (int) $id))
            ->when($search !== '', fn ($c) => $c->filter(fn ($i) => str_contains(mb_strtolower(
                $i->employee.' '.$i->emp_id.' '.$i->department.' '.$i->position
            ), $search)))
            ->values()
            ->map(fn (ThirteenthMonthCalculationItem $i) => [
                'employee_id' => $i->employee_id,
                'employee' => $i->employee,
                'emp_id' => (string) $i->emp_id,
                'active' => $i->active,
                'department_id' => $i->department_id,
                'department' => $i->department ?? '—',
                'position' => $i->position ?? '—',
                'payrolls' => $i->payrolls,
                'months' => $i->months,
                'last_cutoff' => $i->last_cutoff?->toDateString(),
                'basic_pay' => $i->basic_pay,
                'deductions' => $i->deductions,
                'earned_basic' => $i->earned_basic,
                'thirteenth_month' => $i->thirteenth_month,
                'taxable_excess' => $i->taxable_excess,
            ]);

        return response()->json([
            'success' => true,
            'message' => $selected ? '13th month pay retrieved.' : 'No saved 13th month pay for this year.',
            'year' => $year,
            'deadline' => Carbon::create($year, 12, 24)->toDateString(),
            'calculation' => $selected?->summary(),
            'calculations' => $calculations->map->summary()->values(),
            'data' => $rows,
            'totals' => [
                'employees' => $rows->count(),
                'basic_pay' => round($rows->sum('basic_pay'), 2),
                'deductions' => round($rows->sum('deductions'), 2),
                'earned_basic' => round($rows->sum('earned_basic'), 2),
                'thirteenth_month' => round($rows->sum('thirteenth_month'), 2),
                'taxable_excess' => round($rows->sum('taxable_excess'), 2),
            ],
            'filters' => [
                'years' => $years->isEmpty() ? [today()->year] : $years,
                'departments' => $items->whereNotNull('department_id')->unique('department_id')
                    ->map(fn ($i) => ['id' => $i->department_id, 'name' => $i->department])->sortBy('name')->values(),
            ],
        ]);
    }
}
