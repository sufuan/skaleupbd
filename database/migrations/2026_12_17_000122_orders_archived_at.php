<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Order archive (owner order 2026-12-17): a Delivered order is
 * auto-archived 30 days after delivered_at (per-shop setting) and
 * hidden from the default order list. Archive is a visibility flag
 * only - the row, its status and every money figure stay exactly as
 * they were, so reports/P&L/success rates never change.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('orders', 'archived_at')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->timestamp('archived_at')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders', 'archived_at')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropColumn('archived_at');
            });
        }
    }
};
