<?php

namespace App\Console\Commands;

use App\Models\TimeLog;
use App\Models\WfhActivityLogEntry;
use App\Models\WfhTracker;
use App\Models\WorkFromHome;
use App\Services\WfhScheduleService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class VoidMissedWfhActivityLogs extends Command
{
    protected $signature = 'wfh:void-missed-logs {--date= : Optional YYYY-MM-DD date to check (defaults to all due dates up to today in Asia/Manila)}';

    protected $description = 'Automatically void/decline WFH Daily Activity Logs past each employee\'s scheduled Time Out when unsubmitted or missing required Progress & Proof attachments (preserving returned logs).';

    public function handle(WfhScheduleService $schedule): int
    {
        $tz = config('app.attendance_timezone', 'Asia/Manila');
        $now = Carbon::now($tz);
        $today = $now->toDateString();
        $targetDate = $this->option('date') ? Carbon::parse((string) $this->option('date'), $tz)->toDateString() : null;

        $requests = WorkFromHome::query()
            ->where('status', 'approved')
            ->whereDate('start_date', '<=', $targetDate ?? $today)
            ->with([
                'employee.latestEmployment.workSchedule.days',
                'employee.employments.workSchedule.days',
                'trackers.entries',
            ])
            ->get();

        $voidedCount = 0;

        foreach ($requests as $wfh) {
            $workingDates = $schedule->workingDates($wfh);
            $trackersByDate = $wfh->trackers->keyBy(
                fn (WfhTracker $t): string => $t->date_attendance->toDateString()
            );

            foreach ($workingDates as $date) {
                if ($targetDate !== null && $date !== $targetDate) {
                    continue;
                }

                // Never void future dates
                if ($date > $today) {
                    continue;
                }

                // Dynamic cutoff based on the employee's assigned shift Time Out for this date
                $cutoff = $this->resolveShiftTimeOut($schedule, $wfh, $date, $tz);
                if ($now->lte($cutoff)) {
                    continue;
                }

                /** @var WfhTracker|null $tracker */
                $tracker = $trackersByDate->get($date);
                $cutoffLabel = $cutoff->format('g:i A');

                // Edge case: NEVER void returned, submitted (awaiting approval), or already-voided logs
                if ($tracker && in_array($tracker->status, ['submitted', 'returned', 'voided'], true)) {
                    continue;
                }

                // If approved/accepted, auto-decline ONLY if any logged task is missing Progress or Proof attachment
                if ($tracker && $tracker->status === 'accepted') {
                    $loggedEntries = $tracker->entries->filter(
                        fn (WfhActivityLogEntry $e): bool => trim((string) $e->task_description) !== ''
                    );
                    $missingProofOrProgress = $loggedEntries->contains(
                        fn (WfhActivityLogEntry $e): bool => trim((string) ($e->remarks_output ?? '')) === ''
                            || empty($e->progress_proof_path)
                    );

                    if (! $missingProofOrProgress) {
                        continue;
                    }

                    $reason = "Automatically declined: Missing required Progress & Proof attachment(s) before your scheduled Time Out ({$cutoffLabel}).";
                    $tracker->update([
                        'status' => 'voided',
                        'remarks' => $reason,
                    ]);

                    // Remove WFH attendance record so incomplete/unproven WFH is not credited to payroll
                    TimeLog::query()
                        ->where('employee_id', $wfh->employee_id)
                        ->whereDate('work_date', $date)
                        ->where('source', 'wfh')
                        ->delete();

                    $voidedCount++;
                    continue;
                }

                $reason = "Automatically voided: WFH Daily Activity Log was not submitted before your scheduled Time Out ({$cutoffLabel}).";

                if ($tracker) {
                    $tracker->update([
                        'status' => 'voided',
                        'remarks' => $tracker->remarks ?: $reason,
                    ]);
                } else {
                    WfhTracker::create([
                        'employee_id' => $wfh->employee_id,
                        'work_from_home_id' => $wfh->id,
                        'date_attendance' => $date,
                        'status' => 'voided',
                        'remarks' => $reason,
                    ]);
                }

                $voidedCount++;
            }
        }

        $this->info("Voided/declined {$voidedCount} WFH Daily Activity Log(s) past scheduled Time Out.");

        return self::SUCCESS;
    }

    private function resolveShiftTimeOut(WfhScheduleService $scheduleService, WorkFromHome $wfh, string $workDate, string $tz): Carbon
    {
        $workSchedule = $scheduleService->getWorkSchedule($wfh);
        $dayPrefix = strtolower(substr(Carbon::parse($workDate, $tz)->format('l'), 0, 3));

        $scheduleDay = $workSchedule?->days
            ?->first(fn ($d) => strtolower(substr(trim((string) $d->day_of_week), 0, 3)) === $dayPrefix);

        $timeInStr = $scheduleDay?->time_in ?: ($workSchedule?->time_in ?: '08:00:00');
        $timeOutStr = $scheduleDay?->time_out ?: ($workSchedule?->time_out ?: '17:00:00');

        $scheduledIn = Carbon::parse("{$workDate} {$timeInStr}", $tz);
        $scheduledOut = Carbon::parse("{$workDate} {$timeOutStr}", $tz);

        if ($scheduledOut->lessThanOrEqualTo($scheduledIn)) {
            $scheduledOut->addDay();
        }

        return $scheduledOut;
    }
}
