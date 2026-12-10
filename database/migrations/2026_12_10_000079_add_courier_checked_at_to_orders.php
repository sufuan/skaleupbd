<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Automatic courier status sync (owner order 2026-12-10): sellers must
// never have to register a webhook URL or sync a webhook secret in a
// courier's panel, so the courier:sync-statuses sweep pulls each
// in-flight parcel's live status from the courier's own API. This
// column stamps the last time the sweep asked about an order, so a
// parcel is re-checked at most every 10 minutes - and a courier that
// errors throttles too instead of being retried on every run.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('courier_checked_at')->nullable()->after('courier_status');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('courier_checked_at');
        });
    }
};
