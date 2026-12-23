<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 1: Create whatsapp_notification_log table for idempotent order-update notifications.
 *
 * Lock warning: New table creation — zero lock impact on existing tables.
 * Rollback note: Schema::dropIfExists('whatsapp_notification_log') cleanly removes only this new table.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('whatsapp_notification_log')) {
            return;
        }

        Schema::create('whatsapp_notification_log', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id')->index();
            $table->unsignedBigInteger('order_id')->index();
            $table->string('status_event', 64);
            $table->unsignedBigInteger('template_id')->nullable()->index();
            $table->unsignedBigInteger('customer_id')->nullable()->index();
            $table->string('wamid', 191)->nullable()->index();
            $table->string('state', 32)->default('queued')->index();
            $table->text('skip_or_error_reason')->nullable();
            $table->timestamps();

            $table->unique(['order_id', 'status_event'], 'wa_notif_order_status_uniq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_notification_log');
    }
};
