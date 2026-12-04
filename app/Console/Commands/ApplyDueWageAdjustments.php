<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\Admin\SalaryAdjustmentController;
use App\Models\SalaryAdjustment;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Applies approved wage adjustments whose effective date has arrived,
 * so Salary Rates (salary_setups.basic_salary) use the new salary.
 *
 *   php artisan wage-adjustments:apply-due
 *
 * Scheduled daily in routes/console.php. Uses the same rules as the
 * Apply button (SalaryAdjustmentController::apply), recorded as applied
 * by the user who approved it.
 */
class ApplyDueWageAdjustments extends Command
{
    protected $signature = 'wage-adjustments:apply-due';

    protected $description = 'Apply approved wage adjustments whose effective date has arrived';

    public function handle(SalaryAdjustmentController $controller): int
    {
        $items = SalaryAdjustment::query()
            ->whereNotNull('wage_order_id')
            ->where('status', 'approved')
            ->whereDate('effective_date', '<=', today())
            ->orderBy('id')
            ->get();

        if ($items->isEmpty()) {
            $this->info('No approved wage adjustment is due.');
            return self::SUCCESS;
        }

        $applied = 0;

        foreach ($items as $item) {
            $user = User::find($item->approved_by);
            if (!$user) {
                $this->warn("#{$item->id}: approver not found, skipped.");
                continue;
            }

            $request = Request::create('/', 'PATCH');
            $request->setUserResolver(fn () => $user);

            try {
                $controller->apply($request, $item);
                $applied++;
            } catch (HttpExceptionInterface $e) {
                $this->warn("#{$item->id}: {$e->getMessage()}");
            } catch (Throwable $e) {
                report($e);
                $this->warn("#{$item->id}: unexpected error.");
            }
        }

        $this->info("{$applied} of {$items->count()} wage adjustment(s) applied.");

        return self::SUCCESS;
    }
}
