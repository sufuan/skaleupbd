<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('point_packs') && ! Schema::hasColumn('point_packs', 'custom_features')) {
            Schema::table('point_packs', function (Blueprint $table) {
                $table->text('custom_features')->nullable()->after('features');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('point_packs') && Schema::hasColumn('point_packs', 'custom_features')) {
            Schema::table('point_packs', function (Blueprint $table) {
                $table->dropColumn('custom_features');
            });
        }
    }
};
