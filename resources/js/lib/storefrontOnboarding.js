/**
 * Pure domain helpers for the real 4-case Storefront Onboarding System,
 * First-Time Seller Lock, Adaptive Storefront Navigation/Overview,
 * Custom Domain DNS validation, and Case 2 (Laravel / Custom Website) handoff.
 *
 * Zero React/DOM dependencies so every rule is unit-tested via node:test.
 */

export const STOREFRONT_CASES = [
    {
        id: 'builder',
        order: 1,
        badge: 'Most popular · Free subdomain',
        title: 'No website yet — Build a free online store',
        whoFor: 'Best for Facebook & Instagram sellers starting their first website.',
        summary: 'Design your shop in minutes with our Storefront Builder and get yourshop.scalenowbd.com automatically.',
        duration: '5 minutes',
        recommended: true,
    },
    {
        id: 'woo',
        order: 2,
        badge: 'One-click connect',
        title: 'I already have a WordPress / WooCommerce website',
        whoFor: 'Best if you already sell on WordPress with WooCommerce.',
        summary: 'Type your store link, press Approve once on your own site — orders and stock stay in sync automatically.',
        duration: '2 minutes',
        recommended: false,
    },
    {
        id: 'custom_api',
        order: 3,
        badge: 'Plugin & Secret Key',
        title: 'I have a Laravel or custom-coded website',
        whoFor: 'Best for custom Laravel, PHP, Node.js, or Next.js websites.',
        summary: 'Copy a ready snippet or download the plugin, share your secret key with your developer, and run a 1-click test.',
        duration: '10 minutes',
        recommended: false,
    },
    {
        id: 'domain',
        order: 4,
        badge: 'Custom domain + SSL',
        title: 'I bought a domain & hosting, no website yet',
        whoFor: 'Best if you already own a .com or .com.bd domain name.',
        summary: 'Build your shop with our Storefront Builder, then point your domain with 2 simple DNS records and auto SSL.',
        duration: '10 minutes',
        recommended: false,
    },
];

/**
 * Determines whether the seller dashboard must be locked to "Create Storefront" only.
 * Applies ONLY to regular shop sellers (never platform admins and never view-as-seller)
 * when storeSetup.complete === false.
 */
export function isFirstTimeSellerLocked({
    shellContext = 'shop',
    storeSetup = null,
    sfMenu = null,
    isPlatformAdmin = false,
    viewAs = null,
} = {}) {
    if (shellContext === 'platform' || isPlatformAdmin || Boolean(viewAs)) return false;
    if (storeSetup && storeSetup.complete === false) return true;
    if (sfMenu && sfMenu.hasStore === false && storeSetup?.complete !== true) return true;
    return false;
}

/**
 * Builds the locked first-time seller sidebar navigation:
 * ONLY one item — "Create Storefront" — zero other menus to get lost in.
 */
export function buildLockedSellerNav() {
    return [
        {
            sec: 'Getting Started',
            items: [
                {
                    label: 'Create Storefront',
                    icon: 'store',
                    href: '/storefront/setup',
                    key: 'storefront',
                },
            ],
        },
    ];
}

/**
 * Returns the Storefront sidebar sub-items tailored to the seller's active case.
 * Mode values: 'builder' | 'hosted' | 'build' | 'domain' | 'woo' | 'custom_api' | 'api' | 'hybrid'
 */
export function buildAdaptiveStorefrontMenu(mode = 'builder', serverMenu = null) {
    const m = normalizeStorefrontCase(mode);
    if (m === 'woo') {
        return [
            { label: 'Overview', href: '/storefront' },
            { label: 'WooCommerce Connection', href: '/storefront/connect?tab=woo' },
            { label: 'Store Settings', href: '/storefront/settings' },
        ];
    }
    if (m === 'custom_api') {
        return [
            { label: 'Overview', href: '/storefront' },
            { label: 'Website API & Keys', href: '/storefront/connect?tab=custom' },
            { label: 'Store Settings', href: '/storefront/settings' },
        ];
    }
    if (Array.isArray(serverMenu) && serverMenu.length > 0) {
        const SF_LBL = {
            overview: ['Overview', '/storefront'],
            products: ['Products', '/storefront/products'],
            wizard: ['Create Wizard', '/storefront/wizard'],
            edit: ['Edit Store', '/storefront/edit'],
            pages: ['Pages & Editor', '/storefront/pages'],
            settings: ['Store Settings', '/storefront/settings'],
            connect: ['Connect Website', '/storefront/connect'],
        };
        return serverMenu
            .filter((k) => Boolean(SF_LBL[k]))
            .map((k) => ({ label: SF_LBL[k][0], href: SF_LBL[k][1] }));
    }
    return [
        { label: 'Overview', href: '/storefront' },
        { label: 'Products', href: '/storefront/products' },
        { label: 'Pages & Editor', href: '/storefront/pages' },
        { label: 'Store Settings', href: '/storefront/settings' },
        { label: 'Connect Website', href: '/storefront/connect' },
    ];
}

