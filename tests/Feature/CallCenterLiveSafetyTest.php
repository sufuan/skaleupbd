<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\User;
use App\Services\CallCenter\CallConfigService;
use App\Services\CallCenter\CallPaymentService;
use App\Support\ShopContext;
use Database\Seeders\CallCenterSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Live-safety regressions found reviewing the seller Call Center push. */
class CallCenterLiveSafetyTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_fake_payment_numbers_and_submit_is_refused_until_configured(): void
    {
        $this->seed(CallCenterSeeder::class);

        $numbers = app(CallConfigService::class)->paymentNumbers();
        $this->assertSame('', $numbers['bKash']);
        $this->assertSame('', $numbers['Nagad']);

        $biz = Business::create(['name' => 'Safety Shop', 'public_id' => 'cc-safe-'.uniqid(), 'status' => 'approved']);
        $this->expectException(DomainException::class);
        app(CallPaymentService::class)->submitPayment($biz->id, 'package', [
            'method' => 'bKash',
            'from_number' => '01712345678',
            'trx_id' => 'ABC123456',
            'package_id' => 1,
        ]);
    }

    public function test_platform_admin_view_as_is_not_locked_out_by_incomplete_setup(): void
    {
        $biz = Business::create(['name' => 'Locked Shop', 'public_id' => 'cc-lock-'.uniqid(), 'status' => 'approved']);
        $admin = User::factory()->platformAdmin()->create();

        $this->actingAs($admin)
            ->withSession([
                ShopContext::SESSION_BUSINESS => $biz->id,
                ShopContext::SESSION_ADMIN => $admin->id,
                ShopContext::SESSION_STARTED => now()->timestamp,
            ])
            ->get('/call-center/dashboard')
            ->assertOk();
    }
}
