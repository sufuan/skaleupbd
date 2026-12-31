<?php

namespace App\Services\Messaging;

use App\Models\ChannelConnection;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Services\Ai\AiLog;
use App\Services\Zernio\ZernioClient;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Shared Voice Media Recovery, SSRF-Safe Download, Local Storage & Observability Service.
 *
 * Used across ALL channels (TikTok, Messenger, Instagram, WhatsApp) for BOTH:
 * - Seller outgoing voice echoes (recovery + local caching for playback, NEVER AI/STT).
 * - Customer incoming voice messages (recovery + local caching + safe status tracking).
 */
class VoiceMediaService
{
    public const MAX_AUDIO_BYTES = 16 * 1024 * 1024; // 16 MB

    private const ALLOWED_MEDIA_HOSTS = [
        'fbcdn.net',
        'fbsbx.com',
        'lookaside.fbsbx.com',
        'cdninstagram.com',
        'whatsapp.net',
        'zernio.com',
        'media.zernio.com',
        'tiktok.com',
        'tiktokcdn.com',
        'tiktokcdn-us.com',
        'tiktokcdn-eu.com',
        'tiktokcdn-in.com',
        'tiktokv.com',
        'byteoversea.com',
        'ibytedtos.com',
        'ibyteimg.com',
        'byteimg.com',
        'muscdn.com',
        'cloudfront.net',
        'amazonaws.com',
        'r2.cloudflarestorage.com',
        'storage.googleapis.com',
        'akamaized.net',
    ];

    public function __construct(
        private readonly AttachmentNormalizer $normalizer,
        private readonly ZernioClient $zernio,
    ) {}

    /**
     * Ensure a voice message has local stored audio if recoverable from either:
     * 1. Existing local file
     * 2. Remote URL already in attachment_meta
     * 3. Authorized provider re-fetch (Zernio conversation messages API)
     *
     * Never throws; updates structured voice_status / failure_class on the message safely.
     *
     * @return array{ok: bool, path: ?string, status: string, failure_class: ?string, recovered_via: ?string}
     */
    public function recoverAndStoreAudio(ChatMessage $message, ?Conversation $conversation = null, bool $allowProviderRefetch = true): array
    {
        $conv = $conversation ?? $message->conversation;
        $biz = (int) $message->business_id;
        $attMeta = (array) ($message->attachment_meta ?? []);
        $msgMeta = (array) ($message->meta ?? []);

        // 1. Already stored locally & file exists on disk!
        if (! empty($message->attachment_path) && $this->localFileExists((string) $message->attachment_path)) {
            $this->stampVoiceState($message, 'audio_available', null, null);

            return [
                'ok' => true,
                'path' => (string) $message->attachment_path,
                'status' => 'audio_available',
                'failure_class' => null,
                'recovered_via' => 'local_cache',
            ];
        }

        // 2. Try downloading from existing remote URL in attachment_meta
        $url = trim((string) ($attMeta['url'] ?? ''));
        if ($url !== '') {
            $dl = $this->downloadAndStore($message, $url);
            if ($dl['ok']) {
                return [
                    'ok' => true,
                    'path' => $dl['path'],
                    'status' => 'audio_available',
                    'failure_class' => null,
                    'recovered_via' => 'webhook_url',
                ];
            }
            // If URL expired or download failed, fall through to provider re-fetch if supported!
            $downloadError = $dl['error'];
        } else {
            $downloadError = null;
        }

        // 3. Controlled provider re-fetch (Zernio Inbox API) when audio URL is missing or expired
        if ($allowProviderRefetch && $conv && $this->isZernioConversation($conv)) {
            AiLog::info('voice_checkpoint', [
                'stage' => 'media_retrieval_attempted',
                'business_id' => $biz,
                'conversation_id' => $conv->id,
                'message_id' => $message->id,
                'direction' => (string) $message->direction,
                'channel' => (string) $conv->channel,
            ]);

            $refetched = $this->attemptZernioRefetch($message, $conv);
            if ($refetched['ok'] && ! empty($refetched['url'])) {
                $attMeta = array_merge($attMeta, array_filter([
                    'url' => $refetched['url'],
                    'mime' => $refetched['mime'] ?? null,
                    'duration' => $refetched['duration'] ?? null,
                    'refetch_checked_at' => now()->toIso8601String(),
                ], fn ($v) => $v !== null && $v !== ''));
                $message->attachment_meta = $attMeta;
                $message->save();

                $dl2 = $this->downloadAndStore($message, (string) $refetched['url']);
                if ($dl2['ok']) {
                    return [
                        'ok' => true,
                        'path' => $dl2['path'],
                        'status' => 'audio_available',
                        'failure_class' => null,
                        'recovered_via' => 'provider_refetch',
                    ];
                }
                $downloadError = $dl2['error'];
            } else {
                $attMeta['refetch_checked_at'] = now()->toIso8601String();
                $message->attachment_meta = $attMeta;
                $message->save();
            }
        }

        // 4. Audio conclusively unavailable (or download failed)
        $failureClass = $downloadError ?: 'provider_no_audio';
        $reason = $downloadError ? 'media_download_failed' : 'platform_audio_unavailable';
        $this->stampVoiceState($message, 'audio_unavailable', $reason, $failureClass);

        AiLog::info('voice_checkpoint', [
            'stage' => 'processing_failed',
            'business_id' => $biz,
            'conversation_id' => $conv?->id,
            'message_id' => $message->id,
            'direction' => (string) $message->direction,
            'channel' => (string) ($conv?->channel ?? ''),
            'failure_class' => $failureClass,
        ]);

        return [
            'ok' => false,
            'path' => null,
            'status' => 'audio_unavailable',
            'failure_class' => $failureClass,
            'recovered_via' => null,
        ];
    }

