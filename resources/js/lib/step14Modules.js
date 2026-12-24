export const PAPER_SIZES = {
    a4: {
        key: 'a4',
        label: 'A4 Full Page',
        dims: '210 × 297 mm',
        printer: 'Laser / Inkjet Office Printer',
        w: 64,
        h: 90,
        kind: 'sheet',
    },
    a5: {
        key: 'a5',
        label: 'A5 Half Page',
        dims: '148 × 210 mm',
        printer: 'Laser / Inkjet (2 per A4)',
        w: 58,
        h: 82,
        kind: 'sheet',
    },
    thermal: {
        key: 'thermal',
        label: 'Thermal Label 4.5 × 3.5 inch',
        dims: '114 × 89 mm',
        printer: 'Desktop Thermal Label Printer',
        w: 88,
        h: 68,
        kind: 'label',
    },
    label: {
        key: 'label',
        label: 'Courier Label 100 × 150mm',
        dims: '100 × 150 mm',
        printer: '4×6 Courier Barcode Printer',
        w: 62,
        h: 92,
        kind: 'label',
    },
    t80: {
        key: 't80',
        label: 'Thermal Roll 80mm',
        dims: '80 mm roll',
        printer: 'POS 80mm Receipt Printer',
        w: 54,
        h: 86,
        kind: 'roll',
    },
    t58: {
        key: 't58',
        label: 'Thermal Roll 58mm',
        dims: '58 mm roll',
        printer: 'Handheld / Mini 58mm Printer',
        w: 42,
        h: 86,
        kind: 'roll',
    },
};

export function getPaperSizeMeta(key) {
    return PAPER_SIZES[key] || PAPER_SIZES.a4;
}

export function computeSetupReadiness(home) {
    const checks = Array.isArray(home?.checks)
        ? home.checks.map((c) => ({
            label: String(c?.label || ''),
            done: Boolean(c?.done),
        }))
        : [];
    const total = checks.length;
    const done = checks.filter((c) => c.done).length;
    const pct = total > 0 ? Math.round((done / total) * 100) : 0;
    const nextStep = checks.find((c) => !c.done) || null;
    return { done, total, pct, nextStep, checks };
}

export function computeNegotiationLadder(price = 600, maxDiscount = 15, step = 5) {
    const base = Math.max(1, Number(price) || 600);
    const stepPct = Math.max(1, Number(step) || 5);
    const maxPct = Math.max(0, Math.min(95, Number(maxDiscount) || 0));
    const floorPrice = Math.ceil(base * (1 - maxPct / 100));
    const rungs = [base];
    const stepCount = Math.floor(maxPct / stepPct);
    for (let i = 1; i <= stepCount; i += 1) {
        rungs.push(Math.max(Math.round(base * (1 - (stepPct * i) / 100)), floorPrice));
    }
    if (rungs[rungs.length - 1] > floorPrice) {
        rungs.push(floorPrice);
    }
    return { base, floorPrice, maxPct, stepPct, rungs };
}

export function previewSmsTemplate(template = '', sample = {}) {
    const vars = {
        name: sample.name || 'Customer Name',
        invoice: sample.invoice || 'INV-26041',
        amount: sample.amount || '1,450',
        total: sample.total || sample.amount || '1,450',
        advance: sample.advance || '200',
        paid: sample.paid || '500',
        due: sample.due || '950',
        phone: sample.phone || '01712-345678',
        shop: sample.shop || 'Your Shop',
    };
    return String(template || '').replace(/\{(name|invoice|amount|total|advance|paid|due|phone|shop)\}/g, (_, k) => vars[k]);
}

export function filterSettingsCatalog(items = [], query = '') {
    const words = String(query || '').trim().toLowerCase().split(/\s+/).filter(Boolean);
    if (!words.length) return [];
    return (Array.isArray(items) ? items : []).filter((item) => {
        const hay = `${item?.keywords || ''} ${item?.label || ''} ${item?.groupLabel || ''}`.toLowerCase();
        return words.every((w) => hay.includes(w));
    });
}

