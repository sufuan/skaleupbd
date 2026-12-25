<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('products') && ! Schema::hasColumn('products', 'reorder_cycle_days')) {
            Schema::table('products', function (Blueprint $table) {
                $table->unsignedSmallInteger('reorder_cycle_days')->nullable();
            });
        }
    }

    public function down(): void
    {
        // Additive migration: never drop live columns.
    }
};