    /**
     * Validate remote media URL against strict SSRF & host allowlist rules.
     *
     * @return array{ok: bool, error: ?string}
     */
    public function validateMediaUrl(string $url): array
    {
        $url = trim($url);
        if ($url === '' || ! str_starts_with(strtolower($url), 'https://')) {
            return ['ok' => false, 'error' => 'invalid_url_scheme'];
        }
        $parts = parse_url($url);
        $host = strtolower(trim((string) ($parts['host'] ?? '')));
        if ($host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return ['ok' => false, 'error' => 'unauthorized_media_host'];
        }
        if (isset($parts['port']) && ! in_array((int) $parts['port'], [443], true)) {
            return ['ok' => false, 'error' => 'unauthorized_media_port'];
        }

        // Block raw IP literals (private, loopback, link-local, or any raw IP)
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return ['ok' => false, 'error' => 'ip_literal_blocked'];
        }

        $hostAllowed = false;
        foreach (self::ALLOWED_MEDIA_HOSTS as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.'.$suffix)) {
                $hostAllowed = true;
                break;
            }
        }
        if (! $hostAllowed) {
            return ['ok' => false, 'error' => 'unauthorized_media_host'];
        }

        // DNS resolution SSRF guard: reject if resolved IP is private/reserved/loopback
        $ips = @gethostbynamel($host);
        if (is_array($ips) && $ips !== []) {
            foreach ($ips as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                    return ['ok' => false, 'error' => 'private_network_blocked'];
                }
            }
        }

        return ['ok' => true, 'error' => null];
    }

    /**
     * Download remote audio safely and save permanently in application storage (`chat-media/{biz}/msg-{id}.{ext}`).
     *
     * @param  array<string, string>  $headers
     * @return array{ok: bool, path: ?string, mime: ?string, size: int, error: ?string}
     */
    public function downloadAndStore(ChatMessage $message, string $url, array $headers = []): array
    {
        $check = $this->validateMediaUrl($url);
        if (! $check['ok']) {
            return ['ok' => false, 'path' => null, 'mime' => null, 'size' => 0, 'error' => $check['error']];
        }

        try {
            $res = Http::timeout(20)
                ->connectTimeout(8)
                ->withOptions(['allow_redirects' => ['max' => 3, 'strict' => true, 'protocols' => ['https']]])
                ->withHeaders($headers)
                ->get($url);

            if (! $res->successful()) {
                $err = in_array($res->status(), [401, 403, 404, 410], true) ? 'media_url_expired' : 'media_download_failed';

                return ['ok' => false, 'path' => null, 'mime' => null, 'size' => 0, 'error' => $err];
            }

            $bytes = $res->body();
            $size = strlen($bytes);
            if ($size === 0) {
                return ['ok' => false, 'path' => null, 'mime' => null, 'size' => 0, 'error' => 'invalid_audio_empty'];
            }
            if ($size > self::MAX_AUDIO_BYTES) {
                return ['ok' => false, 'path' => null, 'mime' => null, 'size' => $size, 'error' => 'audio_too_large'];
            }

            $ct = strtolower(trim(explode(';', (string) ($res->header('Content-Type') ?? ''))[0]));
            // Reject HTML error pages / JSON / images masquerading as audio
            if ($ct !== '' && (str_starts_with($ct, 'text/') || str_starts_with($ct, 'image/') || $ct === 'application/json')) {
                return ['ok' => false, 'path' => null, 'mime' => $ct, 'size' => $size, 'error' => 'invalid_audio_mime'];
            }

            $urlExt = strtolower((string) pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
            $ext = match (true) {
                str_contains($ct, 'mp4'), str_contains($ct, 'm4a'), in_array($urlExt, ['m4a', 'mp4'], true) => 'm4a',
                str_contains($ct, 'mpeg'), str_contains($ct, 'mp3'), $urlExt === 'mp3' => 'mp3',
                str_contains($ct, 'aac'), $urlExt === 'aac' => 'aac',
                str_contains($ct, 'wav'), $urlExt === 'wav' => 'wav',
                str_contains($ct, 'webm'), $urlExt === 'webm' => 'webm',
                str_contains($ct, 'amr'), $urlExt === 'amr' => 'amr',
                str_contains($ct, 'flac'), $urlExt === 'flac' => 'flac',
                default => 'ogg',
            };

            $relPath = 'chat-media/'.(int) $message->business_id.'/msg-'.$message->id.'.'.$ext;
            if (! $this->writePublicFile($relPath, $bytes)) {
                return ['ok' => false, 'path' => null, 'mime' => $ct, 'size' => $size, 'error' => 'storage_failure'];
            }

            $resolvedMime = $this->normalizeAudioMime($ct, $ext);
            $attMeta = (array) ($message->attachment_meta ?? []);
            $attMeta['mime'] = $resolvedMime;
            $attMeta['file_size'] = $size;
            $attMeta['voice_status'] = 'audio_available';
            unset($attMeta['media_unavailable_reason']);

            $message->attachment_path = $relPath;
            $message->attachment_meta = $attMeta;
            $message->save();

            AiLog::info('voice_checkpoint', [
                'stage' => 'media_stored',
                'business_id' => (int) $message->business_id,
                'conversation_id' => (int) $message->conversation_id,
                'message_id' => (int) $message->id,
                'direction' => (string) $message->direction,
                'mime' => $resolvedMime,
                'size_bytes' => $size,
            ]);

            return ['ok' => true, 'path' => $relPath, 'mime' => $resolvedMime, 'size' => $size, 'error' => null];
        } catch (\Throwable) {
            return ['ok' => false, 'path' => null, 'mime' => null, 'size' => 0, 'error' => 'media_download_failed'];
        }
    }

    /**
     * Controlled Zernio v1 conversation messages re-fetch for a single message.
     *
     * @return array{ok: bool, url: ?string, mime: ?string, duration: ?float}
     */
    public function attemptZernioRefetch(ChatMessage $message, Conversation $conversation): array
    {
        $state = (array) ($conversation->state_data ?? []);
        $zernioConvId = trim((string) ($state['zernio_conversation_id'] ?? ''));
        if ($zernioConvId === '') {
            return ['ok' => false, 'url' => null, 'mime' => null, 'duration' => null];
        }

        $conn = $conversation->channel_connection_id
            ? ChannelConnection::where('business_id', (int) $conversation->business_id)->find($conversation->channel_connection_id)
            : null;
        if (! $conn) {
            $conn = ChannelConnection::where('business_id', (int) $conversation->business_id)
                ->where('channel', 'zernio')
                ->where('status', '!=', 'disconnected')
                ->get()
                ->first(fn ($c) => strtolower((string) (($c->meta ?? [])['platform'] ?? '')) === strtolower((string) $conversation->channel));
        }

        $accountId = $conn ? trim((string) ($conn->external_id ?? (($conn->meta ?? [])['zernio_account_id'] ?? ''))) : '';
        if ($accountId === '') {
            return ['ok' => false, 'url' => null, 'mime' => null, 'duration' => null];
        }

        $res = $this->zernio->get(
            '/inbox/conversations/'.rawurlencode($zernioConvId).'/messages',
            ['accountId' => $accountId, 'limit' => 25],
            false
        );
        if (! $res['ok']) {
            return ['ok' => false, 'url' => null, 'mime' => null, 'duration' => null];
        }

        $items = (array) ($res['data']['messages'] ?? $res['data']['data'] ?? []);
        $extId = trim((string) ($message->external_id ?? ''));
        $platId = trim((string) (($message->meta ?? [])['platform_message_id'] ?? ($message->attachment_meta ?? [])['platform_message_id'] ?? ''));

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $itemIds = array_filter([
                trim((string) ($item['id'] ?? '')),
                trim((string) ($item['_id'] ?? '')),
                trim((string) ($item['platformMessageId'] ?? '')),
            ]);
            $matched = ($extId !== '' && in_array($extId, $itemIds, true))
                || ($platId !== '' && in_array($platId, $itemIds, true));

            if (! $matched) {
                continue;
            }

            $extracted = $this->normalizer->extractFromZernio($item, (array) ($item['metadata'] ?? []));
            $foundUrl = trim((string) ($extracted['meta']['url'] ?? ''));
            if ($extracted !== null && $extracted['type'] === 'audio' && $foundUrl !== '') {
                return [
                    'ok' => true,
                    'url' => $foundUrl,
                    'mime' => ! empty($extracted['meta']['mime']) ? (string) $extracted['meta']['mime'] : null,
                    'duration' => isset($extracted['meta']['duration']) && is_numeric($extracted['meta']['duration']) ? (float) $extracted['meta']['duration'] : null,
                ];
            }

            return ['ok' => false, 'url' => null, 'mime' => null, 'duration' => null];
        }

        return ['ok' => false, 'url' => null, 'mime' => null, 'duration' => null];
    }

    public function normalizeAudioMime(string $hintMime, string $ext = 'ogg'): string
    {
        $c = strtolower(trim(explode(';', $hintMime)[0]));

        return match (true) {
            $c === 'video/mp4', $c === 'audio/x-m4a', $c === 'audio/m4a', $ext === 'm4a', $ext === 'mp4' => 'audio/mp4',
            $c === 'audio/aac', $c === 'audio/x-aac', $ext === 'aac' => 'audio/aac',
            $c === 'audio/mpeg', $c === 'audio/mp3', $ext === 'mp3' => 'audio/mpeg',
            $c === 'audio/wav', $c === 'audio/x-wav', $ext === 'wav' => 'audio/wav',
            $c === 'audio/webm', $c === 'video/webm', $ext === 'webm' => 'audio/webm',
            $c === 'audio/amr', $ext === 'amr' => 'audio/amr',
            $c === 'audio/flac', $ext === 'flac' => 'audio/flac',
            str_starts_with($c, 'audio/') => $c,
            default => 'audio/ogg',
        };
    }

    public function localFileExists(string $relPath): bool
    {
        $clean = ltrim($relPath, '/');
        if ($clean === '' || str_contains($clean, '..')) {
            return false;
        }
        $abs = storage_path('app/public/'.$clean);

        return is_file($abs) && filesize($abs) > 0;
    }

    public function stampVoiceState(ChatMessage $message, string $voiceStatus, ?string $unavailableReason, ?string $failureClass): void
    {
        $attMeta = (array) ($message->attachment_meta ?? []);
        $msgMeta = (array) ($message->meta ?? []);

        $attMeta['voice_status'] = $voiceStatus;
        if ($unavailableReason !== null) {
            $attMeta['media_unavailable_reason'] = $unavailableReason;
        } else {
            unset($attMeta['media_unavailable_reason']);
        }
        if ($failureClass !== null) {
            $msgMeta['voice_failure_class'] = $failureClass;
        } else {
            unset($msgMeta['voice_failure_class']);
        }
        $msgMeta['voice_status'] = $voiceStatus;

        // Seller outgoing voice echoes do NOT carry customer transcription status.
        if ($message->direction === 'out') {
            unset($attMeta['transcript_status'], $msgMeta['transcript_status']);
        }

        $message->attachment_meta = $attMeta;
        $message->meta = $msgMeta;
        $message->save();
    }

    private function isZernioConversation(Conversation $conv): bool
    {
        $state = (array) ($conv->state_data ?? []);

        return ! empty($state['zernio_conversation_id']) || $conv->channel === 'tiktok';
    }

    private function writePublicFile(string $relPath, string $bytes): bool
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
}
