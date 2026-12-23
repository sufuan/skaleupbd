<?php

/**
 * TikTok DM & Comments (via Zernio) configuration.
 *
 * Single source of truth for TikTok backend limits, simulation allowlist,
 * and official setup guide URLs.
 */
return [
    // Simulation environment may ONLY send real TikTok DMs to conversations started by
    // the owner's own test TikTok account(s) (username or user ID).
    'simulation_allowlist' => array_values(array_filter(array_map(
        fn ($v) => strtolower(ltrim(trim((string) $v), '@')),
        explode(',', (string) env('TIKTOK_SIMULATION_ALLOWLIST', 'michaelclements63'))
    ))),

    // Official TikTok Business Messaging backend limits (enforced silently in backend).
    'window_hours' => 48,
    'max_outbound_per_window' => 10,
    'ai_max_outbound_per_window' => 8, // reserves last 2 sends for human replies
    'max_text_chars' => 6000,
    'max_image_bytes' => 3 * 1024 * 1024, // 3 MB JPG/PNG

    'official_urls' => [
        'business_center' => 'https://business.tiktok.com/',
        'tiktok_business_help' => 'https://www.tiktok.com/business/en',
        'tiktok_settings_privacy' => 'https://www.tiktok.com/setting',
    ],
];
