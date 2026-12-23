<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 1: Create whatsapp_accounts table for seller-owned Meta WhatsApp Cloud API credentials.
 *
 * Lock warning: New table creation — zero lock impact on existing tables.
 * Rollback note: Schema::dropIfExists('whatsapp_accounts') cleanly removes only this new table.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('whatsapp_accounts')) {
            return;
        }

        Schema::create('whatsapp_accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id')->index();
            $table->unsignedBigInteger('channel_connection_id')->nullable()->index();
            $table->string('app_id', 64)->nullable();
            $table->string('waba_id', 64)->index();
            $table->string('phone_number_id', 64)->unique();
            $table->string('display_phone_number', 32)->nullable();
            $table->string('verified_name', 191)->nullable();
            $table->string('quality_rating', 32)->nullable();
            $table->string('messaging_limit_tier', 64)->nullable();
            $table->text('access_token_enc');
            $table->text('app_secret_enc');
            $table->text('verify_token_enc');
            $table->string('webhook_key', 80)->unique();
            $table->string('status', 32)->default('pending')->index();
            $table->timestamp('token_last_checked_at')->nullable();
            $table->string('token_status', 64)->nullable();
            $table->timestamp('app_subscribed_at')->nullable();
            $table->timestamp('last_webhook_at')->nullable();
            $table->unsignedBigInteger('connected_by')->nullable();
            $table->timestamp('disconnected_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_accounts');
    }
};
