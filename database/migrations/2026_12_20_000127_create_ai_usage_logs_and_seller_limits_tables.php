<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ai_usage_logs')) {
            Schema::create('ai_usage_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('business_id')->nullable()->index();
                $table->unsignedBigInteger('conversation_id')->nullable()->index();
                $table->string('task_type', 30)->default('light'); // heavy | light | vision | training | comment | classify | voice | test
                $table->string('provider', 30)->default('gemini'); // gemini | claude | template
                $table->string('model', 120)->default('');
                $table->boolean('fallback_used')->default(false);
                $table->string('status', 30)->default('ok'); // ok | failed | fallback | limit_hit | unsafe_output
                $table->string('error_reason', 255)->nullable();
                $table->unsignedInteger('input_tokens')->default(0);
                $table->unsignedInteger('output_tokens')->default(0);
                $table->unsignedInteger('total_tokens')->default(0);
                $table->unsignedInteger('latency_ms')->default(0);
                $table->decimal('cost_usd', 10, 6)->default(0);
                $table->decimal('cost_bdt', 10, 4)->default(0);
                $table->timestamp('created_at')->useCurrent()->index();

                $table->index(['business_id', 'created_at']);
                $table->index(['model', 'created_at']);
                $table->index(['status', 'created_at']);
            });
        }

        if (! Schema::hasTable('ai_seller_limits')) {
            Schema::create('ai_seller_limits', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('business_id')->unique();
                $table->boolean('ai_enabled')->default(true);
                $table->unsignedInteger('monthly_conversation_limit')->default(0);
                $table->decimal('monthly_cost_limit_bdt', 10, 2)->default(0);
                $table->string('over_limit_action', 20)->default('template'); // template | off
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('conversations')) {
            Schema::table('conversations', function (Blueprint $table) {
                if (! Schema::hasColumn('conversations', 'assigned_to')) {
                    $table->unsignedBigInteger('assigned_to')->nullable()->after('needs_human');
                }
                if (! Schema::hasColumn('conversations', 'staff_note')) {
                    $table->text('staff_note')->nullable()->after('assigned_to');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('conversations')) {
            Schema::table('conversations', function (Blueprint $table) {
                if (Schema::hasColumn('conversations', 'staff_note')) {
                    $table->dropColumn('staff_note');
                }
                if (Schema::hasColumn('conversations', 'assigned_to')) {
                    $table->dropColumn('assigned_to');
                }
            });
        }
        Schema::dropIfExists('ai_seller_limits');
        Schema::dropIfExists('ai_usage_logs');
    }
};
