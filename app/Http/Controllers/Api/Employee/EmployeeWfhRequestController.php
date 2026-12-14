<?php

namespace App\Http\Controllers\Api\Employee;

use App\Http\Controllers\Api\Admin\WfhDocumentController as AdminWfhDocumentController;
use App\Http\Controllers\Api\Admin\WfhRequestController as AdminWfhRequestController;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\TimeLog;
use App\Models\WfhActivityLogEntry;
use App\Models\WfhTracker;
use App\Models\WorkFromHome;
use App\Services\NotificationService;
use App\Services\WfhScheduleService;
use App\Support\DepartmentHead;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class EmployeeWfhRequestController extends Controller
{
    public function __construct(
        private readonly AdminWfhRequestController $requests,
        private readonly AdminWfhDocumentController $documents,
        private readonly WfhScheduleService $schedule,
    ) {}

    private function employee(Request $request): Employee
    {
        return $request->user()->employee ?? abort(404, 'No employee profile associated with this account.');
    }

    public function index(Request $request): JsonResponse
    {
        $employee = $this->employee($request);
        $employee->load([
            'latestEmployment.workSchedule.days',
            'employments.workSchedule.days',
        ]);

        $records = WorkFromHome::where('employee_id', $employee->id)
            ->with([
                'approvedBy:id,name',
                'trackers' => fn ($query) => $query->orderBy('date_attendance'),
                'trackers.images',
                'trackers.entries',
                'trackers.approvedBy:id,name',
                'trackers.supervisorApprovedBy:id,name',
                'trackers.entriesEditedBy:id,name',
            ])
            ->latest('id')
            ->get()
            ->map(function ($record) use ($employee) {
                $record->setRelation('employee', $employee);
                $details = $this->schedule->scheduleBreakdown($record);
                $docSummary = $this->documents->formatSummary($record);
                $days = $this->documents->formatDays($record);

                $supervisorDisplay = \App\Support\DepartmentRequestApprovals::resolveSupervisorDisplay(
                    employeeId: (int) $record->employee_id,
                    requestId: (int) $record->id,
                    type: 'wfh',
                    storedName: $record->supervisor_name,
                );

                $deptApprovals = \App\Support\DepartmentRequestApprovals::records('wfh', $record->id)
                    ->orderBy('level')
                    ->orderBy('id')
                    ->get(['user_id', 'level', 'approver_name', 'approver_position', 'status', 'acted_at', 'remarks']);

                return [
                    'id' => $record->id,
                    'request_no' => $record->request_no,
                    'start_date' => $record->start_date?->toDateString(),
                    'end_date' => $record->end_date?->toDateString(),
                    'number_of_days' => $record->number_of_days,
                    'calendar_days' => $details['calendar_days'],
                    'working_dates' => $details['working_dates'],
                    'breakdown' => $details['breakdown'],
                    'schedule_name' => $details['schedule_name'],
                    'schedule_code' => $details['schedule_code'],
                    'working_days' => $details['working_days'],
                    'rest_days' => $details['rest_days'],
                    'reason' => $record->reason,
                    'supervisor_name' => $supervisorDisplay,
                    'dept_head_status' => $record->dept_head_status ?? 'skipped',
                    'department_approvals' => $deptApprovals,
                    'request_date' => $record->request_date?->toDateString(),
                    'status' => $record->status,
                    'remarks' => $record->remarks,
                    'approved_by' => $record->approvedBy?->name,
                    'approved_at' => $record->approved_at?->toDateString(),
                    'document_status' => $docSummary['document_status'],
                    'counts' => $docSummary['counts'],
                    'days' => $days,
                ];
            });
        return response()->json(['success' => true, 'data' => $records]);
    }

    /**
     * Allow the employee to upload daily proof of work for their approved WFH request.
     */
    public function attachDay(Request $request, WorkFromHome $workFromHome): JsonResponse
    {
        $employee = $this->employee($request);
        if ((int) $workFromHome->employee_id !== (int) $employee->id) {
            abort(403, 'You are not authorized to submit attachments for this WFH request.');
        }

        // Proof of Work is attached on Time Out. Outside of the Time Out flow, the employee may
        // only update/resubmit proof for a day they have already timed out.
        $date = $request->input('date_attendance');
        $timedOut = $date && TimeLog::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $date)
            ->whereNotNull('time_in')
            ->whereNotNull('time_out')
            ->exists();

        if (! $timedOut) {
            throw ValidationException::withMessages([
                'date_attendance' => 'Proof of Work can only be attached when you Time Out from the Dashboard on your approved WFH day.',
            ]);
        }

        return $this->documents->attach($request, $workFromHome);
    }

    /**
     * Load the WFH Daily Activity Log form data for one approved working date,
     * including dynamic 30-minute slots from the employee's assigned Work Schedule
     * and the 6:30 PM same-day cutoff state.
     */
    public function activityLog(Request $request, WorkFromHome $workFromHome, string $date): JsonResponse
    {
        $employee = $this->employee($request);
        if ((int) $workFromHome->employee_id !== (int) $employee->id) {
            abort(403, 'You are not authorized to access this WFH Daily Activity Log.');
        }

        if ($workFromHome->status !== 'approved') {
            throw ValidationException::withMessages([
                'status' => 'Daily Activity Logs are only available for approved WFH requests.',
            ]);
        }

        $employee->loadMissing([
            'department:id,department_name',
            'latestEmployment.department:id,department_name',
            'latestEmployment.position:id,position',
            'latestEmployment.workSchedule.days',
            'employments.workSchedule.days',
        ]);
        $workFromHome->setRelation('employee', $employee);

        $workDate = Carbon::parse($date)->toDateString();
        if (! in_array($workDate, $this->schedule->workingDates($workFromHome), true)) {
            throw ValidationException::withMessages([
                'date' => 'The selected date is not a scheduled working day within this WFH request.',
            ]);
        }

        $workFromHome->load([
            'approvedBy:id,name',
            'trackers' => fn ($q) => $q->whereDate('date_attendance', $workDate),
            'trackers.images',
            'trackers.entries',
            'trackers.approvedBy:id,name',
            'trackers.supervisorApprovedBy:id,name',
        ]);

        [$schedule, $scheduledIn, $scheduledOut] = $this->resolveShiftForDate($workFromHome, $workDate);
        $defaultSlots = $this->generateDynamicSlots($scheduledIn, $scheduledOut);

        $days = collect($this->documents->formatDays($workFromHome));
        $dayData = $days->first(fn (array $d): bool => $d['date'] === $workDate);

        $cutoff = $this->computeCutoffState($workFromHome, $workDate, $dayData['status'] ?? 'not_submitted');

        $empName = collect([
            $employee->firstname,
            $employee->middlename,
            $employee->lastname,
            $employee->suffix,
        ])->filter()->implode(' ');

        return response()->json([
            'success' => true,
            'data' => [
                'wfh' => [
                    'id' => $workFromHome->id,
                    'request_no' => $workFromHome->request_no,
                    'start_date' => $workFromHome->start_date?->toDateString(),
                    'end_date' => $workFromHome->end_date?->toDateString(),
                    'supervisor_name' => $workFromHome->supervisor_name,
                    'reason' => $workFromHome->reason,
                ],
                'employee' => [
                    'id' => $employee->id,
                    'emp_id' => $employee->emp_id,
                    'name' => $empName !== '' ? $empName : ($request->user()?->name ?? 'Employee'),
                    'position' => $employee->latestEmployment?->position?->position,
                    'department' => $employee->latestEmployment?->department?->department_name
                        ?? $employee->department?->department_name,
                    'work_schedule' => $schedule?->schedule_name ?? 'Standard Schedule',
                ],
                'date' => $workDate,
                'schedule_time' => $scheduledIn->format('g:i A').' – '.$scheduledOut->format('g:i A'),
                'shift_start' => $scheduledIn->format('H:i'),
                'shift_end' => $scheduledOut->format('H:i'),
                'default_slots' => $defaultSlots,
                'tracker' => $dayData,
                'cutoff' => $cutoff,
            ],
        ]);
    }

    /**
     * Save draft or submit the WFH Daily Activity Log (APS.HRA.FL.079) for an approved WFH working date.
     */
    public function submitActivityLog(Request $request, WorkFromHome $workFromHome): JsonResponse
    {
        $employee = $this->employee($request);
        if ((int) $workFromHome->employee_id !== (int) $employee->id) {
            abort(403, 'You are not authorized to submit this WFH Daily Activity Log.');
        }

        if ($workFromHome->status !== 'approved') {
            throw ValidationException::withMessages([
                'status' => 'Daily Activity Logs can only be submitted for approved WFH requests.',
            ]);
        }

        // Decode JSON-encoded entries when sent via multipart/form-data
        if (is_string($request->input('entries'))) {
            $decoded = json_decode($request->input('entries'), true);
            $request->merge(['entries' => is_array($decoded) ? $decoded : []]);
        }
        if ($request->has('employee_certified') && is_string($request->input('employee_certified'))) {
            $request->merge([
                'employee_certified' => filter_var($request->input('employee_certified'), FILTER_VALIDATE_BOOLEAN),
            ]);
        }

        $validated = $request->validate([
            'date_attendance' => ['required', 'date'],
            'mode' => ['required', 'in:draft,submit'],
            'entries' => ['required', 'array', 'min:1'],
            'entries.*.start_time' => ['required', 'date_format:H:i'],
            'entries.*.end_time' => ['required', 'date_format:H:i'],
            'entries.*.task_description' => ['nullable', 'string', 'max:1000'],
            'entries.*.remarks_output' => ['nullable', 'string', 'max:1000'],
            'end_of_day_summary' => ['nullable', 'string', 'max:2000'],
            'employee_certified' => ['nullable', 'boolean'],
            'images' => ['nullable', 'array', 'max:10'],
            'images.*' => ['file', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'document' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:4096'],
        ]);

        $employee->loadMissing([
            'latestEmployment.workSchedule.days',
            'employments.workSchedule.days',
        ]);
        $workFromHome->setRelation('employee', $employee);

        $workDate = Carbon::parse($validated['date_attendance'])->toDateString();
        if (! in_array($workDate, $this->schedule->workingDates($workFromHome), true)) {
            throw ValidationException::withMessages([
                'date_attendance' => 'The selected date is not a scheduled working day within this WFH request.',
            ]);
        }

        $mode = $validated['mode'];
        $certified = (bool) ($validated['employee_certified'] ?? false);

        // Enforce that every task time span falls strictly within the employee's assigned schedule
        [, $scheduledIn, $scheduledOut] = $this->resolveShiftForDate($workFromHome, $workDate);
        $shiftLabel = $scheduledIn->format('g:i A').' – '.$scheduledOut->format('g:i A');
        $isOvernightShift = $scheduledOut->toDateString() !== $scheduledIn->toDateString();

        // Compute duration for each entry and validate at least one logged task on submit
        $normalizedEntries = [];
        $totalWorkedMinutes = 0;
        $loggedCount = 0;

        foreach ($validated['entries'] as $idx => $row) {
            $start = Carbon::parse("{$workDate} {$row['start_time']}");
            $end = Carbon::parse("{$workDate} {$row['end_time']}");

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
                    'entries' => "Task #".($idx + 1).": End time ({$row['end_time']}) must be after Start time ({$row['start_time']}).",
                ]);
            }

            if ($start->lt($scheduledIn) || $end->gt($scheduledOut)) {
                throw ValidationException::withMessages([
                    'entries' => "Task #".($idx + 1)." ({$row['start_time']} – {$row['end_time']}) must be within your assigned schedule ({$shiftLabel}).",
                ]);
            }

            $task = trim((string) ($row['task_description'] ?? ''));
            $duration = $task !== '' ? max(0, (int) $start->diffInMinutes($end)) : 0;

            if ($task !== '') {
                $loggedCount++;
                $totalWorkedMinutes += $duration;
            }

            // Remarks / Output / Progress is locked until submitted tasks are approved.
            $normalizedEntries[] = [
                'start_time' => $row['start_time'],
                'end_time' => $row['end_time'],
                'task_description' => $task,
                'remarks_output' => null,
                'duration_minutes' => $duration,
                'sort_order' => $idx,
            ];
        }

        if ($mode === 'submit') {
            if ($loggedCount === 0) {
                throw ValidationException::withMessages([
                    'entries' => 'Please log at least one task or activity before submitting your WFH Daily Activity Log.',
                ]);
            }

            if (! $certified) {
                throw ValidationException::withMessages([
                    'employee_certified' => 'You must check the Employee Certification confirming your entries are true and accurate before submitting.',
                ]);
            }
        }

        $storedPaths = [];
        $replacedDocument = null;
        $directory = "wfh/{$workFromHome->employee_id}/{$workFromHome->id}";

        try {
            $tracker = DB::transaction(function () use (
                $request,
                $workFromHome,
                $workDate,
                $mode,
                $certified,
                $validated,
                $normalizedEntries,
                $totalWorkedMinutes,
                $directory,
                &$storedPaths,
                &$replacedDocument
            ): WfhTracker {
                $existing = WfhTracker::query()
                    ->where('work_from_home_id', $workFromHome->id)
                    ->whereDate('date_attendance', $workDate)
                    ->lockForUpdate()
                    ->first();

                if ($existing?->status === 'accepted') {
                    throw ValidationException::withMessages([
                        'date_attendance' => 'This WFH Daily Activity Log was already verified and locked by HR.',
                    ]);
                }

                if ($existing?->status === 'submitted') {
                    throw ValidationException::withMessages([
                        'date_attendance' => 'This WFH Daily Activity Log is already submitted and awaiting review.',
                    ]);
                }

                if ($existing?->status === 'voided') {
                    throw ValidationException::withMessages([
                        'date_attendance' => 'This WFH Daily Activity Log was voided after missing your scheduled Time Out cutoff.',
                    ]);
                }

                // Enforce scheduled Time Out cutoff (Asia/Manila) — EXCEPT when resubmitting a returned log!
                $cutoff = $this->computeCutoffState($workFromHome, $workDate, $existing?->status ?? 'not_submitted');
                if ($cutoff['is_past_cutoff'] && ! $cutoff['is_returned']) {
                    throw ValidationException::withMessages([
                        'date_attendance' => "Your scheduled Time Out cutoff ({$cutoff['cutoff_time']}) has passed. This WFH Daily Activity Log can no longer be submitted and is rendered null and void.",
                    ]);
                }

                if ($mode === 'submit' && $cutoff['is_future'] && ! $cutoff['is_returned']) {
                    throw ValidationException::withMessages([
                        'date_attendance' => "You can only submit a WFH Daily Activity Log on the scheduled WFH date (before {$cutoff['cutoff_time']}).",
                    ]);
                }

                $tracker = $existing ?? new WfhTracker([
                    'employee_id' => $workFromHome->employee_id,
                    'work_from_home_id' => $workFromHome->id,
                    'date_attendance' => $workDate,
                ]);

                if ($request->hasFile('document')) {
                    $replacedDocument = $tracker->doc_path;
                    $path = $request->file('document')->store($directory, 'public');
                    $storedPaths[] = $path;
                    $tracker->doc_path = $path;
                }

                if ($mode === 'submit') {
                    $tracker->fill([
                        'status' => 'submitted',
                        'end_of_day_summary' => $validated['end_of_day_summary'] ?? null,
                        'employee_certified' => true,
                        'certified_at' => now(),
                        'total_worked_minutes' => $totalWorkedMinutes,
                        'submitted_at' => now(),
                        // Reset dual-approval fields on submission/resubmission
                        'supervisor_status' => 'pending',
                        'supervisor_approved_by' => null,
                        'supervisor_reviewed_at' => null,
                        'approved_by' => null,
                        'reviewed_at' => null,
                    ])->save();
                } else {
                    // Preserve 'returned' status when saving a draft of a returned log so it won't be auto-voided
                    $draftStatus = $existing?->status === 'returned' ? 'returned' : 'draft';
                    $tracker->fill([
                        'status' => $draftStatus,
                        'end_of_day_summary' => $validated['end_of_day_summary'] ?? null,
                        'employee_certified' => $certified,
                        'total_worked_minutes' => $totalWorkedMinutes,
                    ])->save();
                }

                // Replace activity log entries atomically
                $tracker->entries()->delete();
                foreach ($normalizedEntries as $entryData) {
                    $tracker->entries()->create($entryData);
                }

                foreach ($request->file('images', []) as $image) {
                    $path = $image->store($directory, 'public');
                    $storedPaths[] = $path;
                    $tracker->images()->create(['image_path' => $path]);
                }

                return $tracker;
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

        if ($mode === 'submit') {
            $empName = trim(($employee->firstname ?? '').' '.($employee->lastname ?? '')) ?: 'An employee';
            $formattedDate = Carbon::parse($workDate)->format('M j, Y');
            $notif = app(NotificationService::class);

            // Notify department approvers (Supervisors) and HR/Admins
            $deptId = DepartmentHead::departmentOf($employee->id);
            $supervisorUserIds = [];
            if ($deptId) {
                $supervisorUserIds = DB::table('department_approvers')
                    ->join('employees', 'employees.id', '=', 'department_approvers.employee_id')
                    ->where('department_approvers.department_id', $deptId)
                    ->where('department_approvers.employee_id', '!=', $employee->id)
                    ->whereNotNull('employees.user_id')
                    ->pluck('employees.user_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
            }

            if ($supervisorUserIds !== []) {
                $notif->toUsers(
                    userIds: $supervisorUserIds,
                    category: 'request',
                    title: 'WFH Daily Activity Log submitted for verification',
                    message: "{$empName} submitted their WFH Daily Activity Log for {$formattedDate} ({$workFromHome->request_no}).",
                    level: 'info',
                    url: '/admin/wfh/documents',
                    subjectType: 'wfh',
                    subjectId: $workFromHome->id,
                );
            }

            $notif->toAdmins(
                category: 'request',
                title: 'WFH Daily Activity Log submitted',
                message: "{$empName} submitted their WFH Daily Activity Log for {$formattedDate} ({$workFromHome->request_no}).",
                url: '/admin/wfh/documents',
                exceptUserId: $request->user()?->id,
                subjectType: 'wfh',
                subjectId: $workFromHome->id,
            );
        }

        return response()->json([
            'success' => true,
            'message' => $mode === 'submit'
                ? 'WFH Daily Activity Log submitted for Supervisor and HR review.'
                : 'WFH Daily Activity Log draft saved.',
            'data' => $this->documents->freshDetail($workFromHome->id),
        ], $mode === 'submit' ? 201 : 200);
    }

    /**
     * Update Remarks / Output / Progress (with automatic timestamp & optional proof attachment)
     * for approved WFH Daily Activity Log task entries.
     */
    public function updateEntryProgress(Request $request, WorkFromHome $workFromHome): JsonResponse
    {
        $employee = $this->employee($request);
        if ((int) $workFromHome->employee_id !== (int) $employee->id) {
            abort(403, 'You are not authorized to update progress for this WFH Daily Activity Log.');
        }

        if ($workFromHome->status !== 'approved') {
            throw ValidationException::withMessages([
                'status' => 'Progress can only be updated on approved WFH requests.',
            ]);
        }

        if (is_string($request->input('entries'))) {
            $decoded = json_decode($request->input('entries'), true);
            $request->merge(['entries' => is_array($decoded) ? $decoded : []]);
        }

        $validated = $request->validate([
            'date_attendance' => ['required', 'date'],
            'entries' => ['required', 'array', 'min:1'],
            'entries.*.id' => ['required', 'integer'],
            'entries.*.remarks_output' => ['nullable', 'string', 'max:1000'],
            'proofs' => ['nullable', 'array'],
            'proofs.*' => ['file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:4096'],
        ]);

        $workDate = Carbon::parse($validated['date_attendance'])->toDateString();
        $directory = "wfh/{$workFromHome->employee_id}/{$workFromHome->id}/progress";
        $storedPaths = [];
        $replacedPaths = [];
        $updatedCount = 0;

        try {
            DB::transaction(function () use (
                $request,
                $workFromHome,
                $workDate,
                $validated,
                $directory,
                &$storedPaths,
                &$replacedPaths,
                &$updatedCount
            ): void {
                $tracker = WfhTracker::query()
                    ->where('work_from_home_id', $workFromHome->id)
                    ->whereDate('date_attendance', $workDate)
                    ->lockForUpdate()
                    ->first();

                if (! $tracker) {
                    throw ValidationException::withMessages([
                        'date_attendance' => 'No submitted WFH Daily Activity Log found for this date.',
                    ]);
                }

                $isApproved = $tracker->status === 'accepted';
                if (! $isApproved || $tracker->status === 'voided') {
                    throw ValidationException::withMessages([
                        'status' => 'Remarks / Output / Progress can only be entered after your Activity Log is fully approved by both Supervisor and HR.',
                    ]);
                }

                $orderedEntries = $tracker->entries()->get()->values();
                $existingEntries = $orderedEntries->keyBy('id');
                $proofFiles = $request->file('proofs', []);

                // Determine the single next incomplete task (strict sequential order)
                $nextPendingEntry = $orderedEntries->first(function (WfhActivityLogEntry $e): bool {
                    return trim((string) $e->task_description) !== ''
                        && (trim((string) ($e->remarks_output ?? '')) === '' || empty($e->progress_proof_path));
                });

                $pendingUpdates = [];
                foreach ($validated['entries'] as $row) {
                    $entryId = (int) $row['id'];
                    /** @var WfhActivityLogEntry|null $entry */
                    $entry = $existingEntries->get($entryId);
                    if (! $entry || trim((string) $entry->task_description) === '') {
                        continue;
                    }

                    $newRemarks = trim((string) ($row['remarks_output'] ?? ''));
                    $newRemarksOrNull = $newRemarks !== '' ? $newRemarks : null;
                    $remarksChanged = $newRemarksOrNull !== $entry->remarks_output;
                    $hasNewProof = isset($proofFiles[$entryId]) || isset($proofFiles[(string) $entryId]);

                    if (! $remarksChanged && ! $hasNewProof) {
                        continue;
                    }

                    $pendingUpdates[] = [
                        'entry' => $entry,
                        'remarks' => $newRemarksOrNull,
                        'hasNewProof' => $hasNewProof,
                        'file' => $hasNewProof ? ($proofFiles[$entryId] ?? $proofFiles[(string) $entryId]) : null,
                    ];
                }

                if (count($pendingUpdates) > 1) {
                    throw ValidationException::withMessages([
                        'entries' => 'Tasks must be submitted one at a time in order. Please submit only the current active task.',
                    ]);
                }

                foreach ($pendingUpdates as $item) {
                    /** @var WfhActivityLogEntry $entry */
                    $entry = $item['entry'];
                    $newRemarksOrNull = $item['remarks'];
                    $hasNewProof = $item['hasNewProof'];

                    if (! $nextPendingEntry) {
                        throw ValidationException::withMessages([
                            'entries' => 'All tasks for this WFH day have already been completed and submitted.',
                        ]);
                    }

                    if ((int) $entry->id !== (int) $nextPendingEntry->id) {
                        throw ValidationException::withMessages([
                            'entries' => 'Please complete and submit the current task ("'.$nextPendingEntry->task_description.'") first before moving to the next task.',
                        ]);
                    }

                    $hasAnyProof = $hasNewProof || ! empty($entry->progress_proof_path);
                    if ($newRemarksOrNull === null || ! $hasAnyProof) {
                        throw ValidationException::withMessages([
                            'entries' => 'Task ("'.$entry->task_description.'") requires both Progress / Output remarks and a Proof attachment.',
                        ]);
                    }

                    $updateData = [
                        'remarks_output' => $newRemarksOrNull,
                        'progress_updated_at' => now(),
                    ];

                    if ($hasNewProof && $item['file']) {
                        if ($entry->progress_proof_path) {
                            $replacedPaths[] = $entry->progress_proof_path;
                        }
                        $path = $item['file']->store($directory, 'public');
                        $storedPaths[] = $path;
                        $updateData['progress_proof_path'] = $path;
                    }

                    $entry->update($updateData);
                    $updatedCount++;
                }
            });
        } catch (Throwable $exception) {
            if ($storedPaths !== []) {
                Storage::disk('public')->delete($storedPaths);
            }
            throw $exception;
        }

        if ($replacedPaths !== []) {
            Storage::disk('public')->delete($replacedPaths);
        }

        if ($updatedCount > 0) {
            $empName = trim(($employee->firstname ?? '').' '.($employee->lastname ?? '')) ?: 'An employee';
            $formattedDate = Carbon::parse($workDate)->format('M j, Y');
            $notif = app(NotificationService::class);

            $deptId = DepartmentHead::departmentOf($employee->id);
            $supervisorUserIds = [];
            if ($deptId) {
                $supervisorUserIds = DB::table('department_approvers')
                    ->join('employees', 'employees.id', '=', 'department_approvers.employee_id')
                    ->where('department_approvers.department_id', $deptId)
                    ->where('department_approvers.employee_id', '!=', $employee->id)
                    ->whereNotNull('employees.user_id')
                    ->pluck('employees.user_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
            }

            if ($supervisorUserIds !== []) {
                $notif->toUsers(
                    userIds: $supervisorUserIds,
                    category: 'request',
                    title: 'WFH task progress updated',
                    message: "{$empName} updated progress on {$updatedCount} WFH task(s) for {$formattedDate} ({$workFromHome->request_no}).",
                    level: 'info',
                    url: '/admin/wfh/documents',
                    subjectType: 'wfh',
                    subjectId: $workFromHome->id,
                );
            }

            $notif->toAdmins(
                category: 'request',
                title: 'WFH task progress updated',
                message: "{$empName} updated progress on {$updatedCount} WFH task(s) for {$formattedDate} ({$workFromHome->request_no}).",
                url: '/admin/wfh/documents',
                exceptUserId: $request->user()?->id,
                subjectType: 'wfh',
                subjectId: $workFromHome->id,
            );
        }

        return response()->json([
            'success' => true,
            'message' => $updatedCount > 0
                ? "Saved progress and recorded timestamp for {$updatedCount} task(s)."
                : 'No progress changes to save.',
            'data' => $this->documents->freshDetail($workFromHome->id),
        ]);
    }

    /**
     * Generate dynamic 30-minute activity slots covering the employee's shift,
     * excluding the standard 12:00–13:00 lunch break when the shift spans noon.
     *
     * @return array<int, array<string, mixed>>
     */
    private function generateDynamicSlots(Carbon $scheduledIn, Carbon $scheduledOut): array
    {
        $slots = [];
        $cursor = $scheduledIn->copy();
        $spansLunch = $scheduledIn->format('H:i') < '12:00' && $scheduledOut->format('H:i') > '13:00';

        // Guard against runaway loops (max 32 slots = 16 hours)
        $safety = 0;
        while ($cursor->lt($scheduledOut) && $safety < 32) {
            $safety++;
            $next = $cursor->copy()->addMinutes(30);
            if ($next->gt($scheduledOut)) {
                $next = $scheduledOut->copy();
            }

            $startHi = $cursor->format('H:i');
            $endHi = $next->format('H:i');

            // Skip lunch break (12:00 - 13:00)
            if ($spansLunch && $startHi >= '12:00' && $startHi < '13:00') {
                $cursor = $next;
                continue;
            }

            $slots[] = [
                'start_time' => $startHi,
                'end_time' => $endHi,
                'label' => $cursor->format('g:i').' – '.$next->format('g:i'),
                'duration_minutes' => max(1, (int) $cursor->diffInMinutes($next)),
                'task_description' => '',
                'remarks_output' => '',
            ];

            $cursor = $next;
        }

        return $slots;
    }

    /**
     * Compute dynamic cutoff flags based on the employee's scheduled Time Out for the WFH date.
     *
     * @return array<string, mixed>
     */
    private function computeCutoffState(WorkFromHome $wfh, string $workDate, string $status): array
    {
        $tz = config('app.attendance_timezone', 'Asia/Manila');
        $now = Carbon::now($tz);
        $today = $now->toDateString();

        [, $scheduledIn, $scheduledOut] = $this->resolveShiftForDate($wfh, $workDate);
        $cutoffAt = Carbon::parse($scheduledOut->format('Y-m-d H:i:s'), $tz);
        // Handle overnight shifts where scheduledOut is next day
        $inLocal = Carbon::parse($scheduledIn->format('Y-m-d H:i:s'), $tz);
        if ($cutoffAt->lessThanOrEqualTo($inLocal)) {
            $cutoffAt->addDay();
        }

        $isFuture = $workDate > $today;
        $isPastCutoff = ! $isFuture && $now->gt($cutoffAt);
        $isReturned = $status === 'returned';
        $isLocked = in_array($status, ['submitted', 'accepted', 'voided'], true);
        $isVoided = $status === 'voided' || (! $isReturned && ! $isLocked && $isPastCutoff);
        $canEdit = ! $isLocked && (! $isPastCutoff || $isReturned);
        $canSubmit = $canEdit && (! $isFuture || $isReturned);

        return [
            'cutoff_time' => $cutoffAt->format('g:i A'),
            'cutoff_at' => $cutoffAt->toIso8601String(),
            'timezone' => $tz,
            'is_future' => $isFuture,
            'is_past_cutoff' => $isPastCutoff,
            'is_returned' => $isReturned,
            'is_locked' => $isLocked,
            'is_voided' => $isVoided,
            'can_edit' => $canEdit,
            'can_submit' => $canSubmit,
        ];
    }

    /**
     * Current local date for attendance (the app stores timestamps in UTC, but WFH days are local calendar days).
     */
    private function localToday(Request $request): string
    {
        if ($request->filled('date')) {
            return Carbon::parse($request->input('date'))->toDateString();
        }

        return Carbon::now(config('app.attendance_timezone', 'Asia/Manila'))->toDateString();
    }

    /**
     * Retrieve today's approved WFH status, time-in/time-out log, and proof-of-work tracker.
     */
    public function today(Request $request): JsonResponse
    {
        $employee = $this->employee($request);
        $targetDate = $this->localToday($request);

        return response()->json([
            'success' => true,
            'data' => $this->buildTodayPayload($employee, $targetDate),
        ]);
    }

    /**
     * Record WFH Time In for today (only allowed when the employee has an approved WFH request covering today).
     */
    public function timeIn(Request $request): JsonResponse
    {
        $employee = $this->employee($request);
        $employee->load([
            'latestEmployment.workSchedule.days',
            'employments.workSchedule.days',
        ]);

        $today = $this->localToday($request);

        $wfh = $this->findApprovedWfhForDate($employee, $today);

        if (! $wfh) {
            throw ValidationException::withMessages([
                'wfh' => 'Online Time In is only available when you have an approved Work From Home schedule for today.',
            ]);
        }

        $existingLog = TimeLog::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $today)
            ->first();

        if ($existingLog?->time_in) {
            throw ValidationException::withMessages([
                'time_in' => 'You have already timed in for today.',
            ]);
        }

        [$schedule, $scheduledIn, $scheduledOut] = $this->resolveShiftForDate($wfh, $today);
        $now = now();

        if ($existingLog) {
            $existingLog->update([
                'work_schedule_id' => $schedule?->id ?? $existingLog->work_schedule_id,
                'scheduled_time_in' => $scheduledIn,
                'scheduled_time_out' => $scheduledOut,
                'time_in' => $now,
                'source' => 'wfh',
                'status' => 'incomplete',
                'remarks' => "WFH Time In ({$wfh->request_no})",
            ]);
        } else {
            TimeLog::create([
                'employee_id' => $employee->id,
                'work_date' => $today,
                'work_schedule_id' => $schedule?->id,
                'scheduled_time_in' => $scheduledIn,
                'scheduled_time_out' => $scheduledOut,
                'time_in' => $now,
                'late_minutes' => 0,
                'raw_late_minutes' => 0,
                'grace_period_minutes' => (int) ($schedule?->grace_period ?? 0),
                'chargeable_late_minutes' => 0,
                'undertime_minutes' => 0,
                'worked_minutes' => 0,
                'overtime_minutes' => 0,
                'source' => 'wfh',
                'status' => 'incomplete',
                'remarks' => "WFH Time In ({$wfh->request_no})",
            ]);
        }

        WfhTracker::firstOrCreate(
            [
                'work_from_home_id' => $wfh->id,
                'date_attendance' => $today,
            ],
            [
                'employee_id' => $employee->id,
                'status' => 'draft',
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'WFH Time In recorded successfully.',
            'data' => $this->buildTodayPayload($employee, $today),
        ]);
    }

    /**
     * Record WFH Time Out for today and attach live/uploaded Proof of Work images.
     */
    public function timeOut(Request $request): JsonResponse
    {
        $employee = $this->employee($request);
        $employee->load([
            'latestEmployment.workSchedule.days',
            'employments.workSchedule.days',
        ]);

        $today = $this->localToday($request);

        $wfh = $this->findApprovedWfhForDate($employee, $today);

        if (! $wfh) {
            throw ValidationException::withMessages([
                'wfh' => 'Online Time Out is only available when you have an approved Work From Home schedule for today.',
            ]);
        }

        $timeLog = TimeLog::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $today)
            ->first();

        if (! $timeLog?->time_in) {
            throw ValidationException::withMessages([
                'time_in' => 'Please Time In first before timing out.',
            ]);
        }

        $request->validate([
            'images' => ['required', 'array', 'min:1', 'max:10'],
            'images.*' => ['file', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'document' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:4096'],
        ]);

        // Attach the proof-of-work images to the WFH tracker for today
        $request->merge(['date_attendance' => $today]);
        $this->documents->attach($request, $wfh);

        $now = $timeLog->time_out ?? now();
        if ($now->lessThan($timeLog->time_in)) {
            $now = $timeLog->time_in->copy()->addMinute();
        }

        [$schedule, $scheduledIn, $scheduledOut] = $this->resolveShiftForDate($wfh, $today);
        $rawMinutes = max(1, (int) $timeLog->time_in->diffInMinutes($now));
        $workedMinutes = $rawMinutes >= 480 ? $rawMinutes - 60 : $rawMinutes;

        $timeLog->update([
            'work_schedule_id' => $schedule?->id ?? $timeLog->work_schedule_id,
            'scheduled_time_in' => $timeLog->scheduled_time_in ?? $scheduledIn,
            'scheduled_time_out' => $timeLog->scheduled_time_out ?? $scheduledOut,
            'time_out' => $now,
            'worked_minutes' => $workedMinutes,
            'source' => 'wfh',
            'remarks' => "WFH Time Out · Proof of Work Submitted ({$wfh->request_no})",
        ]);

        return response()->json([
            'success' => true,
            'message' => 'WFH Time Out recorded and Proof of Work submitted for Admin verification.',
            'data' => $this->buildTodayPayload($employee, $today),
        ]);
    }

    private function findApprovedWfhForDate(Employee $employee, string $date): ?WorkFromHome
    {
        $candidates = WorkFromHome::query()
            ->where('employee_id', $employee->id)
            ->where('status', 'approved')
            ->whereDate('start_date', '<=', $date)
            ->whereDate('end_date', '>=', $date)
            ->with([
                'approvedBy:id,name',
                'trackers' => fn ($q) => $q->orderBy('date_attendance'),
                'trackers.images',
                'trackers.entries',
                'trackers.approvedBy:id,name',
                'trackers.supervisorApprovedBy:id,name',
                'trackers.entriesEditedBy:id,name',
            ])
            ->latest('id')
            ->get();

        foreach ($candidates as $wfh) {
            $wfh->setRelation('employee', $employee);
            if (in_array($date, $this->schedule->workingDates($wfh), true)) {
                return $wfh;
            }
        }

        return null;
    }

    /**
     * @return array{0: mixed, 1: Carbon, 2: Carbon}
     */
    private function resolveShiftForDate(WorkFromHome $wfh, string $workDate): array
    {
        $schedule = $this->schedule->getWorkSchedule($wfh);
        $dayPrefix = strtolower(substr(Carbon::parse($workDate)->format('l'), 0, 3));

        $scheduleDay = $schedule?->days
            ?->first(fn ($d) => strtolower(substr(trim((string) $d->day_of_week), 0, 3)) === $dayPrefix);

        $rawIn = $scheduleDay?->time_in ?: ($schedule?->time_in ?: '08:00:00');
        $rawOut = $scheduleDay?->time_out ?: ($schedule?->time_out ?: '17:00:00');

        $timeInStr = $rawIn instanceof Carbon ? $rawIn->format('H:i') : Carbon::parse((string) $rawIn)->format('H:i');
        $timeOutStr = $rawOut instanceof Carbon ? $rawOut->format('H:i') : Carbon::parse((string) $rawOut)->format('H:i');

        $scheduledIn = Carbon::parse("{$workDate} {$timeInStr}:00");
        $scheduledOut = Carbon::parse("{$workDate} {$timeOutStr}:00");

        if ($scheduledOut->lessThanOrEqualTo($scheduledIn)) {
            $scheduledOut->addDay();
        }

        return [$schedule, $scheduledIn, $scheduledOut];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildTodayPayload(Employee $employee, string $date): array
    {
        $employee->loadMissing([
            'latestEmployment.workSchedule.days',
            'employments.workSchedule.days',
        ]);

        $wfh = $this->findApprovedWfhForDate($employee, $date);
        $timeLog = TimeLog::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $date)
            ->first();

        $trackerData = null;
        $wfhData = null;

        if ($wfh) {
            $breakdown = $this->schedule->scheduleBreakdown($wfh);
            $daySchedule = collect($breakdown['breakdown'])
                ->first(fn (array $b): bool => $b['date'] === $date);

            $days = collect($this->documents->formatDays($wfh));
            $trackerData = $days->first(fn (array $d): bool => $d['date'] === $date);

            $wfhData = [
                'id' => $wfh->id,
                'request_no' => $wfh->request_no,
                'start_date' => $wfh->start_date?->toDateString(),
                'end_date' => $wfh->end_date?->toDateString(),
                'number_of_days' => $wfh->number_of_days,
                'supervisor_name' => $wfh->supervisor_name,
                'reason' => $wfh->reason,
                'schedule_name' => $breakdown['schedule_name'],
                'schedule_code' => $breakdown['schedule_code'],
                'schedule_time' => $daySchedule['schedule_time'] ?? null,
            ];
        }

        $upcoming = null;
        if (! $wfh) {
            $next = WorkFromHome::query()
                ->where('employee_id', $employee->id)
                ->where('status', 'approved')
                ->whereDate('end_date', '>', $date)
                ->orderBy('start_date')
                ->get()
                ->first(function (WorkFromHome $candidate) use ($employee, $date): bool {
                    $candidate->setRelation('employee', $employee);
                    return collect($this->schedule->workingDates($candidate))->contains(fn ($d) => $d > $date);
                });

            if ($next) {
                $nextDate = collect($this->schedule->workingDates($next))->first(fn ($d) => $d > $date);
                $upcoming = [
                    'id' => $next->id,
                    'request_no' => $next->request_no,
                    'start_date' => $next->start_date?->toDateString(),
                    'end_date' => $next->end_date?->toDateString(),
                    'next_working_date' => $nextDate,
                ];
            }
        }

        return [
            'has_approved_wfh' => $wfh !== null,
            'date' => $date,
            'wfh' => $wfhData,
            'upcoming_wfh' => $upcoming,
            'time_log' => $timeLog ? [
                'id' => $timeLog->id,
                'work_date' => $timeLog->work_date?->toDateString(),
                'time_in' => $timeLog->time_in?->toIso8601String(),
                'time_out' => $timeLog->time_out?->toIso8601String(),
                'scheduled_time_in' => $timeLog->scheduled_time_in?->toIso8601String(),
                'scheduled_time_out' => $timeLog->scheduled_time_out?->toIso8601String(),
                'worked_minutes' => (int) $timeLog->worked_minutes,
                'hours_worked' => $timeLog->worked_minutes > 0 ? round($timeLog->worked_minutes / 60, 1) : 0,
                'status' => $timeLog->status,
                'source' => $timeLog->source,
                'remarks' => $timeLog->remarks,
            ] : null,
            'tracker' => $trackerData,
            'cutoff' => $wfh ? $this->computeCutoffState($wfh, $date, $trackerData['status'] ?? 'not_submitted') : null,
        ];
    }

    /**
     * Retrieve the current employee's assigned work schedule and rest days.
     */
    public function schedule(Request $request): JsonResponse
    {
        $employee = $this->employee($request);
        $employee->load([
            'latestEmployment.workSchedule.days',
            'employments.workSchedule.days',
        ]);

        $draft = new WorkFromHome();
        $draft->setRelation('employee', $employee);

        $workSchedule = $this->schedule->getWorkSchedule($draft);
        $workingDays = $this->schedule->workingDayNames($draft);
        $allWeekdays = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
        $restDays = $workingDays === [] ? [] : array_values(array_diff($allWeekdays, $workingDays));

        return response()->json([
            'success' => true,
            'data' => [
                'schedule_id' => $workSchedule?->id,
                'schedule_name' => $workSchedule?->schedule_name ?? $workSchedule?->schedule_code ?? 'Standard Schedule',
                'schedule_code' => $workSchedule?->schedule_code,
                'working_days' => $workingDays,
                'rest_days' => $restDays,
            ],
        ]);
    }

    public function preview(Request $request): JsonResponse
    {
        $request->merge(['employee_id' => $this->employee($request)->id]);
        return $this->requests->preview($request);
    }

    public function store(Request $request): JsonResponse
    {
        $request->merge(['employee_id' => $this->employee($request)->id, 'request_date' => now()->toDateString()]);
        return $this->requests->store($request);
    }
}
