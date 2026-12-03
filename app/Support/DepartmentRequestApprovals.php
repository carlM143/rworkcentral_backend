<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class DepartmentRequestApprovals
{
    public static function canApprove(User $user, string $type): bool
    {
        [$module, $feature] = match ($type) {
            'leave' => ['approvals', 'leaves'],
            'overtime' => ['approvals', 'overtime'],
            'undertime' => ['approvals', 'undertime'],
            'oba' => ['approvals', 'oba'],
            'wfh' => ['wfh', 'requests'],
            default => [null, null],
        };
        return $module !== null && $user->hasPrivilege($module, "{$feature}.view")
            && ($user->hasPrivilege($module, "{$feature}.edit") || $user->hasPrivilege($module, "{$feature}.approve"));
    }

    public static function records(string $type, int $id)
    {
        return DB::table('department_request_approvals')->where('request_type', $type)->where('request_id', $id);
    }

    /** Called while the parent request is locked; existing snapshots are immutable. */
    public static function initialize(string $type, object $request): void
    {
        if (self::records($type, $request->id)->exists()) {
            return;
        }

        $department = DepartmentHead::departmentOf((int) $request->employee_id);
        $flow = ApprovalWorkflow::for($department, $type);

        if ($flow !== null) {
            self::initializeFromWorkflow($type, $request, $department, $flow);
            return;
        }

        // Not set up in Approval Workflow: Departments › Request Approvers
        $employees = DB::table('department_approvers as assignments')
            ->join('employees', 'employees.id', '=', 'assignments.employee_id')
            ->where('assignments.department_id', $department)
            ->where('employees.status', true)
            ->where('employees.id', '!=', $request->employee_id)
            ->get(['employees.id', 'employees.user_id', 'employees.firstname', 'employees.lastname']);
        foreach ($employees as $employee) {
            $user = User::find($employee->user_id);
            if (! $user || ! self::canApprove($user, $type)
                || DepartmentHead::departmentOf((int) $employee->id) !== $department) {
                continue;
            }
            $position = DB::table('employments')->leftJoin('positions', 'positions.id', '=', 'employments.position_id')
                ->where('employments.employee_id', $employee->id)->orderByDesc('employments.id')->value('positions.position');
            self::records($type, $request->id)->insert([
                'request_type' => $type, 'request_id' => $request->id,
                'department_id' => $department, 'level' => 1, 'rule' => 'all',
                'employee_id' => $employee->id,
                'user_id' => $user->id, 'approver_name' => trim($employee->firstname.' '.$employee->lastname),
                'approver_position' => $position, 'status' => 'pending',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /**
     * Snapshot the approvers of every level. Levels where nobody holds the
     * positions are skipped. "Requires approval" off: no department step.
     */
    private static function initializeFromWorkflow(string $type, object $request, ?int $department, array $flow): void
    {
        if (! $flow['requires_approval']) {
            return;
        }

        $step = 0;
        foreach ($flow['levels'] as $level) {
            $approvers = ApprovalWorkflow::approversOf($level, (int) $request->employee_id);
            if ($approvers->isEmpty()) {
                continue;
            }

            $step++;
            foreach ($approvers as $employee) {
                self::records($type, $request->id)->insert([
                    'request_type' => $type, 'request_id' => $request->id,
                    'department_id' => $level['department_id'] ?: $department,
                    'level' => $step, 'rule' => $level['rule'],
                    'employee_id' => $employee->id, 'user_id' => $employee->user_id,
                    'approver_name' => trim($employee->firstname.' '.$employee->lastname),
                    'approver_position' => $employee->position,
                    'status' => $step === 1 ? 'pending' : 'waiting',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    /** Level now waiting for decisions, or null when every level is done. */
    public static function currentLevel(string $type, int $id): ?int
    {
        $level = self::records($type, $id)->where('status', 'pending')->min('level');

        return $level === null ? null : (int) $level;
    }

    /**
     * Record one approver's decision and move the request along.
     *
     * @return array{complete: bool, rejected: bool, next_level: int|null}
     */
    public static function decide(string $type, int $id, object $decision, bool $approve, ?string $remarks): array
    {
        $now = now();

        self::records($type, $id)->where('id', $decision->id)->update([
            'status' => $approve ? 'approved' : 'rejected',
            'acted_at' => $now, 'remarks' => $remarks, 'updated_at' => $now,
        ]);

        if (! $approve) {
            // The request is rejected: nobody else needs to act.
            self::records($type, $id)->whereIn('status', ['pending', 'waiting'])->update([
                'status' => 'skipped', 'updated_at' => $now,
            ]);

            return ['complete' => true, 'rejected' => true, 'next_level' => null];
        }

        $level = (int) ($decision->level ?? 1);
        $rule = ($decision->rule ?? 'all') === 'any' ? 'any' : 'all';

        // "Any one of them": the first approval completes the level.
        if ($rule === 'any') {
            self::records($type, $id)->where('level', $level)->where('status', 'pending')->update([
                'status' => 'skipped', 'remarks' => 'Approved by another approver of this level.', 'updated_at' => $now,
            ]);
        }

        $levelDone = ! self::records($type, $id)->where('level', $level)->where('status', 'pending')->exists();
        if (! $levelDone) {
            return ['complete' => false, 'rejected' => false, 'next_level' => $level];
        }

        $next = self::records($type, $id)->where('status', 'waiting')->min('level');
        if ($next === null) {
            return ['complete' => true, 'rejected' => false, 'next_level' => null];
        }

        self::records($type, $id)->where('level', $next)->where('status', 'waiting')->update([
            'status' => 'pending', 'updated_at' => $now,
        ]);

        return ['complete' => false, 'rejected' => false, 'next_level' => (int) $next];
    }

    /**
     * After the department levels, does the request still need HR's final
     * approval? (Approval Workflow › "HR final approval"; on by default.)
     */
    public static function needsHrFinal(string $type, int $employeeId): bool
    {
        $flow = ApprovalWorkflow::for(DepartmentHead::departmentOf($employeeId), $type);

        return $flow === null || $flow['hr_final'];
    }
}
