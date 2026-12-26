import { chromium } from '@playwright/test';
import fs from 'node:fs';

const BASE_URL = process.env.E2E_BASE_URL || 'https://simulation.scalenowbd.com';
const SECRETS_PATH = process.env.E2E_SECRETS_PATH || 'C:/Users/Abu Sufian/e2e-secrets.json';
const secrets = JSON.parse(fs.readFileSync(SECRETS_PATH, 'utf8').replace(/^\uFEFF/, ''));
const ADMIN = secrets.simulation_admin;
const SELLER_A = secrets.seller_a;

async function login(page, creds) {
    await page.goto(`${BASE_URL}/admin/login`, { waitUntil: 'networkidle' });
    await page.fill('input#email', creds.email);
    await page.fill('input#password', creds.password);
    await Promise.all([
        page.waitForURL((u) => !u.pathname.includes('/admin/login'), { timeout: 25000 }),
        page.click('button[type="submit"]'),
    ]);
    await page.waitForLoadState('networkidle');
}

async function postJson(page, url, body) {
    return page.evaluate(async ({ url, body }) => {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
        const r = await fetch(url, {
            method: 'POST', credentials: 'same-origin', redirect: 'manual',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrf,
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify(body),
        });
        const txt = await r.text().catch(() => '');
        return { status: r.status, type: r.type, snippet: txt.slice(0, 140) };
    }, { url, body });
}

const browser = await chromium.launch({ headless: true });
let origHidden = [];
const adminCtx = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
const adminPage = await adminCtx.newPage();

try {
    // 1. Admin logs in, reads Seller A (Biz 3) current hidden menus, and hides 'Messages'
    await login(adminPage, ADMIN);
    await adminPage.goto(`${BASE_URL}/settings?tab=seller-menus`, { waitUntil: 'networkidle' });
    origHidden = await adminPage.evaluate(() => {
        const props = JSON.parse(document.getElementById('app')?.dataset?.page || '{}')?.props || {};
        const sellers = props.sellerMenuAccess || props.sellers || [];
        const s3 = sellers.find((x) => Number(x.id || x.business_id) === 3);
        return Array.isArray(s3?.hidden) ? s3.hidden : [];
    });
    const nextHidden = Array.from(new Set([...origHidden, 'Messages']));
    const hideRes = await postJson(adminPage, '/admin/settings/seller-features-menu', {
        business_id: 3,
        hidden: nextHidden,
    });

    // 2. Seller A logs in and directly navigates to /messages/* & settings messaging connect routes
    const sellerCtx = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const sellerPage = await sellerCtx.newPage();
    await login(sellerPage, SELLER_A);

    const navHasMessages = await sellerPage.evaluate(() => {
        const nav = JSON.parse(document.getElementById('app')?.dataset?.page || '{}')?.props?.nav || {};
        return JSON.stringify(nav).includes('/messages/inbox');
    });

    const getUrls = [
        '/messages/inbox',
        '/messages/handoffs',
        '/messages/comments',
        '/messages/activity',
        '/messages/inbox/poll',
        '/settings?tab=connections',
        '/settings?tab=ai',
        '/settings/whatsapp/templates',
    ];
    const results = {};
    for (const u of getUrls) {
        const resp = await sellerPage.goto(`${BASE_URL}${u}`, { waitUntil: 'domcontentloaded', timeout: 25000 });
        await sellerPage.waitForTimeout(500);
        const bodyText = await sellerPage.evaluate(() => (document.body?.innerText || '').slice(0, 700));
        results[`GET ${u}`] = {
            status: resp?.status(),
            finalUrl: sellerPage.url(),
            hasMessagingUi: /messenger|whatsapp|tiktok|ai & auto reply|auto reply|connect/i.test(bodyText),
            snippet: bodyText.replace(/\s+/g, ' ').slice(0, 140),
        };
    }

    await sellerPage.goto(`${BASE_URL}/settings`, { waitUntil: 'networkidle' });
    for (const u of ['/settings/channels/messenger/connect', '/settings/whatsapp/connect', '/settings/ai-reply']) {
        results[`POST ${u}`] = await postJson(sellerPage, u, {});
    }

    console.log(JSON.stringify({ origHidden, hideRes, navHasMessages, results }, null, 2));
    await sellerCtx.close();
} finally {
    // 3. Always restore Seller A's original menu visibility!
    try {
        await adminPage.goto(`${BASE_URL}/settings`, { waitUntil: 'networkidle' });
        await postJson(adminPage, '/admin/settings/seller-features-menu', {
            business_id: 3,
            hidden: origHidden,
        });
    } catch {}
    await adminCtx.close();
    await browser.close();
}
