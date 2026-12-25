<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sms_purchase_reasons')) {
            Schema::create('sms_purchase_reasons', function (Blueprint $table) {
                $table->id();
                $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
                $table->foreignId('campaign_id')->constrained('sms_campaigns')->cascadeOnDelete();
                $table->string('phone', 20); // canonical 8801XXXXXXXXX
                $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
                $table->string('reason_code', 40); // price_high | stock_out | delivery_charge | bought_elsewhere | not_needed | unreachable | will_buy_later | other
                $table->string('note', 300)->nullable();
                $table->boolean('ai_suggested')->default(false);
                $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['campaign_id', 'phone'], 'spr_camp_phone_uniq');
                $table->index(['business_id', 'campaign_id'], 'spr_biz_camp_idx');
            });
        }
    }

    public function down(): void
    {
        // Additive migration: never drop live tables.
    }
};
