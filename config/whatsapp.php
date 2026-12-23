<?php

/**
 * WhatsApp Direct (Seller-Own-Token) Cloud API configuration.
 *
 * Single source of truth for Graph API version, simulation send allowlist,
 * and default utility template mapping (owner-confirmed 2026-12-23).
 */
return [
    'graph_base_url' => 'https://graph.facebook.com',
    'graph_version' => env('WHATSAPP_GRAPH_VERSION', 'v27.0'),

    // Simulation environment may ONLY send real WhatsApp messages to these E.164 numbers.
    // Local environment NEVER sends to Meta regardless of allowlist.
    'simulation_allowlist' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('WHATSAPP_SIMULATION_ALLOWLIST', '8801315775550'))
    ))),

    'default_order_update_template' => [
        'name' => 'order_update',
        'language' => 'bn',
        'params' => ['customer_name', 'order_number', 'order_status'],
    ],

    'meta_urls' => [
        'business_portfolio' => 'https://business.facebook.com/overview',
        'meta_developers_apps' => 'https://developers.facebook.com/apps',
        'business_settings_system_users' => 'https://business.facebook.com/settings/system-users',
        'business_settings_whatsapp_accounts' => 'https://business.facebook.com/settings/whatsapp-business-accounts',
        'business_billing' => 'https://business.facebook.com/billing_hub/accounts',
        'whatsapp_manager_phone_numbers' => 'https://business.facebook.com/latest/whatsapp_manager/phone_numbers',
        'whatsapp_manager_templates' => 'https://business.facebook.com/latest/whatsapp_manager/message_templates',
        'facebook_pages_settings' => 'https://www.facebook.com/pages/?category=your_pages',
        'graph_api_explorer' => 'https://developers.facebook.com/tools/explorer/',
    ],

    'limits' => [
        'text_max_chars' => 4096,
        'reply_buttons_max' => 3,
        'reply_button_title_max' => 20,
        'list_sections_max' => 10,
        'list_rows_max' => 10,
        'list_row_title_max' => 24,
        'list_row_desc_max' => 72,
    ],
];
