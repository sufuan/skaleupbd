<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 1: Additive WhatsApp columns on customers and seller_settings.
 *
 * Lock warning: Instant metadata-only ADD COLUMN on MySQL 8+ (InnoDB ALGORITHM=INSTANT
 * for nullable/default columns); safe for online deploy.
 * Rollback note: Drops only the four additive columns if present.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('customers')) {
            Schema::table('customers', function (Blueprint $table) {
                if (! Schema::hasColumn('customers', 'whatsapp_opt_in_at')) {
                    $table->timestamp('whatsapp_opt_in_at')->nullable();
                }
                if (! Schema::hasColumn('customers', 'whatsapp_opt_in_source')) {
                    $table->string('whatsapp_opt_in_source', 64)->nullable();
                }
            });
        }

        if (Schema::hasTable('seller_settings')) {
            Schema::table('seller_settings', function (Blueprint $table) {
                if (! Schema::hasColumn('seller_settings', 'whatsapp_direct_enabled')) {
                    $table->boolean('whatsapp_direct_enabled')->default(false);
                }
                if (! Schema::hasColumn('seller_settings', 'whatsapp_order_updates_enabled')) {
                    $table->boolean('whatsapp_order_updates_enabled')->default(false);
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('customers')) {
            Schema::table('customers', function (Blueprint $table) {
                $drop = array_values(array_filter([
                    Schema::hasColumn('customers', 'whatsapp_opt_in_at') ? 'whatsapp_opt_in_at' : null,
                    Schema::hasColumn('customers', 'whatsapp_opt_in_source') ? 'whatsapp_opt_in_source' : null,
                ]));
                if ($drop !== []) {
                    $table->dropColumn($drop);
                }
            });
        }

        if (Schema::hasTable('seller_settings')) {
            Schema::table('seller_settings', function (Blueprint $table) {
                $drop = array_values(array_filter([
                    Schema::hasColumn('seller_settings', 'whatsapp_direct_enabled') ? 'whatsapp_direct_enabled' : null,
                    Schema::hasColumn('seller_settings', 'whatsapp_order_updates_enabled') ? 'whatsapp_order_updates_enabled' : null,
                ]));
                if ($drop !== []) {
                    $table->dropColumn($drop);
                }
            });
        }
    }
};
