<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('point_packs') && ! Schema::hasColumn('point_packs', 'validity_days')) {
            Schema::table('point_packs', function (Blueprint $table) {
                $table->unsignedInteger('validity_days')->nullable()->after('validity_type');
            });
        }
        if (Schema::hasTable('seller_payment_claims') && ! Schema::hasColumn('seller_payment_claims', 'validity_days')) {
            Schema::table('seller_payment_claims', function (Blueprint $table) {
                $table->unsignedInteger('validity_days')->nullable()->after('validity_type');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('point_packs') && Schema::hasColumn('point_packs', 'validity_days')) {
            Schema::table('point_packs', function (Blueprint $table) {
                $table->dropColumn('validity_days');
            });
        }
        if (Schema::hasTable('seller_payment_claims') && Schema::hasColumn('seller_payment_claims', 'validity_days')) {
            Schema::table('seller_payment_claims', function (Blueprint $table) {
                $table->dropColumn('validity_days');
            });
        }
    }
};
