import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { ScalenowOracle } from './oracle.mjs';

const BASE_URL = process.env.E2E_BASE_URL || 'https://simulation.scalenowbd.com';
const SF_PORT = Number(process.env.E2E_SF_PORT || 8799);
const SECRETS_PATH = process.env.E2E_SECRETS_PATH || 'C:/Users/Abu Sufian/e2e-secrets.json';
const INIT_PATH = process.env.E2E_P2_INIT_JSON;
const secrets = JSON.parse(fs.readFileSync(SECRETS_PATH, 'utf8').replace(/^\uFEFF/, ''));
const stateA = JSON.parse(fs.readFileSync(INIT_PATH, 'utf8').replace(/^\uFEFF/, ''));

const ADMIN = secrets.simulation_admin;
const SELLER_A = secrets.seller_a;
const SELLER_B = secrets.seller_b;

const SF_ALPHA_URL = `http://${SELLER_A.subdomain}.scalenowbd.com:${SF_PORT}`;
const SF_BETA_URL = `http://${SELLER_B.subdomain}.scalenowbd.com:${SF_PORT}`;
const SF_UNKNOWN_URL = `http://unknown-e2e-shop.scalenowbd.com:${SF_PORT}`;

const outDir = path.resolve(process.cwd(), '../docs/e2e/screenshots/phase2');
fs.mkdirSync(outDir, { recursive: true });

const results = [];
const visualAudit = [];

function record(id, tier, status, expected, actual, severity = '-', evidence = '') {
    results.push({ id, tier, status, expected, actual, severity, evidence });
    console.log(`[${status}] ${id} (${tier}): ${actual}`);
}

async function auditLayout(page, label, screenshotName) {
    await page.waitForTimeout(350);
    const metrics = await page.evaluate(() => {
        const docEl = document.documentElement;
        const body = document.body;
        const overflowX = Math.max(docEl.scrollWidth, body ? body.scrollWidth : 0) - window.innerWidth;
        const brokenImgs = Array.from(document.querySelectorAll('img'))
            .filter((img) => img.offsetParent !== null && (!img.complete || img.naturalWidth === 0))
            .map((img) => img.getAttribute('src') || '(no-src)');
        return { url: window.location.href, viewport: { w: window.innerWidth, h: window.innerHeight }, overflowX, brokenImgs };
    });
    if (screenshotName) {
        await page.screenshot({ path: path.join(outDir, screenshotName), fullPage: true });
    }
    visualAudit.push({ label, screenshot: screenshotName || null, ...metrics });
    return metrics;
}

async function loginRealForm(page, email, password) {
    await page.goto(`${BASE_URL}/admin/login`, { waitUntil: 'networkidle' });
    await page.fill('input#email', email);
    await page.fill('input#password', password);
    await Promise.all([
        page.waitForURL((u) => !u.pathname.includes('/admin/login'), { timeout: 20000 }),
        page.click('button[type="submit"]'),
    ]);
    await page.waitForLoadState('networkidle');
}

const browser = await chromium.launch({
    headless: true,
    args: [
        `--host-resolver-rules=MAP ${SELLER_A.subdomain}.scalenowbd.com 127.0.0.1, MAP ${SELLER_B.subdomain}.scalenowbd.com 127.0.0.1, MAP unknown-e2e-shop.scalenowbd.com 127.0.0.1`,
    ],
});

