<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Call Center engine, step 1: extend call_logs for real telephony.
 *
 * Every existing read (Dashboard, History, Missed, Auto Call board) keeps working:
 *  - `minutes` stays the rounded display value (ceil(duration_sec / 60) for answered calls),
 *  - `outcome` keeps its five values,
 *  - `state` is new: rows that are still dialing / ringing / in a call carry state != 'done'
 *    and are excluded from every statistic until the call is finalised.
 */
return new class extends Migration
{
    public function up(): void
    {
        $add = [
            'direction'      => fn (Blueprint $t) => $t->string('direction', 3)->default('out'),        // out | in
            'source'         => fn (Blueprint $t) => $t->string('source', 10)->default('human'),        // human | auto
            'state'          => fn (Blueprint $t) => $t->string('state', 12)->default('done'),          // dialing | ringing | in_call | done
            'customer_id'    => fn (Blueprint $t) => $t->unsignedBigInteger('customer_id')->nullable(),
            'staff_id'       => fn (Blueprint $t) => $t->unsignedBigInteger('staff_id')->nullable(),    // seat holder (user id)
            'attempt_no'     => fn (Blueprint $t) => $t->unsignedSmallInteger('attempt_no')->default(1),
            'asterisk_id'    => fn (Blueprint $t) => $t->string('asterisk_id', 80)->nullable(),         // join key for bridge events
            'started_at'     => fn (Blueprint $t) => $t->timestamp('started_at')->nullable(),
            'answered_at'    => fn (Blueprint $t) => $t->timestamp('answered_at')->nullable(),
            'ended_at'       => fn (Blueprint $t) => $t->timestamp('ended_at')->nullable(),
            'duration_sec'   => fn (Blueprint $t) => $t->unsignedInteger('duration_sec')->default(0),   // exact seconds
            'recording_path' => fn (Blueprint $t) => $t->string('recording_path', 255)->nullable(),     // path on the VPS
            'charge'         => fn (Blueprint $t) => $t->decimal('charge', 10, 2)->nullable(),          // settled taka
            'hold_id'        => fn (Blueprint $t) => $t->unsignedBigInteger('hold_id')->nullable(),
            'token_hash'     => fn (Blueprint $t) => $t->string('token_hash', 64)->nullable(),          // one-time token, browser calls
            'end_cause'      => fn (Blueprint $t) => $t->string('end_cause', 40)->nullable(),
            'cap_hit'        => fn (Blueprint $t) => $t->string('cap_hit', 20)->nullable(),
            'dtmf_digit'     => fn (Blueprint $t) => $t->string('dtmf_digit', 2)->nullable(),
        ];

        foreach ($add as $column => $definition) {
            if (! Schema::hasColumn('call_logs', $column)) {
                Schema::table('call_logs', function (Blueprint $t) use ($definition) {
                    $definition($t);
                });
            }
        }

        Schema::table('call_logs', function (Blueprint $t) {
            $t->index('asterisk_id', 'call_logs_asterisk_id_idx');
            $t->index(['business_id', 'state'], 'call_logs_biz_state_idx');
            $t->index(['business_id', 'phone', 'direction'], 'call_logs_biz_phone_dir_idx');
        });

        // Backfill: every pre-existing row is a finished manual outgoing call.
        DB::table('call_logs')->update(['direction' => 'out', 'source' => 'human', 'state' => 'done']);
    }

    public function down(): void
    {
        Schema::table('call_logs', function (Blueprint $t) {
            $t->dropIndex('call_logs_asterisk_id_idx');
            $t->dropIndex('call_logs_biz_state_idx');
            $t->dropIndex('call_logs_biz_phone_dir_idx');
        });

        Schema::table('call_logs', function (Blueprint $t) {
            $t->dropColumn([
                'direction', 'source', 'state', 'customer_id', 'staff_id', 'attempt_no', 'asterisk_id',
                'started_at', 'answered_at', 'ended_at', 'duration_sec', 'recording_path', 'charge',
                'hold_id', 'token_hash', 'end_cause', 'cap_hit', 'dtmf_digit',
            ]);
        });
    }
};
