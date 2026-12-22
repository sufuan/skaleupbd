<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4 — Additive-only nullable columns for post-to-product mapping,
 * shadow reply generation toggle, customer opt-out pause, and handoff SLA
 * holding-line throttling.
 *
 * Existing orders, points, and WooCommerce tables remain completely untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('products') && ! Schema::hasColumn('products', 'post_ids')) {
            Schema::table('products', function (Blueprint $table) {
                $table->json('post_ids')->nullable()->after('aliases');
            });
        }

        if (Schema::hasTable('seller_settings') && ! Schema::hasColumn('seller_settings', 'shadow_generate_replies')) {
            Schema::table('seller_settings', function (Blueprint $table) {
                $table->boolean('shadow_generate_replies')->default(true)->after('ai_pipeline_mode');
            });
        }

        if (Schema::hasTable('conversations') && ! Schema::hasColumn('conversations', 'ai_opted_out_at')) {
            Schema::table('conversations', function (Blueprint $table) {
                $table->timestamp('ai_opted_out_at')->nullable()->after('ai_paused');
            });
        }

        if (Schema::hasTable('handoffs')) {
            Schema::table('handoffs', function (Blueprint $table) {
                if (! Schema::hasColumn('handoffs', 'last_holding_sent_at')) {
                    $table->timestamp('last_holding_sent_at')->nullable()->after('notified_at');
                }
                if (! Schema::hasColumn('handoffs', 'level5_sent_at')) {
                    $table->timestamp('level5_sent_at')->nullable()->after('last_holding_sent_at');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('handoffs')) {
            Schema::table('handoffs', function (Blueprint $table) {
                $drop = array_values(array_filter(
                    ['last_holding_sent_at', 'level5_sent_at'],
                    fn (string $col) => Schema::hasColumn('handoffs', $col)
                ));
                if ($drop !== []) {
                    $table->dropColumn($drop);
                }
            });
        }

        if (Schema::hasTable('conversations') && Schema::hasColumn('conversations', 'ai_opted_out_at')) {
            Schema::table('conversations', function (Blueprint $table) {
                $table->dropColumn('ai_opted_out_at');
            });
        }

        if (Schema::hasTable('seller_settings') && Schema::hasColumn('seller_settings', 'shadow_generate_replies')) {
            Schema::table('seller_settings', function (Blueprint $table) {
                $table->dropColumn('shadow_generate_replies');
            });
        }

        if (Schema::hasTable('products') && Schema::hasColumn('products', 'post_ids')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn('post_ids');
            });
        }
    }
};
