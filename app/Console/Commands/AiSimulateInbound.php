<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Conversation;
use App\Services\Ai\Pipeline\AiPipelineOrchestrator;
use App\Services\Ai\SchemaGuard;
use App\Services\Ai\SellerAiSettingsService;
use App\Services\MetaGraphService;
use App\Services\RuleBrainService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Safe simulation test command (Phase 5 Item 9).
 *
 * Feeds a synthetic customer message/voice/image/post/comment through the SAME
 * ingestion path as a real webhook, while enforcing strict safety guards:
 *   1. REFUSES when APP_ENV is `production`.
 *   2. REFUSES any shop that is NOT Demo Shop (`demo-shop`) or `[AI-TEST]`-prefixed.
 *   3. NEVER dispatches to Meta, Zernio, or any real customer (outbound is stubbed
 *      in-process to record locally only).
 *   4. NEVER prints secrets.
 */
class AiSimulateInbound extends Command
{
    protected $signature = 'ai:simulate-inbound
        {--business= : Target business ID (MUST be Demo Shop or [AI-TEST] shop)}
        {--contact= : Contact external ID / name (will be prefixed with [AI-TEST] if needed)}
        {--text= : Inbound message text}
        {--channel=facebook : Channel (facebook|instagram|whatsapp|tiktok)}
        {--platform= : Alias for --channel (facebook|instagram|whatsapp|tiktok)}
        {--voice= : Simulate a voice attachment placeholder/path}
        {--image= : Simulate an image attachment placeholder/path}
        {--post-id= : Attach a post/ad referral post_id}
        {--comment : Simulate an inbound post comment instead of a DM}
        {--sync : Run AiPipelineOrchestrator synchronously right after ingestion}';

    protected $description = 'Safely simulate an inbound customer message through the real ingestion path (Demo Shop / [AI-TEST] only, never sends externally)';

