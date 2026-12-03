<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Saved 13th month pay calculations (Payroll › 13th Month Pay › Save).
 * One per company + year + payroll group (null = all groups); saving again replaces it.
 * Reports › 13th Month Pay shows these snapshots instead of calculating.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('thirteenth_month_calculations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('payroll_group_id')->nullable()->constrained('payroll_groups')->nullOnDelete();
            $table->unsignedSmallInteger('year');

            $table->unsignedInteger('employees')->default(0);
            $table->decimal('basic_pay', 14, 2)->default(0);
            $table->decimal('deductions', 14, 2)->default(0);
            $table->decimal('earned_basic', 14, 2)->default(0);
            $table->decimal('thirteenth_month', 14, 2)->default(0);
            $table->decimal('taxable_excess', 14, 2)->default(0);

            // Payroll the snapshot is based on (finalized only)
            $table->date('covered_until')->nullable();
            $table->boolean('year_complete')->default(false);
            $table->json('coverage')->nullable();

            $table->foreignId('saved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('saved_by_name')->nullable();
            $table->timestamp('saved_at')->nullable();
            $table->timestamps();

            $table->index(['year', 'company_id']);
        });

        Schema::create('thirteenth_month_calculation_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('thirteenth_month_calculation_id')->constrained('thirteenth_month_calculations', indexName: 'tm_items_calculation_fk')->cascadeOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained('employees')->nullOnDelete();

            // Copied at saving time, so the report does not change when the employee record does
            $table->string('emp_id')->nullable();
            $table->string('employee');
            $table->boolean('active')->default(true);
            $table->unsignedBigInteger('department_id')->nullable();
            $table->string('department')->nullable();
            $table->string('position')->nullable();

            $table->unsignedInteger('payrolls')->default(0);
            $table->unsignedTinyInteger('months')->default(0);
            $table->date('last_cutoff')->nullable();
            $table->decimal('basic_pay', 12, 2)->default(0);
            $table->decimal('deductions', 12, 2)->default(0);
            $table->decimal('earned_basic', 12, 2)->default(0);
            $table->decimal('thirteenth_month', 12, 2)->default(0);
            $table->decimal('taxable_excess', 12, 2)->default(0);
            $table->json('breakdown')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('thirteenth_month_calculation_items');
        Schema::dropIfExists('thirteenth_month_calculations');
    }
};
