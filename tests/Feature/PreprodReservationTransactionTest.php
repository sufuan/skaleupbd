<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\DeletionLog;
use App\Models\Order;
use App\Models\Product;
use App\Models\Storefront;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * PREPROD-P0-01 regression tests: every write path that reserves stock
 * (addItem, updateItem, destroyItem, callUpdate, restoreDeletion) must
 * execute shortage checks and ensureReserved() inside a DB transaction
 * so reserved_qty can never exceed stock_qty.
 */
class PreprodReservationTransactionTest extends TestCase
{
    use RefreshDatabase;

    private function seedShopWithProduct(int $stock = 2): array
    {
        $biz = Business::create([
            'name' => 'ResLock Shop',
            'public_id' => 'RL'.str()->upper(str()->random(6)),
            'status' => 'approved',
        ]);
        BusinessWallet::create([
            'business_id' => $biz->id,
            'balance' => 100,
            'first_purchase_at' => now(),
        ]);
        Storefront::create([
            'business_id' => $biz->id,
            'subdomain' => 'reslock-'.strtolower(str()->random(6)),
            'status' => 'published',
        ]);
        $seller = User::factory()->create([
            'business_id' => $biz->id,
            'role' => 'admin',
            'is_owner' => true,
            'is_platform_admin' => false,
        ]);
        $product = Product::create([
            'business_id' => $biz->id,
            'name' => 'Limited Jacket',
            'sku' => 'LIM-'.str()->upper(str()->random(4)),
            'price' => 500,
            'cost' => 250,
            'stock_qty' => $stock,
            'reserved_qty' => 0,
            'manage_stock' => true,
            'is_active' => true,
        ]);
        $other = Product::create([
            'business_id' => $biz->id,
            'name' => 'Plentiful Cap',
            'sku' => 'CAP-'.str()->upper(str()->random(4)),
            'price' => 200,
            'cost' => 100,
            'stock_qty' => 20,
            'reserved_qty' => 0,
            'manage_stock' => true,
            'is_active' => true,
        ]);

        return [$biz, $seller, $product, $other];
    }

    public function test_call_update_blocks_over_reservation_and_keeps_original_reservation(): void
    {
        [$biz, $seller, $limited] = $this->seedShopWithProduct(1);
        $svc = app(OrderService::class);

        $order = $svc->create($biz->id, [
            'customer_name' => 'Buyer 1',
            'customer_phone' => '01711111111',
            'customer_address' => 'Dhaka',
            'status' => 'Processing',
            'items' => [['product_id' => $limited->id, 'qty' => 1]],
        ], $seller);

        $this->assertSame(1, (int) $limited->fresh()->reserved_qty);
        $line = $order->items()->firstOrFail();

        // Attempt to raise qty from 1 -> 3 via Call Panel edit when stock is only 1
        $this->actingAs($seller)
            ->post("/orders/{$order->id}", [
                'items' => [['id' => $line->id, 'product_id' => $limited->id, 'qty' => 3]],
            ])
            ->assertSessionHasErrors('items');

        $limited->refresh();
        $this->assertSame(1, (int) $limited->reserved_qty, 'reserved_qty must never exceed stock_qty');
        $this->assertLessThanOrEqual((int) $limited->stock_qty, (int) $limited->reserved_qty);
        $this->assertSame(1, (int) $line->fresh()->qty, 'Failed callUpdate must roll back item qty');
    }

