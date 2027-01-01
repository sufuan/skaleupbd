<?php

namespace App\Services\Ai\Pipeline;

use App\Models\ChatMessage;
use App\Models\ContextSource;
use App\Models\Conversation;
use App\Models\Product;
use App\Services\Ai\AiLog;
use App\Services\Ai\Contracts\LLMClient;
use App\Services\Ai\DTO\LLMRequest;
use App\Services\Ai\SchemaGuard;
use App\Services\Ai\UsageMeterService;
use App\Services\ImageMatchService;
use App\Services\Messaging\VoiceMediaService;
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
        'tiktok.com',
        'tiktokcdn.com',
        'tiktokcdn-us.com',
        'tiktokcdn-eu.com',
        'tiktokv.com',
        'byteoversea.com',
        'ibytedtos.com',
        'ibyteimg.com',
        'muscdn.com',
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
        $imageVisualResult = null;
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

        // 2. Normalize textual content (including RuralAiReplyBrain emoji-only acknowledgement migration).
        $normText = '';
        if ($original !== '' && $this->isEmojiOnly($original)) {
            $parts[] = '[acknowledgement: emoji_only]';
        } else {
            $normText = $original !== '' ? $this->normalizeText($original) : '';
            if ($normText !== '') {
                $parts[] = $normText;
            }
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
                    $voiceRes = $this->processIncomingVoice($message, $conversation);
                    $cachedPath = $voiceRes['cached_path'];
                    $msgMeta = (array) ($message->meta ?? []);
                    $attMeta = (array) ($message->attachment_meta ?? []);
                    if ($voiceRes['transcript'] !== null && $voiceRes['transcript'] !== '') {
                        $parts[] = '[voice_transcript: '.$this->normalizeText($voiceRes['transcript']).']';
                    } else {
                        $status = 'partial_media_failure';
                        $error = $voiceRes['error'] ?: 'voice_untranscribed';
                        $voiceFailed = true;
                        $voiceError = $error;
                        $parts[] = in_array($error, ['tiktok_api_no_audio_url', 'platform_audio_unavailable', 'provider_no_audio'], true)
                            ? '[voice_message_unavailable_on_platform]'
                            : '[voice_message_untranscribed]';
                    }
                } elseif ($type === 'image') {
                    $cachedPath = $cachedPath ?: $this->cacheRemoteMedia($biz, $message, (string) ($attMeta['url'] ?? ''), 'jpg');
                    if ($cachedPath) {
                        $imgResult = $this->analyzeImage($biz, $conversation->id, $cachedPath, $original);
                        $matchedProductId = $imgResult['matched_product_id'];
                        $isPaymentProof = $imgResult['is_payment_proof'];
                        $imageVisualResult = $imgResult['visual_match'] ?? null;
                        $imageDescription = (string) ($imgResult['vision_text'] ?? $imgResult['description'] ?? '');
                        if ($matchedProductId === null && ! $isPaymentProof) {
                            $imageUnmatched = true;
                        }
                        if ($imgResult['description'] !== '') {
                            $parts[] = '[image_description: '.$imgResult['description'].']';
                        }
                        if (is_array($imageVisualResult)) {
                            $vVerdict = (string) ($imageVisualResult['verdict'] ?? '');
                            $vItem = trim((string) ($imageVisualResult['detected_item_bn'] ?? $imageVisualResult['detected_category'] ?? ''));
                            if ($vVerdict === 'NOT_FOUND') {
                                $parts[] = '[vision_catalog_verdict: NOT_FOUND'.($vItem !== '' ? " — customer sent {$vItem}, NOT in this shop catalog; NEVER say it is available" : '').']';
                            } elseif ($vVerdict === 'UNSURE') {
                                $parts[] = '[vision_catalog_verdict: SIMILAR_OR_UNSURE'.($vItem !== '' ? " — detected {$vItem}, exact match unconfirmed" : '').']';
                            } elseif ($vVerdict === 'MATCH' && $matchedProductId !== null) {
                                $parts[] = "[vision_catalog_verdict: EXACT_MATCH product_id={$matchedProductId}]";
                            }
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

        // Only flag caption text alongside an image as payment proof when the text actually indicates
        // a payment was SENT / receipt / TrxID — NEVER when the customer simply sends a product photo
        // asking "এটা বিকাশে নিতে পারব?" or "bkash payment kora jabe?"!
        if (! $isPaymentProof && $type === 'image' && $this->looksLikePaymentProofText($normText)) {
            $hasSentOrReceiptCue = (bool) preg_match(
                '/(?:পাঠিয়েছি|পাঠিয়েছি|সেন্ড\s*করেছি|পেমেন্ট\s*করেছি|টাকা\s*দিয়েছি|টাকা\s*দিয়েছি|ট্রানজেকশন|রিসিট|স্ক্রিনশট|\b(?:trxid|trx\s*id|txnid|transaction|receipt|paid|sent\s*(?:money|taka|bkash|nagad)|payment\s*(?:done|sent|proof|screenshot))\b)/iu',
                $normText
            );
            if ($hasSentOrReceiptCue) {
                $isPaymentProof = true;
            }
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
            'image_visual_result' => $imageVisualResult,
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
     * Prepare an incoming customer voice message (recover/store local audio + transcribe)
     * WITHOUT triggering any AI reply — used when human takeover / AI pause / AI off is active
     * so the seller still sees playable audio and transcript in the inbox!
     *
     * @return array{cached_path: ?string, transcript: ?string, status: string, error: ?string}
     */
    public function prepareVoiceMessageOnly(ChatMessage $message, Conversation $conversation): array
    {
        $res = $this->processIncomingVoice($message, $conversation);
        if ($res['transcript'] !== null && $res['transcript'] !== '' && SchemaGuard::hasColumn('chat_messages', 'normalized_text')) {
            $norm = '[voice_transcript: '.$this->normalizeText($res['transcript']).']';
            if ($message->normalized_text !== $norm) {
                $message->normalized_text = $norm;
                $message->save();
            }
        }

        return $res;
    }

    /**
     * Shared incoming customer voice recovery + transcription pipeline with structured checkpoints.
     *
     * @return array{cached_path: ?string, transcript: ?string, status: string, error: ?string}
     */
    private function processIncomingVoice(ChatMessage $message, Conversation $conversation): array
    {
        $biz = (int) $conversation->business_id;
        $voiceMedia = app(VoiceMediaService::class);
        $msgMeta = (array) ($message->meta ?? []);
        $attMeta = (array) ($message->attachment_meta ?? []);

        // 1. Recover / store local audio first (idempotent; tries local cache -> webhook URL -> Zernio re-fetch).
        $recovery = $voiceMedia->recoverAndStoreAudio($message, $conversation, true);
        $message->refresh();
        $cachedPath = $recovery['path'];
        $msgMeta = (array) ($message->meta ?? []);
        $attMeta = (array) ($message->attachment_meta ?? []);

        // 2. If transcript already exists from an earlier attempt, reuse idempotently without re-billing STT!
        $existingTranscript = trim((string) ($msgMeta['transcript'] ?? ''));
        if ($existingTranscript !== '') {
            $msgMeta['transcript_status'] = 'ok';
            $attMeta['transcript_status'] = 'ok';
            unset($msgMeta['transcript_error']);
            $message->meta = $msgMeta;
            $message->attachment_meta = $attMeta;
            $message->save();

            return ['cached_path' => $cachedPath, 'transcript' => $existingTranscript, 'status' => 'ok', 'error' => null];
        }

        if (! $recovery['ok'] || ! $cachedPath) {
            $err = $recovery['failure_class'] === 'provider_no_audio' ? 'platform_audio_unavailable' : ($recovery['failure_class'] ?: 'voice_download_failed');
            $tStatus = $recovery['failure_class'] === 'provider_no_audio' ? 'unavailable' : 'failed';
            $msgMeta['transcript_status'] = $tStatus;
            $msgMeta['transcript_error'] = $err;
            $attMeta['transcript_status'] = $tStatus;
            $message->meta = $msgMeta;
            $message->attachment_meta = $attMeta;
            $message->save();

            return ['cached_path' => null, 'transcript' => null, 'status' => $tStatus, 'error' => $err];
        }

        // 3. Transcribe cached audio via configured LLM STT (Gemini multimodal).
        AiLog::info('voice_checkpoint', [
            'stage' => 'transcription_started',
            'business_id' => $biz,
            'conversation_id' => (int) $conversation->id,
            'message_id' => (int) $message->id,
            'channel' => (string) $conversation->channel,
        ]);

        $stt = $this->transcribeCachedAudio($biz, (int) $conversation->id, $cachedPath, (string) ($attMeta['mime'] ?? ''));
        if ($stt['transcript'] !== null && trim($stt['transcript']) !== '') {
            $clean = trim($stt['transcript']);
            $msgMeta['transcript'] = $clean;
            $msgMeta['transcript_status'] = 'ok';
            $attMeta['transcript_status'] = 'ok';
            unset($msgMeta['transcript_error'], $msgMeta['voice_failure_class']);
            $message->meta = $msgMeta;
            $message->attachment_meta = $attMeta;
            $message->save();

            AiLog::info('voice_checkpoint', [
                'stage' => 'transcription_completed',
                'business_id' => $biz,
                'conversation_id' => (int) $conversation->id,
                'message_id' => (int) $message->id,
                'channel' => (string) $conversation->channel,
                'transcript_chars' => mb_strlen($clean, 'UTF-8'),
            ]);

            return ['cached_path' => $cachedPath, 'transcript' => $clean, 'status' => 'ok', 'error' => null];
        }

        $sttErr = $stt['error'] ?: 'voice_transcription_failed';
        $tStatus = in_array($sttErr, ['empty_transcript', 'empty_response', 'unclear_audio'], true) ? 'unclear' : 'failed';
        $msgMeta['transcript_status'] = $tStatus;
        $msgMeta['transcript_error'] = $sttErr;
        $msgMeta['voice_failure_class'] = $tStatus === 'unclear' ? 'invalid_audio' : 'transcription_service_failure';
        $attMeta['transcript_status'] = $tStatus;
        $message->meta = $msgMeta;
        $message->attachment_meta = $attMeta;
        $message->save();

        AiLog::info('voice_checkpoint', [
            'stage' => 'transcription_failed',
            'business_id' => $biz,
            'conversation_id' => (int) $conversation->id,
            'message_id' => (int) $message->id,
            'channel' => (string) $conversation->channel,
            'failure_class' => $msgMeta['voice_failure_class'],
            'error' => $sttErr,
        ]);

        return ['cached_path' => $cachedPath, 'transcript' => null, 'status' => $tStatus, 'error' => $sttErr];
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
        // Guard against pure-silence PCM WAV (prevents LLM hallucinating greetings on blank/muted recordings).
        if ($this->isSilentWav($bytes)) {
            return ['transcript' => null, 'error' => 'unclear_audio'];
        }
        $detected = $this->detectFileMime($file['abs']);
        $mime = $this->normalizeAudioMime($hintMime, $detected, $relPath);
        $res = $this->llm->transcribeAudio(
            new LLMRequest(
                taskType: 'light',
                prompt: 'Transcribe this Bangladeshi e-commerce customer voice message accurately in Bengali script (বাংলা) if spoken in Bangla/regional Bengali dialect, or English if spoken in English. Pay careful attention to Bangladeshi clothing/shopping words (থ্রিপিস, পাঞ্জাবি, শাড়ি, কুর্তি, সাইজ, কালার, ডিসকাউন্ট, কুরিয়ার, ডেলিভারি চার্জ), numbers, phone numbers, and Bangladesh district/thana/village names. Return ONLY the verbatim transcript with no extra commentary. If the audio is silent, blank, or unintelligible noise with no human speech, reply ONLY with the exact token UNCLEAR_AUDIO — NEVER guess or invent greetings.',
                businessId: $biz,
                conversationId: $conversationId,
                temperature: 0.1,
                maxOutputTokens: 350,
            ),
            $mime,
            base64_encode($bytes),
        );

        $this->usage->recordCall($biz, [
            'conversation_id' => $conversationId,
            'task_type' => 'voice',
            'provider' => $res->provider,
            'api_configuration_id' => $res->apiConfigurationId,
            'model' => $res->model,
            'fallback_used' => $res->fallbackUsed,
            'status' => $res->ok ? 'ok' : 'failed',
            'error_reason' => $res->errorReason,
            'error_type' => $res->errorType,
            'input_tokens' => $res->inputTokens,
            'output_tokens' => $res->outputTokens,
            'stt_seconds' => max(1, (int) round(strlen($bytes) / 4000)),
            'latency_ms' => $res->latencyMs,
            'cost_usd' => $res->costUsd,
            'cost_bdt' => $res->costBdt,
        ]);

        $cleanText = trim((string) $res->text);
        if (! $res->ok || $cleanText === '' || strtoupper($cleanText) === 'UNCLEAR_AUDIO' || str_contains(strtoupper($cleanText), 'UNCLEAR_AUDIO')) {
            return ['transcript' => null, 'error' => $res->ok ? 'unclear_audio' : ($res->errorReason ?: 'empty_transcript')];
        }

        return ['transcript' => $cleanText, 'error' => null];
    }

    /** Detect completely silent PCM WAV recordings without invoking STT. */
    private function isSilentWav(string $bytes): bool
    {
        if (strlen($bytes) < 48 || substr($bytes, 0, 4) !== 'RIFF' || substr($bytes, 8, 4) !== 'WAVE') {
            return false;
        }
        $dataPos = strpos($bytes, 'data');
        if ($dataPos === false || $dataPos + 8 >= strlen($bytes)) {
            return false;
        }
        $pcm = substr($bytes, $dataPos + 8);
        $len = strlen($pcm);
        if ($len < 32) {
            return true;
        }
        // Sample up to 2000 16-bit PCM frames to verify non-zero audio energy
        $step = max(2, intdiv($len, 2000) * 2);
        $peak = 0;
        for ($i = 0; $i + 1 < $len; $i += $step) {
            $sample = unpack('v', substr($pcm, $i, 2))[1];
            if ($sample >= 32768) {
                $sample -= 65536;
            }
            $abs = abs($sample);
            if ($abs > $peak) {
                $peak = $abs;
                if ($peak >= 64) {
                    return false;
                }
            }
        }

        return true;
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

    /** @return array{matched_product_id: ?int, description: string, vision_text: string, is_payment_proof: bool, visual_match: ?array<string, mixed>} */
    private function analyzeImage(int $biz, int $conversationId, string $relPath, string $caption): array
    {
        $matchedProductId = null;
        $isPaymentProof = false;
        $description = '';
        $visionText = '';
        $visualMatch = null;

        // 1. Existing zero-cost pHash matcher first.
        try {
            $hashRes = $this->imageMatcher->identify($biz, $relPath, $caption);
            if (($hashRes['image_type'] ?? 'product') === 'payment_proof') {
                $isPaymentProof = true;
            }
            if (! empty($hashRes['product']) && $hashRes['product'] instanceof Product && ($hashRes['level'] ?? 'low') === 'high') {
                $matchedProductId = (int) $hashRes['product']->id;
                $description = 'Matched product: '.$hashRes['product']->name.' (confidence: high, exact pHash)';
                $visualMatch = [
                    'verdict' => 'MATCH',
                    'image_kind' => 'product',
                    'category_match' => true,
                    'detected_category' => 'catalog_exact',
                    'detected_item_bn' => (string) $hashRes['product']->name,
                    'confidence' => 0.95,
                    'color_variant_diff' => false,
                    'candidate_ids' => [$matchedProductId],
                    'method' => 'phash_high',
                ];
            }
        } catch (\Throwable) {
        }

        // 2. Category-first Multi-Image Visual Product Matcher (ProductVisualMatchService) — prevents False Availability!
        $budget = $this->usage->checkBudget($biz, $conversationId);
        $file = $this->readPublicMedia($relPath);
        if ($visualMatch === null && ! $isPaymentProof && $budget['allowed'] && $file['exists'] && $file['bytes'] !== '') {
            try {
                $mime = $this->detectFileMime($file['abs']) ?: $this->imageMimeFromPath($relPath);
                $vm = app(\App\Services\Ai\ProductVisualMatchService::class)->matchCustomerImage(
                    $biz,
                    $file['bytes'],
                    $mime,
                    $conversationId,
                );
                $verdict = (string) ($vm['verdict'] ?? 'VISION_FAILED');
                if ($verdict !== 'VISION_FAILED') {
                    $candIds = array_values(array_map(fn ($p) => (int) $p->id, (array) ($vm['candidates'] ?? [])));
                    $visualMatch = [
                        'verdict' => $verdict,
                        'image_kind' => (string) ($vm['image_kind'] ?? 'product'),
                        'category_match' => (bool) ($vm['category_match'] ?? false),
                        'detected_category' => (string) ($vm['detected_category'] ?? ''),
                        'detected_item_bn' => (string) ($vm['detected_item_bn'] ?? ''),
                        'confidence' => (float) ($vm['confidence'] ?? 0.0),
                        'color_variant_diff' => (bool) ($vm['color_variant_diff'] ?? false),
                        'candidate_ids' => $candIds,
                        'reason' => (string) ($vm['reason'] ?? ''),
                        'method' => (string) ($vm['method'] ?? 'vision_multi'),
                    ];
                    if ($verdict === 'PAYMENT_PROOF') {
                        $isPaymentProof = true;
                        $visionText = 'PAYMENT_PROOF';
                        $description = 'PAYMENT_PROOF';
                    } elseif ($verdict === 'MATCH' && ! empty($vm['product']) && $vm['product'] instanceof Product) {
                        $matchedProductId = (int) $vm['product']->id;
                        $visionText = trim((string) ($vm['detected_item_bn'] ?: $vm['product']->name));
                        $description = 'Verified catalog match: '.$vm['product']->name.' (confidence: '.round((float) $vm['confidence'], 2).')';
                    } else {
                        $matchedProductId = null;
                        $visionText = trim((string) ($vm['detected_item_bn'] ?: $vm['detected_category'] ?: ''));
                        $description = trim(($visionText !== '' ? $visionText.' — ' : '').($verdict === 'NOT_FOUND' ? 'NOT in seller catalog' : $verdict));
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('ProductVisualMatchService failed safely in MessageNormalizer', [
                    'business_id' => $biz,
                    'error_class' => get_class($e),
                ]);
            }
        }

        // 3. Fallback vision description ONLY if ProductVisualMatchService was unavailable.
        if ($visualMatch === null && ! $isPaymentProof && $budget['allowed'] && $file['exists'] && $file['bytes'] !== '') {
            $bytes = $file['bytes'];
            $mime = $this->detectFileMime($file['abs']) ?: $this->imageMimeFromPath($relPath);
            $res = $this->llm->describeImage(
                new LLMRequest(
                    taskType: 'vision',
                    prompt: 'Identify the product in this customer image in 2-6 plain English keywords ONLY (color + material + item category). Do not write filler phrases or guess brand names. If it is a bKash/Nagad/Rocket/bank transfer payment receipt screenshot, reply ONLY "PAYMENT_PROOF".',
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
                'api_configuration_id' => $res->apiConfigurationId,
                'model' => $res->model,
                'fallback_used' => $res->fallbackUsed,
                'status' => $res->ok ? 'ok' : 'failed',
                'error_reason' => $res->errorReason,
                'error_type' => $res->errorType,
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

        return [
            'matched_product_id' => $matchedProductId,
            'description' => $description,
            'vision_text' => $visionText,
            'is_payment_proof' => $isPaymentProof,
            'visual_match' => $visualMatch,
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

    /**
     * Unified Ad / Post / Link Referral Capture (Step 9) — single authoritative path shared by
     * Meta Messenger/IG, WhatsApp Cloud, and TikTok/Zernio `referral.received` webhooks.
     * Enriches verified campaign metadata from `ad_campaigns` when present, NEVER fabricates fields,
     * and resolves advertised product_id via ref=product:ID, products.post_ids, or prior mappings.
     *
     * @param  array<string, mixed>  $referral
     * @return array{context_source_id: ?int, product_id: ?int, post_unmapped: ?array{post_id: string, source_type: string}}
     */
    public function captureReferralContext(int $biz, Conversation $conversation, array $referral): array
    {
        if (! SchemaGuard::hasTable('context_sources') || $referral === []) {
            return ['context_source_id' => null, 'product_id' => null, 'post_unmapped' => null];
        }

        $adId = trim((string) ($referral['ad_id'] ?? ($referral['source_id'] ?? '')));
        $postId = trim((string) ($referral['ads_context_data']['post_id'] ?? $referral['post_id'] ?? ''));
        $ref = trim((string) ($referral['ref'] ?? ''));
        $campaignId = trim((string) ($referral['campaign_id'] ?? ($referral['ads_context_data']['campaign_id'] ?? '')));
        $creativeId = trim((string) ($referral['creative_id'] ?? ($referral['ads_context_data']['creative_id'] ?? '')));
        $sourceTypeRaw = strtolower(trim((string) ($referral['source_type'] ?? '')));

        $sourceType = $postId !== '' ? 'post' : (($adId !== '' || $campaignId !== '' || $sourceTypeRaw === 'ad') ? 'ad' : 'ref_link');
        $externalRef = $postId !== '' ? $postId : ($adId !== '' ? $adId : ($campaignId !== '' ? $campaignId : ($ref !== '' ? $ref : null)));

        // Lookup verified synced AdCampaign name if campaign_id exists in local ad_campaigns table
        $verifiedCampaignName = null;
        if ($campaignId !== '' && SchemaGuard::hasTable('ad_campaigns')) {
            $verifiedCampaignName = \App\Models\AdCampaign::where('business_id', $biz)
                ->where('external_id', $campaignId)
                ->value('name');
        }

        $meta = array_filter([
            'ref' => $ref ?: null,
            'source' => $referral['source'] ?? ($referral['source_type'] ?? null),
            'source_url' => $referral['source_url'] ?? null,
            'ad_id' => $adId ?: null,
            'campaign_id' => $campaignId ?: null,
            'campaign_name' => $verifiedCampaignName ?: null,
            'creative_id' => $creativeId ?: null,
            'ad_title' => $referral['ads_context_data']['ad_title'] ?? ($referral['headline'] ?? ($referral['ad_name'] ?? null)),
            'ad_body' => $referral['body'] ?? null,
            'post_id' => $postId ?: null,
        ]);

        $productId = null;
        if ($ref !== '' && preg_match('/product[:=](\d+)/', $ref, $m)) {
            $found = Product::where('business_id', $biz)->find((int) $m[1]);
            $productId = $found?->id;
        }

        // Resolve product_id from products.post_ids (works for post_id and ad_id mappings)
        if ($productId === null && $externalRef !== null && SchemaGuard::hasColumn('products', 'post_ids')) {
            $candidates = Product::where('business_id', $biz)
                ->whereNotNull('post_ids')
                ->get(['id', 'post_ids']);
            foreach ($candidates as $prod) {
                $ids = array_map('strval', (array) ($prod->post_ids ?? []));
                if (in_array($externalRef, $ids, true) || ($adId !== '' && in_array($adId, $ids, true))) {
                    $productId = (int) $prod->id;
                    break;
                }
            }
        }

        // Fallback: resolve product_id from an existing shop-level context_sources mapping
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

        return ['context_source_id' => $row->id, 'product_id' => $productId, 'post_unmapped' => $postUnmapped];
    }

    /** True when the message contains only emojis / punctuation / whitespace (migrated from RuralAiReplyBrain). */
    private function isEmojiOnly(string $text): bool
    {
        $t = trim($text);
        if ($t === '') {
            return false;
        }
        $withoutText = (string) preg_replace('/[\p{L}\p{N}]/u', '', $t);

        return $withoutText === $t && mb_strlen($t, 'UTF-8') <= 24;
    }

    /** @return array{context_source_id: ?int, post_unmapped: ?array{post_id: string, source_type: string}} */
    private function captureContextSources(int $biz, Conversation $conversation, ChatMessage $message, array $attMeta, array $msgMeta): array
    {
        if (! SchemaGuard::hasTable('context_sources')) {
            return ['context_source_id' => null, 'post_unmapped' => null];
        }

        $referral = is_array($msgMeta['referral'] ?? null) ? $msgMeta['referral'] : null;
        if ($referral !== null) {
            $res = $this->captureReferralContext($biz, $conversation, $referral);

            return ['context_source_id' => $res['context_source_id'], 'post_unmapped' => $res['post_unmapped']];
        }

        $type = $message->attachment_type ? strtolower((string) $message->attachment_type) : null;
        $sourceType = null;
        $externalRef = null;
        $productId = null;
        $meta = [];

        if (in_array($type, ['share', 'story_reply', 'story_mention', 'post'], true)) {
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
