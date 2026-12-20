<?php

namespace Database\Seeders;

use App\Models\ApiKey;
use App\Models\Business;
use App\Models\CourierMethod;
use App\Models\IntegrationConnection;
use App\Models\Storefront;
use App\Models\TokenLedger;
use App\Models\User;
use App\Services\TokenService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Simulation database seed (simulation.scalenowbd.com ONLY).
 *
 * Refuses to run unless SIMULATION_MODE=true, and refuses a weak or
 * missing SIM_TEST_PASSWORD (set only in the simulation .env, never
 * committed, never printed). All data is dummy: it reuses the dev
 * demo seeders EXCEPT PlatformSeeder (which prefills real Meta ids),
 * then scrubs courier credentials to empty and adds the toolbar's
 * case shops. No real seller, customer, courier, Meta or PBX data.
 *
 *   php artisan db:seed --class=SimulationSeeder
 */
class SimulationSeeder extends Seeder
{
    public function run(): void
    {
        if (! config('simulation.enabled')) {
            throw new RuntimeException('SimulationSeeder refused: SIMULATION_MODE is not true.');
        }
        $password = (string) env('SIM_TEST_PASSWORD', '');
        if (strlen($password) < 12 || $password === 'password') {
            throw new RuntimeException('SimulationSeeder refused: set a strong SIM_TEST_PASSWORD (12+ chars) in the simulation .env first.');
        }

        User::updateOrCreate(
            ['email' => 'admin@skaleup.test'],
            ['name' => 'Demo Seller', 'password' => $password, 'email_verified_at' => now()],
        );

        // Dev demo data (dummy orders/products/customers/finance/HR/
        // marketing/messages). PlatformSeeder is deliberately NOT
        // called: it prefills real Meta app/page ids.
        foreach ([SettingsSeeder::class, OrdersSeeder::class, DeliverySeeder::class,
            InventorySeeder::class, MessagesSeeder::class, FinanceSeeder::class,
            HrmSeeder::class, MarketingSeeder::class, CallCenterSeeder::class] as $seeder) {
            $this->call($seeder);
        }

        // No courier credentials at all in simulation, not even the
        // dev seeders' fake "demo" keys: a booking click must fail
        // locally as "not connected", never call a real courier API.
        CourierMethod::query()->get()->each(fn ($m) => $m->forceFill(['credentials' => []])->save());

        User::updateOrCreate(
            ['email' => 'platform@skaleup.test'],
            ['name' => 'Simulation Admin', 'password' => $password, 'email_verified_at' => now(),
                'business_id' => null, 'is_platform_admin' => true, 'role' => 'admin'],
        );

        $tokens = app(TokenService::class);
        $grant = function (Business $biz, int $points) use ($tokens) {
            $wallet = $tokens->ensureWallet($biz->id);
            if ($points > 0 && ! TokenLedger::where('business_id', $biz->id)->exists()) {
                $tokens->manualCredit($biz->id, $points, 'Simulation grant', null);
                $wallet->refresh();
            }
            // Simulation only: these dummy shops represent sellers who
            // already paid (zero = paid, then spent to zero), so Rule 2
            // address locks do not block the cases being tested. This
            // never touches hasPaid()/manualCredit() themselves, and it
            // runs OUTSIDE the ledger guard so existing sim data repairs.
            if ($wallet->first_purchase_at === null) {
                $wallet->update(['first_purchase_at' => now()]);
            }
        };

        foreach (['demo-shop' => 100000, 'other-shop' => 50000] as $publicId => $points) {
            if ($biz = Business::where('public_id', $publicId)->first()) {
                $biz->update(['status' => 'approved', 'approved_at' => now()]);
                $grant($biz, $points);
            }
        }

        // Toolbar case shops. Every connection is a dummy record with
        // no credentials, so nothing can sync to a real store.
        $cases = [
            'first_time' => ['sim-first@skaleup.test', 'Sim First-time Shop', 5000],
            'builder' => ['sim-builder@skaleup.test', 'Sim Builder Shop', 5000],
            'woo' => ['sim-woo@skaleup.test', 'Sim Woo Shop', 5000],
            'custom_api' => ['sim-api@skaleup.test', 'Sim Custom API Shop', 5000],
            'domain' => ['sim-domain@skaleup.test', 'Sim Domain Shop', 5000],
            'zero' => ['sim-zero@skaleup.test', 'Sim Zero Points Shop', 0],
        ];
        foreach ($cases as $key => [$email, $name, $points]) {
            $biz = Business::firstOrCreate(
                ['public_id' => 'sim-'.$key],
                ['name' => $name, 'status' => 'approved', 'approved_at' => now(),
                    'owner_name' => 'Simulation Tester', 'phone' => '01000000000', 'address' => 'Dhaka (simulation)'],
            );
            User::updateOrCreate(['email' => $email],
                ['name' => $name.' Owner', 'password' => $password, 'email_verified_at' => now(),
                    'business_id' => $biz->id, 'is_owner' => true]);
            $grant($biz, $points);

            $this->repairCase($key, $biz);
        }

        // The dev seeders create staff/tenant users with the weak dev
        // password; on a public subdomain every account gets the
        // simulation password instead.
        User::query()->get()->each(fn ($u) => $u->forceFill(['password' => $password])->save());
    }

    /** Idempotent case repair (also fixes simulation data seeded earlier). */
    public function repairCase(string $key, Business $biz): void
    {
        $svc = app(\App\Services\StorefrontService::class);
        if ($key === 'builder' || $key === 'domain') {
            $sf = Storefront::firstOrCreate(['business_id' => $biz->id],
                $key === 'builder'
                    ? ['subdomain' => 'sim-builder', 'status' => 'published', 'published_at' => now()]
                    : ['subdomain' => 'sim-domain', 'custom_domain' => 'shop.example.test',
                        'domain_status' => 'pending_dns', 'status' => 'published', 'published_at' => now()]);
            $sf = $svc->ensureFor($biz->id); // branding + root page invariant
            $root = $sf->rootPage();
            if ($root && empty($root->published_blocks)) {
                $root->update(['published_blocks' => $root->draft_blocks, 'status' => 'live', 'published_at' => now()]);
            }
            if ($key === 'builder' && ! \App\Models\Product::where('business_id', $biz->id)->exists()) {
                foreach ([['Sim Cotton Kurti', 990, 18], ['Sim Georgette Saree', 2150, 12], ['Sim Cotton Orna', 590, 0]] as [$name, $price, $stock]) {
                    \App\Models\Product::create(['business_id' => $biz->id, 'name' => $name,
                        'sku' => 'SIM-'.Str::upper(Str::random(6)), 'price' => $price, 'stock_qty' => $stock,
                        'is_active' => true, 'manage_stock' => true]);
                }
            }
        } elseif ($key === 'woo') {
            $conn = IntegrationConnection::firstOrCreate(
                ['business_id' => $biz->id, 'platform' => 'woo'],
                ['site_url' => 'https://woo.example.test', 'status' => 'active', 'public_token' => Str::random(32)]);
            // Stored 'paused' from the old seed read as paused forever.
            $conn->update(['status' => 'active', 'site_url' => $conn->site_url ?: 'https://woo.example.test']);
        } elseif ($key === 'custom_api' || $key === 'zero') {
            $apiKey = ApiKey::firstOrCreate(['business_id' => $biz->id],
                ['key_hash' => hash('sha256', Str::random(48)), 'label' => 'Storefront Connect Website']);
            if ($apiKey->label === 'Simulation (dummy)') {
                $apiKey->update(['label' => 'Storefront Connect Website']);
            }
        }
        // first_time: nothing set up, on purpose
    }
}
