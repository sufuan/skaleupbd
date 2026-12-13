<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Buy-call-minutes claims ride the same seller_payment_claims table
 * as pack purchases (owner order 2026-12-13): kind tells them apart,
 * call_minutes snapshots the minutes the package price buys at the
 * rate on the day, and pack_id goes nullable because a minutes
 * claim has no point pack. Existing rows are pack claims.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seller_payment_claims', function (Blueprint $table) {
            if (! Schema::hasColumn('seller_payment_claims', 'kind')) {
                $table->string('kind', 20)->default('pack')->index(); // pack | call_minutes
            }
            if (! Schema::hasColumn('seller_payment_claims', 'call_minutes')) {
                $table->unsignedInteger('call_minutes')->default(0);
            }
        });
        Schema::table('seller_payment_claims', function (Blueprint $table) {
            $table->unsignedBigInteger('pack_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('seller_payment_claims', function (Blueprint $table) {
            $table->dropColumn(['kind', 'call_minutes']);
        });
    }
};
