<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Woo status mapping (2026-12-17): cache the store's real statuses
 * (custom plugin statuses included) on the connection, flag orders
 * whose raw Woo status is not mapped yet, and remember WHICH of our
 * statuses was last pushed so the already-pushed skip can tell a real
 * duplicate push apart from an order that merely arrived in the same
 * Woo status we later want to push (the Shipped-never-sent bug).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('integration_connections')) {
            Schema::table('integration_connections', function (Blueprint $table) {
                if (! Schema::hasColumn('integration_connections', 'woo_store_statuses')) {
                    $table->text('woo_store_statuses')->nullable();
                }
                if (! Schema::hasColumn('integration_connections', 'woo_statuses_synced_at')) {
                    $table->timestamp('woo_statuses_synced_at')->nullable();
                }
            });
        }

        // Stored inbound maps saved at connect hold the OLD defaults
        // verbatim and would win over the new mapping defaults
        // forever. Rewrite only entries still equal to the old
        // default; a seller's own different choice is untouched.
        if (Schema::hasTable('integration_connections') && Schema::hasColumn('integration_connections', 'woo_status_map')) {
            $oldToNew = [
                'on-hold' => ['Pending', 'On Hold'],
                'call-confirmed' => ['Pending', 'Processing'],
                'failed' => ['Cancelled', 'Incomplete'],
            ];
            foreach (DB::table('integration_connections')->whereNotNull('woo_status_map')->get(['id', 'woo_status_map']) as $row) {
                $map = json_decode((string) $row->woo_status_map, true);
                if (! is_array($map)) {
                    continue;
                }
                $changed = false;
                foreach ($oldToNew as $slug => [$old, $new]) {
                    if (($map[$slug] ?? null) === $old) {
                        $map[$slug] = $new;
                        $changed = true;
                    }
                }
                if ($changed) {
                    DB::table('integration_connections')->where('id', $row->id)
                        ->update(['woo_status_map' => json_encode($map)]);
                }
            }
        }

        if (Schema::hasTable('external_orders')) {
            Schema::table('external_orders', function (Blueprint $table) {
                if (! Schema::hasColumn('external_orders', 'status_unmapped')) {
                    $table->boolean('status_unmapped')->default(false);
                }
                if (! Schema::hasColumn('external_orders', 'last_pushed_our_status')) {
                    $table->string('last_pushed_our_status', 40)->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('integration_connections')) {
            Schema::table('integration_connections', function (Blueprint $table) {
                foreach (['woo_store_statuses', 'woo_statuses_synced_at'] as $col) {
                    if (Schema::hasColumn('integration_connections', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
        if (Schema::hasTable('external_orders')) {
            Schema::table('external_orders', function (Blueprint $table) {
                foreach (['status_unmapped', 'last_pushed_our_status'] as $col) {
                    if (Schema::hasColumn('external_orders', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
