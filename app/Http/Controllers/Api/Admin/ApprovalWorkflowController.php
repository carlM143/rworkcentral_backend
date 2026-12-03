<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Support\ApprovalWorkflow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ApprovalWorkflowController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(['company_id' => ['required', 'integer']]);

        $departmentIds = DB::table('departments')->where('company_id', $validated['company_id'])->pluck('id');

        $flows = DB::table('approval_workflows')
            ->whereIn('department_id', $departmentIds)
            ->get(['id', 'department_id', 'requires_approval']);

        $withPositions = DB::table('approval_workflow_levels')
            ->whereIn('approval_workflow_id', $flows->pluck('id'))
            ->get(['approval_workflow_id', 'position_ids'])
            ->filter(fn ($l) => count(json_decode($l->position_ids, true) ?: []) > 0)
            ->pluck('approval_workflow_id')
            ->unique()
            ->all();

        // Same rule as the page: auto-approved, or at least one level with positions
        $configured = $flows
            ->filter(fn ($f) => ! $f->requires_approval || in_array($f->id, $withPositions))
            ->groupBy('department_id')
            ->map->count();

        return response()->json([
            'success' => true,
            'data' => $departmentIds->mapWithKeys(fn ($id) => [(int) $id => (int) ($configured[$id] ?? 0)]),
        ]);
    }

    public function show(Department $department): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->workflow($department)]);
    }

    public function update(Request $request, Department $department): JsonResponse
    {
        $validated = $request->validate([
            'flows' => ['required', 'array'],
            'flows.*.type' => ['required', 'distinct', Rule::in(ApprovalWorkflow::TYPES)],
            'flows.*.requires_approval' => ['required', 'boolean'],
            'flows.*.hr_final' => ['required', 'boolean'],
            'flows.*.levels' => ['present', 'array', 'max:'.ApprovalWorkflow::MAX_LEVELS],
            'flows.*.levels.*.department_id' => ['required', 'integer', 'exists:departments,id'],
            'flows.*.levels.*.position_ids' => ['required', 'array', 'min:1'],
            'flows.*.levels.*.position_ids.*' => ['integer', 'exists:positions,id'],
            'flows.*.levels.*.rule' => ['required', Rule::in(['any', 'all'])],
        ], [
            'flows.*.levels.*.position_ids.required' => 'Every level needs at least one approver position.',
            'flows.*.levels.*.position_ids.min' => 'Every level needs at least one approver position.',
            'flows.*.levels.max' => 'A request type can have up to '.ApprovalWorkflow::MAX_LEVELS.' levels.',
        ]);

        foreach ($validated['flows'] as $flow) {
            if ($flow['requires_approval'] && ! $flow['levels'] && ! $flow['hr_final']) {
                throw ValidationException::withMessages([
                    'flows' => "Add a level or turn on HR final approval for {$flow['type']}.",
                ]);
            }

            foreach ($flow['levels'] as $level) {
                $this->ensureSameCompany($department, (int) $level['department_id']);

                // Positions must belong to the level's department
                $foreign = DB::table('positions')
                    ->whereIn('id', $level['position_ids'])
                    ->where('department_id', '!=', $level['department_id'])
                    ->exists();
                if ($foreign) {
                    throw ValidationException::withMessages([
                        'flows' => 'A level has positions from another department. Select the positions again.',
                    ]);
                }
            }
        }

        DB::transaction(function () use ($validated, $department, $request) {
            $now = now();

            foreach ($validated['flows'] as $flow) {
                DB::table('approval_workflows')->updateOrInsert(
                    ['department_id' => $department->id, 'request_type' => $flow['type']],
                    [
                        'company_id' => $department->company_id,
                        'requires_approval' => $flow['requires_approval'],
                        'hr_final' => $flow['hr_final'],
                        'updated_by' => $request->user()?->id,
                        'updated_at' => $now,
                        'created_at' => $now,
                    ],
                );

                $workflowId = DB::table('approval_workflows')
                    ->where('department_id', $department->id)
                    ->where('request_type', $flow['type'])
                    ->value('id');

                DB::table('approval_workflow_levels')->where('approval_workflow_id', $workflowId)->delete();

                foreach (array_values($flow['levels']) as $i => $level) {
                    DB::table('approval_workflow_levels')->insert([
                        'approval_workflow_id' => $workflowId,
                        'level' => $i + 1,
                        'department_id' => $level['department_id'],
                        'position_ids' => json_encode(array_values(array_unique(array_map('intval', $level['position_ids'])))),
                        'rule' => $level['rule'],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        });

        return response()->json([
            'success' => true,
            'message' => "Approval workflow for {$department->department_name} saved. New requests will follow it.",
            'data' => $this->workflow($department),
        ]);
    }

    /** The department's flows in the shape the page uses (defaults for types not saved yet). */
    private function workflow(Department $department): array
    {
        $saved = DB::table('approval_workflows')->where('department_id', $department->id)->get()->keyBy('request_type');

        $levels = DB::table('approval_workflow_levels')
            ->whereIn('approval_workflow_id', $saved->pluck('id'))
            ->orderBy('level')
            ->get()
            ->groupBy('approval_workflow_id');

        $flows = collect(ApprovalWorkflow::TYPES)->map(function (string $type) use ($saved, $levels) {
            $flow = $saved->get($type);

            return [
                'type' => $type,
                'requires_approval' => $flow ? (bool) $flow->requires_approval : true,
                'hr_final' => $flow ? (bool) $flow->hr_final : true,
                'levels' => $flow
                    ? $levels->get($flow->id, collect())->map(fn ($l) => [
                        'id' => 'lvl-'.$l->id,
                        'department_id' => (int) $l->department_id,
                        'position_ids' => array_map('intval', json_decode($l->position_ids, true) ?: []),
                        'rule' => $l->rule === 'all' ? 'all' : 'any',
                    ])->values()->all()
                    : [],
            ];
        })->values()->all();

        return [
            'company_id' => (int) $department->company_id,
            'department_id' => (int) $department->id,
            'flows' => $flows,
            'updated_at' => $saved->max('updated_at'),
        ];
    }

    private function ensureSameCompany(Department $department, int $levelDepartmentId): void
    {
        $company = DB::table('departments')->where('id', $levelDepartmentId)->value('company_id');

        if ((int) $company !== (int) $department->company_id) {
            throw ValidationException::withMessages([
                'flows' => 'Approver departments must belong to the same company.',
            ]);
        }
    }
}
