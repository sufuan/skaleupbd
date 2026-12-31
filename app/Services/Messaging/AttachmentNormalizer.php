<?php

namespace App\Services\Messaging;

/**
 * Shared, provider-agnostic attachment normalizer across TikTok/Zernio,
 * Facebook Messenger, Instagram DM, and WhatsApp.
 *
 * Guarantees:
 * - Inspects ALL attachments in the payload (never stops at index 0).
 * - Traverses nested media/payload/audio/voice/file objects safely.
 * - Never mistakes image/thumbnail/video/avatar URLs for audio.
 * - Never crashes on missing, null, or malformed arrays.
 */
class AttachmentNormalizer
{
    private const AUDIO_TYPES = ['audio', 'voice', 'voice_note', 'ptt', 'audio_note', 'sound'];

    private const IMAGE_TYPES = ['image', 'photo', 'picture', 'sticker'];

    private const AUDIO_EXTENSIONS = ['ogg', 'oga', 'opus', 'mp3', 'm4a', 'aac', 'wav', 'amr', 'webm', 'flac'];

    /**
     * Normalize attachments from a Zernio webhook or Zernio REST API message object.
     *
     * @param  array<string, mixed>  $message
     * @param  array<string, mixed>  $metadata
     * @return array{type: string, path: ?string, meta: array<string, mixed>}|null
     */
    public function extractFromZernio(array $message, array $metadata = []): ?array
    {
        $ttMsgType = strtolower(trim((string) ($metadata['tiktokMessageType'] ?? ($message['metadata']['tiktokMessageType'] ?? ''))));
        $rawList = is_array($message['attachments'] ?? null) ? $message['attachments'] : [];

        $normalizedItems = [];
        foreach ($rawList as $idx => $item) {
            if (! is_array($item)) {
                continue;
            }
            $norm = $this->normalizeSingleItem($item, $ttMsgType);
            if ($norm !== null) {
                $norm['_idx'] = $idx;
                $normalizedItems[] = $norm;
            }
        }

        // Also check top-level nested audio/voice/media objects if attachments array had no audio.
        foreach (['audio', 'voice', 'voiceNote', 'voice_note', 'media', 'file'] as $key) {
            if (! empty($message[$key]) && is_array($message[$key])) {
                $hintType = in_array($key, ['audio', 'voice', 'voiceNote', 'voice_note'], true) ? 'audio' : '';
                $norm = $this->normalizeSingleItem($message[$key], $hintType ?: $ttMsgType);
                if ($norm !== null) {
                    $normalizedItems[] = $norm;
                }
            }
        }

        // Check direct mediaUrl / audioUrl / voiceUrl scalar fields (never avatar/picture URLs).
        $directAudioUrl = $this->firstNonEmptyString([
            $message['audioUrl'] ?? null,
            $message['audio_url'] ?? null,
            $message['voiceUrl'] ?? null,
            $message['voice_url'] ?? null,
        ]);
        if ($directAudioUrl !== '') {
            $normalizedItems[] = [
                'type' => 'audio',
                'url' => $directAudioUrl,
                'mime' => $this->firstNonEmptyString([$message['mimeType'] ?? null, $message['mime_type'] ?? null]),
                'duration' => $this->extractDuration($message),
                'media_id' => $this->firstNonEmptyString([$message['mediaId'] ?? null, $message['fileId'] ?? null]),
                'name' => '',
                'title' => '',
                'post_id' => '',
                'voice' => true,
                'is_audio_confident' => true,
            ];
        } else {
            $directMediaUrl = trim((string) ($message['mediaUrl'] ?? $message['media_url'] ?? ''));
            if ($directMediaUrl !== '' && $normalizedItems === []) {
                $mime = strtolower(trim((string) ($message['mimeType'] ?? $message['mime_type'] ?? '')));
                $isAudio = str_starts_with($mime, 'audio/')
                    || in_array($ttMsgType, self::AUDIO_TYPES, true)
                    || $this->urlLooksLikeAudio($directMediaUrl);
                $isImage = ! $isAudio && (str_starts_with($mime, 'image/') || $ttMsgType === 'image');
                $normalizedItems[] = [
                    'type' => $isAudio ? 'audio' : ($isImage ? 'image' : 'document'),
                    'url' => $directMediaUrl,
                    'mime' => $mime,
                    'duration' => $this->extractDuration($message),
                    'media_id' => $this->firstNonEmptyString([$message['mediaId'] ?? null, $message['fileId'] ?? null]),
                    'name' => '',
                    'title' => '',
                    'post_id' => '',
                    'voice' => $isAudio,
                    'is_audio_confident' => $isAudio,
                ];
            }
        }

        if ($normalizedItems === []) {
            return null;
        }

        return $this->selectPrimaryAttachment($normalizedItems);
    }

