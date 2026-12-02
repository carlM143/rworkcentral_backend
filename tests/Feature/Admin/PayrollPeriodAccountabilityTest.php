<?php

namespace Tests\Feature\Admin;

use App\Models\Company;
use App\Models\PayrollPeriod;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Who created, opened, generated and finalized a pay period, and its history.
 */
class PayrollPeriodAccountabilityTest extends TestCase
{
    use RefreshDatabase;

    private function admin(string $name): User
    {
        $role = Role::firstOrCreate(['name' => 'Administrator']);

        return User::factory()->create(['role_id' => $role->id, 'name' => $name]);
    }

    private function createPeriod(): int
    {
        return $this->postJson('/api/admin/payroll-periods', [
            'period_name' => 'Jan 1-15',
            'cutoff_number' => 1,
            'pay_period_start' => '2026-01-01',
            'pay_period_end' => '2026-01-15',
            'cutoff_start' => '2026-01-01',
            'cutoff_end' => '2026-01-15',
            'payment_date' => '2026-01-20',
        ])->assertCreated()->json('data.id');
    }

    public function test_each_step_records_who_did_it(): void
    {
        $ana = $this->admin('Ana Cruz');
        $ben = $this->admin('Ben Reyes');
        Company::create(['admin_id' => $ana->id, 'company_name' => 'RWEB', 'status' => true]);

        Sanctum::actingAs($ana);
        $id = $this->createPeriod();

        // Ben opens it
        Sanctum::actingAs($ben);
        $this->patchJson("/api/admin/payroll-periods/{$id}/status", ['status' => 'open'])
            ->assertOk()
            ->assertJsonPath('data.accountability.created.name', 'Ana Cruz')
            ->assertJsonPath('data.accountability.opened.name', 'Ben Reyes')
            ->assertJsonPath('data.accountability.generated', null);

        // Back to draft clears "opened" but stays in the history
        $this->patchJson("/api/admin/payroll-periods/{$id}/status", ['status' => 'draft'])
            ->assertOk()
            ->assertJsonPath('data.accountability.opened', null);

        // Generate / finalize steps (recorded by the generation endpoints)
        $period = PayrollPeriod::findOrFail($id);
        $period->recordActivity('generated', $ana, ['employees' => 12]);
        $period->recordActivity('finalized', $ben, ['employees' => 12]);

        $response = $this->getJson("/api/admin/payroll-periods/{$id}/activity")->assertOk();

        $response
            ->assertJsonPath('data.accountability.generated.name', 'Ana Cruz')
            ->assertJsonPath('data.accountability.finalized.name', 'Ben Reyes');

        // Newest first: finalized, generated, back to draft, opened, created
        $this->assertSame(
            ['finalized', 'generated', 'back_to_draft', 'opened', 'created'],
            collect($response->json('data.activities'))->pluck('action')->all(),
        );
        $this->assertSame('Ben Reyes', $response->json('data.activities.3.user.name'));
        $this->assertSame(12, $response->json('data.activities.1.details.employees'));
    }

    public function test_history_keeps_the_name_when_the_user_is_deleted(): void
    {
        $ana = $this->admin('Ana Cruz');
        Company::create(['admin_id' => $this->admin('Owner')->id, 'company_name' => 'RWEB', 'status' => true]);

        Sanctum::actingAs($ana);
        $id = $this->createPeriod();
        $this->patchJson("/api/admin/payroll-periods/{$id}/status", ['status' => 'open'])->assertOk();

        // The period's creator (user_id) cannot be deleted, so check the opener only
        PayrollPeriod::whereKey($id)->update(['user_id' => User::where('name', 'Owner')->value('id')]);
        $ana->tokens()->delete();
        $ana->delete();

        Sanctum::actingAs($this->admin('Auditor'));
        $this->getJson("/api/admin/payroll-periods/{$id}/activity")
            ->assertOk()
            ->assertJsonPath('data.activities.0.action', 'opened')
            ->assertJsonPath('data.activities.0.user.name', 'Ana Cruz')
            ->assertJsonPath('data.accountability.opened.id', null);
    }

    public function test_accountability_columns_cannot_be_set_through_the_api(): void
    {
        $ana = $this->admin('Ana Cruz');
        Company::create(['admin_id' => $ana->id, 'company_name' => 'RWEB', 'status' => true]);
        Sanctum::actingAs($ana);
        $id = $this->createPeriod();

        $this->putJson("/api/admin/payroll-periods/{$id}", [
            'period_name' => 'Jan 1-15 (fixed)',
            'cutoff_number' => 1,
            'pay_period_start' => '2026-01-01',
            'pay_period_end' => '2026-01-15',
            'cutoff_start' => '2026-01-01',
            'cutoff_end' => '2026-01-15',
            'payment_date' => '2026-01-20',
            'finalized_by' => $ana->id,
        ])->assertOk();

        $this->assertDatabaseHas('payroll_periods', ['id' => $id, 'finalized_by' => null]);
        $this->assertDatabaseHas('payroll_period_activities', ['payroll_period_id' => $id, 'action' => 'edited']);
    }
}
