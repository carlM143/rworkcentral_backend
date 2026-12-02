<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_periods', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->constrained('users')
                ->restrictOnDelete();

            $table->foreignId('company_id')
                ->constrained('companies')
                ->restrictOnDelete();

            $table->unsignedTinyInteger('cutoff_number');

            $table->string('period_name');

            // Salary period being paid, e.g. Oct 16–31
            $table->date('pay_period_start');
            $table->date('pay_period_end');

            // Attendance days counted, e.g. Oct 8–22
            $table->date('cutoff_start');
            $table->date('cutoff_end');

            $table->date('payment_date');

            $table->enum('status', [
                'draft',
                'open',
                'processing',
                'closed',
                'cancelled',
            ])->default('draft');

            // Accountability: the latest open / generate / finalize step
            // (user_id already records who created the period)
            $table->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('opened_at')->nullable();
            $table->foreignId('generated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('generated_at')->nullable();
            $table->foreignId('finalized_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('finalized_at')->nullable();

            $table->timestamps();

            $table->index([
                'company_id',
                'cutoff_number',
            ], 'payroll_period_company_cutoff_idx');

            // Not unique: HR can create another period with the same start date
            // for employees skipped in the first one (e.g. missing bank details)
            $table->index([
                'company_id',
                'pay_period_start',
            ], 'payroll_period_company_pay_start_idx');
        });

        // Every payroll step, in order (append-only history)
        Schema::create('payroll_period_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_period_id')->constrained('payroll_periods')->cascadeOnDelete();
            // created, edited, opened, back_to_draft, reopened, generated, regenerated,
            // individual_generated, individual_deleted, finalized
            $table->string('action', 40);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            // Name at the time, so the history still reads correctly if the user is deleted
            $table->string('user_name')->nullable();
            $table->json('details')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['payroll_period_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_period_activities');
        Schema::dropIfExists('payroll_periods');
    }
};