    public function test_restore_deleted_processing_order_blocks_when_stock_was_consumed(): void
    {
        [$biz, $seller, $limited] = $this->seedShopWithProduct(1);
        $svc = app(OrderService::class);

        $order1 = $svc->create($biz->id, [
            'customer_name' => 'Buyer 1',
            'customer_phone' => '01711111111',
            'customer_address' => 'Dhaka',
            'status' => 'Processing',
            'items' => [['product_id' => $limited->id, 'qty' => 1]],
        ], $seller);
        $this->assertSame(1, (int) $limited->fresh()->reserved_qty);

        // Delete order 1 -> releases reservation back to 0
        $this->actingAs($seller)->delete("/orders/{$order1->id}")->assertRedirect();
        $this->assertSame(0, (int) $limited->fresh()->reserved_qty);
        $log = DeletionLog::where('business_id', $biz->id)->latest('id')->firstOrFail();

        // Order 2 legitimately takes the last unit
        $svc->create($biz->id, [
            'customer_name' => 'Buyer 2',
            'customer_phone' => '01722222222',
            'customer_address' => 'Dhaka',
            'status' => 'Processing',
            'items' => [['product_id' => $limited->id, 'qty' => 1]],
        ], $seller);
        $this->assertSame(1, (int) $limited->fresh()->reserved_qty);

        // Restoring deleted Processing order 1 must fail safely instead of driving reserved_qty = 2
        $this->actingAs($seller)
            ->post("/settings/deletion-logs/{$log->id}/restore")
            ->assertSessionHas('error');

        $limited->refresh();
        $this->assertSame(1, (int) $limited->reserved_qty, 'Restore must never over-reserve beyond stock_qty');
        $this->assertNull($log->fresh()->restored_at, 'Blocked restore must roll back restored_at');
    }

    public function test_add_item_and_update_item_check_shortages_inside_transaction(): void
    {
        [$biz, $seller, $limited, $other] = $this->seedShopWithProduct(1);
        $svc = app(OrderService::class);

        $order = $svc->create($biz->id, [
            'customer_name' => 'Buyer 1',
            'customer_phone' => '01711111111',
            'customer_address' => 'Dhaka',
            'status' => 'Processing',
            'items' => [['product_id' => $other->id, 'qty' => 1]],
        ], $seller);

        // Spy on OrderService to assert DB::transactionLevel() > baseTx on every reservation call
        $seenTxLevels = [];
        $this->app->instance(OrderService::class, new class($seenTxLevels) extends OrderService {
            public array $levels;

            public function __construct(array &$levels)
            {
                parent::__construct(
                    app(\App\Services\SettingsService::class),
                    app(\App\Services\SuccessRateService::class),
                    app(\App\Services\TokenService::class),
                    app(\App\Services\StockService::class),
                );
                $this->levels = &$levels;
            }

            public function shortagesForAdditionalItems(Order $order, array $extraItems): array
            {
                $this->levels[] = ['method' => 'shortagesForAdditionalItems', 'tx' => DB::transactionLevel()];

                return parent::shortagesForAdditionalItems($order, $extraItems);
            }

            public function ensureReserved(Order $order, ?User $actor, string $note): void
            {
                $this->levels[] = ['method' => 'ensureReserved', 'tx' => DB::transactionLevel()];
                parent::ensureReserved($order, $actor, $note);
            }
        });

        // 1) addItem must call shortage check & ensureReserved INSIDE a DB transaction (tx > 1 under RefreshDatabase)
        $baseTx = DB::transactionLevel();
        $this->actingAs($seller)
            ->post("/orders/{$order->id}/items", [
                'product_id' => $limited->id,
                'qty' => 1,
            ])
            ->assertSessionHas('success');

        $addedLine = $order->items()->where('product_id', $limited->id)->firstOrFail();

        // 2) updateItem trying to raise qty 1 -> 2 must check shortage inside a transaction & reject
        $this->actingAs($seller)
            ->patch("/orders/{$order->id}/items/{$addedLine->id}", [
                'qty' => 2,
                'price' => 500,
            ])
            ->assertSessionHasErrors('items');

        $this->assertSame(1, (int) $limited->fresh()->reserved_qty);

        // 3) destroyItem must call ensureReserved inside a nested transaction
        $this->actingAs($seller)
            ->delete("/orders/{$order->id}/items/{$addedLine->id}")
            ->assertSessionHas('success');

        $this->assertSame(0, (int) $limited->fresh()->reserved_qty);

        $this->assertNotEmpty($seenTxLevels);
        foreach ($seenTxLevels as $entry) {
            $this->assertGreaterThan(
                $baseTx,
                $entry['tx'],
                "{$entry['method']} must run inside a dedicated DB::transaction() so lockForUpdate() activates"
            );
        }
    }
}
