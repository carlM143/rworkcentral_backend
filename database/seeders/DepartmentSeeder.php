<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Department;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Departments per company (Admin › Departments).
 */
class DepartmentSeeder extends Seeder
{
    private const DEPARTMENTS = [
        CompanySeeder::RWEB => [
            ['name' => 'Digital Marketing', 'code' => 'DM'],
            ['name' => 'Executive', 'code' => 'ECT'],
            ['name' => 'Finance and Administration', 'code' => 'FAD'],
            ['name' => 'Operation', 'code' => 'OPS'],
            ['name' => 'Sales and Marketing', 'code' => 'SM'],
        ],
        // No departments yet
        CompanySeeder::AIRPRO => [],
    ];

    public function run(): void
    {
        $admin = User::where('email', 'hr@rworkcentral.test')->firstOrFail();

        foreach (self::DEPARTMENTS as $companyName => $departments) {
            $company = Company::where('company_name', $companyName)->firstOrFail();

            foreach ($departments as $department) {
                Department::updateOrCreate(
                    [
                        'company_id' => $company->id,
                        'department_code' => $department['code'],
                    ],
                    [
                        'admin_id' => $admin->id,
                        'department_name' => $department['name'],
                        'status' => true,
                    ],
                );
            }
        }
    }
}
