<?php

namespace Database\Seeders;

use App\Models\Employee;
use App\Models\SalarySetup;
use App\Models\SalaryType;
use Illuminate\Database\Seeder;

/**
 * Salary setup for the RWEB employees in EmployeeSeeder (run that one first).
 *
 * The basic salaries are PLACEHOLDERS (random, roughly scaled by position)
 * because the client has not given the amounts yet. Replace them once received.
 * Allowance is not set here.
 *
 * Bank details are SAMPLE values (bank, account name = employee name, account number
 * built from emp_id) so Payroll Readiness and payroll generation can be tested.
 * They are only filled in when empty, so real bank details entered by HR are kept.
 */
class SalarySetupSeeder extends Seeder
{
    /** Monthly basic salary per emp_id. */
    private const BASIC_SALARIES = [
        // DAVAO-HO and PASIG, ordered by emp_id
        1001 => 23500, // Perez       - Web Developer
        1002 => 85000, // Escalante   - General Manager (PASIG)
        1003 => 28500, // Gone        - Asst. Graphic Designer Supervisor
        1004 => 32000, // Palmes      - Operations Supervisor
        1005 => 36500, // Rivera      - Operations Supervisor (PASIG)
        1006 => 27000, // Gacayan     - UI/UX & System Designer
        1007 => 48000, // Algabre     - Senior Technical Lead
        1008 => 24000, // Jandulong   - Content Writer (PASIG)
        1009 => 25500, // Segurog     - Asst. Sales Supervisor
        1010 => 22500, // Escoto      - UI/UX Designer
        1011 => 34000, // Patosa      - Asst. Supervisor - Web Dev
        1012 => 19500, // Ramones     - Graphic Designer
        1013 => 26000, // Lanado      - Senior Accounting Staff
        1014 => 28000, // Murillo     - Systems Developer
        1015 => 35500, // Caraing     - Junior Technical Lead
        1016 => 18500, // Guillermo   - Graphic Designer
        1017 => 17500, // Rhom        - Content Writer
        1018 => 33000, // Manota      - Project Manager
        1019 => 24500, // Evangelio   - Full Stack Developer
    ];

    public function run(): void
    {
        $monthlyTypeId = SalaryType::where('type_name', 'Monthly')->firstOrFail()->id;

        foreach (self::BASIC_SALARIES as $empId => $basicSalary) {
            $employee = Employee::where('emp_id', $empId)->firstOrFail();

            // Only these two columns are always written, so an allowance
            // already saved for the employee is kept.
            $setup = SalarySetup::updateOrCreate(
                ['employee_id' => $employee->id],
                [
                    'salary_type_id' => $monthlyTypeId,
                    'basic_salary' => $basicSalary,
                ]
            );

            // Test case: this employee has NO bank details, so payroll skips them
            // ("Bank details are incomplete.") and Payroll Readiness shows a warning.
            if ($empId === self::NO_BANK_EMP_ID) {
                $setup->update([
                    'bank_name' => null,
                    'account_name' => null,
                    'account_number' => null,
                ]);

                continue;
            }

            // Sample bank details, only for the fields that are still empty
            $bank = $this->sampleBank($employee, $empId);
            $missing = array_filter(
                $bank,
                fn ($value, $field) => blank($setup->{$field}),
                ARRAY_FILTER_USE_BOTH
            );

            if ($missing) {
                $setup->update($missing);
            }
        }
    }

    /** @return array{bank_name: string, account_name: string, account_number: string} */
    private function sampleBank(Employee $employee, int $empId): array
    {
        return [
            'bank_name' => self::BANKS[$empId % count(self::BANKS)],
            'account_name' => mb_strtoupper(trim("{$employee->firstname} {$employee->lastname}")),
            // 12 digits, unique per employee: 0010 + 0000 + emp_id (e.g. 001000001001)
            'account_number' => '00100000' . str_pad((string) $empId, 4, '0', STR_PAD_LEFT),
        ];
    }

    /** Employee left WITHOUT bank details to test skipping (Evangelio, Charles). */
    private const NO_BANK_EMP_ID = 1019;

    /** Sample banks used for the placeholder bank details. */
    private const BANKS = ['BDO Unibank', 'BPI', 'Metrobank', 'Landbank', 'UnionBank'];
}