    public function handle(
        RuleBrainService $brain,
        SellerAiSettingsService $sellerSettings,
    ): int {
        // Hard Guard 1: NEVER run in production.
        if (app()->environment('production') || strtolower((string) config('app.env')) === 'production') {
            $this->error('REFUSED: ai:simulate-inbound cannot run when APP_ENV is production.');

            return self::FAILURE;
        }

        $bizId = (int) ($this->option('business') ?? 0);
        if ($bizId <= 0) {
            $this->error('Missing required --business=<id>.');

            return self::FAILURE;
        }

        $business = Business::find($bizId);
        if (! $business) {
            $this->error("Business #{$bizId} not found.");

            return self::FAILURE;
        }

        // Hard Guard 2: ONLY Demo Shop or [AI-TEST] shops are allowed.
        $isDemo = strtolower((string) $business->public_id) === 'demo-shop'
            || strtolower(trim((string) $business->name)) === 'demo shop';
        $isAiTest = str_starts_with((string) $business->name, '[AI-TEST]')
            || str_starts_with(strtolower((string) $business->public_id), 'ai-test');

        if (! $isDemo && ! $isAiTest) {
            $this->error("REFUSED: Business #{$bizId} ({$business->name}) is neither Demo Shop nor an [AI-TEST] shop.");

            return self::FAILURE;
        }

        $channel = strtolower(trim((string) ($this->option('platform') ?: $this->option('channel') ?: 'facebook')));
        if (! in_array($channel, ['facebook', 'instagram', 'whatsapp', 'tiktok'], true)) {
            $channel = 'facebook';
        }

        $contactRaw = trim((string) ($this->option('contact') ?: '[AI-TEST] Contact'));
        $contactName = str_starts_with($contactRaw, '[AI-TEST]') ? $contactRaw : '[AI-TEST] '.$contactRaw;
        $extId = 'ai-test-'.substr(sha1($bizId.'|'.$channel.'|'.$contactName), 0, 16);

        $text = trim((string) ($this->option('text') ?? ''));
        $voice = trim((string) ($this->option('voice') ?? ''));
        $image = trim((string) ($this->option('image') ?? ''));
        $postId = trim((string) ($this->option('post-id') ?? ''));
        $isComment = (bool) $this->option('comment');

        if ($text === '' && $voice === '' && $image === '') {
            $this->error('Provide at least one of --text, --voice, or --image.');

            return self::FAILURE;
        }

        // Hard Guard 3: Stub outbound MetaGraphService so NOTHING ever goes to Meta/Zernio/real customers!
        $recordedOutbound = [];
        $stubGraph = new class($recordedOutbound) extends MetaGraphService
        {
            /** @var array<int, array<string, mixed>> */
            public array $sent = [];

            public function __construct(&$log)
            {
                $this->sent = &$log;
            }

            public function dispatch(ChatMessage $message): array
            {
                $meta = (array) ($message->meta ?? []);
                $meta['simulated_outbound'] = true;
                $meta['send_status'] = 'simulated';
                $message->meta = $meta;
                $message->save();
                $this->sent[] = ['type' => 'dm', 'message_id' => $message->id, 'body' => $message->body];

                return [true, null];
            }

            public function dispatchQuickReplies(ChatMessage $message, array $quickReplies): array
            {
                $meta = (array) ($message->meta ?? []);
                $meta['simulated_outbound'] = true;
                $meta['send_status'] = 'simulated';
                $message->meta = $meta;
                $message->save();
                $this->sent[] = ['type' => 'dm_quick_replies', 'message_id' => $message->id, 'body' => $message->body, 'quick_replies' => $quickReplies];

                return [true, null];
            }

            public function replyToComment(Comment $comment, string $body): array
            {
                $this->sent[] = ['type' => 'comment_reply', 'comment_id' => $comment->id, 'body' => $body];

                return [true, null];
            }

            public function privateReplyToComment(Comment $comment, string $body): array
            {
                $this->sent[] = ['type' => 'private_reply', 'comment_id' => $comment->id, 'body' => $body];

                return [true, null];
            }
        };
        app()->instance(MetaGraphService::class, $stubGraph);
        // Ensure any synchronous job dispatched inside storeIncoming() also receives the stubbed MetaGraphService!
        app()->forgetInstance(\App\Services\Ai\Pipeline\OutboundReplySender::class);
        app()->forgetInstance(AiPipelineOrchestrator::class);

        if ($isComment) {
            $comment = Comment::create([
                'business_id' => $bizId,
                'channel' => $channel === 'whatsapp' ? 'facebook' : $channel,
                'external_id' => 'sim-cmt-'.Str::random(10),
                'post_id' => $postId !== '' ? $postId : 'sim-post-1',
                'post_label' => $postId !== '' ? "Post {$postId}" : '[AI-TEST] Post',
                'author_name' => $contactName,
                'author_ref' => $extId,
                'body' => $text !== '' ? $text : '[simulated comment]',
                'status' => 'awaiting',
            ]);
            $reply = $brain->handleComment($comment);

            $this->line(json_encode([
                'ok' => true,
                'kind' => 'comment',
                'business_id' => $bizId,
                'comment_id' => $comment->id,
                'reply_id' => $reply?->id,
                'reply_status' => $reply?->status,
                'reply_body' => $reply?->body,
                'outbound_stubbed' => count($recordedOutbound),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        // Conversation lookup/create via the exact same key used by real webhooks
        $conv = Conversation::firstOrCreate(
            ['business_id' => $bizId, 'channel' => $channel, 'external_id' => $extId],
            [
                'customer_name' => $contactName,
                'ai_paused' => false,
                'needs_human' => false,
                'last_message_at' => now(),
                'last_inbound_at' => now(),
                'window_expires_at' => now()->addHours(24),
            ],
        );
        $conv->forceFill([
            'customer_name' => $contactName,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
            'window_expires_at' => now()->addHours(24),
        ])->save();

        $attachment = null;
        if ($voice !== '') {
            $attachment = ['type' => 'audio', 'path' => $voice, 'meta' => ['simulated' => true, 'voice' => true]];
        } elseif ($image !== '') {
            $attachment = ['type' => 'image', 'path' => $image, 'meta' => ['simulated' => true]];
        }

        $referral = null;
        if ($postId !== '') {
            $referral = [
                'source' => 'ADS',
                'type' => 'OPEN_THREAD',
                'ads_context_data' => ['post_id' => $postId],
            ];
        }

        // Feed through the REAL webhook storage path: RuleBrainService::storeIncoming()!
        $incoming = $brain->storeIncoming($conv, $text, array_filter([
            'external_id' => 'sim-msg-'.Str::random(12),
            'attachment' => $attachment,
            'referral' => $referral,
        ], fn ($v) => $v !== null));

        $pipelineMode = $sellerSettings->pipelineMode($bizId);
        $aiRun = null;
        $legacyReply = null;

        if ($pipelineMode === 'legacy') {
            $legacyReply = $brain->processPending($conv);
        } elseif ($this->option('sync')) {
            // Re-resolve orchestrator with our stubbed MetaGraphService bound!
            app()->forgetInstance(\App\Services\Ai\Pipeline\OutboundReplySender::class);
            app()->forgetInstance(AiPipelineOrchestrator::class);
            $aiRun = app(AiPipelineOrchestrator::class)->runForConversation($conv->id, $incoming->id);
            if ($aiRun === null && SchemaGuard::hasTable('ai_runs')) {
                $aiRun = \App\Models\AiRun::forBusiness($bizId)
                    ->where('conversation_id', $conv->id)
                    ->where('inbound_message_id', $incoming->id)
                    ->latest('id')
                    ->first();
            }
        }

        $this->line(json_encode([
            'ok' => true,
            'kind' => 'dm',
            'business_id' => $bizId,
            'pipeline_mode' => $pipelineMode,
            'conversation_id' => $conv->id,
            'inbound_message_id' => $incoming->id,
            'ai_run_id' => $aiRun?->id,
            'final_action' => $aiRun?->final_action,
            'fallback_level' => $aiRun?->fallback_level,
            'draft_text' => $aiRun?->draft_text,
            'reply_message_id' => $aiRun?->reply_message_id,
            'legacy_reply_id' => $legacyReply?->id,
            'legacy_reply_body' => $legacyReply?->body,
            'outbound_stubbed' => count($recordedOutbound),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
