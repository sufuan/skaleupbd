<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ai_follow_ups')) {
            Schema::create('ai_follow_ups', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('business_id')->index();
                $table->unsignedBigInteger('conversation_id')->index();
                $table->unsignedBigInteger('customer_id')->nullable()->index();
                $table->string('channel', 30)->default('facebook');
                $table->unsignedBigInteger('product_id')->nullable()->index();
                $table->unsignedBigInteger('order_id')->nullable()->index();

                $table->string('trigger_type', 50);
                $table->string('trigger_reference', 120)->nullable();
                $table->string('trigger_reason', 255)->nullable();
                $table->unsignedTinyInteger('step_number')->default(1);
                $table->string('idempotency_key', 160)->unique();

                $table->timestamp('scheduled_at')->index();
                $table->string('timezone', 64)->default('Asia/Dhaka');
                $table->timestamp('processed_at')->nullable();
                $table->timestamp('sent_at')->nullable();

                // pending | processing | generated | sent | delivered | failed | cancelled | suppressed | blocked
                $table->string('status', 30)->default('pending')->index();
                $table->unsignedTinyInteger('attempt_count')->default(0);
                $table->unsignedTinyInteger('max_attempts')->default(3);
                $table->timestamp('next_retry_at')->nullable()->index();

                $table->text('message_content')->nullable();
                $table->string('message_hash', 64)->nullable()->index();
                $table->unsignedBigInteger('chat_message_id')->nullable()->index();
                $table->string('provider_message_id', 191)->nullable();
                // queued | provider_accepted | sent | delivered | read | draft_only | failed
                $table->string('delivery_status', 30)->nullable();

                $table->string('suppression_reason', 120)->nullable();
                $table->string('cancellation_reason', 120)->nullable();
                $table->text('last_error')->nullable();
                $table->json('context_snapshot_json')->nullable();
                $table->timestamps();

                $table->index(['business_id', 'status', 'scheduled_at'], 'ai_fu_biz_status_sched_idx');
                $table->index(['business_id', 'conversation_id', 'status'], 'ai_fu_biz_conv_status_idx');
                $table->index(['business_id', 'customer_id', 'created_at'], 'ai_fu_biz_cust_created_idx');
                $table->index(['business_id', 'created_at'], 'ai_fu_biz_created_idx');
            });
        }

        if (Schema::hasTable('seller_settings') && ! Schema::hasColumn('seller_settings', 'follow_up_settings_json')) {
            Schema::table('seller_settings', function (Blueprint $table) {
                $table->json('follow_up_settings_json')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('seller_settings') && Schema::hasColumn('seller_settings', 'follow_up_settings_json')) {
            Schema::table('seller_settings', function (Blueprint $table) {
                $table->dropColumn('follow_up_settings_json');
            });
        }

        Schema::dropIfExists('ai_follow_ups');
    }
};
