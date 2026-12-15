<?php

namespace App\Support;

use App\Models\TripTicket;
use App\Models\User;
use App\Notifications\SystemNotification;
use App\Services\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

class TripTicketApproval
{
    public const TYPE = 'trip_ticket';

    public const URL = '/admin/approvals/trip-tickets';

    public const LABELS = [
        'pending_department' => 'Pending department approval',
        'pending_hr' => 'Pending HR approval',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
    ];

    public static function start(TripTicket $ticket): void
    {
        $requesterId = (int) $ticket->requested_by;
        $flow = ApprovalWorkflow::for(DepartmentHead::departmentOf($requesterId), self::TYPE);

        // "Requires approval" off: the ticket is approved right away.
        if ($flow !== null && ! $flow['requires_approval']) {
            $ticket->update([
                'approval_status' => 'approved',
                'hr_final_required' => false,
                'approval_acted_at' => now(),
                'approval_remarks' => 'No approval required (Approval Workflow).',
            ]);

            return;
        }

        DepartmentRequestApprovals::initialize(self::TYPE, (object) [
            'id' => $ticket->id,
            'employee_id' => $requesterId,
        ]);

        $hrFinal = $flow === null || $flow['hr_final'];
        $hasDepartmentStep = DepartmentRequestApprovals::records(self::TYPE, $ticket->id)
            ->where('status', 'pending')
            ->exists();

        $status = $hasDepartmentStep ? 'pending_department' : ($hrFinal ? 'pending_hr' : 'approved');

        $ticket->update([
            'approval_status' => $status,
            'hr_final_required' => $hrFinal,
            'approval_acted_at' => $status === 'approved' ? now() : null,
        ]);
    }

    // =====================================================
    // WHO CAN ACT
    // =====================================================

    public static function canApproveAsHr(?User $user): bool
    {
        return (bool) $user?->hasPrivilege('approvals', 'trip_tickets.approve');
    }

    public static function canOverride(?User $user): bool
    {
        return self::canApproveAsHr($user) && (bool) $user?->hasPrivilege('approvals', 'department_override.approve');
    }

    /** Can this user approve or reject the ticket now? */
    public static function canAct(TripTicket $ticket, ?User $user): bool
    {
        if (! $user || $ticket->status !== 'scheduled') {
            return false;
        }

        $status = $ticket->approval_status ?? 'approved';

        if ($status === 'pending_department') {
            return DepartmentRequestApprovals::canApprove($user, self::TYPE)
                && ! self::isOwnRequest($ticket, $user)
                && DepartmentRequestApprovals::records(self::TYPE, $ticket->id)
                    ->where('user_id', $user->id)
                    ->where('status', 'pending')
                    ->exists();
        }

        if ($status === 'pending_hr') {
            return self::canApproveAsHr($user);
        }

        return false;
    }

    private static function isOwnRequest(TripTicket $ticket, User $user): bool
    {
        return (int) DB::table('employees')->where('id', $ticket->requested_by)->value('user_id') === (int) $user->id;
    }

    // =====================================================
    // DECIDE (inside a transaction, ticket locked)
    // =====================================================

    /**
     * Record a decision and move the ticket along.
     *
     * @return array{event: string, level: int|null}
     *   event: recorded | next_level | to_hr | approved | rejected
     */
    public static function decide(TripTicket $ticket, User $user, bool $approve, ?string $remarks): array
    {
        if ($ticket->status !== 'scheduled') {
            throw ValidationException::withMessages(['status' => 'Only scheduled trip tickets can be approved or rejected.']);
        }

        $status = $ticket->approval_status ?? 'approved';

        if ($status === 'pending_department') {
            abort_unless(DepartmentRequestApprovals::canApprove($user, self::TYPE), 403,
                'Department approval requires View and Edit permission for Trip Ticket Approvals.');
            abort_if(self::isOwnRequest($ticket, $user), 403, 'You cannot approve your own request.');

            $decision = DepartmentRequestApprovals::records(self::TYPE, $ticket->id)
                ->where('user_id', $user->id)
                ->first();
            abort_unless($decision, 403, 'You are not an assigned approver for this trip ticket.');
            if ($decision->status === 'waiting') {
                abort(422, 'This trip ticket is still with an earlier approval level.');
            }
            abort_unless($decision->status === 'pending', 422, 'You have already acted on this trip ticket.');

            $result = DepartmentRequestApprovals::decide(self::TYPE, $ticket->id, $decision, $approve, $remarks);

            if ($result['rejected']) {
                self::finish($ticket, $user, false, $remarks);

                return ['event' => 'rejected', 'level' => null];
            }

            if ($result['complete']) {
                if ($ticket->hr_final_required) {
                    $ticket->update(['approval_status' => 'pending_hr']);

                    return ['event' => 'to_hr', 'level' => null];
                }

                self::finish($ticket, $user, true, $remarks);

                return ['event' => 'approved', 'level' => null];
            }

            $level = $result['next_level'];
            $moved = $level !== null && $level !== (int) ($decision->level ?? 1);

            return ['event' => $moved ? 'next_level' : 'recorded', 'level' => $level];
        }

        if ($status === 'pending_hr') {
            abort_unless(self::canApproveAsHr($user), 403, 'You cannot give the final approval for trip tickets.');
            self::finish($ticket, $user, $approve, $remarks);

            return ['event' => $approve ? 'approved' : 'rejected', 'level' => null];
        }

        throw ValidationException::withMessages(['status' => 'This trip ticket was already '.($status === 'rejected' ? 'rejected' : 'approved').'.']);
    }

