<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Platform-owned log of incoming calls that matched no shop ("New caller"). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pbx_unmatched_calls', function (Blueprint $t) {
            $t->id();
            $t->string('phone', 30)->index();
            $t->string('asterisk_id', 80)->unique();
            $t->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pbx_unmatched_calls');
    }
};
