<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('seller_settings')) {
            Schema::table('seller_settings', function (Blueprint $table) {
                if (! Schema::hasColumn('seller_settings', 'ai_disclosure_enabled')) {
                    $table->boolean('ai_disclosure_enabled')->default(false)->after('handoff_sla_minutes');
                }
                if (! Schema::hasColumn('seller_settings', 'daily_llm_cap')) {
                    $table->unsignedInteger('daily_llm_cap')->nullable()->after('ai_disclosure_enabled');
                }
                if (! Schema::hasColumn('seller_settings', 'channel_modes_json')) {
                    $table->json('channel_modes_json')->nullable()->after('ai_mode');
                }
            });
        }

        if (Schema::hasTable('conversations') && ! Schema::hasColumn('conversations', 'ai_mode_override')) {
            Schema::table('conversations', function (Blueprint $table) {
                $table->string('ai_mode_override', 20)->nullable()->after('ai_paused');
            });
        }

        if (Schema::hasTable('ai_rule_proposals') && ! Schema::hasColumn('ai_rule_proposals', 'dismissed_at')) {
            Schema::table('ai_rule_proposals', function (Blueprint $table) {
                $table->timestamp('dismissed_at')->nullable()->after('status');
            });
        }

        if (! Schema::hasTable('ai_audit_logs')) {
            Schema::create('ai_audit_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('business_id')->nullable()->index();
                $table->unsignedBigInteger('actor_user_id')->nullable()->index();
                $table->string('actor_name', 120)->nullable();
                $table->string('action', 64)->index();
                $table->string('target_type', 60)->nullable();
                $table->unsignedBigInteger('target_id')->nullable();
                $table->text('from_value')->nullable();
                $table->text('to_value')->nullable();
                $table->json('meta_json')->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['business_id', 'action', 'created_at'], 'idx_ai_audit_biz_action_at');
            });
        }

        if (! Schema::hasTable('data_deletion_requests')) {
            Schema::create('data_deletion_requests', function (Blueprint $table) {
                $table->id();
                $table->string('provider', 30)->default('meta');
                $table->string('confirmation_code', 64)->unique();
                $table->string('request_hash', 64)->nullable()->unique();
                $table->string('external_user_id', 120)->nullable()->index();
                $table->unsignedBigInteger('business_id')->nullable()->index();
                $table->unsignedBigInteger('customer_id')->nullable()->index();
                $table->string('status', 30)->default('completed');
                $table->json('summary_json')->nullable();
                $table->timestamp('requested_at')->useCurrent();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('data_deletion_requests');
        Schema::dropIfExists('ai_audit_logs');

        if (Schema::hasTable('ai_rule_proposals') && Schema::hasColumn('ai_rule_proposals', 'dismissed_at')) {
            Schema::table('ai_rule_proposals', function (Blueprint $table) {
                $table->dropColumn('dismissed_at');
            });
        }

        if (Schema::hasTable('conversations') && Schema::hasColumn('conversations', 'ai_mode_override')) {
            Schema::table('conversations', function (Blueprint $table) {
                $table->dropColumn('ai_mode_override');
            });
        }

        if (Schema::hasTable('seller_settings')) {
            Schema::table('seller_settings', function (Blueprint $table) {
                $cols = array_values(array_filter(
                    ['ai_disclosure_enabled', 'daily_llm_cap', 'channel_modes_json'],
                    fn (string $c) => Schema::hasColumn('seller_settings', $c)
                ));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
