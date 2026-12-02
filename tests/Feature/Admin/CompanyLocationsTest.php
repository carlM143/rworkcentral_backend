<?php

namespace Tests\Feature\Admin;

use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmploymentType;
use App\Models\Location;
use App\Models\Position;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Locations are independent; companies are linked to them with location_ids.
 */
class CompanyLocationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_companies_link_to_shared_locations(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $pasig = Location::create(['location_name' => 'Pasig', 'city' => 'Pasig City']);
        $elrio = Location::create(['location_name' => 'Elrio', 'city' => 'Davao City']);
        Location::create(['location_name' => 'Closed', 'city' => 'Cebu City', 'status' => false]);

        // Dropdown: active locations only
        $this->getJson('/api/admin/companies/location-options')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.label', 'Elrio (Davao City)');

        $rweb = $this->postJson('/api/admin/companies', [
            'company_name' => 'RWEB',
            'location_ids' => [$pasig->id, $elrio->id],
        ])->assertCreated()->assertJsonCount(2, 'data.locations')->json('data.id');

        // The same location can be linked to another company (no copy is made)
        $airpro = $this->postJson('/api/admin/companies', [
            'company_name' => 'AIRPRO',
            'location_ids' => [$elrio->id],
        ])->assertCreated()->json('data.id');

        $this->assertDatabaseCount('locations', 3);
        $this->assertDatabaseHas('company_location', ['company_id' => $rweb, 'location_id' => $elrio->id]);
        $this->assertDatabaseHas('company_location', ['company_id' => $airpro, 'location_id' => $elrio->id]);

        // A location is required
        $this->postJson('/api/admin/companies', ['company_name' => 'Empty'])
            ->assertUnprocessable()->assertJsonValidationErrors('location_ids');
        $this->postJson('/api/admin/companies', ['company_name' => 'Empty', 'location_ids' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('location_ids');
        $this->postJson('/api/admin/companies', ['company_name' => 'Bad', 'location_ids' => [999999]])
            ->assertUnprocessable()->assertJsonValidationErrors('location_ids.0');

        // Update replaces the links
        $this->putJson("/api/admin/companies/{$rweb}", ['company_name' => 'RWEB', 'location_ids' => [$pasig->id]])
            ->assertOk()->assertJsonCount(1, 'data.locations');
        $this->assertDatabaseMissing('company_location', ['company_id' => $rweb, 'location_id' => $elrio->id]);
        $this->assertDatabaseHas('locations', ['id' => $elrio->id]);

        // Without location_ids the links are kept
        $this->putJson("/api/admin/companies/{$rweb}", ['company_name' => 'RWEB Corp'])
            ->assertOk()->assertJsonCount(1, 'data.locations');
    }

    public function test_location_used_by_the_companys_employees_cannot_be_unlinked(): void
    {
        $admin = User::factory()->create();
        Sanctum::actingAs($admin);

        $company = Company::create(['admin_id' => $admin->id, 'company_name' => 'RWEB', 'status' => true]);
        $pasig = $company->locations()->create(['location_name' => 'Pasig', 'city' => 'Pasig City']);
        $elrio = $company->locations()->create(['location_name' => 'Elrio', 'city' => 'Davao City']);

        $department = Department::create(['admin_id' => $admin->id, 'company_id' => $company->id, 'department_name' => 'Operation', 'department_code' => 'OPS', 'status' => true]);
        $position = Position::create(['department_id' => $department->id, 'position' => 'Staff', 'description' => 'Staff', 'status' => true]);
        $type = EmploymentType::create(['name' => 'Regular']);

        $employee = Employee::create(['emp_id' => 1, 'department_id' => $department->id, 'firstname' => 'A', 'lastname' => 'B', 'birthday' => '1990-01-01', 'status' => true]);
        $employee->employments()->create([
            'employment_type_id' => $type->id, 'department_id' => $department->id, 'position_id' => $position->id,
            'location_id' => $elrio->id, 'date_hired' => '2026-01-01', 'residential_address' => '',
        ]);

        $this->putJson("/api/admin/companies/{$company->id}", ['company_name' => 'RWEB', 'location_ids' => [$pasig->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('location_ids');

        $this->assertDatabaseHas('company_location', ['company_id' => $company->id, 'location_id' => $elrio->id]);
    }
}
