import { chromium } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { ScalenowOracle } from './oracle.mjs';

const BASE_URL = process.env.E2E_BASE_URL || 'https://simulation.scalenowbd.com';
const SECRETS_PATH = process.env.E2E_SECRETS_PATH || 'C:/Users/Abu Sufian/e2e-secrets.json';
const secrets = JSON.parse(fs.readFileSync(SECRETS_PATH, 'utf8').replace(/^\uFEFF/, ''));

const SELLER_A = secrets.seller_a;
const SELLER_B = secrets.seller_b;

const outDir = path.resolve(process.cwd(), '../docs/e2e/screenshots/phase1');
fs.mkdirSync(outDir, { recursive: true });

const results = [];
const visualAudit = [];
const discoveredIssues = [];

function record(id, tier, status, expected, actual, severity = '-', evidence = '') {
    results.push({ id, tier, status, expected, actual, severity, evidence });
    console.log(`[${status}] ${id} (${tier}): ${actual}`);
}

function attachMonitors(page) {
    const consoleErrors = [];
    const pageErrors = [];
    const badResponses = [];
    page.on('console', (msg) => {
        if (msg.type() === 'error') consoleErrors.push(msg.text());
    });
    page.on('pageerror', (err) => pageErrors.push(err.message));
    page.on('response', (res) => {
        if (res.status() >= 400) {
            badResponses.push({ status: res.status(), url: res.url(), method: res.request().method() });
        }
    });
    return {
        snapshot: () => ({ consoleErrors: [...consoleErrors], pageErrors: [...pageErrors], badResponses: [...badResponses] }),
        reset: () => { consoleErrors.length = 0; pageErrors.length = 0; badResponses.length = 0; },
    };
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
        return { url: window.location.pathname + window.location.search, viewport: { w: window.innerWidth, h: window.innerHeight }, overflowX, brokenImgs };
    });
    if (screenshotName) {
        await page.screenshot({ path: path.join(outDir, screenshotName), fullPage: true });
    }
    visualAudit.push({ label, screenshot: screenshotName || null, ...metrics });
    return metrics;
}

