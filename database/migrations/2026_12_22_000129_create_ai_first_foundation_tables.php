<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1 — Additive-only foundation tables for the AI-first messaging
 * pipeline, multi-tenant webhook ingestion, encrypted conversation memory,
 * hybrid MySQL knowledge retrieval, handoff SLA tracking, usage metering,
 * prompt versioning, and the evaluation harness.
 *
 * Existing tables (including orders, points, WooCommerce) are untouched here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 20); // zernio | meta
            $table->string('event_id', 191);
            $table->string('event_type', 60)->nullable();
            $table->unsignedBigInteger('business_id')->nullable()->index();
            $table->longText('payload_enc');
            $table->string('status', 20)->default('pending'); // pending | processed | ignored | failed
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('error')->nullable();
            $table->timestamp('received_at')->useCurrent();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'event_id'], 'webhook_events_provider_event_unique');
            $table->index(['status', 'received_at'], 'webhook_events_status_received_idx');
            $table->index(['business_id', 'received_at'], 'webhook_events_biz_received_idx');
        });

        Schema::create('seller_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->unique()->constrained('businesses')->cascadeOnDelete();
            // Feature flag: legacy (default, 100% unchanged), shadow (parallel audit), ai_first (active).
            $table->string('ai_pipeline_mode', 20)->default('legacy');
            // Mirrors existing mode names: off | draft | auto | full_auto (null = use existing settings).
            $table->string('ai_mode', 20)->nullable();
            $table->string('tone', 30)->default('friendly');
            $table->json('languages_json')->nullable();
            $table->json('business_hours_json')->nullable();
            $table->string('outside_hours_action', 20)->default('draft');
            $table->unsignedSmallInteger('handoff_sla_minutes')->default(15);
            $table->json('notify_channels_json')->nullable();
            $table->unsignedSmallInteger('webhook_retention_days')->default(30);
            $table->unsignedSmallInteger('snapshot_retention_days')->default(90);
            $table->timestamps();
        });

        Schema::create('policies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('type', 40); // delivery | payment | return | exchange | warranty | sizing | cod | general
            $table->string('title', 180);
            $table->text('content');
            $table->json('structured_json')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'type', 'is_active'], 'policies_biz_type_active_idx');
        });

        Schema::create('knowledge_chunks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('source_type', 40); // knowledge_entry | policy | product | faq | rule
            $table->unsignedBigInteger('source_id')->nullable();
            $table->unsignedSmallInteger('chunk_index')->default(0);
            $table->string('title', 200);
            $table->text('content');
            $table->text('search_text');
            $table->string('embedding_model', 120)->nullable();
            $table->longText('embedding_json')->nullable();
            $table->unsignedInteger('token_count')->default(0);
            $table->string('content_hash', 64);
            $table->timestamps();

            $table->index(['business_id', 'source_type', 'source_id'], 'knowledge_chunks_biz_source_idx');
            $table->index(['business_id', 'content_hash'], 'knowledge_chunks_biz_hash_idx');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE knowledge_chunks ADD FULLTEXT INDEX knowledge_chunks_search_fulltext (search_text)');
        }

        Schema::create('conversation_summaries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('conversation_id')->unique()->constrained('conversations')->cascadeOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->longText('summary_json_enc');
            $table->unsignedBigInteger('covers_up_to_message_id')->nullable();
            $table->unsignedInteger('turn_count')->default(0);
            $table->timestamps();

            $table->index(['business_id', 'updated_at'], 'conv_summaries_biz_updated_idx');
        });

        Schema::create('context_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('conversation_id')->nullable()->constrained('conversations')->cascadeOnDelete();
            $table->string('source_type', 30); // post | ad | comment | story | ref_link | product_card
            $table->string('external_ref', 191)->nullable();
            $table->unsignedBigInteger('product_id')->nullable()->index();
            $table->json('meta_json')->nullable();
            $table->timestamp('captured_at')->useCurrent();
            $table->timestamps();

            $table->index(['business_id', 'conversation_id'], 'context_sources_biz_conv_idx');
            $table->index(['business_id', 'source_type', 'external_ref'], 'context_sources_biz_ref_idx');
        });

        Schema::create('prompt_versions', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('version', 20);
            $table->string('sha256', 64);
            $table->longText('body');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['name', 'version'], 'prompt_versions_name_version_unique');
        });

        Schema::create('ai_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->unsignedBigInteger('inbound_message_id')->nullable()->index();
            $table->unsignedBigInteger('reply_message_id')->nullable()->index();
            // Links chat-originated orders without altering the orders table schema.
            $table->unsignedBigInteger('order_id')->nullable()->index();
            $table->string('pipeline_mode', 20)->default('ai_first'); // shadow | ai_first
            $table->unsignedBigInteger('prompt_version_id')->nullable();
            $table->string('model_understanding', 120)->nullable();
            $table->string('model_generation', 120)->nullable();
            $table->json('understanding_json')->nullable();
            $table->json('retrieved_ids_json')->nullable();
            $table->json('tool_calls_json')->nullable();
            $table->longText('context_snapshot_enc')->nullable();
            $table->text('draft_text')->nullable();
            $table->json('validator_result_json')->nullable();
            $table->string('final_action', 30)->default('pending'); // sent | draft | handoff | fallback | shadow | ignored | failed
            $table->unsignedTinyInteger('fallback_level')->default(0);
            $table->unsignedInteger('latency_ms')->default(0);
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->decimal('cost_usd', 12, 6)->default(0);
            $table->decimal('cost_bdt', 12, 4)->default(0);
            $table->timestamps();

            $table->index(['business_id', 'created_at'], 'ai_runs_biz_created_idx');
            $table->index(['conversation_id', 'id'], 'ai_runs_conv_id_idx');
            $table->index(['business_id', 'final_action', 'created_at'], 'ai_runs_biz_action_idx');
        });

        Schema::create('handoffs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->unsignedBigInteger('ai_run_id')->nullable()->index();
            $table->string('reason_code', 50);
            $table->string('priority', 20)->default('normal'); // low | normal | high | urgent
            $table->string('status', 20)->default('open'); // open | claimed | resolved
            $table->text('summary_note')->nullable();
            $table->timestamp('sla_due_at')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->unsignedBigInteger('claimed_by')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->text('resolution_note')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'status', 'priority', 'sla_due_at'], 'handoffs_biz_queue_idx');
            $table->index(['conversation_id', 'status'], 'handoffs_conv_status_idx');
        });

        Schema::create('usage_meter', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->date('period_date');
            $table->unsignedInteger('conversations_count')->default(0);
            $table->unsignedInteger('ai_runs_count')->default(0);
            $table->unsignedBigInteger('input_tokens')->default(0);
            $table->unsignedBigInteger('output_tokens')->default(0);
            $table->unsignedInteger('stt_seconds')->default(0);
            $table->unsignedInteger('vision_calls')->default(0);
            $table->unsignedInteger('embed_calls')->default(0);
            $table->decimal('cost_usd', 12, 6)->default(0);
            $table->decimal('cost_bdt', 12, 4)->default(0);
            $table->timestamps();

            $table->unique(['business_id', 'period_date'], 'usage_meter_biz_date_unique');
        });

        Schema::create('eval_cases', function (Blueprint $table) {
            $table->id();
            $table->string('case_key', 100)->unique();
            $table->string('category', 50);
            $table->string('language', 30);
            $table->json('turns_json');
            $table->json('summary_json')->nullable();
            $table->json('expected_json');
            $table->boolean('is_golden')->default(false);
            $table->timestamp('last_run_at')->nullable();
            $table->boolean('last_passed')->nullable();
            $table->timestamps();

            $table->index(['category', 'is_golden'], 'eval_cases_cat_golden_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('eval_cases');
        Schema::dropIfExists('usage_meter');
        Schema::dropIfExists('handoffs');
        Schema::dropIfExists('ai_runs');
        Schema::dropIfExists('prompt_versions');
        Schema::dropIfExists('context_sources');
        Schema::dropIfExists('conversation_summaries');
        Schema::dropIfExists('knowledge_chunks');
        Schema::dropIfExists('policies');
        Schema::dropIfExists('seller_settings');
        Schema::dropIfExists('webhook_events');
    }
};
