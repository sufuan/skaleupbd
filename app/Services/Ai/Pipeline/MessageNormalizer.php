<?php

namespace App\Services\Ai\Pipeline;

use App\Models\ChatMessage;
use App\Models\ContextSource;
use App\Models\Conversation;
use App\Models\Product;
use App\Services\Ai\Contracts\LLMClient;
use App\Services\Ai\DTO\LLMRequest;
use App\Services\Ai\SchemaGuard;
use App\Services\Ai\UsageMeterService;
use App\Services\ImageMatchService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Step 2 of the AI-first pipeline: MessageNormalizer.
 *
 * - Never discards original message text; stores normalized_text on chat_messages.
 * - Normalizes Bengali digits, currency words, BD phone formats, repeated letters,
 *   and Banglish/typo variants from config/ai_banglish.php.
 * - Downloads & caches remote media permanently to local public storage.
 * - Handles voice (STT), image (ImageMatchService pHash first -> vision + payment proof flag),
 *   sticker/like (acknowledgement), location (address candidate), and post/story/ad referrals
 *   (writes context_sources).
 * - Never throws on failure: emits a clear placeholder so Phase 4 can still reply politely.
 */
class MessageNormalizer
{
    private const ALLOWED_MEDIA_HOSTS = [
        'fbcdn.net',
        'fbsbx.com',
        'cdninstagram.com',
        'whatsapp.net',
        'lookaside.fbsbx.com',
        'zernio.com',
        'cloudfront.net',
        'amazonaws.com',
        'r2.cloudflarestorage.com',
        'storage.googleapis.com',
    ];

    public function __construct(
        private readonly LLMClient $llm,
        private readonly ImageMatchService $imageMatcher,
        private readonly UsageMeterService $usage,
    ) {}

