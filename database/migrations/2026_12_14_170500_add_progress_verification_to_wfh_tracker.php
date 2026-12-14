<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wfh_tracker', function (Blueprint $table) {
            if (! Schema::hasColumn('wfh_tracker', 'progress_verified_by')) {
                $table->foreignId('progress_verified_by')
                    ->nullable()
                    ->after('entries_edited_at')
                    ->constrained('users')
                    ->nullOnDelete();
            }
            if (! Schema::hasColumn('wfh_tracker', 'progress_verified_at')) {
                $table->timestamp('progress_verified_at')->nullable()->after('progress_verified_by');
            }
        });
    }

    public function down(): void
    {
        Schema::table('wfh_tracker', function (Blueprint $table) {
            if (Schema::hasColumn('wfh_tracker', 'progress_verified_at')) {
                $table->dropColumn('progress_verified_at');
            }
            if (Schema::hasColumn('wfh_tracker', 'progress_verified_by')) {
                $table->dropConstrainedForeignId('progress_verified_by');
            }
        });
    }
};
