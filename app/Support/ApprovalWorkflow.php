<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

class ApprovalWorkflow
{
    public const TYPES = ['leave', 'overtime', 'undertime', 'oba', 'wfh', 'time_correction', 'rest_day_switch', 'trip_ticket'];

    public const MAX_LEVELS = 3;

    /**
     * Saved flow of a department for a request type, or null when the
     * department has not been set up (the old Request Approvers apply).
     *
     * @return array{requires_approval: bool, hr_final: bool, levels: array<int, array{level: int, department_id: int, position_ids: int[], rule: string}>}|null
     */
    public static function for(?int $departmentId, string $type): ?array
    {
        if (! $departmentId) {
            return null;
        }

        $flow = DB::table('approval_workflows')
            ->where('department_id', $departmentId)
            ->where('request_type', $type)
            ->first();

        if (! $flow) {
            return null;
        }

        $levels = DB::table('approval_workflow_levels')
            ->where('approval_workflow_id', $flow->id)
            ->orderBy('level')
            ->get()
            ->map(fn ($l) => [
                'level' => (int) $l->level,
                'department_id' => (int) $l->department_id,
                'position_ids' => array_map('intval', json_decode($l->position_ids, true) ?: []),
                'rule' => $l->rule === 'all' ? 'all' : 'any',
            ])
            ->values()
            ->all();

        return [
            'requires_approval' => (bool) $flow->requires_approval,
            'hr_final' => (bool) $flow->hr_final,
            'levels' => $levels,
        ];
    }

    public static function approversOf(array $level, int $requesterEmployeeId)
    {
        if (! $level['position_ids']) {
            return collect();
        }

        return DB::table('employees')
            ->join('employments', function ($join) {
                $join->on('employments.employee_id', '=', 'employees.id')
                    ->whereRaw('employments.id = (SELECT MAX(e2.id) FROM employments e2 WHERE e2.employee_id = employees.id)');
            })
            ->leftJoin('positions', 'positions.id', '=', 'employments.position_id')
            ->where('employees.status', true)
            ->whereNotNull('employees.user_id')
            ->where('employees.id', '!=', $requesterEmployeeId)
            ->where('employments.department_id', $level['department_id'])
            ->whereIn('employments.position_id', $level['position_ids'])
            ->orderBy('employees.lastname')
            ->get([
                'employees.id', 'employees.user_id', 'employees.firstname', 'employees.lastname',
                'positions.position',
            ]);
    }
}
