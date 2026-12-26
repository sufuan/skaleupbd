import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

const BASE_URL = process.env.E2E_BASE_URL || 'https://simulation.scalenowbd.com';
const SECRETS_PATH = process.env.E2E_SECRETS_PATH || 'C:/Users/Abu Sufian/e2e-secrets.json';
const secrets = JSON.parse(fs.readFileSync(SECRETS_PATH, 'utf8').replace(/^\uFEFF/, ''));
const SELLER_A = secrets.seller_a;
const outDir = path.resolve(process.cwd(), '../docs/e2e/screenshots/phase5b');
fs.mkdirSync(outDir, { recursive: true });

const results = [];
const visualAudit = [];

function record(id, tier, status, expected, actual, severity = '-', evidence = '') {
    results.push({ id, tier, status, expected, actual, severity, evidence });
    console.log(`[${status}] ${id} (${tier}): ${actual}`);
}

function attachMonitors(page) {
    const consoleErrors = [];
    const pageErrors = [];
    const badResponses = [];
    page.on('console', (msg) => { if (msg.type() === 'error') consoleErrors.push(msg.text()); });
    page.on('pageerror', (err) => pageErrors.push(err.message));
    page.on('response', (res) => {
        if (res.status() >= 400) badResponses.push({ status: res.status(), url: res.url(), method: res.request().method() });
    });
    return {
        snapshot: () => ({ consoleErrors: [...consoleErrors], pageErrors: [...pageErrors], badResponses: [...badResponses] }),
        reset: () => { consoleErrors.length = 0; pageErrors.length = 0; badResponses.length = 0; },
    };
}

async function auditLayout(page, label, screenshotName) {
    await page.waitForTimeout(300);
    const metrics = await page.evaluate(() => {
        const overflowX = Math.max(document.documentElement.scrollWidth, document.body ? document.body.scrollWidth : 0) - window.innerWidth;
        return { url: window.location.pathname, viewport: { w: window.innerWidth, h: window.innerHeight }, overflowX };
    });
    if (screenshotName) await page.screenshot({ path: path.join(outDir, screenshotName), fullPage: true });
    visualAudit.push({ label, screenshot: screenshotName || null, ...metrics });
    return metrics;
}

async function inertiaPost(page, url, body = {}) {
    return page.evaluate(async ({ url, body }) => {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
        const version = JSON.parse(document.getElementById('app')?.dataset?.page || '{}').version || '';
        const r = await fetch(url, {
            method: 'POST', credentials: 'same-origin', redirect: 'follow',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'text/html, application/xhtml+xml',
                'X-Inertia': 'true', 'X-Inertia-Version': version,
                'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify(body),
        });
        const j = await r.json().catch(() => null);
        return { status: r.status, flash: j?.props?.flash || null, errors: j?.props?.errors || null };
    }, { url, body });
}

const browser = await chromium.launch({ headless: true });

