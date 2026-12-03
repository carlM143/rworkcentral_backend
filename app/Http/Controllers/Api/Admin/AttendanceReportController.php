<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\AttendanceReportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AttendanceReportController extends Controller
{
    /**
     * Perfect attendance for a month: GET reports/attendance/perfect?month=2026-11&company_id=&location_id=
     * The current month is checked up to yesterday (today's shift may not be over yet).
     */
    public function perfect(Request $request, AttendanceReportService $report)
    {
        $data = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
            'company_id' => ['required', 'integer', 'exists:companies,id'],
            'location_id' => ['nullable', 'integer', 'exists:locations,id'],
        ]);

        $start = CarbonImmutable::createFromFormat('!Y-m', $data['month'])->startOfMonth();
        $end = $start->endOfMonth()->startOfDay()->min(now()->subDay()->startOfDay());
        if ($start->isAfter(now())) {
            throw ValidationException::withMessages(['month' => 'Choose this month or an earlier month.']);
        }
        if ($end->lt($start)) {
            throw ValidationException::withMessages(['month' => 'This month has no completed days yet. Try again tomorrow.']);
        }

        return response()->json([
            ...$report->perfectAttendance([...$data, 'start' => $start->toDateString(), 'end' => $end->toDateString()]),
            'month' => $data['month'],
            'monthComplete' => $end->isSameDay($start->endOfMonth()),
        ]);
    }
}
