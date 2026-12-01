<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Claim-first idempotency for bridge events: one row per (asterisk_id, type). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pbx_events', function (Blueprint $t) {
            $t->id();
            $t->string('asterisk_id', 80);
            $t->string('type', 32);
            $t->unsignedBigInteger('call_log_id')->nullable();
            $t->text('response')->nullable();                // the decision returned; replayed on re-delivery
            $t->timestamp('created_at')->nullable();
            $t->unique(['asterisk_id', 'type'], 'pbx_events_claim_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pbx_events');
    }
};
