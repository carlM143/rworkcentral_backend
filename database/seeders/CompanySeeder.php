<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Companies under the mother company (RBDB).
 * The first one is the main company: payroll and holiday screens use it until they are company-aware.
 */
class CompanySeeder extends Seeder
{
    public const RWEB = 'RWEB SOLUTIONS CORP.';
    public const AIRPRO = 'AIRPRO SYSTEM';

    public function run(): void
    {
        $admin = User::where('email', 'admin@rworkcentral.test')->firstOrFail();

        // Order matters: RWEB is created first so it is the main company
        foreach ([self::RWEB, self::AIRPRO] as $name) {
            Company::updateOrCreate(
                ['company_name' => $name],
                [
                    'admin_id' => $admin->id,
                    'status' => true,
                ],
            );
        }
    }
}
