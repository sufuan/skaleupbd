<?php

namespace Tests\Feature;

use App\Models\FinanceCategory;
use App\Models\User;
use App\Services\FinanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FinancePlatformAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_platform_admin_without_shop_can_open_finance(): void
    {
        $admin = User::factory()->create(['is_platform_admin' => true, 'business_id' => null]);

        $this->actingAs($admin)->get('/finance')->assertOk();
        // Admin works in his OWN shop (2026-12-20), so its defaults exist.
        $own = \App\Models\Business::where('public_id', \App\Support\ShopContext::ADMIN_SHOP)->value('id');
        $this->assertSame(FinanceCategory::count(), FinanceCategory::where('business_id', $own)->count());
    }

    public function test_ensure_categories_ignores_missing_business(): void
    {
        app(FinanceService::class)->ensureCategories(999999);
        app(FinanceService::class)->ensureCategories(0);
        $this->assertSame(0, FinanceCategory::count());
    }

    public function test_seller_categories_still_seed(): void
    {
        DB::table('businesses')->insert([
            'id' => 1, 'name' => 'Shop One', 'public_id' => 'biz_public_1',
            'status' => 'approved', 'created_at' => now(), 'updated_at' => now(),
        ]);
        app(FinanceService::class)->ensureCategories(1);
        $this->assertSame(10, FinanceCategory::where('business_id', 1)->count());
    }
}
