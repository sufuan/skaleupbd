<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 1: Create whatsapp_templates table for synced WABA message templates.
 *
 * Lock warning: New table creation — zero lock impact on existing tables.
 * Rollback note: Schema::dropIfExists('whatsapp_templates') cleanly removes only this new table.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('whatsapp_templates')) {
            return;
        }

        Schema::create('whatsapp_templates', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id')->index();
            $table->unsignedBigInteger('whatsapp_account_id')->index();
            $table->string('meta_template_id', 64)->nullable()->index();
            $table->string('name', 191);
            $table->string('language', 32);
            $table->string('category', 32)->default('UTILITY');
            $table->string('status', 32)->default('PENDING')->index();
            $table->json('components_json')->nullable();
            $table->text('rejected_reason')->nullable();
            $table->string('quality_score', 32)->nullable();
            $table->string('purpose', 64)->nullable()->index();
            $table->json('param_map_json')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->unique(['whatsapp_account_id', 'name', 'language'], 'wa_templates_acc_name_lang_uniq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_templates');
    }
};
