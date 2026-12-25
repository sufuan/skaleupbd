<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\DailyClosing;
use App\Models\FinanceAccount;
use App\Models\FinanceAdSpendSnapshot;
use App\Models\FinanceCategory;
use App\Models\FinanceSyncFailure;
use App\Models\FinanceTransaction;
use App\Models\OrderFinanceSnapshot;
use App\Services\FinanceService;
use App\Services\SettingsService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Step 1.10: Clear and reseed Finance accounts & entries for the Demo Shop ONLY.
 * Hard refuses production environment and any non-Demo Shop business.
 */
class FinanceResetDemoCommand extends Command
{
    protected $signature = 'finance:reset-demo {--business= : The Demo Shop business ID}';

    protected $description = 'Clear and reseed Finance data for the Demo Shop ONLY (refuses production and other shops)';

    public function handle(FinanceService $fin, SettingsService $settings): int
    {
        if (app()->environment('production') || config('app.env') === 'production') {
            $this->error('REFUSED: finance:reset-demo can NEVER run in production.');

            return self::FAILURE;
        }

        $businessId = (int) $this->option('business');
        if ($businessId <= 0) {
            $this->error('REFUSED: --business=<id> is required.');

            return self::FAILURE;
        }

        $business = Business::find($businessId);
        if (! $business || $business->public_id !== 'demo-shop') {
            $this->error("REFUSED: Business #{$businessId} is not the Demo Shop (public_id='demo-shop').");

            return self::FAILURE;
        }

        DB::transaction(function () use ($business, $fin, $settings) {
            $biz = $business->id;

            if (Schema::hasTable('finance_sync_failures')) {
                FinanceSyncFailure::where('business_id', $biz)->delete();
            }
            if (Schema::hasTable('order_finance_snapshots')) {
                OrderFinanceSnapshot::where('business_id', $biz)->delete();
            }
            if (Schema::hasTable('finance_ad_spend_snapshots')) {
                FinanceAdSpendSnapshot::where('business_id', $biz)->delete();
            }
            DailyClosing::where('business_id', $biz)->delete();
            FinanceTransaction::where('business_id', $biz)->delete();
            FinanceAccount::where('business_id', $biz)->delete();
            FinanceCategory::where('business_id', $biz)->delete();

            // Clear closed_through & stale account references
            $settings->set("finance.{$biz}.closed_through", null, null);
            $settings->set("finance.{$biz}.advance_account_id", null, null);

            $fin->ensureCategories($biz);

            $seedAccounts = [
                ['name' => 'Shop Cash Drawer', 'type' => 'cash', 'opening_balance' => '25000.00', 'sort' => 0],
                ['name' => 'bKash Merchant', 'type' => 'mobile', 'opening_balance' => '15000.00', 'sort' => 1],
                ['name' => 'Business Bank', 'type' => 'bank', 'opening_balance' => '50000.00', 'sort' => 2],
            ];
            foreach ($seedAccounts as $acc) {
                FinanceAccount::create(array_merge($acc, ['business_id' => $biz, 'active' => true]));
            }
        });

        $this->info("Demo Shop (#{$business->id}) finance data cleared and reseeded cleanly (3 accounts + default categories).");

        return self::SUCCESS;
    }
}