export function resolveSettingsScope({ isPlatform = false, viewing = false, hasShop = true } = {}) {
    const plat = Boolean(isPlatform);
    const viewAs = Boolean(viewing);
    if (plat && !viewAs) {
        return {
            mode: 'platform_admin',
            canEditPlatform: true,
            canEditShop: Boolean(hasShop),
            canToggleTotp: true,
            canEditAiModel: true,
        };
    }
    if (plat && viewAs) {
        return {
            mode: 'view_as_seller',
            canEditPlatform: false,
            canEditShop: Boolean(hasShop),
            canToggleTotp: false,
            canEditAiModel: false,
        };
    }
    return {
        mode: 'seller',
        canEditPlatform: false,
        canEditShop: Boolean(hasShop),
        canToggleTotp: false,
        canEditAiModel: false,
    };
}

export function validatePackInput(pack = {}) {
    const name = String(pack.name || '').trim();
    const price = Number(pack.price_bdt);
    const credits = Number(pack.credits);
    if (!name) return { ok: false, error: 'Enter a pack name.' };
    if (!Number.isFinite(price) || price < 0) return { ok: false, error: 'Price must be 0 or greater.' };
    if (!Number.isFinite(credits) || credits < 1) return { ok: false, error: 'Points must be at least 1.' };
    if (pack.validity_type === 'custom') {
        const days = Number(pack.validity_days);
        if (!Number.isInteger(days) || days < 1 || days > 3650) {
            return { ok: false, error: 'Custom validity days must be between 1 and 3650.' };
        }
    }
    const rate = Number((price / credits).toFixed(2));
    return { ok: true, rate };
}

export function buildDynamicLandingPricing(packs = [], pricing = {}) {
    const list = Array.isArray(packs) ? packs : [];
    const feeEnabled = Boolean(pricing?.onboarding_fee_enabled);
    const feeBdt = feeEnabled ? Math.max(0, Number(pricing?.onboarding_fee_bdt || 0)) : 0;

    return list
        .filter((p) => p && p.active)
        .map((p) => {
            const price = Math.max(0, Number(p.price_bdt || 0));
            const credits = Math.max(1, Number(p.credits || 1));
            const hasCallCenter = Array.isArray(p.features) && p.features.includes('call_center');
            return {
                id: p.id,
                name: p.name,
                price_bdt: price,
                credits,
                rate_per_order: Number((price / credits).toFixed(2)),
                validity_type: p.validity_type || 'monthly',
                first_checkout_total_bdt: price + feeBdt,
                onboarding_fee_included: feeEnabled,
                has_call_center: hasCallCenter,
            };
        });
}

export function maskSecretValue(hasSecret, isPlatformOwned = false) {
    if (!hasSecret) return '';
    return isPlatformOwned
        ? 'Saved - set by the platform'
        : 'Saved - leave blank to keep it';
}