    /**
     * Normalize attachments from a Meta (Facebook Messenger / Instagram) webhook message.
     *
     * @param  array<string, mixed>  $message
     * @return array{type: string, path: ?string, meta: array<string, mixed>}|null
     */
    public function extractFromMeta(array $message): ?array
    {
        $rawList = is_array($message['attachments'] ?? null) ? $message['attachments'] : [];
        if ($rawList === []) {
            return null;
        }

        $normalizedItems = [];
        foreach ($rawList as $idx => $item) {
            if (! is_array($item)) {
                continue;
            }
            $norm = $this->normalizeSingleItem($item, '');
            if ($norm !== null) {
                $norm['_idx'] = $idx;
                $normalizedItems[] = $norm;
            }
        }

        if ($normalizedItems === []) {
            return null;
        }

        return $this->selectPrimaryAttachment($normalizedItems);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>|null
     */
    private function normalizeSingleItem(array $item, string $typeHint): ?array
    {
        $payload = is_array($item['payload'] ?? null) ? $item['payload'] : [];
        $media = is_array($item['media'] ?? null) ? $item['media'] : [];
        $audioNode = is_array($item['audio'] ?? null) ? $item['audio'] : (is_array($payload['audio'] ?? null) ? $payload['audio'] : []);
        $voiceNode = is_array($item['voice'] ?? null) ? $item['voice'] : (is_array($payload['voice'] ?? null) ? $payload['voice'] : []);
        $fileNode = is_array($item['file'] ?? null) ? $item['file'] : (is_array($payload['file'] ?? null) ? $payload['file'] : []);

        $rawType = strtolower(trim($this->firstNonEmptyString([
            $item['type'] ?? null,
            $payload['type'] ?? null,
            $media['type'] ?? null,
            $audioNode !== [] || $voiceNode !== [] ? 'audio' : null,
            $typeHint !== '' && $typeHint !== 'other' ? $typeHint : null,
        ])));

        $mime = strtolower(trim($this->firstNonEmptyString([
            $audioNode['mimeType'] ?? null,
            $audioNode['mime_type'] ?? null,
            $voiceNode['mimeType'] ?? null,
            $voiceNode['mime_type'] ?? null,
            $item['mimeType'] ?? null,
            $item['mime_type'] ?? null,
            $item['contentType'] ?? null,
            $payload['mimeType'] ?? null,
            $payload['mime_type'] ?? null,
            $media['mimeType'] ?? null,
            $media['mime_type'] ?? null,
            $fileNode['mimeType'] ?? null,
            $fileNode['mime_type'] ?? null,
        ])));

        $voiceFlag = ! empty($payload['voice'])
            || ! empty($item['voice'])
            || ! empty($item['isVoice'])
            || ! empty($item['is_voice'])
            || ! empty($item['ptt'])
            || $voiceNode !== [];

        // Extract audio-specific URL first if audio/voice node exists; NEVER pull thumbnail/preview/avatar as audio!
        $audioSpecificUrl = $this->firstNonEmptyString([
            $audioNode['url'] ?? null,
            $audioNode['downloadUrl'] ?? null,
            $audioNode['src'] ?? null,
            $voiceNode['url'] ?? null,
            $voiceNode['downloadUrl'] ?? null,
            $voiceNode['src'] ?? null,
            $item['audioUrl'] ?? null,
            $item['voiceUrl'] ?? null,
        ]);

        $genericUrl = $this->firstNonEmptyString([
            $item['url'] ?? null,
            $item['downloadUrl'] ?? null,
            $item['mediaUrl'] ?? null,
            $item['src'] ?? null,
            $payload['url'] ?? null,
            $payload['downloadUrl'] ?? null,
            $payload['src'] ?? null,
            $media['url'] ?? null,
            $media['downloadUrl'] ?? null,
            $media['src'] ?? null,
            $fileNode['url'] ?? null,
            $fileNode['downloadUrl'] ?? null,
        ]);

        $isImageExplicit = in_array($rawType, self::IMAGE_TYPES, true) || str_starts_with($mime, 'image/');
        $isVideoExplicit = ($rawType === 'video' || str_starts_with($mime, 'video/'))
            && ! $voiceFlag
            && $audioSpecificUrl === ''
            && ! in_array($typeHint, self::AUDIO_TYPES, true);

        $isAudio = ! $isImageExplicit && ! $isVideoExplicit && (
            in_array($rawType, self::AUDIO_TYPES, true)
            || str_starts_with($mime, 'audio/')
            || $voiceFlag
            || $audioSpecificUrl !== ''
            || in_array($typeHint, self::AUDIO_TYPES, true)
            || ($genericUrl !== '' && $this->urlLooksLikeAudio($genericUrl))
        );

        $url = $isAudio ? ($audioSpecificUrl !== '' ? $audioSpecificUrl : $genericUrl) : $genericUrl;

        // Guard against image/thumbnail URLs masquerading as audio
        if ($isAudio && $url !== '' && $this->urlLooksLikeImage($url)) {
            $url = '';
        }

        $finalType = match (true) {
            $isAudio => 'audio',
            $rawType === 'location' => 'location',
            in_array($rawType, ['sticker', 'like', 'thumbs_up'], true) => 'sticker',
            in_array($rawType, ['share', 'story_reply', 'story_mention', 'post', 'reel', 'ig_reel'], true) => $rawType,
            $isImageExplicit => 'image',
            $isVideoExplicit => 'video',
            $rawType === 'file', $rawType === '' => 'document',
            default => $rawType,
        };

        $coords = is_array($payload['coordinates'] ?? null) ? $payload['coordinates'] : [];
        $duration = $this->extractDuration($audioNode)
            ?? $this->extractDuration($voiceNode)
            ?? $this->extractDuration($item)
            ?? $this->extractDuration($payload)
            ?? $this->extractDuration($media);

        $mediaId = $this->firstNonEmptyString([
            $audioNode['id'] ?? null,
            $voiceNode['id'] ?? null,
            $item['mediaId'] ?? null,
            $item['media_id'] ?? null,
            $item['fileId'] ?? null,
            $item['file_id'] ?? null,
            $payload['media_id'] ?? null,
            $payload['id'] ?? null,
            $media['id'] ?? null,
        ]);

        if ($url === '' && $mediaId === '' && $finalType !== 'location' && $finalType !== 'audio' && empty($payload['sticker_id'])) {
            return null;
        }

        return [
            'type' => $finalType,
            'url' => $url,
            'mime' => $mime,
            'duration' => $duration,
            'media_id' => $mediaId,
            'sticker_id' => $payload['sticker_id'] ?? null,
            'lat' => $coords['lat'] ?? null,
            'long' => $coords['long'] ?? $coords['lng'] ?? null,
            'name' => $this->firstNonEmptyString([$item['name'] ?? null, $item['filename'] ?? null, $fileNode['name'] ?? null]),
            'title' => $this->firstNonEmptyString([$item['title'] ?? null, $payload['title'] ?? null]),
            'post_id' => $this->firstNonEmptyString([$item['postId'] ?? null, $payload['post_id'] ?? null]),
            'voice' => $isAudio,
            'is_audio_confident' => $isAudio && ($url !== '' || $mediaId !== ''),
        ];
    }

    /**
     * Pick the primary attachment: if ANY attachment is audio (especially with a usable URL/media_id),
     * select it even if a thumbnail/preview appeared at index 0. Keep safe metadata for remaining items.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{type: string, path: ?string, meta: array<string, mixed>}
     */
    private function selectPrimaryAttachment(array $items): array
    {
        $primary = null;
        // 1. Prefer confident audio with URL or media_id
        foreach ($items as $it) {
            if ($it['type'] === 'audio' && ! empty($it['is_audio_confident'])) {
                $primary = $it;
                break;
            }
        }
        // 2. Else any audio item
        if ($primary === null) {
            foreach ($items as $it) {
                if ($it['type'] === 'audio') {
                    $primary = $it;
                    break;
                }
            }
        }
        // 3. Else first usable attachment (preserves existing image/location/sticker/document behavior)
        if ($primary === null) {
            $primary = $items[0];
        }

        $extraSummary = [];
        foreach ($items as $it) {
            if ($it === $primary) {
                continue;
            }
            $extraSummary[] = array_filter([
                'type' => $it['type'],
                'url' => $it['url'] ?: null,
                'mime' => $it['mime'] ?: null,
            ], fn ($v) => $v !== null && $v !== '');
        }

        $meta = array_filter([
            'url' => $primary['url'] ?? '',
            'mime' => $primary['mime'] ?? '',
            'duration' => $primary['duration'] ?? null,
            'media_id' => $primary['media_id'] ?? '',
            'sticker_id' => $primary['sticker_id'] ?? null,
            'lat' => $primary['lat'] ?? null,
            'long' => $primary['long'] ?? null,
            'name' => $primary['name'] ?? '',
            'title' => $primary['title'] ?? '',
            'post_id' => $primary['post_id'] ?? '',
            'voice' => ! empty($primary['voice']) ? true : null,
            'attachment_count' => count($items) > 1 ? count($items) : null,
            'extra_attachments' => $extraSummary !== [] ? $extraSummary : null,
        ], fn ($v) => $v !== '' && $v !== null);

        return [
            'type' => (string) $primary['type'],
            'path' => null,
            'meta' => $meta,
        ];
    }

    /** @param array<string, mixed> $node */
    private function extractDuration(array $node): ?float
    {
        foreach (['duration', 'durationSeconds', 'duration_seconds', 'audioDuration'] as $k) {
            if (isset($node[$k]) && is_numeric($node[$k]) && (float) $node[$k] > 0) {
                $val = (float) $node[$k];
                // Some APIs send milliseconds in `duration` (> 3600s unlikely for a voice note)
                return $val > 3600 ? round($val / 1000, 1) : round($val, 1);
            }
        }
        foreach (['durationMs', 'duration_ms'] as $k) {
            if (isset($node[$k]) && is_numeric($node[$k]) && (float) $node[$k] > 0) {
                return round(((float) $node[$k]) / 1000, 1);
            }
        }

        return null;
    }

    /** @param list<mixed> $candidates */
    private function firstNonEmptyString(array $candidates): string
    {
        foreach ($candidates as $c) {
            if (is_string($c) && trim($c) !== '') {
                return trim($c);
            }
        }

        return '';
    }

    private function urlLooksLikeAudio(string $url): bool
    {
        $ext = strtolower((string) pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));

        return $ext !== '' && in_array($ext, self::AUDIO_EXTENSIONS, true);
    }

    private function urlLooksLikeImage(string $url): bool
    {
        $ext = strtolower((string) pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));

        return in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg'], true);
    }
}
