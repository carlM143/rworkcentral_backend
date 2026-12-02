<?php

namespace Tests\Feature\Admin;

use App\Models\Company;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LocationTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_list_update_and_delete_independent_locations(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        // No company needed
        $pasig = $this->postJson('/api/admin/locations', [
            'location_name' => 'Pasig', 'city' => 'Pasig City', 'province' => 'Metro Manila', 'region_code' => 'NCR',
        ])->assertCreated()
            ->assertJsonPath('data.wage_classification', 'non_agriculture')
            ->assertJsonCount(0, 'data.companies')
            ->json('data.id');

        $elrio = $this->postJson('/api/admin/locations', ['location_name' => 'Elrio', 'city' => 'Davao City'])
            ->assertCreated()->json('data.id');

        // Name + city must be unique
        $this->postJson('/api/admin/locations', ['location_name' => 'Elrio', 'city' => 'Davao City'])
            ->assertUnprocessable()->assertJsonValidationErrors('location_name');
        $this->postJson('/api/admin/locations', ['location_name' => 'Elrio', 'city' => 'Cebu City'])->assertCreated();

        $this->postJson('/api/admin/locations', ['location_name' => 'X', 'city' => 'Y', 'region_code' => 'NOPE'])
            ->assertUnprocessable()->assertJsonValidationErrors('region_code');

        // Link a company, then filter by it
        $company = Company::create(['admin_id' => $user->id, 'company_name' => 'RWEB', 'status' => true]);
        $company->locations()->attach([$pasig, $elrio]);

        $this->getJson('/api/admin/locations')->assertOk()->assertJsonCount(3, 'data');
        $this->getJson("/api/admin/locations?company_id={$company->id}")->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/admin/locations?search=pasig')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.companies.0.company_name', 'RWEB');

        $this->putJson("/api/admin/locations/{$pasig}", ['city' => 'Pasig', 'status' => false])
            ->assertOk()->assertJsonPath('data.city', 'Pasig')->assertJsonPath('data.status', false);

        // Deleting removes the company link too
        $this->deleteJson("/api/admin/locations/{$pasig}")->assertOk();
        $this->assertDatabaseMissing('locations', ['id' => $pasig]);
        $this->assertDatabaseMissing('company_location', ['location_id' => $pasig]);

        // The company's last location cannot be deleted
        $this->deleteJson("/api/admin/locations/{$elrio}")->assertStatus(409);
        $this->assertDatabaseHas('locations', ['id' => $elrio]);
    }
}
