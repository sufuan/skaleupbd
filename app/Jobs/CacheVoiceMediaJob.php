<?php

namespace App\Jobs;

use App\Models\ChatMessage;
use App\Services\Messaging\VoiceMediaService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Bounded, idempotent background media recovery & local caching job for voice messages.
 *
 * - Used for seller outgoing voice echoes (NEVER triggers AI reply or customer transcription).
 * - Used for delayed media recovery when an upstream webhook omits audio URL initially.
 */
class CacheVoiceMediaJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    /** @var list<int> */
    public array $backoff = [15, 45];

    public int $timeout = 45;

    public function __construct(public readonly int $messageId) {}

    public function handle(VoiceMediaService $voiceMedia): void
    {
        $msg = ChatMessage::find($this->messageId);
        if (! $msg || ! in_array(strtolower((string) $msg->attachment_type), ['audio', 'voice'], true)) {
            return;
        }

        $conv = $msg->conversation;
        if (! $conv || (int) $conv->business_id <= 0 || (int) $conv->business_id !== (int) $msg->business_id) {
            return;
        }

        $voiceMedia->recoverAndStoreAudio($msg, $conv, true);
    }
}
