<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DevLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_page_has_no_demo_buttons_and_real_login_works(): void
    {
        $loginSource = file_get_contents(resource_path('js/Pages/Auth/Login.jsx')) ?: '';
        $this->assertStringNotContainsString('Login as Admin', $loginSource);
        $this->assertStringNotContainsString('Login as Seller', $loginSource);
        $this->assertStringNotContainsString('dev-login', $loginSource);
        $this->assertFileDoesNotExist(public_path('dev-autofill.js'));
        $this->get('/dev-autofill.js')->assertNotFound();

        $this->get('/login')->assertRedirect('/admin/login');
        $this->get('/admin/login')->assertOk();

        $user = User::factory()->create([
            'email' => 'real-owner@scalenowbd.test',
            'password' => Hash::make('RealPass#2026!'),
            'is_platform_admin' => true,
            'business_id' => null,
            'role' => 'admin',
        ]);

        // Wrong password fails cleanly
        $this->post('/admin/login', [
            'email' => 'real-owner@scalenowbd.test',
            'password' => 'WrongPassword123',
        ])->assertSessionHasErrors('email');
        $this->assertGuest();

        // Correct password logs in cleanly
        $this->post('/admin/login', [
            'email' => 'real-owner@scalenowbd.test',
            'password' => 'RealPass#2026!',
        ])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_dev_login_404s_on_production_simulation_and_default_local(): void
    {
        // Production: ALWAYS 404 even with dev_login_enabled=true and localhost host
        app()->detectEnvironment(fn () => 'production');
        config(['app.dev_login_enabled' => true]);
        $this->get('https://scalenowbd.com/dev-login/admin')->assertNotFound();
        $this->get('https://scalenowbd.com/dev-login/seller')->assertNotFound();
        $this->get('https://localhost/dev-login/admin')->assertNotFound();
        $this->get('https://localhost/dev-login/seller')->assertNotFound();
        $this->assertGuest();

        // Simulation: ALWAYS 404 even with dev_login_enabled=true
        app()->detectEnvironment(fn () => 'simulation');
        config(['app.url' => 'https://simulation.scalenowbd.com', 'app.dev_login_enabled' => true]);
        $this->get('https://simulation.scalenowbd.com/dev-login/admin')->assertNotFound();
        $this->get('https://simulation.scalenowbd.com/dev-login/seller')->assertNotFound();
        $this->assertGuest();

        // Local without explicit DEV_LOGIN_ENABLED=true: fail-closed 404
        app()->detectEnvironment(fn () => 'local');
        config(['app.dev_login_enabled' => false]);
        $this->get('http://localhost/dev-login/admin')->assertNotFound();
        $this->get('http://127.0.0.1/dev-login/seller')->assertNotFound();
        $this->assertGuest();
    }

    public function test_dev_login_works_only_when_local_and_explicitly_enabled(): void
    {
        app()->detectEnvironment(fn () => 'local');
        config(['app.dev_login_enabled' => true]);

        $this->get('http://localhost/dev-login/admin')->assertRedirect(route('dashboard'));

        $user = User::where('email', 'platform@skaleup.test')->first();
        $this->assertNotNull($user);
        $this->assertTrue((bool) $user->is_platform_admin);
        $this->assertNull($user->business_id);
        $this->assertAuthenticatedAs($user);

        // Non-local host still 404s even when local + flag enabled
        $this->get('https://simulation.scalenowbd.com/dev-login/seller')->assertNotFound();
    }

    public function test_dev_login_seller_repairs_password_drift_when_local_and_explicitly_enabled(): void
    {
        app()->detectEnvironment(fn () => 'local');
        config(['app.dev_login_enabled' => true]);

        User::forceCreate([
            'name' => 'Drifted', 'email' => 'admin@skaleup.test',
            'password' => 'some-other-password',
        ]);

        $this->get('http://localhost/dev-login/seller')->assertRedirect(route('dashboard'));

        $user = User::where('email', 'admin@skaleup.test')->first();
        $this->assertNotNull($user->business_id);
        $this->assertTrue((bool) $user->is_owner);
        $this->assertFalse((bool) $user->is_platform_admin);
        $this->assertAuthenticatedAs($user);
    }
}
