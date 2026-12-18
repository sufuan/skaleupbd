<?php

namespace Tests\Feature;

use App\Jobs\Integrations\EnsureWooShippingZoneJob;
use App\Jobs\Integrations\ImportWooProductsJob;
use App\Jobs\Integrations\RegisterWooWebhooksJob;
use App\Jobs\Integrations\WooReconciliationJob;
use App\Models\IntegrationConnection;
use App\Services\Integrations\IntegrationHost;
use App\Services\Integrations\WooCommerceClient;
use App\Services\Integrations\WooCommerceConnectService;
use App\Services\Integrations\WooCommerceOrderImporter;
use App\Services\Integrations\WooCommerceStockPushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WooConnectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('businesses')->insert([
            [
                'id'         => 1,
                'name'       => 'Shop One',
                'public_id'  => 'biz_public_1',
                'status'     => 'approved',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
    }

    private function makeConnection(array $overrides = []): IntegrationConnection
    {
        $conn = IntegrationConnection::create(array_merge([
            'business_id'          => 1,
            'platform'             => 'woo',
            'site_url'             => 'https://testshop.example',
            'status'               => 'pending',
            'credentials_enc'      => ['ck' => 'ck_test_valid', 'cs' => 'cs_test_valid'],
            'webhook_secret_enc'   => 'whsec_test1234',
            'webhook_secret_last4' => '1234',
            'public_token'         => 'tok_' . str_repeat('z', 44),
            'failure_count'        => 0,
            'last_error'           => null,
        ], $overrides));

        if (array_key_exists('woo_webhook_ids', $overrides)) {
            DB::table('integration_connections')
                ->where('id', $conn->id)
                ->update(['woo_webhook_ids' => $overrides['woo_webhook_ids']]);
            $conn = $conn->fresh();
        }

        return $conn;
    }

    public function test_connection_test_uses_lightweight_orders_totals_endpoint_and_never_calls_system_status(): void
    {
        Http::fake([
            'https://testshop.example/wp-json/wc/v3/reports/orders/totals' => Http::response([
                ['slug' => 'pending', 'name' => 'Pending payment', 'total' => 5],
                ['slug' => 'call-confirmed', 'name' => 'Call Confirmed', 'total' => 12],
                ['slug' => 'shipping', 'name' => 'Shipping', 'total' => 8],
            ], 200),
            'https://testshop.example/wp-json/wc/v3/system_status*' => Http::response('508 Resource Limit Is Reached', 508),
        ]);

        $result = app(WooCommerceClient::class)->testConnection(
            'https://testshop.example/',
            'ck_test_valid',
            'cs_test_valid'
        );

        $this->assertCount(3, $result);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) {
            return $request->method() === 'GET'
                && $request->url() === 'https://testshop.example/wp-json/wc/v3/reports/orders/totals'
                && $request->hasHeader('Authorization')
                && $request->hasHeader('Accept', 'application/json')
                && str_starts_with((string) ($request->header('User-Agent')[0] ?? ''), 'ScalenowBd/1.0');
        });
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'system_status'));
    }

    public function test_connection_test_never_fakes_success_on_bad_credentials_or_html_wall(): void
    {
        Http::fakeSequence()
            ->push(['code' => 'woocommerce_rest_cannot_view', 'message' => 'Sorry, you cannot list resources.'], 401)
            ->push('<html><body>Site under maintenance</body></html>', 200, ['Content-Type' => 'text/html']);

        $client = app(WooCommerceClient::class);

        try {
            $client->testConnection('https://testshop.example', 'ck_wrong', 'cs_wrong');
            $this->fail('Expected 401 credentials failure to throw.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('HTTP 401', $e->getMessage());
        }

        try {
            $client->testConnection('https://testshop.example', 'ck_test', 'cs_test');
            $this->fail('Expected HTTP 200 HTML maintenance wall to throw instead of faking success.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('non-JSON', $e->getMessage());
        }
    }

    public function test_shipping_zone_job_is_dispatched_after_connect_marks_active_not_during_save_and_queue(): void
    {
        Queue::fake();

        $service = app(WooCommerceConnectService::class);
        $conn = $service->saveAndQueue(1, 'https://testshop.example', 'ck_test_valid', 'cs_test_valid');

        Queue::assertPushed(RegisterWooWebhooksJob::class);
        Queue::assertNotPushed(EnsureWooShippingZoneJob::class);

        $webhookSeq = 50;
        Http::fake([
            'https://testshop.example/wp-json/wc/v3/reports/orders/totals' => Http::response([
                ['slug' => 'pending', 'name' => 'Pending payment', 'total' => 1],
            ], 200),
            'https://testshop.example/wp-json/wc/v3/webhooks' => function () use (&$webhookSeq) {
                $webhookSeq++;

                return Http::response(['id' => $webhookSeq, 'status' => 'active'], 201);
            },
        ]);

        $service->connectAndRegister($conn);

        $this->assertSame('active', $conn->fresh()->status);
        Queue::assertPushed(EnsureWooShippingZoneJob::class, fn ($job) => $job->connectionId === $conn->id);
        Queue::assertPushed(ImportWooProductsJob::class, fn ($job) => $job->connectionId === $conn->id);
    }

    public function test_http_508_and_job_failed_handler_write_plain_human_messages_never_raw_errors(): void
    {
        Queue::fake();
        Http::fake([
            'https://testshop.example/wp-json/wc/v3/reports/orders/totals' => Http::response(
                '<html><head><title>508 Resource Limit Is Reached</title></head><body><h1>Resource Limit Is Reached</h1></body></html>',
                508
            ),
        ]);

        $conn = $this->makeConnection();
        $checks = app(WooCommerceConnectService::class)->connectAndRegister($conn);

        $this->assertFalse($checks['credentials']['ok']);
        Http::assertSentCount(1); // No retry storm and no webhook registration calls after test fails.

        $conn->refresh();
        $this->assertSame('failed', $conn->status);
        $this->assertSame(1, $conn->failure_count);
        $this->assertSame(
            'Your website hosting hit its temporary traffic limit while we tested the connection. Wait a minute and try again.',
            $conn->last_error
        );
        $this->assertStringNotContainsString('508', (string) $conn->last_error);
        $this->assertStringNotContainsString('<html>', (string) $conn->last_error);

        // RegisterWooWebhooksJob::failed() must also convert raw exceptions to human words.
        (new RegisterWooWebhooksJob($conn->id))->failed(
            new \RuntimeException('Connection test failed: HTTP 508 - <html>Resource Limit Is Reached</html>')
        );

        $conn->refresh();
        $this->assertSame(
            'Your website hosting hit its temporary traffic limit while we tested the connection. Wait a minute and try again.',
            $conn->last_error
        );

        (new RegisterWooWebhooksJob($conn->id))->failed(
            new \RuntimeException('SQLSTATE[HY000] unexpected internal worker detail')
        );

        $conn->refresh();
        $this->assertSame(
            'Your website could not finish the connection check right now. Wait a minute and try again.',
            $conn->last_error
        );
    }

    public function test_transient_508_during_reconciliation_webhook_list_does_not_flip_active_store_to_failed(): void
    {
        Http::fake([
            'https://testshop.example/wp-json/wc/v3/webhooks*' => Http::response('Resource Limit Is Reached', 508),
            'https://testshop.example/wp-json/wc/v3/orders*' => Http::response([], 200),
        ]);

        $conn = $this->makeConnection([
            'status'          => 'active',
            'woo_webhook_ids' => json_encode([21, 22, 23, 24]),
        ]);

        (new WooReconciliationJob($conn->id))->handle(
            app(IntegrationHost::class),
            app(WooCommerceClient::class),
            app(WooCommerceConnectService::class),
            app(WooCommerceOrderImporter::class),
            app(WooCommerceStockPushService::class),
        );

        $conn->refresh();
        $this->assertSame('active', $conn->status);
        $this->assertNull($conn->last_error);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST' && str_contains($r->url(), '/webhooks'));
    }

    public function test_recovery_preserves_existing_working_webhooks_even_with_high_failure_count(): void
    {
        Queue::fake([ImportWooProductsJob::class, EnsureWooShippingZoneJob::class]);

        Http::fake([
            'https://testshop.example/wp-json/wc/v3/reports/orders/totals' => Http::response([
                ['slug' => 'pending', 'name' => 'Pending payment', 'total' => 2],
            ], 200),
            'https://testshop.example/wp-json/wc/v3/webhooks*' => Http::response([
                ['id' => 21, 'topic' => 'order.created', 'status' => 'active'],
                ['id' => 22, 'topic' => 'order.updated', 'status' => 'active'],
                ['id' => 23, 'topic' => 'product.created', 'status' => 'active'],
                ['id' => 24, 'topic' => 'product.updated', 'status' => 'active'],
            ], 200),
            'https://testshop.example/wp-json/wc/v3/orders*' => Http::response([], 200),
        ]);

        // High failure_count (e.g. 7 from earlier status pushes + 508s) and existing working webhooks.
        $conn = $this->makeConnection([
            'status'          => 'failed',
            'failure_count'   => 7,
            'last_error'      => 'Could not connect: Connection test failed: HTTP 508 - Resource Limit Is Reached',
            'woo_webhook_ids' => json_encode([21, 22, 23, 24]),
        ]);

        Artisan::call('integrations:reconcile-woo');

        $conn->refresh();
        $this->assertSame('active', $conn->status);
        $this->assertSame(0, $conn->failure_count);
        $this->assertNull($conn->last_error);
        $this->assertNotNull($conn->last_success_at);
        $this->assertSame([21, 22, 23, 24], json_decode((string) $conn->woo_webhook_ids, true));

        // Must NOT delete, re-create, or kick off product import when stored webhooks still exist.
        Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), '/webhooks'));
        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST' && str_contains($r->url(), '/webhooks'));
        Queue::assertNotPushed(ImportWooProductsJob::class);
        Queue::assertNotPushed(EnsureWooShippingZoneJob::class);
    }

    public function test_recovery_reregisters_webhooks_only_when_they_are_truly_gone(): void
    {
        Queue::fake([ImportWooProductsJob::class, EnsureWooShippingZoneJob::class]);

        $webhookSeq = 100;
        Http::fake([
            'https://testshop.example/wp-json/wc/v3/reports/orders/totals' => Http::response([
                ['slug' => 'pending', 'name' => 'Pending payment', 'total' => 2],
            ], 200),
            'https://testshop.example/wp-json/wc/v3/webhooks?per_page=100&page=1' => Http::response([
                ['id' => 21, 'topic' => 'order.created', 'status' => 'active'],
                // 22, 23, 24 were deleted on the store
            ], 200),
            'https://testshop.example/wp-json/wc/v3/webhooks/*' => Http::response(['id' => 21], 200),
            'https://testshop.example/wp-json/wc/v3/webhooks' => function () use (&$webhookSeq) {
                $webhookSeq++;

                return Http::response(['id' => $webhookSeq, 'status' => 'active'], 201);
            },
            'https://testshop.example/wp-json/wc/v3/orders*' => Http::response([], 200),
        ]);

        $conn = $this->makeConnection([
            'status'          => 'failed',
            'failure_count'   => 5,
            'last_error'      => 'Could not connect: Connection test failed: HTTP 508 - Resource Limit Is Reached',
            'woo_webhook_ids' => json_encode([21, 22, 23, 24]),
        ]);

        Artisan::call('integrations:reconcile-woo');

        $conn->refresh();
        $this->assertSame('active', $conn->status);
        $this->assertSame(0, $conn->failure_count);
        $this->assertNull($conn->last_error);
        $this->assertSame([101, 102, 103, 104], json_decode((string) $conn->woo_webhook_ids, true));
        Queue::assertPushed(ImportWooProductsJob::class);
        Queue::assertPushed(EnsureWooShippingZoneJob::class);
    }

    public function test_reconciliation_skips_failed_connections_with_bad_credentials(): void
    {
        Http::fake();

        $conn = $this->makeConnection([
            'status'        => 'failed',
            'failure_count' => 1,
            'last_error'    => 'Your WooCommerce key or secret is wrong. Check the credentials in WooCommerce > Settings > Advanced > REST API.',
        ]);

        Artisan::call('integrations:reconcile-woo');

        Http::assertNothingSent();
        $this->assertSame('failed', $conn->fresh()->status);
    }
}
