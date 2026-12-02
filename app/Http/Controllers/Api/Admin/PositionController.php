<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Position;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Positions belong to a department, and departments belong to one of the system's companies.
 * Optional filters: ?company_id= and ?department_id=
 */
class PositionController extends Controller
{
    private const DEPARTMENT = 'department:id,company_id,department_name,department_code';

    public function index(Request $request)
    {
        $filters = $request->validate([
            'company_id' => ['nullable', 'integer'],
            'department_id' => ['nullable', 'integer'],
        ]);

        $positions = Position::query()
            ->when($filters['department_id'] ?? null, fn ($q, $id) => $q->where('department_id', $id))
            ->when($filters['company_id'] ?? null, fn ($q, $id) => $q
                ->whereHas('department', fn ($d) => $d->where('company_id', $id)))
            ->with([self::DEPARTMENT, 'department.company:id,company_name'])
            ->orderBy('position')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Positions retrieved successfully.',
            'data' => $positions,
        ]);
    }

    public function store(Request $request)
    {
        $position = Position::create($this->validated($request));

        return response()->json([
            'success' => true,
            'message' => 'Position created successfully.',
            'data' => $position->load([self::DEPARTMENT, 'department.company:id,company_name']),
        ], 201);
    }

    public function show(Position $position)
    {
        return response()->json([
            'success' => true,
            'message' => 'Position retrieved successfully.',
            'data' => $position->load([self::DEPARTMENT, 'department.company:id,company_name']),
        ]);
    }

    public function update(Request $request, Position $position)
    {
        $position->update($this->validated($request));

        return response()->json([
            'success' => true,
            'message' => 'Position updated successfully.',
            'data' => $position->load([self::DEPARTMENT, 'department.company:id,company_name']),
        ]);
    }

    public function destroy(Position $position)
    {
        $position->delete();

        return response()->json([
            'success' => true,
            'message' => 'Position deleted successfully.',
        ]);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'department_id' => ['required', 'integer', Rule::exists('departments', 'id')],
            'position' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string'],
            'status' => ['required', 'boolean'],
        ]);
    }
}
