<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each shop connects its Facebook Page through its OWN Meta app (our
 * team makes it), so the webhook signature for that shop's messages is
 * signed with that app's secret - not one platform secret. The secret
 * is stored encrypted and never shown back; the app id is not a secret.
 * Both are optional: a connection without them keeps the existing
 * global-secret behaviour.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('channel_connections')) {
            return;
        }
        Schema::table('channel_connections', function (Blueprint $table) {
            if (! Schema::hasColumn('channel_connections', 'app_id')) {
                $table->string('app_id', 60)->nullable();
            }
            if (! Schema::hasColumn('channel_connections', 'app_secret_enc')) {
                $table->text('app_secret_enc')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('channel_connections')) {
            return;
        }
        Schema::table('channel_connections', function (Blueprint $table) {
            foreach (['app_id', 'app_secret_enc'] as $column) {
                if (Schema::hasColumn('channel_connections', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
