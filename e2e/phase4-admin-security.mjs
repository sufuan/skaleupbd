import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

const BASE_URL = process.env.E2E_BASE_URL || 'https://simulation.scalenowbd.com';
const SECRETS_PATH = process.env.E2E_SECRETS_PATH || 'C:/Users/Abu Sufian/e2e-secrets.json';
const secrets = JSON.parse(fs.readFileSync(SECRETS_PATH, 'utf8').replace(/^\uFEFF/, ''));
const ADMIN = secrets.simulation_admin;
const SELLER_A = secrets.seller_a;
const SELLER_B = secrets.seller_b;
const outDir = path.resolve(process.cwd(), '../docs/e2e/screenshots/phase4');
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

async function loginRealForm(page, email, password) {
    await page.goto(`${BASE_URL}/admin/login`, { waitUntil: 'networkidle' });
    await page.fill('input#email', email);
    await page.fill('input#password', password);
    await Promise.all([
        page.waitForURL((u) => !u.pathname.includes('/admin/login'), { timeout: 25000 }),
        page.click('button[type="submit"]'),
    ]);
    await page.waitForLoadState('networkidle');
}

async function rawFetch(page, url, method = 'GET', body = null) {
    return page.evaluate(async ({ url, method, body }) => {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
        const headers = { Accept: 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' };
        if (body !== null) headers['Content-Type'] = 'application/json';
        const r = await fetch(url, {
            method, credentials: 'same-origin', redirect: 'manual',
            headers, body: body === null ? undefined : JSON.stringify(body),
        });
        return { status: r.status, type: r.type, url: r.url };
    }, { url, method, body });
}

const browser = await chromium.launch({ headless: true });

try {
    // =========================================================================
    // 1. GUEST ACCESS, SECURITY HEADERS, COOKIE FLAGS, STACK TRACE & /dev-login 404
    // =========================================================================
    const guestCtx = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const headResp = await guestCtx.request.get(`${BASE_URL}/admin/login`, { maxRedirects: 0 });
    const hdrs = headResp.headers();
    const setCookie = hdrs['set-cookie'] || '';
    const hasXfo = Boolean(hdrs['x-frame-options']);
    const hasXcto = String(hdrs['x-content-type-options'] || '').toLowerCase() === 'nosniff';
    const hasRef = Boolean(hdrs['referrer-policy']);
    const cookieSecureHttpOnly = /httponly/i.test(setCookie) && /secure/i.test(setCookie) && /samesite=/i.test(setCookie);
    record('E2E-P4-013', 'T1', hasXfo && hasXcto && hasRef && cookieSecureHttpOnly ? 'PASS' : 'FAIL', 'Security headers (XFO, XCTO=nosniff, Referrer-Policy) and Secure/HttpOnly/SameSite cookies present', `XFO=${hdrs['x-frame-options']}, XCTO=${hdrs['x-content-type-options']}, Ref=${hdrs['referrer-policy']}, HSTS=${hdrs['strict-transport-security'] || 'none'}, cookieOk=${cookieSecureHttpOnly}`, !hasXfo || !hasXcto || !cookieSecureHttpOnly ? 'P1' : '-');

    const guestBlocked = [];
    for (const pth of ['/dashboard', '/orders', '/pos', '/finance', '/admin', '/admin/sellers', '/admin/claims', '/settings']) {
        const r = await guestCtx.request.get(`${BASE_URL}${pth}`, { maxRedirects: 0 });
        guestBlocked.push(`${pth}=${r.status()}`);
    }
    const devAdmin = await guestCtx.request.get(`${BASE_URL}/dev-login/admin`, { maxRedirects: 0 });
    const devSeller = await guestCtx.request.get(`${BASE_URL}/dev-login/seller`, { maxRedirects: 0 });
    const err404 = await guestCtx.request.get(`${BASE_URL}/this-route-does-not-exist-e2e-404`, { maxRedirects: 0 });
    const err404Body = await err404.text();
    const noStackTrace = err404.status() === 404 && !err404Body.includes('Whoops') && !err404Body.includes('vendor/laravel') && !err404Body.includes('APP_KEY');
    const allGuestBlocked = guestBlocked.every((s) => s.endsWith('=302') || s.endsWith('=401') || s.endsWith('=403'));
    record('E2E-P4-006', 'T1', allGuestBlocked && devAdmin.status() === 404 && devSeller.status() === 404 && noStackTrace ? 'PASS' : 'FAIL', 'Guest blocked on all protected routes; /dev-login/* is 404; 404 error page leaks no stack trace', `guest=[${guestBlocked.join(',')}], devLogin=${devAdmin.status()}/${devSeller.status()}, noStackTrace=${noStackTrace}`, !allGuestBlocked || devAdmin.status() !== 404 ? 'P0' : '-');
    await guestCtx.close();

    // =========================================================================
    // 2. SELLER B -> SELLER A CROSS-TENANT IDOR MATRIX (P0 SECURITY CHECK!)
    // =========================================================================
    const bCtx = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const bPage = await bCtx.newPage();
    const bMon = attachMonitors(bPage);
    await loginRealForm(bPage, SELLER_B.email, SELLER_B.password);
    await bPage.waitForTimeout(4000); // wait 4s to confirm ZERO PhoneHost 403 polling loop!
    const bDashSnap = bMon.snapshot();
    const phoneHost403s = bDashSnap.badResponses.filter((r) => r.status === 403 && r.url.includes('call-center'));

    // Check Seller B HTML/Inertia props for secret or "zernio" leak + Payment Gateway hidden!
    const bHtml = await bPage.content();
    const hasZernioLeak = /\bzernio\b/i.test(bHtml);
    const hasSecretLeak = bHtml.includes('APP_KEY') || bHtml.includes('base64:');

    // Cross-tenant IDOR attack against Seller A (Biz 3) IDs!
    const idorTargets = [
        ['GET', '/orders/1'],
        ['GET', '/orders/29/invoice'],
        ['GET', '/orders/29/packing-slip'],
        ['PATCH', '/orders/34', { discount: 99 }],
        ['DELETE', '/orders/34', {}],
        ['POST', '/orders/34/approve', {}],
        ['PATCH', '/inventory/products/1', { name: 'Hacked' }],
        ['DELETE', '/inventory/products/1', {}],
        ['POST', '/inventory/products/1/adjust', { delta: -5 }],
        ['GET', '/purchases/2'],
        ['GET', '/purchases/2/voucher'],
        ['POST', '/purchases/2/pay', { amount: 1, account_id: 3, date: '2026-12-26' }],
        ['GET', '/suppliers/1'],
        ['PATCH', '/finance/accounts/3', { name: 'Hacked Cash' }],
        ['POST', '/finance/transactions/25/void', { reason: 'IDOR void' }],
        ['POST', '/settings/deletion-logs/1/restore', {}],
    ];
    const idorResults = [];
    const idorBreaches = [];
    for (const [m, u, body] of idorTargets) {
        const res = await rawFetch(bPage, u, m, body ?? null);
        idorResults.push(`${m} ${u}=${res.status}`);
        if (res.status !== 403 && res.status !== 404) {
            idorBreaches.push(`${m} ${u}=${res.status}`);
        }
    }
    record('E2E-P4-008', 'T1', idorBreaches.length === 0 ? 'PASS' : 'FAIL', 'Every single cross-tenant Seller B -> Seller A IDOR target (16 endpoints) returns 403 or 404', idorBreaches.length === 0 ? `ALL 16 BLOCKED (${idorResults.slice(0, 6).join(', ')}...)` : `BREACHES: ${idorBreaches.join(', ')}`, idorBreaches.length ? 'P0' : '-');
    record('E2E-P4-016', 'T1', phoneHost403s.length === 0 && !hasZernioLeak && !hasSecretLeak ? 'PASS' : 'FAIL', 'Seller B dashboard has 0 PhoneHost 403 loops, 0 "zernio" leaks, and 0 secret leaks', `phone403=${phoneHost403s.length}, zernioLeak=${hasZernioLeak}, secretLeak=${hasSecretLeak}`, hasSecretLeak ? 'P0' : (hasZernioLeak || phoneHost403s.length ? 'P1' : '-'));

    // Also test malicious SVG upload rejection (E2E-P4-012) on Seller B!
    const svgUpload = await bCtx.request.post(`${BASE_URL}/inventory/products`, {
        headers: {
            Accept: 'application/json',
            'X-CSRF-TOKEN': await bPage.evaluate(() => document.querySelector('meta[name="csrf-token"]')?.content || ''),
            'X-Requested-With': 'XMLHttpRequest',
        },
        multipart: {
            name: 'SVG XSS Test',
            sku: 'E2E-SVG-BAD',
            type: 'single',
            price: '100',
            cost: '50',
            stock_qty: '1',
            image: { name: 'evil.svg', mimeType: 'image/svg+xml', buffer: Buffer.from('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>') },
        },
    });
    record('E2E-P4-012', 'T1', svgUpload.status() === 422 ? 'PASS' : 'FAIL', 'Malicious SVG script upload rejected with 422', `status=${svgUpload.status()}`, svgUpload.status() !== 422 ? 'P1' : '-');
    await bCtx.close();

    // =========================================================================
    // 3. PLATFORM ADMIN CONTROL PANEL + VIEW-AS-SELLER (E2E-P4-001 .. 005)
    // =========================================================================
    const aCtx = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const aPage = await aCtx.newPage();
    const aMon = attachMonitors(aPage);
    await loginRealForm(aPage, ADMIN.email, ADMIN.password);

    aMon.reset();
    const adminPages = [
        ['/admin', 'p4-01-admin-home.png'],
        ['/admin/sellers', 'p4-02-admin-sellers.png'],
        ['/admin/sellers/3', 'p4-03-admin-seller-detail.png'],
        ['/admin/claims', 'p4-04-admin-claims.png'],
        ['/admin/storefronts', 'p4-05-admin-storefronts.png'],
        ['/settings', 'p4-06-admin-settings.png'],
    ];
    const adminStatuses = [];
    for (const [pth, shot] of adminPages) {
        const resp = await aPage.goto(`${BASE_URL}${pth}`, { waitUntil: 'networkidle' });
        adminStatuses.push(`${pth}=${resp?.status()}`);
        await auditLayout(aPage, pth, shot);
    }
    const adminVisSnap = aMon.snapshot();
    const overflows = visualAudit.filter((v) => v.overflowX > 2);
    record('E2E-P4-001', 'T1', adminStatuses.every((s) => s.endsWith('=200')) && adminVisSnap.consoleErrors.length === 0 && adminVisSnap.badResponses.length === 0 && overflows.length === 0 ? 'PASS' : 'FAIL', 'All 6 Platform Admin pages return 200 OK with 0 console/HTTP/overflow errors', `statuses=${adminStatuses.join(', ')}, err=${adminVisSnap.consoleErrors.length}, badHttp=${adminVisSnap.badResponses.length}, overflows=${overflows.length}`, adminVisSnap.badResponses.length ? 'P1' : '-', 'p4-01-admin-home.png .. p4-06-admin-settings.png');

    // View-as-Seller enter (Biz 3 Seller A) -> verify Seller A dashboard loads with View-as banner -> Exit cleanly!
    await aPage.goto(`${BASE_URL}/admin/sellers/3`, { waitUntil: 'networkidle' });
    const enterViewAs = await aPage.evaluate(async () => {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
        const r = await fetch('/admin/view-as/3', {
            method: 'POST', credentials: 'same-origin', redirect: 'follow',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({}),
        });
        return { status: r.status, url: r.url };
    });
    await aPage.goto(`${BASE_URL}/orders`, { waitUntil: 'networkidle' });
    const viewAsProps = await aPage.evaluate(() => JSON.parse(document.getElementById('app')?.dataset?.page || '{}').props);
    const inViewAs = Boolean(viewAsProps?.viewAs?.active || viewAsProps?.viewAs?.business_id === 3 || viewAsProps?.viewAs);
    await auditLayout(aPage, 'admin-view-as-seller-a', 'p4-07-view-as-seller.png');

    const exitViewAs = await aPage.evaluate(async () => {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
        const r = await fetch('/admin/view-as/exit', {
            method: 'POST', credentials: 'same-origin', redirect: 'follow',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({}),
        });
        return { status: r.status, url: r.url };
    });
    record('E2E-P4-002', 'T1', enterViewAs.status < 400 && inViewAs && exitViewAs.status < 400 ? 'PASS' : 'FAIL', 'Admin View-as-Seller enters Shop Alpha cleanly with active viewAs context and exits cleanly', `enter=${enterViewAs.status}, inViewAs=${inViewAs}, exit=${exitViewAs.status}`, !inViewAs ? 'P0' : '-', 'p4-07-view-as-seller.png');

    await aCtx.close();
    console.log('\n=== PHASE 4 SUMMARY ===');
    console.log(JSON.stringify({ idorResults, overflows, results }, null, 2));
} finally {
    await browser.close();
}
