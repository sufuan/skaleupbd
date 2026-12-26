<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_screen_can_be_rendered(): void
    {
        $response = $this->get('/register');

        $response->assertStatus(200);
    }

    public function test_new_users_can_register(): void
    {
        // A shop name and a real, active pack are mandatory (owner rule).
        $pack = \App\Models\PointPack::where('is_active', true)->firstOrFail();
        $response = $this->post('/register', [
            'name' => 'Test User',
            'shop_name' => 'Test Shop',
            'email' => 'test@example.com',
            'mobile' => '01812345678',
            'password' => 'password',
            'password_confirmation' => 'password',
            'pack_id' => $pack->id,
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_registration_rejects_invalid_bd_mobile_prefixes_and_normalizes_bangla_digits(): void
    {
        $pack = \App\Models\PointPack::where('is_active', true)->firstOrFail();

        // Invalid operator prefix (012) and 10-digit number must fail validation
        foreach (['01211223344', '0171122334'] as $badMobile) {
            $this->post('/register', [
                'name' => 'Bad Phone',
                'shop_name' => 'Bad Phone Shop',
                'email' => 'bad-'.md5($badMobile).'@example.com',
                'mobile' => $badMobile,
                'password' => 'StrongPass#2026',
                'password_confirmation' => 'StrongPass#2026',
                'pack_id' => $pack->id,
            ])->assertSessionHasErrors('mobile');
            $this->assertGuest();
        }

        // Bangla digits with valid prefix (017...) normalize to ASCII 01711002233
        $this->post('/register', [
            'name' => 'Bangla Digits',
            'shop_name' => 'Bangla Shop',
            'email' => 'bangla@example.com',
            'mobile' => '০১৭১১০০২২৩৩',
            'password' => 'StrongPass#2026',
            'password_confirmation' => 'StrongPass#2026',
            'pack_id' => $pack->id,
        ])->assertRedirect(route('dashboard', absolute: false));

        $user = \App\Models\User::where('email', 'bangla@example.com')->firstOrFail();
        $saved = app(\App\Services\SettingsService::class)->get("business.{$user->business_id}.mobile");
        $this->assertSame('01711002233', $saved);
    }
}
