<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CreatePlatformAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_creates_and_updates_platform_admin_without_printing_password(): void
    {
        $secret = 'SuperSecretAdmin#2026!';
        config(['app.admin_seed_password' => $secret]);

        $exitCode = Artisan::call('platform:create-admin', [
            '--email' => 'owner@scalenowbd.test',
            '--name' => 'Scalenow Owner',
            '--no-interaction' => true,
        ]);

        $output = Artisan::output();
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('owner@scalenowbd.test', $output);
        $this->assertStringNotContainsString($secret, $output);

        $admin = User::where('email', 'owner@scalenowbd.test')->firstOrFail();
        $this->assertTrue((bool) $admin->is_platform_admin);
        $this->assertNull($admin->business_id);
        $this->assertTrue(Hash::check($secret, $admin->password));

        // Idempotent update on re-run
        $secret2 = 'RotatedAdminPass#2026!';
        config(['app.admin_seed_password' => $secret2]);
        $this->assertSame(0, Artisan::call('platform:create-admin', [
            '--email' => 'owner@scalenowbd.test',
            '--name' => 'Scalenow Owner Updated',
            '--no-interaction' => true,
        ]));
        $this->assertStringNotContainsString($secret2, Artisan::output());
        $admin->refresh();
        $this->assertSame('Scalenow Owner Updated', $admin->name);
        $this->assertTrue(Hash::check($secret2, $admin->password));
    }

    public function test_fails_when_password_missing_or_too_short_or_email_belongs_to_seller(): void
    {
        config(['app.admin_seed_password' => '']);
        $this->assertSame(1, Artisan::call('platform:create-admin', [
            '--email' => 'empty@scalenowbd.test',
            '--no-interaction' => true,
        ]));

        config(['app.admin_seed_password' => 'short']);
        $this->assertSame(1, Artisan::call('platform:create-admin', [
            '--email' => 'short@scalenowbd.test',
            '--no-interaction' => true,
        ]));

        $biz = Business::create(['name' => 'Existing Shop', 'public_id' => 'SHOP-1', 'status' => 'approved']);
        User::factory()->create([
            'email' => 'seller@shop.test',
            'business_id' => $biz->id,
            'is_platform_admin' => false,
            'role' => 'admin',
        ]);
        config(['app.admin_seed_password' => 'ValidLongPassword#2026']);
        $this->assertSame(1, Artisan::call('platform:create-admin', [
            '--email' => 'seller@shop.test',
            '--no-interaction' => true,
        ]));
    }
}
