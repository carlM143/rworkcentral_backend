<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** table => list of column sets */
    private array $indexes = [
        // Employees and employment (joined by almost every page)
        'employees' => [['status'], ['user_id'], ['department_id']],
        'employments' => [['employee_id', 'id'], ['department_id'], ['position_id'], ['location_id']],
        'positions' => [['department_id']],
        'departments' => [['company_id']],

        // Requests (Approval Center, employee portal, dashboard)
        'leave_requests' => [['employee_id', 'status'], ['status', 'dept_head_status'], ['created_at']],
        'leave_request_dates' => [['leave_request_id'], ['leave_date']],
        'overtime_requests' => [['employee_id', 'status'], ['status', 'dept_head_status'], ['ot_date']],
        'undertime_requests' => [['employee_id', 'status'], ['status', 'dept_head_status'], ['undertime_date']],
        'oba_requests' => [['employee_id', 'status']],
        'work_from_home' => [['employee_id', 'status'], ['status', 'dept_head_status']],
        'time_log_correction_requests' => [['employee_id', 'status']],
        'late_adjustments' => [['employee_id', 'status']],
        'rest_day_switch_requests' => [['employee_id', 'status']],
        'department_request_approvals' => [['request_type', 'request_id'], ['user_id', 'status']],
        'department_approvers' => [['department_id']],

        // Timekeeping
        'time_logs' => [['employee_id', 'work_date'], ['work_date']],

        // Payroll
        'payrolls' => [['payroll_period_id', 'employee_id'], ['employee_id']],
        'payroll_contributions' => [['payroll_id']],
        'employee_loans' => [['employee_id', 'status']],
        'employee_allowance' => [['employee_id']],
        'salary_adjustments' => [['employee_id', 'status']],

        // Leave credits
        'leave_credit_transactions' => [['employee_id', 'leave_policy_id']],

        // Notifications (bell icon, loaded on every page)
        'notifications' => [['notifiable_id', 'read_at']],
        'app_notifications' => [['user_id', 'read_at']],
    ];

    public function up(): void
    {
        foreach ($this->indexes as $table => $sets) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach ($sets as $columns) {
                if (! Schema::hasColumns($table, $columns) || $this->hasIndexStartingWith($table, $columns)) {
                    continue;
                }

                Schema::table($table, function (Blueprint $t) use ($table, $columns) {
                    $t->index($columns, $this->name($table, $columns));
                });
            }
        }
    }

    public function down(): void
    {
        foreach ($this->indexes as $table => $sets) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach ($sets as $columns) {
                $name = $this->name($table, $columns);
                $exists = DB::table('information_schema.statistics')
                    ->where('table_schema', DB::getDatabaseName())
                    ->where('table_name', $table)
                    ->where('index_name', $name)
                    ->exists();

                if ($exists) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropIndex($name));
                }
            }
        }
    }

    /** An existing index (or primary/foreign key) whose first columns are these. */
    private function hasIndexStartingWith(string $table, array $columns): bool
    {
        $rows = DB::table('information_schema.statistics')
            ->where('table_schema', DB::getDatabaseName())
            ->where('table_name', $table)
            // Aliases: MySQL 8 returns information_schema column names in upper case
            ->selectRaw('index_name AS idx, seq_in_index AS seq, column_name AS col')
            ->get();

        return $rows->groupBy('idx')
            ->map(fn ($cols) => $cols->sortBy('seq')->pluck('col')->map(fn ($c) => strtolower($c))->values()->all())
            ->contains(fn ($indexColumns) => array_slice($indexColumns, 0, count($columns)) === array_map('strtolower', $columns));
    }

    private function name(string $table, array $columns): string
    {
        return substr('perf_'.$table.'_'.implode('_', $columns), 0, 60);
    }
};
