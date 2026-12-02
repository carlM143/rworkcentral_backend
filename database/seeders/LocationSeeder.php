<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Location;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;

/**
 * Independent work locations (Admin › Locations) with their minimum wage region,
 * then the companies linked to each of them (company_location).
 */
class LocationSeeder extends Seeder
{
    private const LOCATIONS = [
        ['location_name' => 'Pasig', 'city' => 'Pasig City', 'province' => 'Metro Manila', 'region_code' => 'NCR'],
        ['location_name' => 'Elrio', 'city' => 'Davao City', 'province' => 'Davao del Sur', 'region_code' => 'XI'],
    ];

    /** Company => location names it operates in. */
    private const COMPANY_LOCATIONS = [
        CompanySeeder::RWEB => ['Pasig', 'Elrio'],
        CompanySeeder::AIRPRO => ['Elrio'],
    ];

    public function run(): void
    {
        $hasWageRegion = Schema::hasColumn('locations', 'region_code');

        $locations = collect(self::LOCATIONS)->mapWithKeys(fn (array $location) => [
            $location['location_name'] => Location::updateOrCreate(
                ['location_name' => $location['location_name'], 'city' => $location['city']],
                [
                    'province' => $location['province'],
                    'status' => true,
                    ...($hasWageRegion ? [
                        'region_code' => $location['region_code'],
                        'wage_classification' => 'non_agriculture',
                    ] : []),
                ],
            ),
        ]);

        foreach (self::COMPANY_LOCATIONS as $companyName => $names) {
            Company::where('company_name', $companyName)->firstOrFail()
                ->locations()
                ->syncWithoutDetaching(collect($names)->map(fn ($name) => $locations[$name]->id)->all());
        }
    }
}
