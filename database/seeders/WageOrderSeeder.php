<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Regional minimum wage orders (RTWPB) for the regions of RWEB's work
 * locations: NCR (Pasig) and Region XI (Davao).
 *
 * ⚠ VERIFY BEFORE PAYROLL USE
 *   The rates below were written from memory and may be outdated or wrong.
 *   Check each one against the official wage order (nwpc.dole.gov.ph ›
 *   Regional Wage Orders) before publishing.
 *
 *   'publish' => true   seeded as published: used by Regional Rates, the
 *                       wizard's "Current" minimum and wage compliance
 *   'publish' => false  seeded as a draft: open it in Compensation › Wage
 *                       Order History, check the rates, then publish it
 *
 * This seeder only records wage orders. It never changes an employee's
 * salary: salary changes still go through New Minimum Wage › Wage Adjustments.
 *
 * Re-running is safe: wage orders are matched by order number.
 */
class WageOrderSeeder extends Seeder
{
    /**
     * Oldest first per region (the previous minimum is taken from the order before).
     * Classification keys: non_agriculture, agriculture_plantation,
     * agriculture_non_plantation, retail_service, other.
     */
    private const ORDERS = [
        // ---------------- NCR (Pasig) ----------------
        [
            'region_code' => 'NCR',
            'order_no' => 'NCR-25',
            'title' => 'NCR Minimum Wage Adjustment (Wage Order No. NCR-25)',
            'effective_date' => '2024-07-17',
            'publish' => true,
            'rates' => [
                'non_agriculture' => 645.00,
                'retail_service' => 608.00, // retail/service ≤15 workers, manufacturing <10 workers
            ],
        ],
        [
            'region_code' => 'NCR',
            'order_no' => 'NCR-26',
            'title' => 'NCR Minimum Wage Adjustment (Wage Order No. NCR-26)',
            'effective_date' => '2025-07-17',
            'publish' => true,
            'rates' => [
                'non_agriculture' => 695.00,
                'retail_service' => 658.00,
            ],
        ],

        // ---------------- Region XI (Davao) ----------------
        // Not sure of these: seeded as DRAFTS. Replace the rates and dates with
        // the official ones (or edit them in Wage Order History), then publish.
        [
            'region_code' => 'XI',
            'order_no' => 'RB XI-23',
            'title' => 'Davao Region Minimum Wage Adjustment (Wage Order No. RB XI-23)',
            'effective_date' => '2025-01-01',
            'publish' => false,
            'rates' => [
                'non_agriculture' => 510.00, // RWEB's Davao location is Non-Agriculture
            ],
        ],
    ];

    public function run(): void
    {
        $adminId = DB::table('users')->orderBy('id')->value('id');
        $created = 0;
        $updated = 0;
        $drafts = [];

        foreach (self::ORDERS as $order) {
            DB::transaction(function () use ($order, $adminId, &$created, &$updated, &$drafts) {
                $existing = DB::table('wage_orders')->where('order_no', $order['order_no'])->first();
                $status = $order['publish'] ? 'published' : 'draft';

                // Never turn a wage order HR already published back into a draft
                if ($existing && $existing->status === 'published') {
                    $status = 'published';
                }

                $values = [
                    'region_code' => $order['region_code'],
                    'title' => $order['title'],
                    'effective_date' => $order['effective_date'],
                    'issued_date' => null,
                    'published_date' => $status === 'published' ? ($existing->published_date ?? now()->toDateString()) : null,
                    'status' => $status,
                    'source' => 'RTWPB '.$order['region_code'],
                    'remarks' => 'Seeded by WageOrderSeeder. Verify the rates against the official wage order.',
                    'created_by' => $existing->created_by ?? $adminId,
                    'updated_at' => now(),
                ];

                if ($existing) {
                    DB::table('wage_orders')->where('id', $existing->id)->update($values);
                    $id = $existing->id;
                    $updated++;
                } else {
                    $id = DB::table('wage_orders')->insertGetId($values + ['order_no' => $order['order_no'], 'created_at' => now()]);
                    $created++;
                }

                foreach ($order['rates'] as $classification => $rate) {
                    DB::table('wage_order_rates')->updateOrInsert(
                        ['wage_order_id' => $id, 'classification' => $classification],
                        [
                            'daily_rate' => $rate,
                            'cola' => 0,
                            'previous_rate' => $this->previousRate($order['region_code'], $classification, $order['effective_date'], $id),
                            'notes' => null,
                            'updated_at' => now(),
                            'created_at' => now(),
                        ],
                    );
                }

                if ($status === 'draft') {
                    $drafts[] = $order['order_no'];
                }
            });
        }

        $this->command?->info("Wage orders seeded: {$created} created, {$updated} updated.");

        if ($drafts) {
            $this->command?->warn('Saved as DRAFT (verify the rates, then publish in Compensation › Wage Order History): '.implode(', ', $drafts));
        }

        $this->command?->warn('Check every seeded rate against the official wage order before running payroll.');
    }

    /** Minimum of the same region and classification from the wage order before this date. */
    private function previousRate(string $region, string $classification, string $date, int $exceptId): ?float
    {
        $rate = DB::table('wage_order_rates')
            ->join('wage_orders', 'wage_orders.id', '=', 'wage_order_rates.wage_order_id')
            ->where('wage_orders.region_code', $region)
            ->where('wage_orders.id', '!=', $exceptId)
            ->where('wage_orders.status', '!=', 'cancelled')
            ->where('wage_orders.effective_date', '<', $date)
            ->where('wage_order_rates.classification', $classification)
            ->orderByDesc('wage_orders.effective_date')
            ->value('wage_order_rates.daily_rate');

        return $rate === null ? null : (float) $rate;
    }
}