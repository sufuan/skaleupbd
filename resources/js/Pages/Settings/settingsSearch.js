/**
 * Pure, framework-free Settings search catalog & matcher.
 *
 * Permission model:
 * - `seller`: sees ONLY SELLER_SETTINGS_CATALOG (never admin-only items like
 *   Zernio Messenger Transport, Max connected accounts, Seller Self-Connect).
 * - `view_as_seller`: sees SELLER_SETTINGS_CATALOG (full shop owner access
 *   for the viewed shop, including Facebook Page (Messenger) / Marketing Connector).
 * - `platform_admin`: sees ADMIN_SETTINGS_CATALOG + SELLER_SETTINGS_CATALOG.
 */

export const SELLER_SETTINGS_CATALOG = [
    {
        keywords: 'courier pathao steadfast paperfly carrybee redx ecourier delivery auto approve কুরিয়ার পাঠাও স্টেডফাস্ট রেডেক্স ডেলিভারি',
        gid: 'api',
        tid: 'courier',
        label: 'Courier',
        groupLabel: 'Connect Accounts',
        adminOnly: false,
    },
    {
        keywords: 'whatsapp facebook messenger instagram tiktok channel page token messaging channels মেসেঞ্জার ফেসবুক পেজ সংযোগ হোয়াটসঅ্যাপ টিকটক চ্যানেল',
        gid: 'api',
        tid: 'channels',
        label: 'Messaging',
        groupLabel: 'Connect Accounts',
        adminOnly: false,
    },
    {
        keywords: 'facebook page messenger marketing connector connect reconnect disconnect page messaging fb page মেসেঞ্জার ফেসবুক পেজ সংযোগ মার্কেটিং কানেক্টর পেজ কানেক্ট রিকানেক্ট',
        gid: 'api',
        tid: 'channels',
        targetId: 'seller-messenger-connect-card',
        label: 'Facebook Page (Messenger) — Marketing Connector',
        groupLabel: 'Connect Accounts · Messaging',
        adminOnly: false,
    },
    {
        keywords: 'website woocommerce store api key external webhook ওয়েবসাইট উকমার্স স্টোর এপিআই',
        gid: 'api',
        tid: 'website',
        label: 'Website',
        groupLabel: 'Connect Accounts',
        adminOnly: false,
    },
    {
        keywords: 'ads meta ad facebook ad tiktok ad google ad pixel capi ga4 conversions api tracking অ্যাড মেটা অ্যাড টিকটক অ্যাড গুগল অ্যাড পিক্সেল ট্র্যাকিং',
        gid: 'api',
        tid: 'ads',
        targetId: 'settings-ads-meta-card',
        label: 'Ads & Tracking Pixels',
        groupLabel: 'Connect Accounts · Ads',
        adminOnly: false,
    },
    {
        keywords: 'sms otp nishchit amarsms sender id balance rate test sms এসএমএস ওটিপি ব্যালেন্স গেটওয়ে',
        gid: 'api',
        tid: 'sms',
        targetId: 'settings-sms-gateway-card',
        label: 'SMS and OTP',
        groupLabel: 'Connect Accounts',
        adminOnly: false,
    },
    {
        keywords: 'payment gateway bkash nagad rocket sslcommerz shurjopay bank payout পেমেন্ট গেটওয়ে বিকাশ নগদ রকেট',
        gid: 'gateway',
        tid: null,
        label: 'Payment Gateway',
        groupLabel: 'Connections',
        adminOnly: false,
    },
    {
        keywords: 'pbx call auto call minutes voice agent call center কল সেন্টার পিবিএক্স অটো কল',
        gid: 'pbx',
        tid: null,
        label: 'PBX & Auto Call',
        groupLabel: 'Connections',
        adminOnly: false,
    },
    {
        keywords: 'business profile shop name address prefix delivery charge ব্যবসা প্রোফাইল দোকান ঠিকানা',
        gid: 'business',
        tid: 'profile',
        label: 'Business Profile',
        groupLabel: 'Business Settings',
        adminOnly: false,
    },
    {
        keywords: 'merchant trade licence tin bank account branch ট্রেড লাইসেন্স ব্যাংক',
        gid: 'business',
        tid: 'merchant',
        label: 'Merchant Profile',
        groupLabel: 'Business Settings',
        adminOnly: false,
    },
    {
        keywords: 'order sources facebook website manual pos অর্ডার সোর্স',
        gid: 'calls',
        tid: 'sources',
        label: 'Order Sources',
        groupLabel: 'Calls & Orders',
        adminOnly: false,
    },
    {
        keywords: 'templates invoice slip sticker voucher label thermal a4 ইনভয়েস টেমপ্লেট স্টিকার লেবেল',
        gid: 'calls',
        tid: 'templates',
        label: 'Templates',
        groupLabel: 'Shop & Automation',
        adminOnly: false,
    },
    {
        keywords: 'ai training shop rules saved q&a delivery test teach এআই ট্রেনিং',
        gid: 'ai',
        tid: 'training',
        label: 'AI Training',
        groupLabel: 'AI & Auto Reply',
        adminOnly: false,
    },
    {
        keywords: 'ai rule brain reply intent keyword রুল ব্রেইন',
        gid: 'ai',
        tid: 'brain',
        label: 'Rule Brain',
        groupLabel: 'AI & Auto Reply',
        adminOnly: false,
    },
    {
        keywords: 'ai reply level model working hours business hours tone languages outside hours handoff sla disclosure অটো রিপ্লাই সময়সূচী টোন',
        gid: 'ai',
        tid: 'ailvl',
        label: 'AI Reply & Behaviour',
        groupLabel: 'AI & Auto Reply',
        adminOnly: false,
    },
    {
        keywords: 'negotiation price discount floor bargain দরদাম ডিসকাউন্ট দাম',
        gid: 'ai',
        tid: 'negotiation',
        label: 'Price & Negotiation',
        groupLabel: 'AI & Auto Reply',
        adminOnly: false,
    },
    {
        keywords: 'knowledge notes custom faq policies delivery return exchange warranty sizing cod নলেজ তথ্য পলিসি ডেলিভারি রিটার্ন',
        gid: 'ai',
        tid: 'knowledge',
        targetId: 'seller-ai-policies-card',
        label: 'Knowledge & Shop Policies',
        groupLabel: 'AI & Auto Reply',
        adminOnly: false,
    },
    {
        keywords: 'post mapping post to product ad mapping facebook post product পোস্ট ম্যাপিং অ্যাড',
        gid: 'ai',
        tid: 'knowledge',
        targetId: 'seller-ai-post-mapping-card',
        label: 'Post-to-Product Mapping',
        groupLabel: 'AI & Auto Reply · Knowledge',
        adminOnly: false,
    },
    {
        keywords: 'device approval login security two factor ডিভাইস নিরাপত্তা',
        gid: 'security',
        tid: 'devices',
        label: 'Device Approvals',
        groupLabel: 'Security & Records',
        adminOnly: false,
    },
    {
        keywords: 'deletion logs history restore audit ডিলিশন লগ',
        gid: 'security',
        tid: 'records',
        label: 'Deletion Logs & History',
        groupLabel: 'Security & Records',
        adminOnly: false,
    },
    {
        keywords: 'advanced order form inventory finance toggles archive cache totp অ্যাডভান্সড',
        gid: 'security',
        tid: 'advanced',
        label: 'Advanced Settings',
        groupLabel: 'Security & Records',
        adminOnly: false,
    },
    {
        keywords: 'staff roles permissions salary user স্টাফ রোল পারমিশন',
        gid: 'staff',
        tid: null,
        label: 'Staff & Roles',
        groupLabel: 'Shop Team',
        adminOnly: false,
    },
    {
        keywords: 'features menu sidebar hide show modules মেনু সাইডবার',
        gid: 'features',
        tid: null,
        label: 'Features & Menu',
        groupLabel: 'Shop Customization',
        adminOnly: false,
    },
];

