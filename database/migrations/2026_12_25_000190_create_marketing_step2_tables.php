<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sms_attributions')) {
            Schema::create('sms_attributions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
                $table->foreignId('order_id')->unique()->constrained('orders')->cascadeOnDelete();
                $table->foreignId('outbox_id')->nullable()->constrained('sms_outbox')->nullOnDelete();
                $table->foreignId('sms_log_id')->nullable()->constrained('sms_logs')->nullOnDelete();
                $table->foreignId('campaign_id')->nullable()->constrained('sms_campaigns')->nullOnDelete();
                $table->string('flow_key', 40)->nullable();
                $table->string('source_type', 24); // campaign | automation
                $table->string('source_key', 80);
                $table->string('source_label', 120);
                $table->string('rule', 24); // coupon | last_touch
                $table->string('coupon_code', 40)->nullable();
                $table->string('order_status', 30);
                $table->bigInteger('order_total_paisa')->default(0);
                $table->bigInteger('delivered_sales_paisa')->default(0);
                $table->bigInteger('profit_paisa')->nullable(); // null when product cost missing
                $table->boolean('has_complete_cost')->default(false);
                $table->unsignedInteger('window_days')->default(7);
                $table->timestamp('attributed_at')->useCurrent();
                $table->timestamps();

                $table->index(['business_id', 'source_type', 'source_key'], 'sa_biz_src_idx');
                $table->index(['business_id', 'campaign_id'], 'sa_biz_camp_idx');
                $table->index(['business_id', 'rule'], 'sa_biz_rule_idx');
                $table->index(['business_id', 'order_status'], 'sa_biz_status_idx');
            });
        }

        if (! Schema::hasTable('sms_control_members')) {
            Schema::create('sms_control_members', function (Blueprint $table) {
                $table->id();
                $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
                $table->foreignId('campaign_id')->constrained('sms_campaigns')->cascadeOnDelete();
                $table->string('phone', 20); // canonical 8801XXXXXXXXX
                $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
                $table->timestamp('hold_until');
                $table->unsignedInteger('ordered_count')->default(0);
                $table->unsignedInteger('delivered_count')->default(0);
                $table->bigInteger('delivered_sales_paisa')->default(0);
                $table->timestamps();

                $table->unique(['campaign_id', 'phone'], 'scm_camp_phone_uniq');
                $table->index(['business_id', 'phone', 'hold_until'], 'scm_biz_phone_hold_idx');
            });
        }

        Schema::table('sms_campaigns', function (Blueprint $table) {
            if (! Schema::hasColumn('sms_campaigns', 'control_enabled')) {
                $table->boolean('control_enabled')->default(false)->after('status');
            }
            if (! Schema::hasColumn('sms_campaigns', 'control_pct')) {
                $table->unsignedTinyInteger('control_pct')->default(10)->after('control_enabled');
            }
            if (! Schema::hasColumn('sms_campaigns', 'control_count')) {
                $table->unsignedInteger('control_count')->default(0)->after('control_pct');
            }
            if (! Schema::hasColumn('sms_campaigns', 'control_hold_days')) {
                $table->unsignedInteger('control_hold_days')->default(7)->after('control_count');
            }
        });
    }

    public function down(): void
    {
        // Additive migration: never drop live tables/columns.
    }
};
