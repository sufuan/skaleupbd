<?php

namespace App\Jobs;

use App\Models\ChatMessage;
use App\Services\Ai\Pipeline\AiPipelineOrchestrator;
use App\Services\Ai\Pipeline\MessageNormalizer;
use App\Services\Messaging\VoiceMediaService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Shared queued voice job (legacy Rule Brain permanently retired).
 *
 * - Seller outgoing echoes: recovers/stores audio ONLY (never triggers AI or transcription).
 * - Customer incoming voice: recovers/stores audio, transcribes via MessageNormalizer,
 *   and dispatches ONLY the Unified AI v2 Commerce Pipeline (AiPipelineOrchestrator)
 *   while strictly respecting ai_paused / human takeover.
 */
class ProcessVoiceMessageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [15, 60, 180];

    public int $timeout = 60;

    public function __construct(public int $messageId) {}

    public function handle(
        VoiceMediaService $voiceMedia,
        MessageNormalizer $normalizer,
        AiPipelineOrchestrator $orchestrator,
    ): void {
        $msg = ChatMessage::find($this->messageId);
        if (! $msg || ! in_array(strtolower((string) $msg->attachment_type), ['audio', 'voice'], true)) {
            return;
        }
        $conv = $msg->conversation;
        if (! $conv || (int) $conv->business_id <= 0 || (int) $conv->business_id !== (int) $msg->business_id) {
            return;
        }

        // Seller outgoing voice echo: cache media for playback only, NEVER trigger AI!
        if ($msg->direction === 'out') {
            $voiceMedia->recoverAndStoreAudio($msg, $conv, true);

            return;
        }

        // Customer incoming voice: prepare local audio + transcript cleanly.
        $normalizer->prepareVoiceMessageOnly($msg, $conv);

        // Respect human takeover & avoid duplicate replies.
        $alreadyAnswered = ChatMessage::where('business_id', (int) $conv->business_id)
            ->where('conversation_id', $conv->id)
            ->where('direction', 'out')
            ->where('sender', 'ai')
            ->where('id', '>', $msg->id)
            ->exists();
        if ($alreadyAnswered || (bool) $conv->ai_paused) {
            return;
        }

        $orchestrator->dispatchIfEnabled($conv, $msg);
    }

    public function failed(\Throwable $e): void
    {
        Log::error('ProcessVoiceMessageJob failed permanently', [
            'message_id' => $this->messageId,
            'error_class' => get_class($e),
        ]);
    }
}
