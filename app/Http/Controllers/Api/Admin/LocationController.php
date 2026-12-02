<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Location;
use App\Models\WageOrder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Independent work locations. Companies link to them on the Company form (location_ids).
 * Name + city are unique. region_code / wage_classification set the minimum wage region
 * (same values as Compensation › Regional Rates).
 */
class LocationController extends Controller
{
    private const COMPANIES = 'companies:id,company_name';

    // GET /api/admin/locations?company_id=&status=1|0&search=
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'company_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $locations = Location::query()
            ->with(self::COMPANIES)
            ->withCount('employments')
            ->when($filters['company_id'] ?? null, fn ($q, $id) => $q->whereHas('companies', fn ($c) => $c->where('companies.id', $id)))
            ->when(isset($filters['status']), fn ($q) => $q->where('status', $request->boolean('status')))
            ->when($filters['search'] ?? null, function ($q, string $term) {
                $like = '%' . trim($term) . '%';

                $q->where(fn ($w) => $w
                    ->where('location_name', 'like', $like)
                    ->orWhere('city', 'like', $like)
                    ->orWhere('province', 'like', $like));
            })
            ->orderBy('location_name')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Locations retrieved successfully.',
            'data' => $locations,
        ]);
    }

    // POST /api/admin/locations
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules($request));

        $location = Location::create([
            ...$validated,
            'status' => $validated['status'] ?? true,
            'wage_classification' => $validated['wage_classification'] ?? 'non_agriculture',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Location created successfully.',
            'data' => $this->reload($location),
        ], 201);
    }

    // GET /api/admin/locations/{location}
    public function show(Location $location): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Location retrieved successfully.',
            'data' => $this->reload($location),
        ]);
    }

    // PUT/PATCH /api/admin/locations/{location}
    public function update(Request $request, Location $location): JsonResponse
    {
        $location->update($request->validate($this->rules($request, $location)));

        return response()->json([
            'success' => true,
            'message' => 'Location updated successfully.',
            'data' => $this->reload($location->fresh()),
        ]);
    }

    // DELETE /api/admin/locations/{location}
    public function destroy(Location $location): JsonResponse
    {
        if ($this->inUse($location)) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete a location used by employees, holidays or calendar events. Set it to inactive instead.',
            ], 409);
        }

        // A company keeps at least one location
        $onlyLocationOf = $location->companies()
            ->withCount('locations')
            ->get()
            ->filter(fn ($company) => $company->locations_count <= 1)
            ->pluck('company_name');

        if ($onlyLocationOf->isNotEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'This is the only location of ' . $onlyLocationOf->join(', ', ' and ') . '. A company must have at least one location.',
            ], 409);
        }

        try {
            DB::transaction(function () use ($location) {
                $location->companies()->detach();
                $location->delete();
            });
        } catch (QueryException $e) {
            if (in_array($e->getCode(), ['23000', '23503'], true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'This location is referenced by existing records.',
                ], 409);
            }

            throw $e;
        }

        return response()->json([
            'success' => true,
            'message' => 'Location deleted successfully.',
        ]);
    }

    private function rules(Request $request, ?Location $location = null): array
    {
        $required = $location ? 'sometimes' : 'required';
        $city = $request->input('city', $location?->city);

        return [
            'location_name' => [
                $required,
                'string',
                'max:255',
                Rule::unique('locations', 'location_name')
                    ->where('city', $city)
                    ->ignore($location?->id),
            ],
            'city' => [$required, 'string', 'max:255'],
            'province' => ['nullable', 'string', 'max:255'],
            'region_code' => ['nullable', Rule::in(array_keys(WageOrder::REGIONS))],
            'wage_classification' => ['nullable', Rule::in(array_keys(WageOrder::CLASSIFICATIONS))],
            'status' => ['sometimes', 'boolean'],
        ];
    }

    private function inUse(Location $location): bool
    {
        return $location->employments()->exists()
            || DB::table('holiday_locations')->where('location_id', $location->id)->exists()
            || (Schema::hasTable('company_calendar_event_locations')
                && DB::table('company_calendar_event_locations')->where('location_id', $location->id)->exists());
    }

    private function reload(Location $location): Location
    {
        return $location->load(self::COMPANIES)->loadCount('employments');
    }
}
