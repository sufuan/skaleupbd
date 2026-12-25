<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Finance Step 1.5 — Additive, guarded schema upgrades for accounting-grade ledger engine.
 *
 * Lock-time notes (MySQL 8 / cPanel):
 * - Adding nullable columns to `finance_accounts`, `purchase_payments`, `finance_categories`:
 *   ALGORITHM=INSTANT on MySQL 8 (sub-second, zero table copy).
 * - Creating new tables (`order_finance_snapshots`, `finance_sync_failures`,
 *   `finance_ad_spend_snapshots`): zero lock on existing tables.
 * - Changing FK `finance_transactions.account_id` from CASCADE to RESTRICT:
 *   Metadata-only FK recreate on InnoDB (<1s on simulation; on production with >100k rows
 *   run during low-traffic window). SQLite tests enforce restrict in application layer and
 *   preserve schema cleanly without dropping/recreating the table.
 */
return new class extends Migration
{
    public function up(): void
    {
        // 1. finance_accounts: bank / mobile-wallet metadata + active flag guard
        if (Schema::hasTable('finance_accounts')) {
            Schema::table('finance_accounts', function (Blueprint $table) {
                if (! Schema::hasColumn('finance_accounts', 'bank_name')) {
                    $table->string('bank_name', 120)->nullable()->after('type');
                }
                if (! Schema::hasColumn('finance_accounts', 'account_number')) {
                    $table->string('account_number', 80)->nullable()->after('bank_name');
                }
                if (! Schema::hasColumn('finance_accounts', 'branch_name')) {
                    $table->string('branch_name', 120)->nullable()->after('account_number');
                }
                if (! Schema::hasColumn('finance_accounts', 'routing_number')) {
                    $table->string('routing_number', 60)->nullable()->after('branch_name');
                }
                if (! Schema::hasColumn('finance_accounts', 'note')) {
                    $table->string('note', 300)->nullable()->after('routing_number');
                }
                if (! Schema::hasColumn('finance_accounts', 'active')) {
                    $table->boolean('active')->default(true)->after('opening_balance');
                }
            });
        }

        // 2. order_finance_snapshots: immutable per-order courier charge snapshot
        if (! Schema::hasTable('order_finance_snapshots')) {
            Schema::create('order_finance_snapshots', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('business_id');
                $table->unsignedBigInteger('order_id')->unique();
                $table->unsignedBigInteger('courier_method_id')->nullable();
                $table->string('courier', 80)->nullable();
                $table->decimal('committed_courier_charge', 14, 2)->default(0);
                $table->decimal('committed_return_charge', 14, 2)->nullable();
                $table->decimal('cod_fee', 14, 2)->default(0);
                $table->timestamp('snapshot_at')->nullable();
                $table->string('source', 32)->default('booking'); // booking|delivery|return|settlement|backfill
                $table->timestamps();

                $table->index(['business_id', 'snapshot_at'], 'ofs_biz_snap_idx');
                $table->index(['business_id', 'courier_method_id'], 'ofs_biz_cm_idx');
            });
        }

        // 3. purchase_payments: store true Finance account_id & note for vouchers
        if (Schema::hasTable('purchase_payments')) {
            Schema::table('purchase_payments', function (Blueprint $table) {
                if (! Schema::hasColumn('purchase_payments', 'account_id')) {
                    $table->unsignedBigInteger('account_id')->nullable()->after('finance_entry_id');
                    $table->index('account_id', 'pp_account_idx');
                }
                if (! Schema::hasColumn('purchase_payments', 'note')) {
                    $table->string('note', 300)->nullable()->after('account_id');
                }
            });
        }

        // 4. finance_sync_failures: visible, retryable ledger sync errors (replaces silent catch-all)
        if (! Schema::hasTable('finance_sync_failures')) {
            Schema::create('finance_sync_failures', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('business_id');
                $table->string('event_type', 60); // order_advance|order_cod|courier_payment|pos_sale|warranty_refund
                $table->string('reference_type', 60); // order|courier_payment|pos_payment|warranty_claim
                $table->unsignedBigInteger('reference_id');
                $table->string('reason', 60); // month_locked|account_inactive|db_error|other
                $table->string('error_excerpt', 500)->nullable();
                $table->unsignedInteger('attempts')->default(1);
                $table->timestamp('last_retried_at')->nullable();
                $table->timestamp('resolved_at')->nullable();
                $table->timestamps();

                $table->index(['business_id', 'resolved_at'], 'fsf_biz_res_idx');
                $table->index(['business_id', 'reference_type', 'reference_id'], 'fsf_biz_ref_idx');
            });
        }

        // 5. finance_ad_spend_snapshots: per-day locked FX rate & >90d Meta spend archive
        if (! Schema::hasTable('finance_ad_spend_snapshots')) {
            Schema::create('finance_ad_spend_snapshots', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('business_id');
                $table->string('platform', 32)->default('meta');
                $table->date('spend_date');
                $table->decimal('usd_amount', 14, 4)->default(0);
                $table->decimal('fx_rate_bdt', 12, 4)->default(0);
                $table->decimal('bdt_amount', 14, 2)->default(0);
                $table->timestamps();

                $table->unique(['business_id', 'platform', 'spend_date'], 'fass_biz_plat_date_uq');
                $table->index(['business_id', 'spend_date'], 'fass_biz_date_idx');
            });
        }

        // 6. finance_categories: stable system_key so renaming categories never breaks Payroll/Ads/P&L
        if (Schema::hasTable('finance_categories')) {
            Schema::table('finance_categories', function (Blueprint $table) {
                if (! Schema::hasColumn('finance_categories', 'system_key')) {
                    $table->string('system_key', 40)->nullable()->after('kind');
                    $table->index(['business_id', 'system_key'], 'fc_biz_syskey_idx');
                }
            });

            // Backfill known default category keys safely (non-destructive)
            $keyMap = [
                'বিক্রি' => 'sales',
                'অন্য আয়' => 'other_income',
                'Ad' => 'ads',
                'Packaging' => 'packaging',
                'Courier' => 'courier',
                'ভাড়া' => 'rent',
                'Internet' => 'internet',
                'বেতন' => 'salary',
                'Return ক্ষতি' => 'return_loss',
                'অন্যান্য' => 'other',
            ];
            foreach ($keyMap as $name => $sysKey) {
                DB::table('finance_categories')
                    ->where('name', $name)
                    ->whereNull('system_key')
                    ->update(['system_key' => $sysKey]);
            }
        }

        // 7. Replace cascade-on-delete FK on finance_transactions.account_id with restrict-on-delete (MySQL)
        if (Schema::hasTable('finance_transactions') && DB::getDriverName() === 'mysql') {
            $fkName = DB::table('information_schema.KEY_COLUMN_USAGE')
                ->whereRaw('TABLE_SCHEMA = DATABASE()')
                ->where('TABLE_NAME', 'finance_transactions')
                ->where('COLUMN_NAME', 'account_id')
                ->whereNotNull('REFERENCED_TABLE_NAME')
                ->value('CONSTRAINT_NAME');

            if ($fkName) {
                Schema::table('finance_transactions', function (Blueprint $table) use ($fkName) {
                    $table->dropForeign($fkName);
                    $table->foreign('account_id', 'finance_transactions_account_id_restrict_fk')
                        ->references('id')
                        ->on('finance_accounts')
                        ->restrictOnDelete();
                });
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('finance_transactions') && DB::getDriverName() === 'mysql') {
            $fkName = DB::table('information_schema.KEY_COLUMN_USAGE')
                ->whereRaw('TABLE_SCHEMA = DATABASE()')
                ->where('TABLE_NAME', 'finance_transactions')
                ->where('COLUMN_NAME', 'account_id')
                ->whereNotNull('REFERENCED_TABLE_NAME')
                ->value('CONSTRAINT_NAME');

            if ($fkName) {
                Schema::table('finance_transactions', function (Blueprint $table) use ($fkName) {
                    $table->dropForeign($fkName);
                    $table->foreign('account_id')
                        ->references('id')
                        ->on('finance_accounts')
                        ->cascadeOnDelete();
                });
            }
        }

        if (Schema::hasTable('finance_categories') && Schema::hasColumn('finance_categories', 'system_key')) {
            Schema::table('finance_categories', function (Blueprint $table) {
                $table->dropIndex('fc_biz_syskey_idx');
                $table->dropColumn('system_key');
            });
        }

        Schema::dropIfExists('finance_ad_spend_snapshots');
        Schema::dropIfExists('finance_sync_failures');

        if (Schema::hasTable('purchase_payments')) {
            Schema::table('purchase_payments', function (Blueprint $table) {
                if (Schema::hasColumn('purchase_payments', 'note')) {
                    $table->dropColumn('note');
                }
                if (Schema::hasColumn('purchase_payments', 'account_id')) {
                    $table->dropIndex('pp_account_idx');
                    $table->dropColumn('account_id');
                }
            });
        }

        Schema::dropIfExists('order_finance_snapshots');

        if (Schema::hasTable('finance_accounts')) {
            Schema::table('finance_accounts', function (Blueprint $table) {
                foreach (['note', 'routing_number', 'branch_name', 'account_number', 'bank_name'] as $col) {
                    if (Schema::hasColumn('finance_accounts', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
