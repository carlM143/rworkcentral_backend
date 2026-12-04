<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approval_workflows', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->unsignedBigInteger('department_id');
            $table->string('request_type', 30);
            $table->boolean('requires_approval')->default(true);
            $table->boolean('hr_final')->default(true);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->unique(['department_id', 'request_type']);
        });

        Schema::create('approval_workflow_levels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('approval_workflow_id')->constrained('approval_workflows')->cascadeOnDelete();
            $table->unsignedTinyInteger('level');
            $table->unsignedBigInteger('department_id');
            $table->json('position_ids');
            $table->string('rule', 3)->default('any'); // any | all
            $table->timestamps();

            $table->unique(['approval_workflow_id', 'level']);
        });

        if (Schema::hasTable('department_request_approvals')) {
            Schema::table('department_request_approvals', function (Blueprint $table) {
                if (! Schema::hasColumn('department_request_approvals', 'level')) {
                    $table->unsignedTinyInteger('level')->default(1)->after('department_id');
                }
                if (! Schema::hasColumn('department_request_approvals', 'rule')) {
                    $table->string('rule', 3)->default('all')->after('level');
                }
            });

            // New statuses "waiting" (later level) and "skipped" (another approver
            // of an "any one" level approved first): make sure status is a string.
            // MySQL only: SQLite (tests) has no MODIFY and does not enforce column types anyway
            if (DB::getDriverName() === 'mysql') {
                DB::statement("ALTER TABLE department_request_approvals MODIFY status VARCHAR(20) NOT NULL DEFAULT 'pending'");
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('department_request_approvals')) {
            Schema::table('department_request_approvals', function (Blueprint $table) {
                foreach (['rule', 'level'] as $column) {
                    if (Schema::hasColumn('department_request_approvals', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        Schema::dropIfExists('approval_workflow_levels');
        Schema::dropIfExists('approval_workflows');
    }
};
