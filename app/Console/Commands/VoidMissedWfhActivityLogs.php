<?php

namespace App\Console\Commands;

use App\Models\WfhTracker;
use App\Models\WorkFromHome;
use App\Services\WfhScheduleService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class VoidMissedWfhActivityLogs extends Command
{
    protected $signature = 'wfh:void-missed-logs {--date= : Optional YYYY-MM-DD date to check (defaults to all due dates up to today in Asia/Manila)}';

    protected $description = 'Automatically mark unsubmitted or draft WFH Daily Activity Logs past each employee\'s scheduled Time Out as voided (preserving returned logs).';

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
                'trackers',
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

                // Edge case: NEVER void returned, submitted, accepted, or already-voided logs
                if ($tracker && in_array($tracker->status, ['submitted', 'accepted', 'returned', 'voided'], true)) {
                    continue;
                }

                $cutoffLabel = $cutoff->format('g:i A');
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

        $this->info("Voided {$voidedCount} missed WFH Daily Activity Log(s) past scheduled Time Out.");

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