    /** HR skips the pending department approvals (e.g. the approver is on leave). */
    public static function override(TripTicket $ticket, User $user, string $reason): string
    {
        abort_unless(self::canOverride($user), 403, 'You cannot override department approval.');

        if ($ticket->status !== 'scheduled' || $ticket->approval_status !== 'pending_department') {
            throw ValidationException::withMessages(['status' => 'This trip ticket is no longer waiting for department approval.']);
        }

        DepartmentRequestApprovals::records(self::TYPE, $ticket->id)
            ->whereIn('status', ['pending', 'waiting'])
            ->update([
                'status' => 'overridden',
                'acted_at' => now(),
                'remarks' => "Overridden by {$user->name}: {$reason}",
                'updated_at' => now(),
            ]);

        if ($ticket->hr_final_required) {
            $ticket->update(['approval_status' => 'pending_hr']);

            return 'to_hr';
        }

        self::finish($ticket, $user, true, "Department approval overridden: {$reason}");

        return 'approved';
    }

    /** Final decision. A rejected ticket is cancelled (driver and vehicle are freed). */
    private static function finish(TripTicket $ticket, User $user, bool $approve, ?string $remarks): void
    {
        $changes = [
            'approval_status' => $approve ? 'approved' : 'rejected',
            'approval_acted_by' => $user->id,
            'approval_acted_at' => now(),
            'approval_remarks' => $remarks,
        ];

        if ($approve) {
            // Keep "approved_by" filled for reports and the CSV export.
            $employeeId = DB::table('employees')->where('user_id', $user->id)->value('id');
            if ($employeeId) {
                $changes['approved_by'] = $employeeId;
            }
        } else {
            $changes['status'] = 'cancelled';
            // Keep the original remarks and add the reason below them
            $changes['remarks'] = trim(($ticket->remarks ? $ticket->remarks."\n" : '').'Rejected: '.($remarks ?? ''));
        }

        $ticket->update($changes);
    }

    /** Called when a ticket is cancelled: nobody needs to approve it anymore. */
    public static function stop(TripTicket $ticket): void
    {
        DepartmentRequestApprovals::records(self::TYPE, $ticket->id)
            ->whereIn('status', ['pending', 'waiting'])
            ->update(['status' => 'skipped', 'remarks' => 'Trip ticket cancelled.', 'updated_at' => now()]);
    }

    // =====================================================
    // DISPLAY
    // =====================================================

