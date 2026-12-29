<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Biometric ID: the employee's user ID enrolled in the biometric device.
 * The attendance import matches CSV rows to employees by this ID first (then by emp_id).
 * Safe to run on a database that already has the column (added to the create migration later).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('employees', 'biometric_no')) {
            return;
        }

        Schema::table('employees', function (Blueprint $table) {
            $table->string('biometric_no', 50)->nullable()->unique()->after('emp_id');
        });
    }

    public function down(): void
    {
        // Left in place on purpose: the create migration also defines it.
    }
};
