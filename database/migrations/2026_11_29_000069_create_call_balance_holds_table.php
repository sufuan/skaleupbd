<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One hold per outgoing call. The ONE balance stays the setting autocall.{biz}.balance. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('call_balance_holds', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('business_id')->index();
            $t->unsignedBigInteger('call_log_id')->unique();
            $t->decimal('amount', 10, 2);                    // taka held
            $t->unsignedInteger('seconds');                  // call length the hold pays for
            $t->string('state', 10)->default('held');        // held | settled | released
            $t->decimal('charge', 10, 2)->nullable();        // settled taka
            $t->timestamp('held_at')->nullable();
            $t->timestamp('settled_at')->nullable();
            $t->timestamps();
            $t->index(['state', 'held_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('call_balance_holds');
    }
};
