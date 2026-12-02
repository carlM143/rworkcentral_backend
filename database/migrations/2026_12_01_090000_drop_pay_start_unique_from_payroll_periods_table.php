<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payroll periods may share the same start date, so HR can create another period
 * for employees skipped in the first one (e.g. missing bank details).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_periods', function (Blueprint $table) {
            $table->dropUnique('payroll_period_company_pay_start_unique');

            // Keep lookups by company + start date fast
            $table->index(['company_id', 'pay_period_start'], 'payroll_period_company_pay_start_idx');
        });
    }

    public function down(): void
    {
        Schema::table('payroll_periods', function (Blueprint $table) {
            $table->dropIndex('payroll_period_company_pay_start_idx');
            $table->unique(['company_id', 'pay_period_start'], 'payroll_period_company_pay_start_unique');
        });
    }
};
