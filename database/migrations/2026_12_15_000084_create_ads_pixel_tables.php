<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('ad_campaigns', function (Blueprint $t) {
            $t->id(); $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('platform')->default('meta'); $t->string('external_id');
            $t->string('name')->nullable(); $t->string('status')->nullable(); $t->string('objective')->nullable();
            $t->decimal('daily_budget',14,2)->nullable(); $t->decimal('spend',14,2)->default(0);
            $t->unsignedBigInteger('impressions')->default(0); $t->unsignedBigInteger('clicks')->default(0);
            $t->timestamp('last_synced_at')->nullable(); $t->timestamps();
            $t->unique(['business_id','platform','external_id']);
        });
        Schema::create('pixel_events', function (Blueprint $t) {
            $t->id(); $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('provider'); // meta|tiktok|ga4
            $t->string('event_name'); $t->string('event_id');
            $t->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $t->string('status')->default('pending'); // pending|sent|failed
            $t->text('response')->nullable(); $t->timestamp('sent_at')->nullable(); $t->timestamps();
            $t->index(['business_id','provider','status']);
            $t->unique(['business_id','provider','event_id']);
        });
    }
    public function down(): void { Schema::dropIfExists('pixel_events'); Schema::dropIfExists('ad_campaigns'); }
};
