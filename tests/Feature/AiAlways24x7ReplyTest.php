<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\SellerSetting;
use App\Services\Ai\Pipeline\PolicyEngine;
use App\Services\Ai\SellerAiSettingsService;
use App\Services\RuleBrainService;
use App\Services\SettingsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AiAlways24x7ReplyTest extends TestCase
{
    use RefreshDatabase;

    public function test_ai_replies_24x7_at_midnight_even_when_legacy_working_hours_text_exists(): void
    {
        // Freeze clock to 23:45 Asia/Dhaka (previously blocked as "shop closed")
        Carbon::setTestNow(Carbon::create(2026, 12, 27, 23, 45, 0, 'Asia/Dhaka'));

        try {
            $biz = Business::create(['name' => 'Scalenow Bd', 'public_id' => 'sn-247-'.uniqid(), 'status' => 'approved']);
            $settings = app(SettingsService::class);
            $settings->set('ai.autonomy', ['panic' => false, 'facebook' => 'full_auto', 'whatsapp' => 'full_auto', 'instagram' => 'full_auto', 'comment' => 'draft']);
            // Even if legacy global working_hours string exists in DB, AI MUST reply 24/7 by default!
            $settings->set('ai.working_hours', 'সকাল 9টা — রাত 11টা');

            // 1. Default SellerSetting outside_hours_action is 'auto' (24/7)
            $sellerSetting = app(SellerAiSettingsService::class)->forBusiness($biz->id);
            $this->assertSame('auto', $sellerSetting->outside_hours_action);

            // 2. PolicyEngine (AI-first pipeline) treats 23:45 Dhaka as OPEN (24/7)
            $policy = app(PolicyEngine::class);
            $this->assertTrue($policy->isWithinBusinessHours($biz->id, $sellerSetting, Carbon::now('Asia/Dhaka')));

            // 3. RuleBrainService (legacy pipeline) sends real reply as 'sent' and NEVER sends "দোকান বন্ধ আছে"
            $conv = Conversation::create([
                'business_id' => $biz->id,
                'channel' => 'facebook',
                'external_id' => 'psid_night_customer',
                'customer_name' => 'Night Buyer',
            ]);

            $reply = app(RuleBrainService::class)->handleIncoming($conv, 'Hi');
            $this->assertNotNull($reply);
            $this->assertSame('sent', $reply->status, 'AI reply must be sent live at 23:45, NOT downgraded to draft');

            $allOut = ChatMessage::where('conversation_id', $conv->id)->where('direction', 'out')->get();
            foreach ($allOut as $msg) {
                $this->assertStringNotContainsString('দোকান বন্ধ', (string) $msg->body, 'AI must NEVER send shop-closed message in 24/7 mode');
            }
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_shop_that_explicitly_opts_into_holding_reply_still_works(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 28, 2, 30, 0, 'Asia/Dhaka'));

        try {
            $biz = Business::create(['name' => 'Restricted Shop', 'public_id' => 'sn-res-'.uniqid(), 'status' => 'approved']);
            $s = SellerSetting::create([
                'business_id' => $biz->id,
                'outside_hours_action' => 'holding_reply',
                'business_hours_json' => [
                    'mon' => ['open' => true, 'start' => '09:00', 'end' => '23:00'],
                ],
            ]);

            $this->assertFalse(app(PolicyEngine::class)->isWithinBusinessHours($biz->id, $s, Carbon::now('Asia/Dhaka')));
        } finally {
            Carbon::setTestNow();
        }
    }
}
