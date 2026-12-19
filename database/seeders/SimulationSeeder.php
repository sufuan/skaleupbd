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
            $tokens->ensureWallet($biz->id);
            if ($points > 0 && ! TokenLedger::where('business_id', $biz->id)->exists()) {
                $tokens->manualCredit($biz->id, $points, 'Simulation grant', null);
            }
        };

        foreach (['demo-shop' => 100000, 'other-shop' => 50000] as $publicId => $points) {
            if ($biz = Business::where('public_id', $publicId)->first()) {
                $biz->update(['status' => 'approved', 'approved_at' => now()]);
                $grant($biz, $points);
            }
        }

        // Toolbar case shops. Every connection is a dummy record with
        // no credentials; the Woo one is paused so nothing syncs.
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

            match ($key) {
                'builder' => Storefront::firstOrCreate(['business_id' => $biz->id],
                    ['subdomain' => 'sim-builder', 'status' => 'published', 'published_at' => now()]),
                'domain' => Storefront::firstOrCreate(['business_id' => $biz->id],
                    ['subdomain' => 'sim-domain', 'custom_domain' => 'shop.example.test',
                        'domain_status' => 'pending_dns', 'status' => 'published', 'published_at' => now()]),
                'woo' => IntegrationConnection::firstOrCreate(
                    ['business_id' => $biz->id, 'platform' => 'woo'],
                    ['site_url' => 'https://woo.example.test', 'status' => 'paused',
                        'public_token' => Str::random(32)]),
                'custom_api', 'zero' => ApiKey::firstOrCreate(['business_id' => $biz->id],
                    ['key_hash' => hash('sha256', Str::random(48)), 'label' => 'Simulation (dummy)']),
                default => null, // first_time: nothing set up, on purpose
            };
        }

        // The dev seeders create staff/tenant users with the weak dev
        // password; on a public subdomain every account gets the
        // simulation password instead.
        User::query()->get()->each(fn ($u) => $u->forceFill(['password' => $password])->save());
    }
}
