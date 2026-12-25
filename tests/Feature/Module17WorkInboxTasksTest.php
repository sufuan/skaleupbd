<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\FollowUp;
use App\Models\Storefront;
use App\Models\TeamTask;
use App\Models\User;
use App\Models\WorkTask;
use App\Services\WorkInboxService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class Module17WorkInboxTasksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::createFromFormat('Y-m-d H:i', '2026-12-26 11:00', 'Asia/Dhaka'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{Business, User} */
    private function makeShop(): array
    {
        $biz = Business::create([
            'name' => 'Ops Shop '.uniqid(),
            'public_id' => 'ops_'.uniqid(),
            'status' => 'approved',
        ]);
        BusinessWallet::create([
            'business_id' => $biz->id,
            'balance' => 300,
            'first_purchase_at' => now(),
        ]);
        Storefront::create([
            'business_id' => $biz->id,
            'subdomain' => 'ops-'.uniqid(),
            'status' => 'published',
        ]);
        $owner = User::factory()->create([
            'business_id' => $biz->id,
            'is_owner' => true,
            'role' => 'admin',
            'name' => 'Shop Owner',
        ]);

        return [$biz, $owner];
    }

    public function test_work_inbox_control_includes_in_progress_under_open_and_supports_detail_reopen_run_now(): void
    {
        [$biz, $owner] = $this->makeShop();

        $this->actingAs($owner)->post('/work-inbox/tasks', [
            'title' => 'Verify courier hold parcel',
            'detail' => 'Customer requested evening delivery',
            'priority' => 'urgent',
            'assign' => 'self',
        ])->assertRedirect();

        $task = WorkTask::where('business_id', $biz->id)->sole();
        $this->assertSame('Customer requested evening delivery', $task->detail);

        $this->actingAs($owner)->post("/work-inbox/tasks/{$task->id}/start")->assertRedirect();
        $task->refresh();
        $this->assertSame('in_progress', $task->status);

        // Open filter on Control must include in_progress tasks
        $this->actingAs($owner)->get('/work-inbox/control?status=open')
            ->assertOk()
            ->assertInertia(fn (Assert $p) => $p
                ->component('WorkInbox/Control')
                ->where('tasks.0.id', $task->id)
                ->where('tasks.0.status', 'in_progress'));

        // Done and Reopen lifecycle
        $this->actingAs($owner)->post("/work-inbox/tasks/{$task->id}/done", ['note' => 'Delivered'])->assertRedirect();
        $task->refresh();
        $this->assertSame('done', $task->status);

        $this->actingAs($owner)->post("/work-inbox/tasks/{$task->id}/reopen")->assertRedirect();
        $task->refresh();
        $this->assertSame('open', $task->status);

        // Manual run-now rule check
        $this->actingAs($owner)->post('/work-inbox/run-now')->assertRedirect();
    }

    public function test_work_inbox_rules_29_and_30_fire_on_overdue_followups(): void
    {
        [$biz, $owner] = $this->makeShop();
        $wi = app(WorkInboxService::class);
        $wi->seedDefaults($biz->id);

        FollowUp::create([
            'business_id' => $biz->id,
            'customer_name' => 'Karim Buyer',
            'customer_phone' => '01711000011',
            'type' => 'callback',
            'channel' => 'phone',
            'priority' => 'urgent',
            'status' => 'scheduled',
            'assignee_user_id' => $owner->id,
            'scheduled_at' => now()->subHours(2),
        ]);

        FollowUp::create([
            'business_id' => $biz->id,
            'customer_name' => 'Salma Buyer',
            'customer_phone' => '01711000022',
            'type' => 'payment_due',
            'channel' => 'phone',
            'priority' => 'high',
            'status' => 'scheduled',
            'assignee_user_id' => $owner->id,
            'scheduled_at' => now()->subHours(3),
        ]);

        $stats = $wi->evaluate($biz->id);
        $this->assertGreaterThanOrEqual(2, $stats['created']);
        $this->assertTrue(WorkTask::where('business_id', $biz->id)->where('rule_key', 'callback_missed')->exists());
        $this->assertTrue(WorkTask::where('business_id', $biz->id)->where('rule_key', 'followup_overdue')->exists());
    }

    public function test_task_and_followup_full_crud_outcome_and_tenant_isolation(): void
    {
        [$bizA, $ownerA] = $this->makeShop();
        [$bizB, $ownerB] = $this->makeShop();

        // /module/task redirects to /tasks/board
        $this->actingAs($ownerA)->get('/module/task')->assertRedirect('/tasks/board');

        // All 5 Task & Follow-up pages render 200
        $this->actingAs($ownerA)->get('/tasks/board')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Tasks/Board'));
        $this->actingAs($ownerA)->get('/tasks/cockpit')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Tasks/Cockpit'));
        $this->actingAs($ownerA)->get('/tasks/follow-ups')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Tasks/FollowUps'));
        $this->actingAs($ownerA)->get('/tasks/my-follow-ups')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Tasks/MyFollowUps'));
        $this->actingAs($ownerA)->get('/tasks/performance')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Tasks/Performance'));

        // Create & update TeamTask
        $this->actingAs($ownerA)->post('/tasks', [
            'title' => 'Pack urgent Eid orders',
            'priority' => 'urgent',
            'category' => 'order',
            'assignee_user_id' => $ownerA->id,
        ])->assertRedirect();

        $task = TeamTask::where('business_id', $bizA->id)->sole();
        $this->actingAs($ownerA)->post("/tasks/{$task->id}/status", ['status' => 'done'])->assertRedirect();
        $this->assertSame('done', $task->fresh()->status);

        // Cross-tenant isolation: shop B cannot touch shop A's task
        $this->actingAs($ownerB)->post("/tasks/{$task->id}/status", ['status' => 'todo'])->assertNotFound();
        $this->actingAs($ownerB)->delete("/tasks/{$task->id}")->assertNotFound();

        // Schedule Follow-up & log outcome with next callback auto-creation
        $this->actingAs($ownerA)->post('/tasks/follow-ups', [
            'customer_name' => 'Nadia Sultana',
            'customer_phone' => '01811223344',
            'type' => 'order_confirm',
            'channel' => 'phone',
            'priority' => 'high',
            'scheduled_at' => '2026-12-26 14:00',
        ])->assertRedirect();

        $fu = FollowUp::where('business_id', $bizA->id)->sole();
        $this->actingAs($ownerA)->post("/tasks/follow-ups/{$fu->id}/outcome", [
            'outcome' => 'callback_requested',
            'outcome_note' => 'Asked to call at 5 PM',
            'next_scheduled_at' => '2026-12-26 17:00',
        ])->assertRedirect();

        $fu->refresh();
        $this->assertSame('completed', $fu->status);
        $this->assertNotNull($fu->next_follow_up_id);
        $this->assertSame(2, FollowUp::where('business_id', $bizA->id)->count());

        // Cross-tenant isolation on follow-up
        $this->actingAs($ownerB)->delete("/tasks/follow-ups/{$fu->id}")->assertNotFound();
    }
}
