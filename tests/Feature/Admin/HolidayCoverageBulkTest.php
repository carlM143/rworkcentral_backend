<?php

namespace Tests\Feature\Admin;

use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmploymentType;
use App\Models\Holiday;
use App\Models\HolidayType;
use App\Models\Position;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HolidayCoverageBulkTest extends TestCase
{
    use RefreshDatabase;

    public function test_coverage_by_holiday_type_updates_every_holiday_of_that_type(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $company = Company::create(['admin_id' => $user->id, 'company_name' => 'Example']);
        $user->update(['company_id' => $company->id]);
        $main = $company->locations()->create(['location_name' => 'Main', 'city' => 'Manila']);
        $branch = $company->locations()->create(['location_name' => 'Branch', 'city' => 'Davao']);
        $department = Department::create(['admin_id' => $user->id, 'company_id' => $company->id, 'department_name' => 'Operations', 'department_code' => 'OPS', 'status' => true]);
        $position = Position::create(['department_id' => $department->id, 'position' => 'Staff', 'description' => 'Staff']);
        $regularType = EmploymentType::create(['name' => 'Regular']);
        $probationary = EmploymentType::create(['name' => 'Probationary']);

        $hire = function (string $name, int $empId, EmploymentType $type, int $locationId) use ($department, $position) {
            $employee = Employee::create(['user_id' => User::factory()->create()->id, 'department_id' => $department->id, 'emp_id' => $empId, 'firstname' => $name, 'lastname' => 'Test', 'birthday' => '1990-01-01', 'status' => true]);
            $employee->employments()->create(['employment_type_id' => $type->id, 'department_id' => $department->id, 'position_id' => $position->id, 'date_hired' => '2026-01-01', 'location_id' => $locationId]);

            return $employee;
        };
        $mainRegular = $hire('Alpha', 10000001, $regularType, $main->id);
        $mainProbationary = $hire('Bravo', 10000002, $probationary, $main->id);
        $branchRegular = $hire('Charlie', 10000003, $regularType, $branch->id);

        $type = fn (string $code, string $name) => HolidayType::query()->firstOrCreate(['type_code' => $code], ['type_name' => $name, 'status' => true]);
        $regular = $type('REGULAR', 'Regular Holiday');
        $double = $type('double', 'Double Holiday');
        $holiday = function (string $name, string $date, HolidayType $type, array $locationIds = []) use ($company, $user) {
            $holiday = Holiday::create(['company_id' => $company->id, 'user_id' => $user->id, 'holiday_type_id' => $type->id, 'holiday_name' => $name, 'holiday_date' => $date, 'applies_to' => $locationIds ? 'specific_locations' : 'all_locations', 'is_working_day' => false, 'status' => true, 'employee_coverage' => 'all']);
            $holiday->holidayDates()->create(['holiday_date' => $date]);
            $holiday->locations()->attach($locationIds);

            return $holiday;
        };
        $newYear = $holiday('New Year', '2026-01-01', $regular);
        $branchDay = $holiday('Branch Day', '2026-04-09', $regular, [$branch->id]);
        $doubleDay = $holiday('Double Day', '2026-05-01', $double);
        $holiday('Next Year', '2027-01-01', $regular);

        // Default type is Regular Holiday: only this year's Regular holidays; everyone starts paid.
        $show = $this->getJson('/api/admin/holiday-coverage/bulk?year=2026')->assertOk()
            ->assertJsonPath('data.holiday_type_id', $regular->id)
            ->assertJsonPath('data.types.0.id', $regular->id)
            ->assertJsonPath('data.types.1.id', $double->id);
        $this->assertSame([$newYear->id, $branchDay->id], array_column($show->json('data.holidays'), 'id'));
        $this->assertSame([true, true, true], array_column($show->json('data.employees'), 'selected'));

        // Another type can be chosen.
        $this->getJson("/api/admin/holiday-coverage/bulk?year=2026&holiday_type_id={$double->id}")->assertOk()
            ->assertJsonPath('data.holidays.0.id', $doubleDay->id)->assertJsonCount(1, 'data.holidays');

        // Untick the probationary employee for every Regular holiday.
        $save = fn (array $body) => $this->putJson('/api/admin/holiday-coverage/bulk', ['year' => 2026, 'holiday_type_id' => $regular->id, ...$body]);
        $save([
            'holiday_ids' => [$newYear->id, $branchDay->id],
            'employee_ids' => [$mainRegular->id, $branchRegular->id],
        ])->assertOk()->assertJsonPath('message', 'Coverage saved for 2 holiday(s).');

        $newYear->refresh();
        $this->assertSame('only', $newYear->employee_coverage);
        $this->assertEqualsCanonicalizing([$mainRegular->id, $branchRegular->id], $newYear->coveredEmployees()->pluck('employees.id')->all());
        // The branch holiday still covers everyone at its location, so it stays "all".
        $this->assertSame('all', $branchDay->fresh()->employee_coverage);
        // Other holiday types are not touched.
        $this->assertSame('all', $doubleDay->fresh()->employee_coverage);

        $employees = collect($this->getJson('/api/admin/holiday-coverage/bulk?year=2026')->json('data.employees'))->keyBy('id');
        $this->assertFalse($employees[$mainProbationary->id]['selected']);
        $this->assertTrue($employees[$mainRegular->id]['selected']);
        $this->assertSame(1, $employees[$mainRegular->id]['applicable_holidays']);
        $this->assertSame(2, $employees[$branchRegular->id]['applicable_holidays']);

        // Partly paid: Charlie is taken off the branch holiday only (single-holiday page).
        $this->putJson("/api/admin/holidays/{$branchDay->id}/coverage", ['employee_coverage' => 'only', 'employee_ids' => []])->assertOk();
        $charlie = collect($this->getJson('/api/admin/holiday-coverage/bulk?year=2026')->json('data.employees'))->firstWhere('id', $branchRegular->id);
        $this->assertTrue($charlie['mixed']);
        $this->assertSame(1, $charlie['paid_holidays']);

        // Kept as-is by the save: still paid on New Year, still not on the branch holiday.
        $save([
            'holiday_ids' => [$newYear->id, $branchDay->id],
            'employee_ids' => [$mainRegular->id],
            'keep_employee_ids' => [$branchRegular->id],
        ])->assertOk();
        $this->assertEqualsCanonicalizing([$mainRegular->id, $branchRegular->id], $newYear->coveredEmployees()->pluck('employees.id')->all());
        $this->assertSame([], $branchDay->coveredEmployees()->pluck('employees.id')->all());

        // A holiday of another type cannot be saved under this type.
        $save(['holiday_ids' => [$doubleDay->id], 'employee_ids' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('holiday_ids');
    }
}
