import test from 'node:test';
import assert from 'node:assert/strict';
import {
    buildSettingsSearchIndex,
    searchSettingsIndex,
} from './settingsSearch.js';

test('platform admin search finds Zernio Messenger Transport by English, Bangla, and Banglish queries', () => {
    const adminIndex = buildSettingsSearchIndex({ mode: 'platform_admin' });

    const queries = [
        'Zernio',
        'Max connected',
        'Max connected accounts',
        'Seller Self-Connect',
        'seller self connect',
        'Messenger Transport',
        'মেসেঞ্জার',
        'ফেসবুক পেজ',
        'সংযোগ',
    ];

    for (const q of queries) {
        const hits = searchSettingsIndex(adminIndex, q);
        const zernioHit = hits.find((h) => h.targetId === 'admin-zernio-transport-card');
        assert.ok(zernioHit, `Expected admin search for "${q}" to match Zernio Messenger Transport`);
        assert.equal(zernioHit.gid, 'api');
        assert.equal(zernioHit.tid, 'channels');
        assert.equal(zernioHit.adminOnly, true);
    }
});

test('normal seller index strictly excludes all admin-only entries including Zernio transport', () => {
    const sellerIndex = buildSettingsSearchIndex({ mode: 'seller' });

    assert.equal(sellerIndex.some((item) => item.adminOnly), false);

    for (const adminQuery of ['Zernio', 'Max connected', 'Seller Self-Connect', 'Zernio Messenger Transport']) {
        const hits = searchSettingsIndex(sellerIndex, adminQuery);
        assert.equal(hits.length, 0, `Seller search must NOT return admin-only result for "${adminQuery}"`);
    }
});

test('seller and view-as-seller search finds Facebook Page (Messenger) / Marketing Connector', () => {
    for (const mode of ['seller', 'view_as_seller']) {
        const index = buildSettingsSearchIndex({ mode });

        for (const q of ['Facebook Page', 'Messenger', 'Marketing Connector', 'মেসেঞ্জার', 'ফেসবুক পেজ', 'সংযোগ']) {
            const hits = searchSettingsIndex(index, q);
            const sellerCard = hits.find((h) => h.targetId === 'seller-messenger-connect-card');
            assert.ok(sellerCard, `Expected ${mode} search for "${q}" to match Facebook Page (Messenger) card`);
            assert.equal(sellerCard.gid, 'api');
            assert.equal(sellerCard.tid, 'channels');
            assert.equal(sellerCard.adminOnly, false);
        }
    }
});

test('Phase 5: seller searches Policies & Post Mapping; admin-only Force Legacy stays hidden from sellers', () => {
    const sellerIndex = buildSettingsSearchIndex({ mode: 'seller' });
    const adminIndex = buildSettingsSearchIndex({ mode: 'platform_admin' });

    assert.ok(searchSettingsIndex(sellerIndex, 'policies').some((h) => h.targetId === 'seller-ai-policies-card'));
    assert.ok(searchSettingsIndex(sellerIndex, 'পোস্ট ম্যাপিং').some((h) => h.targetId === 'seller-ai-post-mapping-card'));
    assert.equal(searchSettingsIndex(sellerIndex, 'force legacy').length, 0);
    assert.ok(searchSettingsIndex(adminIndex, 'force legacy').some((h) => h.gid === 'platform_ai'));
});

test('Settings Refactor Step 1 & 2: seller searches Ads, Pixel, SMS/OTP, Payment Gateway, and PBX in EN/BN/Banglish', () => {
    const sellerIndex = buildSettingsSearchIndex({ mode: 'seller' });

    for (const q of ['meta ad', 'tiktok ad', 'google ad', 'pixel', 'পিক্সেল', 'অ্যাড']) {
        const hit = searchSettingsIndex(sellerIndex, q).find((h) => h.gid === 'api' && h.tid === 'ads');
        assert.ok(hit, `Expected seller search for "${q}" to route to Connect Accounts -> Ads`);
    }

    for (const q of ['sms', 'otp', 'nishchit', 'amarsms', 'এসএমএস', 'ওটিপি']) {
        const hit = searchSettingsIndex(sellerIndex, q).find((h) => h.gid === 'api' && h.tid === 'sms');
        assert.ok(hit, `Expected seller search for "${q}" to route to Connect Accounts -> SMS and OTP`);
    }

    // Seller Panel must NOT expose Payment Gateway in settings search while gateway is unimplemented
    for (const q of ['payment gateway', 'sslcommerz', 'shurjopay']) {
        assert.equal(searchSettingsIndex(sellerIndex, q).length, 0, `Seller search must hide "${q}"`);
    }

    for (const q of ['pbx', 'call center', 'কল সেন্টার']) {
        const hit = searchSettingsIndex(sellerIndex, q).find((h) => h.gid === 'pbx');
        assert.ok(hit, `Expected seller search for "${q}" to route to PBX & Auto Call`);
    }

    assert.ok(searchSettingsIndex(sellerIndex, 'shared meta').some((h) => h.targetId === 'seller-shared-meta-card'));
    assert.ok(searchSettingsIndex(sellerIndex, 'show sku').some((h) => h.gid === 'calls' && h.tid === 'templates'));
    assert.ok(searchSettingsIndex(sellerIndex, '2fa').some((h) => h.gid === 'business' && h.tid === 'merchant'));
    assert.ok(searchSettingsIndex(sellerIndex, 'order archive').some((h) => h.gid === 'business' && h.tid === 'orders'));
    assert.ok(searchSettingsIndex(sellerIndex, 'daily closing').some((h) => h.gid === 'business' && h.tid === 'finance'));
    assert.ok(searchSettingsIndex(sellerIndex, 'deletion logs').some((h) => h.gid === 'security'));

    // Platform Admin search strictly excludes seller-only shop pages
    const adminIndex = buildSettingsSearchIndex({ mode: 'platform_admin' });
    assert.equal(adminIndex.some((item) => !item.adminOnly), false);
    assert.ok(searchSettingsIndex(adminIndex, '2fa').some((h) => h.gid === 'home' && h.tid === 'branding'));
});


test('Module 8 Q6-003: Bangla financial/print queries (টাকা, বাকি, প্রিন্ট) and Seller Menu Access match cleanly', () => {
    const sellerIndex = buildSettingsSearchIndex({ mode: 'seller' });
    const adminIndex = buildSettingsSearchIndex({ mode: 'platform_admin' });

    assert.ok(searchSettingsIndex(sellerIndex, 'টাকা').some((h) => h.gid === 'business'));
    assert.ok(searchSettingsIndex(sellerIndex, 'বাকি').some((h) => h.gid === 'business' || h.gid === 'calls'));
    assert.ok(searchSettingsIndex(sellerIndex, 'প্রিন্ট').some((h) => h.gid === 'calls' && h.tid === 'templates'));
    assert.ok(searchSettingsIndex(adminIndex, 'সেলার মেনু কন্ট্রোল').some((h) => h.gid === 'platform_features'));
    assert.ok(searchSettingsIndex(adminIndex, 'Seller Menu Access').some((h) => h.gid === 'platform_features'));
});
