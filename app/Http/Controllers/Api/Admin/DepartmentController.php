<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Department;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Departments of every company in the system (e.g. mother company RBDB with several companies).
 * The company is picked from a dropdown (GET /api/admin/companies?status=active).
 * Department name and code are unique per company.
 */
class DepartmentController extends Controller
{
    private const COMPANY = 'company:id,company_name,status';

    private function departmentQuery()
    {
        return Department::query()
            ->with(self::COMPANY)
            ->withCount(['positions', 'employments']);
    }

    // GET ALL
    // Optional: ?search=&status=1|0&company_id=
    public function index(Request $request)
    {
        $request->validate([
            'status' => ['nullable', 'boolean'],
            'company_id' => ['nullable', 'integer'],
        ]);

        $query = $this->departmentQuery()
            ->when($request->filled('company_id'), fn ($q) => $q->where('company_id', $request->integer('company_id')));

        if ($request->filled('search')) {
            $search = $request->input('search');

            $query->where(function ($q) use ($search) {
                $q->where('department_name', 'like', "%{$search}%")
                  ->orWhere('department_code', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status') || $request->input('status') === '0') {
            $query->where('status', $request->boolean('status'));
        }

        return response()->json([
            'success' => true,
            'message' => 'Departments retrieved successfully.',
            'data' => $query->orderBy('department_name')->get(),
        ]);
    }

    // CREATE
    public function store(Request $request)
    {
        $this->normalizeCode($request);

        $companyId = $request->integer('company_id');

        $validated = $request->validate([
            'company_id' => [
                'required',
                'integer',
                Rule::exists('companies', 'id')->where('status', true),
            ],
            'department_name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('departments', 'department_name')
                    ->where('company_id', $companyId),
            ],
            'department_code' => [
                'required',
                'string',
                'max:20',
                Rule::unique('departments', 'department_code')
                    ->where('company_id', $companyId),
            ],
            'status' => ['sometimes', 'boolean'],
        ], [
            'company_id.exists' => 'The selected company does not exist or is inactive.',
        ]);

        $department = Department::create([
            'admin_id' => $request->user()->id,
            'company_id' => $validated['company_id'],
            'department_name' => $validated['department_name'],
            'department_code' => $validated['department_code'],
            'status' => $validated['status'] ?? true,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Department created successfully.',
            'data' => $this->reload($department),
        ], 201);
    }

    // SHOW
    public function show(Department $department)
    {
        return response()->json([
            'success' => true,
            'message' => 'Department retrieved successfully.',
            'data' => $this->reload($department),
        ]);
    }

    // UPDATE
    public function update(Request $request, Department $department)
    {
        if ($request->exists('department_code')) {
            $this->normalizeCode($request);
        }

        // Name and code must be unique in the company the department will belong to
        $companyId = $request->filled('company_id')
            ? $request->integer('company_id')
            : $department->company_id;

        $validated = $request->validate([
            'company_id' => [
                'sometimes',
                'required',
                'integer',
                Rule::exists('companies', 'id')->where('status', true),
            ],
            'department_name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('departments', 'department_name')
                    ->where('company_id', $companyId)
                    ->ignore($department->id),
            ],
            'department_code' => [
                'sometimes',
                'required',
                'string',
                'max:20',
                Rule::unique('departments', 'department_code')
                    ->where('company_id', $companyId)
                    ->ignore($department->id),
            ],
            'status' => ['sometimes', 'boolean'],
        ], [
            'company_id.exists' => 'The selected company does not exist or is inactive.',
        ]);

        // Moving to another company: the current name/code must also be free there
        if ($companyId !== $department->company_id) {
            $clash = Department::query()
                ->where('company_id', $companyId)
                ->whereKeyNot($department->id)
                ->where(fn ($q) => $q
                    ->where('department_name', $validated['department_name'] ?? $department->department_name)
                    ->orWhere('department_code', $validated['department_code'] ?? $department->department_code))
                ->exists();

            if ($clash) {
                return response()->json([
                    'success' => false,
                    'message' => 'The selected company already has a department with this name or code.',
                    'errors' => ['company_id' => ['The selected company already has a department with this name or code.']],
                ], 422);
            }
        }

        $department->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Department updated successfully.',
            'data' => $this->reload($department->fresh()),
        ]);
    }

    // DELETE
    public function destroy(Department $department)
    {
        if (
            $department->positions()->exists() ||
            $department->employments()->exists()
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete a department with existing positions or employee assignments.',
            ], 409);
        }

        try {
            $department->delete();
        } catch (QueryException $e) {
            if (in_array($e->getCode(), ['23000', '23503'], true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'This department is referenced by existing records.',
                ], 409);
            }

            throw $e;
        }

        return response()->json([
            'success' => true,
            'message' => 'Department deleted successfully.',
        ]);
    }

    private function normalizeCode(Request $request): void
    {
        $request->merge([
            'department_code' => Str::upper(
                trim((string) $request->input('department_code', ''))
            ),
        ]);
    }

    private function reload(Department $department): Department
    {
        return $department->load(self::COMPANY)->loadCount(['positions', 'employments']);
    }
}
