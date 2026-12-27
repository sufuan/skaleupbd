<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\User;
use App\Services\RuleBrainService;
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IncomingMessageNotificationBadgeTest extends TestCase
{
    use RefreshDatabase;

    public function test_incoming_message_creates_bell_notification_updates_sidebar_badge_and_exposes_latest_inbound(): void
    {
        $adminShop = Business::create([
            'name' => 'Scalenow Bd',
            'public_id' => ShopContext::ADMIN_SHOP,
            'status' => 'approved',
        ]);
        $admin = User::factory()->create([
            'business_id' => null,
            'is_owner' => false,
            'role' => 'admin',
            'is_platform_admin' => true,
            'email_verified_at' => now(),
        ]);

        $sellerShop = Business::create([
            'name' => 'Amira Boutique',
            'public_id' => 'amira-'.uniqid(),
            'status' => 'approved',
        ]);
        $seller = User::factory()->create([
            'business_id' => $sellerShop->id,
            'is_owner' => true,
            'role' => 'admin',
            'is_platform_admin' => false,
            'email_verified_at' => now(),
        ]);

        // 1. Incoming customer message on Admin's own shop (Scalenow Bd)
        $convAdmin = Conversation::create([
            'business_id' => $adminShop->id,
            'channel' => 'facebook',
            'external_id' => 'psid_owner_fb_1',
            'customer_name' => 'K M Abu Sufian',
        ]);
        $msgAdmin = app(RuleBrainService::class)->storeIncoming($convAdmin, 'Hi, price koto?');

        // Burst second message within 15s should NOT create duplicate bell notification
        app(RuleBrainService::class)->storeIncoming($convAdmin, 'Size L ache?');
        $this->assertSame(1, AppNotification::where('business_id', $adminShop->id)->where('kind', 'message')->count());

        // Platform Admin sees BOTH messages_inbox=1, notifications_unread=1, notifications_items, and latest_inbound
        $adminCounts = $this->actingAs($admin)->getJson('/sidebar-counts')->assertOk()->json();
        $this->assertSame(1, $adminCounts['messages_inbox']);
        $this->assertSame(1, $adminCounts['notifications_unread']);
        $this->assertSame('K M Abu Sufian', $adminCounts['latest_inbound']['customer_name']);
        $this->assertSame($convAdmin->id, $adminCounts['latest_inbound']['conversation_id']);
        $this->assertNotEmpty($adminCounts['notifications_items']);
        $this->assertSame('message', $adminCounts['notifications_items'][0]['kind']);

        // Seller B MUST NOT see Admin's shop notification or inbound message
        $sellerBefore = $this->actingAs($seller)->getJson('/sidebar-counts')->assertOk()->json();
        $this->assertSame(0, $sellerBefore['messages_inbox']);
        $this->assertSame(0, $sellerBefore['notifications_unread']);
        $this->assertNull($sellerBefore['latest_inbound']);

        // 2. Incoming message on Seller's shop lights up ONLY Seller's badges (never leaks into Admin bell!)
        $convSeller = Conversation::create([
            'business_id' => $sellerShop->id,
            'channel' => 'tiktok',
            'external_id' => 'tt_buyer_1',
            'customer_name' => 'Rafiq TikTok',
        ]);
        app(RuleBrainService::class)->storeIncoming($convSeller, 'Eta order korte chai');

        $sellerAfter = $this->actingAs($seller)->getJson('/sidebar-counts')->assertOk()->json();
        $this->assertSame(1, $sellerAfter['messages_inbox']);
        $this->assertSame(1, $sellerAfter['notifications_unread']);
        $this->assertSame('Rafiq TikTok', $sellerAfter['latest_inbound']['customer_name']);
        $this->assertSame('tiktok', $sellerAfter['latest_inbound']['channel']);

        // Admin's bell stays strictly 1 (only Admin's own shop + platform alerts, never Seller B's shop!)
        $adminAfter = $this->actingAs($admin)->getJson('/sidebar-counts')->assertOk()->json();
        $this->assertSame(1, $adminAfter['notifications_unread']);
    }
}
