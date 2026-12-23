<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\Business;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Handoff;
use App\Models\WhatsAppAccount;
use App\Services\Ai\Pipeline\OutboundReplySender;
use App\Services\Ai\SellerAiSettingsService;
use App\Services\WhatsApp\WhatsAppSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppStep5OutboundTest extends TestCase
{
    use RefreshDatabase;

    private function makeReadyWhatsAppConversation(int $bizId, string $waId = '8801315775550', bool $windowOpen = true): array
    {
        app(SellerAiSettingsService::class)->setWhatsappDirectEnabled($bizId, true);
        $acc = WhatsAppAccount::factory()->create([
            'business_id' => $bizId,
            'phone_number_id' => '1588133927707190',
            'status' => WhatsAppAccount::STATUS_CONNECTED,
        ]);
        $conv = Conversation::create([
            'business_id' => $bizId,
            'channel' => 'whatsapp',
            'external_id' => $waId,
            'customer_name' => 'Test WA Customer',
            'customer_phone' => $waId,
            'last_inbound_at' => $windowOpen ? now()->subMinutes(10) : now()->subHours(26),
            'window_expires_at' => $windowOpen ? now()->addHours(23) : now()->subHours(2),
        ]);

        return [$acc, $conv];
    }

    public function test_inside_24h_auto_sends_and_records_wamid_and_dedupes_retries(): void
    {
        $biz = Business::create(['name' => 'WA Out Shop', 'public_id' => 'wa-out-'.uniqid()]);
        [, $conv] = $this->makeReadyWhatsAppConversation($biz->id, '8801315775550', true);

        Http::fake([
            'https://graph.facebook.com/v27.0/1588133927707190/messages' => Http::response([
                'messaging_product' => 'whatsapp',
                'messages' => [['id' => 'wamid.SENT_OK_1']],
            ], 200),
        ]);

        $sender = app(OutboundReplySender::class);
        $res = $sender->deliver(
            conversation: $conv,
            text: 'Ji vaiya, White Cotton Panjabi er dam 1250 taka, stock e ache.',
            aiMode: 'auto',
            withinBusinessHours: true,
            outsideHoursAction: 'draft',
            quickReplies: [
                ['title' => 'Order Now', 'payload' => 'ORDER'],
                ['title' => 'Very Long Button Title Over 20 Chars', 'payload' => 'LONG'],
                ['title' => 'Size Chart', 'payload' => 'SIZE'],
                ['title' => 'Fourth Button Dropped', 'payload' => 'FOURTH'],
            ],
            meta: ['dedupe_key' => 'ai-run-101'],
        );

        $this->assertTrue($res['sent']);
        $this->assertSame('sent', $res['final_action']);

        $msg = ChatMessage::findOrFail($res['message_id']);
        $this->assertSame('wamid.SENT_OK_1', $msg->external_id);
        $this->assertSame('sent', $msg->delivery_status);

        // Verify Meta interactive button limits (max 3 buttons, max 20 chars per title)
        Http::assertSent(function ($req) {
            $btns = $req['interactive']['action']['buttons'] ?? [];

            return count($btns) === 3
                && mb_strlen($btns[1]['reply']['title']) <= 20;
        });

        // Dedupe key prevents double-sending on retry
        [$ok2] = app(WhatsAppSender::class)->sendForConversation($conv, $msg, [], 'ai-run-101');
        $this->assertTrue($ok2);
        Http::assertSentCount(1);
    }

    public function test_outside_24h_window_blocks_freeform_saves_draft_and_opens_handoff(): void
    {
        Http::fake();
        $biz = Business::create(['name' => 'WA Window Shop', 'public_id' => 'wa-win-'.uniqid()]);
        [, $conv] = $this->makeReadyWhatsAppConversation($biz->id, '8801315775550', false);

        $res = app(OutboundReplySender::class)->deliver(
            conversation: $conv,
            text: 'Hello again!',
            aiMode: 'auto',
            withinBusinessHours: true,
            outsideHoursAction: 'draft',
        );

        $this->assertFalse($res['sent']);
        $this->assertTrue($res['window_blocked']);
        $this->assertSame('draft', $res['final_action']);
        $this->assertDatabaseHas('handoffs', ['conversation_id' => $conv->id, 'reason_code' => 'window_closed_24h']);
        Http::assertNothingSent();
    }

    public function test_draft_mode_never_calls_meta_and_error_190_marks_needs_attention(): void
    {
        $biz = Business::create(['name' => 'WA Err Shop', 'public_id' => 'wa-err-'.uniqid()]);
        [$acc, $conv] = $this->makeReadyWhatsAppConversation($biz->id, '8801315775550', true);

        // Draft mode -> zero Meta calls
        Http::fake();
        $draftRes = app(OutboundReplySender::class)->deliver(
            conversation: $conv,
            text: 'Draft reply text',
            aiMode: 'draft',
            withinBusinessHours: true,
            outsideHoursAction: 'draft',
        );
        $this->assertFalse($draftRes['sent']);
        $this->assertSame('draft', $draftRes['final_action']);
        Http::assertNothingSent();

        // Error 190 -> marks account needs_attention, alerts seller, demotes to draft, NO blind retry (1 call only!)
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake([
            'https://graph.facebook.com/v27.0/1588133927707190/messages' => Http::response([
                'error' => ['code' => 190, 'message' => 'Error validating access token'],
            ], 401),
        ]);

        $failRes = app(OutboundReplySender::class)->deliver(
            conversation: $conv,
            text: 'Auto reply text',
            aiMode: 'auto',
            withinBusinessHours: true,
            outsideHoursAction: 'draft',
        );

        $this->assertFalse($failRes['sent']);
        $this->assertSame('draft', $failRes['final_action']);
        Http::assertSentCount(1);

        $acc->refresh();
        $this->assertSame(WhatsAppAccount::STATUS_NEEDS_ATTENTION, $acc->status);
        $this->assertSame(1, AppNotification::where('business_id', $biz->id)->where('kind', 'whatsapp_token_invalid')->count());
    }

    public function test_simulation_allowlist_blocks_non_allowlisted_number_with_zero_meta_calls(): void
    {
        $this->app['env'] = 'simulation';
        config()->set('whatsapp.simulation_allowlist', ['8801315775550']);

        Http::fake();
        $biz = Business::create(['name' => 'WA Allowlist Shop', 'public_id' => 'wa-allow-'.uniqid()]);
        [, $conv] = $this->makeReadyWhatsAppConversation($biz->id, '8801999999999', true);

        $res = app(OutboundReplySender::class)->deliver(
            conversation: $conv,
            text: 'Should be blocked by allowlist',
            aiMode: 'auto',
            withinBusinessHours: true,
            outsideHoursAction: 'draft',
        );

        $this->assertFalse($res['sent']);
        $this->assertStringContainsString('blocked_by_simulation_allowlist', (string) $res['error']);
        Http::assertNothingSent();
    }
}
