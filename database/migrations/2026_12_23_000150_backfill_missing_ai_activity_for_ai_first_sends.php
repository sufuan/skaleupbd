<?php

use App\Services\InboxQueryService;
use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Problem 5: Backfill missing `ai_activity` rows for AI-first pipeline messages
 * (`chat_messages` where sender='ai' and status IN ('sent','draft','flagged'))
 * that were sent before OutboundReplySender logged to `ai_activity`.
 *
 * Strictly additive & idempotent — never deletes or alters existing rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ai_activity') || ! Schema::hasTable('chat_messages') || ! Schema::hasTable('conversations')) {
            return;
        }

        $msgs = DB::table('chat_messages as m')
            ->join('conversations as c', 'c.id', '=', 'm.conversation_id')
            ->where('m.sender', 'ai')
            ->where('m.direction', 'out')
            ->whereIn('m.status', ['sent', 'draft', 'flagged'])
            ->select('m.id', 'm.business_id', 'm.conversation_id', 'm.body', 'm.status', 'm.meta', 'm.created_at', 'c.customer_name', 'c.channel')
            ->orderBy('m.id')
            ->get();

        foreach ($msgs as $m) {
            $ts = $m->created_at ? Carbon::parse($m->created_at) : now();
            $exists = DB::table('ai_activity')
                ->where('business_id', $m->business_id)
                ->where('conversation_id', $m->conversation_id)
                ->whereIn('action', ['auto_sent', 'draft_created', 'handed_human'])
                ->whereBetween('created_at', [$ts->copy()->subSeconds(10), $ts->copy()->addSeconds(10)])
                ->exists();
            if ($exists) {
                continue;
            }

            $meta = is_string($m->meta) ? (json_decode($m->meta, true) ?: []) : [];
            $chNorm = InboxQueryService::normalizeChannel($m->channel);
            $chLabel = match ($chNorm) {
                'whatsapp' => 'WhatsApp',
                'instagram' => 'Instagram',
                'tiktok' => 'TikTok',
                default => 'Messenger',
            };
            $cust = InboxQueryService::cleanUtf8($m->customer_name ?: 'Customer');
            $snip = InboxQueryService::safeSnippet($m->body, 80);
            $action = $m->status === 'sent' ? 'auto_sent' : 'draft_created';

            DB::table('ai_activity')->insert([
                'business_id' => $m->business_id,
                'conversation_id' => $m->conversation_id,
                'action' => $action,
                'detail' => "{$cust} ({$chLabel}) — {$snip}",
                'source' => 'ai_first',
                'meta' => json_encode(array_filter([
                    'channel' => $chNorm,
                    'message_id' => (int) $m->id,
                    'model' => $meta['talker_model'] ?? null,
                    'cost_bdt' => $meta['cost_bdt'] ?? null,
                    'backfilled' => true,
                ], fn ($v) => $v !== null)),
                'created_at' => $ts,
                'updated_at' => $ts,
            ]);
        }
    }

    public function down(): void
    {
        // Additive backfill only; remove backfilled rows safely if rolled back
        if (Schema::hasTable('ai_activity')) {
            DB::table('ai_activity')->where('meta', 'like', '%"backfilled":true%')->delete();
        }
    }
};
