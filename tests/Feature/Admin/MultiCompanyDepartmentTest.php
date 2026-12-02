<?php

namespace Tests\Feature\Admin;

use App\Models\Company;
use App\Models\Department;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MultiCompanyDepartmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_department_is_created_under_the_selected_company(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $main = Company::create(['admin_id' => $user->id, 'company_name' => 'RBDB Holdings', 'status' => true]);
        $other = Company::create(['admin_id' => $user->id, 'company_name' => 'R Web Solutions', 'status' => true]);
        $inactive = Company::create(['admin_id' => $user->id, 'company_name' => 'Closed Corp', 'status' => false]);

        // Same code is allowed in different companies
        $this->postJson('/api/admin/departments', ['company_id' => $main->id, 'department_name' => 'Finance', 'department_code' => 'fin'])
            ->assertCreated()
            ->assertJsonPath('data.company.company_name', 'RBDB Holdings')
            ->assertJsonPath('data.department_code', 'FIN');

        $this->postJson('/api/admin/departments', ['company_id' => $other->id, 'department_name' => 'Finance', 'department_code' => 'FIN'])
            ->assertCreated()
            ->assertJsonPath('data.company_id', $other->id);

        // ...but not twice in the same company
        $this->postJson('/api/admin/departments', ['company_id' => $other->id, 'department_name' => 'Finance 2', 'department_code' => 'FIN'])
            ->assertUnprocessable()->assertJsonValidationErrors('department_code');

        // Company is required and must be active
        $this->postJson('/api/admin/departments', ['department_name' => 'HR', 'department_code' => 'HR'])
            ->assertUnprocessable()->assertJsonValidationErrors('company_id');
        $this->postJson('/api/admin/departments', ['company_id' => $inactive->id, 'department_name' => 'HR', 'department_code' => 'HR'])
            ->assertUnprocessable()->assertJsonValidationErrors('company_id');

        // List all, or filter by company
        $this->getJson('/api/admin/departments')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("/api/admin/departments?company_id={$other->id}")->assertOk()->assertJsonCount(1, 'data');

        // Payroll screens keep working with more than one company (they use the first company)
        $this->assertSame($main->id, Company::mainId());
    }

    public function test_department_can_move_to_another_company_unless_name_or_code_is_taken(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $a = Company::create(['admin_id' => $user->id, 'company_name' => 'A', 'status' => true]);
        $b = Company::create(['admin_id' => $user->id, 'company_name' => 'B', 'status' => true]);

        $ops = Department::create(['admin_id' => $user->id, 'company_id' => $a->id, 'department_name' => 'Operations', 'department_code' => 'OPR']);
        Department::create(['admin_id' => $user->id, 'company_id' => $b->id, 'department_name' => 'Operations', 'department_code' => 'OPS']);

        $this->putJson("/api/admin/departments/{$ops->id}", ['company_id' => $b->id])
            ->assertUnprocessable()->assertJsonValidationErrors('company_id');

        $this->putJson("/api/admin/departments/{$ops->id}", ['company_id' => $b->id, 'department_name' => 'Field Operations'])
            ->assertOk()->assertJsonPath('data.company.company_name', 'B');
    }
}
