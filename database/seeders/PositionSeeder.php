<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Department;
use App\Models\Position;
use Illuminate\Database\Seeder;

/**
 * Positions per department of RWEB SOLUTIONS CORP. (Admin › Departments › Positions).
 */
class PositionSeeder extends Seeder
{
    private const POSITIONS = [
        'DM' => [
            ['name' => 'Asst. Graphic Designer Supervisor', 'description' => 'Assists in supervising graphic design work and designers.'],
            ['name' => 'Content Writer', 'description' => 'Writes and edits web, marketing and social media content.'],
            ['name' => 'Graphic Designer', 'description' => 'Creates visual designs for digital and print materials.'],
            ['name' => 'Supervisor', 'description' => 'Digital marketing supervisor'],
        ],

        'ECT' => [
            ['name' => 'General Manager', 'description' => 'Leads the company and oversees all departments and operations.'],
        ],

        'FAD' => [
            ['name' => 'Senior Accounting Staff', 'description' => 'Handles accounting records, payables, receivables and reports.'],
        ],

        'OPS' => [
            ['name' => 'Asst. Supervisor - Web Dev', 'description' => 'Assists in supervising the web development team and its deliverables.'],
            ['name' => 'Full Stack Developer', 'description' => 'Builds and maintains both front-end and back-end parts of web applications.'],
            ['name' => 'Junior Technical Lead', 'description' => 'Leads development tasks and supports the senior technical lead.'],
            ['name' => 'Operations Supervisor', 'description' => 'Supervises daily operations, schedules and service quality of the team.'],
            ['name' => 'Project Manager', 'description' => 'Plans and manages client projects, timelines and deliverables.'],
            ['name' => 'Senior Technical Lead', 'description' => 'Leads technical planning and guides developers on complex projects.'],
            ['name' => 'Software Developer', 'description' => 'Designs, develops, and maintains software applications.'],
            ['name' => 'Systems Developer', 'description' => 'Develops and maintains internal and client systems.'],
            ['name' => 'UI/UX & System Designer', 'description' => 'Designs user interfaces and system workflows for operations.'],
            ['name' => 'UI/UX Designer', 'description' => 'Designs user interfaces and improves the experience of web applications.'],
            ['name' => 'Web Developer', 'description' => 'Develops and maintains company websites and web applications.'],
            ['name' => 'Web Development Manager', 'description' => 'Leads web development projects and coordinates the development team.'],
        ],

        'SM' => [
            ['name' => 'Asst. Sales Supervisor', 'description' => 'Assists in supervising sales activities and client accounts.'],
        ],
    ];

    public function run(): void
    {
        $company = Company::where('company_name', CompanySeeder::RWEB)->firstOrFail();

        foreach (self::POSITIONS as $departmentCode => $positions) {
            $department = Department::where('company_id', $company->id)
                ->where('department_code', $departmentCode)
                ->firstOrFail();

            foreach ($positions as $position) {
                Position::updateOrCreate(
                    [
                        'department_id' => $department->id,
                        'position' => $position['name'],
                    ],
                    [
                        'description' => $position['description'],
                        'status' => true,
                    ]
                );
            }
        }
    }
}
