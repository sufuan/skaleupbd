<?php

namespace App\Jobs;

use App\Models\AiActivity;
use App\Models\ChatMessage;
use App\Services\ImageMatchService;
use App\Services\MetaGraphService;
use App\Services\RuleBrainService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * A customer sent a photo. Download it (Meta CDN hosts only, size cap),
 * identify the product — the customer's own caption, then perceptual
 * hash, then vision over a shortlist — and act on the confidence code
 * decides: high = answer, medium = ask with the product name, low = a
 * human. (The conversation's focus product is never an identification:
 * batch 16 — and a caption identifies only by the words it carries,
 * never through the focus standing behind it: batch 17.) If the
 * caption flow already produced an AI reply, this job stays out.
 */
class ProcessMediaMessageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [15, 60, 180];

    public int $timeout = 60;

    public function __construct(public int $messageId)
    {
    }

    public function handle(RuleBrainService $brain, MetaGraphService $graph, ImageMatchService $matcher): void
    {
        $msg = ChatMessage::find($this->messageId);
        if (!$msg || $msg->attachment_type !== 'image') {
            return;
        }
        $conv = $msg->conversation;
        if (! $conv || (int) $conv->business_id <= 0 || (int) $conv->business_id !== (int) $msg->business_id) {
            return;
        }

        // Unified per-conversation lock shared with ProcessAiReplyJob (Owner Revision #2):
        // guarantees text and image bursts NEVER race on the same conversation.
        $lock = \Illuminate\Support\Facades\Cache::lock('ai-pending-' . $conv->id, 120);
        if (! $lock->acquire()) {
            // Re-dispatch slightly later rather than dropping the image silently
            if (! (app('queue')->connection() instanceof \Illuminate\Queue\SyncQueue)) {
                self::dispatch($this->messageId)->delay(now()->addSeconds(3));
            }

            return;
        }
        try {
            $this->handleLocked($msg, $conv, $brain, $graph, $matcher);
        } finally {
            try {
                $lock->release();
            } catch (\Throwable) {
            }
        }
    }

    private function handleLocked(ChatMessage $msg, \App\Models\Conversation $conv, RuleBrainService $brain, MetaGraphService $graph, ImageMatchService $matcher): void
    {
        $conv->refresh();
        $biz = (int) $conv->business_id;
        if ($biz <= 0 || $biz !== (int) $msg->business_id) {
            return;
        }
        $answered = ChatMessage::where('business_id', $biz)
            ->where('conversation_id', $conv->id)
            ->where('direction', 'out')->where('sender', 'ai')->where('id', '>', $msg->id)->exists();
        if ($answered) {
            return;
        }
        // Respect active human takeover (Owner Revision #6): if a seller replied recently, stay silent.
        $pauseMins = max(5, (int) config('ai_commerce.human_takeover.pause_minutes', 30));
        $recentHuman = ChatMessage::where('business_id', $biz)
            ->where('conversation_id', $conv->id)
            ->where('direction', 'out')
            ->whereIn('sender', ['staff', 'human', 'seller', 'agent'])
            ->where('created_at', '>=', now()->subMinutes($pauseMins))
            ->exists();
        if ($recentHuman || $conv->ai_paused) {
            return;
        }

        $meta = (array) ($msg->meta ?? []);
        $meta['processed'] = true;
        $msg->meta = $meta;
        $msg->save();
        $biz = (int) $msg->business_id;

        $path = $msg->attachment_path;
        if (! $path) {
            $path = $this->download($msg, $graph);
            if (! $path) {
                // Safe fallback (Owner Revision #6): NEVER guess single product or ask name/address!
                $conv->needs_human = true;
                $conv->save();
                $reply = $brain->simpleReply($conv, 'একটু অপেক্ষা করুন, আমাদের প্রতিনিধি ছবিটা দেখে আপনাকে জানাচ্ছেন।', 'image_download_failed');
                if ($reply) {
                    $graph->dispatch($reply);
                }

                return;
            }
            $msg->attachment_path = $path;
            $msg->save();
        }

        // Category-first Visual & Image-Embedding Match (Section 2)
        $abs = Storage::disk('public')->path($path);
        $bytes = is_file($abs) ? (string) file_get_contents($abs) : '';
        $mime = $bytes !== '' ? (string) (mime_content_type($abs) ?: 'image/jpeg') : 'image/jpeg';
        $visual = app(\App\Services\Ai\ProductVisualMatchService::class);
        $vMatch = $bytes !== ''
            ? $visual->matchCustomerImage($biz, $bytes, $mime, (int) $conv->id)
            : ['verdict' => 'VISION_FAILED', 'image_kind' => 'unknown', 'product' => null, 'candidates' => [], 'confidence' => 0.0, 'category_match' => false, 'detected_category' => '', 'detected_item_bn' => '', 'color_variant_diff' => false, 'reason' => 'Empty image bytes', 'method' => 'empty'];

        $verdict = (string) ($vMatch['verdict'] ?? 'VISION_FAILED');
        $state = (array) ($conv->state_data ?? []);
        $state['last_image_verdict'] = $verdict;
        $state['last_image_at'] = now()->timestamp;
        $state['last_image_detected_bn'] = (string) ($vMatch['detected_item_bn'] ?? '');

        $meta = (array) ($msg->meta ?? []);
        $meta['vision_verdict'] = $verdict;
        $meta['vision_confidence'] = $vMatch['confidence'] ?? 0.0;
        $meta['vision_category'] = $vMatch['detected_category'] ?? '';
        $msg->meta = $meta;
        $msg->save();

        // 1. Payment screenshot -> NEVER verify payment automatically, hand to seller!
        if ($verdict === 'PAYMENT_PROOF') {
            $conv->state_data = $state;
            $conv->needs_human = true;
            $conv->save();
            AiActivity::create(['business_id' => $biz, 'conversation_id' => $conv->id, 'action' => 'payment_proof_handoff', 'detail' => $conv->customer_name . ' — payment screenshot received', 'source' => 'image']);
            $reply = $brain->simpleReply($conv, 'পেমেন্টের স্ক্রিনশট পেয়েছি। আমাদের প্রতিনিধি যাচাই করে একটু পরেই জানাচ্ছেন।', 'payment_proof_hold');
            if ($reply) {
                $graph->dispatch($reply);
            }

            return;
        }

        // 2. Blurry / dark image -> ask clearer photo + flag human, NEVER guess!
        if ($verdict === 'BLURRY') {
            $conv->state_data = $state;
            $conv->needs_human = true;
            $conv->save();
            $reply = $brain->simpleReply($conv, 'ছবিটা একটু অস্পষ্ট দেখাচ্ছে। অনুগ্রহ করে একটু পরিষ্কার ছবি পাঠাবেন? অথবা একটু অপেক্ষা করুন, আমাদের প্রতিনিধি দেখে জানাচ্ছেন।', 'image_blurry');
            if ($reply) {
                $graph->dispatch($reply);
            }

            return;
        }

        // 3. Multiple products in one photo -> ask which one customer wants
        if ($verdict === 'MULTI_PRODUCT') {
            $conv->state_data = $state;
            $conv->save();
            $reply = $brain->simpleReply($conv, 'ছবিতে একাধিক পণ্য দেখা যাচ্ছে — আপনি ঠিক কোনটি নিতে চাচ্ছেন একটু জানালে দাম ও স্টক বলে দিচ্ছি।', 'image_multi_product');
            if ($reply) {
                $graph->dispatch($reply);
            }

            return;
        }

        // 4. Irrelevant image / meme / chat screenshot -> polite reply, NEVER say "আছে"!
        if ($verdict === 'IRRELEVANT') {
            $conv->state_data = $state;
            $conv->save();
            $reply = $brain->simpleReply($conv, 'কীভাবে সাহায্য করতে পারি? কোনো পণ্যের দাম বা স্টক জানতে চাইলে পণ্যের নাম বা ছবি পাঠান।', 'image_irrelevant');
            if ($reply) {
                $graph->dispatch($reply);
            }

            return;
        }

        // 5. Vision API failed -> Safe fallback (Owner Revision #6): NEVER say "আছে", NEVER guess price, NEVER ask name/address!
        if ($verdict === 'VISION_FAILED') {
            $conv->state_data = $state;
            $conv->needs_human = true;
            $conv->save();
            AiActivity::create(['business_id' => $biz, 'conversation_id' => $conv->id, 'action' => 'vision_failed_handoff', 'detail' => $conv->customer_name . ' — vision unavailable, holding for human', 'source' => 'image']);
            $reply = $brain->simpleReply($conv, 'একটু অপেক্ষা করুন, আমাদের প্রতিনিধি ছবিটা দেখে আপনাকে জানাচ্ছেন।', 'vision_failed_hold');
            if ($reply) {
                $graph->dispatch($reply);
            }

            return;
        }

        // 6. NOT_FOUND (e.g. trousers in a three-piece shop!) -> Politely say NOT AVAILABLE + show real shop alternatives!
        if ($verdict === 'NOT_FOUND') {
            $conv->product_id = null;
            if (\App\Services\Ai\SchemaGuard::hasColumn('conversations', 'commerce_state')) {
                $conv->commerce_state = \App\Services\Ai\ConversationStateMachine::BROWSING;
            }
            unset($state['image_confirm']);
            $conv->state_data = $state;
            $conv->save();

            AiActivity::create([
                'business_id' => $biz,
                'conversation_id' => $conv->id,
                'action' => 'image_not_found',
                'detail' => $conv->customer_name . ' — unmatched item: ' . ($vMatch['detected_category'] ?: 'unknown'),
                'source' => 'image',
            ]);

            $itemLabel = trim((string) ($vMatch['detected_item_bn'] ?? ''));
            $alts = \App\Models\Product::where('business_id', $biz)
                ->where('is_active', true)
                ->where('type', '!=', 'wrap')
                ->orderBy('id')
                ->limit(3)
                ->get()
                ->filter(fn (\App\Models\Product $p) => ! $p->manage_stock || $p->availableOrderUnits() > 0)
                ->map(fn (\App\Models\Product $p) => $p->name . ' (' . number_format($p->effectivePrice()) . ' টাকা)')
                ->values()
                ->all();

            $notFoundMsg = 'দুঃখিত, এই পণ্যটি' . ($itemLabel !== '' ? " ({$itemLabel})" : '') . ' বর্তমানে আমাদের কাছে নেই।';
            if ($alts !== []) {
                $notFoundMsg .= ' আমাদের কাছে এখন আছে: ' . implode(', ', $alts) . ' — এর কোনোটা দেখতে চাইলে জানাবেন।';
            }
            $reply = $brain->simpleReply($conv, $notFoundMsg, 'image_not_found');
            if ($reply) {
                $graph->dispatch($reply);
            }

            return;
        }

        // 7. UNSURE -> show options or hand off to seller, NEVER jump to collecting address!
        if ($verdict === 'UNSURE') {
            /** @var list<Product> $cands */
            $cands = (array) ($vMatch['candidates'] ?? []);
            $topCand = $vMatch['product'] ?? ($cands[0] ?? null);
            if ($topCand) {
                $state['image_confirm'] = [
                    'product_id' => $topCand->id,
                    'candidate_ids' => array_map(fn (Product $p) => $p->id, array_slice($cands, 0, 3)),
                    'message_id' => $msg->id,
                    'at' => now()->timestamp,
                ];
                $conv->state_data = $state;
                $conv->needs_human = true;
                $conv->save();

                $colorNote = ! empty($vMatch['color_variant_diff']) ? ' (একই ডিজাইনের অন্য কালার হতে পারে)' : '';
                $optNames = array_map(fn (Product $p) => $p->name . ' — ' . number_format($p->effectivePrice()) . ' টাকা', array_slice($cands, 0, 3));
                $askText = count($optNames) > 1
                    ? "ছবিটার সাথে আমাদের এই পণ্যগুলো কাছাকাছি মনে হচ্ছে{$colorNote}:\n- " . implode("\n- ", $optNames) . "\nআপনি কোনটা চাচ্ছেন একটু জানাবেন? অথবা আমাদের প্রতিনিধি দেখে জানাচ্ছেন।"
                    : "এটি কি আমাদের {$topCand->name} (" . number_format($topCand->effectivePrice()) . " টাকা){$colorNote}? হ্যাঁ অথবা না বলুন।";

                $reply = $brain->simpleReply($conv, $askText, 'image_unsure');
                if ($reply) {
                    $graph->dispatch($reply);
                }

                return;
            }
            $conv->state_data = $state;
            $conv->needs_human = true;
            $conv->save();
            $reply = $brain->simpleReply($conv, 'একটু অপেক্ষা করুন, আমাদের প্রতিনিধি ছবিটা দেখে আপনাকে জানাচ্ছেন।', 'image_unsure_hold');
            if ($reply) {
                $graph->dispatch($reply);
            }

            return;
        }

        // 8. MATCH -> Show product photo, exact price & stock, and ask "এটাই কি চাচ্ছেন?"
        // NEVER collect name/address before customer explicitly confirms the product!
        /** @var Product $matched */
        $matched = $vMatch['product'];
        $state['image_confirm'] = [
            'product_id' => $matched->id,
            'message_id' => $msg->id,
            'at' => now()->timestamp,
        ];
        $conv->state_data = $state;
        if (\App\Services\Ai\SchemaGuard::hasColumn('conversations', 'commerce_state')) {
            $conv->commerce_state = \App\Services\Ai\ConversationStateMachine::BROWSING;
        }
        $conv->save();

        if (! empty($matched->image)) {
            $img = (string) $matched->image;
            $graph->sendImage($conv, str_starts_with($img, 'http') ? $img : url('/storage/' . ltrim($img, '/')));
        }
        $avail = $matched->availableOrderUnits();
        $stockLabel = (! $matched->manage_stock || $avail > 0) ? "স্টকে আছে" : "এই মুহূর্তে স্টকে নেই";
        $confirmBody = "{$matched->name} — দাম " . number_format($matched->effectivePrice()) . " টাকা ({$stockLabel})। এটাই কি চাচ্ছেন? হ্যাঁ অথবা না বলুন।";
        $reply = $brain->simpleReply($conv, $confirmBody, 'image_confirm');
        if ($reply) {
            $graph->dispatchQuickReplies($reply, [
                ['title' => 'হ্যাঁ, এটাই', 'payload' => 'IMG_CONFIRM_YES'],
                ['title' => 'না, এটা না', 'payload' => 'IMG_CONFIRM_NO'],
            ]);
        }
    }

    /** Fetch the photo from Meta's CDN (allowlisted hosts), cap 8 MB, images only. */
    private function download(ChatMessage $msg, MetaGraphService $graph): ?string
    {
        $meta = (array) ($msg->attachment_meta ?? []);
        $url = (string) ($meta['url'] ?? '');
        $headers = [];
        $conv = $msg->conversation;
        if ($conv && $conv->channel === 'whatsapp' && !empty($meta['media_id'])) {
            $cfg = $graph->configForConversation($conv);
            if (empty($cfg['token'])) {
                return null;
            }
            try {
                $res = Http::timeout(15)->withToken($cfg['token'])->get('https://graph.facebook.com/v21.0/' . $meta['media_id']);
                $url = (string) ($res->json('url') ?? '');
            } catch (\Throwable) {
                return null;
            }
            if ($url === '') {
                return null;
            }
            $headers = ['Authorization' => 'Bearer ' . $cfg['token']];
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $ok = false;
        foreach (['fbcdn.net', 'cdninstagram.com', 'whatsapp.net', 'zernio.com', 'tiktokcdn.com', 'tiktokcdn-us.com', 'ibyteimg.com', 'byteoversea.com'] as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.'.$suffix) || str_ends_with($host, $suffix)) {
                $ok = true;
                break;
            }
        }
        if (!$ok || $url === '') {
            return null;
        }
        try {
            $res = Http::timeout(20)->withHeaders($headers)->get($url);
            if (!$res->successful()) {
                return null;
            }
            $bytes = $res->body();
            $mime = (string) ($res->header('Content-Type') ?? '');
        } catch (\Throwable) {
            return null;
        }
        if (strlen($bytes) > 8 * 1024 * 1024) {
            return null;
        }
        // Detect real image MIME even when TikTok/Zernio CDN serves application/octet-stream
        if (! str_starts_with(strtolower($mime), 'image/')) {
            if (function_exists('finfo_open')) {
                $fi = @finfo_open(FILEINFO_MIME_TYPE);
                if ($fi) {
                    $detected = (string) (@finfo_buffer($fi, $bytes) ?: '');
                    @finfo_close($fi);
                    if (str_starts_with(strtolower($detected), 'image/')) {
                        $mime = $detected;
                    }
                }
            }
            if (! str_starts_with(strtolower($mime), 'image/')) {
                return null;
            }
        }
        $ext = str_contains(strtolower($mime), 'png') ? 'png' : (str_contains(strtolower($mime), 'webp') ? 'webp' : 'jpg');
        $rel = 'chat-media/' . $msg->business_id . '/' . $msg->id . '.' . $ext;
        Storage::disk('public')->put($rel, $bytes);

        return $rel;
    }

    private function singleActiveProduct(int $biz): ?\App\Models\Product
    {
        $sellable = \App\Models\Product::where('business_id', $biz)
            ->when(\App\Services\Ai\SchemaGuard::hasColumn('products', 'is_active'), fn ($q) => $q->where('is_active', true))
            ->orderBy('id')
            ->limit(3)
            ->get()
            ->filter(fn (\App\Models\Product $p) => (float) $p->effectivePrice() > 0)
            ->values();

        return $sellable->count() === 1 ? $sellable->first() : null;
    }

    public function failed(\Throwable $e): void
    {
        \Illuminate\Support\Facades\Log::error('ProcessMediaMessageJob failed permanently', [
            'message_id' => $this->messageId,
            'error' => $e->getMessage(),
        ]);
    }
}