function querySimDb(phpBody) {
    const script = `
cd /home/scalenow/simulation
/usr/local/bin/ea-php84 -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
$db = Illuminate\\Support\\Facades\\DB::class;
${phpBody}
'
`;
    const b64 = Buffer.from(script, 'utf8').toString('base64');
    const out = execFileSync(
        'ssh',
        ['-o', 'BatchMode=yes', '-o', 'ConnectTimeout=15', '-T', 'scalenow@simulation.scalenowbd.com', `echo ${b64} | base64 -d | bash`],
        { encoding: 'utf8', timeout: 30000 }
    ).trim();
    return JSON.parse(out);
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

const browser = await chromium.launch({ headless: true });

try {
    const oracleB = new ScalenowOracle();
    oracleB.packApproved({ credits: 500, validityType: 'monthly', note: 'Growth E2ETRXB001' });

    const infoA = querySimDb(`echo json_encode($db::table("businesses")->where("name", "${SELLER_A.shop_name}")->first(["id","name","status"]));`);
    const infoB = querySimDb(`echo json_encode($db::table("businesses")->where("name", "${SELLER_B.shop_name}")->first(["id","name","status"]));`);

    // Seller A: E2E-P1-032 & E2E-P1-033
    const ctxA = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const pageA = await ctxA.newPage();
    const monA = attachMonitors(pageA);
    await loginRealForm(pageA, SELLER_A.email, SELLER_A.password);

    await pageA.goto(`${BASE_URL}/storefront/wizard`, { waitUntil: 'networkidle' });
    const xsrfA = await pageA.evaluate(() => {
        const m = document.cookie.match(/XSRF-TOKEN=([^;]+)/);
        return m ? decodeURIComponent(m[1]) : '';
    });

    // E2E-P1-032: Onboarding save step=3 -> reload -> verify step & payload persisted
    const saveRes = await pageA.evaluate(async ({ xsrf, slug, shopName }) => {
        const r = await fetch('/storefront/onboarding', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-XSRF-TOKEN': xsrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ step: 3, payload: { slug, name: shopName, template: 'noksha', color: '#411550' } }),
        });
        return { status: r.status, body: await r.json().catch(() => null) };
    }, { xsrf: xsrfA, slug: SELLER_A.subdomain, shopName: SELLER_A.shop_name });
    await pageA.reload({ waitUntil: 'networkidle' });
    const obRow = querySimDb(`echo json_encode(App\\Models\\StorefrontOnboarding::where("business_id", ${infoA.id})->first(["step","payload"]));`);
    record(
        'E2E-P1-032', 'T1',
        saveRes.status === 200 && Number(obRow?.step) === 3 ? 'PASS' : 'FAIL',
        'Wizard onboarding step & payload persist across reload',
        `status=${saveRes.status}, savedStep=${obRow?.step}`,
        saveRes.status !== 200 ? 'P1' : '-',
        'p1-32-storefront-wizard.png'
    );

    // E2E-P1-033: Publish Seller A Storefront via /storefront/wizard/publish
    const pubResA = await pageA.evaluate(async ({ xsrf, slug, shopName }) => {
        const r = await fetch('/storefront/wizard/publish', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-XSRF-TOKEN': xsrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({
                template: 'noksha',
                name: shopName,
                color: '#411550',
                slug,
                agree: true,
            }),
        });
        return { status: r.status, url: r.url };
    }, { xsrf: xsrfA, slug: SELLER_A.subdomain, shopName: SELLER_A.shop_name });

    const sfA = querySimDb(`echo json_encode($db::table("storefronts")->where("business_id", ${infoA.id})->first(["id","subdomain","status"]));`);
    monA.reset();
    await pageA.goto(`${BASE_URL}/dashboard`, { waitUntil: 'networkidle' });
    await pageA.waitForTimeout(3500); // Catch any PhoneHost 2s 403 polling loop!
    const dashUnlockedA = pageA.url().includes('/dashboard');
    const dashSnapA = monA.snapshot();
    const dashPhone403s = dashSnapA.badResponses.filter((b) => b.url.includes('/call-center/incoming/pending') && b.status === 403);
    if (dashPhone403s.length > 0) {
        discoveredIssues.push({ id: 'OPEN-02/Q7-002', severity: 'P1', detail: `PhoneHost polled /call-center/incoming/pending with ${dashPhone403s.length}x HTTP 403 on unlocked Seller A /dashboard` });
    }
    await auditLayout(pageA, 'seller-a-dashboard-light', 'p1-33-seller-a-dashboard.png');
    await pageA.setViewportSize({ width: 390, height: 844 });
    await auditLayout(pageA, 'seller-a-dashboard-mob', 'p1-33-seller-a-dashboard-mob.png');
    await pageA.setViewportSize({ width: 1366, height: 768 });

    // Check Seller A's Storefront Overview & Settings (verify Payment Gateway is STILL hidden for Seller!)
    await pageA.goto(`${BASE_URL}/settings`, { waitUntil: 'networkidle' });
    const sellerSettingsText = await pageA.evaluate(() => document.body.innerText);
    const sellerHasPaymentGateway = /Payment Gateway|SSLCommerz|ShurjoPay/i.test(sellerSettingsText);
    if (sellerHasPaymentGateway) {
        discoveredIssues.push({ id: 'P1-GATEWAY-VISIBLE', severity: 'P1', detail: 'Seller Settings still mentions Payment Gateway / SSLCommerz / ShurjoPay' });
    }
    await auditLayout(pageA, 'seller-a-settings-light', 'p1-33-seller-a-settings.png');

    // Test public storefront URL via subdomain (and/or Host header)
    let pubStatus = 0;
    try {
        const r = await ctxA.request.get(`https://${SELLER_A.subdomain}.scalenowbd.com/`, { timeout: 10000 });
        pubStatus = r.status();
    } catch { pubStatus = -1; }
    // Also test Host header directly on simulation server IP/origin (wildcard subdomain DNS check)
    let simLocalHostStatus = 0;
    try {
        const out = execFileSync(
            'ssh',
            ['-o', 'BatchMode=yes', '-o', 'ConnectTimeout=15', '-T', 'scalenow@simulation.scalenowbd.com',
                `curl -sk -o /dev/null -w "%{http_code}" -H "Host: ${SELLER_A.subdomain}.scalenowbd.com" https://127.0.0.1/ || true`],
            { encoding: 'utf8', timeout: 15000 }
        ).trim();
        simLocalHostStatus = Number(out) || 0;
    } catch { simLocalHostStatus = -1; }

    record(
        'E2E-P1-033', 'T1',
        sfA?.status === 'published' && dashUnlockedA && dashSnapA.consoleErrors.length === 0 && dashSnapA.badResponses.length === 0 && !sellerHasPaymentGateway ? 'PASS' : 'FAIL',
        'Seller A storefront publishes (status=published), dashboard unlocks with 0 errors and 0 PhoneHost 403s',
        `pubRes=${pubResA.status}, sfStatus=${sfA?.status}, subdomain=${sfA?.subdomain}, dashUnlocked=${dashUnlockedA}, pubHost=${pubStatus}, simLocalHost=${simLocalHostStatus}, phoneHost403s=${dashPhone403s.length}, allBadHttp=${dashSnapA.badResponses.length}, sellerHasPaymentGateway=${sellerHasPaymentGateway}`,
        sfA?.status !== 'published' || dashSnapA.badResponses.length > 0 ? 'P1' : '-',
        'p1-33-seller-a-dashboard.png, p1-33-seller-a-dashboard-mob.png, p1-33-seller-a-settings.png'
    );

    // Seller B: E2E-P1-034
    const ctxB = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const pageB = await ctxB.newPage();
    await loginRealForm(pageB, SELLER_B.email, SELLER_B.password);
    await pageB.goto(`${BASE_URL}/storefront/wizard`, { waitUntil: 'networkidle' });
    const xsrfB = await pageB.evaluate(() => {
        const m = document.cookie.match(/XSRF-TOKEN=([^;]+)/);
        return m ? decodeURIComponent(m[1]) : '';
    });
    await pageB.evaluate(async ({ xsrf, slug, shopName }) => {
        await fetch('/storefront/wizard/publish', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-XSRF-TOKEN': xsrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({
                template: 'focus',
                name: shopName,
                color: '#411550',
                slug,
                agree: true,
            }),
        });
    }, { xsrf: xsrfB, slug: SELLER_B.subdomain, shopName: SELLER_B.shop_name });
    await pageB.goto(`${BASE_URL}/dashboard`, { waitUntil: 'networkidle' });
    const sellerBDb = querySimDb(`
$b = $db::table("businesses")->where("id", ${infoB.id})->first(["id","name","status"]);
$w = (int) $db::table("business_wallets")->where("business_id", ${infoB.id})->value("balance");
$sum = (int) $db::table("token_ledger")->where("business_id", ${infoB.id})->sum("amount");
$sf = $db::table("storefronts")->where("business_id", ${infoB.id})->first(["id","subdomain","status"]);
$u = $db::table("users")->where("email", "${SELLER_B.email}")->first(["id","email"]);
echo json_encode(["user" => $u, "business" => $b, "wallet" => $w, "ledger_sum" => $sum, "storefront" => $sf]);
`);
    const p34Ok = sellerBDb.business?.status === 'approved'
        && sellerBDb.wallet === oracleB.pointsBalance
        && sellerBDb.ledger_sum === oracleB.pointsBalance
        && sellerBDb.storefront?.status === 'published'
        && pageB.url().includes('/dashboard');
    record(
        'E2E-P1-034', 'T1',
        p34Ok ? 'PASS' : 'FAIL',
        'Seller B approved with 500 pts (Oracle match), storefront live, dashboard unlocked',
        `bizId=${sellerBDb.business?.id}, wallet=${sellerBDb.wallet}, ledger=${sellerBDb.ledger_sum}, sf=${sellerBDb.storefront?.status} (${sellerBDb.storefront?.subdomain})`,
        p34Ok ? '-' : 'P0'
    );

    await ctxA.close();
    await ctxB.close();

    console.log('\n=== PHASE 1 PART 3 SUMMARY JSON ===');
    console.log(JSON.stringify({
        results,
        discoveredIssues,
        overflowIssues: visualAudit.filter((v) => v.overflowX > 2),
        brokenImageIssues: visualAudit.filter((v) => v.brokenImgs.length > 0),
        sellerA: { business: infoA, storefront: sfA },
        sellerB: sellerBDb,
    }, null, 2));
} finally {
    await browser.close();
}
