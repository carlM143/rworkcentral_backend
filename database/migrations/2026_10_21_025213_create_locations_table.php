<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Locations are independent (Admin › Locations); companies are linked to them in company_location.
        Schema::create('locations', function (Blueprint $table) {
            $table->id();

            $table->string('location_name');
            $table->string('city');
            $table->string('province')->nullable();

            $table->boolean('status')->default(true);

            $table->timestamps();

            $table->unique(['location_name', 'city']);
            $table->index('status');
        });

        // Which locations each company operates in (a location can be shared by several companies)
        Schema::create('company_location', function (Blueprint $table) {
            $table->id();

            $table->foreignId('company_id')
                ->constrained('companies')
                ->cascadeOnDelete();

            $table->foreignId('location_id')
                ->constrained('locations')
                ->restrictOnDelete();

            $table->timestamps();

            $table->unique(['company_id', 'location_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_location');
        Schema::dropIfExists('locations');
    }
};
