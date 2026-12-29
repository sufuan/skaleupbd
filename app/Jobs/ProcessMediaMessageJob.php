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
        if (!$conv) {
            return;
        }
        $answered = ChatMessage::where('conversation_id', $conv->id)
            ->where('direction', 'out')->where('sender', 'ai')->where('id', '>', $msg->id)->exists();
        if ($answered) {
            return;
        }
        // From here this message is handled by the media path — the burst
        // sweep must not answer its caption a second time.
        $meta = (array) ($msg->meta ?? []);
        $meta['processed'] = true;
        $msg->meta = $meta;
        $msg->save();
        $biz = (int) $msg->business_id;

        $path = $msg->attachment_path;
        if (! $path) {
            $path = $this->download($msg, $graph);
            if (! $path) {
                // Even when CDN download fails (expired signed URL / unsupported host),
                // never leave the customer in total silence. If the shop sells a single
                // active product, warmly quote its price + delivery; otherwise ask gently.
                $recentFallback = ChatMessage::where('conversation_id', $conv->id)
                    ->where('direction', 'out')->where('sender', 'ai')
                    ->where('created_at', '>=', now()->subMinutes(10))
                    ->exists();
                if (! $recentFallback) {
                    $single = $this->singleActiveProduct($biz);
                    if ($single) {
                        $conv->product_id = $single->id;
                        $conv->focus_at = now();
                        $conv->save();
                        $reply = $brain->handlePhotoOnlyFallback($conv, $single);
                    } else {
                        $conv->needs_human = true;
                        $conv->save();
                        $reply = $brain->simpleReply($conv, 'ছবিটা পেয়েছি। আপনি কোন পণ্যটি দেখতে চাচ্ছেন একটু নাম বললে দামসহ জানিয়ে দিচ্ছি।', 'image_no_match');
                    }
                    if ($reply) {
                        $graph->dispatch($reply);
                    }
                }

                return;
            }
            $msg->attachment_path = $path;
            $msg->save();
        }

        $caption = trim((string) $msg->body);
        $product = null;
        $level = 'low';
        if ($caption !== '') {
            // The caption identifies a product only by what IT
            // names (batch 17): productFor() with the conversation
            // returns the FOCUS product before it reads a word of
            // the text, so any caption at all used to "identify"
            // whatever stood in focus at high confidence — and the
            // high branch below then learn()ed the photo as that
            // product, writing the misidentification into the hash
            // store. Judged on its own words instead: an explicit
            // name (SKU / alias / full name), or one unambiguous
            // scored match; a caption tying two products identifies
            // neither and the photo is judged by the matcher.
            $product = $brain->explicitProductFor($biz, $caption)
                ?? ($brain->ambiguousProductsFor($biz, $caption) === null
                    ? $brain->productFor($biz, $caption, null)
                    : null);
            if ($product) {
                $level = 'high';
            }
        }
        // The conversation's FOCUS product is deliberately NOT an
        // identification (batch 16): until this fix, any photo sent
        // while a product stood in focus was treated as a
        // high-confidence match FOR THAT PRODUCT — the matcher never
        // ran, the no-match fallback never fired, and a photo of
        // something else entirely was answered with the focus
        // product's price (live 2026-11-25, three attempts). A
        // caption names the product in the customer's own words;
        // focus is only where the conversation happens to stand.
        // Every caption-less photo is judged by the matcher: hash,
        // then vision over the shortlist.
        if (!$product) {
            $r = $matcher->identify($biz, $path, $caption);
            if (($r['image_type'] ?? 'product') !== 'product') {
                // Payment proof, a person, a document — a human handles it.
                $meta = (array) ($msg->meta ?? []);
                $meta['image_type'] = $r['image_type'];
                $msg->meta = $meta;
                $msg->save();
                $conv->needs_human = true;
                $conv->save();
                AiActivity::create(['business_id' => $biz, 'conversation_id' => $conv->id, 'action' => 'image_flagged', 'detail' => $conv->customer_name . ' — photo type: ' . $r['image_type'], 'source' => 'image']);

                return;
            }
            $product = $r['product'];
            $level = $r['level'];
        }

        if (!$product || $level === 'low') {
            $single = $this->singleActiveProduct($biz);
            if ($single && ! $product) {
                $conv->product_id = $single->id;
                $conv->focus_at = now();
                $conv->save();
                $reply = $brain->handlePhotoOnlyFallback($conv, $single);
                if ($reply) {
                    $graph->dispatch($reply);
                }

                return;
            }
            $conv->needs_human = true;
            $conv->save();
            AiActivity::create(['business_id' => $biz, 'conversation_id' => $conv->id, 'action' => 'image_no_match', 'detail' => $conv->customer_name . ' — photo could not be matched', 'source' => 'image']);

            // The customer hears something, not silence: a polite line
            // asking what they are looking for, while the conversation
            // stays flagged for a human. Once per burst — when a
            // fallback already went out moments ago, another photo in
            // the same burst adds no new one.
            $recentFallback = ChatMessage::where('conversation_id', $conv->id)
                ->where('direction', 'out')->where('sender', 'ai')
                ->where('created_at', '>=', now()->subMinutes(10))
                ->get()
                ->contains(fn ($m) => ($m->meta['kind'] ?? null) === 'image_no_match');
            if (!$recentFallback) {
                $reply = $brain->simpleReply($conv, 'দুঃখিত, ছবিটা ঠিক চিনতে পারিনি। আপনি কোন product-টা খুঁজছেন? নামটা বললে দামসহ জানিয়ে দিচ্ছি।', 'image_no_match');
                if ($reply) {
                    $graph->dispatch($reply);
                }
            }

            return;
        }

        if ($level === 'medium') {
            $state = (array) ($conv->state_data ?? []);
            $state['image_confirm'] = ['product_id' => $product->id, 'message_id' => $msg->id];
            $conv->state_data = $state;
            $conv->save();
            if (!empty($product->image)) {
                $img = (string) $product->image;
                $graph->sendImage($conv, str_starts_with($img, 'http') ? $img : url('/storage/' . ltrim($img, '/')));
            }
            $reply = $brain->simpleReply($conv, 'এই প্রোডাক্টটাই কি আপনি দেখতে চাইছেন? — ' . $product->name . '। হ্যাঁ অথবা না বলুন।', 'image_confirm');
            if ($reply) {
                // One-tap answers where the channel supports them (Messenger /
                // Instagram quick replies); WhatsApp falls back to plain text.
                $graph->dispatchQuickReplies($reply, [
                    ['title' => 'হ্যাঁ, এটাই', 'payload' => 'IMG_CONFIRM_YES'],
                    ['title' => 'না, এটা না', 'payload' => 'IMG_CONFIRM_NO'],
                ]);
            }

            return;
        }

        // High confidence: learn the reference, focus the product, answer.
        $matcher->learn($biz, $product->id, $path, 'customer');
        $conv->product_id = $product->id;
        $conv->focus_at = now();
        $conv->save();
        $text = $caption !== '' ? $caption : 'এটার দাম কত? স্টকে আছে?';
        // media_match: the product was identified at high confidence
        // by this pipeline (the customer's own caption or the image
        // hash), so a bare caption reaching the brain's no-rule
        // product answer is this flow's designed reply — the
        // batch-10 no-rule draft+flag safety for conversational text
        // must not hold it or flag a matched photo.
        $reply = $brain->handleIncoming($conv, $text, ['prestored_ids' => [$msg->id], 'media_match' => true]);
        if ($reply) {
            $graph->dispatch($reply);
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
