<?php

namespace Tests\Feature;

use App\Services\SettingsService;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Owner order 2026-12-07: the onboarding fee is dynamic from the
 * admin Settings (amount + on/off switch). When off, the fee is 0
 * everywhere — never charged and never shown.
 */
class OnboardingFeeTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_fee_is_1000_when_nothing_is_set(): void
    {
        $this->assertSame(1000.0, app(TokenService::class)->onboardingFee());
    }

    public function test_admin_amount_drives_the_fee(): void
    {
        app(SettingsService::class)->set('pricing.onboarding_fee_bdt', 500.0);
        app(SettingsService::class)->set('pricing.onboarding_fee_enabled', true);

        $this->assertSame(500.0, app(TokenService::class)->onboardingFee());
    }

    public function test_switch_off_zeroes_the_fee_even_with_an_amount_set(): void
    {
        app(SettingsService::class)->set('pricing.onboarding_fee_bdt', 500.0);
        app(SettingsService::class)->set('pricing.onboarding_fee_enabled', false);

        $this->assertSame(0.0, app(TokenService::class)->onboardingFee());
    }

    public function test_zero_amount_means_no_fee(): void
    {
        app(SettingsService::class)->set('pricing.onboarding_fee_bdt', 0.0);
        app(SettingsService::class)->set('pricing.onboarding_fee_enabled', true);

        $this->assertSame(0.0, app(TokenService::class)->onboardingFee());
    }
}
