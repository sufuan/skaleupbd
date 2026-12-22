<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1 — Additive nullable columns and missing composite indexes on
 * existing messaging/AI tables. Zero destructive edits; orders, points,
 * and WooCommerce tables are intentionally untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            if (! Schema::hasColumn('conversations', 'customer_id')) {
                $table->unsignedBigInteger('customer_id')->nullable()->after('business_id');
            }
            if (! Schema::hasColumn('conversations', 'last_ai_run_id')) {
                $table->unsignedBigInteger('last_ai_run_id')->nullable()->after('product_id');
            }
            if (! Schema::hasColumn('conversations', 'handoff_reason')) {
                $table->string('handoff_reason', 60)->nullable()->after('needs_human');
            }

            $table->index(['business_id', 'channel', 'external_id'], 'conversations_biz_ch_ext_idx');
            $table->index(['business_id', 'last_message_at'], 'conversations_biz_last_msg_idx');
            $table->index(['business_id', 'needs_human'], 'conversations_biz_needs_human_idx');
        });

        Schema::table('chat_messages', function (Blueprint $table) {
            if (! Schema::hasColumn('chat_messages', 'normalized_text')) {
                $table->text('normalized_text')->nullable()->after('body');
            }
            if (! Schema::hasColumn('chat_messages', 'ai_run_id')) {
                $table->unsignedBigInteger('ai_run_id')->nullable()->after('ai_rule_id');
            }
            if (! Schema::hasColumn('chat_messages', 'delivery_status')) {
                $table->string('delivery_status', 30)->nullable()->after('status');
            }

            $table->index(['conversation_id', 'direction', 'id'], 'chat_messages_conv_dir_id_idx');
            $table->index(['business_id', 'status'], 'chat_messages_biz_status_idx');
        });

        Schema::table('comments', function (Blueprint $table) {
            $table->index(['business_id', 'external_id'], 'comments_biz_ext_idx');
        });

        Schema::table('channel_connections', function (Blueprint $table) {
            if (! Schema::hasColumn('channel_connections', 'token_expires_at')) {
                $table->timestamp('token_expires_at')->nullable()->after('last_checked_at');
            }
            if (! Schema::hasColumn('channel_connections', 'scopes_json')) {
                $table->json('scopes_json')->nullable()->after('token_expires_at');
            }
            if (! Schema::hasColumn('channel_connections', 'disconnected_at')) {
                $table->timestamp('disconnected_at')->nullable()->after('scopes_json');
            }
            if (! Schema::hasColumn('channel_connections', 'zernio_delete_after_at')) {
                $table->timestamp('zernio_delete_after_at')->nullable()->after('disconnected_at');
            }
            if (! Schema::hasColumn('channel_connections', 'last_health_check_at')) {
                $table->timestamp('last_health_check_at')->nullable()->after('zernio_delete_after_at');
            }

            $table->index(['status', 'zernio_delete_after_at'], 'channel_conn_status_del_idx');
        });

        Schema::table('ai_activity', function (Blueprint $table) {
            $table->index(['business_id', 'created_at'], 'ai_activity_biz_created_idx');
            $table->index(['conversation_id', 'id'], 'ai_activity_conv_id_idx');
        });

        Schema::table('ai_rules', function (Blueprint $table) {
            $table->index(['business_id', 'active', 'trigger_type'], 'ai_rules_biz_active_type_idx');
        });

        Schema::table('ai_rule_proposals', function (Blueprint $table) {
            if (! Schema::hasColumn('ai_rule_proposals', 'pattern_key')) {
                $table->string('pattern_key', 120)->nullable()->after('status');
            }
            $table->index(['business_id', 'status', 'pattern_key'], 'ai_proposals_biz_status_key_idx');
        });
    }

    public function down(): void
    {
        Schema::table('ai_rule_proposals', function (Blueprint $table) {
            $table->dropIndex('ai_proposals_biz_status_key_idx');
            if (Schema::hasColumn('ai_rule_proposals', 'pattern_key')) {
                $table->dropColumn('pattern_key');
            }
        });

        Schema::table('ai_rules', function (Blueprint $table) {
            $table->dropIndex('ai_rules_biz_active_type_idx');
        });

        Schema::table('ai_activity', function (Blueprint $table) {
            $table->dropIndex('ai_activity_biz_created_idx');
            $table->dropIndex('ai_activity_conv_id_idx');
        });

        Schema::table('channel_connections', function (Blueprint $table) {
            $table->dropIndex('channel_conn_status_del_idx');
            foreach (['token_expires_at', 'scopes_json', 'disconnected_at', 'zernio_delete_after_at', 'last_health_check_at'] as $col) {
                if (Schema::hasColumn('channel_connections', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::table('comments', function (Blueprint $table) {
            $table->dropIndex('comments_biz_ext_idx');
        });

        Schema::table('chat_messages', function (Blueprint $table) {
            $table->dropIndex('chat_messages_conv_dir_id_idx');
            $table->dropIndex('chat_messages_biz_status_idx');
            foreach (['normalized_text', 'ai_run_id', 'delivery_status'] as $col) {
                if (Schema::hasColumn('chat_messages', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex('conversations_biz_ch_ext_idx');
            $table->dropIndex('conversations_biz_last_msg_idx');
            $table->dropIndex('conversations_biz_needs_human_idx');
            foreach (['customer_id', 'last_ai_run_id', 'handoff_reason'] as $col) {
                if (Schema::hasColumn('conversations', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
