<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Settings -> Deletion Logs restore: orders are hard-deleted, so the log
// row carries a snapshot of the order + items taken at deletion time and
// the restore stamp once it has been brought back.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deletion_logs', function (Blueprint $table) {
            if (! Schema::hasColumn('deletion_logs', 'snapshot')) {
                $table->json('snapshot')->nullable();
            }
            if (! Schema::hasColumn('deletion_logs', 'restored_at')) {
                $table->timestamp('restored_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('deletion_logs', function (Blueprint $table) {
            $table->dropColumn(['snapshot', 'restored_at']);
        });
    }
};
