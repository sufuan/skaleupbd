<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner order 2026-12-09: at connect time the seller chooses how many
 * days of old WooCommerce orders to bring into the dashboard (24 hours /
 * 7 days / 30 days / none) so their books reconcile from day one. These
 * columns carry that choice and the import's progress on the connection
 * row. woo_history_status stays null until the seller has answered the
 * wizard, which is exactly what makes the Connect page ask once — and
 * only once — per connection.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('integration_connections', function (Blueprint $table) {
            $table->unsignedSmallInteger('woo_history_days')->nullable()->after('woo_orders_cursor');
            $table->string('woo_history_status', 20)->nullable()->after('woo_history_days');
            $table->unsignedInteger('woo_history_count')->default(0)->after('woo_history_status');
            $table->timestamp('woo_history_at')->nullable()->after('woo_history_count');
        });
    }

    public function down(): void
    {
        Schema::table('integration_connections', function (Blueprint $table) {
            $table->dropColumn(['woo_history_days', 'woo_history_status', 'woo_history_count', 'woo_history_at']);
        });
    }
};
