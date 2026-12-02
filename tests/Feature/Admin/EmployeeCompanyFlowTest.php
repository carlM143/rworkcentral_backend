<?php

namespace Tests\Feature\Admin;

use App\Models\Company;
use App\Models\Department;
use App\Models\EmploymentType;
use App\Models\Position;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmployeeCompanyFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_company_drives_locations_departments_and_positions(): void
    {
        $admin = User::factory()->create();
        Sanctum::actingAs($admin);

        $rweb = Company::create(['admin_id' => $admin->id, 'company_name' => 'RWEB', 'status' => true]);
        $airpro = Company::create(['admin_id' => $admin->id, 'company_name' => 'AIRPRO', 'status' => true]);

        $pasig = $rweb->locations()->create(['location_name' => 'Pasig', 'city' => 'Pasig City']);
        $airproElrio = $airpro->locations()->create(['location_name' => 'Elrio', 'city' => 'Davao City']);

        $ops = Department::create(['admin_id' => $admin->id, 'company_id' => $rweb->id, 'department_name' => 'Operation', 'department_code' => 'OPS', 'status' => true]);
        $dm = Department::create(['admin_id' => $admin->id, 'company_id' => $rweb->id, 'department_name' => 'Digital Marketing', 'department_code' => 'DM', 'status' => true]);
        $tech = Department::create(['admin_id' => $admin->id, 'company_id' => $airpro->id, 'department_name' => 'Technical', 'department_code' => 'TECH', 'status' => true]);

        $webDev = Position::create(['department_id' => $ops->id, 'position' => 'Web Developer', 'description' => 'x', 'status' => true]);
        $writer = Position::create(['department_id' => $dm->id, 'position' => 'Content Writer', 'description' => 'x', 'status' => true]);
        $technician = Position::create(['department_id' => $tech->id, 'position' => 'Technician', 'description' => 'x', 'status' => true]);

        $type = EmploymentType::create(['name' => 'Regular']);

        // 1. Companies only
        $this->getJson('/api/admin/employees/form-options')
            ->assertOk()
            ->assertJsonCount(2, 'data.companies')
            ->assertJsonCount(0, 'data.departments')
            ->assertJsonCount(0, 'data.positions');

        // 2. Company picked: its locations and departments
        $this->getJson("/api/admin/employees/form-options?company_id={$rweb->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data.locations')
            ->assertJsonPath('data.locations.0.location_name', 'Pasig')
            ->assertJsonCount(2, 'data.departments');

        // 3. Department picked: its positions
        $this->getJson("/api/admin/employees/form-options?company_id={$rweb->id}&department_id={$ops->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data.positions')
            ->assertJsonPath('data.positions.0.position', 'Web Developer');

        // Department of another company gives no positions
        $this->getJson("/api/admin/employees/form-options?company_id={$rweb->id}&department_id={$tech->id}")
            ->assertOk()->assertJsonCount(0, 'data.positions');

        $n = 0;
        $payload = function (array $employment) use ($type, &$n) {
            $n++;

            return [
                'employee' => ['firstname' => 'Test', 'lastname' => 'Employee', 'birthday' => '1990-01-01'],
                'contact' => ['email' => "employee{$n}@example.test", 'residential_address' => 'Manila'],
                'employment' => ['employment_type_id' => $type->id, 'date_hired' => '2026-01-01', ...$employment],
                'contact_persons' => [['name' => 'Contact', 'relationship' => 'Sibling', 'contact_number' => '09171234567', 'address' => 'Manila']],
            ];
        };

        // Company is required
        $this->postJson('/api/admin/employees', $payload(['department_id' => $ops->id, 'position_id' => $webDev->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('employment.company_id');

        // Department and location must be of the selected company
        $this->postJson('/api/admin/employees', $payload(['company_id' => $rweb->id, 'department_id' => $tech->id, 'position_id' => $technician->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('employment.department_id');
        $this->postJson('/api/admin/employees', $payload(['company_id' => $rweb->id, 'department_id' => $ops->id, 'position_id' => $webDev->id, 'location_id' => $airproElrio->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('employment.location_id');

        // Position must be of the selected department
        $this->postJson('/api/admin/employees', $payload(['company_id' => $rweb->id, 'department_id' => $ops->id, 'position_id' => $writer->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('employment.position_id');

        $id = $this->postJson('/api/admin/employees', $payload(['company_id' => $rweb->id, 'department_id' => $ops->id, 'position_id' => $webDev->id, 'location_id' => $pasig->id]))
            ->assertCreated()->json('data.id');

        // Edit shows the company
        $this->getJson("/api/admin/employees/{$id}")->assertOk()->assertJsonPath('data.department.company.company_name', 'RWEB');

        // Changing company without a department of the new company is rejected
        $this->patchJson("/api/admin/employees/{$id}", ['employment' => ['company_id' => $airpro->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('employment.department_id');

        // Moving to the other company with its department, position and location
        $this->patchJson("/api/admin/employees/{$id}", ['employment' => [
            'company_id' => $airpro->id, 'department_id' => $tech->id, 'position_id' => $technician->id, 'location_id' => $airproElrio->id,
        ]])->assertOk()->assertJsonPath('data.department.company.company_name', 'AIRPRO');

        $this->getJson("/api/admin/employees?company_id={$airpro->id}")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/admin/employees?company_id={$rweb->id}")->assertOk()->assertJsonCount(0, 'data');
    }
}