    /**
     * Normalize a single inbound ChatMessage and persist normalized_text / context_sources.
     *
     * @return array{
     *     original_text: string,
     *     normalized_text: string,
     *     media_type: ?string,
     *     cached_media_path: ?string,
     *     matched_product_id: ?int,
     *     is_payment_proof: bool,
     *     address_candidate: ?string,
     *     context_source_id: ?int,
     *     status: string,
     *     error: ?string
     * }
     */
    public function normalizeMessage(ChatMessage $message, Conversation $conversation): array
    {
        $biz = (int) $conversation->business_id;
        $original = trim((string) $message->body);
        $type = $message->attachment_type ? strtolower((string) $message->attachment_type) : null;
        $attMeta = (array) ($message->attachment_meta ?? []);
        $msgMeta = (array) ($message->meta ?? []);

        $matchedProductId = null;
        $isPaymentProof = false;
        $imageUnmatched = false;
        $imageDescription = '';
        $voiceFailed = false;
        $voiceError = null;
        $addressCandidate = null;
        $cachedPath = $message->attachment_path ? (string) $message->attachment_path : null;
        $contextSourceId = null;
        $postUnmapped = null;
        $status = 'ok';
        $error = null;
        $parts = [];

        // 1. Capture post / ad / story / comment context sources if present (resolves products.post_ids & context_sources).
        $ctxCapture = $this->captureContextSources($biz, $conversation, $message, $attMeta, $msgMeta);
        $contextSourceId = $ctxCapture['context_source_id'];
        $postUnmapped = $ctxCapture['post_unmapped'];

        // 2. Normalize textual content.
        $normText = $original !== '' ? $this->normalizeText($original) : '';
        if ($normText !== '') {
            $parts[] = $normText;
        }

        // 3. Handle attachments cleanly without ever throwing.
        if ($type !== null) {
            try {
                if (in_array($type, ['sticker', 'like', 'thumbs_up'], true)) {
                    $parts[] = '[acknowledgement: sticker_or_like]';
                } elseif ($type === 'location') {
                    $title = trim((string) ($attMeta['title'] ?? ''));
                    $lat = $attMeta['lat'] ?? null;
                    $lng = $attMeta['long'] ?? $attMeta['lng'] ?? null;
                    $addressCandidate = $title !== ''
                        ? $title.($lat !== null ? " ({$lat}, {$lng})" : '')
                        : ($lat !== null ? "{$lat}, {$lng}" : 'Location pin shared');
                    $parts[] = '[location_address_candidate: '.$addressCandidate.']';
                } elseif (in_array($type, ['share', 'story_reply', 'story_mention', 'post'], true)) {
                    $shareTitle = trim((string) ($attMeta['title'] ?? $attMeta['url'] ?? 'shared post'));
                    $parts[] = "[shared_{$type}: {$shareTitle}]";
                } elseif (in_array($type, ['audio', 'voice'], true)) {
                    $existingTranscript = trim((string) ($msgMeta['transcript'] ?? ''));
                    if ($existingTranscript !== '') {
                        $parts[] = '[voice_transcript: '.$this->normalizeText($existingTranscript).']';
                        $msgMeta['transcript_status'] = 'ok';
                        unset($msgMeta['transcript_error']);
                        $message->meta = $msgMeta;
                    } else {
                        $cachedPath = $cachedPath ?: $this->cacheRemoteMedia($biz, $message, (string) ($attMeta['url'] ?? ''), 'ogg');
                        if (! $cachedPath) {
                            $status = 'partial_media_failure';
                            $error = 'voice_download_failed';
                            $voiceFailed = true;
                            $voiceError = 'voice_download_failed';
                            $msgMeta['transcript_status'] = 'failed';
                            $msgMeta['transcript_error'] = $voiceError;
                            $message->meta = $msgMeta;
                            $parts[] = '[voice_message_untranscribed]';
                        } else {
                            $stt = $this->transcribeCachedAudio($biz, $conversation->id, $cachedPath, (string) ($attMeta['mime'] ?? ''));
                            if ($stt['transcript'] !== null && $stt['transcript'] !== '') {
                                $parts[] = '[voice_transcript: '.$this->normalizeText($stt['transcript']).']';
                                $msgMeta['transcript'] = $stt['transcript'];
                                $msgMeta['transcript_status'] = 'ok';
                                unset($msgMeta['transcript_error']);
                                $message->meta = $msgMeta;
                            } else {
                                $status = 'partial_media_failure';
                                $error = $stt['error'] ?: 'voice_transcription_failed';
                                $voiceFailed = true;
                                $voiceError = $error;
                                $msgMeta['transcript_status'] = 'failed';
                                $msgMeta['transcript_error'] = $voiceError;
                                $message->meta = $msgMeta;
                                $parts[] = '[voice_message_untranscribed]';
                            }
                        }
                    }
                } elseif ($type === 'image') {
                    $cachedPath = $cachedPath ?: $this->cacheRemoteMedia($biz, $message, (string) ($attMeta['url'] ?? ''), 'jpg');
                    if ($cachedPath) {
                        $imgResult = $this->analyzeImage($biz, $conversation->id, $cachedPath, $original);
                        $matchedProductId = $imgResult['matched_product_id'];
                        $isPaymentProof = $imgResult['is_payment_proof'];
                        $imageDescription = (string) ($imgResult['vision_text'] ?? $imgResult['description'] ?? '');
                        if ($matchedProductId === null && ! $isPaymentProof) {
                            $imageUnmatched = true;
                        }
                        if ($imgResult['description'] !== '') {
                            $parts[] = '[image_description: '.$imgResult['description'].']';
                        }
                        if ($isPaymentProof) {
                            $parts[] = '[payment_screenshot_detected]';
                        }
                    } else {
                        $status = 'partial_media_failure';
                        $error = 'image_download_failed';
                        $imageUnmatched = true;
                        $parts[] = '[image_unreadable]';
                    }
                } else {
                    $parts[] = "[unsupported_attachment: {$type}]";
                }
            } catch (\Throwable $e) {
                $status = 'partial_media_failure';
                $error = 'normalization_exception';
                Log::warning('MessageNormalizer media step failed safely', [
                    'business_id' => $biz,
                    'message_id' => $message->id,
                    'type' => $type,
                    'error_class' => get_class($e),
                ]);
                $parts[] = "[attachment_{$type}_unprocessed]";
            }
        }

        // Also detect payment proof mentions in text alongside images.
        if (! $isPaymentProof && $this->looksLikePaymentProofText($normText)) {
            $isPaymentProof = $type === 'image';
        }

        $finalNormalized = trim(implode(' ', array_unique(array_filter($parts))));
        if ($finalNormalized === '') {
            $finalNormalized = $original !== '' ? $original : '[empty_message]';
        }

        // Persist normalized_text & cached path without altering original body.
        $dirty = false;
        if (SchemaGuard::hasColumn('chat_messages', 'normalized_text') && $message->normalized_text !== $finalNormalized) {
            $message->normalized_text = $finalNormalized;
            $dirty = true;
        }
        if ($cachedPath !== null && $message->attachment_path !== $cachedPath) {
            $message->attachment_path = $cachedPath;
            $dirty = true;
        }
        if ($dirty || $message->isDirty('meta')) {
            $message->save();
        }

        return [
            'original_text' => $original,
            'normalized_text' => $finalNormalized,
            'media_type' => $type,
            'cached_media_path' => $cachedPath,
            'matched_product_id' => $matchedProductId,
            'image_unmatched' => $imageUnmatched,
            'image_description' => $imageDescription,
            'is_payment_proof' => $isPaymentProof,
            'voice_failed' => $voiceFailed,
            'voice_error' => $voiceError,
            'address_candidate' => $addressCandidate,
            'context_source_id' => $contextSourceId,
            'post_unmapped' => $postUnmapped,
            'status' => $status,
            'error' => $error,
        ];
    }

