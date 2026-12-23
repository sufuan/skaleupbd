<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsAppAccount;
use App\Services\Ai\AiLog;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Downloads inbound WhatsApp Cloud API media immediately via /{media_id}
 * (Bearer-authenticated temporary URL) and caches permanently in local storage.
 */
class WhatsAppMediaService
{
    public function __construct(private readonly WhatsAppCloudClient $client) {}

    /**
     * @return array{ok: bool, path: ?string, mime: ?string, error: ?string}
     */
    public function downloadAndCache(WhatsAppAccount $account, string $mediaId, ?string $hintMime = null): array
    {
        $cleanId = trim($mediaId);
        if ($cleanId === '') {
            return ['ok' => false, 'path' => null, 'mime' => $hintMime, 'error' => 'empty_media_id'];
        }

        $token = (string) ($account->access_token_enc ?? '');
        if ($token === '') {
            return ['ok' => false, 'path' => null, 'mime' => $hintMime, 'error' => 'missing_token'];
        }

        try {
            $metaUrl = $this->client->graphBaseUrl().'/'.rawurlencode($cleanId);
            $metaResp = Http::timeout(10)->acceptJson()->withToken($token)->get($metaUrl);
            if (! $metaResp->successful()) {
                return ['ok' => false, 'path' => null, 'mime' => $hintMime, 'error' => 'meta_lookup_http_'.$metaResp->status()];
            }

            $meta = (array) ($metaResp->json() ?? []);
            $downloadUrl = trim((string) ($meta['url'] ?? ''));
            $mime = trim((string) ($meta['mime_type'] ?? $hintMime ?? 'application/octet-stream'));
            if ($downloadUrl === '') {
                return ['ok' => false, 'path' => null, 'mime' => $mime, 'error' => 'missing_download_url'];
            }

            $binResp = Http::timeout(15)->withToken($token)->get($downloadUrl);
            if (! $binResp->successful()) {
                return ['ok' => false, 'path' => null, 'mime' => $mime, 'error' => 'binary_http_'.$binResp->status()];
            }

            $bytes = $binResp->body();
            if ($bytes === '' || strlen($bytes) > 16 * 1024 * 1024) {
                return ['ok' => false, 'path' => null, 'mime' => $mime, 'error' => 'invalid_size'];
            }

            $ext = $this->extensionFromMime($mime);
            $rel = "whatsapp-media/{$account->business_id}/".now()->format('Y-m')."/{$cleanId}.{$ext}";
            if (class_exists(\finfo::class)) {
                Storage::disk('public')->put($rel, $bytes);
            } else {
                $abs = storage_path('app/public/'.ltrim($rel, '/'));
                $dir = dirname($abs);
                if (! is_dir($dir)) {
                    @mkdir($dir, 0755, true);
                }
                if (@file_put_contents($abs, $bytes) === false) {
                    return ['ok' => false, 'path' => null, 'mime' => $mime, 'error' => 'local_write_failed'];
                }
            }

            return ['ok' => true, 'path' => $rel, 'mime' => $mime, 'error' => null];
        } catch (\Throwable $e) {
            AiLog::warning('whatsapp_media_download_failed', [
                'business_id' => $account->business_id,
                'error_class' => get_class($e),
            ]);

            return ['ok' => false, 'path' => null, 'mime' => $hintMime, 'error' => get_class($e)];
        }
    }

    private function extensionFromMime(string $mime): string
    {
        $m = strtolower(trim(explode(';', $mime)[0]));

        return match ($m) {
            'image/jpeg', 'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'audio/ogg' => 'ogg',
            'audio/mpeg', 'audio/mp3' => 'mp3',
            'audio/mp4', 'audio/aac', 'audio/m4a' => 'm4a',
            'video/mp4' => 'mp4',
            'application/pdf' => 'pdf',
            default => 'bin',
        };
    }
}
