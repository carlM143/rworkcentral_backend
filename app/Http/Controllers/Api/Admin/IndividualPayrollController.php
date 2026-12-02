<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeePayrollGroupAssignment;
use App\Models\Payroll;
use App\Models\PayrollPeriod;
use App\Services\PayrollGenerationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Individual Payroll: pay selected employees in a period, e.g. employees who were
 * skipped in the regular payroll. HR creates (or picks) a period, searches the
 * employees who are not payrolled yet, and generates payroll for just those.
 */
class IndividualPayrollController extends Controller
{
    public function __construct(
        private readonly PayrollGenerationService $service
    ) {
    }

    private function companyId(Request $request): int
    {
        abort_unless($request->user(), 401, 'Unauthenticated.');

        if ($request->user()->company_id) {
            return (int) $request->user()->company_id;
        }

        return Company::mainId();
    }

    private function authorizePeriod(Request $request, PayrollPeriod $payrollPeriod): void
    {
        abort_unless(
            (int) $payrollPeriod->company_id === $this->companyId($request),
            404,
            'Payroll period not found.'
        );
    }

    /**
     * Employees not payrolled yet in this period (no finalized payroll), with what blocks them.
     * Employees with missing data are LISTED with their issues (can_generate = false),
     * so HR can find them by search and see why, instead of them disappearing.
     *
     * GET /api/admin/payroll-periods/{payrollPeriod}/individual-payroll/eligible-employees
     *   ?search=charles
     *   &not_payrolled=1      only employees skipped in an earlier processed period
     *   &only_ready=1         only employees that can be generated now
     *   &department_id=&payroll_group_id=&per_page=
     */
    public function eligibleEmployees(Request $request, PayrollPeriod $payrollPeriod): JsonResponse
    {
        $this->authorizePeriod($request, $payrollPeriod);

        $companyId = $this->companyId($request);

        $data = $request->validate([
            'payroll_group_id' => ['nullable', 'integer', 'exists:payroll_groups,id'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'search' => ['nullable', 'string', 'max:100'],
            'not_payrolled' => ['nullable', 'boolean'],
            'only_ready' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $period = $payrollPeriod;
        $start = $period->cutoff_start->format('Y-m-d');
        $end = $period->cutoff_end->format('Y-m-d');

        // Already paid in this period (finalized) = not listed. Drafts are listed so they can be regenerated.
        $payrollsHere = Payroll::query()
            ->where('payroll_period_id', $period->id)
            ->get(['employee_id', 'status'])
            ->keyBy('employee_id');

        $finalizedHere = $payrollsHere->where('status', 'finalized')->keys()->all();

        $employees = Employee::query()
            ->whereHas('department', fn ($q) => $q->where('company_id', $companyId))
            ->where('status', true)
            ->whereNotIn('id', $finalizedHere)
            ->with([
                'salarySetup.salaryType',
                'department:id,department_name,company_id',
                'latestEmployment',
            ])
            ->when($data['department_id'] ?? null, fn ($q, $id) => $q->where('department_id', $id))
            ->when($data['search'] ?? null, function ($q, $term) {
                $like = '%' . trim($term) . '%';

                $q->where(fn ($w) => $w
                    ->where('emp_id', 'like', $like)
                    ->orWhere('firstname', 'like', $like)
                    ->orWhere('lastname', 'like', $like)
                    ->orWhereRaw("CONCAT(firstname, ' ', lastname) LIKE ?", [$like])
                    ->orWhereRaw("CONCAT(lastname, ', ', firstname) LIKE ?", [$like]));
            })
            ->orderBy('lastname')
            ->orderBy('firstname')
            ->get();

        // Payroll group in effect for this period's cut-off (same rule as payroll generation)
        $assignments = $this->assignments($employees->pluck('id')->all(), $start, $end);

        $skippedIn = $this->skippedPeriods($companyId, $period, $employees);
        $paidElsewhere = $this->paidElsewhere($period, $employees->pluck('id')->all());

        $rows = $employees
            ->map(function (Employee $employee) use ($assignments, $payrollsHere, $skippedIn, $paidElsewhere) {
                $assignment = $assignments->get($employee->id);
                $salary = $employee->salarySetup;
                $issues = $this->issues($employee, $assignment, $paidElsewhere->get($employee->id));

                return [
                    'employee_id' => $employee->id,
                    'emp_id' => $employee->emp_id,
                    'name' => trim("{$employee->firstname} {$employee->lastname}"),
                    'department' => $employee->department?->department_name,
                    'payroll_group' => $assignment?->payrollGroup?->group_name,
                    'payroll_group_id' => $assignment?->payroll_group_id,
                    'frequency' => $assignment?->payrollGroup?->frequency,
                    'salary_type' => $salary?->salaryType?->type_name,
                    'basic_salary' => (float) ($salary?->basic_salary ?? 0),
                    'allowance' => (float) ($salary?->allowance ?? 0),
                    'has_draft' => $payrollsHere->has($employee->id),
                    'skipped_periods' => $skippedIn->get($employee->id, []),
                    'can_generate' => $issues === [],
                    'issues' => $issues,
                ];
            })
            ->when($data['payroll_group_id'] ?? null, fn (Collection $c, $id) => $c->where('payroll_group_id', (int) $id))
            ->when($data['not_payrolled'] ?? false, fn (Collection $c) => $c->filter(fn ($r) => $r['skipped_periods'] !== []))
            ->when($data['only_ready'] ?? false, fn (Collection $c) => $c->where('can_generate', true))
            ->values();

        $perPage = $data['per_page'] ?? 20;
        $page = LengthAwarePaginator::resolveCurrentPage();
        $paginated = new LengthAwarePaginator(
            $rows->forPage($page, $perPage)->values(),
            $rows->count(),
            $perPage,
            $page,
            ['path' => $request->url()]
        );

        $status = strtolower((string) $period->status);

        return response()->json([
            'success' => true,
            'message' => 'Eligible employees retrieved successfully.',
            'data' => [
                'period' => [
                    'id' => $period->id,
                    'period_name' => $period->period_name,
                    'cutoff_start' => $start,
                    'cutoff_end' => $end,
                    'status' => $period->status,
                    // generate() needs an open or processing period
                    'can_generate' => in_array($status, ['open', 'processing'], true),
                ],
                'rows' => $paginated->items(),
                'meta' => [
                    'current_page' => $paginated->currentPage(),
                    'last_page' => $paginated->lastPage(),
                    'per_page' => $paginated->perPage(),
                    'total' => $paginated->total(),
                    'from' => $paginated->firstItem() ?? 0,
                    'to' => $paginated->lastItem() ?? 0,
                    'ready' => $rows->where('can_generate', true)->count(),
                    'with_issues' => $rows->where('can_generate', false)->count(),
                ],
            ],
        ]);
    }

    /**
     * Generate individual payroll for selected employees (only them).
     *
     * POST /api/admin/payroll-periods/{payrollPeriod}/individual-payroll/generate
     * Body: { "employee_ids": [1, 2, 3] }
     */
    public function generate(Request $request, PayrollPeriod $payrollPeriod): JsonResponse
    {
        $this->authorizePeriod($request, $payrollPeriod);

        $data = $request->validate([
            'employee_ids' => ['required', 'array', 'min:1', 'max:50'],
            'employee_ids.*' => ['integer', 'distinct', 'exists:employees,id'],
        ]);

        $companyId = $this->companyId($request);

        // Verify payroll period is open or processing
        $status = strtolower((string) $payrollPeriod->status);
        if (!in_array($status, ['open', 'processing'], true)) {
            throw ValidationException::withMessages([
                'status' => 'Open the payroll period before generating payroll.',
            ]);
        }

        // Get the employees and verify they belong to the company
        $employees = Employee::query()
            ->whereIn('id', $data['employee_ids'])
            ->whereHas('department', fn ($q) => $q->where('company_id', $companyId))
            ->where('status', true)
            ->with('salarySetup.salaryType')
            ->get();

        if ($employees->isEmpty()) {
            throw ValidationException::withMessages([
                'employee_ids' => 'No valid employees found.',
            ]);
        }

        // Check for existing finalized payrolls
        $existingPayrolls = Payroll::query()
            ->where('payroll_period_id', $payrollPeriod->id)
            ->whereIn('employee_id', $data['employee_ids'])
            ->where('status', 'finalized')
            ->pluck('employee_id')
            ->toArray();

        if (!empty($existingPayrolls)) {
            throw ValidationException::withMessages([
                'employee_ids' => 'Some employees already have finalized payroll for this period.',
            ]);
        }

        $assignments = $this->assignments(
            $data['employee_ids'],
            $payrollPeriod->cutoff_start->format('Y-m-d'),
            $payrollPeriod->cutoff_end->format('Y-m-d')
        );

        $paidElsewhere = $this->paidElsewhere($payrollPeriod, $employees->pluck('id')->all());

        // Validate each employee has required data (same checks as the eligible list)
        $skipped = [];
        $validEmployeeIds = [];

        foreach ($employees as $employee) {
            $issues = $this->issues($employee, $assignments->get($employee->id), $paidElsewhere->get($employee->id));

            if ($issues) {
                $skipped[] = [
                    'employee_id' => $employee->id,
                    'name' => trim("{$employee->lastname}, {$employee->firstname}"),
                    'reason' => implode(' ', $issues),
                ];
                continue;
            }

            $validEmployeeIds[] = $employee->id;
        }

        if (empty($validEmployeeIds)) {
            return response()->json([
                'success' => false,
                'message' => 'No eligible employees to generate payroll for.',
                'data' => [
                    'generated' => [],
                    'skipped' => $skipped,
                    'warnings' => [],
                ],
            ], 200);
        }

        // Only the selected, valid employees are calculated; nobody else in the period is touched
        $result = $this->service->generate(
            $payrollPeriod,
            null,
            $request->user()?->id,
            $validEmployeeIds
        );

        $allSkipped = array_merge($skipped, $result['skipped']);
        $generated = count($result['generated']);

        $message = $generated
            ? "Individual payroll generated for {$generated} employee(s)."
            : 'No individual payroll records were generated.';

        if ($allSkipped) {
            $message .= ' ' . count($allSkipped) . ' skipped.';
        }

        if ($result['warnings']) {
            $message .= ' Review ' . count($result['warnings']) . ' employee(s) with warnings.';
        }

        if ($status === 'open' && $generated > 0) {
            $payrollPeriod->update(['status' => 'processing']);
        }

        if ($generated > 0) {
            $payrollPeriod->recordActivity('individual_generated', $request->user(), [
                'employees' => $generated,
                'skipped' => count($allSkipped),
            ]);
        }

        return response()->json([
            'success' => $generated > 0,
            'message' => $message,
            'data' => [
                'generated' => $result['generated'],
                'skipped' => $allSkipped,
                'warnings' => $result['warnings'],
            ],
        ], $generated > 0 ? 201 : 200);
    }

    /**
     * Payroll periods can share dates (e.g. a second period for employees skipped in the first),
     * so an employee who already has payroll in ANOTHER period whose pay period overlaps this
     * one is blocked, to avoid paying the same days twice.
     *
     * @return Collection<int, string> employee_id => period name
     */
    private function paidElsewhere(PayrollPeriod $period, array $employeeIds): Collection
    {
        return Payroll::query()
            ->join('payroll_periods', 'payroll_periods.id', '=', 'payrolls.payroll_period_id')
            ->whereIn('payrolls.employee_id', $employeeIds)
            ->where('payroll_periods.id', '!=', $period->id)
            ->where('payroll_periods.company_id', $period->company_id)
            ->where('payroll_periods.status', '!=', 'cancelled')
            ->whereDate('payroll_periods.pay_period_start', '<=', $period->pay_period_end)
            ->whereDate('payroll_periods.pay_period_end', '>=', $period->pay_period_start)
            ->get(['payrolls.employee_id', 'payroll_periods.id as period_id', 'payroll_periods.period_name'])
            ->mapWithKeys(fn ($row) => [
                (int) $row->employee_id => $row->period_name ?: "Payroll Period #{$row->period_id}",
            ]);
    }

    /** Latest payroll group assignment per employee that is in effect during the cut-off. */
    private function assignments(array $employeeIds, string $start, string $end): Collection
    {
        return EmployeePayrollGroupAssignment::query()
            ->with('payrollGroup:id,group_name,frequency')
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('effective_from', '<=', $end)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $start))
            ->orderBy('effective_from')
            ->get()
            ->groupBy('employee_id')
            ->map(fn ($history) => $history->last());
    }

    /**
     * Why an employee cannot be generated yet (empty = ready). Same checks as payroll generation.
     *
     * @return string[]
     */
    private function issues(Employee $employee, ?EmployeePayrollGroupAssignment $assignment, ?string $paidIn = null): array
    {
        $salary = $employee->salarySetup;
        $issues = [];

        if ($paidIn) {
            $issues[] = "Already has payroll for these dates in \"{$paidIn}\".";
        }

        if (!$salary || (float) $salary->basic_salary <= 0) {
            $issues[] = 'No salary setup or basic salary.';
        } elseif (!$salary->salary_type_id) {
            $issues[] = 'Salary type is not set.';
        }

        if ($salary && (blank($salary->bank_name) || blank($salary->account_name) || blank($salary->account_number))) {
            $issues[] = 'Bank details are incomplete.';
        }

        if (!$assignment) {
            $issues[] = 'No active payroll group assignment for this period.';
        }

        return $issues;
    }

    /**
     * Earlier processed periods (ones that already have payroll) where the employee has
     * no payroll, counting only periods that end on/after the employee's hire date.
     *
     * @return Collection<int, array<int, array{id: int, period_name: ?string}>>
     */
    private function skippedPeriods(int $companyId, PayrollPeriod $current, Collection $employees): Collection
    {
        $periods = PayrollPeriod::query()
            ->where('company_id', $companyId)
            ->where('id', '!=', $current->id)
            ->whereDate('cutoff_end', '<', $current->cutoff_start->format('Y-m-d'))
            ->whereHas('payrolls')
            ->orderByDesc('cutoff_end')
            ->limit(12)
            ->get(['id', 'period_name', 'cutoff_end']);

        if ($periods->isEmpty() || $employees->isEmpty()) {
            return collect();
        }

        $paid = Payroll::query()
            ->whereIn('payroll_period_id', $periods->pluck('id'))
            ->whereIn('employee_id', $employees->pluck('id'))
            ->get(['employee_id', 'payroll_period_id'])
            ->groupBy('employee_id')
            ->map(fn ($rows) => $rows->pluck('payroll_period_id')->map(fn ($id) => (int) $id)->all());

        return $employees->mapWithKeys(function (Employee $employee) use ($periods, $paid) {
            $hired = $employee->latestEmployment?->date_hired;
            $hiredOn = $hired ? Carbon::parse($hired)->format('Y-m-d') : null;
            $paidIn = $paid->get($employee->id, []);

            $missing = $periods
                ->filter(fn (PayrollPeriod $p) => !in_array((int) $p->id, $paidIn, true)
                    && ($hiredOn === null || $p->cutoff_end->format('Y-m-d') >= $hiredOn))
                ->map(fn (PayrollPeriod $p) => ['id' => $p->id, 'period_name' => $p->period_name])
                ->values()
                ->all();

            return [$employee->id => $missing];
        });
    }

    /**
     * Get individual payroll records for a period (for review before finalizing).
     *
     * GET /api/admin/payroll-periods/{payrollPeriod}/individual-payroll
     */
    public function index(Request $request, PayrollPeriod $payrollPeriod): JsonResponse
    {
        $this->authorizePeriod($request, $payrollPeriod);

        $data = $request->validate([
            'employee_ids' => ['sometimes', 'array'],
            'employee_ids.*' => ['integer'],
            'status' => ['nullable', 'in:draft,finalized'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $query = Payroll::query()
            ->where('payroll_period_id', $payrollPeriod->id)
            ->when($data['employee_ids'] ?? null, fn ($q, $ids) => $q->whereIn('employee_id', $ids))
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->with([
                'employee:id,emp_id,firstname,lastname,department_id',
                'employee.department',
                'payrollGroup:id,group_name',
            ])
            ->orderBy('id');

        $page = $query->paginate($data['per_page'] ?? 20);

        $rows = collect($page->items())->map(function (Payroll $p) use ($payrollPeriod) {
            $period = $payrollPeriod;

            $additionalAllowances = collect($p->breakdown['additional_allowances'] ?? [])
                ->map(fn ($line) => [
                    'allowance_name' => $line['allowance_name'] ?? null,
                    'monthly_amount' => (float) ($line['monthly_amount'] ?? 0),
                    'amount' => (float) ($line['amount'] ?? 0),
                ])
                ->values();

            $additionalAllowancePay = round($additionalAllowances->sum('amount'), 2);

            return [
                'payroll_id' => $p->id,
                'payslip_no' => $period ? sprintf(
                    'PS-%s-%d-%05d',
                    ($period->pay_period_start ?? $period->cutoff_end)->format('Ym'),
                    (int) $period->cutoff_number,
                    $p->id
                ) : null,
                'employee' => [
                    'emp_id' => $p->employee?->emp_id,
                    'name' => trim("{$p->employee?->firstname} {$p->employee?->lastname}"),
                    'department' => $p->employee?->department?->department_name,
                ],
                'payroll_group' => $p->payrollGroup?->group_name,
                'period' => $period ? [
                    'id' => $period->id,
                    'period_name' => $period->period_name,
                    'pay_period_start' => $period->pay_period_start?->format('Y-m-d'),
                    'pay_period_end' => $period->pay_period_end?->format('Y-m-d'),
                    'payment_date' => $period->payment_date?->format('Y-m-d'),
                ] : null,
                'basic_pay' => (float) $p->basic_pay,
                'overtime_pay' => (float) $p->overtime_pay,
                'allowance_pay' => (float) $p->allowance_pay,
                'base_allowance_pay' => round((float) $p->allowance_pay - $additionalAllowancePay, 2),
                'additional_allowance_pay' => $additionalAllowancePay,
                'additional_allowances' => $additionalAllowances,
                'gross_pay' => (float) $p->gross_pay,
                'total_deductions' => (float) $p->total_deductions,
                'net_pay' => (float) $p->net_pay,
                'status' => $p->status,
                'incomplete_logs' => $p->breakdown['incomplete_logs'] ?? [],
            ];
        });

        return response()->json([
            'success' => true,
            'message' => 'Individual payroll records retrieved successfully.',
            'data' => [
                'rows' => $rows,
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'per_page' => $page->perPage(),
                    'total' => $page->total(),
                    'from' => $page->firstItem() ?? 0,
                    'to' => $page->lastItem() ?? 0,
                ],
            ],
        ]);
    }

    /**
     * Delete individual payroll records (draft only) for selected employees.
     *
     * DELETE /api/admin/payroll-periods/{payrollPeriod}/individual-payroll
     * Body: { "employee_ids": [1, 2, 3] }
     */
    public function destroy(Request $request, PayrollPeriod $payrollPeriod): JsonResponse
    {
        $this->authorizePeriod($request, $payrollPeriod);

        $data = $request->validate([
            'employee_ids' => ['required', 'array', 'min:1'],
            'employee_ids.*' => ['integer', 'distinct'],
        ]);

        $payrolls = Payroll::query()
            ->where('payroll_period_id', $payrollPeriod->id)
            ->whereIn('employee_id', $data['employee_ids'])
            ->where('status', 'draft')
            ->get();

        if ($payrolls->isEmpty()) {
            throw ValidationException::withMessages([
                'employee_ids' => 'No draft individual payroll records found to delete.',
            ]);
        }

        $deleted = 0;
        foreach ($payrolls as $payroll) {
            $payroll->contributions()->delete();
            $payroll->holidayPays()->delete();
            $payroll->delete();
            $deleted++;
        }

        $payrollPeriod->recordActivity('individual_deleted', $request->user(), [
            'employees' => $deleted,
            'employee_ids' => $payrolls->pluck('employee_id')->map(fn ($id) => (int) $id)->values()->all(),
        ]);

        return response()->json([
            'success' => true,
            'message' => "{$deleted} individual payroll record(s) deleted.",
            'data' => ['deleted' => $deleted],
        ]);
    }
}
