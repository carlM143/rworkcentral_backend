<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Location;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class CompanyController extends Controller
{
    private const RELATIONS = [
        'admin:id,name,email',
        'locations',
    ];

    private function formatCompany(Company $company): array
    {
        $company->loadMissing(self::RELATIONS);
        $company->loadCount([
            'departments',
            'payrollPeriods',
            'contributionDeductionSettings',
        ]);

        $employeeCount = \App\Models\Employee::query()
            ->whereIn('department_id', $company->departments()->select('id'))
            ->count();

        $data = $company->toArray();
        $data['employees_count'] = $employeeCount;

        return $data;
    }

    public function index(Request $request): JsonResponse
    {
        $query = Company::query()
            ->with(self::RELATIONS)
            ->withCount(['departments', 'payrollPeriods']);

        if ($request->filled('search')) {
            $search = $request->string('search')->trim()->toString();
            $query->where(function ($q) use ($search) {
                $q->where('company_name', 'like', "%{$search}%")
                    ->orWhereHas('locations', fn ($location) => $location->where('location_name', 'like', "%{$search}%")->orWhere('city', 'like', "%{$search}%"));
            });
        }

        if ($request->filled('status')) {
            $status = strtolower($request->string('status')->trim()->toString());
            $query->where('status', in_array($status, ['active', '1', 'true'], true));
        }

        $companies = $query->orderBy('company_name')->get();

        return response()->json([
            'success' => true,
            'message' => 'Companies retrieved successfully.',
            'data' => $companies,
        ]);
    }

    public function current(): JsonResponse
    {
        // The main (first) company, used by screens that are not company-aware yet
        $company = Company::query()->orderBy('id')->first();

        if (!$company) {
            return response()->json([
                'success' => false,
                'message' => 'No company profile found.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Current company profile retrieved successfully.',
            'data' => $this->formatCompany($company),
        ]);
    }

    /**
     * GET /api/admin/companies/location-options
     * Active locations for the multi-select on the Create / Edit Company form (send their ids in location_ids).
     */
    public function locationOptions(): JsonResponse
    {
        $options = Location::query()
            ->where('status', true)
            ->orderBy('location_name')
            ->get(['id', 'location_name', 'city', 'province'])
            ->map(fn (Location $l) => [
                'id' => $l->id,
                'location_name' => $l->location_name,
                'city' => $l->city,
                'province' => $l->province,
                'label' => $l->location_name . ' (' . $l->city . ')',
            ]);

        return response()->json([
            'success' => true,
            'message' => 'Location options retrieved successfully.',
            'data' => $options,
        ]);
    }

    // POST /api/admin/companies  { company_name, location_ids: [..], status }
    public function store(Request $request): JsonResponse
    {
        // The system (mother company) can hold several companies; departments pick one of them.
        // Locations are independent (Admin › Locations); the company is linked to the selected ones.
        $validated = $request->validate([
            'company_name' => ['required', 'string', 'max:255', 'unique:companies,company_name'],
            ...$this->locationRules(),
            'status' => ['nullable', 'boolean'],
        ], $this->locationMessages());

        $company = DB::transaction(function () use ($request, $validated) {
            $company = Company::create([
                'admin_id' => $request->user()->id,
                'company_name' => $validated['company_name'],
                'status' => $validated['status'] ?? true,
            ]);

            $company->locations()->sync($validated['location_ids']);

            return $company;
        });

        return response()->json([
            'success' => true,
            'message' => 'Company created successfully.',
            'data' => $this->formatCompany($company),
        ], 201);
    }

    public function show(Company $company): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Company profile retrieved successfully.',
            'data' => $this->formatCompany($company),
        ]);
    }

    // PUT /api/admin/companies/{company}  { company_name, location_ids: [..] (optional: replaces the links), status }
    public function update(Request $request, Company $company): JsonResponse
    {
        $validated = $request->validate([
            'company_name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('companies', 'company_name')->ignore($company->id),
            ],
            ...$this->locationRules(false),
            'status' => ['nullable', 'boolean'],
        ], $this->locationMessages());

        if (array_key_exists('location_ids', $validated)) {
            $unlinked = $company->locations()
                ->whereNotIn('locations.id', $validated['location_ids'])
                ->get();

            // Employees of this company still assigned to a location being unlinked
            $inUse = $unlinked->filter(fn (Location $location) => $location->employments()
                ->whereIn('department_id', $company->departments()->select('id'))
                ->exists());

            if ($inUse->isNotEmpty()) {
                $message = 'Cannot remove ' . $inUse->pluck('location_name')->join(', ', ' and ')
                    . ' because employees of this company are still assigned to it.';

                return response()->json([
                    'success' => false,
                    'message' => $message,
                    'errors' => ['location_ids' => [$message]],
                ], 422);
            }
        }

        DB::transaction(function () use ($company, $validated) {
            $company->update([
                'company_name' => $validated['company_name'],
                'status' => $validated['status'] ?? $company->status,
            ]);

            if (array_key_exists('location_ids', $validated)) {
                $company->locations()->sync($validated['location_ids']);
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Company information updated successfully.',
            'data' => $this->formatCompany($company->fresh()),
        ]);
    }

    public function destroy(Company $company): JsonResponse
    {
        if (
            $company->departments()->exists() ||
            $company->payrollPeriods()->exists() ||
            $company->contributionDeductionSettings()->exists()
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete this company because it has departments, payroll periods, or contribution settings associated with it.',
            ], 409);
        }

        // Locations are independent: only the links are removed
        DB::transaction(function () use ($company) {
            $company->locations()->detach();
            $company->delete();
        });

        return response()->json([
            'success' => true,
            'message' => 'Company deleted successfully.',
        ]);
    }

    private function locationRules(bool $required = true): array
    {
        return [
            'location_ids' => [$required ? 'required' : 'sometimes', 'array', 'min:1'],
            'location_ids.*' => ['integer', 'distinct', Rule::exists('locations', 'id')],
        ];
    }

    private function locationMessages(): array
    {
        return [
            'location_ids.required' => 'Select at least one location.',
            'location_ids.min' => 'Select at least one location.',
        ];
    }
}
