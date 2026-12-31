<?php

namespace Tests\Feature;

use App\Jobs\ProcessVoiceMessageJob;
use App\Models\Business;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Ai\Contracts\LLMClient;
use App\Services\Ai\DTO\EmbeddingResponse;
use App\Services\Ai\DTO\LLMRequest;
use App\Services\Ai\DTO\LLMResponse;
use App\Services\Ai\Pipeline\AiPipelineOrchestrator;
use App\Services\Messaging\AttachmentNormalizer;
use App\Services\Messaging\VoiceMediaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class VoiceMessagePipelineTest extends TestCase
{
    use RefreshDatabase;

    public function test_attachment_normalizer_handles_multiple_attachments_and_nested_audio(): void
    {
        $norm = new AttachmentNormalizer();

        // Thumbnail at index 0, actual voice audio at index 1 -> MUST pick audio, NOT thumbnail!
        $res = $norm->extractFromZernio([
            'attachments' => [
                ['type' => 'image', 'url' => 'https://media.zernio.com/thumb.jpg'],
                ['type' => 'file', 'mimeType' => 'audio/mp4', 'payload' => ['url' => 'https://media.zernio.com/voice.m4a', 'voice' => true, 'duration' => 8]],
            ],
        ], ['tiktokMessageType' => 'other']);

        $this->assertNotNull($res);
        $this->assertSame('audio', $res['type']);
        $this->assertSame('https://media.zernio.com/voice.m4a', $res['meta']['url']);
        $this->assertSame(8.0, $res['meta']['duration']);
        $this->assertSame(2, $res['meta']['attachment_count']);

        // Image URL alone must NEVER be mistaken for audio
        $img = $norm->extractFromZernio([
            'attachments' => [
                ['type' => 'image', 'url' => 'https://media.zernio.com/photo.jpg'],
            ],
        ], ['tiktokMessageType' => 'image']);
        $this->assertNotNull($img);
        $this->assertSame('image', $img['type']);

        // Nested voice object with durationMs
        $nested = $norm->extractFromZernio([
            'voice' => ['downloadUrl' => 'https://cdn.fbsbx.com/v/note.ogg', 'mime_type' => 'audio/ogg; codecs=opus', 'durationMs' => 6400],
        ]);
        $this->assertNotNull($nested);
        $this->assertSame('audio', $nested['type']);
        $this->assertSame('https://cdn.fbsbx.com/v/note.ogg', $nested['meta']['url']);
        $this->assertSame(6.4, $nested['meta']['duration']);

        // Malformed/empty payload must return null without throwing
        $this->assertNull($norm->extractFromZernio(['attachments' => [null, 'bad', []]], ['tiktokMessageType' => 'other']));
    }

    public function test_voice_media_service_ssrf_and_host_allowlist_guards(): void
    {
        $svc = app(VoiceMediaService::class);

        $this->assertFalse($svc->validateMediaUrl('http://media.zernio.com/a.ogg')['ok']);
        $this->assertFalse($svc->validateMediaUrl('https://127.0.0.1/secret.ogg')['ok']);
        $this->assertFalse($svc->validateMediaUrl('https://169.254.169.254/latest/meta-data')['ok']);
        $this->assertFalse($svc->validateMediaUrl('https://evil.example.com/voice.ogg')['ok']);
        $this->assertFalse($svc->validateMediaUrl('https://user:pass@media.zernio.com/voice.ogg')['ok']);
        $this->assertFalse($svc->validateMediaUrl('https://media.zernio.com:8443/voice.ogg')['ok']);
        $this->assertTrue($svc->validateMediaUrl('https://media.zernio.com/voice.ogg')['ok']);
        $this->assertTrue($svc->validateMediaUrl('https://cdn.fbsbx.com/v/audio.mp4')['ok']);
    }

    public function test_audio_streaming_enforces_strict_cross_seller_isolation(): void
    {
        $bizA = Business::create(['name' => 'Shop A', 'slug' => 'shop-a-'.uniqid(), 'status' => 'active']);
        $bizB = Business::create(['name' => 'Shop B', 'slug' => 'shop-b-'.uniqid(), 'status' => 'active']);

        $userA = User::factory()->create(['business_id' => $bizA->id, 'role' => 'owner', 'status' => 'active']);
        $userB = User::factory()->create(['business_id' => $bizB->id, 'role' => 'owner', 'status' => 'active']);

        $convA = Conversation::create(['business_id' => $bizA->id, 'channel' => 'tiktok', 'external_id' => 'ext-a-1', 'customer_name' => 'Cust A']);
        $rel = "chat-media/{$bizA->id}/test-voice-".uniqid().'.wav';
        $abs = storage_path('app/public/'.$rel);
        @mkdir(dirname($abs), 0755, true);
        file_put_contents($abs, "RIFF\x24\x00\x00\x00WAVEfmt \x10\x00\x00\x00\x01\x00\x01\x00\x40\x1f\x00\x00\x80\x3e\x00\x00\x02\x00\x10\x00data\x00\x00\x00\x00");

        $msgA = ChatMessage::create([
            'business_id' => $bizA->id,
            'conversation_id' => $convA->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => '',
            'status' => 'sent',
            'attachment_type' => 'audio',
            'attachment_path' => $rel,
            'attachment_meta' => ['mime' => 'audio/wav', 'voice' => true],
        ]);

        try {
            // Owner seller gets 200 OK with audio/wav
            $this->actingAs($userA)
                ->get("/messages/audio/{$msgA->id}")
                ->assertStatus(200)
                ->assertHeader('Content-Type', 'audio/wav');

            // Different seller MUST get 403 Forbidden (zero cross-tenant audio leakage!)
            $this->actingAs($userB)
                ->get("/messages/audio/{$msgA->id}")
                ->assertStatus(403);
        } finally {
            @unlink($abs);
        }
    }

    public function test_human_takeover_transcribes_customer_voice_without_sending_ai_reply(): void
    {
        // Bind deterministic fake LLM client for STT
        $this->app->bind(LLMClient::class, fn () => new class implements LLMClient
        {
            public function generateText(LLMRequest $request): LLMResponse { return LLMResponse::failure('gemini', 'fake', 'unused'); }
            public function generateJson(LLMRequest $request): LLMResponse { return LLMResponse::failure('gemini', 'fake', 'unused'); }
            public function describeImage(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse { return LLMResponse::failure('gemini', 'fake', 'unused'); }
            public function embedText(string $text, ?int $businessId = null): EmbeddingResponse { return EmbeddingResponse::failure('fake', 'unused'); }
            public function transcribeAudio(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse
            {
                return new LLMResponse(ok: true, provider: 'gemini', model: 'fake-stt', text: 'আমাকে দুই সেট থ্রি-পিস দেন', inputTokens: 10, outputTokens: 8, latencyMs: 50);
            }
        });

        $biz = Business::create(['name' => 'Shop Takeover', 'slug' => 'shop-to-'.uniqid(), 'status' => 'active']);
        $conv = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'tiktok',
            'external_id' => 'ext-to-1',
            'customer_name' => 'Cust TO',
            'ai_paused' => true, // Human takeover active!
        ]);

        $rel = "chat-media/{$biz->id}/takeover-".uniqid().'.wav';
        $abs = storage_path('app/public/'.$rel);
        @mkdir(dirname($abs), 0755, true);
        file_put_contents($abs, "RIFF\x24\x00\x00\x00WAVEfmt \x10\x00\x00\x00\x01\x00\x01\x00\x40\x1f\x00\x00\x80\x3e\x00\x00\x02\x00\x10\x00data\x00\x00\x00\x00");

        $msg = ChatMessage::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => '',
            'status' => 'sent',
            'attachment_type' => 'audio',
            'attachment_path' => $rel,
            'attachment_meta' => ['mime' => 'audio/wav', 'voice' => true],
        ]);

        try {
            $run = app(AiPipelineOrchestrator::class)->runForConversation($conv->id, $msg->id);
            $msg->refresh();

            // Transcript MUST be saved for seller inbox!
            $this->assertSame('আমাকে দুই সেট থ্রি-পিস দেন', $msg->meta['transcript'] ?? null);
            $this->assertSame('ok', $msg->meta['transcript_status'] ?? null);

            // ZERO unauthorized AI reply sent!
            $this->assertSame('skipped', $run?->final_action);
            $this->assertSame(0, ChatMessage::where('conversation_id', $conv->id)->where('direction', 'out')->count());
        } finally {
            @unlink($abs);
        }
    }

    public function test_legacy_process_voice_job_routes_only_to_unified_pipeline_and_skips_outgoing(): void
    {
        Queue::fake();
        $biz = Business::create(['name' => 'Shop LegacyCheck', 'slug' => 'shop-lc-'.uniqid(), 'status' => 'active']);
        $conv = Conversation::create(['business_id' => $biz->id, 'channel' => 'tiktok', 'external_id' => 'ext-lc-1', 'customer_name' => 'Cust LC']);

        // Outgoing seller voice echo MUST NOT trigger AI!
        $outMsg = ChatMessage::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'direction' => 'out',
            'sender' => 'staff',
            'body' => '',
            'status' => 'sent',
            'attachment_type' => 'audio',
            'attachment_meta' => ['voice' => true],
        ]);

        (new ProcessVoiceMessageJob($outMsg->id))->handle(
            app(VoiceMediaService::class),
            app(\App\Services\Ai\Pipeline\MessageNormalizer::class),
            app(AiPipelineOrchestrator::class),
        );

        $this->assertSame(0, ChatMessage::where('conversation_id', $conv->id)->where('sender', 'ai')->count());
    }
}
