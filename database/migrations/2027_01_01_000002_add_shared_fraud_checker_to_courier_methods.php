<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('courier_methods') && ! Schema::hasColumn('courier_methods', 'shared_fraud_checker_enabled')) {
            Schema::table('courier_methods', function (Blueprint $table) {
                $table->boolean('shared_fraud_checker_enabled')
                    ->default(false)
                    ->after('is_preferred')
                    ->index('cm_shared_fraud_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('courier_methods') && Schema::hasColumn('courier_methods', 'shared_fraud_checker_enabled')) {
            Schema::table('courier_methods', function (Blueprint $table) {
                $table->dropIndex('cm_shared_fraud_idx');
                $table->dropColumn('shared_fraud_checker_enabled');
            });
        }
    }
};
