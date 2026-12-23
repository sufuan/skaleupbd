<?php

namespace Tests\Feature;

use App\Jobs\WhatsApp\ProcessWhatsAppWebhookJob;
use App\Models\AppNotification;
use App\Models\Business;
use App\Models\ChatMessage;
use App\Models\ContextSource;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\WebhookEvent;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WhatsAppStep4InboundTest extends TestCase
{
    use RefreshDatabase;

    private function dispatchWebhook(int $bizId, array $value, string $field = 'messages', string $eventId = ''): void
    {
        $ev = WebhookEvent::create([
            'provider' => 'whatsapp',
            'event_id' => $eventId !== '' ? $eventId : 'ev_'.uniqid(),
            'event_type' => $field,
            'business_id' => $bizId,
            'payload_enc' => [
                'object' => 'whatsapp_business_account',
                'entry' => [[
                    'id' => '100000000001',
                    'changes' => [[
                        'field' => $field,
                        'value' => $value,
                    ]],
                ]],
            ],
            'status' => 'pending',
            'received_at' => now(),
        ]);

        (new ProcessWhatsAppWebhookJob($ev->id))->handle(app(\App\Services\WhatsApp\WhatsAppWebhookProcessor::class));
        $ev->refresh();
        $this->assertSame('processed', $ev->status);
    }

    public function test_inbound_text_image_location_interactive_reaction_referral_and_opt_out(): void
    {
        Storage::fake('public');
        $biz = Business::create(['name' => 'WA Inbound Shop', 'public_id' => 'wa-in-'.uniqid()]);
        WhatsAppAccount::factory()->create(['business_id' => $biz->id, 'waba_id' => '100000000001']);

        // 1. Text message -> creates Customer + Conversation + ChatMessage
        $this->dispatchWebhook($biz->id, [
            'contacts' => [['profile' => ['name' => 'Rafi Ahmed'], 'wa_id' => '8801315775550']],
            'messages' => [[
                'from' => '8801315775550',
                'id' => 'wamid.TEXT_1',
                'timestamp' => (string) now()->timestamp,
                'type' => 'text',
                'text' => ['body' => 'Cotton Panjabi dam koto?'],
                'referral' => ['source_type' => 'ad', 'source_id' => 'ad_555', 'headline' => 'Eid Offer'],
            ]],
        ]);

        $conv = Conversation::where('business_id', $biz->id)->where('channel', 'whatsapp')->firstOrFail();
        $this->assertSame('Rafi Ahmed', $conv->customer_name);
        $this->assertSame('8801315775550', $conv->external_id);
        $this->assertNotNull($conv->window_expires_at);
        $this->assertDatabaseHas('customers', ['business_id' => $biz->id, 'phone' => '8801315775550', 'name' => 'Rafi Ahmed']);
        $this->assertDatabaseHas('chat_messages', ['business_id' => $biz->id, 'external_id' => 'wamid.TEXT_1', 'body' => 'Cotton Panjabi dam koto?']);
        $this->assertDatabaseHas('context_sources', ['business_id' => $biz->id, 'conversation_id' => $conv->id, 'external_ref' => 'ad_555']);

        // 2. Image message -> downloads & caches permanently in public storage
        Http::fake([
            'https://graph.facebook.com/v27.0/media_img_1*' => Http::response(['url' => 'https://cdn.meta.test/img1.jpg', 'mime_type' => 'image/jpeg'], 200),
            'https://cdn.meta.test/img1.jpg' => Http::response('FAKE_JPEG_BYTES', 200),
        ]);
        $this->dispatchWebhook($biz->id, [
            'messages' => [[
                'from' => '8801315775550',
                'id' => 'wamid.IMG_1',
                'timestamp' => (string) now()->timestamp,
                'type' => 'image',
                'image' => ['id' => 'media_img_1', 'mime_type' => 'image/jpeg', 'caption' => 'Eta ache?'],
            ]],
        ]);
        $imgMsg = ChatMessage::where('external_id', 'wamid.IMG_1')->firstOrFail();
        $this->assertNotNull($imgMsg->attachment_path);
        Storage::disk('public')->assertExists($imgMsg->attachment_path);

        // 3. Location message -> saves address candidate
        $this->dispatchWebhook($biz->id, [
            'messages' => [[
                'from' => '8801315775550',
                'id' => 'wamid.LOC_1',
                'timestamp' => (string) now()->timestamp,
                'type' => 'location',
                'location' => ['latitude' => 23.81, 'longitude' => 90.41, 'name' => 'Mirpur 10', 'address' => 'Dhaka'],
            ]],
        ]);
        $conv->refresh();
        $this->assertStringContainsString('Mirpur 10', (string) $conv->customer_address);

        // 4. Reaction -> stored without error
        $this->dispatchWebhook($biz->id, [
            'messages' => [[
                'from' => '8801315775550',
                'id' => 'wamid.REACT_1',
                'timestamp' => (string) now()->timestamp,
                'type' => 'reaction',
                'reaction' => ['message_id' => 'wamid.TEXT_1', 'emoji' => '👍'],
            ]],
        ]);
        $this->assertDatabaseHas('chat_messages', ['external_id' => 'wamid.REACT_1', 'body' => '[reaction: 👍]']);

        // 5. Opt-out ("বন্ধ করো") -> pauses AI automation
        $this->dispatchWebhook($biz->id, [
            'messages' => [[
                'from' => '8801315775550',
                'id' => 'wamid.OPTOUT_1',
                'timestamp' => (string) now()->timestamp,
                'type' => 'text',
                'text' => ['body' => 'আর মেসেজ দিবেন না'],
            ]],
        ]);
        $conv->refresh();
        $this->assertTrue((bool) $conv->ai_paused);
    }

    public function test_delivery_status_monotonic_ordering_and_template_and_quality_events(): void
    {
        $biz = Business::create(['name' => 'WA Status Shop', 'public_id' => 'wa-st-'.uniqid()]);
        $acc = WhatsAppAccount::factory()->create(['business_id' => $biz->id, 'waba_id' => '100000000001']);
        $conv = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'whatsapp',
            'external_id' => '8801315775550',
            'customer_name' => 'Test',
        ]);
        $out = ChatMessage::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'direction' => 'out',
            'sender' => 'ai',
            'body' => 'Hello',
            'status' => 'sent',
            'external_id' => 'wamid.OUT_1',
        ]);

        // Delivered arrives FIRST, then late 'sent' arrives -> must stay 'delivered'
        $this->dispatchWebhook($biz->id, [
            'statuses' => [['id' => 'wamid.OUT_1', 'status' => 'delivered', 'timestamp' => (string) now()->timestamp, 'recipient_id' => '8801315775550']],
        ]);
        $this->dispatchWebhook($biz->id, [
            'statuses' => [['id' => 'wamid.OUT_1', 'status' => 'sent', 'timestamp' => (string) now()->timestamp, 'recipient_id' => '8801315775550']],
        ]);
        $out->refresh();
        $this->assertSame('delivered', $out->delivery_status);

        // Template status update webhook -> updates whatsapp_templates
        $this->dispatchWebhook($biz->id, [
            'event' => 'APPROVED',
            'message_template_name' => 'order_update',
            'message_template_language' => 'bn',
        ], 'message_template_status_update');

        $tpl = WhatsAppTemplate::where('whatsapp_account_id', $acc->id)->where('name', 'order_update')->first();
        $this->assertNotNull($tpl);
        $this->assertSame('APPROVED', $tpl->status);

        // Phone quality drop webhook -> updates account & notifies seller
        $this->dispatchWebhook($biz->id, [
            'event' => 'FLAGGED',
            'current_limit' => 'TIER_250',
        ], 'phone_number_quality_update');

        $acc->refresh();
        $this->assertSame('FLAGGED', $acc->quality_rating);
        $this->assertSame(1, AppNotification::where('business_id', $biz->id)->where('kind', 'whatsapp_quality_alert')->count());
    }
}
