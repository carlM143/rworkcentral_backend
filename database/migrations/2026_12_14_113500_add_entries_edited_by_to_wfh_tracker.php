<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wfh_tracker', function (Blueprint $table) {
            if (! Schema::hasColumn('wfh_tracker', 'entries_edited_by')) {
                $table->foreignId('entries_edited_by')
                    ->nullable()
                    ->after('total_worked_minutes')
                    ->constrained('users')
                    ->nullOnDelete();
            }
            if (! Schema::hasColumn('wfh_tracker', 'entries_edited_at')) {
                $table->timestamp('entries_edited_at')->nullable()->after('entries_edited_by');
            }
        });
    }

    public function down(): void
    {
        Schema::table('wfh_tracker', function (Blueprint $table) {
            if (Schema::hasColumn('wfh_tracker', 'entries_edited_at')) {
                $table->dropColumn('entries_edited_at');
            }
            if (Schema::hasColumn('wfh_tracker', 'entries_edited_by')) {
                $table->dropConstrainedForeignId('entries_edited_by');
            }
        });
    }
};
