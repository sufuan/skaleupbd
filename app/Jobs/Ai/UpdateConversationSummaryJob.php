<?php

namespace App\Jobs\Ai;

use App\Models\Conversation;
use App\Services\Ai\Pipeline\SummaryUpdater;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Asynchronous, idempotent conversation summary updater (unique per conversation).
 */
class UpdateConversationSummaryJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $uniqueFor = 120;

    public int $tries = 2;

    public function __construct(
        public readonly int $conversationId,
        public readonly bool $forceRebuild = false,
    ) {}

    public function uniqueId(): string
    {
        return 'summary-conv-'.$this->conversationId;
    }

    public function handle(SummaryUpdater $updater): void
    {
        $conv = Conversation::find($this->conversationId);
        if (! $conv || (int) $conv->business_id <= 0) {
            return;
        }

        $updater->updateForConversation($conv, $this->forceRebuild);
    }
}
