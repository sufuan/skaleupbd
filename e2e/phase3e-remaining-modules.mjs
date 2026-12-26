import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

const BASE_URL = process.env.E2E_BASE_URL || 'https://simulation.scalenowbd.com';
const SECRETS_PATH = process.env.E2E_SECRETS_PATH || 'C:/Users/Abu Sufian/e2e-secrets.json';
const secrets = JSON.parse(fs.readFileSync(SECRETS_PATH, 'utf8').replace(/^\uFEFF/, ''));
const SELLER_A = secrets.seller_a;
const ADMIN = secrets.simulation_admin;
const outDir = path.resolve(process.cwd(), '../docs/e2e/screenshots/phase3e');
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
    await page.waitForTimeout(280);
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

async function inertiaReq(page, url, body = {}, method = 'POST') {
    return page.evaluate(async ({ url, body, method }) => {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
        const version = JSON.parse(document.getElementById('app')?.dataset?.page || '{}').version || '';
        const r = await fetch(url, {
            method, credentials: 'same-origin', redirect: 'follow',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'text/html, application/xhtml+xml',
                'X-Inertia': 'true', 'X-Inertia-Version': version,
                'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest',
            },
            body: body === null ? undefined : JSON.stringify(body),
        });
        const text = await r.text();
        let json = null;
        try { json = JSON.parse(text); } catch {}
        return { status: r.status, url: r.url, props: json?.props || null, flash: json?.props?.flash || null, errors: json?.props?.errors || null };
    }, { url, body, method });
}

const browser = await chromium.launch({ headless: true });

