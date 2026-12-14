<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\TimeLog;
use App\Models\User;
use App\Models\WfhActivityLogEntry;
use App\Models\WfhTracker;
use App\Models\WorkFromHome;
use App\Services\NotificationService;
use App\Services\WfhScheduleService;
use App\Support\ApprovalWorkflow;
use App\Support\DepartmentHead;
use App\Support\DepartmentRequestApprovals;
use App\Support\PrivilegeCatalog;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class WfhDocumentController extends Controller
{
    public function __construct(private readonly WfhScheduleService $schedule)
    {
    }

    public function index(): JsonResponse
    {
        $records = WorkFromHome::query()
            ->whereIn('status', ['approved', 'cancelled'])
            ->with($this->relations())
            ->latest('start_date')
            ->latest('id')
            ->get()
            ->map(fn (WorkFromHome $wfh): array => $this->formatSummary($wfh))
            ->values();

        return response()->json([
            'success' => true,
            'message' => 'WFH documents retrieved successfully.',
            'data' => $records,
        ]);
    }

    /**
     * Flat daily feed of approved WFH Activity Logs with per-task progress,
     * timestamps, and proof attachments for Supervisor & HR monitoring.
     */
    public function progress(): JsonResponse
    {
        $records = WorkFromHome::query()
            ->where('status', 'approved')
            ->with($this->relations())
            ->latest('start_date')
            ->latest('id')
            ->get();

        $items = [];

        foreach ($records as $wfh) {
            $employee = $this->formatEmployee($wfh->employee);
            foreach ($this->formatDays($wfh) as $day) {
                $loggedEntries = array_values(array_filter(
                    $day['entries'] ?? [],
                    fn (array $e): bool => trim((string) ($e['task_description'] ?? '')) !== ''
                ));

                // Only monitor fully approved Activity Logs (and auto-declined/voided ones)
                if (! in_array($day['status'], ['accepted', 'voided'], true)) {
                    continue;
                }

                $withProgress = count(array_filter(
                    $loggedEntries,
                    fn (array $e): bool => trim((string) ($e['remarks_output'] ?? '')) !== ''
                ));
                $withProof = count(array_filter(
                    $loggedEntries,
                    fn (array $e): bool => ! empty($e['progress_proof'])
                ));

                $timestamps = array_values(array_filter(array_map(
                    fn (array $e): ?string => $e['progress_updated_at'] ?? null,
                    $loggedEntries
                )));
                rsort($timestamps);

                $items[] = [
                    'wfh_id' => $wfh->id,
                    'request_no' => $wfh->request_no,
                    'supervisor_name' => $wfh->supervisor_name,
                    'employee' => $employee,
                    'date' => $day['date'],
                    'schedule_time' => $day['schedule_time'],
                    'tracker_id' => $day['tracker_id'],
                    'status' => $day['status'],
                    'supervisor_status' => $day['supervisor_status'],
                    'supervisor_approved_by' => $day['supervisor_approved_by'],
                    'supervisor_reviewed_at' => $day['supervisor_reviewed_at'],
                    'supervisor_remarks' => $day['supervisor_remarks'],
                    'reviewed_by' => $day['reviewed_by'],
                    'reviewed_at' => $day['reviewed_at'],
                    'remarks' => $day['remarks'],
                    'entries_edited_by' => $day['entries_edited_by'] ?? null,
                    'entries_edited_at' => $day['entries_edited_at'] ?? null,
                    'progress_verified_by' => $day['progress_verified_by'] ?? null,
                    'progress_verified_at' => $day['progress_verified_at'] ?? null,
                    'end_of_day_summary' => $day['end_of_day_summary'],
                    'employee_certified' => $day['employee_certified'],
                    'certified_at' => $day['certified_at'],
                    'submitted_at' => $day['submitted_at'],
                    'total_worked_minutes' => $day['total_worked_minutes'],
                    'tasks_total' => count($loggedEntries),
                    'tasks_with_progress' => $withProgress,
                    'tasks_with_proof' => $withProof,
                    'last_progress_at' => $timestamps[0] ?? null,
                    'has_department_approvers' => $this->hasDepartmentApproversFor($wfh->employee_id, $wfh->id),
                    'is_assigned_supervisor' => $this->isAssignedSupervisorFor(auth()->user(), $wfh),
                    'entries' => $loggedEntries,
                ];
            }
        }

        usort($items, fn (array $a, array $b): int => strcmp($b['date'], $a['date']));

        return response()->json([
            'success' => true,
            'message' => 'WFH progress monitoring records retrieved successfully.',
            'data' => $items,
        ]);
    }

    public function show(WorkFromHome $workFromHome): JsonResponse
    {
        $workFromHome->load($this->relations());

        return response()->json([
            'success' => true,
            'message' => 'WFH document details retrieved successfully.',
            'data' => $this->formatDetail($workFromHome),
        ]);
    }

    /**
     * Attach proof of work for one WFH day (images and/or one document).
     * Creates the tracker row if it does not exist yet, then marks it submitted.
     */
    public function attach(Request $request, WorkFromHome $workFromHome): JsonResponse
    {
        $validated = $request->validate([
            'date_attendance' => ['required', 'date'],
            'images' => ['required_without:document', 'array', 'max:10'],
            'images.*' => ['file', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'document' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:4096'],
        ]);

        if ($workFromHome->status !== 'approved') {
            throw ValidationException::withMessages([
                'status' => 'Documents can only be attached to approved WFH requests.',
            ]);
        }

        $workFromHome->load($this->relations());
        $date = Carbon::parse($validated['date_attendance'])->toDateString();

        if (! in_array($date, $this->schedule->workingDates($workFromHome), true)) {
            throw ValidationException::withMessages([
                'date_attendance' => 'The selected date is not a scheduled working day within this WFH request.',
            ]);
        }

        $storedPaths = [];
        $replacedDocument = null;
        $directory = "wfh/{$workFromHome->employee_id}/{$workFromHome->id}";

        try {
            DB::transaction(function () use (
                $request,
                $workFromHome,
                $date,
                $directory,
                &$storedPaths,
                &$replacedDocument
            ): void {
                $tracker = WfhTracker::query()
                    ->where('work_from_home_id', $workFromHome->id)
                    ->whereDate('date_attendance', $date)
                    ->lockForUpdate()
                    ->first();

                if ($tracker?->status === 'accepted') {
                    throw ValidationException::withMessages([
                        'date_attendance' => 'This WFH day was already accepted and can no longer be changed.',
                    ]);
                }

                $tracker ??= new WfhTracker([
                    'employee_id' => $workFromHome->employee_id,
                    'work_from_home_id' => $workFromHome->id,
                    'date_attendance' => $date,
                ]);

                if ($request->hasFile('document')) {
                    $replacedDocument = $tracker->doc_path;
                    $path = $request->file('document')->store($directory, 'public');
                    $storedPaths[] = $path;
                    $tracker->doc_path = $path;
                }

                // Resubmission resets the review; remarks are kept so HR
                // can still see why the day was returned before.
                $tracker->fill([
                    'status' => 'submitted',
                    'submitted_at' => now(),
                    'reviewed_at' => null,
                    'approved_by' => null,
                ])->save();

                foreach ($request->file('images', []) as $image) {
                    $path = $image->store($directory, 'public');
                    $storedPaths[] = $path;
                    $tracker->images()->create(['image_path' => $path]);
                }
            });
        } catch (Throwable $exception) {
            if ($storedPaths !== []) {
                Storage::disk('public')->delete($storedPaths);
            }

            throw $exception;
        }

        if ($replacedDocument) {
            Storage::disk('public')->delete($replacedDocument);
        }

        $workFromHome->loadMissing('employee:id,firstname,lastname');
        app(NotificationService::class)->toAdmins(
            category: 'request',
            title: 'WFH proof submitted',
            message: (trim(($workFromHome->employee?->firstname ?? '').' '.($workFromHome->employee?->lastname ?? '')) ?: 'An employee')
                .' submitted proof of work for '.Carbon::parse($validated['date_attendance'])->format('M j, Y')
                .' ('.$workFromHome->request_no.').',
            url: '/admin/wfh/documents',
            exceptUserId: $request->user()?->id,
            subjectType: 'wfh',
            subjectId: $workFromHome->id,
        );

        return response()->json([
            'success' => true,
            'message' => 'Documents attached and submitted for review.',
            'data' => $this->freshDetail($workFromHome->id),
        ], 201);
    }

    /**
     * Allow Supervisor or HR to edit existing tasks, adjust time spans, or add new tasks
     * on a submitted WFH Daily Activity Log before final approval.
     */
    public function updateEntries(Request $request, WfhTracker $wfhTracker): JsonResponse
    {
        $validated = $request->validate([
            'entries' => ['required', 'array', 'min:1'],
            'entries.*.id' => ['nullable', 'integer'],
            'entries.*.start_time' => ['required', 'date_format:H:i'],
            'entries.*.end_time' => ['required', 'date_format:H:i'],
            'entries.*.task_description' => ['required', 'string', 'max:1000'],
        ]);

        $tracker = DB::transaction(function () use ($request, $wfhTracker, $validated): WfhTracker {
            $parent = WorkFromHome::whereKey($wfhTracker->work_from_home_id)
                ->with([
                    'employee.latestEmployment.workSchedule.days',
                    'employee.employments.workSchedule.days',
                ])
                ->lockForUpdate()
                ->firstOrFail();

            if ($parent->status !== 'approved') {
                throw ValidationException::withMessages(['status' => 'Only approved WFH requests can be modified.']);
            }

            $record = WfhTracker::query()->lockForUpdate()->findOrFail($wfhTracker->id);
            if ($record->status !== 'submitted') {
                throw ValidationException::withMessages([
                    'status' => 'Tasks can only be edited or added while the Activity Log is submitted and pending final approval.',
                ]);
            }

            $workDate = $record->date_attendance->toDateString();
            $tz = config('app.attendance_timezone', 'Asia/Manila');
            [$scheduledIn, $scheduledOut] = $this->resolveShiftBounds($parent, $workDate);
            $shiftLabel = $scheduledIn->format('g:i A').' – '.$scheduledOut->format('g:i A');
            $isOvernightShift = $scheduledOut->toDateString() !== $scheduledIn->toDateString();

            $existingById = $record->entries()->get()->keyBy('id');
            $keptIds = [];
            $totalWorkedMinutes = 0;

            foreach ($validated['entries'] as $idx => $row) {
                $start = Carbon::parse("{$workDate} {$row['start_time']}", $tz);
                $end = Carbon::parse("{$workDate} {$row['end_time']}", $tz);

                if ($isOvernightShift) {
                    if ($start->lt($scheduledIn)) {
                        $start->addDay();
                    }
                    if ($end->lt($scheduledIn)) {
                        $end->addDay();
                    }
                }

                if ($end->lessThanOrEqualTo($start)) {
                    throw ValidationException::withMessages([
                        'entries' => 'Task #'.($idx + 1).': End time must be after Start time.',
                    ]);
                }

                if ($start->lt($scheduledIn) || $end->gt($scheduledOut)) {
                    throw ValidationException::withMessages([
                        'entries' => 'Task #'.($idx + 1)." must be within the employee's assigned schedule ({$shiftLabel}).",
                    ]);
                }

                $duration = max(1, (int) $start->diffInMinutes($end));
                $task = trim((string) $row['task_description']);
                $totalWorkedMinutes += $duration;

                $entryId = isset($row['id']) ? (int) $row['id'] : null;
                if ($entryId && $existingById->has($entryId)) {
                    $entry = $existingById->get($entryId);
                    $entry->update([
                        'start_time' => $row['start_time'],
                        'end_time' => $row['end_time'],
                        'task_description' => $task,
                        'duration_minutes' => $duration,
                        'sort_order' => $idx,
                    ]);
                    $keptIds[] = $entry->id;
                } else {
                    $created = $record->entries()->create([
                        'start_time' => $row['start_time'],
                        'end_time' => $row['end_time'],
                        'task_description' => $task,
                        'remarks_output' => null,
                        'duration_minutes' => $duration,
                        'sort_order' => $idx,
                    ]);
                    $keptIds[] = $created->id;
                }
            }

            // Remove deleted entries
            $record->entries()->whereNotIn('id', $keptIds)->delete();
            $record->update([
                'total_worked_minutes' => $totalWorkedMinutes,
                'entries_edited_by' => $request->user()->id,
                'entries_edited_at' => now(),
            ]);

            return $record;
        });

        $parent = WorkFromHome::with('employee:id,user_id')->find($tracker->work_from_home_id);
        if ($parent?->employee?->user_id) {
            app(NotificationService::class)->toUsers(
                userIds: [$parent->employee->user_id],
                category: 'request',
                title: 'WFH Activity Log tasks updated',
                message: "{$request->user()->name} edited your WFH Daily Activity Log tasks for "
                    .$tracker->date_attendance->format('M j, Y')." ({$parent->request_no}).",
                level: 'info',
                url: '/employee/requests/work-from-home',
                subjectType: 'wfh',
                subjectId: $parent->id,
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'WFH Activity Log tasks updated successfully.',
            'data' => $this->freshDetail($tracker->work_from_home_id),
        ]);
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function resolveShiftBounds(WorkFromHome $wfh, string $workDate): array
    {
        $schedule = $this->schedule->getWorkSchedule($wfh);
        $dayPrefix = strtolower(substr(Carbon::parse($workDate)->format('l'), 0, 3));

        $scheduleDay = $schedule?->days
            ?->first(fn ($d) => strtolower(substr(trim((string) $d->day_of_week), 0, 3)) === $dayPrefix);

        $rawIn = $scheduleDay?->time_in ?: ($schedule?->time_in ?: '08:00:00');
        $rawOut = $scheduleDay?->time_out ?: ($schedule?->time_out ?: '17:00:00');

        $timeInStr = $rawIn instanceof Carbon ? $rawIn->format('H:i') : Carbon::parse((string) $rawIn)->format('H:i');
        $timeOutStr = $rawOut instanceof Carbon ? $rawOut->format('H:i') : Carbon::parse((string) $rawOut)->format('H:i');

        $tz = config('app.attendance_timezone', 'Asia/Manila');
        $scheduledIn = Carbon::parse("{$workDate} {$timeInStr}:00", $tz);
        $scheduledOut = Carbon::parse("{$workDate} {$timeOutStr}:00", $tz);

        if ($scheduledOut->lessThanOrEqualTo($scheduledIn)) {
            $scheduledOut->addDay();
        }

        return [$scheduledIn, $scheduledOut];
    }

    /**
     * Step A — Supervisor Verification ("Noted by"):
     * Approves the submitted WFH Daily Activity Log and forwards it to HR for final verification.
     */
    public function supervisorApprove(Request $request, WfhTracker $wfhTracker): JsonResponse
    {
        $validated = $request->validate([
            'remarks' => ['nullable', 'string', 'max:1000'],
        ]);

        $tracker = DB::transaction(function () use ($request, $wfhTracker, $validated): WfhTracker {
            $parent = WorkFromHome::whereKey($wfhTracker->work_from_home_id)->lockForUpdate()->firstOrFail();
            if ($parent->status !== 'approved') {
                throw ValidationException::withMessages(['status' => 'Only approved WFH requests can be verified.']);
            }

            $record = WfhTracker::query()->lockForUpdate()->findOrFail($wfhTracker->id);
            if ($record->status !== 'submitted') {
                throw ValidationException::withMessages([
                    'status' => 'Only submitted WFH Daily Activity Logs can be verified by a supervisor.',
                ]);
            }

            if ($record->supervisor_status === 'approved') {
                throw ValidationException::withMessages([
                    'status' => 'This WFH Daily Activity Log has already been noted by a supervisor.',
                ]);
            }

            if (
                $this->hasDepartmentApproversFor($parent->employee_id, $parent->id)
                && ! $this->isAssignedSupervisorFor($request->user(), $parent)
            ) {
                throw ValidationException::withMessages([
                    'supervisor_status' => 'Waiting for the employee\'s assigned Supervisor to approve ("Noted by") first.',
                ]);
            }

            $record->update([
                'supervisor_status' => 'approved',
                'supervisor_approved_by' => $request->user()->id,
                'supervisor_reviewed_at' => now(),
                'supervisor_remarks' => $validated['remarks'] ?? null,
            ]);

            return $record;
        });

        $parent = WorkFromHome::with('employee:id,user_id,firstname,lastname')->find($tracker->work_from_home_id);
        if ($parent) {
            $empName = trim(($parent->employee?->firstname ?? '').' '.($parent->employee?->lastname ?? '')) ?: 'An employee';
            $formattedDate = $tracker->date_attendance->format('M j, Y');
            $notif = app(NotificationService::class);

            $notif->toAdmins(
                category: 'request',
                title: 'WFH Task Plan approved',
                message: "{$request->user()->name} approved {$empName}'s WFH task plan for {$formattedDate} ({$parent->request_no}). Employee can now submit task progress & proofs.",
                url: '/admin/wfh/progress',
                exceptUserId: $request->user()?->id,
                subjectType: 'wfh',
                subjectId: $parent->id,
            );

            if ($parent->employee?->user_id) {
                $notif->toUsers(
                    userIds: [$parent->employee->user_id],
                    category: 'request',
                    title: 'WFH Tasks Approved — Submit Progress & Proof',
                    message: "{$request->user()->name} approved your WFH tasks for {$formattedDate} ({$parent->request_no}). You can now submit Progress & Proof per task on your Dashboard.",
                    level: 'success',
                    url: '/employee',
                    subjectType: 'wfh',
                    subjectId: $parent->id,
                );
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'WFH task plan approved. The employee can now submit sequential Progress & Proof on their Dashboard.',
            'data' => $this->freshDetail($tracker->work_from_home_id),
        ]);
    }

    /**
     * Step A — Supervisor Return:
     * Returns the submitted WFH Daily Activity Log to the employee with mandatory remarks.
     */
    public function supervisorReturn(Request $request, WfhTracker $wfhTracker): JsonResponse
    {
        $validated = $request->validate([
            'remarks' => ['required', 'string', 'max:1000'],
        ]);

        $tracker = DB::transaction(function () use ($request, $wfhTracker, $validated): WfhTracker {
            $parent = WorkFromHome::whereKey($wfhTracker->work_from_home_id)->lockForUpdate()->firstOrFail();
            if ($parent->status !== 'approved') {
                throw ValidationException::withMessages(['status' => 'Only approved WFH requests can be reviewed.']);
            }

            $record = WfhTracker::query()->lockForUpdate()->findOrFail($wfhTracker->id);
            if ($record->status !== 'submitted') {
                throw ValidationException::withMessages([
                    'status' => 'Only submitted WFH Daily Activity Logs can be returned.',
                ]);
            }

            $record->update([
                'status' => 'returned',
                'supervisor_status' => 'returned',
                'supervisor_approved_by' => $request->user()->id,
                'supervisor_reviewed_at' => now(),
                'supervisor_remarks' => $validated['remarks'],
                'remarks' => $validated['remarks'],
            ]);

            return $record;
        });

        $parent = WorkFromHome::with('employee:id,user_id')->find($tracker->work_from_home_id);
        if ($parent?->employee?->user_id) {
            app(NotificationService::class)->toUsers(
                userIds: [$parent->employee->user_id],
                category: 'request',
                title: 'WFH Daily Activity Log returned by Supervisor',
                message: "Your WFH Daily Activity Log for ".$tracker->date_attendance->format('M j, Y')
                    ." ({$parent->request_no}) was returned by {$request->user()->name}. Remarks: {$validated['remarks']}",
                level: 'warning',
                url: '/employee/requests/work-from-home',
                subjectType: 'wfh',
                subjectId: $parent->id,
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'WFH Daily Activity Log returned to the employee for revision.',
            'data' => $this->freshDetail($tracker->work_from_home_id),
        ]);
    }

    public function accept(Request $request, WfhTracker $wfhTracker): JsonResponse
    {
        $user = $request->user();
        $roleName = mb_strtolower(trim((string) ($user?->role?->name ?? '')));
        if ($roleName === 'supervisor') {
            return response()->json([
                'success' => false,
                'message' => 'Supervisors cannot perform HR final verification. Use Supervisor Verification ("Noted by") instead.',
            ], 403);
        }

        $validated = $request->validate([
            'remarks' => ['nullable', 'string', 'max:1000'],
            'override_supervisor' => ['nullable', 'boolean'],
        ]);

        $overrideSupervisor = (bool) ($validated['override_supervisor'] ?? false);
        $tracker = $this->review($request, $wfhTracker, 'accepted', $validated['remarks'] ?? null, $overrideSupervisor);

        return response()->json([
            'success' => true,
            'message' => 'WFH Activity Log approved. The employee can now submit sequential Progress & Proof on their Dashboard; attendance will be posted after HR reviews the completed proofs.',
            'data' => $this->freshDetail($tracker->work_from_home_id),
        ]);
    }

    /**
     * Stage 3 — Final Progress & Proof Review (WFH Progress Monitoring):
     * HR/Admin reviews all submitted Progress & Proof attachments and posts final attendance to time_logs.
     */
    public function verifyProgress(Request $request, WfhTracker $wfhTracker): JsonResponse
    {
        $roleName = mb_strtolower(trim((string) ($request->user()?->role?->name ?? '')));
        if ($roleName === 'supervisor') {
            return response()->json([
                'success' => false,
                'message' => 'Only HR or Administrator can perform final proof verification and post attendance.',
            ], 403);
        }

        $validated = $request->validate([
            'remarks' => ['nullable', 'string', 'max:1000'],
        ]);

        $tracker = DB::transaction(function () use ($request, $wfhTracker, $validated): WfhTracker {
            $parent = WorkFromHome::whereKey($wfhTracker->work_from_home_id)->lockForUpdate()->firstOrFail();
            if ($parent->status !== 'approved') {
                throw ValidationException::withMessages(['status' => 'Only approved WFH requests can be verified.']);
            }

            $record = WfhTracker::query()->with('entries')->lockForUpdate()->findOrFail($wfhTracker->id);
            if ($record->status !== 'accepted') {
                throw ValidationException::withMessages([
                    'status' => 'The Activity Log must be approved first before verifying progress & proofs.',
                ]);
            }

            if ($record->progress_verified_at !== null) {
                throw ValidationException::withMessages([
                    'status' => 'Progress & proofs for this WFH day have already been verified and posted to attendance.',
                ]);
            }

            $loggedEntries = $record->entries->filter(
                fn (WfhActivityLogEntry $e): bool => trim((string) $e->task_description) !== ''
            );
            $completedEntries = $loggedEntries->filter(
                fn (WfhActivityLogEntry $e): bool => trim((string) ($e->remarks_output ?? '')) !== ''
                    && ! empty($e->progress_proof_path)
            );

            if ($loggedEntries->isEmpty() || $completedEntries->count() < $loggedEntries->count()) {
                throw ValidationException::withMessages([
                    'entries' => "Cannot verify yet: only {$completedEntries->count()} of {$loggedEntries->count()} task(s) have Progress & Proof submitted.",
                ]);
            }

            $remarks = $validated['remarks'] ?? null;
            $record->update([
                'progress_verified_by' => $request->user()->id,
                'progress_verified_at' => now(),
                'remarks' => $remarks ?? $record->remarks,
            ]);

            $this->recordAttendance($record, $remarks);

            return $record;
        });

        $parent = WorkFromHome::with('employee:id,user_id')->find($tracker->work_from_home_id);
        if ($parent?->employee?->user_id) {
            app(NotificationService::class)->toUsers(
                userIds: [$parent->employee->user_id],
                category: 'request',
                title: 'WFH Progress Verified & Attendance Posted',
                message: "Your WFH Progress & Proofs for ".$tracker->date_attendance->format('M j, Y')
                    ." ({$parent->request_no}) were verified by {$request->user()->name} and posted to your attendance.",
                level: 'success',
                url: '/employee/attendance',
                subjectType: 'wfh',
                subjectId: $parent->id,
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'WFH Progress & Proofs verified and final attendance posted to Time Logs.',
            'data' => $this->freshDetail($tracker->work_from_home_id),
        ]);
    }

    /**
     * Stage 3 — Decline/Void invalid Progress & Proofs from WFH Progress Monitoring.
     */
    public function declineProgress(Request $request, WfhTracker $wfhTracker): JsonResponse
    {
        $roleName = mb_strtolower(trim((string) ($request->user()?->role?->name ?? '')));
        if ($roleName === 'supervisor') {
            return response()->json([
                'success' => false,
                'message' => 'Only HR or Administrator can decline final WFH progress verification.',
            ], 403);
        }

        $validated = $request->validate([
            'remarks' => ['required', 'string', 'max:1000'],
        ]);

        $tracker = DB::transaction(function () use ($request, $wfhTracker, $validated): WfhTracker {
            $record = WfhTracker::query()->lockForUpdate()->findOrFail($wfhTracker->id);
            $record->update([
                'status' => 'voided',
                'remarks' => $validated['remarks'],
                'progress_verified_by' => $request->user()->id,
                'progress_verified_at' => null,
            ]);

            TimeLog::query()
                ->where('employee_id', $record->employee_id)
                ->whereDate('work_date', $record->date_attendance->toDateString())
                ->where('source', 'wfh')
                ->delete();

            return $record;
        });

        $parent = WorkFromHome::with('employee:id,user_id')->find($tracker->work_from_home_id);
        if ($parent?->employee?->user_id) {
            app(NotificationService::class)->toUsers(
                userIds: [$parent->employee->user_id],
                category: 'request',
                title: 'WFH Progress & Proof Declined',
                message: "Your WFH Progress & Proofs for ".$tracker->date_attendance->format('M j, Y')
                    ." ({$parent->request_no}) were declined by {$request->user()->name}. Remarks: {$validated['remarks']}",
                level: 'warning',
                url: '/employee/requests/work-from-home',
                subjectType: 'wfh',
                subjectId: $parent->id,
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'WFH Progress & Proofs declined and attendance was not credited.',
            'data' => $this->freshDetail($tracker->work_from_home_id),
        ]);
    }

    public function returnDay(Request $request, WfhTracker $wfhTracker): JsonResponse
    {
        $validated = $request->validate([
            'remarks' => ['required', 'string', 'max:1000'],
        ]);

        $tracker = $this->review($request, $wfhTracker, 'returned', $validated['remarks']);

        $parent = WorkFromHome::with('employee:id,user_id')->find($tracker->work_from_home_id);
        if ($parent?->employee?->user_id) {
            app(NotificationService::class)->toUsers(
                userIds: [$parent->employee->user_id],
                category: 'request',
                title: 'WFH Daily Activity Log returned by HR',
                message: "Your WFH Daily Activity Log for ".$tracker->date_attendance->format('M j, Y')
                    ." ({$parent->request_no}) was returned by HR. Remarks: {$validated['remarks']}",
                level: 'warning',
                url: '/employee/requests/work-from-home',
                subjectType: 'wfh',
                subjectId: $parent->id,
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'WFH Daily Activity Log returned to the employee.',
            'data' => $this->freshDetail($tracker->work_from_home_id),
        ]);
    }

    /**
     * Cancel an approved WFH request from Document Review without deleting records.
     */
    public function cancel(Request $request, WorkFromHome $workFromHome): JsonResponse
    {
        $requestNo = $workFromHome->request_no;

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $reason = $validated['reason'] ?? null;
        $actor = $request->user()?->name ?? 'Admin';
        $note = "Cancelled by {$actor}" . ($reason ? ": {$reason}" : '');

        DB::transaction(function () use ($workFromHome, $note) {
            $record = WorkFromHome::whereKey($workFromHome->id)->lockForUpdate()->firstOrFail();
            if (! in_array($record->status, ['pending', 'approved'], true)) {
                throw ValidationException::withMessages(['status' => 'Only pending or approved WFH requests can be cancelled.']);
            }
            $record->update([
                'status' => 'cancelled',
                'remarks' => $record->remarks ? $record->remarks . "\n" . $note : $note,
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => "Work From Home request {$requestNo} was cancelled successfully.",
            'data' => $this->formatSummary($workFromHome->fresh($this->relations())),
        ]);
    }

    private function review(
        Request $request,
        WfhTracker $wfhTracker,
        string $status,
        ?string $remarks,
        bool $overrideSupervisor = false
    ): WfhTracker {
        return DB::transaction(function () use ($request, $wfhTracker, $status, $remarks, $overrideSupervisor): WfhTracker {
            $parent = WorkFromHome::whereKey($wfhTracker->work_from_home_id)->lockForUpdate()->firstOrFail();
            if ($parent->status !== 'approved') {
                throw ValidationException::withMessages(['status' => 'Only approved WFH requests can be reviewed.']);
            }
            $record = WfhTracker::query()
                ->lockForUpdate()
                ->findOrFail($wfhTracker->id);

            if ($record->status !== 'submitted') {
                throw ValidationException::withMessages([
                    'status' => 'Only submitted WFH days can be reviewed.',
                ]);
            }

            if ($status === 'accepted') {
                if (
                    ! $overrideSupervisor
                    && $record->supervisor_status !== 'approved'
                    && $this->hasDepartmentApproversFor($parent->employee_id, $parent->id)
                ) {
                    throw ValidationException::withMessages([
                        'supervisor_status' => 'Waiting for the employee\'s assigned Supervisor to approve ("Noted by") first.',
                    ]);
                }
            }

            $record->update([
                'status' => $status,
                'approved_by' => $request->user()->id,
                'reviewed_at' => now(),
                'remarks' => $remarks ?? $record->remarks,
            ]);

            // Note: Attendance is NOT posted here — it is posted in Stage 3 (verifyProgress)
            // after the employee submits Progress & Proof for all tasks and HR reviews them.

            return $record;
        });
    }

    /**
     * Collect all assigned supervisor/department approver user IDs for an employee's WFH request
     * (from snapshotted department_request_approvals, Approval Workflow, department_approvers, or department head).
     *
     * @return array<int, int>
     */
    private function assignedSupervisorUserIds(int $employeeId, ?int $wfhId = null): array
    {
        $ids = [];

        if ($wfhId) {
            $snap = DepartmentRequestApprovals::records('wfh', $wfhId)
                ->pluck('user_id')
                ->filter()
                ->map(fn ($v) => (int) $v)
                ->all();
            $ids = array_merge($ids, $snap);
        }

        $deptId = DepartmentHead::departmentOf($employeeId);
        if ($deptId) {
            $flow = ApprovalWorkflow::for($deptId, 'wfh');
            if ($flow !== null && ($flow['requires_approval'] ?? false)) {
                foreach ($flow['levels'] ?? [] as $level) {
                    foreach (ApprovalWorkflow::approversOf($level, $employeeId) as $emp) {
                        if (! empty($emp->user_id)) {
                            $ids[] = (int) $emp->user_id;
                        }
                    }
                }
            }

            $deptApprovers = DB::table('department_approvers as da')
                ->join('employees as e', 'e.id', '=', 'da.employee_id')
                ->where('da.department_id', $deptId)
                ->where('e.status', true)
                ->where('da.employee_id', '!=', $employeeId)
                ->whereNotNull('e.user_id')
                ->pluck('e.user_id')
                ->map(fn ($v) => (int) $v)
                ->all();
            $ids = array_merge($ids, $deptApprovers);

            $headUserId = DepartmentHead::approverUserIdFor($employeeId);
            if ($headUserId) {
                $ids[] = $headUserId;
            }
        }

        return array_values(array_unique(array_filter($ids)));
    }

    private function hasDepartmentApproversFor(int $employeeId, ?int $wfhId = null): bool
    {
        return $this->assignedSupervisorUserIds($employeeId, $wfhId) !== [];
    }

    private function isAssignedSupervisorFor(?User $user, WorkFromHome $wfh): bool
    {
        if (! $user) {
            return false;
        }

        return in_array((int) $user->id, $this->assignedSupervisorUserIds($wfh->employee_id, $wfh->id), true);
    }

    /**
     * Record a verified WFH day as a complete attendance log in time_logs.
     */
    private function recordAttendance(WfhTracker $tracker, ?string $remarks = null): void
    {
        $tracker->load([
            'workFromHome',
            'entries',
            'employee.latestEmployment.workSchedule.days',
            'employee.employments.workSchedule.days',
        ]);

        $workDate = $tracker->date_attendance->toDateString();
        $wfh = $tracker->workFromHome;
        if ($wfh && $tracker->employee) {
            $wfh->setRelation('employee', $tracker->employee);
        }

        $schedule = $wfh ? $this->schedule->getWorkSchedule($wfh) : null;
        $dayPrefix = strtolower(substr(Carbon::parse($workDate)->format('l'), 0, 3));

        $scheduleDay = $schedule?->days
            ?->first(fn ($d) => strtolower(substr(trim((string) $d->day_of_week), 0, 3)) === $dayPrefix);

        $rawIn = $scheduleDay?->time_in ?: ($schedule?->time_in ?: '08:00:00');
        $rawOut = $scheduleDay?->time_out ?: ($schedule?->time_out ?: '17:00:00');

        $timeInStr = $rawIn instanceof Carbon ? $rawIn->format('H:i') : Carbon::parse((string) $rawIn)->format('H:i');
        $timeOutStr = $rawOut instanceof Carbon ? $rawOut->format('H:i') : Carbon::parse((string) $rawOut)->format('H:i');

        $tz = config('app.attendance_timezone', 'Asia/Manila');
        $scheduledIn = Carbon::parse("{$workDate} {$timeInStr}:00", $tz);
        $scheduledOut = Carbon::parse("{$workDate} {$timeOutStr}:00", $tz);

        if ($scheduledOut->lessThanOrEqualTo($scheduledIn)) {
            $scheduledOut->addDay();
        }

        $rawMinutes = max(0, (int) $scheduledIn->diffInMinutes($scheduledOut));
        $workedMinutes = $rawMinutes >= 480 ? $rawMinutes - 60 : $rawMinutes;
        $requestNo = $wfh?->request_no ?? 'WFH';

        $existingLog = TimeLog::query()
            ->where('employee_id', $tracker->employee_id)
            ->whereDate('work_date', $workDate)
            ->first();

        // Derive time_in, time_out, and worked_minutes from logged Activity Log task intervals when available.
        $loggedEntries = $tracker->entries
            ->filter(fn (WfhActivityLogEntry $e): bool => trim((string) $e->task_description) !== '')
            ->sortBy('start_time')
            ->values();

        if ($loggedEntries->isNotEmpty()) {
            $firstEntry = $loggedEntries->first();
            $lastEntry = $loggedEntries->last();

            $actualIn = Carbon::parse("{$workDate} {$firstEntry->start_time}", $tz);
            $actualOut = Carbon::parse("{$workDate} {$lastEntry->end_time}", $tz);
            if ($actualOut->lessThanOrEqualTo($actualIn)) {
                $actualOut->addDay();
            }

            $summedMinutes = (int) $loggedEntries->sum('duration_minutes');
            $actualWorkedMinutes = $summedMinutes > 0
                ? $summedMinutes
                : ($tracker->total_worked_minutes > 0 ? (int) $tracker->total_worked_minutes : $workedMinutes);
        } else {
            $actualIn = $existingLog?->time_in ?? $scheduledIn;
            $actualOut = $existingLog?->time_out ?? $scheduledOut;
            $actualWorkedMinutes = ($existingLog && $existingLog->worked_minutes > 0)
                ? (int) $existingLog->worked_minutes
                : $workedMinutes;
        }

        // Store local wall-clock shift times directly (matching biometric/admin TimeLog convention).
        $scheduledInDb = $scheduledIn->format('Y-m-d H:i:s');
        $scheduledOutDb = $scheduledOut->format('Y-m-d H:i:s');
        $actualInDb = $actualIn->format('Y-m-d H:i:s');
        $actualOutDb = $actualOut->format('Y-m-d H:i:s');

        if ($existingLog) {
            $existingLog->update([
                'work_schedule_id' => $schedule?->id ?? $existingLog->work_schedule_id,
                'scheduled_time_in' => $scheduledInDb,
                'scheduled_time_out' => $scheduledOutDb,
                'time_in' => $actualInDb,
                'time_out' => $actualOutDb,
                'worked_minutes' => $actualWorkedMinutes,
                'source' => 'wfh',
                'status' => 'complete',
                'remarks' => trim("Verified WFH Attendance ({$requestNo})" . ($remarks ? " — {$remarks}" : '')),
            ]);
            return;
        }

        TimeLog::create([
            'employee_id' => $tracker->employee_id,
            'work_date' => $workDate,
            'work_schedule_id' => $schedule?->id,
            'scheduled_time_in' => $scheduledInDb,
            'scheduled_time_out' => $scheduledOutDb,
            'time_in' => $actualInDb,
            'time_out' => $actualOutDb,
            'late_minutes' => 0,
            'raw_late_minutes' => 0,
            'grace_period_minutes' => (int) ($schedule?->grace_period ?? 0),
            'chargeable_late_minutes' => 0,
            'undertime_minutes' => 0,
            'worked_minutes' => $actualWorkedMinutes,
            'overtime_minutes' => 0,
            'source' => 'wfh',
            'status' => 'complete',
            'remarks' => trim("Verified WFH Attendance ({$requestNo})" . ($remarks ? " — {$remarks}" : '')),
        ]);
    }

    // =====================================================
    // FORMATTING
    // =====================================================

    /**
     * @return array<int|string, mixed>
     */
    private function relations(): array
    {
        return [
            'employee:id,emp_id,firstname,middlename,lastname,suffix,department_id',
            'employee.department:id,department_name',
            'employee.latestEmployment',
            'employee.latestEmployment.department:id,department_name',
            'employee.latestEmployment.position:id,position',
            'employee.latestEmployment.workSchedule:id,schedule_code,schedule_name,grace_period',
            'employee.latestEmployment.workSchedule.days:id,work_schedule_id,day_of_week,is_working_day,time_in,time_out',
            'approvedBy:id,name',
            'trackers' => fn ($query) => $query->orderBy('date_attendance'),
            'trackers.images',
            'trackers.entries',
            'trackers.approvedBy:id,name',
            'trackers.supervisorApprovedBy:id,name',
            'trackers.entriesEditedBy:id,name',
            'trackers.progressVerifiedBy:id,name',
        ];
    }

    public function freshDetail(int $workFromHomeId): array
    {
        return $this->formatDetail(
            WorkFromHome::query()->with($this->relations())->findOrFail($workFromHomeId)
        );
    }

    public function formatDetail(WorkFromHome $wfh): array
    {
        return [
            ...$this->formatSummary($wfh),
            'days' => $this->formatDays($wfh),
        ];
    }

    public function formatSummary(WorkFromHome $wfh): array
    {
        $days = collect($this->formatDays($wfh));
        $count = fn (string $status): int => $days->where('status', $status)->count();

        $timeLogsCount = TimeLog::where('employee_id', $wfh->employee_id)
            ->where('source', 'wfh')
            ->where(fn ($q) => $q->where('remarks', 'like', "%{$wfh->request_no}%")
                ->orWhere(fn ($dq) => $dq->whereDate('work_date', '>=', $wfh->start_date)->whereDate('work_date', '<=', $wfh->end_date)))
            ->count();

        $counts = [
            'expected' => $days->count(),
            'not_submitted' => $count('not_submitted') + $count('draft'),
            'submitted' => $count('submitted'),
            'awaiting_supervisor' => $days->filter(fn (array $d): bool => $d['status'] === 'submitted' && ($d['supervisor_status'] ?? 'pending') !== 'approved')->count(),
            'awaiting_hr' => $days->filter(fn (array $d): bool => $d['status'] === 'submitted' && ($d['supervisor_status'] ?? 'pending') === 'approved')->count(),
            'accepted' => $count('accepted'),
            'returned' => $count('returned'),
            'voided' => $count('voided'),
            'attachments' => $days->sum(fn (array $day): int => count($day['images']) + ($day['document'] ? 1 : 0)),
            'entries' => $days->sum(fn (array $day): int => count($day['entries'] ?? [])),
            'time_logs' => $timeLogsCount,
        ];

        $hasData = ($counts['attachments'] > 0) || ($counts['entries'] > 0) || ($counts['submitted'] > 0) || ($counts['accepted'] > 0) || ($timeLogsCount > 0);

        $documentStatus = match (true) {
            $wfh->status === 'cancelled' => 'cancelled',
            $counts['submitted'] > 0 => 'for_review',
            $counts['returned'] > 0 => 'returned',
            $counts['expected'] > 0 && $counts['accepted'] === $counts['expected'] => 'completed',
            default => 'incomplete',
        };

        return [
            'id' => $wfh->id,
            'request_no' => $wfh->request_no,
            'employee' => $this->formatEmployee($wfh->employee),
            'start_date' => $wfh->start_date?->toDateString(),
            'end_date' => $wfh->end_date?->toDateString(),
            'number_of_days' => $wfh->number_of_days,
            'reason' => $wfh->reason,
            'supervisor_name' => \App\Support\DepartmentRequestApprovals::resolveSupervisorDisplay(
                employeeId: (int) $wfh->employee_id,
                requestId: (int) $wfh->id,
                type: 'wfh',
                storedName: $wfh->supervisor_name,
            ),
            'request_date' => $wfh->request_date?->toDateString(),
            'remarks' => $wfh->remarks,
            'status' => $wfh->status,
            'approved_by' => $wfh->approvedBy?->name,
            'approved_at' => $wfh->approved_at?->toDateString(),
            'has_schedule' => $this->schedule->hasSchedule($wfh),
            'has_department_approvers' => $this->hasDepartmentApproversFor($wfh->employee_id, $wfh->id),
            'is_assigned_supervisor' => $this->isAssignedSupervisorFor(auth()->user(), $wfh),
            'document_status' => $documentStatus,
            'counts' => $counts,
            'has_data' => $hasData,
        ];
    }

    /**
     * Scheduled dates merged with existing tracker rows.
     *
     * @return array<int, array<string, mixed>>
     */
    public function formatDays(WorkFromHome $wfh): array
    {
        $trackers = $wfh->trackers->keyBy(
            fn (WfhTracker $tracker): string => $tracker->date_attendance->toDateString()
        );

        $breakdownByDate = collect($this->schedule->scheduleBreakdown($wfh)['breakdown'] ?? [])
            ->keyBy('date');

        return collect($this->schedule->workingDates($wfh))
            ->merge($trackers->keys())
            ->unique()
            ->sort()
            ->values()
            ->map(function (string $date) use ($wfh, $trackers, $breakdownByDate): array {
                /** @var WfhTracker|null $tracker */
                $tracker = $trackers->get($date);
                $dayMeta = $breakdownByDate->get($date);
                [$scheduledIn, $scheduledOut] = $this->resolveShiftBounds($wfh, $date);

                $entries = $tracker
                    ? $tracker->entries->map(fn (WfhActivityLogEntry $entry): array => [
                        'id' => $entry->id,
                        'start_time' => substr((string) $entry->start_time, 0, 5),
                        'end_time' => substr((string) $entry->end_time, 0, 5),
                        'task_description' => $entry->task_description,
                        'remarks_output' => $entry->remarks_output,
                        'progress_updated_at' => $entry->progress_updated_at?->toIso8601String(),
                        'progress_proof' => $entry->progress_proof_path ? $this->fileInfo($entry->progress_proof_path) : null,
                        'duration_minutes' => (int) $entry->duration_minutes,
                        'sort_order' => (int) $entry->sort_order,
                    ])->values()->all()
                    : [];

                return [
                    'date' => $date,
                    'schedule_time' => $dayMeta['schedule_time'] ?? null,
                    'shift_start' => $scheduledIn->format('H:i'),
                    'shift_end' => $scheduledOut->format('H:i'),
                    'tracker_id' => $tracker?->id,
                    'status' => $tracker?->status ?? 'not_submitted',
                    'remarks' => $tracker?->remarks,
                    'end_of_day_summary' => $tracker?->end_of_day_summary,
                    'employee_certified' => (bool) ($tracker?->employee_certified ?? false),
                    'certified_at' => $tracker?->certified_at?->toIso8601String(),
                    'supervisor_status' => $tracker?->supervisor_status ?? 'pending',
                    'supervisor_approved_by' => $tracker?->supervisorApprovedBy?->name,
                    'supervisor_reviewed_at' => $tracker?->supervisor_reviewed_at?->toIso8601String(),
                    'supervisor_remarks' => $tracker?->supervisor_remarks,
                    'total_worked_minutes' => (int) ($tracker?->total_worked_minutes ?? 0),
                    'entries_edited_by' => $tracker?->entriesEditedBy?->name,
                    'entries_edited_at' => $tracker?->entries_edited_at?->toIso8601String(),
                    'progress_verified_by' => $tracker?->progressVerifiedBy?->name,
                    'progress_verified_at' => $tracker?->progress_verified_at?->toIso8601String(),
                    'submitted_at' => $tracker?->submitted_at?->toIso8601String(),
                    'reviewed_at' => $tracker?->reviewed_at?->toIso8601String(),
                    'reviewed_by' => $tracker?->approvedBy?->name,
                    'entries' => $entries,
                    'document' => $tracker?->doc_path ? $this->fileInfo($tracker->doc_path) : null,
                    'images' => $tracker
                        ? $tracker->images->map(fn ($image): array => [
                            'id' => $image->id,
                            ...$this->fileInfo($image->image_path),
                        ])->values()->all()
                        : [],
                ];
            })
            ->all();
    }

    private function formatEmployee(?Employee $employee): array
    {
        $employment = $employee?->latestEmployment;

        $name = collect([
            $employee?->firstname,
            $employee?->middlename,
            $employee?->lastname,
            $employee?->suffix,
        ])->filter()->implode(' ');

        return [
            'id' => $employee?->id,
            'emp_id' => $employee?->emp_id,
            'name' => $name !== '' ? $name : 'Unknown Employee',
            // employments is the source of truth; employees.department_id is the fallback.
            'department' => $employment?->department?->department_name
                ?? $employee?->department?->department_name,
            'position' => $employment?->position?->position,
            'work_schedule' => $employment?->workSchedule?->schedule_name,
        ];
    }

    private function fileInfo(string $path): array
    {
        $cleanPath = ltrim($path, '/');
        $isPdf = str_ends_with(strtolower($cleanPath), '.pdf');
        $publicUrl = str_starts_with($path, 'http')
            ? $path
            : asset('storage/'.$cleanPath);

        $inlineUrl = $publicUrl;
        if (! $isPdf && Storage::disk('public')->exists($cleanPath)) {
            try {
                $bytes = Storage::disk('public')->get($cleanPath);
                $mime = Storage::disk('public')->mimeType($cleanPath) ?: 'image/jpeg';
                $inlineUrl = 'data:'.$mime.';base64,'.base64_encode($bytes);
            } catch (Throwable) {
                $inlineUrl = $publicUrl;
            }
        }

        return [
            'path' => $path,
            'url' => $inlineUrl,
            'public_url' => $publicUrl,
            'name' => basename($path),
            'mime' => $isPdf ? 'application/pdf' : 'image',
        ];
    }
}