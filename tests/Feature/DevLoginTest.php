<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DevLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_dev_login_404s_on_production_and_other_hosts(): void
    {
        app()->detectEnvironment(fn () => 'production');

        $this->get('https://scalenowbd.com/dev-login/admin')->assertNotFound();
        $this->get('https://scalenowbd.com/dev-login/seller')->assertNotFound();
        $this->get('https://example.com/dev-login/admin')->assertNotFound();
        $this->assertGuest();
    }

    public function test_dev_login_works_on_simulation_host(): void
    {
        // Phase 6 G1 fail-closed gate: simulation runs APP_ENV=simulation + allowlisted host.
        app()->detectEnvironment(fn () => 'simulation');
        config(['app.url' => 'https://simulation.scalenowbd.com']); // simulation is the main host there

        $this->get('https://simulation.scalenowbd.com/dev-login/admin')->assertRedirect(route('dashboard'));

        $user = User::where('email', 'platform@skaleup.test')->first();
        $this->assertNotNull($user);
        $this->assertTrue((bool) $user->is_platform_admin);
        $this->assertAuthenticatedAs($user);
    }

    public function test_dev_login_admin_creates_and_logs_in_platform_admin_locally(): void
    {
        app()->detectEnvironment(fn () => 'local');
        $this->get('http://localhost/dev-login/admin')->assertRedirect(route('dashboard'));

        $user = User::where('email', 'platform@skaleup.test')->first();
        $this->assertNotNull($user);
        $this->assertTrue((bool) $user->is_platform_admin);
        $this->assertNull($user->business_id);
        $this->assertAuthenticatedAs($user);
    }

    public function test_dev_login_seller_creates_demo_shop_owner_and_repairs_password_drift(): void
    {
        app()->detectEnvironment(fn () => 'simulation');
        config(['app.url' => 'https://simulation.scalenowbd.com']);

        // Existing account with a drifted password (the owner's bug).
        User::forceCreate([
            'name' => 'Drifted', 'email' => 'admin@skaleup.test',
            'password' => 'some-other-password',
        ]);

        $this->get('https://simulation.scalenowbd.com/dev-login/seller')->assertRedirect(route('dashboard'));

        $user = User::where('email', 'admin@skaleup.test')->first();
        $this->assertNotNull($user->business_id);
        $this->assertTrue((bool) $user->is_owner);
        $this->assertFalse((bool) $user->is_platform_admin);
        $this->assertAuthenticatedAs($user);
    }
}
