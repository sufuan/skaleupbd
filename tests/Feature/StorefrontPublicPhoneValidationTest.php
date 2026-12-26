<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Product;
use App\Models\Storefront;
use App\Services\BusinessProvisioner;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StorefrontPublicPhoneValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_checkout_rejects_invalid_bd_prefix_012(): void
    {
        $biz = Business::create(['name' => 'Checkout Test Shop', 'public_id' => 'CHK-1', 'status' => 'approved']);
        app(BusinessProvisioner::class)->ensureSeeds($biz);
        app(TokenService::class)->manualCredit($biz->id, 10, 'Test credit', null);

        Storefront::create([
            'business_id' => $biz->id,
            'subdomain' => 'chk-phone-test',
            'status' => 'published',
        ]);
        $prod = Product::create([
            'business_id' => $biz->id,
            'name' => 'Test Tee',
            'sku' => 'CHK-TEE-1',
            'price' => 450,
            'cost' => 200,
            'stock_qty' => 10,
            'manage_stock' => true,
            'is_active' => true,
        ]);

        config(['app.url' => 'https://scalenowbd.com']);
        $res = $this->post('https://chk-phone-test.scalenowbd.com/order', [
            'customer_name' => 'Test Buyer',
            'customer_phone' => '01212345678',
            'customer_address' => 'House 12, Road 5, Dhanmondi, Dhaka',
            'district' => 'Dhaka',
            'product_id' => $prod->id,
            'qty' => 1,
        ]);

        $res->assertRedirect();
        $this->assertDatabaseCount('orders', 0);

        $ok = $this->post('https://chk-phone-test.scalenowbd.com/order', [
            'customer_name' => 'Test Buyer',
            'customer_phone' => '01712345678',
            'customer_address' => 'House 12, Road 5, Dhanmondi, Dhaka',
            'district' => 'Dhaka',
            'product_id' => $prod->id,
            'qty' => 1,
        ]);

        $ok->assertRedirect();
        $this->assertStringContainsString('/order-success/', (string) $ok->headers->get('Location'));
        $this->assertDatabaseCount('orders', 1);
    }
}
