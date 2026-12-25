<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('products')) {
            return;
        }

        Schema::table('products', function (Blueprint $table) {
            if (! Schema::hasColumn('products', 'show_on_storefront')) {
                $table->boolean('show_on_storefront')->default(true)->after('is_active');
            }
            if (! Schema::hasColumn('products', 'storefront_sort')) {
                $table->integer('storefront_sort')->default(0)->after('show_on_storefront');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('products')) {
            return;
        }

        Schema::table('products', function (Blueprint $table) {
            if (Schema::hasColumn('products', 'storefront_sort')) {
                $table->dropColumn('storefront_sort');
            }
            if (Schema::hasColumn('products', 'show_on_storefront')) {
                $table->dropColumn('show_on_storefront');
            }
        });
    }
};
