<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('coupons')) {
            Schema::create('coupons', function (Blueprint $table) {
                $table->id();
                $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
                $table->string('code', 40);
                $table->string('type', 16)->default('percent'); // percent | fixed
                $table->decimal('value', 10, 2)->default(0);
                $table->decimal('min_order', 10, 2)->default(0);
                $table->unsignedInteger('max_uses')->nullable();
                $table->unsignedInteger('used_count')->default(0);
                $table->timestamp('starts_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->boolean('active')->default(true);
                $table->string('description', 200)->nullable();
                $table->timestamps();

                $table->unique(['business_id', 'code'], 'coupons_biz_code_uniq');
                $table->index(['business_id', 'active'], 'coupons_biz_active_idx');
            });
        }

        if (! Schema::hasTable('sms_saved_audiences')) {
            Schema::create('sms_saved_audiences', function (Blueprint $table) {
                $table->id();
                $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
                $table->string('name', 120);
                $table->json('filters_json')->nullable();
                $table->timestamps();

                $table->index('business_id', 'ssa_biz_idx');
            });
        }

        if (! Schema::hasTable('growth_chat_audits')) {
            Schema::create('growth_chat_audits', function (Blueprint $table) {
                $table->id();
                $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
                $table->foreignId('conversation_id')->constrained('conversations')->cascadeOnDelete();
                $table->unsignedTinyInteger('expected_stage'); // 0..4 (4 = Delivered)
                $table->unsignedTinyInteger('actual_stage');   // 0..4
                $table->boolean('is_correct')->default(false);
                $table->string('note', 250)->nullable();
                $table->foreignId('audited_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['business_id', 'conversation_id'], 'gca_biz_conv_uniq');
            });
        }

        Schema::table('sms_campaigns', function (Blueprint $table) {
            if (! Schema::hasColumn('sms_campaigns', 'is_draft')) {
                $table->boolean('is_draft')->default(false)->after('status');
            }
            if (! Schema::hasColumn('sms_campaigns', 'scheduled_at')) {
                $table->timestamp('scheduled_at')->nullable()->after('is_draft');
            }
        });
    }

    public function down(): void
    {
        // Additive migration: never drop live tables/columns.
    }
};