export const ADMIN_SETTINGS_CATALOG = [
    {
        keywords: 'zernio messenger transport api connection messaging channels webhook url zernio api key webhook secret max connected accounts max connected seller self connect seller self-connect access billing blocked resume link shop accountid profileid facebook page id মেসেঞ্জার ফেসবুক পেজ সংযোগ জার্নিও ম্যাক্স কানেক্টেড সেলফ কানেক্ট',
        gid: 'api',
        tid: 'channels',
        targetId: 'admin-zernio-transport-card',
        label: 'Zernio Messenger Transport',
        groupLabel: 'API Connection · Messaging Channels',
        adminOnly: true,
    },
    {
        keywords: 'brand site name logo announcement registration open maintenance ব্র্যান্ড লোগো মেইনটেন্যান্স',
        gid: 'platform_branding',
        tid: null,
        label: 'Brand, Logo & Access',
        groupLabel: 'Platform Control',
        adminOnly: true,
    },
    {
        keywords: 'landing page hero features faq how it works footer phone whatsapp ল্যান্ডিং পেজ',
        gid: 'platform_landing',
        tid: null,
        label: 'Dynamic Landing Page',
        groupLabel: 'Platform Control',
        adminOnly: true,
    },
    {
        keywords: 'packages points price onboarding fee verification pbx call center প্যাকেজ পয়েন্টস',
        gid: 'packages',
        tid: null,
        label: 'Seller Packages & Pricing',
        groupLabel: 'Platform Control',
        adminOnly: true,
    },
    {
        keywords: 'sms otp courier platform call center rate minute ai quota এসএমএস ওটিপি কোটা',
        gid: 'platform_services',
        tid: null,
        label: 'SMS/OTP, Courier & Voice',
        groupLabel: 'Platform Control',
        adminOnly: true,
    },
    {
        keywords: 'payment gateway bkash nagad rocket billing topup প্ল্যাটফর্ম পেমেন্ট',
        gid: 'api',
        tid: 'gateway',
        label: 'Platform Payment Gateway',
        groupLabel: 'Platform Channels',
        adminOnly: true,
    },
    {
        keywords: 'meta app facebook whatsapp instagram webhook verify token মেটা অ্যাপ ওয়েবহুক চ্যানেল',
        gid: 'api',
        tid: 'channels',
        label: 'Meta App Webhook & Channels',
        groupLabel: 'API Connection · Messaging Channels',
        adminOnly: true,
    },
    {
        keywords: 'ai model gemini claude talker integration cost limit fallback heavy light vision pipeline mode shadow ai_first force legacy emergency switch daily llm cap এআই মডেল জেমিনি পাইপলাইন লিগ্যাসি',
        gid: 'platform_ai',
        tid: null,
        label: 'AI Integration & Pipeline Controls',
        groupLabel: 'Platform Control',
        adminOnly: true,
    },
    {
        keywords: 'totp two factor 2fa global security টু ফ্যাক্টর',
        gid: 'security',
        tid: 'advanced',
        label: 'Global 2FA Security',
        groupLabel: 'Platform Security',
        adminOnly: true,
    },
];

