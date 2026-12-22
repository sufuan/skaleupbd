<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 6 Task D — Composite index for Inbox conversation list query:
 *   SELECT ... FROM conversations WHERE business_id = ? ORDER BY last_message_at DESC LIMIT 100
 *
 * Eliminated full-table scan (`type=ALL; Using filesort`) found during MySQL EXPLAIN audit.
 *
 * Lock note (MySQL 8 / InnoDB): ADD INDEX on `conversations` uses INPLACE/NONE online DDL
 * when supported, taking only a brief metadata lock. Strictly additive and safe to rollback.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('conversations')
            || ! Schema::hasColumn('conversations', 'business_id')
            || ! Schema::hasColumn('conversations', 'last_message_at')) {
            return;
        }

        if ($this->hasIndex('conversations', 'conversations_biz_last_msg_idx')) {
            return;
        }

        Schema::table('conversations', function (Blueprint $table) {
            $table->index(['business_id', 'last_message_at'], 'conversations_biz_last_msg_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('conversations')) {
            return;
        }

        if (! $this->hasIndex('conversations', 'conversations_biz_last_msg_idx')) {
            return;
        }

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex('conversations_biz_last_msg_idx');
        });
    }

    private function hasIndex(string $table, string $indexName): bool
    {
        $driver = DB::getDriverName();
        if ($driver === 'mysql' || $driver === 'mariadb') {
            $rows = DB::select('SHOW INDEX FROM `'.$table.'` WHERE Key_name = ?', [$indexName]);

            return $rows !== [];
        }
        if ($driver === 'sqlite') {
            $rows = DB::select("PRAGMA index_list('{$table}')");
            foreach ($rows as $row) {
                if (($row->name ?? null) === $indexName) {
                    return true;
                }
            }

            return false;
        }

        return false;
    }
};
