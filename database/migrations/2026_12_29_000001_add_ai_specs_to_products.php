<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('products') && ! Schema::hasColumn('products', 'ai_specs')) {
            Schema::table('products', function (Blueprint $table) {
                $table->json('ai_specs')->nullable()->after('long_description');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('products') && Schema::hasColumn('products', 'ai_specs')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn('ai_specs');
            });
        }
    }
};