    /** Approval block for the API (table badge, view modal, buttons). */
    public static function summary(TripTicket $ticket, ?User $user): array
    {
        $status = $ticket->approval_status ?? 'approved';

        $records = DepartmentRequestApprovals::records(self::TYPE, $ticket->id)
            ->orderBy('level')
            ->orderBy('id')
            ->get(['level', 'rule', 'approver_name', 'approver_position', 'status', 'acted_at', 'remarks']);

        $currentLevel = $records->where('status', 'pending')->min('level');
        $waitingFor = match ($status) {
            'pending_department' => $records->where('status', 'pending')->pluck('approver_name')->values()->all(),
            'pending_hr' => ['HR'],
            default => [],
        };

        $decidedBy = $ticket->approval_acted_by
            ? DB::table('users')->where('id', $ticket->approval_acted_by)->value('name')
            : null;

        // Department steps, then the HR step
        $steps = $records->map(fn ($r) => [
            'level' => (int) $r->level,
            'rule' => $r->rule,
            'name' => $r->approver_name,
            'position' => $r->approver_position,
            'status' => $r->status,
            'acted_at' => $r->acted_at ? (string) $r->acted_at : null,
            'remarks' => $r->remarks,
        ])->values()->all();

        // Old tickets (approved before this flow) have no steps.
        if ($ticket->hr_final_required && ($status !== 'approved' || $ticket->approval_acted_by !== null)) {
            $steps[] = [
                'level' => null,
                'rule' => null,
                'name' => 'HR',
                'position' => 'Final approval',
                'status' => match ($status) {
                    'pending_hr' => 'pending',
                    'approved' => 'approved',
                    'rejected' => $records->contains('status', 'rejected') ? 'skipped' : 'rejected',
                    default => 'waiting',
                },
                'acted_at' => in_array($status, ['approved', 'rejected'], true) && $ticket->approval_acted_at
                    ? (string) $ticket->approval_acted_at : null,
                'remarks' => in_array($status, ['approved', 'rejected'], true) && ! $records->contains('status', 'rejected')
                    ? $ticket->approval_remarks : null,
            ];
        }

        $canAct = self::canAct($ticket, $user);

        return [
            'status' => $status,
            'label' => $status === 'pending_department' && $currentLevel
                ? "Pending Level {$currentLevel}"
                : (self::LABELS[$status] ?? ucfirst($status)),
            'current_level' => $currentLevel !== null ? (int) $currentLevel : null,
            'waiting_for' => $waitingFor,
            'decided_by' => $decidedBy,
            'decided_at' => $ticket->approval_acted_at ? (string) $ticket->approval_acted_at : null,
            'remarks' => $ticket->approval_remarks,
            'hr_final_required' => (bool) $ticket->hr_final_required,
            'steps' => $steps,
            'can_approve' => $canAct,
            'can_reject' => $canAct,
            'can_override' => $status === 'pending_department' && $ticket->status === 'scheduled' && self::canOverride($user),
        ];
    }

    // =====================================================
    // NOTIFICATIONS (after the transaction)
    // =====================================================

    /** Approvers whose turn it is (on create, or when a level moves on). */
    public static function notifyApprovers(TripTicket $ticket, ?int $level = null): void
    {
        $users = User::query()
            ->whereIn('id', DepartmentRequestApprovals::pendingUserIds(self::TYPE, $ticket->id))
            ->get();

        if ($users->isEmpty()) {
            return;
        }

        $requester = self::requesterName($ticket);

        self::send($users, [
            'category' => 'request',
            'level' => 'info',
            'title' => 'Trip ticket for your approval',
            'message' => $level && $level > 1
                ? "{$requester}'s trip ticket {$ticket->ticket_no} passed the previous approval level. Please approve or reject it (Level {$level})."
                : "{$requester} requested trip ticket {$ticket->ticket_no} to {$ticket->destination} on ".$ticket->trip_date?->format('M j, Y').'. Please approve or reject it.',
        ]);
    }

    /** Department approvals are done: HR gives the final approval. */
    public static function notifyHr(TripTicket $ticket, ?int $exceptUserId = null): void
    {
        try {
            app(NotificationService::class)->toAdmins(
                category: 'request',
                title: 'Trip ticket ready for HR',
                message: self::requesterName($ticket)."'s trip ticket {$ticket->ticket_no} to {$ticket->destination} is waiting for HR's final approval.",
                url: self::URL,
                exceptUserId: $exceptUserId,
            );
        } catch (\Throwable $e) {
            Log::warning('Trip ticket HR notification failed.', ['error' => $e->getMessage()]);
        }
    }

    /** Final decision: tell the requester. */
    public static function notifyRequester(TripTicket $ticket, bool $approved, ?string $remarks, ?string $by): void
    {
        try {
            app(NotificationService::class)->toEmployee(
                employeeId: (int) $ticket->requested_by,
                category: 'decision',
                title: $approved ? 'Your trip ticket was approved' : 'Your trip ticket was rejected',
                message: $approved
                    ? "{$ticket->ticket_no} to {$ticket->destination} was approved".($by ? " by {$by}" : '').'.'
                    : "{$ticket->ticket_no} was rejected".($by ? " by {$by}" : '').'. Reason: '.($remarks ?: '—'),
                level: $approved ? 'success' : 'warning',
            );
        } catch (\Throwable $e) {
            Log::warning('Trip ticket requester notification failed.', ['error' => $e->getMessage()]);
        }
    }

    private static function send($users, array $data): void
    {
        try {
            Notification::send($users, new SystemNotification($data + [
                'url' => self::URL,
                'actor' => auth()->user()?->name,
                'subject_type' => null,
                'subject_id' => null,
            ]));
        } catch (\Throwable $e) {
            Log::warning('Trip ticket approval notification failed.', ['error' => $e->getMessage()]);
        }
    }

    private static function requesterName(TripTicket $ticket): string
    {
        $e = DB::table('employees')->where('id', $ticket->requested_by)->first(['firstname', 'lastname']);

        return $e ? trim($e->firstname.' '.$e->lastname) : 'An employee';
    }
}
