<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Department approvals of a request, before HR's final approval.
 *
 * When the requester's department is set up in Settings › Approval Workflow,
 * approvers come from its levels (by position), level by level:
 *   level 1 records are "pending", later levels "waiting";
 *   a level is done when one ("any") or every ("all") approver approved;
 *   then the next level becomes "pending". Any rejection rejects the request.
 *
 * Departments not set up in Approval Workflow have no department step:
 * their requests go straight to HR.
 */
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

        // Not set up in Approval Workflow: no department step, straight to HR.
        if ($flow !== null) {
            self::initializeFromWorkflow($type, $request, $department, $flow);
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

    /** User ids of the approvers whose turn it is (status "pending"). */
    public static function pendingUserIds(string $type, int $id): array
    {
        return self::records($type, $id)->where('status', 'pending')
            ->pluck('user_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
    }

    /** Approval Center page of a request type. */
    public static function approvalUrl(string $type): string
    {
        return match ($type) {
            'leave' => '/admin/approvals/leaves',
            'overtime' => '/admin/approvals/overtime',
            'undertime' => '/admin/approvals/undertime',
            'wfh' => '/admin/wfh/requests',
            'oba' => '/admin/approvals/oba-request',
            default => '/admin',
        };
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

    /**
     * Resolve the real display name(s) of the Supervisor / Department Approver(s)
     * for an employee's request:
     *   1. Snapshotted department_request_approvals for the request
     *   2. Approval Workflow approvers for the department & request type
     *   3. Active department_approvers for the department
     *   4. Department Head (departments.head_employee_id)
     *   5. Stored custom name (if not the generic placeholder)
     *   6. Fallback: "Human Resources (Direct to HR)"
     */
    public static function resolveSupervisorDisplay(
        int $employeeId,
        ?int $requestId = null,
        string $type = 'wfh',
        ?string $storedName = null,
    ): string {
        if ($requestId) {
            $snapshotted = self::records($type, $requestId)
                ->orderBy('level')
                ->orderBy('id')
                ->pluck('approver_name')
                ->map(fn ($n) => trim((string) $n))
                ->filter()
                ->unique()
                ->values()
                ->all();

            if ($snapshotted !== []) {
                return implode(', ', $snapshotted);
            }
        }

        $deptId = DepartmentHead::departmentOf($employeeId);

        if ($deptId) {
            $flow = ApprovalWorkflow::for($deptId, $type);
            if ($flow !== null && ($flow['requires_approval'] ?? false)) {
                $names = [];
                foreach ($flow['levels'] ?? [] as $level) {
                    foreach (ApprovalWorkflow::approversOf($level, $employeeId) as $emp) {
                        $full = trim(($emp->firstname ?? '').' '.($emp->lastname ?? ''));
                        if ($full !== '') {
                            $names[] = $full;
                        }
                    }
                }
                $names = array_values(array_unique($names));
                if ($names !== []) {
                    return implode(', ', $names);
                }
            }

            $deptApprovers = DB::table('department_approvers as da')
                ->join('employees as e', 'e.id', '=', 'da.employee_id')
                ->where('da.department_id', $deptId)
                ->where('e.status', true)
                ->where('e.id', '!=', $employeeId)
                ->get(['e.firstname', 'e.lastname'])
                ->map(fn ($e) => trim($e->firstname.' '.$e->lastname))
                ->filter()
                ->unique()
                ->values()
                ->all();

            if ($deptApprovers !== []) {
                return implode(', ', $deptApprovers);
            }

            $headEmployeeId = DB::table('departments')->where('id', $deptId)->value('head_employee_id');
            if ($headEmployeeId && (int) $headEmployeeId !== $employeeId) {
                $head = DB::table('employees')->where('id', $headEmployeeId)->first(['firstname', 'lastname']);
                $headName = trim(($head?->firstname ?? '').' '.($head?->lastname ?? ''));
                if ($headName !== '') {
                    return $headName;
                }
            }
        }

        $cleanStored = trim((string) ($storedName ?? ''));
        if ($cleanStored !== '' && strcasecmp($cleanStored, 'HR / Department Approver') !== 0) {
            return $cleanStored;
        }

        return 'Human Resources (Direct to HR)';
    }
}