try {
    const oracleA = new ScalenowOracle({ pointsPerOrder: 1 });
    oracleA.packApproved({ credits: 100, validityType: 'monthly', note: 'Starter pack' });
    oracleA.deductOrderPoint('OB1');

    const guestCtx = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const gPage = await guestCtx.newPage();
    let xssAlertOnPublic = false;
    gPage.on('dialog', async (d) => { xssAlertOnPublic = true; await d.dismiss(); });

    // 1. E2E-P2-011: Replay OB1's exact idempotency_key -> must return existing success page (0 duplicates!)
    await gPage.goto(`${SF_ALPHA_URL}/p/${stateA.panjabi.id}`, { waitUntil: 'networkidle' });
    const replayStatus = await gPage.evaluate(async ({ prodId, idem }) => {
        const token = document.querySelector('input[name="_token"]')?.value || '';
        const fd = new URLSearchParams({
            _token: token,
            idem,
            product_id: String(prodId),
            qty: '2',
            customer_name: '[E2E-2026-12-26] Replay Attempt',
            customer_phone: '01733445566',
            customer_address: 'House 42, Road 9, Uttara Sector 7, Dhaka',
            district: 'Dhaka',
        });
        const r = await fetch('/order', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: fd.toString() });
        return { status: r.status, url: r.url };
    }, { prodId: stateA.panjabi.id, idem: stateA.order1.idempotency_key });
    record(
        'E2E-P2-011', 'T1',
        Boolean(stateA.order1.idempotency_key) && replayStatus.url.includes(`/order-success/${stateA.order1.invoice_no}`) ? 'PASS' : 'FAIL',
        'Idempotency key stored & replaying same idem key returns existing OB1 success page',
        `idemLen=${String(stateA.order1.idempotency_key || '').length}, replayUrl=${replayStatus.url}`,
        !replayStatus.url.includes(`/order-success/${stateA.order1.invoice_no}`) ? 'P0' : '-'
    );

    // 2. E2E-P2-016: success_token valid=200, missing=404, wrong=404
    const validRes = await gPage.goto(`${SF_ALPHA_URL}/order-success/${stateA.order1.invoice_no}?t=${stateA.order1.success_token}`, { waitUntil: 'networkidle' });
    const noTokRes = await gPage.goto(`${SF_ALPHA_URL}/order-success/${stateA.order1.invoice_no}`, { waitUntil: 'domcontentloaded' });
    const badTokRes = await gPage.goto(`${SF_ALPHA_URL}/order-success/${stateA.order1.invoice_no}?t=invalidtoken999`, { waitUntil: 'domcontentloaded' });
    record(
        'E2E-P2-016', 'T1',
        validRes?.status() === 200 && noTokRes?.status() === 404 && badTokRes?.status() === 404 ? 'PASS' : 'FAIL',
        'Order success page returns 200 with valid token, 404 with missing or wrong token',
        `valid=${validRes?.status()}, missing=${noTokRes?.status()}, wrong=${badTokRes?.status()}`,
        noTokRes?.status() !== 404 || badTokRes?.status() !== 404 ? 'P0' : '-'
    );

    // 3. E2E-P2-014..015: Place 2nd storefront order with XSS payload + Variant Red/M
    await gPage.goto(`${SF_ALPHA_URL}/p/${stateA.polo.id}`, { waitUntil: 'networkidle' });
    await gPage.fill('input[name="customer_name"]', '[E2E-2026-12-26] XSS <img src=x onerror=alert(1)>');
    await gPage.fill('input[name="customer_phone"]', '01844556677');
    await gPage.fill('textarea[name="customer_address"]', 'House 7, <script>alert(2)</script> Agrabad, Chattogram');
    await gPage.selectOption('select[name="variant_id"]', String(stateA.redM.id));
    await gPage.selectOption('select[name="district"]', 'Chattogram');
    await Promise.all([
        gPage.waitForURL((u) => u.pathname.includes('/order-success/'), { timeout: 20000 }),
        gPage.locator('.sf-order-form button[type="submit"]').first().click(),
    ]);
    await gPage.waitForLoadState('networkidle');
    const order2InvoiceMatch = gPage.url().match(/\/order-success\/([^/?]+)/);
    const order2Invoice = order2InvoiceMatch ? order2InvoiceMatch[1] : 'OB2';
    await auditLayout(gPage, 'sf-order-success-xss', 'p2-14-order-success-xss.png');
    oracleA.deductOrderPoint(order2Invoice);

    // Check Seller A side: Orders list, Order detail, Invoice, Packing Slip, CSV export!
    const sellerACtx = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const pageA = await sellerACtx.newPage();
    let xssAlertOnSeller = false;
    pageA.on('dialog', async (d) => { xssAlertOnSeller = true; await d.dismiss(); });
    await loginRealForm(pageA, SELLER_A.email, SELLER_A.password);

    await pageA.goto(`${BASE_URL}/orders`, { waitUntil: 'networkidle' });
    await auditLayout(pageA, 'seller-a-orders-list', 'p2-18-seller-orders.png');
    const order2Href = await pageA.locator(`a[href*="/orders/"]`).filter({ hasText: order2Invoice }).first().getAttribute('href').catch(() => null);
    let invStatus = 0;
    let slipStatus = 0;
    if (order2Href) {
        const order2Url = order2Href.startsWith('http') ? order2Href : `${BASE_URL}${order2Href}`;
        await pageA.goto(order2Url, { waitUntil: 'networkidle' });
        await auditLayout(pageA, 'seller-a-order-detail', 'p2-18-seller-order-detail.png');
        const mId = order2Url.match(/\/orders\/(\d+)/);
        if (mId) {
            const invRes = await pageA.goto(`${BASE_URL}/orders/${mId[1]}/invoice`, { waitUntil: 'networkidle' });
            invStatus = invRes?.status() || 0;
            const slipRes = await pageA.goto(`${BASE_URL}/orders/${mId[1]}/packing-slip`, { waitUntil: 'networkidle' });
            slipStatus = slipRes?.status() || 0;
        }
    }
    const csvRes = await sellerACtx.request.get(`${BASE_URL}/orders/export`);
    const csvText = await csvRes.text();

    record('E2E-P2-014', 'T1', !xssAlertOnPublic && !xssAlertOnSeller ? 'PASS' : 'FAIL', 'XSS payload never executes on public success, seller orders, detail, invoice, or packing slip', `xssPublic=${xssAlertOnPublic}, xssSeller=${xssAlertOnSeller}, order2Href=${order2Href}, invoice=${invStatus}, slip=${slipStatus}`, xssAlertOnPublic || xssAlertOnSeller ? 'P0' : '-', 'p2-14-order-success-xss.png, p2-18-seller-orders.png, p2-18-seller-order-detail.png');
    record('E2E-P2-015', 'T1', csvRes.status() === 200 && csvText.includes(stateA.order1.invoice_no) && csvText.includes(order2Invoice) ? 'PASS' : 'FAIL', 'Orders CSV export succeeds with both storefront orders', `csvStatus=${csvRes.status()}, hasInv1=${csvText.includes(stateA.order1.invoice_no)}, hasInv2=${csvText.includes(order2Invoice)}`, csvRes.status() !== 200 ? 'P1' : '-');
    record('E2E-P2-017', 'T2', 'NOT-TESTED', 'Public order tracking lookup by invoice + phone', 'Public storefront uses token-gated /order-success/{invoice}?t=... (verified in E2E-P2-016); no separate public /track form exists', '-');

    // 4. E2E-P2-024: Unknown host 404
    const unkRes = await gPage.goto(`${SF_UNKNOWN_URL}/`, { waitUntil: 'domcontentloaded' });
    await auditLayout(gPage, 'sf-unknown-404', 'p2-24-unknown-404.png');
    record('E2E-P2-024', 'T2', unkRes?.status() === 404 ? 'PASS' : 'FAIL', 'Unknown subdomain returns branded 404', `status=${unkRes?.status()}`, unkRes?.status() !== 404 ? 'P0' : '-', 'p2-24-unknown-404.png');

    // 5. E2E-P2-022: Unpublish Seller B -> closes -> Re-publish Seller B -> 200
    const sellerBCtx = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const pageB = await sellerBCtx.newPage();
    await loginRealForm(pageB, SELLER_B.email, SELLER_B.password);
    await pageB.goto(`${BASE_URL}/storefront`, { waitUntil: 'networkidle' });
    const xsrfB = await pageB.evaluate(() => {
        const m = document.cookie.match(/XSRF-TOKEN=([^;]+)/);
        return m ? decodeURIComponent(m[1]) : '';
    });
    await pageB.evaluate(async ({ xsrf }) => {
        await fetch('/storefront/unpublish', { method: 'POST', credentials: 'same-origin', headers: { 'X-XSRF-TOKEN': xsrf, 'X-Requested-With': 'XMLHttpRequest' } });
    }, { xsrf: xsrfB });
    const unpubRes = await gPage.goto(`${SF_BETA_URL}/`, { waitUntil: 'domcontentloaded' });
    const unpubText = await gPage.evaluate(() => document.body.innerText);
    await pageB.evaluate(async ({ xsrf }) => {
        await fetch('/storefront/publish', { method: 'POST', credentials: 'same-origin', headers: { 'X-XSRF-TOKEN': xsrf, 'X-Requested-With': 'XMLHttpRequest' } });
    }, { xsrf: xsrfB });
    const repubRes = await gPage.goto(`${SF_BETA_URL}/`, { waitUntil: 'domcontentloaded' });
    record('E2E-P2-022', 'T2', (unpubRes?.status() === 404 || unpubRes?.status() === 503 || /unavailable|বন্ধ|পাওয়া যায়নি|প্রস্তুত|খোলা নেই/i.test(unpubText)) && repubRes?.status() === 200 ? 'PASS' : 'FAIL', 'Unpublished draft storefront closes cleanly and re-publish restores 200', `unpubStatus=${unpubRes?.status()}, unpubSnippet="${unpubText.replace(/\s+/g, ' ').slice(0, 70)}", repubStatus=${repubRes?.status()}`, repubRes?.status() !== 200 ? 'P1' : '-');

    // 6. E2E-P2-023: Admin takedown Seller B -> closes -> Admin restore -> 200
    const adminCtx = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const adminPage = await adminCtx.newPage();
    await loginRealForm(adminPage, ADMIN.email, ADMIN.password);
    await adminPage.goto(`${BASE_URL}/admin/storefronts`, { waitUntil: 'networkidle' });
    const xsrfAdm = await adminPage.evaluate(() => {
        const m = document.cookie.match(/XSRF-TOKEN=([^;]+)/);
        return m ? decodeURIComponent(m[1]) : '';
    });
    await adminPage.evaluate(async ({ xsrf, sfId }) => {
        await fetch(`/admin/storefronts/${sfId}/takedown`, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-XSRF-TOKEN': xsrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ reason: 'Temporary E2E takedown check' }),
        });
    }, { xsrf: xsrfAdm, sfId: stateA.sfBetaId });
    const tdRes = await gPage.goto(`${SF_BETA_URL}/`, { waitUntil: 'domcontentloaded' });
    const tdText = await gPage.evaluate(() => document.body.innerText);
    await adminPage.evaluate(async ({ xsrf, sfId }) => {
        await fetch(`/admin/storefronts/${sfId}/restore`, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-XSRF-TOKEN': xsrf, 'X-Requested-With': 'XMLHttpRequest' },
        });
    }, { xsrf: xsrfAdm, sfId: stateA.sfBetaId });
    const restRes = await gPage.goto(`${SF_BETA_URL}/`, { waitUntil: 'domcontentloaded' });
    record('E2E-P2-023', 'T2', (tdRes?.status() === 404 || tdRes?.status() === 503 || /unavailable|বন্ধ|পাওয়া যায়নি|স্থগিত|খোলা নেই/i.test(tdText)) && restRes?.status() === 200 ? 'PASS' : 'FAIL', 'Admin takedown closes storefront publicly and Restore reopens 200', `tdStatus=${tdRes?.status()}, tdSnippet="${tdText.replace(/\s+/g, ' ').slice(0, 70)}", restStatus=${restRes?.status()}`, restRes?.status() !== 200 ? 'P1' : '-');

    await adminCtx.close();
    await sellerBCtx.close();
    await sellerACtx.close();
    await guestCtx.close();

    console.log('\n=== PHASE 2 PART 2 BROWSER SUMMARY ===');
    console.log(JSON.stringify({
        oracleExpectedPoints: oracleA.pointsBalance,
        overflowIssues: visualAudit.filter((v) => v.overflowX > 2),
        brokenImageIssues: visualAudit.filter((v) => v.brokenImgs.length > 0),
        results,
    }, null, 2));
} finally {
    await browser.close();
}
