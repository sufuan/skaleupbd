<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sms_settings')) {
            Schema::create('sms_settings', function (Blueprint $table) {
                $table->id();
                $table->foreignId('business_id')->unique()->constrained('businesses')->cascadeOnDelete();
                $table->string('mode', 20)->default('own'); // own | platform
                $table->string('provider', 32)->default('nishchit'); // nishchit | amarsms
                $table->string('run_mode', 16)->default('demo'); // demo | live
                $table->string('sender_id', 60)->nullable();
                $table->text('api_key_enc')->nullable();
                $table->text('webhook_secret_enc')->nullable();
                $table->string('status', 24)->default('unconfigured'); // active | unconfigured | error
                $table->timestamp('last_checked_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('sms_wallet_ledger')) {
            Schema::create('sms_wallet_ledger', function (Blueprint $table) {
                $table->id();
                $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
                $table->string('type', 20); // credit | reserve | capture | release
                $table->unsignedBigInteger('amount_paisa'); // integer paisa (1 BDT = 100 paisa)
                $table->bigInteger('balance_after_paisa')->default(0);
                $table->string('reference_type', 40)->nullable(); // admin_credit | campaign | outbox | migration
                $table->string('reference_id', 80)->nullable();
                $table->string('idempotency_key', 140)->nullable()->unique();
                $table->string('note', 255)->nullable();
                $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['business_id', 'type'], 'swl_biz_type_idx');
                $table->index(['business_id', 'created_at'], 'swl_biz_created_idx');
                $table->index(['business_id', 'reference_type', 'reference_id'], 'swl_biz_ref_idx');
            });
        }

        if (! Schema::hasTable('sms_outbox')) {
            Schema::create('sms_outbox', function (Blueprint $table) {
                $table->id();
                $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
                $table->foreignId('campaign_id')->nullable()->constrained('sms_campaigns')->nullOnDelete();
                $table->string('flow_key', 40)->nullable();
                $table->string('source_type', 24)->default('campaign'); // campaign | automation | test
                $table->string('source_label', 120)->nullable();
                $table->string('ref', 120)->nullable();
                $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
                $table->string('phone', 20); // canonical 8801XXXXXXXXX
                $table->text('final_text');
                $table->string('encoding', 16)->default('gsm7'); // gsm7 | unicode
                $table->unsignedInteger('units')->default(0);
                $table->unsignedInteger('parts')->default(1);
                $table->string('mode', 20)->default('own'); // own | platform
                $table->unsignedInteger('rate_paisa')->default(0);
                $table->unsignedBigInteger('cost_paisa')->default(0);
                $table->string('status', 20)->default('queued'); // queued | sending | sent | failed | unknown | cancelled | skipped
                $table->string('skip_reason', 32)->nullable(); // opt_out | cap_day | cap_week | invalid_phone | control_group | cancelled
                $table->string('idempotency_key', 160)->nullable()->unique();
                $table->string('provider', 32)->nullable();
                $table->string('provider_message_id', 120)->nullable();
                $table->unsignedInteger('provider_parts')->nullable();
                $table->string('delivery_status', 40)->nullable();
                $table->string('error_code', 160)->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('delivered_at')->nullable();
                $table->timestamps();

                $table->index(['business_id', 'status'], 'so_biz_status_idx');
                $table->index(['business_id', 'campaign_id', 'status'], 'so_biz_camp_status_idx');
                $table->index(['business_id', 'phone', 'sent_at'], 'so_biz_phone_sent_idx');
                $table->index(['provider', 'provider_message_id'], 'so_provider_msgid_idx');
            });
        }

        // Additive columns on sms_campaigns (preserving all existing rows)
        Schema::table('sms_campaigns', function (Blueprint $table) {
            if (! Schema::hasColumn('sms_campaigns', 'mode')) {
                $table->string('mode', 20)->default('own')->after('status');
            }
            if (! Schema::hasColumn('sms_campaigns', 'audience_filter_json')) {
                $table->json('audience_filter_json')->nullable()->after('audience_label');
            }
            if (! Schema::hasColumn('sms_campaigns', 'scheduled_at')) {
                $table->timestamp('scheduled_at')->nullable()->after('mode');
            }
            if (! Schema::hasColumn('sms_campaigns', 'started_at')) {
                $table->timestamp('started_at')->nullable()->after('scheduled_at');
            }
            if (! Schema::hasColumn('sms_campaigns', 'completed_at')) {
                $table->timestamp('completed_at')->nullable()->after('started_at');
            }
            if (! Schema::hasColumn('sms_campaigns', 'control_enabled')) {
                $table->boolean('control_enabled')->default(false)->after('completed_at');
            }
            if (! Schema::hasColumn('sms_campaigns', 'control_pct')) {
                $table->unsignedTinyInteger('control_pct')->default(10)->after('control_enabled');
            }
            if (! Schema::hasColumn('sms_campaigns', 'rate_paisa_snapshot')) {
                $table->unsignedInteger('rate_paisa_snapshot')->default(0)->after('control_pct');
            }
            if (! Schema::hasColumn('sms_campaigns', 'reserved_paisa')) {
                $table->unsignedBigInteger('reserved_paisa')->default(0)->after('rate_paisa_snapshot');
            }
            if (! Schema::hasColumn('sms_campaigns', 'captured_paisa')) {
                $table->unsignedBigInteger('captured_paisa')->default(0)->after('reserved_paisa');
            }
            if (! Schema::hasColumn('sms_campaigns', 'total_cost_paisa')) {
                $table->unsignedBigInteger('total_cost_paisa')->default(0)->after('captured_paisa');
            }
            if (! Schema::hasColumn('sms_campaigns', 'offer_product_id')) {
                $table->unsignedBigInteger('offer_product_id')->nullable()->after('coupon');
            }
            if (! Schema::hasColumn('sms_campaigns', 'sent_count')) {
                $table->unsignedInteger('sent_count')->default(0)->after('recipients');
            }
            if (! Schema::hasColumn('sms_campaigns', 'failed_count')) {
                $table->unsignedInteger('failed_count')->default(0)->after('sent_count');
            }
            if (! Schema::hasColumn('sms_campaigns', 'unknown_count')) {
                $table->unsignedInteger('unknown_count')->default(0)->after('failed_count');
            }
            if (! Schema::hasColumn('sms_campaigns', 'skipped_optout')) {
                $table->unsignedInteger('skipped_optout')->default(0)->after('unknown_count');
            }
            if (! Schema::hasColumn('sms_campaigns', 'skipped_cap')) {
                $table->unsignedInteger('skipped_cap')->default(0)->after('skipped_optout');
            }
            if (! Schema::hasColumn('sms_campaigns', 'skipped_invalid')) {
                $table->unsignedInteger('skipped_invalid')->default(0)->after('skipped_cap');
            }
        });

        // Additive columns on sms_do_not_send
        Schema::table('sms_do_not_send', function (Blueprint $table) {
            if (! Schema::hasColumn('sms_do_not_send', 'source')) {
                $table->string('source', 24)->default('manual')->after('phone');
            }
            if (! Schema::hasColumn('sms_do_not_send', 'reason')) {
                $table->string('reason', 160)->nullable()->after('source');
            }
            if (! Schema::hasColumn('sms_do_not_send', 'opted_out_at')) {
                $table->timestamp('opted_out_at')->nullable()->after('reason');
            }
            if (! Schema::hasColumn('sms_do_not_send', 'created_by')) {
                $table->unsignedBigInteger('created_by')->nullable()->after('opted_out_at');
            }
        });

        // Additive coupon_code column on orders for Step 2 coupon attribution
        if (! Schema::hasColumn('orders', 'coupon_code')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->string('coupon_code', 40)->nullable()->after('discount');
                $table->index(['business_id', 'coupon_code'], 'orders_biz_coupon_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_outbox');
        Schema::dropIfExists('sms_wallet_ledger');
        Schema::dropIfExists('sms_settings');
    }
};