export const DEFAULT_PLATFORM_DYNAMIC = {
    branding: {
        site_name: 'Scalenow Bd',
        tagline: 'F-Commerce Order, Courier & Profit OS for Bangladesh',
        logo_url: '/images/scalenow-logo.png',
        favicon_url: '',
        announcement_enabled: true,
        announcement_text: 'নতুন সেলারদের জন্য প্রথম মাসে বোনাস পয়েন্ট ও ফ্রি কুরিয়ার সেটআপ সাপোর্ট চালু আছে।',
        announcement_link: '/register',
        registration_open: true,
        maintenance_mode: false,
        maintenance_message: 'সিস্টেম আপডেট চলছে — কিছুক্ষণের মধ্যেই সবকিছু আবার চালু হবে।',
    },
    landing: {
        hero_badge: 'বাংলাদেশের F-Commerce সেলারদের অল-ইন-ওয়ান অপারেটিং সিস্টেম',
        hero_title: 'অর্ডার, কুরিয়ার, ইনবক্স আর আসল লাভ — সব এক জায়গায়',
        hero_subtitle: 'ফেসবুক ও ওয়েবসাইটের অর্ডার মিস না করে কনফার্ম করুন, Pathao/Steadfast/Paperfly-এ এক ক্লিকে বুকিং দিন আর দিনের শেষে নিখুঁত লাভ দেখুন।',
        hero_cta: 'ফ্রি অ্যাকাউন্ট খুলুন',
        hero_secondary_cta: 'লাইভ ডেমো দেখুন',
        features: [
            { id: 'f1', title: '১-ক্লিক কুরিয়ার বুকিং ও ফ্রড চেক', desc: 'Pathao, Steadfast, Paperfly ও Carrybee-তে পার্সেল পাঠান এবং কাস্টমারের ডেলিভারি সাকসেস রেট দেখুন।' },
            { id: 'f2', title: 'স্মার্ট ইনবক্স ও AI অটো-রিপ্লাই', desc: 'আপনার দেওয়া শপ রুলস ও দাম অনুযায়ী মেসেঞ্জার ও কমেন্টে উত্তর তৈরি হবে — ভুল দাম বা স্টক বলবে না।' },
            { id: 'f3', title: 'পয়েন্ট-ভিত্তিক ন্যায্য খরচ', desc: 'মাসিক বড় সাবস্ক্রিপশনের বদলে শুধু অর্ডার এলে ১ পয়েন্ট কাটবে — কোনো গোপন ফি নেই।' },
        ],
        how_it_works: [
            { step: '১', title: 'শপ ও কুরিয়ার যুক্ত করুন', desc: 'দোকানের নাম ও আপনার Pathao/Steadfast চাবি দিয়ে ৩ মিনিটে শুরু করুন।' },
            { step: '২', title: 'অর্ডার কনফার্ম ও বুক করুন', desc: 'কাস্টমারের ঝুঁকি দেখে অটো-কল বা কল সেন্টার থেকে নিশ্চিত করে কুরিয়ারে পাঠান।' },
            { step: '৩', title: 'COD ও আসল লাভ মেলান', desc: 'কুরিয়ার টাকা জমা দিলে একাউন্টে যোগ করুন এবং বিজ্ঞাপন খরচ বাদ দিয়ে নিট লাভ দেখুন।' },
        ],
        faqs: [
            { id: 'q1', q: 'অর্ডার ক্যানসেল হলে কি পয়েন্ট ফেরত আসে?', a: 'প্রতিটি নতুন ইউনিক অর্ডার ঢুকলে ১ পয়েন্ট খরচ হয় এবং এটি রিফান্ড হয় না। শুধু আপনার ব্যবহার অনুযায়ী পয়েন্ট কিনলেই চলে।' },
            { id: 'q2', q: 'আমার কুরিয়ার ও পেমেন্ট নম্বর কি নিরাপদ?', a: 'হ্যাঁ, প্রতিটি দোকানের কুরিয়ার ও পেমেন্ট তথ্য এনক্রিপ্টেড থাকে এবং শুধু ওই দোকানের মালিকই দেখতে পান।' },
        ],
        footer_about: 'ঢাকা ও সারাদেশের অনলাইন ও এফ-কমার্স উদ্যোক্তাদের জন্য নির্মিত নির্ভরযোগ্য শপ ম্যানেজমেন্ট প্ল্যাটফর্ম।',
        footer_copyright: '© ২০২৬ Scalenow Bd। সর্বস্বত্ব সংরক্ষিত।',
        contact: {
            phone: '+880 1711-000999',
            whatsapp: '+880 1711-000999',
            email: 'support@scalenow.bd',
            address: 'Level 5, House 24, Road 11, Banani, Dhaka 1213',
        },
        sync_pricing_from_packages: true,
    },
    sms_otp: {
        provider: 'nishchit',
        sender_id: 'SCALENOW',
        mode: 'live',
        api_key_set: true,
        otp_length: 6,
        otp_expiry_minutes: 5,
        max_otp_per_hour: 3,
        admin_alert_phone: '01711000999',
    },
    courier_platform: {
        enabled_couriers: ['PATHAO', 'STEADFAST', 'PAPERFLY', 'CARRYBEE', 'REDX'],
        sandbox_mode: false,
        webhook_base_url: 'https://app.scalenow.bd/api/webhooks/courier',
        auto_sync_interval_minutes: 15,
    },
    call_center_pricing: {
        rate_per_minute_bdt: 1.5,
        minimum_recharge_bdt: 500,
        free_trial_minutes: 30,
        included_agent_seats: 1,
        packages: [
            { id: 'cc1', name: 'Starter Voice 300', minutes: 300, price_bdt: 450, active: true },
            { id: 'cc2', name: 'Growth Voice 1000', minutes: 1000, price_bdt: 1350, active: true },
        ],
    },
    ai_limits: {
        default_daily_shop_cap: 500,
        max_shops_free_tier: 1,
        allow_custom_seller_prompts: true,
    },
};
