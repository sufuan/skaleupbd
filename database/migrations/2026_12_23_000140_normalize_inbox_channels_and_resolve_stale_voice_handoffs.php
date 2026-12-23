<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Inbox Phase 1:
 *  1. Normalize inconsistent `conversations.channel` values (e.g. 'messenger', 'fb', 'Facebook' -> 'facebook')
 *     reversibly (storing original values in settings key `migration.inbox_channel_norm_backup`).
 *  2. Auto-resolve stale `open` handoffs with `reason_code = 'voice_transcription_failed'` where a newer
 *     outbound sent reply already exists on the conversation, clearing stale red errors.
 *
 * Additive / data-cleanup only — zero columns dropped or altered.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('conversations') && Schema::hasColumn('conversations', 'channel')) {
            $map = [
                'messenger' => 'facebook',
                'Messenger' => 'facebook',
                'FACEBOOK' => 'facebook',
                'Facebook' => 'facebook',
                'fb' => 'facebook',
                'FB' => 'facebook',
                'WhatsApp' => 'whatsapp',
                'WHATSAPP' => 'whatsapp',
                'wa' => 'whatsapp',
                'WA' => 'whatsapp',
                'Instagram' => 'instagram',
                'INSTAGRAM' => 'instagram',
                'ig' => 'instagram',
                'IG' => 'instagram',
                'TikTok' => 'tiktok',
                'TIKTOK' => 'tiktok',
                'tt' => 'tiktok',
                'TT' => 'tiktok',
            ];

            $backup = [];
            foreach ($map as $bad => $good) {
                // Exact case-sensitive match in PHP so MySQL utf8mb4_unicode_ci never flags already-canonical rows.
                $ids = DB::table('conversations')
                    ->where('channel', $bad)
                    ->get(['id', 'channel'])
                    ->filter(fn ($r) => (string) $r->channel === $bad)
                    ->pluck('id')
                    ->all();
                if ($ids !== []) {
                    $backup[$bad] = $ids;
                    DB::table('conversations')->whereIn('id', $ids)->update(['channel' => $good]);
                }
            }

            if ($backup !== [] && Schema::hasTable('settings')) {
                $payload = ['value' => json_encode($backup), 'updated_at' => now(), 'created_at' => now()];
                if (Schema::hasColumn('settings', 'type')) {
                    $payload['type'] = 'json';
                }
                if (Schema::hasColumn('settings', 'group')) {
                    $payload['group'] = 'system';
                }
                DB::table('settings')->updateOrInsert(
                    ['key' => 'migration.inbox_channel_norm_backup'],
                    $payload
                );
            }
        }

        // Resolve stale voice_transcription_failed handoffs where a later sent reply already succeeded
        if (Schema::hasTable('handoffs') && Schema::hasTable('chat_messages')) {
            $staleHandoffs = DB::table('handoffs')
                ->whereIn('status', ['open', 'claimed'])
                ->where('reason_code', 'voice_transcription_failed')
                ->get(['id', 'conversation_id', 'created_at']);

            foreach ($staleHandoffs as $h) {
                $hasLaterSuccess = DB::table('chat_messages')
                    ->where('conversation_id', $h->conversation_id)
                    ->where('direction', 'out')
                    ->where('status', 'sent')
                    ->where('created_at', '>=', $h->created_at)
                    ->exists();

                if ($hasLaterSuccess) {
                    DB::table('handoffs')->where('id', $h->id)->update([
                        'status' => 'resolved',
                        'resolved_at' => now(),
                        'resolution_note' => 'Auto-resolved: subsequent voice/AI reply succeeded',
                        'updated_at' => now(),
                    ]);

                    $otherOpen = DB::table('handoffs')
                        ->where('conversation_id', $h->conversation_id)
                        ->whereIn('status', ['open', 'claimed'])
                        ->exists();
                    if (! $otherOpen && Schema::hasTable('conversations')) {
                        DB::table('conversations')->where('id', $h->conversation_id)->update(['needs_human' => false]);
                    }
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('settings') && Schema::hasTable('conversations')) {
            $raw = DB::table('settings')->where('key', 'migration.inbox_channel_norm_backup')->value('value');
            $backup = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($backup)) {
                foreach ($backup as $orig => $ids) {
                    if (is_array($ids) && $ids !== []) {
                        DB::table('conversations')->whereIn('id', $ids)->update(['channel' => $orig]);
                    }
                }
                DB::table('settings')->where('key', 'migration.inbox_channel_norm_backup')->delete();
            }
        }
    }
};
