<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Platform-dynamic settings (AI Studio Settings backend round,
 * 2026-12-19): one row per admin Settings section (branding, landing,
 * sms_otp, courier_platform, call_center_pricing, ai_limits), the
 * section stored as JSON in `value`. Separate from the older key/value
 * `settings` table on purpose: these are whole platform sections saved
 * by one form each, with their defaults living in
 * App\Services\PlatformDynamicSettings - a missing row simply means
 * "the defaults", so nothing is seeded and nothing changes visually
 * until the platform admin saves a section.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('platform_settings')) {
            return;
        }

        Schema::create('platform_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 80)->unique();
            $table->longText('value')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_settings');
    }
};
