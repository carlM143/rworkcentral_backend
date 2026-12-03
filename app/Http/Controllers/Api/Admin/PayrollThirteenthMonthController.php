<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Services\ThirteenthMonthService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Payroll › 13th Month Pay: calculation (step 1 of the 13th month process).
 *
 *   GET /admin/payroll/thirteenth-month/options?company_id=
 *   GET /admin/payroll/thirteenth-month?year=&company_id=&payroll_group_id=&include_draft=
 *
 * Nothing is saved yet: the amounts are calculated from the year's payroll every time.
 */
class PayrollThirteenthMonthController extends Controller
{
    public function __construct(private readonly ThirteenthMonthService $service) {}

    public function options(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
        ]);
        $companyId = $validated['company_id'] ?? null;

        $years = DB::table('payroll_periods')
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->where('status', '!=', 'cancelled')
            ->pluck('cutoff_end')
            ->map(fn ($d) => (int) substr((string) $d, 0, 4))
            ->push(today()->year)
            ->unique()
            ->sortDesc()
            ->values();

        return response()->json([
            'success' => true,
            'data' => [
                'companies' => Company::query()->orderBy('company_name')->get(['id', 'company_name'])
                    ->map(fn ($c) => ['id' => $c->id, 'name' => $c->company_name]),
                'years' => $years,
                'payroll_groups' => DB::table('payroll_groups')->orderBy('group_name')->get(['id', 'group_name'])
                    ->map(fn ($g) => ['id' => (int) $g->id, 'name' => $g->group_name]),
            ],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'company_id' => ['required', 'integer', 'exists:companies,id'],
            'payroll_group_id' => ['nullable', 'integer', 'exists:payroll_groups,id'],
            'include_draft' => ['nullable', 'boolean'],
        ]);

        $year = (int) $validated['year'];
        $companyId = (int) $validated['company_id'];
        $groupId = isset($validated['payroll_group_id']) ? (int) $validated['payroll_group_id'] : null;
        $includeDraft = (bool) ($validated['include_draft'] ?? false);
        ['rows' => $rows, 'coverage' => $coverage] = $this->service->calculate($year, $companyId, $groupId, $includeDraft);

        $saved = $this->service->saved($year, $companyId, $groupId);

        return response()->json([
            // What the report shows now for this company + year + group
            'saved' => $saved ? [
                ...$saved->summary(),
                // Finalized payroll changed after saving: save again to update the report
                'outdated' => ! $includeDraft && (
                    $saved->employees !== $rows->count()
                    || abs($saved->thirteenth_month - round($rows->sum('thirteenth_month'), 2)) >= 0.01
                ),
            ] : null,
            'success' => true,
            'message' => '13th month pay calculated.',
            'year' => $year,
            'include_draft' => $includeDraft,
            'deadline' => Carbon::create($year, 12, 24)->toDateString(),
            'coverage' => $coverage,
            'data' => $rows,
            'totals' => [
                'employees' => $rows->count(),
                'active' => $rows->where('active', true)->count(),
                'separated' => $rows->where('active', false)->count(),
                'basic_pay' => round($rows->sum('basic_pay'), 2),
                'deductions' => round($rows->sum('deductions'), 2),
                'earned_basic' => round($rows->sum('earned_basic'), 2),
                'thirteenth_month' => round($rows->sum('thirteenth_month'), 2),
                'taxable_excess' => round($rows->sum('taxable_excess'), 2),
            ],
        ]);
    }

    /**
     * Save the calculation (finalized payroll only) for Reports › 13th Month Pay.
     *   POST /admin/payroll/thirteenth-month { year, company_id, payroll_group_id? }
     * The amounts are recalculated here, never taken from the request.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'company_id' => ['required', 'integer', 'exists:companies,id'],
            'payroll_group_id' => ['nullable', 'integer', 'exists:payroll_groups,id'],
        ]);

        $calculation = $this->service->save(
            (int) $validated['year'],
            (int) $validated['company_id'],
            isset($validated['payroll_group_id']) ? (int) $validated['payroll_group_id'] : null,
            $request->user(),
        );

        return response()->json([
            'success' => true,
            'message' => '13th month pay saved. It now shows in Reports › 13th Month Pay.',
            'data' => [...$calculation->summary(), 'outdated' => false],
        ], 201);
    }
}
