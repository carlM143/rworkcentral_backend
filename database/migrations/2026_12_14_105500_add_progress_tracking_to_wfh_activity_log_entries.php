<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wfh_activity_log_entries', function (Blueprint $table) {
            if (! Schema::hasColumn('wfh_activity_log_entries', 'progress_updated_at')) {
                $table->timestamp('progress_updated_at')->nullable()->after('remarks_output');
            }
            if (! Schema::hasColumn('wfh_activity_log_entries', 'progress_proof_path')) {
                $table->string('progress_proof_path')->nullable()->after('progress_updated_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('wfh_activity_log_entries', function (Blueprint $table) {
            if (Schema::hasColumn('wfh_activity_log_entries', 'progress_proof_path')) {
                $table->dropColumn('progress_proof_path');
            }
            if (Schema::hasColumn('wfh_activity_log_entries', 'progress_updated_at')) {
                $table->dropColumn('progress_updated_at');
            }
        });
    }
};
