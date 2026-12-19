<?php

/**
 * Simulation mode (simulation.scalenowbd.com only).
 *
 * Enabled ONLY by SIMULATION_MODE=true in that subdomain's own .env.
 * Production never sets it, so: no simulation routes are registered,
 * no simulation prop is shared, and the toolbar chunk is never
 * imported by the browser. See docs/simulation-deployment.md.
 */
return [
    'enabled' => filter_var(env('SIMULATION_MODE', false), FILTER_VALIDATE_BOOLEAN),

    // The ONLY accounts the simulation toolbar may switch to.
    // All are created by SimulationSeeder with dummy data; the
    // switch endpoint refuses anything not listed here.
    'accounts' => [
        'admin' => ['email' => 'platform@skaleup.test', 'label' => 'Platform Admin', 'home' => '/admin'],
        'ready' => ['email' => 'admin@skaleup.test', 'label' => 'Seller: Ready (full demo shop)', 'home' => '/dashboard'],
        'first_time' => ['email' => 'sim-first@skaleup.test', 'label' => 'Seller: First-time (Locked)', 'home' => '/storefront/setup'],
        'builder' => ['email' => 'sim-builder@skaleup.test', 'label' => 'Case: Builder (empty shop)', 'home' => '/dashboard'],
        'woo' => ['email' => 'sim-woo@skaleup.test', 'label' => 'Case: WooCommerce (dummy, paused)', 'home' => '/dashboard'],
        'custom_api' => ['email' => 'sim-api@skaleup.test', 'label' => 'Case: Custom API', 'home' => '/dashboard'],
        'domain' => ['email' => 'sim-domain@skaleup.test', 'label' => 'Case: Custom Domain', 'home' => '/dashboard'],
        'zero' => ['email' => 'sim-zero@skaleup.test', 'label' => 'Seller: Zero points', 'home' => '/dashboard'],
    ],
];
