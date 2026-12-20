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
}
