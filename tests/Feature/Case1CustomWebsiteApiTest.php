<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\IntegrationConnection;
use App\Models\IntegrationEvent;
use App\Models\Order;
use App\Models\PausedExternalOrder;
use App\Models\Product;
use App\Models\TokenLedger;
use App\Models\User;
use App\Services\Integrations\OutboundWebhookService;
use App\Services\Integrations\SafeHttp;
use App\Services\Integrations\WebhookSigner;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Case 1 - a seller's own custom Laravel / other-code website,
 * end to end through the real API (owner round 2026-12-20):
 * key auth, exactly 1 point per unique order, duplicates free,
 * catalog price wins over a tampered caller price, stock reserved
 * on approve, status lookup, the signed status webhook, and the
 * zero-points promise - the order is paused, never lost, and
 * enters spending its 1 point the moment the shop tops up.
 */
class Case1CustomWebsiteApiTest extends TestCase
{
    use RefreshDatabase;

    private Business $biz;

    private User $seller;

    private string $rawKey = 'sk_case1_test_key_0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->biz = Business::create(['name' => 'Case One Shop', 'public_id' => 'case1-public', 'status' => 'approved']);
        BusinessWallet::create(['business_id' => $this->biz->id, 'balance' => 10, 'status' => 'active', 'first_purchase_at' => now()]);
        $this->seller = User::factory()->create(['business_id' => $this->biz->id, 'is_owner' => true]);
        ApiKey::create([
            'business_id' => $this->biz->id, 'key_hash' => hash('sha256', $this->rawKey),
            'last4' => substr($this->rawKey, -4), 'label' => 'Storefront Connect Website',
            'scopes' => ['orders.read', 'orders.write', 'products.read', 'products.write', 'stock.read'],
        ]);
    }

    private function headers(array $extra = []): array
    {
        return $extra + ['x-api-key' => $this->rawKey, 'businessId' => 'case1-public'];
    }

    private function balance(): int
    {
        return (int) BusinessWallet::where('business_id', $this->biz->id)->value('balance');
    }

    private function setBalance(int $n): void
    {
        BusinessWallet::where('business_id', $this->biz->id)->update(['balance' => $n]);
    }

    private function product(float $price = 500, int $stock = 10): Product
    {
        return Product::create([
            'business_id' => $this->biz->id, 'name' => 'Panjabi', 'sku' => 'PJ-'.uniqid(),
            'price' => $price, 'cost' => 300, 'stock_qty' => $stock, 'is_active' => true,
        ]);
    }

    private function payload(array $over = []): array
    {
        return $over + [
            'customerName' => 'Rahim Uddin', 'customerNumber' => '01712345678',
            'customerAddress' => 'House 1, Mirpur, Dhaka', 'district' => 'Dhaka',
            'externalRef' => 'SHOP-1001', 'deliveryCharge' => 60,
            'products' => [['name' => 'Website item', 'quantity' => 1, 'price' => 500]],
        ];
    }

    public function test_full_cycle_one_point_duplicate_free_wrong_key_refused(): void
    {
        // Wrong key / wrong business: nothing enters, no point moves.
        $this->withHeaders(['x-api-key' => 'sk_wrong', 'businessId' => 'case1-public'])
            ->postJson('/api/external/v1/orders', $this->payload())->assertStatus(401);
        $this->withHeaders(['x-api-key' => $this->rawKey, 'businessId' => 'someone-else'])
            ->postJson('/api/external/v1/orders', $this->payload())->assertStatus(404);
        $this->assertSame(0, Order::count());
        $this->assertSame(10, $this->balance());

        $res = $this->withHeaders($this->headers())->postJson('/api/external/v1/orders', $this->payload())
            ->assertCreated()->assertJsonPath('data.paused', false)
            ->assertJsonPath('data.externalRef', 'SHOP-1001')->json();
        $this->assertSame(9, $this->balance(), 'exactly 1 point');
        $this->assertSame(1, TokenLedger::where('business_id', $this->biz->id)->where('kind', 'deduct')->count());
        $order = Order::findOrFail($res['data']['orderId']);
        $this->assertSame('Pending', $order->status);
        $this->assertSame(560.0, (float) $order->grand_total);

        // Same externalRef again, and same idempotency key: the
        // original order, never a second order or point.
        $this->withHeaders($this->headers())->postJson('/api/external/v1/orders', $this->payload())
            ->assertOk()->assertJsonPath('data.orderId', $order->id);
        $this->withHeaders($this->headers(['x-idempotency-key' => 'idem-1']))
            ->postJson('/api/external/v1/orders', $this->payload(['externalRef' => 'SHOP-1002']))->assertCreated();
        $this->withHeaders($this->headers(['x-idempotency-key' => 'idem-1']))
            ->postJson('/api/external/v1/orders', $this->payload(['externalRef' => 'SHOP-9999']))->assertOk();
        $this->assertSame(2, Order::count());
        $this->assertSame(8, $this->balance(), 'two unique orders, two points, duplicates free');

        // Status lookup with the same key.
        $this->withHeaders($this->headers())->getJson('/api/external/v1/orders/SHOP-1001')
            ->assertOk()->assertJsonPath('data.status', 'Pending')
            ->assertJsonPath('data.invoice', $order->invoice_no);
    }

    public function test_linked_product_books_at_catalog_price_and_stock_reserves_on_approve(): void
    {
        $p = $this->product(price: 500, stock: 10);

        // The website sends a tampered 1 taka price for a linked
        // product, plus a free-text line at its own price.
        $res = $this->withHeaders($this->headers())->postJson('/api/external/v1/orders', $this->payload([
            'products' => [
                ['productId' => $p->id, 'quantity' => 2, 'price' => 1],
                ['name' => 'Gift wrap', 'quantity' => 1, 'price' => 50],
            ],
        ]))->assertCreated()->json();
        $order = Order::with('items')->findOrFail($res['data']['orderId']);
        $linked = $order->items->firstWhere('product_id', $p->id);
        $this->assertSame(500.0, (float) $linked->price, 'catalog price wins, tamper ignored');
        $this->assertSame('Panjabi', $linked->name);
        $this->assertSame(1110.0, (float) $order->grand_total, '2x500 + 50 free-text + 60 delivery');
        $this->assertSame(0, (int) $p->fresh()->reserved_qty, 'nothing reserved while Pending');

        app(OrderService::class)->approve($order, $this->seller);
        $this->assertSame('Processing', $order->fresh()->status);
        $this->assertSame(2, (int) $p->fresh()->reserved_qty, 'approval reserves the linked units');
        $this->assertSame(9, $this->balance(), 'approval spends no second point');
    }

    public function test_zero_points_pauses_never_loses_and_top_up_releases_with_one_point(): void
    {
        $p = $this->product();
        $this->setBalance(0);

        // Two orders arrive at zero points: both accepted and paused.
        foreach (['SHOP-A', 'SHOP-B'] as $ref) {
            $this->withHeaders($this->headers())->postJson('/api/external/v1/orders', $this->payload([
                'externalRef' => $ref,
                'products' => [['productId' => $p->id, 'quantity' => 1, 'price' => 1]],
            ]))->assertStatus(202)->assertJsonPath('data.paused', true)
                ->assertJsonPath('data.externalRef', $ref);
        }
        // A retry while paused is the same waiting order.
        $this->withHeaders($this->headers())->postJson('/api/external/v1/orders', $this->payload(['externalRef' => 'SHOP-A']))
            ->assertStatus(202);
        $this->assertSame(2, PausedExternalOrder::where('status', 'waiting')->count());
        $this->assertSame(0, Order::count(), 'no order, no point, no stock moved yet');
        $this->assertSame(0, (int) $p->fresh()->reserved_qty);

        // Reads stop at zero, plainly.
        $this->withHeaders($this->headers())->getJson('/api/external/v1/orders/SHOP-A')->assertStatus(503);

        // Top up with ONE point: exactly the oldest order enters,
        // at the catalog price it was sent with; the rest keep waiting.
        $this->setBalance(1);
        $this->withHeaders($this->headers())->getJson('/api/external/v1/orders/SHOP-A')
            ->assertOk()->assertJsonPath('data.status', 'Pending');
        $this->assertSame(1, Order::count());
        $this->assertSame(0, $this->balance(), 'the released order spent its 1 point');
        $this->assertSame(560.0, (float) Order::first()->grand_total, 'catalog price snapshot, not the tampered 1 taka');
        $this->assertSame(1, PausedExternalOrder::where('status', 'waiting')->count());

        // Top up again: the scheduler sweep releases the rest.
        $this->setBalance(5);
        $this->artisan('integrations:release-paused-external-orders')->assertSuccessful();
        $this->assertSame(2, Order::count());
        $this->assertSame(4, $this->balance());
        $this->assertSame(0, PausedExternalOrder::where('status', 'waiting')->count());

        // And a late retry of a released order is a duplicate, free.
        $this->withHeaders($this->headers())->postJson('/api/external/v1/orders', $this->payload(['externalRef' => 'SHOP-B']))
            ->assertOk();
        $this->assertSame(2, Order::count());
        $this->assertSame(4, $this->balance());
    }

    public function test_status_change_fires_the_signed_webhook_to_the_custom_site(): void
    {
        Http::fake(['*' => Http::response('ok', 200)]);
        $this->app->instance(SafeHttp::class, new SafeHttp(fn (string $h) => ['93.184.216.34']));
        $this->app->forgetInstance(OutboundWebhookService::class);
        $secret = 'whsec_case1secret0123456789';
        IntegrationConnection::create([
            'business_id' => $this->biz->id, 'platform' => 'custom', 'status' => 'active',
            'webhook_url' => 'https://shop.example.com/scalenow/hook',
            'webhook_secret_enc' => $secret, 'webhook_secret_last4' => substr($secret, -4),
        ]);
        $p = $this->product();

        // A custom orderSource and NO externalRef used to fire no
        // webhook at all; now we mint the ref and return it.
        $res = $this->withHeaders($this->headers())->postJson('/api/external/v1/orders', $this->payload([
            'externalRef' => null, 'orderSource' => 'My Laravel Shop',
            'products' => [['productId' => $p->id, 'quantity' => 1, 'price' => 500]],
        ]))->assertCreated()->json();
        $ref = $res['data']['externalRef'];
        $this->assertNotEmpty($ref);
        $order = Order::findOrFail($res['data']['orderId']);

        app(OrderService::class)->approve($order, $this->seller);

        $event = IntegrationEvent::where('direction', 'out')->where('topic', 'order.confirmed')
            ->where('subject_id', $order->id)->first();
        $this->assertNotNull($event, 'approving an external-API order enqueues its status webhook');

        $svc = app(OutboundWebhookService::class);
        $claimed = $svc->claim($event->id);
        $this->assertNotNull($claimed);
        $svc->attempt($claimed);
        $this->assertSame('processed', $event->fresh()->status);
        Http::assertSent(function ($r) use ($ref, $secret) {
            $body = json_decode($r->body(), true);

            return $r->url() === 'https://shop.example.com/scalenow/hook'
                && $r->header('X-Skale-Event')[0] === 'order.confirmed'
                && WebhookSigner::verify($secret, $r->header('X-Skale-Timestamp')[0], $r->header('X-Skale-Signature')[0], $r->body())
                && ($body['data']['externalRef'] ?? null) === $ref
                && ($body['data']['status'] ?? null) === 'Processing'
                && ($body['businessId'] ?? null) === 'case1-public';
        });
    }

    public function test_site_links_products_by_its_own_external_id_or_sku(): void
    {
        $p = $this->product(price: 500, stock: 10);
        $conn = IntegrationConnection::create([
            'business_id' => $this->biz->id, 'platform' => 'custom', 'status' => 'active',
            'webhook_url' => 'https://shop.example.com/hook', 'webhook_secret_enc' => 'whsec_x0123456789',
        ]);
        \Illuminate\Support\Facades\DB::table('external_products')->insert([
            'connection_id' => $conn->id, 'external_id' => 'SITE-77', 'external_variation_id' => '',
            'sku' => $p->sku, 'product_id' => $p->id, 'state' => 'matched',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // The site sends only ITS id, and a wrong price: still linked,
        // still catalog price.
        $res = $this->withHeaders($this->headers())->postJson('/api/external/v1/orders', $this->payload([
            'externalRef' => 'SHOP-EXT',
            'products' => [['externalId' => 'SITE-77', 'name' => 'Panjabi', 'quantity' => 1, 'price' => 1]],
        ]))->assertCreated()->json();
        $item = Order::with('items')->findOrFail($res['data']['orderId'])->items[0];
        $this->assertSame($p->id, (int) $item->product_id);
        $this->assertSame(500.0, (float) $item->price);

        // SKU alone links too; an unknown externalId stays free-text.
        $res = $this->withHeaders($this->headers())->postJson('/api/external/v1/orders', $this->payload([
            'externalRef' => 'SHOP-SKU',
            'products' => [
                ['sku' => $p->sku, 'quantity' => 1, 'price' => 1],
                ['externalId' => 'UNKNOWN-1', 'name' => 'Site only', 'quantity' => 1, 'price' => 250],
            ],
        ]))->assertCreated()->json();
        $items = Order::with('items')->findOrFail($res['data']['orderId'])->items;
        $this->assertNotNull($items->firstWhere('product_id', $p->id), 'SKU linked');
        $free = $items->firstWhere('name', 'Site only');
        $this->assertNull($free->product_id);
        $this->assertSame(250.0, (float) $free->price);
    }

    public function test_connection_key_made_in_storefront_has_the_needed_scopes(): void
    {
        // The real button: Storefront > Connect > create key.
        $this->actingAs($this->seller)->post('/storefront/connect/key')->assertRedirect();
        $key = ApiKey::where('business_id', $this->biz->id)->where('label', 'Storefront Connect Website')->latest('id')->first();
        $this->assertNotNull($key);
        foreach (['orders.read', 'orders.write', 'products.write', 'stock.read'] as $scope) {
            $this->assertTrue($key->grants($scope), $scope);
        }
        $this->assertFalse($key->grants('billing.write'), 'no accidental wildcard');
    }
}