    /**
     * Pure text normalization using the editable dictionary in config/ai_banglish.php.
     */
    public function normalizeText(string $text): string
    {
        $dict = (array) config('ai_banglish', []);
        $out = trim($text);
        if ($out === '') {
            return '';
        }

        // 1. Bengali digits -> ASCII digits.
        $digits = (array) ($dict['bengali_digits'] ?? []);
        if ($digits !== []) {
            $out = strtr($out, $digits);
        }

        // 2. Normalize Bangladesh phone formats (+8801XXXXXXXXX, 8801XXXXXXXXX, 01712-345678, 017-1234-5678 -> 01XXXXXXXXX).
        $out = (string) preg_replace_callback(
            '/(?:\+?88[\s\-]?)?(01[3-9](?:[\s\-]?\d){8})\b/',
            fn ($m) => preg_replace('/[\s\-]+/', '', $m[1]),
            $out
        );

        // 3. Normalize currency symbols attached to numbers (৳1250 -> 1250 taka, 1250tk -> 1250 taka).
        $out = str_replace('৳', ' taka ', $out);
        $out = (string) preg_replace('/(\d+)\s*(?:tk|taka|bdt|টাকা)\b/iu', '$1 taka', $out);

        // 4. Collapse excessive repeated characters (e.g., "daaaam" -> "daam", "plssss" -> "plss").
        $out = (string) preg_replace('/([a-zA-Z])\1{2,}/', '$1$1', $out);

        // 5. Apply editable Banglish & typo token aliases (whole tokens only, keeping original meaning).
        $aliases = (array) ($dict['token_aliases'] ?? []);
        $currency = (array) ($dict['currency_tokens'] ?? []);
        $tokens = preg_split('/(\s+)/u', $out, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $mapped = [];
        foreach ($tokens as $tok) {
            if (trim($tok) === '') {
                $mapped[] = $tok;

                continue;
            }
            $trimmed = preg_replace('/^[?!.,;:]+|[?!.,;:]+$/u', '', $tok);
            $lower = mb_strtolower((string) $trimmed, 'UTF-8');
            if ($lower !== '' && isset($currency[$lower])) {
                $mapped[] = trim((string) $currency[$lower]);
            } elseif ($lower !== '' && isset($aliases[$lower])) {
                $mapped[] = (string) $aliases[$lower];
            } else {
                $mapped[] = $tok;
            }
        }

        return trim((string) preg_replace('/\s+/u', ' ', implode('', $mapped)));
    }

    private function cacheRemoteMedia(int $biz, ChatMessage $message, string $url, string $defaultExt): ?string
    {
        if ($url === '' || ! str_starts_with($url, 'https://')) {
            return null;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $allowed = false;
        foreach (self::ALLOWED_MEDIA_HOSTS as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.'.$suffix)) {
                $allowed = true;
                break;
            }
        }
        if (! $allowed) {
            return null;
        }

        try {
            $res = Http::timeout(15)->get($url);
            if (! $res->successful()) {
                return null;
            }
            $bytes = $res->body();
            if ($bytes === '' || strlen($bytes) > 16 * 1024 * 1024) {
                return null;
            }
            $ct = strtolower((string) $res->header('Content-Type', ''));
            $urlExt = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
            $ext = match (true) {
                str_contains($ct, 'png') => 'png',
                str_contains($ct, 'webp') => 'webp',
                str_contains($ct, 'jpeg'), str_contains($ct, 'jpg') => 'jpg',
                str_contains($ct, 'mpeg'), str_contains($ct, 'mp3') => 'mp3',
                str_contains($ct, 'aac') => 'aac',
                str_contains($ct, 'wav') => 'wav',
                str_contains($ct, 'webm') => 'webm',
                str_contains($ct, 'mp4'), str_contains($ct, 'm4a') => 'mp4',
                str_contains($ct, 'ogg'), str_contains($ct, 'opus') => 'ogg',
                in_array($urlExt, ['png', 'webp', 'jpg', 'jpeg', 'mp3', 'aac', 'wav', 'webm', 'mp4', 'm4a', 'ogg'], true) => $urlExt === 'jpeg' ? 'jpg' : $urlExt,
                default => $defaultExt,
            };
            $relPath = "ai-media/{$biz}/msg-{$message->id}-".Str::random(8).".{$ext}";
            if (! $this->writePublicMedia($relPath, $bytes)) {
                return null;
            }

            return $relPath;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array{transcript: ?string, error: ?string} */
    private function transcribeCachedAudio(int $biz, int $conversationId, string $relPath, string $hintMime = ''): array
    {
        $budget = $this->usage->checkBudget($biz, $conversationId);
        if (! $budget['allowed']) {
            return ['transcript' => null, 'error' => 'budget_blocked:'.$budget['reason']];
        }
        $file = $this->readPublicMedia($relPath);
        if (! $file['exists']) {
            return ['transcript' => null, 'error' => 'audio_file_missing'];
        }
        $bytes = $file['bytes'];
        if ($bytes === '') {
            return ['transcript' => null, 'error' => 'audio_file_empty'];
        }
        $detected = $this->detectFileMime($file['abs']);
        $mime = $this->normalizeAudioMime($hintMime, $detected, $relPath);
        $res = $this->llm->transcribeAudio(
            new LLMRequest(
                taskType: 'light',
                prompt: 'Transcribe this customer voice message verbatim in its spoken language (Bangla, Banglish, or English). Return only the transcript.',
                businessId: $biz,
                conversationId: $conversationId,
                temperature: 0.1,
                maxOutputTokens: 300,
            ),
            $mime,
            base64_encode($bytes),
        );

        $this->usage->recordCall($biz, [
            'conversation_id' => $conversationId,
            'task_type' => 'voice',
            'provider' => $res->provider,
            'model' => $res->model,
            'fallback_used' => $res->fallbackUsed,
            'status' => $res->ok ? 'ok' : 'failed',
            'error_reason' => $res->errorReason,
            'input_tokens' => $res->inputTokens,
            'output_tokens' => $res->outputTokens,
            'stt_seconds' => max(1, (int) round(strlen($bytes) / 4000)),
            'latency_ms' => $res->latencyMs,
            'cost_usd' => $res->costUsd,
            'cost_bdt' => $res->costBdt,
        ]);

        if (! $res->ok || trim($res->text) === '') {
            return ['transcript' => null, 'error' => $res->errorReason ?: 'empty_transcript'];
        }

        return ['transcript' => trim($res->text), 'error' => null];
    }

    /**
     * Normalize Messenger/WhatsApp audio MIME types so Gemini multimodal accepts
     * ogg/opus, mp4/m4a (often misdetected as video/mp4), aac, mp3, wav, and webm.
     */
    private function normalizeAudioMime(string $hintMime, string $detectedMime, string $relPath): string
    {
        $ext = strtolower(pathinfo($relPath, PATHINFO_EXTENSION));
        $candidate = strtolower(trim($hintMime !== '' ? $hintMime : $detectedMime));
        // Strip codec params like "audio/ogg; codecs=opus"
        if (str_contains($candidate, ';')) {
            $candidate = trim(explode(';', $candidate)[0]);
        }

        return match (true) {
            $candidate === 'video/mp4', $candidate === 'audio/x-m4a', $candidate === 'audio/m4a', $ext === 'm4a', $ext === 'mp4' => 'audio/mp4',
            $candidate === 'audio/aac', $candidate === 'audio/x-aac', $ext === 'aac' => 'audio/aac',
            $candidate === 'audio/mpeg', $candidate === 'audio/mp3', $ext === 'mp3' => 'audio/mpeg',
            $candidate === 'audio/wav', $candidate === 'audio/x-wav', $ext === 'wav' => 'audio/wav',
            $candidate === 'audio/webm', $candidate === 'video/webm', $ext === 'webm' => 'audio/webm',
            str_starts_with($candidate, 'audio/') => $candidate,
            default => 'audio/ogg',
        };
    }

    /** @return array{matched_product_id: ?int, description: string, vision_text: string, is_payment_proof: bool} */
    private function analyzeImage(int $biz, int $conversationId, string $relPath, string $caption): array
    {
        $matchedProductId = null;
        $isPaymentProof = false;
        $description = '';
        $visionText = '';

        // 1. Existing zero-cost pHash matcher first.
        try {
            $hashRes = $this->imageMatcher->identify($biz, $relPath, $caption);
            if (($hashRes['image_type'] ?? 'product') === 'payment_proof') {
                $isPaymentProof = true;
            }
            if (! empty($hashRes['product']) && $hashRes['product'] instanceof Product && in_array($hashRes['level'] ?? 'low', ['high', 'medium'], true)) {
                $matchedProductId = (int) $hashRes['product']->id;
                $description = 'Matched product: '.$hashRes['product']->name.' (confidence: '.$hashRes['level'].')';
            }
        } catch (\Throwable) {
        }

        // 2. Vision description (if budget allows) for product traits & bKash/Nagad payment proof detection.
        $budget = $this->usage->checkBudget($biz, $conversationId);
        $file = $this->readPublicMedia($relPath);
        if ($budget['allowed'] && $file['exists']) {
            $bytes = $file['bytes'];
            if ($bytes !== '') {
                $mime = $this->detectFileMime($file['abs']) ?: $this->imageMimeFromPath($relPath);
                $res = $this->llm->describeImage(
                    new LLMRequest(
                        taskType: 'vision',
                        prompt: 'Identify the product in this customer image in 2-6 plain English keywords ONLY (color + material + item, e.g. "White Cotton Panjabi", "Red Silk Saree", "Brown Leather Wallet", "Black Wireless Earbuds", "Cotton T-Shirt"). Do not write filler phrases like "This image shows". If it is a bKash/Nagad/Rocket/bank transfer payment receipt screenshot, reply ONLY "PAYMENT_PROOF".',
                        businessId: $biz,
                        conversationId: $conversationId,
                        temperature: 0.1,
                        maxOutputTokens: 150,
                    ),
                    $mime,
                    base64_encode($bytes),
                );
                $this->usage->recordCall($biz, [
                    'conversation_id' => $conversationId,
                    'task_type' => 'vision',
                    'provider' => $res->provider,
                    'model' => $res->model,
                    'fallback_used' => $res->fallbackUsed,
                    'status' => $res->ok ? 'ok' : 'failed',
                    'error_reason' => $res->errorReason,
                    'input_tokens' => $res->inputTokens,
                    'output_tokens' => $res->outputTokens,
                    'vision_calls' => 1,
                    'latency_ms' => $res->latencyMs,
                    'cost_usd' => $res->costUsd,
                    'cost_bdt' => $res->costBdt,
                ]);

                if ($res->ok && trim($res->text) !== '') {
                    $visionText = trim($res->text);
                    if (str_contains(strtoupper($visionText), 'PAYMENT_PROOF') || $this->looksLikePaymentProofText($visionText)) {
                        $isPaymentProof = true;
                    }
                    $description = trim($description !== '' ? "{$description}; {$visionText}" : $visionText);
                }
            }
        }

        return [
            'matched_product_id' => $matchedProductId,
            'description' => $description,
            'vision_text' => $visionText,
            'is_payment_proof' => $isPaymentProof,
        ];
    }

    /**
     * Write cached media to public storage without failing when PHP CLI lacks the fileinfo (`finfo`) extension.
     */
    private function writePublicMedia(string $relPath, string $bytes): bool
    {
        if (class_exists(\finfo::class)) {
            try {
                return (bool) Storage::disk('public')->put($relPath, $bytes);
            } catch (\Throwable) {
            }
        }

        $abs = storage_path('app/public/'.ltrim($relPath, '/'));
        $dir = dirname($abs);
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            return false;
        }

        return @file_put_contents($abs, $bytes) !== false;
    }

    /**
     * Read cached media from public storage safely even when PHP CLI lacks the fileinfo (`finfo`) extension.
     *
     * @return array{exists: bool, abs: string, bytes: string}
     */
    private function readPublicMedia(string $relPath): array
    {
        if (class_exists(\finfo::class)) {
            try {
                if (Storage::disk('public')->exists($relPath)) {
                    $abs = Storage::disk('public')->path($relPath);
                    $bytes = is_file($abs) ? (string) file_get_contents($abs) : (string) Storage::disk('public')->get($relPath);

                    return ['exists' => true, 'abs' => $abs, 'bytes' => $bytes];
                }
            } catch (\Throwable) {
            }
        }

        $abs = storage_path('app/public/'.ltrim($relPath, '/'));
        if (is_file($abs)) {
            return ['exists' => true, 'abs' => $abs, 'bytes' => (string) file_get_contents($abs)];
        }

        return ['exists' => false, 'abs' => $abs, 'bytes' => ''];
    }

    private function detectFileMime(string $absPath): string
    {
        if ($absPath !== '' && is_file($absPath) && function_exists('mime_content_type') && class_exists(\finfo::class)) {
            $m = @mime_content_type($absPath);
            if (is_string($m) && $m !== '') {
                return $m;
            }
        }

        return '';
    }

    private function imageMimeFromPath(string $relPath): string
    {
        return match (strtolower(pathinfo($relPath, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            default => 'image/jpeg',
        };
    }

    private function looksLikePaymentProofText(string $text): bool
    {
        $lower = mb_strtolower($text, 'UTF-8');
        foreach ((array) config('ai_banglish.payment_proof_keywords', []) as $kw) {
            if ($kw !== '' && str_contains($lower, mb_strtolower((string) $kw, 'UTF-8'))) {
                return true;
            }
        }

        return false;
    }

    /** @return array{context_source_id: ?int, post_unmapped: ?array{post_id: string, source_type: string}} */
    private function captureContextSources(int $biz, Conversation $conversation, ChatMessage $message, array $attMeta, array $msgMeta): array
    {
        if (! SchemaGuard::hasTable('context_sources')) {
            return ['context_source_id' => null, 'post_unmapped' => null];
        }

        $referral = is_array($msgMeta['referral'] ?? null) ? $msgMeta['referral'] : null;
        $type = $message->attachment_type ? strtolower((string) $message->attachment_type) : null;

        $sourceType = null;
        $externalRef = null;
        $productId = null;
        $meta = [];

        if ($referral !== null) {
            $adId = trim((string) ($referral['ad_id'] ?? ''));
            $postId = trim((string) ($referral['ads_context_data']['post_id'] ?? $referral['post_id'] ?? ''));
            $ref = trim((string) ($referral['ref'] ?? ''));
            $sourceType = $postId !== '' ? 'post' : ($adId !== '' ? 'ad' : 'ref_link');
            $externalRef = $postId !== '' ? $postId : ($adId !== '' ? $adId : ($ref !== '' ? $ref : null));
            $meta = array_filter([
                'ref' => $ref ?: null,
                'source' => $referral['source'] ?? null,
                'ad_id' => $adId ?: null,
                'ad_title' => $referral['ads_context_data']['ad_title'] ?? null,
                'post_id' => $postId ?: null,
            ]);
            if ($ref !== '' && preg_match('/product[:=](\d+)/', $ref, $m)) {
                $found = Product::where('business_id', $biz)->find((int) $m[1]);
                $productId = $found?->id;
            }
        } elseif (in_array($type, ['share', 'story_reply', 'story_mention', 'post'], true)) {
            $sourceType = str_starts_with((string) $type, 'story') ? 'story' : 'post';
            $rawUrl = trim((string) ($attMeta['url'] ?? ''));
            $parsedPostId = trim((string) ($attMeta['post_id'] ?? '')) ?: $this->extractPostIdFromUrl($rawUrl);
            $externalRef = $parsedPostId ?: ($rawUrl !== '' ? $rawUrl : null);
            $meta = array_filter([
                'title' => $attMeta['title'] ?? null,
                'url' => $rawUrl !== '' ? $rawUrl : null,
                'post_id' => $parsedPostId ?: null,
            ]);
        }

        if ($sourceType === null) {
            return ['context_source_id' => null, 'post_unmapped' => null];
        }

        // 1. Resolve product_id from products.post_ids (Phase 4 A7)
        if ($productId === null && $externalRef !== null && SchemaGuard::hasColumn('products', 'post_ids')) {
            $candidates = Product::where('business_id', $biz)
                ->whereNotNull('post_ids')
                ->get(['id', 'post_ids']);
            foreach ($candidates as $prod) {
                $ids = array_map('strval', (array) ($prod->post_ids ?? []));
                if (in_array($externalRef, $ids, true)) {
                    $productId = (int) $prod->id;
                    break;
                }
            }
        }

        // 2. Fallback: resolve product_id from an existing shop-level context_sources mapping.
        if ($productId === null && $externalRef !== null) {
            $mapped = ContextSource::forBusiness($biz)
                ->where('external_ref', $externalRef)
                ->whereNotNull('product_id')
                ->latest('id')
                ->value('product_id');
            if ($mapped) {
                $productId = (int) $mapped;
            }
        }

        $postUnmapped = null;
        if ($productId === null && $externalRef !== null && in_array($sourceType, ['post', 'ad', 'story'], true)) {
            $meta['unmapped'] = true;
            $postUnmapped = [
                'post_id' => substr($externalRef, 0, 191),
                'source_type' => $sourceType,
            ];
        }

        $row = ContextSource::create([
            'business_id' => $biz,
            'conversation_id' => $conversation->id,
            'source_type' => $sourceType,
            'external_ref' => $externalRef !== null ? substr($externalRef, 0, 191) : null,
            'product_id' => $productId,
            'meta_json' => $meta !== [] ? $meta : null,
            'captured_at' => now(),
        ]);

        return ['context_source_id' => $row->id, 'post_unmapped' => $postUnmapped];
    }

    private function extractPostIdFromUrl(string $url): ?string
    {
        if ($url === '') {
            return null;
        }
        if (preg_match('/[?&]story_fbid=([A-Za-z0-9_]+)/', $url, $m)) {
            return $m[1];
        }
        if (preg_match('#/(?:posts|videos|reel)/([A-Za-z0-9_]+)#', $url, $m)) {
            return $m[1];
        }
        if (preg_match('/[?&]fbid=([A-Za-z0-9_]+)/', $url, $m)) {
            return $m[1];
        }

        return null;
    }
}
