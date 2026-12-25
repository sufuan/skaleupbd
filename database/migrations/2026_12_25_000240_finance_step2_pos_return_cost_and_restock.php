<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Finance Step 2.1 — Additive columns on pos_returns & pos_return_items
 * for closed-month return adjustments and non-restocked defective unit cost loss.
 * Lock-time: INSTANT on MySQL 8 (nullable/default columns on small tables).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pos_returns')) {
            Schema::table('pos_returns', function (Blueprint $table) {
                if (! Schema::hasColumn('pos_returns', 'closed_month_adjustment')) {
                    $table->boolean('closed_month_adjustment')->default(false)->after('credit_amount');
                }
            });
        }

        if (Schema::hasTable('pos_return_items')) {
            Schema::table('pos_return_items', function (Blueprint $table) {
                if (! Schema::hasColumn('pos_return_items', 'unit_cost')) {
                    $table->decimal('unit_cost', 12, 2)->default(0)->after('unit_price');
                }
                if (! Schema::hasColumn('pos_return_items', 'restocked')) {
                    $table->boolean('restocked')->default(true)->after('unit_cost');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('pos_return_items')) {
            Schema::table('pos_return_items', function (Blueprint $table) {
                foreach (['restocked', 'unit_cost'] as $col) {
                    if (Schema::hasColumn('pos_return_items', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('pos_returns') && Schema::hasColumn('pos_returns', 'closed_month_adjustment')) {
            Schema::table('pos_returns', function (Blueprint $table) {
                $table->dropColumn('closed_month_adjustment');
            });
        }
    }
};