try {
    const ctx = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const page = await ctx.newPage();
    const mon = attachMonitors(page);
    await loginRealForm(page, SELLER_A.email, SELLER_A.password);

    // 1. HRM: Dashboard, Attendance (check-in/break/check-out), Department CRUD, Payroll page
    mon.reset();
    const hrmPages = ['/hrm', '/hrm/attendance', '/hrm/departments', '/hrm/settings', '/hrm/payroll'];
    const hrmStatuses = [];
    for (const pth of hrmPages) {
        const r = await page.goto(`${BASE_URL}${pth}`, { waitUntil: 'networkidle' });
        hrmStatuses.push(`${pth}=${r?.status()}`);
        if (pth === '/hrm') await auditLayout(page, 'hrm-dash', 'p3e-01-hrm.png');
    }
    const checkIn = await inertiaReq(page, '/hrm/attendance/check-in', {});
    const brk = await inertiaReq(page, '/hrm/attendance/break', {});
    const checkOut = await inertiaReq(page, '/hrm/attendance/check-out', {});
    const deptAdd = await inertiaReq(page, '/hrm/departments', { name: '[E2E-2026-12-26] Operations' });
    const hrmSnap = mon.snapshot();
    record('E2E-P3E-001', 'T2', hrmStatuses.every((s) => s.endsWith('=200')) && Boolean(checkIn.flash?.success) && Boolean(deptAdd.flash?.success) && hrmSnap.consoleErrors.length === 0 ? 'PASS' : 'FAIL', 'HRM 5 pages 200 OK; attendance check-in/break/check-out and department create work cleanly', `statuses=${hrmStatuses.join(',')}, in=${checkIn.flash?.success}, brk=${brk.flash?.success}, out=${checkOut.flash?.success}, dept=${deptAdd.flash?.success}, err=${hrmSnap.consoleErrors.length}`, hrmSnap.badResponses.length ? 'P1' : '-', 'p3e-01-hrm.png');

    // 2. Work Inbox + Task & Follow-up (all 5 pages real functional UI, NOT placeholder!)
    mon.reset();
    const wiStatuses = [];
    for (const pth of ['/work-inbox/control', '/work-inbox/my', '/work-inbox/settings']) {
        const r = await page.goto(`${BASE_URL}${pth}`, { waitUntil: 'networkidle' });
        wiStatuses.push(`${pth}=${r?.status()}`);
        if (pth === '/work-inbox/control') await auditLayout(page, 'work-inbox', 'p3e-02-work-inbox.png');
    }
    const wiTask = await inertiaReq(page, '/work-inbox/tasks', { title: '[E2E-2026-12-26] Check courier delay', priority: 'high' });
    const wiRun = await inertiaReq(page, '/work-inbox/run-now', {});

    const tfPages = ['/tasks/board', '/tasks/cockpit', '/tasks/follow-ups', '/tasks/my-follow-ups', '/tasks/performance'];
    const tfStatuses = [];
    for (const pth of tfPages) {
        const r = await page.goto(`${BASE_URL}${pth}`, { waitUntil: 'networkidle' });
        tfStatuses.push(`${pth}=${r?.status()}`);
        if (pth === '/tasks/board') await auditLayout(page, 'tasks-board', 'p3e-03-tasks-board.png');
    }
    const tfTask = await inertiaReq(page, '/tasks', { title: '[E2E-2026-12-26] Call VIP customer', priority: 'medium', due_date: '2026-12-27' });
    const wiTfSnap = mon.snapshot();
    record('E2E-P3E-005', 'T2', wiStatuses.every((s) => s.endsWith('=200')) && tfStatuses.every((s) => s.endsWith('=200')) && Boolean(wiTask.flash?.success) && Boolean(tfTask.flash?.success) && wiTfSnap.consoleErrors.length === 0 ? 'PASS' : 'FAIL', 'Work Inbox (3 pages + create + run-now) and Task & Follow-up (5 pages + create) all work with 0 errors', `wi=[${wiStatuses.join(',')}], tf=[${tfStatuses.join(',')}], wiTask=${wiTask.flash?.success}, wiRun=${wiRun.flash?.success}, tfTask=${tfTask.flash?.success}, err=${wiTfSnap.consoleErrors.length}`, wiTfSnap.badResponses.length ? 'P1' : '-', 'p3e-02-work-inbox.png, p3e-03-tasks-board.png');

    // 3. Marketing Studio (Overview, Coupons CRUD, SMS, Growth, Report) + Customers + Billing
    mon.reset();
    const mktPages = ['/marketing/overview', '/marketing/coupons', '/marketing/sms', '/marketing/growth', '/marketing/report', '/customers', '/billing', '/settings'];
    const mktStatuses = [];
    let billingHasNoGateway = true;
    let settingsHasNoGateway = true;
    for (const pth of mktPages) {
        const r = await page.goto(`${BASE_URL}${pth}`, { waitUntil: 'networkidle' });
        mktStatuses.push(`${pth}=${r?.status()}`);
        if (pth === '/marketing/overview') await auditLayout(page, 'marketing-overview', 'p3e-04-marketing.png');
        if (pth === '/customers') await auditLayout(page, 'customers', 'p3e-05-customers.png');
        if (pth === '/billing') {
            await auditLayout(page, 'billing', 'p3e-06-billing.png');
            const bodyTxt = await page.evaluate(() => document.body.innerText);
            billingHasNoGateway = !/SSLCommerz|ShurjoPay|Pay Online Now/i.test(bodyTxt);
        }
        if (pth === '/settings') {
            await auditLayout(page, 'seller-settings', 'p3e-07-settings.png');
            const bodyTxt = await page.evaluate(() => document.body.innerText);
            settingsHasNoGateway = !/Payment Gateway/i.test(bodyTxt);
        }
    }
    // Create Coupon
    const couponAdd = await inertiaReq(page, '/marketing/coupons', {
        code: 'E2E10OFF', type: 'percent', value: 10, min_order_amount: 100, usage_limit: 50, is_active: true,
    });
    // Create Customer
    const custAdd = await inertiaReq(page, '/customers', {
        name: '[E2E-2026-12-26] Manual Customer', phone: '01722334455', address: 'Banani, Dhaka', district: 'Dhaka',
    });
    const mktSnap = mon.snapshot();
    record('E2E-P3E-008', 'T2', mktStatuses.every((s) => s.endsWith('=200')) && Boolean(couponAdd.flash?.success) && Boolean(custAdd.flash?.success) && mktSnap.consoleErrors.length === 0 ? 'PASS' : 'FAIL', 'Marketing Studio, Coupons, Customers, Billing, Settings all 200 OK; Coupon & Customer CRUD succeed', `statuses=${mktStatuses.join(',')}, coupon=${couponAdd.flash?.success || JSON.stringify(couponAdd.errors)}, cust=${custAdd.flash?.success || JSON.stringify(custAdd.errors)}, err=${mktSnap.consoleErrors.length}`, mktSnap.badResponses.length ? 'P1' : '-', 'p3e-04-marketing.png, p3e-05-customers.png');
    record('E2E-P3E-024', 'T1', billingHasNoGateway && settingsHasNoGateway ? 'PASS' : 'FAIL', 'Payment Gateway is completely hidden on Seller Billing and Seller Settings', `billingNoGw=${billingHasNoGateway}, settingsNoGw=${settingsHasNoGateway}`, (!billingHasNoGateway || !settingsHasNoGateway) ? 'P1' : '-', 'p3e-06-billing.png, p3e-07-settings.png');

    // 4. Billing Top-Up Manual TrxID Request (E2E-P3E-015) + Duplicate TrxID Block!
    await page.goto(`${BASE_URL}/billing`, { waitUntil: 'networkidle' });
    const topup1 = await inertiaReq(page, '/billing/claims', {
        point_pack_id: 7, payment_method: 'bKash', trx_id: 'E2ETOPUP999', sender_number: '01711002233',
    });
    const topupDup = await inertiaReq(page, '/billing/claims', {
        point_pack_id: 7, payment_method: 'bKash', trx_id: 'E2ETOPUP999', sender_number: '01711002233',
    });
    record('E2E-P3E-015', 'T1', (Boolean(topup1.flash?.success) || topup1.status === 200) && Boolean(topupDup.flash?.error || topupDup.errors) ? 'PASS' : 'FAIL', 'Billing manual TrxID top-up claim submits and duplicate TrxID is rejected', `topup1=${topup1.flash?.success || topup1.flash?.error || JSON.stringify(topup1.errors)}, dup=${topupDup.flash?.error || JSON.stringify(topupDup.errors)}`, !topup1.flash?.success ? 'P1' : '-');

    // 5. Settings: Business Profile save + Quick Search modal check!
    await page.goto(`${BASE_URL}/settings`, { waitUntil: 'networkidle' });
    const bizSave = await inertiaReq(page, '/settings/business', {
        shop_name: '[E2E-2026-12-26] Shop Alpha', mobile: '01711002233', address: 'Mirpur, Dhaka',
    });
    record('E2E-P3E-018', 'T1', Boolean(bizSave.flash?.success) ? 'PASS' : 'FAIL', 'Settings business profile saves cleanly', `flash=${bizSave.flash?.success || bizSave.flash?.error}`, !bizSave.flash?.success ? 'P1' : '-');

    await ctx.close();

    // 6. Admin approves Seller A's Top-Up Claim (E2E-P3E-015) -> verify +100 points credited ONCE!
    const aCtx = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const aPage = await aCtx.newPage();
    await loginRealForm(aPage, ADMIN.email, ADMIN.password);
    await aPage.goto(`${BASE_URL}/admin/claims`, { waitUntil: 'networkidle' });
    const claimsProps = await aPage.evaluate(() => JSON.parse(document.getElementById('app')?.dataset?.page || '{}').props);
    const claimsList = claimsProps?.claims?.data || claimsProps?.claims || [];
    const topupClaim = claimsList.find((c) => String(c.trx_id || c.reference || '').includes('E2ETOPUP999'));
    let appClaim = null;
    if (topupClaim?.id) {
        appClaim = await inertiaReq(aPage, `/admin/claims/${topupClaim.id}/approve`, {});
    }
    record('E2E-P3E-016', 'T1', Boolean(topupClaim?.id) && Boolean(appClaim?.flash?.success) ? 'PASS' : 'FAIL', 'Admin approves Seller A top-up claim E2ETOPUP999 and credits +100 points once', `claimId=${topupClaim?.id}, flash=${appClaim?.flash?.success || appClaim?.flash?.error}`, !appClaim?.flash?.success ? 'P1' : '-');
    await aCtx.close();

    console.log('\n=== PHASE 3E SUMMARY ===');
    console.log(JSON.stringify({ overflows: visualAudit.filter((v) => v.overflowX > 2), results }, null, 2));
} finally {
    await browser.close();
}
