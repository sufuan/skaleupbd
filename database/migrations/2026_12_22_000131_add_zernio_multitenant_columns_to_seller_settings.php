<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 — Per-seller Zernio self-connect feature switch (disabled by default
 * for billing safety) and stored Zernio profile id (1 seller = 1 profile).
 * Additive-only on seller_settings; orders, points, and WooCommerce untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seller_settings', function (Blueprint $table) {
            if (! Schema::hasColumn('seller_settings', 'zernio_connect_enabled')) {
                $table->boolean('zernio_connect_enabled')->default(false)->after('ai_pipeline_mode');
            }
            if (! Schema::hasColumn('seller_settings', 'zernio_profile_id')) {
                $table->string('zernio_profile_id', 80)->nullable()->after('zernio_connect_enabled');
                $table->index('zernio_profile_id', 'seller_settings_zernio_profile_idx');
            }
        });
    }

    public function down(): void
    {
        Schema::table('seller_settings', function (Blueprint $table) {
            if (Schema::hasColumn('seller_settings', 'zernio_profile_id')) {
                $table->dropIndex('seller_settings_zernio_profile_idx');
                $table->dropColumn('zernio_profile_id');
            }
            if (Schema::hasColumn('seller_settings', 'zernio_connect_enabled')) {
                $table->dropColumn('zernio_connect_enabled');
            }
        });
    }
};
