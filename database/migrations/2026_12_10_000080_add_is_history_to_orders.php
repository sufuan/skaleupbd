<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Pre-connect e-commerce history (owner order 2026-12-10): orders that
// happened on the seller's store BEFORE connecting to Scalenow Bd are
// imported, but they are not the dashboard's focus. They are marked
// is_history, excluded from dashboard/report numbers, and shown as one
// small summary card. Everything after connecting counts in full.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('orders', 'is_history')) {
            Schema::table('orders', function (Blueprint $t) {
                $t->boolean('is_history')->default(false)->index();
            });
        }

        // Backfill: an externally-linked order created before its
        // connection existed is pre-connect history. (Live orders
        // arrive after connecting, so their created_at is later.)
        if (Schema::hasTable('external_orders') && Schema::hasTable('integration_connections')) {
            foreach (DB::table('integration_connections')->get(['id', 'created_at']) as $conn) {
                $ids = DB::table('external_orders')->where('connection_id', $conn->id)->pluck('order_id');
                if ($ids->isNotEmpty()) {
                    DB::table('orders')->whereIn('id', $ids)
                        ->where('created_at', '<', $conn->created_at)
                        ->update(['is_history' => true]);
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders', 'is_history')) {
            Schema::table('orders', function (Blueprint $t) {
                $t->dropColumn('is_history');
            });
        }
    }
};
