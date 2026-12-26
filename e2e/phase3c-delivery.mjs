import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

const BASE_URL = process.env.E2E_BASE_URL || 'https://simulation.scalenowbd.com';
const SECRETS_PATH = process.env.E2E_SECRETS_PATH || 'C:/Users/Abu Sufian/e2e-secrets.json';
const secrets = JSON.parse(fs.readFileSync(SECRETS_PATH, 'utf8').replace(/^\uFEFF/, ''));
const SELLER_A = secrets.seller_a;
const outDir = path.resolve(process.cwd(), '../docs/e2e/screenshots/phase3c');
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

async function getProps(page) {
    return page.evaluate(() => JSON.parse(document.getElementById('app')?.dataset?.page || '{}').props || null);
}

const browser = await chromium.launch({ headless: true });

try {
    const ctx = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const page = await ctx.newPage();
    const mon = attachMonitors(page);
    await loginRealForm(page, SELLER_A.email, SELLER_A.password);

    // 1. E2E-P3C-003: Send to Courier WITHOUT any courier configured -> clean message, no crash, status stays Processing!
    await page.goto(`${BASE_URL}/delivery/ready`, { waitUntil: 'networkidle' });
    const noCredSend = await inertiaReq(page, '/delivery/32/send', {});
    record('E2E-P3C-003', 'T1', noCredSend.status === 200 && Boolean(noCredSend.flash?.error) ? 'PASS' : 'FAIL', 'Send to Courier with no courier configured returns clean error without crashing', `status=${noCredSend.status}, error=${noCredSend.flash?.error}`, !noCredSend.flash?.error ? 'P1' : '-');

    // 2. Add a Manual Courier (OTHERS) & send OB32 + OB33 via manual booking!
    const addManual = await inertiaReq(page, '/settings/couriers', {
        name: '[E2E-2026-12-26] Manual Rider', courier_type: 'OTHERS', charge_inside_dhaka: 60, charge_outside_dhaka: 120,
    });
    await page.goto(`${BASE_URL}/delivery/ready`, { waitUntil: 'networkidle' });
    const readyProps = await getProps(page);
    const methods = readyProps?.courierMethods || readyProps?.methods || [];
    const manualM = methods.find((m) => String(m.name || m.label || '').includes('Manual Rider'));

    const send32 = manualM ? await inertiaReq(page, '/delivery/32/send', { method_id: manualM.id, cn: 'E2E-CN-032' }) : null;
    const send33 = manualM ? await inertiaReq(page, '/delivery/33/send', { method_id: manualM.id, cn: 'E2E-CN-033' }) : null;
    record('E2E-P3C-004', 'T1', Boolean(addManual.flash?.success) && Boolean(send32?.flash?.success) && Boolean(send33?.flash?.success) ? 'PASS' : 'FAIL', 'Manual courier created and OB32 & OB33 booked/shipped cleanly', `add=${addManual.flash?.success}, methodId=${manualM?.id}, send32=${send32?.flash?.success || send32?.flash?.error}, send33=${send33?.flash?.success || send33?.flash?.error}`, !send32?.flash?.success ? 'P1' : '-');

    // 3. Scan Console: deliver OB32 (by invoice OB32) and return OB33 (by tracking E2E-CN-033)!
    await page.goto(`${BASE_URL}/delivery/scan`, { waitUntil: 'networkidle' });
    const scanDeliver = await page.evaluate(async () => {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
        const r = await fetch('/delivery/scan', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ code: 'OB32', type: 'delivery' }),
        });
        return { status: r.status, json: await r.json().catch(() => null) };
    });
    const scanReturn = await page.evaluate(async () => {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
        const r = await fetch('/delivery/scan', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ code: 'E2E-CN-033', type: 'return', return_tag: 'Customer unreachable' }),
        });
        return { status: r.status, json: await r.json().catch(() => null) };
    });
    record('E2E-P3C-007', 'T1', scanDeliver.status === 200 && scanReturn.status === 200 ? 'PASS' : 'FAIL', 'Scan console delivers OB32 and returns OB33 by tracking ID cleanly', `deliv=${scanDeliver.status} (${JSON.stringify(scanDeliver.json).slice(0, 120)}), ret=${scanReturn.status} (${JSON.stringify(scanReturn.json).slice(0, 120)})`, scanDeliver.status !== 200 ? 'P1' : '-');

    // 4. Entries CSV Export check (check Invoice column & UTF-8 BOM!)
    const entCsvResp = await ctx.request.get(`${BASE_URL}/delivery/entries/export`);
    const entBuf = await entCsvResp.body();
    const entBom = entBuf.length >= 3 && entBuf[0] === 0xef && entBuf[1] === 0xbb && entBuf[2] === 0xbf;
    const entText = entBuf.toString('utf8');
    const hasInvoiceNo = entText.includes('OB32') && entText.includes('OB33');
    record('E2E-P3C-010', 'T2', entCsvResp.status() === 200 && entBom && hasInvoiceNo ? 'PASS' : 'FAIL', 'Courier entries CSV export has UTF-8 BOM and populates Invoice column (OB32, OB33)', `status=${entCsvResp.status()}, bom=${entBom}, hasInvoiceNo=${hasInvoiceNo}, sample=${entText.slice(0, 180)}`, !hasInvoiceNo ? 'P1' : '-');

    // 5. Visual QA across all 5 Delivery pages (Desktop + Mobile 390)
    mon.reset();
    const delPages = [
        ['/delivery/ready', 'p3c-01-ready.png'],
        ['/delivery/parcels', 'p3c-02-parcels.png'],
        ['/delivery/scan', 'p3c-03-scan.png'],
        ['/delivery/ledger', 'p3c-04-ledger.png'],
        ['/delivery/invoice', 'p3c-05-invoice.png'],
    ];
    const delStatuses = [];
    for (const [pth, shot] of delPages) {
        const resp = await page.goto(`${BASE_URL}${pth}`, { waitUntil: 'networkidle' });
        delStatuses.push(`${pth}=${resp?.status()}`);
        await auditLayout(page, pth, shot);
    }
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(`${BASE_URL}/delivery/ready`, { waitUntil: 'networkidle' });
    await auditLayout(page, 'delivery-ready-mobile', 'p3c-06-ready-mobile.png');
    await page.setViewportSize({ width: 1366, height: 768 });

    const visSnap = mon.snapshot();
    const overflows = visualAudit.filter((v) => v.overflowX > 2);
    const all200 = delStatuses.every((s) => s.endsWith('=200'));
    record('E2E-P3C-016', 'T2', all200 && visSnap.consoleErrors.length === 0 && visSnap.badResponses.length === 0 && overflows.length === 0 ? 'PASS' : 'FAIL', 'All 5 Delivery pages render 200 OK with 0 console/HTTP/overflow errors on Desktop & Mobile', `statuses=${delStatuses.join(', ')}, err=${visSnap.consoleErrors.length}, badHttp=${visSnap.badResponses.length}, overflows=${overflows.length}`, !all200 ? 'P1' : '-', 'p3c-01-ready.png .. p3c-06-ready-mobile.png');

    await ctx.close();
    console.log('\n=== PHASE 3C SUMMARY ===');
    console.log(JSON.stringify({ overflows, results }, null, 2));
} finally {
    await browser.close();
}
