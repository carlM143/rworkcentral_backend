<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_loans', function (Blueprint $table) {
            // How many months the loan is deducted (payment term). Nullable for loans created before this field.
            $table->unsignedSmallInteger('term_months')->nullable()->after('deduction_amount');
        });
    }

    public function down(): void
    {
        Schema::table('employee_loans', function (Blueprint $table) {
            $table->dropColumn('term_months');
        });
    }
};
