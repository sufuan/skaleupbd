<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The ONE browser-phone seat of a shop (WebRTC SIP endpoint seat-{business_id}). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pbx_seats', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('business_id')->unique();
            $t->unsignedBigInteger('user_id');
            $t->string('endpoint', 40)->unique();            // seat-{business_id}
            $t->text('sip_password');                        // encrypted (Crypt)
            $t->timestamp('rotated_at')->nullable();
            $t->timestamp('synced_at')->nullable();          // last successful push to the VPS
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pbx_seats');
    }
};
