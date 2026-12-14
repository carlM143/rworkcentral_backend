<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wfh_tracker', function (Blueprint $table) {
            if (! Schema::hasColumn('wfh_tracker', 'end_of_day_summary')) {
                $table->text('end_of_day_summary')->nullable()->after('remarks');
            }
            if (! Schema::hasColumn('wfh_tracker', 'employee_certified')) {
                $table->boolean('employee_certified')->default(false)->after('end_of_day_summary');
            }
            if (! Schema::hasColumn('wfh_tracker', 'certified_at')) {
                $table->timestamp('certified_at')->nullable()->after('employee_certified');
            }
            if (! Schema::hasColumn('wfh_tracker', 'supervisor_status')) {
                $table->string('supervisor_status', 32)->default('pending')->after('status');
            }
            if (! Schema::hasColumn('wfh_tracker', 'supervisor_approved_by')) {
                $table->foreignId('supervisor_approved_by')->nullable()->after('supervisor_status')
                    ->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('wfh_tracker', 'supervisor_reviewed_at')) {
                $table->timestamp('supervisor_reviewed_at')->nullable()->after('supervisor_approved_by');
            }
            if (! Schema::hasColumn('wfh_tracker', 'supervisor_remarks')) {
                $table->text('supervisor_remarks')->nullable()->after('supervisor_reviewed_at');
            }
            if (! Schema::hasColumn('wfh_tracker', 'total_worked_minutes')) {
                $table->unsignedInteger('total_worked_minutes')->default(0)->after('supervisor_remarks');
            }
        });

        if (! Schema::hasTable('wfh_activity_log_entries')) {
            Schema::create('wfh_activity_log_entries', function (Blueprint $table) {
                $table->id();
                $table->foreignId('wfh_tracker_id')
                    ->constrained('wfh_tracker')
                    ->cascadeOnDelete();
                $table->string('start_time', 10);
                $table->string('end_time', 10);
                $table->text('task_description');
                $table->text('remarks_output')->nullable();
                $table->unsignedInteger('duration_minutes')->default(30);
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();

                $table->index(['wfh_tracker_id', 'sort_order']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('wfh_activity_log_entries');

        Schema::table('wfh_tracker', function (Blueprint $table) {
            if (Schema::hasColumn('wfh_tracker', 'supervisor_approved_by')) {
                $table->dropConstrainedForeignId('supervisor_approved_by');
            }
            $columns = [
                'end_of_day_summary',
                'employee_certified',
                'certified_at',
                'supervisor_status',
                'supervisor_reviewed_at',
                'supervisor_remarks',
                'total_worked_minutes',
            ];
            $existing = array_filter($columns, fn ($c) => Schema::hasColumn('wfh_tracker', $c));
            if ($existing) {
                $table->dropColumn($existing);
            }
        });
    }
};