/**
 * Normalizes backend/preview storefront mode strings into one of the 4 canonical cases.
 */
export function normalizeStorefrontCase(raw = 'builder') {
    const v = String(raw || '').trim().toLowerCase();
    if (v === 'woo' || v === 'woocommerce') return 'woo';
    if (v === 'custom_api' || v === 'custom' || v === 'api' || v === 'laravel') return 'custom_api';
    if (v === 'domain' || v === 'custom_domain') return 'domain';
    return 'builder';
}

/**
 * Validates a WordPress/WooCommerce store URL and classifies common mistakes
 * so sellers always receive plain, actionable guidance instead of a dead end.
 */
export function validateWooStoreUrl(rawUrl = '') {
    const trimmed = String(rawUrl || '').trim();
    if (!trimmed) {
        return {
            ok: false,
            code: 'empty',
            message: 'Enter your WordPress store address first, for example https://yourshop.com',
            nextStep: 'Copy the address from your browser bar when your shop homepage is open.',
        };
    }
    const candidate = /^https?:\/\//i.test(trimmed) ? trimmed : `https://${trimmed}`;
    let parsed;
    try {
        parsed = new URL(candidate);
    } catch {
        return {
            ok: false,
            code: 'wrong_link',
            message: 'This website link does not look right.',
            nextStep: 'Check the spelling (for example https://yourshop.com) and remove extra spaces.',
        };
    }
    if (/localhost|127\.0\.0\.1/i.test(parsed.hostname)) {
        return {
            ok: false,
            code: 'site_down',
            message: 'We cannot reach a local computer address from the internet.',
            nextStep: 'Use your live online website address so WooCommerce can send orders here.',
        };
    }
    if (!parsed.hostname || !parsed.hostname.includes('.') || parsed.hostname.endsWith('.')) {
        return {
            ok: false,
            code: 'wrong_link',
            message: 'Enter a full domain name like https://yourshop.com',
            nextStep: 'Make sure the address includes .com, .com.bd, .net, or your domain ending.',
        };
    }
    return {
        ok: true,
        normalized: `${parsed.protocol}//${parsed.host}${parsed.pathname.replace(/\/+$/, '')}`,
    };
}

/**
 * Validates a seller's custom domain input for Case 4.
 */
