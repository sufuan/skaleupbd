<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner's standing no-filter rule (2026-12-09): every WooCommerce order
 * is imported whatever its status, and a status change on the store
 * must sync here. external_orders therefore gains last_seen_status —
 * the raw WooCommerce status string the store currently reports for
 * the order, refreshed on every create and every update. It is NOT
 * last_pushed_status: that column is the write-back bookkeeping (the
 * Woo status WE last pushed TO the store, compared by the echo guard)
 * and keeps its own meaning.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('external_orders') && ! Schema::hasColumn('external_orders', 'last_seen_status')) {
            Schema::table('external_orders', function (Blueprint $table) {
                $table->string('last_seen_status', 64)->nullable()->after('last_pushed_status');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('external_orders') && Schema::hasColumn('external_orders', 'last_seen_status')) {
            Schema::table('external_orders', function (Blueprint $table) {
                $table->dropColumn('last_seen_status');
            });
        }
    }
};
