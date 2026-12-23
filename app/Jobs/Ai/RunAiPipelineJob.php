<?php

namespace App\Jobs\Ai;

use App\Services\Ai\AiLog;
use App\Services\Ai\Pipeline\AiPipelineOrchestrator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

/**
 * Debounced, unique-until-processing queued job for the AI-first pipeline.
 *
 * Uses ShouldBeUniqueUntilProcessing (NOT ShouldBeUnique) so duplicate webhooks
 * during the debounce window collapse into ONE job, while messages arriving
 * mid-run or stale-run self-dispatches are NEVER silently dropped!
 */
class RunAiPipelineJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    /** @var list<int> */
    public array $backoff = [10, 30];

    public int $uniqueFor = 120;

    public function __construct(
        public readonly int $conversationId,
        public readonly ?int $triggerMessageId = null,
    ) {}

    public function uniqueId(): string
    {
        return 'ai-pipeline-conv-'.$this->conversationId;
    }

    public function handle(AiPipelineOrchestrator $orchestrator): void
    {
        try {
            Cache::put('ai:heartbeat:worker', now()->toDateTimeString(), now()->addHours(24));
            $orchestrator->runForConversation($this->conversationId, $this->triggerMessageId);
        } catch (\Throwable $e) {
            AiLog::error('pipeline_job_failed', [
                'conversation_id' => $this->conversationId,
                'trigger_message_id' => $this->triggerMessageId,
                'error_class' => get_class($e),
            ]);
        }
    }
}
