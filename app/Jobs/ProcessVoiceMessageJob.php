<?php

namespace App\Jobs;

use App\Models\AiActivity;
use App\Models\ChatMessage;
use App\Services\AiTalkerService;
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
 * A customer sent a voice note. Download it (Meta CDN hosts only),
 * transcribe it, and let the Rule Brain answer the words like any
 * other message. The transcript is kept on the message for staff.
 * Anything that cannot be heard goes to a human — never a guess.
 */
class ProcessVoiceMessageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [15, 60, 180];

    public int $timeout = 60;

    public function __construct(public int $messageId)
    {
    }

    public function handle(RuleBrainService $brain, MetaGraphService $graph, AiTalkerService $talker): void
    {
        $msg = ChatMessage::find($this->messageId);
        if (!$msg || !in_array($msg->attachment_type, ['audio', 'voice'], true)) {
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
        $biz = (int) $msg->business_id;
        $meta = (array) ($msg->meta ?? []);
        $meta['processed'] = true;
        $msg->meta = $meta;
        $msg->save();

        $path = $msg->attachment_path;
        if (!$path) {
            $path = $this->download($msg, $graph);
            if (!$path) {
                $this->toHuman($biz, $conv->id, $conv->customer_name, 'voice note could not be downloaded');
                return;
            }
            $msg->attachment_path = $path;
            $msg->save();
        }
        $abs = Storage::disk('public')->path($path);
        $bytes = is_file($abs) ? (string) file_get_contents($abs) : '';
        $attMeta = (array) ($msg->attachment_meta ?? []);
        $detectedMime = $bytes !== '' ? (string) (mime_content_type($abs) ?: '') : '';
        $mime = $this->normalizeAudioMime((string) ($attMeta['mime'] ?? ''), $detectedMime, $path);
        $transcript = $bytes !== '' ? $talker->transcribe($biz, $bytes, $mime, (int) $conv->id) : null;
        if ($transcript === null || trim($transcript) === '') {
            $this->toHuman($biz, $conv->id, $conv->customer_name, 'voice note could not be transcribed');
            return;
        }
        $meta['transcript'] = trim($transcript);
        $msg->meta = $meta;
        $msg->save();

        $reply = $brain->handleIncoming($conv, trim($transcript), ['prestored_ids' => [$msg->id]]);
        if ($reply) {
            $graph->dispatch($reply);
        }
    }

    /** Normalize audio MIME types for Gemini inline_data (TikTok/Messenger often send .m4a as video/mp4 or octet-stream). */
    private function normalizeAudioMime(string $hintMime, string $detectedMime, string $path): string
    {
        $ext = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
        $candidates = [strtolower(trim(explode(';', $hintMime)[0])), strtolower(trim(explode(';', $detectedMime)[0]))];
        foreach ($candidates as $c) {
            if (in_array($c, ['audio/ogg', 'audio/opus', 'audio/mpeg', 'audio/mp3', 'audio/mp4', 'audio/aac', 'audio/wav', 'audio/webm', 'audio/amr', 'audio/flac'], true)) {
                return $c === 'audio/mp3' ? 'audio/mpeg' : ($c === 'audio/opus' ? 'audio/ogg' : $c);
            }
            if ($c === 'audio/x-m4a' || $c === 'audio/m4a' || $c === 'video/mp4') {
                return 'audio/mp4';
            }
            if ($c === 'video/webm') {
                return 'audio/webm';
            }
        }

        return match ($ext) {
            'm4a', 'mp4' => 'audio/mp4',
            'mp3' => 'audio/mpeg',
            'aac' => 'audio/aac',
            'wav' => 'audio/wav',
            'webm' => 'audio/webm',
            'amr' => 'audio/amr',
            default => 'audio/ogg',
        };
    }

    private function toHuman(int $biz, int $conversationId, ?string $name, string $why): void
    {
        $conv = \App\Models\Conversation::find($conversationId);
        if ($conv) {
            $conv->needs_human = true;
            $conv->save();
        }
        AiActivity::create(['business_id' => $biz, 'conversation_id' => $conversationId, 'action' => 'voice_to_human', 'detail' => ($name ?? 'Customer') . ' — ' . $why, 'source' => 'voice']);
    }

    /** Fetch the audio from Meta's CDN (allowlisted hosts), cap 16 MB. */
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
        $allowedSuffixes = [
            'fbcdn.net',
            'cdninstagram.com',
            'whatsapp.net',
            'zernio.com',
            'tiktokcdn.com',
            'tiktokcdn-us.com',
            'tiktokcdn-eu.com',
            'tiktokcdn-in.com',
            'tiktokv.com',
            'ibyteimg.com',
            'byteimg.com',
            'byteoversea.com',
            'muscdn.com',
            'cloudfront.net',
            'amazonaws.com',
            'r2.cloudflarestorage.com',
            'akamaized.net',
        ];
        $ok = false;
        foreach ($allowedSuffixes as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.'.$suffix) || str_ends_with($host, $suffix)) {
                $ok = true;
                break;
            }
        }
        if (!$ok || $url === '') {
            return null;
        }
        try {
            $res = Http::timeout(25)->withHeaders($headers)->get($url);
            if (!$res->successful()) {
                return null;
            }
            $bytes = $res->body();
            $respMime = strtolower(trim(explode(';', (string) ($res->header('Content-Type') ?? ''))[0]));
        } catch (\Throwable) {
            return null;
        }
        if ($bytes === '' || strlen($bytes) > 16 * 1024 * 1024) {
            return null;
        }
        $urlExt = strtolower((string) pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
        $ext = match (true) {
            str_contains($respMime, 'mp4') || str_contains($respMime, 'm4a') || in_array($urlExt, ['m4a', 'mp4'], true) => 'm4a',
            str_contains($respMime, 'mpeg') || str_contains($respMime, 'mp3') || $urlExt === 'mp3' => 'mp3',
            str_contains($respMime, 'aac') || $urlExt === 'aac' => 'aac',
            str_contains($respMime, 'wav') || $urlExt === 'wav' => 'wav',
            str_contains($respMime, 'webm') || $urlExt === 'webm' => 'webm',
            str_contains($respMime, 'amr') || $urlExt === 'amr' => 'amr',
            default => 'ogg',
        };
        if ($respMime !== '' && $respMime !== 'application/octet-stream') {
            $meta['mime'] = $respMime;
            $msg->attachment_meta = $meta;
            $msg->save();
        }
        $rel = 'chat-media/' . $msg->business_id . '/' . $msg->id . '.' . $ext;
        Storage::disk('public')->put($rel, $bytes);

        return $rel;
    }

    public function failed(\Throwable $e): void
    {
        \Illuminate\Support\Facades\Log::error('ProcessVoiceMessageJob failed permanently', [
            'message_id' => $this->messageId,
            'error' => $e->getMessage(),
        ]);
    }
}