export function validateCustomDomain(rawDomain = '') {
    const cleaned = String(rawDomain || '')
        .trim()
        .toLowerCase()
        .replace(/^https?:\/\//, '')
        .replace(/\/.*$/, '')
        .replace(/:\d+$/, '');

    if (!cleaned) {
        return {
            ok: false,
            code: 'empty',
            message: 'Enter your domain name, for example shop.yourbrand.com or yourbrand.com.bd',
            nextStep: 'Type only the domain name without https:// or slashes.',
        };
    }
    if (cleaned.endsWith('.scalenowbd.com')) {
        return {
            ok: false,
            code: 'platform_domain',
            message: 'Your free scalenowbd.com address is already active automatically.',
            nextStep: 'Enter your own purchased domain like yourbrand.com or shop.yourbrand.com.bd.',
        };
    }
    const domainRe = /^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/;
    if (!domainRe.test(cleaned)) {
        return {
            ok: false,
            code: 'wrong_link',
            message: 'This domain format is not valid.',
            nextStep: 'Use only letters, numbers, hyphens, and dots — like shop.yourbrand.com.',
        };
    }
    const parts = cleaned.split('.');
    const isApex = parts.length === 2 || (parts.length === 3 && cleaned.endsWith('.com.bd'));
    const hostLabel = isApex ? '@' : parts[0];
    return {
        ok: true,
        domain: cleaned,
        isApex,
        hostLabel,
    };
}

/**
 * Builds the copyable plain-text developer handoff bundle for Case 2 (Laravel / Custom Website).
 */
export function buildDeveloperHandoffPack({
    shopName = 'My Shop',
    endpoint = 'https://app.scalenowbd.com/api/external/v1/orders',
    businessPublicId = 'biz_scalenow_01',
    secretKey = 'sn_live_••••••••••••',
} = {}) {
    return [
        `Scalenow Bd Website Order Integration — ${shopName}`,
        `================================================`,
        `1. Orders POST Endpoint: ${endpoint}`,
        `2. Business ID:          ${businessPublicId}`,
        `3. API / Secret Key:     ${secretKey}`,
        `4. Required Headers:`,
        `   - Authorization: Bearer <API_SECRET_KEY>`,
        `   - X-Business-Id: ${businessPublicId}`,
        `   - Content-Type: application/json`,
        `5. Minimum JSON Payload:`,
        `   {`,
        `     "external_order_id": "WEB-1001",`,
        `     "customer_name": "Rahim Uddin",`,
        `     "customer_phone": "01712345678",`,
        `     "customer_address": "House 14, Mirpur-10, Dhaka",`,
        `     "payment_method": "cod",`,
        `     "delivery_charge": 60,`,
        `     "items": [{ "sku": "SKU-01", "name": "Product Name", "qty": 1, "price": 1250 }]`,
        `   }`,
        `6. After wiring, ask the shop owner to press "Test my website" in Scalenow Bd.`,
    ].join('\n');
}

/**
 * Builds code snippets for Case 2 (Laravel, PHP, Node.js).
 */
export function buildCustomCodeSnippets({
    endpoint = 'https://app.scalenowbd.com/api/external/v1/orders',
    businessPublicId = 'biz_scalenow_01',
    secretKey = 'YOUR_SECRET_KEY',
} = {}) {
    return {
        laravel: `use Illuminate\\Support\\Facades\\Http;

Http::withToken(config('services.scalenow.key')) // ${secretKey}
    ->withHeaders(['X-Business-Id' => '${businessPublicId}'])
    ->post('${endpoint}', [
        'external_order_id' => $order->invoice_no,
        'customer_name'     => $order->customer_name,
        'customer_phone'    => $order->customer_phone,
        'customer_address'  => $order->shipping_address,
        'payment_method'    => 'cod',
        'delivery_charge'   => $order->delivery_fee,
        'items' => $order->items->map(fn ($i) => [
            'sku'   => $i->sku,
            'name'  => $i->name,
            'qty'   => $i->qty,
            'price' => $i->unit_price,
        ])->all(),
    ]);`,
        php: `$ch = curl_init('${endpoint}');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ${secretKey}',
        'X-Business-Id: ${businessPublicId}',
        'Content-Type: application/json',
    ],
    CURLOPT_POSTFIELDS => json_encode([
        'external_order_id' => 'WEB-1001',
        'customer_name'     => 'Customer Name',
        'customer_phone'    => '01712345678',
        'customer_address'  => 'Mirpur-10, Dhaka',
        'payment_method'    => 'cod',
        'delivery_charge'   => 60,
        'items' => [['sku' => 'JAM-01', 'name' => 'Jamdani Saree', 'qty' => 1, 'price' => 3250]],
    ]),
]);
$response = curl_exec($ch);`,
        node: `await fetch('${endpoint}', {
  method: 'POST',
  headers: {
    'Authorization': 'Bearer ${secretKey}',
    'X-Business-Id': '${businessPublicId}',
    'Content-Type': 'application/json',
  },
  body: JSON.stringify({
    external_order_id: order.invoiceNo,
    customer_name: order.customerName,
    customer_phone: order.customerPhone,
    customer_address: order.address,
    payment_method: 'cod',
    delivery_charge: 60,
    items: order.items,
  }),
});`,
    };
}

/**
 * Actionable error guidance catalogue — guarantees every error state tells
 * the non-technical seller what happened AND what to do next (never a dead end).
 */
export function getStorefrontErrorGuidance(code = 'unknown') {
    const map = {
        wrong_link: {
            title: 'Website address looks wrong',
            detail: 'We could not recognize that web address.',
            nextSteps: [
                'Open your website in a new browser tab and copy the exact address.',
                'Make sure it starts with https:// and has no extra spaces.',
            ],
        },
        site_down: {
            title: 'Your website did not respond',
            detail: 'Your server timed out or blocked the connection check.',
            nextSteps: [
                'Check if your website opens normally in your browser.',
                'If you use Cloudflare or a security plugin, allow WooCommerce REST API requests.',
                'Or expand "Manual key setup" below to connect with Consumer Key & Secret.',
            ],
        },
        dns_not_ready: {
            title: 'DNS records are not ready yet',
            detail: 'Your domain provider has not published the TXT or CNAME/A record yet.',
            nextSteps: [
                'Wait 5 to 30 minutes after saving records at Namecheap, Cloudflare, or GoDaddy.',
                'Double-check that Host and Value match the boxes above with no trailing spaces.',
                'Meanwhile, your free scalenowbd.com shop link works right away.',
            ],
        },
        key_wrong: {
            title: 'Secret key did not match',
            detail: 'Your website rejected the key or sent an invalid signature.',
            nextSteps: [
                'Verify the Authorization Bearer key matches your latest active key.',
                'If the key was rotated, generate a fresh key and paste it into your website config.',
                'Press "Test my website" again once updated.',
            ],
        },
        zero_points: {
            title: 'Points balance is 0 — view-only mode',
            detail: 'Each new order uses 1 point. Top up points to resume publishing and syncing.',
            nextSteps: [
                'Your own WooCommerce website continues taking customer orders normally — we never block your site.',
                'Top up points in Points & Billing and paused orders will sync automatically.',
            ],
        },
    };
    return map[code] || {
        title: 'Something interrupted the check',
        detail: 'Please try again in a few seconds.',
        nextSteps: ['Check your internet connection and press Try again.'],
    };
}
