<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TikTok Step 3: Additive, guarded schema for TikTok DM & Comments via Zernio.
 *
 * Lock warning:
 *  - New table `tiktok_send_log`: zero lock impact on existing tables.
 *  - Additive nullable/default columns on `channel_connections`, `seller_settings`, `comments`:
 *    tiny tables; instant metadata-only ALTER on MySQL 8+.
 *
 * Rollback note:
 *  - `down()` drops `tiktok_send_log` and drops only the newly added columns (never touches
 *    orders, conversations, chat_messages, or existing Messenger/WhatsApp columns).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('channel_connections')) {
            Schema::table('channel_connections', function (Blueprint $table) {
                if (! Schema::hasColumn('channel_connections', 'tiktok_access_level')) {
                    $table->string('tiktok_access_level', 32)->nullable()->after('status');
                }
                if (! Schema::hasColumn('channel_connections', 'tiktok_connection_type')) {
                    $table->string('tiktok_connection_type', 32)->nullable()->after('tiktok_access_level');
                }
                if (! Schema::hasColumn('channel_connections', 'last_verified_at')) {
                    $table->timestamp('last_verified_at')->nullable()->after('tiktok_connection_type');
                }
            });
        }

        if (Schema::hasTable('seller_settings')) {
            Schema::table('seller_settings', function (Blueprint $table) {
                if (! Schema::hasColumn('seller_settings', 'tiktok_enabled')) {
                    $table->boolean('tiktok_enabled')->default(false);
                }
                if (! Schema::hasColumn('seller_settings', 'tiktok_comment_auto_reply')) {
                    $table->boolean('tiktok_comment_auto_reply')->default(false);
                }
                if (! Schema::hasColumn('seller_settings', 'tiktok_public_reply_allow_price')) {
                    $table->boolean('tiktok_public_reply_allow_price')->default(false);
                }
            });
        }

        if (Schema::hasTable('comments')) {
            Schema::table('comments', function (Blueprint $table) {
                if (! Schema::hasColumn('comments', 'pinned')) {
                    $table->boolean('pinned')->default(false);
                }
                if (! Schema::hasColumn('comments', 'deleted_externally_at')) {
                    $table->timestamp('deleted_externally_at')->nullable();
                }
            });
        }

        if (! Schema::hasTable('tiktok_send_log')) {
            Schema::create('tiktok_send_log', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('business_id')->index();
                $table->unsignedBigInteger('conversation_id')->index();
                $table->unsignedBigInteger('chat_message_id')->nullable()->index();
                $table->string('direction', 16)->default('out');
                $table->timestamp('sent_at')->index();
                $table->timestamp('anchor_inbound_at')->nullable()->index();
                $table->string('source', 16)->default('ai'); // ai | human | system
                $table->string('zernio_message_id', 191)->nullable()->index();
                $table->string('outcome', 32)->default('sent'); // sent | delivered | read | failed | blocked
                $table->string('error_code', 64)->nullable();
                $table->timestamps();

                $table->index(['conversation_id', 'anchor_inbound_at', 'direction'], 'tt_send_log_conv_anchor_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tiktok_send_log');

        if (Schema::hasTable('comments')) {
            Schema::table('comments', function (Blueprint $table) {
                foreach (['deleted_externally_at', 'pinned'] as $col) {
                    if (Schema::hasColumn('comments', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('seller_settings')) {
            Schema::table('seller_settings', function (Blueprint $table) {
                foreach (['tiktok_public_reply_allow_price', 'tiktok_comment_auto_reply', 'tiktok_enabled'] as $col) {
                    if (Schema::hasColumn('seller_settings', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('channel_connections')) {
            Schema::table('channel_connections', function (Blueprint $table) {
                foreach (['last_verified_at', 'tiktok_connection_type', 'tiktok_access_level'] as $col) {
                    if (Schema::hasColumn('channel_connections', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