try {
    const ctx = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const page = await ctx.newPage();
    const mon = attachMonitors(page);

    await page.goto(`${BASE_URL}/admin/login`, { waitUntil: 'networkidle' });
    await page.fill('input#email', SELLER_A.email);
    await page.fill('input#password', SELLER_A.password);
    await Promise.all([
        page.waitForURL((u) => !u.pathname.includes('/admin/login'), { timeout: 25000 }),
        page.click('button[type="submit"]'),
    ]);
    await page.waitForLoadState('networkidle');

    // 1. MESSAGING PAGES + POLL + PRODUCT SEARCH + AI/CHANNEL SETTINGS
    mon.reset();
    const msgPages = [
        ['/messages/inbox', 'p5b-01-messages-inbox.png'],
        ['/messages/handoffs', 'p5b-02-messages-handoffs.png'],
        ['/messages/comments', 'p5b-03-messages-comments.png'],
        ['/messages/activity', null],
        ['/settings?tab=ai', 'p5b-04-settings-ai.png'],
        ['/settings?tab=connections', 'p5b-05-settings-connections.png'],
    ];
    const msgStatuses = [];
    for (const [pth, shot] of msgPages) {
        const r = await page.goto(`${BASE_URL}${pth}`, { waitUntil: 'networkidle' });
        msgStatuses.push(`${pth}=${r?.status()}`);
        await auditLayout(page, pth, shot);
    }
    const pollRes = await page.evaluate(async () => {
        const r = await fetch('/messages/inbox/poll', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        return r.status;
    });
    const prodSearch = await page.evaluate(async () => {
        const r = await fetch('/messages/products/search?q=Panjabi', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        return { status: r.status, json: await r.json().catch(() => null) };
    });
    const msgSnap = mon.snapshot();
    record('E2E-P5B-MSG', 'T1', msgStatuses.every((s) => s.endsWith('=200')) && pollRes === 200 && prodSearch.status === 200 && msgSnap.consoleErrors.length === 0 && msgSnap.badResponses.length === 0 ? 'PASS' : 'FAIL', 'All 6 Messaging & AI/Connection Settings pages + poll + product search return 200 OK with 0 errors', `pages=[${msgStatuses.join(',')}], poll=${pollRes}, prodSearch=${prodSearch.status}, err=${msgSnap.consoleErrors.length}, badHttp=${msgSnap.badResponses.length}`, msgSnap.badResponses.length ? 'P1' : '-', 'p5b-01-messages-inbox.png .. p5b-05-settings-connections.png');

    // 2. ADS PAGES (ALL 6 ROUTES) + RECORD MANUAL AD SPEND -> VERIFY FINANCE & REPORTS P&L!
    mon.reset();
    const adsPages = [
        ['/ads', 'p5b-06-ads-overview.png'],
        ['/ads/meta', 'p5b-07-ads-meta.png'],
        ['/ads/record-spend', 'p5b-08-ads-record.png'],
        ['/ads/ad-profit', 'p5b-09-ads-profit.png'],
        ['/ads/tiktok', null],
        ['/ads/google', null],
    ];
    const adsStatuses = [];
    for (const [pth, shot] of adsPages) {
        const r = await page.goto(`${BASE_URL}${pth}`, { waitUntil: 'networkidle' });
        adsStatuses.push(`${pth}=${r?.status()}`);
        await auditLayout(page, pth, shot);
    }
    const adsSnap = mon.snapshot();
    record('E2E-P5B-ADS-UI', 'T1', adsStatuses.every((s) => s.endsWith('=200')) && adsSnap.consoleErrors.length === 0 && adsSnap.badResponses.length === 0 ? 'PASS' : 'FAIL', 'All 6 Ads pages return 200 OK with 0 console/HTTP errors', `pages=[${adsStatuses.join(',')}], err=${adsSnap.consoleErrors.length}, badHttp=${adsSnap.badResponses.length}`, adsSnap.badResponses.length ? 'P1' : '-', 'p5b-06-ads-overview.png .. p5b-09-ads-profit.png');

    // Record ৳500 Meta Ad Spend from City Bank (#8) -> verify Finance Dashboard & City Bank balance!
    await page.goto(`${BASE_URL}/ads/record-spend`, { waitUntil: 'networkidle' });
    const spendRes = await inertiaPost(page, '/ads/spend', {
        platform: 'Meta', amount: 500.00, txn_date: '2026-12-26',
        campaign: '[E2E-2026-12-26] Winter Campaign', note: 'E2E Ad Spend Verification', account_id: 8,
    });
    await page.goto(`${BASE_URL}/finance`, { waitUntil: 'networkidle' });
    const finProps = await page.evaluate(() => JSON.parse(document.getElementById('app')?.dataset?.page || '{}').props);
    await page.goto(`${BASE_URL}/finance/accounts`, { waitUntil: 'networkidle' });
    const accProps = await page.evaluate(() => JSON.parse(document.getElementById('app')?.dataset?.page || '{}').props);
    const bankAfter = (accProps?.accounts || []).find((a) => a.id === 8);
    const bankBal = Number(bankAfter?.balance_exact ?? bankAfter?.balance ?? 0);
    const metaAdSpend = Number(finProps?.summary?.metaAdSpend ?? 0);
    record('E2E-P5B-ADS-FIN', 'T1', Boolean(spendRes.flash?.success) && metaAdSpend === 500 && bankBal === 26465.5 ? 'PASS' : 'FAIL', 'Manual Meta Ad Spend (500 from City Bank) posts to Finance Ad Cost=500 and City Bank drops 26965.50 -> 26465.50', `flash=${spendRes.flash?.success || spendRes.flash?.error}, metaAdSpend=${metaAdSpend}, bankBal=${bankBal}`, metaAdSpend !== 500 || bankBal !== 26465.5 ? 'P0' : '-');

    const overflows = visualAudit.filter((v) => v.overflowX > 2);
    await ctx.close();
    console.log('\n=== PHASE 5B SUMMARY ===');
    console.log(JSON.stringify({ overflows, results }, null, 2));
} finally {
    await browser.close();
}
