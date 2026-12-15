<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Trip tickets follow Settings › Approval Workflow (request type "trip_ticket"),
 * like Overtime, Undertime, OBA and WFH.
 *
 * approval_status: pending_department → pending_hr → approved, or rejected.
 * Tickets that already exist are treated as approved (they were approved by hand).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trip_tickets', function (Blueprint $table) {
            $table->string('approval_status', 20)->default('approved')->after('status');
            $table->boolean('hr_final_required')->default(true)->after('approval_status');
            $table->foreignId('approval_acted_by')->nullable()->after('hr_final_required')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('approval_acted_at')->nullable()->after('approval_acted_by');
            $table->text('approval_remarks')->nullable()->after('approval_acted_at');

            $table->index('approval_status');
        });

        // "trip_ticket" must fit the request_type columns of the approval tables.
        // When they were made as ENUM, change them to VARCHAR (MySQL only).
        if (DB::getDriverName() === 'mysql') {
            foreach (['approval_workflows', 'department_request_approvals'] as $tableName) {
                if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'request_type')) {
                    continue;
                }

                $column = DB::selectOne(
                    'SELECT DATA_TYPE AS data_type FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                    [$tableName, 'request_type'],
                );

                if ($column && strtolower((string) $column->data_type) === 'enum') {
                    DB::statement("ALTER TABLE `{$tableName}` MODIFY `request_type` VARCHAR(40) NOT NULL");
                }
            }
        }
    }

    public function down(): void
    {
        Schema::table('trip_tickets', function (Blueprint $table) {
            $table->dropIndex(['approval_status']);
            $table->dropConstrainedForeignId('approval_acted_by');
            $table->dropColumn(['approval_status', 'hr_final_required', 'approval_acted_at', 'approval_remarks']);
        });
    }
};
