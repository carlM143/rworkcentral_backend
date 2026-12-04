<?php

namespace App\Observers;

use App\Models\User;
use App\Notifications\SystemNotification;
use App\Support\DepartmentHead;
use App\Support\DepartmentRequestApprovals;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Throwable;

class DepartmentHeadApprovalObserver
{
    private const LABELS = [
        'leave_requests' => 'Leave',
        'overtime_requests' => 'Overtime',
        'undertime_requests' => 'Undertime',
        'work_from_home' => 'Work From Home',
    ];

    public function creating(Model $request): void
    {
        $filedByEmployee = request()?->is('api/employee/*') ?? false;

        if (! $filedByEmployee || ($request->status ?? 'pending') !== 'pending') {
            $request->dept_head_status = 'skipped';

            return;
        }

        // Decided in created(): "pending" when Settings › Approval Workflow finds
        // approvers for this request, otherwise "skipped" (straight to HR).
        $request->dept_head_id = null;
        $request->dept_head_status = 'pending';
    }

    public function created(Model $request): void
    {
        $type = match ($request->getTable()) {
            'leave_requests' => 'leave',
            'overtime_requests' => 'overtime',
            'undertime_requests' => 'undertime',
            'work_from_home' => 'wfh',
            default => null,
        };
        if ($type && request()?->is('api/employee/*') && $request->status === 'pending') {
            DB::transaction(function () use ($type, $request) {
                $row = DB::table($request->getTable())->where('id', $request->id)->lockForUpdate()->first();
                DepartmentRequestApprovals::initialize($type, $row);
                $request->dept_head_id = null;
                $request->dept_head_status = DepartmentRequestApprovals::records($type, $request->id)->exists() ? 'pending' : 'skipped';
                $request->saveQuietly();
            });
        }
        if ($request->dept_head_status !== 'pending') {
            return;
        }

        $label = self::LABELS[$request->getTable()] ?? 'Request';
        $employee = DB::table('employees')->where('id', $request->employee_id)->first(['firstname', 'lastname', 'user_id']);
        $name = $employee ? trim($employee->firstname.' '.$employee->lastname) : 'An employee';

        if (! $type) {
            return;
        }

        // Only Level 1 now; later levels are notified when their turn comes.
        $recipients = DepartmentRequestApprovals::pendingUserIds($type, $request->id);

        $this->notify($recipients, [
            'category' => 'request',
            'level' => 'info',
            'title' => "{$label} request for your approval",
            'message' => "{$name} filed {$request->request_no}. Please approve or reject it in the Approval Center.",
            'url' => DepartmentRequestApprovals::approvalUrl($type),
        ]);
    }

    public function updating(Model $request): void
    {
        $deciding = $request->isDirty('status') && in_array($request->status, ['approved', 'rejected'], true);
        if ($deciding && strtolower((string) auth()->user()?->role?->name) === 'supervisor') {
            throw ValidationException::withMessages([
                'status' => 'Supervisors can only perform department approval. Final approval is handled by HR.',
            ]);
        }

        $approving = $request->isDirty('status') && $request->status === 'approved';

        if (! $approving || $request->getOriginal('dept_head_status') !== 'pending') {
            return;
        }

        throw ValidationException::withMessages([
            'status' => 'This request is still waiting for its department approvers (Settings › Approval Workflow). Use "Skip department approval" to approve it now.',
        ]);
    }

    /**
     * @param  array<int, int>  $userIds
     */
    private function notify(array $userIds, array $data): void
    {
        if (! $userIds) {
            return;
        }

        try {
            $users = User::query()->whereIn('id', $userIds)->get();

            Notification::send($users, new SystemNotification($data + [
                'actor' => auth()->user()?->name,
                'subject_type' => null,
                'subject_id' => null,
            ]));
        } catch (Throwable $e) {
            Log::warning('Supervisor approval notification failed.', ['error' => $e->getMessage()]);
        }
    }
}
