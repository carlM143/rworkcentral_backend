<?php

namespace Tests\Feature\Admin;

use App\Models\Company;
use App\Models\Employee;
use App\Models\PayrollGroup;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Payroll › 13th Month Pay calculation: earned basic salary of the year ÷ 12.
 */
class PayrollThirteenthMonthTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Company $company;
    private PayrollGroup $group;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role_id' => Role::firstOrCreate(['name' => 'Administrator'])->id]);
        Sanctum::actingAs($this->admin);
        $this->company = Company::create(['admin_id' => $this->admin->id, 'company_name' => 'RWEB', 'status' => true]);
        $this->group = PayrollGroup::create(['group_name' => 'Semi-monthly', 'frequency' => 'semi_monthly', 'is_active' => true]);
    }

    private function employee(string $first, bool $active = true): Employee
    {
        static $n = 100;

        return Employee::create(['emp_id' => ++$n, 'firstname' => $first, 'lastname' => 'Test', 'birthday' => '1990-01-01', 'status' => $active]);
    }

    private function period(string $start, string $end, ?Company $company = null, string $status = 'closed'): int
    {
        return DB::table('payroll_periods')->insertGetId([
            'user_id' => $this->admin->id, 'company_id' => ($company ?? $this->company)->id, 'cutoff_number' => 1,
            'period_name' => "$start to $end", 'pay_period_start' => $start, 'pay_period_end' => $end,
            'cutoff_start' => $start, 'cutoff_end' => $end, 'payment_date' => $end, 'status' => $status,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function payroll(Employee $e, int $periodId, float $basic, array $deductions = [], string $status = 'finalized'): void
    {
        DB::table('payrolls')->insert([
            'employee_id' => $e->id, 'payroll_group_id' => $this->group->id, 'payroll_period_id' => $periodId,
            'basic_salary' => 24000, 'bank_name' => '', 'account_name' => '', 'account_number' => '',
            'status' => $status, 'basic_pay' => $basic, ...$deductions, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function url(array $query = []): string
    {
        return '/api/admin/payroll/thirteenth-month?'.http_build_query([...['year' => 2026, 'company_id' => $this->company->id], ...$query]);
    }

    public function test_thirteenth_month_is_earned_basic_salary_divided_by_twelve(): void
    {
        $ana = $this->employee('Ana');
        $ben = $this->employee('Ben', active: false); // separated: still owed the pro-rated amount

        $jan = $this->period('2026-01-01', '2026-01-15');
        $feb = $this->period('2026-02-01', '2026-02-15');
        $dec = $this->period('2026-12-01', '2026-12-15', status: 'processing');
        $lastYear = $this->period('2025-12-16', '2025-12-31');

        // Ana: 12,000 + 12,000 basic, minus 300 late, 200 undertime, 500 unpaid leave
        $this->payroll($ana, $jan, 12000, ['late_deduction' => 300, 'undertime_deduction' => 200, 'overtime_pay' => 5000, 'allowance_pay' => 2000]);
        $this->payroll($ana, $feb, 12000, ['unpaid_leave_deduction' => 500]);
        $this->payroll($ana, $dec, 12000, status: 'draft');      // draft: only when included
        $this->payroll($ana, $lastYear, 99999);                  // another year: never counted
        $this->payroll($ben, $jan, 6000);

        // Another company's payroll is not counted
        $other = Company::create(['admin_id' => $this->admin->id, 'company_name' => 'Other', 'status' => true]);
        $this->payroll($ana, $this->period('2026-03-01', '2026-03-15', $other), 50000);

        $r = $this->getJson($this->url())->assertOk()
            ->assertJsonPath('totals.employees', 2)
            ->assertJsonPath('totals.separated', 1)
            ->assertJsonPath('coverage.finalized', 2)
            ->assertJsonPath('coverage.draft', 1)
            ->assertJsonPath('coverage.year_complete', false);

        $rows = collect($r->json('data'))->keyBy('employee');
        // (24,000 − 1,000) ÷ 12 = 1,916.67; overtime and allowances are not counted
        $this->assertEquals(23000, $rows['Ana Test']['earned_basic']);
        $this->assertEquals(1916.67, $rows['Ana Test']['thirteenth_month']);
        $this->assertEquals(500, $rows['Ben Test']['thirteenth_month']);
        $this->assertCount(2, $rows['Ana Test']['breakdown']);
        $this->assertEquals(11500, $rows['Ana Test']['breakdown'][0]['earned_basic']);

        // Reports › 13th Month does not calculate: nothing is saved yet
        $this->getJson('/api/admin/reports/thirteenth-month?year=2026')->assertOk()
            ->assertJsonPath('calculation', null)->assertJsonCount(0, 'data');

        // Including draft payroll adds December
        $this->getJson($this->url(['include_draft' => 1]))->assertOk()
            ->assertJsonPath('data.0.earned_basic', 35000)
            ->assertJsonPath('coverage.year_complete', true);
    }

    public function test_saved_calculation_is_what_the_report_shows(): void
    {
        $ana = $this->employee('Ana');
        $jan = $this->period('2026-01-01', '2026-01-15');
        $this->payroll($ana, $jan, 12000, ['late_deduction' => 600]);
        $this->payroll($ana, $this->period('2026-02-01', '2026-02-15', status: 'processing'), 12000, status: 'draft');

        // Saved from finalized payroll only, even though draft payroll exists
        $this->postJson('/api/admin/payroll/thirteenth-month', ['year' => 2026, 'company_id' => $this->company->id])
            ->assertCreated()
            ->assertJsonPath('data.employees', 1)
            ->assertJsonPath('data.thirteenth_month', 950) // 11,400 ÷ 12
            ->assertJsonPath('data.payroll_group', 'All payroll groups')
            ->assertJsonPath('data.saved_by', $this->admin->name);

        $this->getJson($this->url())->assertOk()
            ->assertJsonPath('saved.thirteenth_month', 950)
            ->assertJsonPath('saved.outdated', false);

        // The report shows the saved snapshot, with the employee's month breakdown kept
        $this->getJson('/api/admin/reports/thirteenth-month?year=2026')->assertOk()
            ->assertJsonPath('calculation.company', 'RWEB')
            ->assertJsonPath('data.0.employee', 'Ana Test')
            ->assertJsonPath('data.0.thirteenth_month', 950)
            ->assertJsonPath('totals.thirteenth_month', 950);
        $this->assertEquals(11400, DB::table('thirteenth_month_calculation_items')->value('earned_basic'));

        // Payroll changes after saving: the report keeps the saved amount until saved again
        $this->payroll($ana, $this->period('2026-03-01', '2026-03-15'), 12000);
        $this->getJson($this->url())->assertOk()->assertJsonPath('saved.outdated', true);
        $this->getJson('/api/admin/reports/thirteenth-month?year=2026')->assertJsonPath('data.0.thirteenth_month', 950);

        // Saving again replaces the earlier save of the same company + year + group
        $this->postJson('/api/admin/payroll/thirteenth-month', ['year' => 2026, 'company_id' => $this->company->id])
            ->assertCreated()->assertJsonPath('data.thirteenth_month', 1950);
        $this->assertSame(1, DB::table('thirteenth_month_calculations')->count());
        $this->assertSame(1, DB::table('thirteenth_month_calculation_items')->count());
        $this->getJson('/api/admin/reports/thirteenth-month?year=2026')->assertJsonPath('data.0.thirteenth_month', 1950);

        // A payroll group is a separate save; the report can pick either one
        $group = $this->postJson('/api/admin/payroll/thirteenth-month', ['year' => 2026, 'company_id' => $this->company->id, 'payroll_group_id' => $this->group->id])
            ->assertCreated()->json('data.id');
        $this->getJson('/api/admin/reports/thirteenth-month?year=2026')->assertJsonCount(2, 'calculations')
            ->assertJsonPath('calculation.payroll_group', 'All payroll groups');
        $this->getJson("/api/admin/reports/thirteenth-month?year=2026&calculation_id={$group}")
            ->assertJsonPath('calculation.payroll_group', 'Semi-monthly');

        // Nothing finalized for the year: nothing to save
        $this->postJson('/api/admin/payroll/thirteenth-month', ['year' => 2025, 'company_id' => $this->company->id])->assertUnprocessable();
    }

    public function test_options_validation_and_privilege(): void
    {
        $this->getJson('/api/admin/payroll/thirteenth-month/options')->assertOk()
            ->assertJsonPath('data.companies.0.name', 'RWEB')
            ->assertJsonPath('data.payroll_groups.0.name', 'Semi-monthly');
        $this->getJson('/api/admin/payroll/thirteenth-month?year=2026')->assertUnprocessable();

        Sanctum::actingAs(User::factory()->create(['role_id' => Role::firstOrCreate(['name' => 'Employee'])->id]));
        $this->getJson($this->url())->assertForbidden();
        $this->getJson('/api/admin/payroll/thirteenth-month/options')->assertForbidden();
        $this->postJson('/api/admin/payroll/thirteenth-month', ['year' => 2026, 'company_id' => $this->company->id])->assertForbidden();
    }
}
