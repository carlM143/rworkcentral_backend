<?php

namespace Tests\Feature\Admin;

use App\Models\Company;
use App\Models\PayrollPeriod;
use App\Models\Privilege;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PrivilegeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Roles & Permissions › Payroll › Payroll Processing: open, generate, finalize.
 */
class PayrollProcessingPermissionTest extends TestCase
{
    use RefreshDatabase;

    private function period(User $user): PayrollPeriod
    {
        $company = Company::create(['admin_id' => $user->id, 'company_name' => 'RWEB', 'status' => true]);

        return PayrollPeriod::create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'cutoff_number' => 1,
            'period_name' => 'Jan 1-15',
            'pay_period_start' => '2026-01-01',
            'pay_period_end' => '2026-01-15',
            'cutoff_start' => '2026-01-01',
            'cutoff_end' => '2026-01-15',
            'payment_date' => '2026-01-20',
            'status' => 'draft',
        ]);
    }

    private function roleWith(string ...$names): Role
    {
        $role = Role::create(['name' => 'Payroll Clerk']);
        foreach ($names as $name) {
            $role->privileges()->attach(
                Privilege::firstOrCreate(['module' => 'payroll', 'name' => $name], ['description' => $name])->id,
            );
        }

        return $role;
    }

    public function test_payroll_steps_need_their_own_privilege(): void
    {
        $user = User::factory()->create(['role_id' => $this->roleWith('readiness.view')->id]);
        Sanctum::actingAs($user);
        $period = $this->period($user);

        $this->patchJson("/api/admin/payroll-periods/{$period->id}/status", ['status' => 'open'])->assertForbidden();
        $this->postJson("/api/admin/payroll-generation/{$period->id}/generate")->assertForbidden();
        $this->postJson("/api/admin/payroll-generation/{$period->id}/finalize")->assertForbidden();
        $this->postJson("/api/admin/payroll-periods/{$period->id}/individual-payroll/generate", ['employee_ids' => [1]])->assertForbidden();

        $this->assertDatabaseHas('payroll_periods', ['id' => $period->id, 'status' => 'draft']);
    }

    public function test_open_privilege_allows_opening_the_period(): void
    {
        $user = User::factory()->create(['role_id' => $this->roleWith('processing.open')->id]);
        Sanctum::actingAs($user);
        $period = $this->period($user);

        $this->patchJson("/api/admin/payroll-periods/{$period->id}/status", ['status' => 'open'])->assertOk();
        $this->assertDatabaseHas('payroll_periods', ['id' => $period->id, 'status' => 'open']);

        // Open does not include generating or finalizing
        $this->postJson("/api/admin/payroll-generation/{$period->id}/generate")->assertForbidden();
        $this->postJson("/api/admin/payroll-generation/{$period->id}/finalize")->assertForbidden();
    }

    public function test_seeder_moves_old_employee_payroll_grants_to_payroll_processing(): void
    {
        $role = $this->roleWith('employee_payroll.view', 'employee_payroll.create', 'employee_payroll.approve');

        $this->seed(PrivilegeSeeder::class);

        $names = $role->privileges()->where('module', 'payroll')->pluck('name')->all();

        $this->assertEqualsCanonicalizing(
            [
                'employee_payroll.view', 'processing.open', 'processing.generate', 'processing.finalize',
                'individual_payroll.view', 'individual_payroll.create',
                // Saving the 13th month pay goes with finalizing payroll
                'thirteenth_month.create',
            ],
            $names,
        );
        $this->assertDatabaseMissing('privileges', ['module' => 'payroll', 'name' => 'employee_payroll.create']);
        $this->assertDatabaseMissing('privileges', ['module' => 'payroll', 'name' => 'employee_payroll.approve']);
    }

    public function test_catalog_counts_every_privilege_that_is_not_seeded(): void
    {
        $admin = Role::create(['name' => 'Administrator']);
        Sanctum::actingAs(User::factory()->create(['role_id' => $admin->id]));

        // Before seeding (migrations insert only a few): every catalog privilege not in the table
        $existing = Privilege::query()->get()->map(fn ($p) => "{$p->module}:{$p->name}")->all();
        $expected = collect(\App\Support\PrivilegeCatalog::all())
            ->reject(fn ($row) => in_array("{$row['module']}:{$row['name']}", $existing, true))
            ->count();

        $this->assertGreaterThan(9, $expected);
        $this->getJson('/api/admin/roles/catalog')->assertOk()->assertJsonPath('data.missing', $expected);

        $this->seed(PrivilegeSeeder::class);
        $this->getJson('/api/admin/roles/catalog')->assertOk()->assertJsonPath('data.missing', 0);
    }

    public function test_sending_payslips_needs_its_own_privilege(): void
    {
        // Viewing and exporting Employee Payroll does not allow sending
        Sanctum::actingAs(User::factory()->create([
            'role_id' => $this->roleWith('employee_payroll.view', 'employee_payroll.export')->id,
        ]));
        $this->postJson('/api/admin/employee-payrolls/send-payslips', ['payroll_ids' => [1]])->assertForbidden();

        // With Send Payslips the request reaches the endpoint (validation, not 403)
        $sender = Role::create(['name' => 'Payslip Sender']);
        $sender->privileges()->attach(
            Privilege::firstOrCreate(['module' => 'payroll', 'name' => 'payslip_sending.send'], ['description' => 'send'])->id,
        );
        Sanctum::actingAs(User::factory()->create(['role_id' => $sender->id]));
        $this->assertNotSame(
            403,
            $this->postJson('/api/admin/employee-payrolls/send-payslips', ['payroll_ids' => [999999]])->status(),
        );
    }

    public function test_pay_period_routes_need_their_privileges(): void
    {
        $user = User::factory()->create(['role_id' => $this->roleWith('readiness.view')->id]);
        Sanctum::actingAs($user);
        $period = $this->period($user);

        // Payroll Readiness can read periods (its period picker) but not change them
        $this->getJson('/api/admin/payroll-periods')->assertOk();
        $this->getJson("/api/admin/payroll-periods/{$period->id}")->assertOk();
        $this->postJson('/api/admin/payroll-periods', [])->assertForbidden();
        $this->putJson("/api/admin/payroll-periods/{$period->id}", [])->assertForbidden();
        $this->deleteJson("/api/admin/payroll-periods/{$period->id}")->assertForbidden();
        $this->assertDatabaseHas('payroll_periods', ['id' => $period->id]);

        // No payroll privileges at all: cannot even list periods
        Sanctum::actingAs(User::factory()->create(['role_id' => Role::create(['name' => 'Nothing'])->id]));
        $this->getJson('/api/admin/payroll-periods')->assertForbidden();
    }

    public function test_payroll_group_routes_need_their_privileges(): void
    {
        $user = User::factory()->create(['role_id' => $this->roleWith('group_employees.view')->id]);
        Sanctum::actingAs($user);
        Company::create(['admin_id' => $user->id, 'company_name' => 'RWEB', 'status' => true]);

        // Seeing the groups and who is in them is allowed
        $this->getJson('/api/admin/payroll-groups')->assertOk();
        $this->getJson('/api/admin/payroll-groups/employee-filters')->assertOk();

        // Managing the groups and assigning employees is not
        $group = \App\Models\PayrollGroup::create(['group_name' => 'Semi-monthly', 'frequency' => 'semi_monthly', 'is_active' => true]);

        $this->postJson('/api/admin/payroll-groups', ['group_name' => 'Weekly'])->assertForbidden();
        $this->putJson("/api/admin/payroll-groups/{$group->id}", ['group_name' => 'X'])->assertForbidden();
        $this->deleteJson("/api/admin/payroll-groups/{$group->id}")->assertForbidden();
        $this->postJson("/api/admin/payroll-groups/{$group->id}/assignments/bulk", ['employee_ids' => [1]])->assertForbidden();
        $this->getJson("/api/admin/payroll-groups/{$group->id}/assignments")->assertOk();

        $this->assertDatabaseHas('payroll_groups', ['id' => $group->id, 'group_name' => 'Semi-monthly']);
    }

    public function test_seeder_gives_group_employee_privileges_to_roles_that_manage_groups(): void
    {
        $role = $this->roleWith('payroll_groups.view', 'payroll_groups.edit');

        $this->seed(PrivilegeSeeder::class);

        $this->assertEqualsCanonicalizing(
            ['payroll_groups.view', 'payroll_groups.edit', 'group_employees.view', 'group_employees.create', 'group_employees.delete'],
            $role->privileges()->where('module', 'payroll')->pluck('name')->all(),
        );
    }

    public function test_seeder_removes_payroll_payslips_and_keeps_employee_portal_payslips(): void
    {
        $role = $this->roleWith('payslips.view', 'payslips.export');

        $this->seed(PrivilegeSeeder::class);

        $this->assertDatabaseMissing('privileges', ['module' => 'payroll', 'name' => 'payslips.view']);
        $this->assertDatabaseMissing('privileges', ['module' => 'payroll', 'name' => 'payslips.export']);
        $this->assertDatabaseHas('privileges', ['module' => 'employee_portal', 'name' => 'payslips.view']);
        $this->assertSame(0, $role->privileges()->where('module', 'payroll')->count());

        // Running it again changes nothing
        $this->seed(PrivilegeSeeder::class);
        $this->assertDatabaseHas('privileges', ['module' => 'payroll', 'name' => 'individual_payroll.view']);
    }
}
