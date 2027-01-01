<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ai_api_configurations')) {
            Schema::create('ai_api_configurations', function (Blueprint $table) {
                $table->id();
                $table->string('provider', 30)->default('gemini')->index();
                $table->string('display_name', 120);
                $table->string('account_label', 150)->nullable();
                $table->string('project_identifier', 150)->nullable()->index();
                $table->text('encrypted_api_key');
                $table->string('key_last4', 8)->nullable();
                $table->string('api_protocol', 40)->default('interactions_v1beta');
                $table->string('endpoint_base', 255)->nullable();
                $table->string('default_model', 120)->default('gemini-3.5-flash-lite');
                $table->unsignedInteger('priority')->default(10)->index();
                $table->boolean('enabled')->default(true)->index();
                $table->boolean('supports_vision')->default(true);
                $table->string('health_status', 32)->default('unknown')->index();
                $table->timestamp('cooldown_until')->nullable()->index();
                $table->unsignedInteger('daily_platform_cap')->default(0);
                $table->unsignedInteger('monthly_platform_cap')->default(0);
                $table->unsignedBigInteger('total_requests')->default(0);
                $table->unsignedBigInteger('successful_requests')->default(0);
                $table->unsignedBigInteger('failed_requests')->default(0);
                $table->unsignedBigInteger('rate_limit_failures')->default(0);
                $table->unsignedBigInteger('quota_exhausted_events')->default(0);
                $table->unsignedInteger('avg_latency_ms')->default(0);
                $table->timestamp('last_tested_at')->nullable();
                $table->string('last_test_status', 32)->nullable();
                $table->unsignedSmallInteger('last_test_http_status')->nullable();
                $table->unsignedInteger('last_test_latency_ms')->nullable();
                $table->string('last_test_error', 300)->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->timestamp('last_success_at')->nullable();
                $table->timestamp('last_failure_at')->nullable();
                $table->string('last_error_code', 64)->nullable();
                $table->string('last_error_message', 300)->nullable();
                $table->timestamp('last_quota_error_at')->nullable();
                $table->string('quota_reset_hint', 120)->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable('ai_api_failover_events')) {
            Schema::create('ai_api_failover_events', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('business_id')->nullable()->index();
                $table->unsignedBigInteger('conversation_id')->nullable()->index();
                $table->string('task_type', 32)->default('light')->index();
                $table->string('model_identifier', 120)->nullable();
                $table->unsignedBigInteger('from_api_configuration_id')->nullable()->index();
                $table->unsignedBigInteger('to_api_configuration_id')->nullable()->index();
                $table->string('trigger_error_type', 40)->index();
                $table->unsignedSmallInteger('http_status')->nullable();
                $table->string('error_summary', 300)->nullable();
                $table->boolean('succeeded')->default(false);
                $table->boolean('is_test')->default(false)->index();
                $table->unsignedInteger('latency_ms')->default(0);
                $table->timestamp('created_at')->useCurrent()->index();
            });
        }

        if (Schema::hasTable('ai_usage_logs')) {
            Schema::table('ai_usage_logs', function (Blueprint $table) {
                if (! Schema::hasColumn('ai_usage_logs', 'api_configuration_id')) {
                    $table->unsignedBigInteger('api_configuration_id')->nullable()->after('provider')->index();
                }
                if (! Schema::hasColumn('ai_usage_logs', 'error_type')) {
                    $table->string('error_type', 40)->nullable()->after('error_reason')->index();
                }
            });
        }

        if (Schema::hasTable('seller_settings') && ! Schema::hasColumn('seller_settings', 'ai_api_mode')) {
            Schema::table('seller_settings', function (Blueprint $table) {
                $table->string('ai_api_mode', 24)->default('platform_managed');
            });
        }

        // Backward-compatible auto-migration: preserve the existing active Gemini key as "Gemini API 01"
        // without requiring the platform owner to re-enter it.
        $this->migrateExistingGeminiKey();
    }

    public function down(): void
    {
        if (Schema::hasTable('seller_settings') && Schema::hasColumn('seller_settings', 'ai_api_mode')) {
            Schema::table('seller_settings', function (Blueprint $table) {
                $table->dropColumn('ai_api_mode');
            });
        }
        if (Schema::hasTable('ai_usage_logs')) {
            Schema::table('ai_usage_logs', function (Blueprint $table) {
                if (Schema::hasColumn('ai_usage_logs', 'error_type')) {
                    $table->dropColumn('error_type');
                }
                if (Schema::hasColumn('ai_usage_logs', 'api_configuration_id')) {
                    $table->dropColumn('api_configuration_id');
                }
            });
        }
        Schema::dropIfExists('ai_api_failover_events');
        Schema::dropIfExists('ai_api_configurations');
    }

    private function migrateExistingGeminiKey(): void
    {
        if (! Schema::hasTable('ai_api_configurations')) {
            return;
        }
        if (DB::table('ai_api_configurations')->where('provider', 'gemini')->exists()) {
            return;
        }

        $encKey = null;
        $last4 = null;
        $defaultModel = 'gemini-3.5-flash-lite';

        // 1. Check platform_settings.ai_integration (canonical store)
        if (Schema::hasTable('platform_settings')) {
            $row = DB::table('platform_settings')->where('key', 'ai_integration')->first();
            if ($row && ! empty($row->value)) {
                $decoded = json_decode((string) $row->value, true);
                if (is_array($decoded)) {
                    if (! empty($decoded['gemini_key_enc'])) {
                        $encKey = (string) $decoded['gemini_key_enc'];
                        $last4 = isset($decoded['gemini_key_last4']) ? (string) $decoded['gemini_key_last4'] : null;
                    }
                    $candidateModel = trim((string) ($decoded['light_model'] ?? $decoded['heavy_model'] ?? ''));
                    if ($candidateModel !== '') {
                        $defaultModel = $candidateModel;
                    }
                }
            }
        }

        // 2. Fallback to legacy settings.ai.talker if needed
        if ($encKey === null && Schema::hasTable('settings')) {
            $legacyRow = DB::table('settings')->where('key', 'ai.talker')->first();
            if ($legacyRow && ! empty($legacyRow->value)) {
                $decoded = json_decode((string) $legacyRow->value, true);
                if (is_array($decoded) && ! empty($decoded['gemini_key_enc'])) {
                    $encKey = (string) $decoded['gemini_key_enc'];
                }
            }
        }

        if ($encKey === null || trim($encKey) === '') {
            return;
        }

        $now = now();
        DB::table('ai_api_configurations')->insert([
            'provider' => 'gemini',
            'display_name' => 'Gemini API 01',
            'account_label' => 'Primary Platform Account (Migrated)',
            'project_identifier' => null,
            'encrypted_api_key' => $encKey,
            'key_last4' => $last4,
            'api_protocol' => 'interactions_v1beta',
            'endpoint_base' => 'https://generativelanguage.googleapis.com/v1beta',
            'default_model' => $defaultModel,
            'priority' => 1,
            'enabled' => true,
            'supports_vision' => true,
            'health_status' => 'healthy',
            'daily_platform_cap' => 0,
            'monthly_platform_cap' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
};