/**
 * Return the searchable catalog permitted for the active settings scope mode.
 * @param {{ mode?: 'platform_admin' | 'view_as_seller' | 'seller' }} options
 */
export function buildSettingsSearchIndex({ mode = 'seller' } = {}) {
    if (mode === 'platform_admin') {
        return [...ADMIN_SETTINGS_CATALOG, ...SELLER_SETTINGS_CATALOG];
    }

    // Both `seller` and `view_as_seller` search the seller's own shop settings
    // (admin-only platform settings are excluded for normal sellers).
    return [...SELLER_SETTINGS_CATALOG];
}

/**
 * Multi-token case-insensitive search (supports English, Bangla, and Banglish;
 * ignores hyphens/punctuation so "seller self-connect" matches "seller self connect").
 */
export function searchSettingsIndex(items = [], query = '') {
    const normalize = (str) => String(str || '')
        .toLowerCase()
        .replace(/[-_/·—]+/g, ' ')
        .replace(/\s+/g, ' ')
        .trim();

    const words = normalize(query).split(' ').filter(Boolean);
    if (!words.length) return [];

    return (Array.isArray(items) ? items : []).filter((item) => {
        const hay = normalize(`${item?.label || ''} ${item?.groupLabel || ''} ${item?.keywords || ''}`);
        return words.every((w) => hay.includes(w));
    });
}
