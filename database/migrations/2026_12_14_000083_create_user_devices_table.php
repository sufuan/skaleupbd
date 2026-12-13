<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Device Approvals: every login records the device it came from
 * (user_devices, one row per user + device). A shop can require
 * approval for new devices (businesses.require_device_approval);
 * while it is on, a pending or rejected device cannot sign in.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('businesses', 'require_device_approval')) {
            Schema::table('businesses', function (Blueprint $table) {
                $table->boolean('require_device_approval')->default(false);
            });
        }

        if (! Schema::hasTable('user_devices')) {
            Schema::create('user_devices', function (Blueprint $table) {
                $table->id();
                // Null for a platform admin, who belongs to no shop.
                $table->foreignId('business_id')->nullable()->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                // sha256 of the device cookie id - the raw id never
                // sits in the database.
                $table->string('device_hash', 64);
                $table->string('user_agent', 512)->nullable();
                $table->string('ip', 45)->nullable();
                $table->string('status', 20)->default('pending')->index(); // pending | approved | rejected
                $table->timestamp('last_seen_at')->nullable();
                $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->timestamps();

                $table->unique(['user_id', 'device_hash']);
                $table->index(['business_id', 'status']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_devices');
        if (Schema::hasColumn('businesses', 'require_device_approval')) {
            Schema::table('businesses', function (Blueprint $table) {
                $table->dropColumn('require_device_approval');
            });
        }
    }
};
