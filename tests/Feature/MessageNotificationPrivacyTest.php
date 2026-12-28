<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\User;
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MessageNotificationPrivacyTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_owning_seller_or_admin_in_view_as_seller_receives_message_notifications(): void
    {
        $adminShop = Business::create([
            'name' => 'Scalenow Bd',
            'public_id' => ShopContext::ADMIN_SHOP,
            'status' => 'approved',
        ]);
        $sellerAShop = Business::create([
            'name' => 'Sitara Fashion',
            'public_id' => 'sitara-shop-1',
            'status' => 'approved',
        ]);
        $sellerBShop = Business::create([
            'name' => 'Other Fashion',
            'public_id' => 'other-shop-1',
            'status' => 'approved',
        ]);

        $admin = User::factory()->create([
            'business_id' => null,
            'is_platform_admin' => true,
            'role' => 'admin',
            'is_owner' => true,
        ]);
        $sellerA = User::factory()->create([
            'business_id' => $sellerAShop->id,
            'is_platform_admin' => false,
            'role' => 'admin',
            'is_owner' => true,
        ]);
        $sellerB = User::factory()->create([
            'business_id' => $sellerBShop->id,
            'is_platform_admin' => false,
            'role' => 'admin',
            'is_owner' => true,
        ]);

        // Give Seller B an active product so first-time onboarding gate is satisfied
        \App\Models\Product::create([
            'business_id' => $sellerBShop->id,
            'name' => 'Other Shop Item',
            'sku' => 'OTH-1',
            'price' => 500,
            'stock_qty' => 10,
            'is_active' => true,
        ]);

        // Seller A receives an inbound customer message
        $convA = Conversation::create([
            'business_id' => $sellerAShop->id,
            'channel' => 'tiktok',
            'external_id' => 'tt-cust-sitara',
            'customer_name' => 'Sitara Customer',
            'unread_count' => 1,
            'last_inbound_at' => now(),
            'last_message_at' => now(),
        ]);
        $msgA = ChatMessage::create([
            'business_id' => $sellerAShop->id,
            'conversation_id' => $convA->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => 'দাম কত?',
            'status' => 'sent',
        ]);

        // 1. Seller A DOES see their own message & notification
        $resA = $this->actingAs($sellerA)->getJson('/sidebar-counts')->assertOk();
        $resA->assertJsonPath('messages_inbox', 1);
        $resA->assertJsonPath('latest_inbound.id', $msgA->id);

        $pollA = $this->actingAs($sellerA)->getJson('/messages/inbox/poll')->assertOk();
        $pollA->assertJsonPath('latest_inbound_id', $msgA->id);
        $pollA->assertJsonPath('sidebar_unread_count', 1);

        // 2. Seller B NEVER sees Seller A's message or notification
        $resB = $this->actingAs($sellerB)->getJson('/sidebar-counts')->assertOk();
        $resB->assertJsonPath('messages_inbox', 0);
        $resB->assertJsonPath('latest_inbound', null);

        $pollB = $this->actingAs($sellerB)->getJson('/messages/inbox/poll')->assertOk();
        $pollB->assertJsonPath('latest_inbound_id', 0);
        $pollB->assertJsonPath('sidebar_unread_count', 0);

        $this->actingAs($sellerB)->post("/messages/conversations/{$convA->id}/reply", ['body' => 'nope'])->assertForbidden();

        // 3. Platform Admin (normal mode, NOT view-as-seller) NEVER receives Seller A's message or notification
        $resAdmin = $this->actingAs($admin)->getJson('/sidebar-counts')->assertOk();
        $resAdmin->assertJsonPath('messages_inbox', 0);
        $resAdmin->assertJsonPath('latest_inbound', null);

        $pollAdmin = $this->actingAs($admin)->getJson('/messages/inbox/poll')->assertOk();
        $pollAdmin->assertJsonPath('latest_inbound_id', 0);
        $pollAdmin->assertJsonPath('sidebar_unread_count', 0);

        $this->actingAs($admin)->post("/messages/conversations/{$convA->id}/reply", ['body' => 'nope'])->assertForbidden();

        // 4. Platform Admin IN View-as-Seller mode for Seller A DOES receive Seller A's message & notification
        $viewAsSession = [
            ShopContext::SESSION_BUSINESS => $sellerAShop->id,
            ShopContext::SESSION_STARTED => time(),
            ShopContext::SESSION_ADMIN => $admin->id,
        ];
        $resViewAs = $this->actingAs($admin)
            ->withSession($viewAsSession)
            ->getJson('/sidebar-counts')
            ->assertOk();
        $resViewAs->assertJsonPath('messages_inbox', 1);
        $resViewAs->assertJsonPath('latest_inbound.id', $msgA->id);

        $pollViewAs = $this->actingAs($admin)
            ->withSession($viewAsSession)
            ->getJson('/messages/inbox/poll')
            ->assertOk();
        $pollViewAs->assertJsonPath('latest_inbound_id', $msgA->id);
        $pollViewAs->assertJsonPath('sidebar_unread_count', 1);
    }
}
