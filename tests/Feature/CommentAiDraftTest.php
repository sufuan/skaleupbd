<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Comment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommentAiDraftTest extends TestCase
{
    use RefreshDatabase;

    private function shopWithComment(string $status = 'awaiting'): array
    {
        $biz = Business::create(['name' => 'Test Shop', 'public_id' => 'test-shop-' . uniqid(), 'status' => 'approved']);
        $user = User::create([
            'name' => 'Owner', 'email' => 'owner-' . uniqid() . '@example.com',
            'password' => bcrypt('password123'), 'role' => 'admin',
            'business_id' => $biz->id, 'is_owner' => true,
        ]);
        $pack = \App\Models\PointPack::where('is_active', true)->orderBy('price_bdt')->firstOrFail();
        app(\App\Services\TokenService::class)->purchase($biz->id, $pack->id, null, 'test', 'comment test', $user->id);
        // Store setup complete (connection key exists) so gates pass.
        \App\Models\ApiKey::create([
            'business_id' => $biz->id,
            'key_hash' => hash('sha256', 'sk_' . str_repeat('b', 48)),
            'last4' => 'bbbb', 'scopes' => [],
        ]);
        $comment = Comment::create([
            'business_id' => $biz->id, 'channel' => 'facebook', 'post_label' => 'Post 1',
            'author_name' => 'Customer', 'body' => 'dam koto?', 'status' => $status,
        ]);

        return [$biz, $user, $comment];
    }

    public function test_ai_draft_without_product_reports_no_rule_matched(): void
    {
        // Price rule needs a product to quote live figures; with none,
        // the brain must refuse honestly instead of inventing a price.
        [, $user, $comment] = $this->shopWithComment();
        $this->actingAs($user)
            ->post("/messages/comments/{$comment->id}/ai-draft")
            ->assertRedirect()
            ->assertSessionHas('error');
        $this->assertSame(0, $comment->replies()->count());
    }

    public function test_ai_draft_refused_when_not_awaiting(): void
    {
        [, $user, $comment] = $this->shopWithComment('replied');
        $this->actingAs($user)
            ->post("/messages/comments/{$comment->id}/ai-draft")
            ->assertRedirect()
            ->assertSessionHas('error');
    }

    public function test_comments_page_loads(): void
    {
        [, $user] = $this->shopWithComment();
        $this->actingAs($user)->followingRedirects()->get('/messages/comments')->assertOk();
    }
}
