<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreEmployeeRequest;
use App\Http\Requests\Admin\UpdateEmployeeRequest;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Department;
use App\Models\Location;
use App\Models\Position;
use App\Models\EmploymentType;
use App\Services\EmployeeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmployeeController extends Controller
{
    private const LIST_RELATIONSHIPS = [
        'employments.location',
        'department.company:id,company_name',
        'user.role',
        'contactInformation',
        'employments.employmentType',
        'employments.department',
        'employments.position',
        'employments.workSchedule.scheduleType',
        'employments.workSchedule.days',
    ];

    private const DETAIL_RELATIONSHIPS = [
        'employments.location',
        // The employee's company (preselects the Company dropdown on Edit)
        'department.company:id,company_name',
        'user.role',
        'contactInformation',
        'employments.employmentType',
        'employments.department',
        'employments.position',
        'employments.workSchedule.scheduleType',
        'employments.workSchedule.days',

        // Government Requirements
        'governmentRequirements',

        // Employee Salary Setup
        'salarySetup.salaryType',

        // Historical Payroll Records
        'payrolls.salaryType',
        'payrolls.payrollGroup',

        // Emergency Contacts
        'contactPersons',

        // Employee Documents
        'documents.employmentDocument',
    ];

    public function __construct(
        private EmployeeService $employeeService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = Employee::query()->with(self::LIST_RELATIONSHIPS);

        if ($request->filled('search')) {
            $search = $request->string('search')->trim()->toString();

            $query->where(function ($query) use ($search) {
                $query->where('emp_id', 'like', "%{$search}%")
                    ->orWhere('biometric_no', 'like', "%{$search}%")
                    ->orWhere('firstname', 'like', "%{$search}%")
                    ->orWhere('middlename', 'like', "%{$search}%")
                    ->orWhere('lastname', 'like', "%{$search}%")
                    ->orWhereHas('contactInformation', function ($query) use ($search) {
                        $query->where('email', 'like', "%{$search}%")
                            ->orWhere('mobile', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('company_id')) {
            $query->whereHas('department', fn ($q) => $q->where('company_id', $request->integer('company_id')));
        }

        if ($request->filled('department_id')) {
            $query->where('department_id', $request->integer('department_id'));
        }

        if ($request->filled('employment_type_id')) {
            $query->whereHas('employments', function ($query) use ($request) {
                $query->where('employment_type_id', $request->integer('employment_type_id'));
            });
        }

        if ($request->filled('position_id')) {
            $query->whereHas('employments', function ($query) use ($request) {
                $query->where('position_id', $request->integer('position_id'));
            });
        }

        if ($request->has('status') && $request->input('status') !== '') {
            $query->where('status', $request->boolean('status'));
        }

        return response()->json([
            'success' => true,
            'message' => 'Employees retrieved successfully.',
            'data' => $query->latest('id')->get(),
        ]);
    }

    public function store(StoreEmployeeRequest $request): JsonResponse
    {
        $employee = $this->employeeService->create($this->withoutCompany($request->validated()));

        return response()->json([
            'success' => true,
            'message' => 'Employee created successfully.',
            'data' => [
                'id' => $employee->id,
                'emp_id' => $employee->emp_id,
                'firstname' => $employee->firstname,
                'lastname' => $employee->lastname,
            ],
        ], 201);
    }

    public function show(Employee $employee): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Employee retrieved successfully.',
            'data' => $employee->load(self::DETAIL_RELATIONSHIPS),
        ]);
    }

    public function update(UpdateEmployeeRequest $request, Employee $employee): JsonResponse
    {
        $employee = $this->employeeService->update($employee, $this->withoutCompany($request->validated()));

        return response()->json([
            'success' => true,
            'message' => 'Employee updated successfully.',
            'data' => $employee->load(self::DETAIL_RELATIONSHIPS),
        ]);
    }

    public function deactivate(Employee $employee): JsonResponse
    {
        $employee->update(['status' => false]);

        return response()->json([
            'success' => true,
            'message' => 'Employee deactivated successfully.',
            'data' => $employee->fresh()->load(self::LIST_RELATIONSHIPS),
        ]);
    }

    
    public function reactivate(Employee $employee): JsonResponse
    {
        $employee->update(['status' => true]);

        return response()->json([
            'success' => true,
            'message' => 'Employee reactivated successfully.',
            'data' => $employee->fresh()->load(self::LIST_RELATIONSHIPS),
        ]);
    }

    
    public function filterOptions(): JsonResponse
    {
        $departments = Department::query()
            ->get()
            ->map(fn ($department) => [
                'id' => (int) $department->id,
                'name' => (string) $department->department_name,
            ])
            ->filter(fn ($item) => $item['name'] !== '')
            ->sortBy('name')
            ->values();

        $positions = Position::query()
            ->get()
            ->map(fn ($position) => [
                'id' => (int) $position->id,
                'name' => (string) $position->position,
            ])
            ->filter(fn ($item) => $item['name'] !== '')
            ->sortBy('name')
            ->values();

        $employmentTypes = EmploymentType::query()
            ->get()
            ->map(fn ($type) => [
                'id' => (int) $type->id,
                'name' => (string) (
                    $type->type_name
                    ?? $type->name
                    ?? $type->employment_type
                    ?? ''
                ),
            ])
            ->filter(fn ($item) => $item['name'] !== '')
            ->sortBy('name')
            ->values();

        return response()->json([
            'success' => true,
            'message' => 'Employee filter options retrieved successfully.',
            'data' => [
                'departments' => $departments,
                'positions' => $positions,
                'employment_types' => $employmentTypes,
            ],
        ]);
    }

    /**
     * GET /api/admin/employees/form-options?company_id=&department_id=
     *
     * Dropdowns for the Create / Edit Employee form, in order:
     *  1. companies                       always
     *  2. locations + departments         when company_id is given (only that company's)
     *  3. positions                       when department_id is given (only that department's)
     * Only active records are listed.
     */
    public function formOptions(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
        ]);

        $companyId = $filters['company_id'] ?? null;
        $departmentId = $filters['department_id'] ?? null;

        // A department from another company gives no positions
        if ($companyId && $departmentId
            && ! Department::whereKey($departmentId)->where('company_id', $companyId)->exists()) {
            $departmentId = null;
        }

        return response()->json([
            'success' => true,
            'message' => 'Employee form options retrieved successfully.',
            'data' => [
                'companies' => Company::query()
                    ->where('status', true)
                    ->orderBy('company_name')
                    ->get(['id', 'company_name']),

                // Locations linked to the company (company_location)
                'locations' => $companyId
                    ? Location::query()
                        ->whereHas('companies', fn ($q) => $q->where('companies.id', $companyId))
                        ->where('status', true)
                        ->orderBy('location_name')
                        ->get(['id', 'location_name', 'city', 'province'])
                    : [],

                'departments' => $companyId
                    ? Department::query()
                        ->where('company_id', $companyId)
                        ->where('status', true)
                        ->orderBy('department_name')
                        ->get(['id', 'company_id', 'department_name', 'department_code'])
                    : [],

                'positions' => $departmentId
                    ? Position::query()
                        ->where('department_id', $departmentId)
                        ->where('status', true)
                        ->orderBy('position')
                        ->get(['id', 'department_id', 'position'])
                    : [],
            ],
        ]);
    }

    /** The company only drives the dropdowns and validation; the employment stores the department. */
    private function withoutCompany(array $data): array
    {
        unset($data['employment']['company_id']);

        return $data;
    }

}
