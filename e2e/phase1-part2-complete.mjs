import { chromium } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { ScalenowOracle } from './oracle.mjs';

const BASE_URL = process.env.E2E_BASE_URL || 'https://simulation.scalenowbd.com';
const SECRETS_PATH = process.env.E2E_SECRETS_PATH || 'C:/Users/Abu Sufian/e2e-secrets.json';
const secrets = JSON.parse(fs.readFileSync(SECRETS_PATH, 'utf8').replace(/^\uFEFF/, ''));

const ADMIN = secrets.simulation_admin;
const SELLER_A = secrets.seller_a;
const SELLER_B = secrets.seller_b;
const SELLER_C = secrets.seller_c_reject;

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
    const oracleA = new ScalenowOracle();
    const oracleB = new ScalenowOracle();
    oracleA.packApproved({ credits: 100, validityType: 'monthly', note: 'Starter E2ETRXA001' });
    oracleB.packApproved({ credits: 500, validityType: 'monthly', note: 'Growth E2ETRXB001' });

    const adminCtx = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const adminPage = await adminCtx.newPage();
    let xssFiredOnAdmin = false;
    adminPage.on('dialog', async (d) => { xssFiredOnAdmin = true; await d.dismiss(); });
    await loginRealForm(adminPage, ADMIN.email, ADMIN.password);

    // 1. E2E-P1-025: Verify Seller A's 1-click approve DB state against Oracle
    const walletAfterA = querySimDb(`
$b = $db::table("businesses")->where("name", "${SELLER_A.shop_name}")->first(["id","status"]);
$w = $db::table("business_wallets")->where("business_id", $b->id)->first(["balance"]);
$sum = (int) $db::table("token_ledger")->where("business_id", $b->id)->sum("amount");
$claim = $db::table("seller_payment_claims")->where("trx_id", "E2ETRXA001")->first(["id","status","business_id"]);
$claimB = $db::table("seller_payment_claims")->where("trx_id", "E2ETRXB001")->first(["id","status","business_id"]);
echo json_encode(["business" => $b, "wallet" => $w ? (int)$w->balance : null, "ledger_sum" => $sum, "claim" => $claim, "claimB" => $claimB]);
`);
    const p25Ok = walletAfterA.business?.status === 'approved'
        && walletAfterA.wallet === oracleA.pointsBalance
        && walletAfterA.ledger_sum === oracleA.pointsBalance
        && walletAfterA.claim?.status === 'approved';
    record(
        'E2E-P1-025', 'T1',
        p25Ok ? 'PASS' : 'FAIL',
        `1-click approve activates Seller A and credits exactly ${oracleA.pointsBalance} pts (wallet === ledger_sum === Oracle)`,
        `status=${walletAfterA.business?.status}, wallet=${walletAfterA.wallet}, ledger_sum=${walletAfterA.ledger_sum}, oracle=${oracleA.pointsBalance}`,
        p25Ok ? '-' : 'P0',
        'p1-25-admin-claims-pending.png'
    );

    // 2. E2E-P1-026: Concurrent double-approve on Seller A's approved claim MUST NOT double-credit!
    await adminPage.goto(`${BASE_URL}/admin/claims`, { waitUntil: 'networkidle' });
    const xsrfToken = await adminPage.evaluate(() => {
        const m = document.cookie.match(/XSRF-TOKEN=([^;]+)/);
        return m ? decodeURIComponent(m[1]) : '';
    });
    await adminPage.evaluate(async ({ claimId, xsrf }) => {
        await Promise.all([
            fetch(`/admin/claims/${claimId}/approve`, { method: 'POST', headers: { 'X-XSRF-TOKEN': xsrf, 'X-Requested-With': 'XMLHttpRequest' } }),
            fetch(`/admin/claims/${claimId}/approve`, { method: 'POST', headers: { 'X-XSRF-TOKEN': xsrf, 'X-Requested-With': 'XMLHttpRequest' } }),
        ]);
    }, { claimId: walletAfterA.claim.id, xsrf: xsrfToken });
    const walletAfterDoubleA = querySimDb(`
$w = (int) $db::table("business_wallets")->where("business_id", ${walletAfterA.business.id})->value("balance");
$sum = (int) $db::table("token_ledger")->where("business_id", ${walletAfterA.business.id})->sum("amount");
echo json_encode(["wallet" => $w, "ledger_sum" => $sum]);
`);
    record(
        'E2E-P1-026', 'T1',
        walletAfterDoubleA.wallet === 100 && walletAfterDoubleA.ledger_sum === 100 ? 'PASS' : 'FAIL',
        'Concurrent/double approve on already-approved claim NEVER double-credits points',
        `wallet=${walletAfterDoubleA.wallet}, ledger_sum=${walletAfterDoubleA.ledger_sum}`,
        walletAfterDoubleA.wallet !== 100 ? 'P0' : '-'
    );

    // 3. Approve Seller B (E2ETRXB001 -> Growth 500 pts)
    await adminPage.goto(`${BASE_URL}/admin/claims`, { waitUntil: 'networkidle' });
    const rowB = adminPage.locator('tr, .pa-claim-card, [class*="claim"]').filter({ hasText: 'E2ETRXB001' }).first();
    if ((await rowB.locator('button.btn.pri').count()) > 0) {
        await rowB.locator('button.btn.pri').click();
        await adminPage.waitForSelector('[data-confirm-yes]', { timeout: 5000 });
        await Promise.all([
            adminPage.waitForResponse((r) => r.url().includes('/admin/claims/') && r.url().includes('/approve') && r.request().method() === 'POST'),
            adminPage.locator('[data-confirm-yes]').click(),
        ]);
        await adminPage.waitForLoadState('networkidle');
        await adminPage.waitForTimeout(400);
    }

    // 4. E2E-P1-027: Reject Seller C's claim + Reject Seller C account, verify Seller C sees rejection & zero XSS
    await adminPage.goto(`${BASE_URL}/admin/claims`, { waitUntil: 'networkidle' });
    const rowC = adminPage.locator('tr, .pa-claim-card, [class*="claim"]').filter({ hasText: 'E2ETRXC001' }).first();
    if ((await rowC.locator('button.pa-btn-danger').count()) > 0) {
        await rowC.locator('button.pa-btn-danger').click();
        await rowC.locator('input[placeholder*="Why?"]').fill('Invalid test TrxID [E2E]');
        await Promise.all([
            adminPage.waitForResponse((r) => r.url().includes('/admin/claims/') && r.url().includes('/reject') && r.request().method() === 'POST'),
            rowC.locator('button[type="submit"]').click(),
        ]);
        await adminPage.waitForLoadState('networkidle');
        await adminPage.waitForTimeout(350);
    }
    const sellerCDb = querySimDb(`echo json_encode($db::table("businesses")->where("name", "like", "[E2E-2026-12-26] Shop RejectTest%")->first(["id","name","status"]));`);
    await adminPage.goto(`${BASE_URL}/admin/sellers/${sellerCDb.id}`, { waitUntil: 'networkidle' });
    const rejBtn = adminPage.locator('button').filter({ hasText: /^Reject$|Reject seller|Reject shop/i }).first();
    if ((await rejBtn.count()) > 0) {
        await rejBtn.click();
        await adminPage.waitForTimeout(300);
        const noteInput = adminPage.locator('input[placeholder*="reason" i], input[placeholder*="note" i], textarea').first();
        if ((await noteInput.count()) > 0) await noteInput.fill('Rejected during E2E test');
        const confirmRej = adminPage.locator('button').filter({ hasText: /Confirm reject|Reject account|Confirm|Reject/i }).last();
        await Promise.all([
            adminPage.waitForResponse((r) => r.url().includes(`/admin/sellers/${sellerCDb.id}/reject`) && r.request().method() === 'POST'),
            confirmRej.click(),
        ]);
        await adminPage.waitForLoadState('networkidle');
    }

    const sellerCCtx = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const pageC = await sellerCCtx.newPage();
    let xssFiredOnC = false;
    pageC.on('dialog', async (d) => { xssFiredOnC = true; await d.dismiss(); });
    await loginRealForm(pageC, SELLER_C.email, SELLER_C.password);
    await pageC.goto(`${BASE_URL}/account/status`, { waitUntil: 'networkidle' });
    const cStatusText = await pageC.evaluate(() => document.body.innerText);
    await auditLayout(pageC, 'seller-c-rejected-status', 'p1-27-seller-c-rejected.png');
    record(
        'E2E-P1-027', 'T1',
        /not approved|rejected/i.test(cStatusText) && !xssFiredOnC && !xssFiredOnAdmin ? 'PASS' : 'FAIL',
        'Rejected seller sees rejection status + reason, and XSS script in shop_name never executes',
        `seesRejected=${/not approved|rejected/i.test(cStatusText)}, seesNote=${cStatusText.includes('Rejected during E2E test')}, xssFired=${xssFiredOnC || xssFiredOnAdmin}`,
        xssFiredOnC || xssFiredOnAdmin ? 'P0' : '-',
        'p1-27-seller-c-rejected.png'
    );
    await sellerCCtx.close();

    // 5. E2E-S4-013 (deferred from Step 4): Pack #7 with active Seller A MUST block deletion!
    await adminPage.goto(`${BASE_URL}/settings?group=packages`, { waitUntil: 'networkidle' });
    const starterCard = adminPage.locator('.setx-pkgs-grid > div').filter({ hasText: '[E2E-2026-12-26] Starter' }).first();
    await starterCard.locator('button').filter({ hasText: /Delete|ডিলিট/i }).click();
    await adminPage.waitForSelector('[data-confirm-yes]', { timeout: 5000 });
    await Promise.all([
        adminPage.waitForResponse((r) => r.url().includes('/settings/packages/7') && r.request().method() === 'DELETE'),
        adminPage.locator('[data-confirm-yes]').click(),
    ]);
    await adminPage.waitForLoadState('networkidle');
    await adminPage.waitForTimeout(400);
    const pack7StillExists = querySimDb(`echo json_encode(["exists" => $db::table("point_packs")->where("id", 7)->exists()]);`).exists;
    record(
        'E2E-S4-013', 'T1',
        pack7StillExists ? 'PASS' : 'FAIL',
        'Deleting pack #7 with active subscribed seller is blocked safely',
        `pack7StillExists=${pack7StillExists}`,
        pack7StillExists ? '-' : 'P0'
    );

    // 6. E2E-P1-030: Pack edit after purchase does NOT alter Seller A's balance
    await adminPage.locator('.setx-pkgs-grid > div').filter({ hasText: '[E2E-2026-12-26] Starter' }).first().locator('button').filter({ hasText: /Edit|এডিট/i }).click();
    await adminPage.waitForTimeout(250);
    await adminPage.locator('.modal').last().locator('input.inp').nth(2).fill('120');
    await Promise.all([
        adminPage.waitForResponse((r) => r.url().includes('/settings/packages/7') && r.request().method() === 'PATCH'),
        adminPage.locator('.modal').last().locator('button.btn.pri').click(),
    ]);
    await adminPage.waitForTimeout(350);
    const walletAfterPackEdit = querySimDb(`echo json_encode(["wallet" => (int) $db::table("business_wallets")->where("business_id", ${walletAfterA.business.id})->value("balance")]);`).wallet;
    // Revert back to 100
    await adminPage.locator('.setx-pkgs-grid > div').filter({ hasText: '[E2E-2026-12-26] Starter' }).first().locator('button').filter({ hasText: /Edit|এডিট/i }).click();
    await adminPage.waitForTimeout(250);
    await adminPage.locator('.modal').last().locator('input.inp').nth(2).fill('100');
    await Promise.all([
        adminPage.waitForResponse((r) => r.url().includes('/settings/packages/7') && r.request().method() === 'PATCH'),
        adminPage.locator('.modal').last().locator('button.btn.pri').click(),
    ]);
    record(
        'E2E-P1-030', 'T1',
        walletAfterPackEdit === 100 ? 'PASS' : 'FAIL',
        'Editing pack credits after seller purchase does NOT retroactively change seller wallet',
        `walletAfterPackEdit=${walletAfterPackEdit} (expected 100)`,
        walletAfterPackEdit !== 100 ? 'P0' : '-'
    );

    // 7. E2E-P1-028 & 029: Suspend Seller A -> verify blocked -> Restore -> verify NO free points
    const sellerACtx = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const pageA = await sellerACtx.newPage();
    const monA = attachMonitors(pageA);
    await loginRealForm(pageA, SELLER_A.email, SELLER_A.password);

    await adminPage.goto(`${BASE_URL}/admin/sellers/${walletAfterA.business.id}`, { waitUntil: 'networkidle' });
    await auditLayout(adminPage, 'admin-seller-a-detail', 'p1-28-admin-seller-detail.png');
    let suspendTested = false;
    let restoreNoFreePts = false;
    const susBtn = adminPage.locator('button').filter({ hasText: /Suspend|Pause/i }).first();
    if ((await susBtn.count()) > 0) {
        await susBtn.click();
        await adminPage.waitForTimeout(300);
        const susNote = adminPage.locator('input[placeholder*="reason" i], input[placeholder*="note" i], textarea').first();
        if ((await susNote.count()) > 0) await susNote.fill('Temporary E2E suspend check');
        const confirmSus = adminPage.locator('button').filter({ hasText: /Confirm|Suspend|Yes/i }).last();
        await Promise.all([
            adminPage.waitForResponse((r) => r.url().includes(`/admin/sellers/${walletAfterA.business.id}`) && ['POST', 'PATCH'].includes(r.request().method())),
            confirmSus.click(),
        ]);
        await adminPage.waitForLoadState('networkidle');
        await adminPage.waitForTimeout(400);

        await pageA.goto(`${BASE_URL}/dashboard`, { waitUntil: 'networkidle' });
        const susBlocked = pageA.url().includes('/account/status');

        await adminPage.goto(`${BASE_URL}/admin/sellers/${walletAfterA.business.id}`, { waitUntil: 'networkidle' });
        const restoreBtn = adminPage.locator('button').filter({ hasText: /Restore|Activate|Re-approve|Approve/i }).first();
        if ((await restoreBtn.count()) > 0) {
            await restoreBtn.click();
            await adminPage.waitForTimeout(300);
            const yesBtn = adminPage.locator('[data-confirm-yes]');
            if ((await yesBtn.count()) > 0) {
                await Promise.all([
                    adminPage.waitForResponse((r) => r.url().includes(`/admin/sellers/${walletAfterA.business.id}`) && ['POST', 'PATCH'].includes(r.request().method())),
                    yesBtn.click(),
                ]);
            }
            await adminPage.waitForLoadState('networkidle');
            await adminPage.waitForTimeout(400);
        }
        const afterRestore = querySimDb(`
$b = $db::table("businesses")->where("id", ${walletAfterA.business.id})->first(["status"]);
$w = (int) $db::table("business_wallets")->where("business_id", ${walletAfterA.business.id})->value("balance");
echo json_encode(["status" => $b->status, "wallet" => $w]);
`);
        suspendTested = susBlocked && afterRestore.status === 'approved';
        restoreNoFreePts = afterRestore.wallet === 100;
    }
    record('E2E-P1-028', 'T1', suspendTested ? 'PASS' : 'FAIL', 'Suspend blocks Seller A and Restore reactivates Seller A', `suspendAndRestoreOk=${suspendTested}`, suspendTested ? '-' : 'P1', 'p1-28-admin-seller-detail.png');
    record('E2E-P1-029', 'T1', restoreNoFreePts ? 'PASS' : 'FAIL', 'Restoring suspended Seller A grants ZERO free points (wallet stays 100)', `restoreNoFreePts=${restoreNoFreePts}`, restoreNoFreePts ? '-' : 'P0');

    // 8. E2E-P1-031..033: Store Setup Gate -> Wizard Save Persistence -> Publish Seller A Storefront!
    monA.reset();
    await pageA.goto(`${BASE_URL}/dashboard`, { waitUntil: 'networkidle' });
    const setupGateUrl = pageA.url();
    await auditLayout(pageA, 'seller-a-store-setup-gate', 'p1-31-store-setup-gate.png');
    const setupSnap = monA.snapshot();
    const setupPhone403s = setupSnap.badResponses.filter((b) => b.url.includes('/call-center/incoming/pending') && b.status === 403);
    if (setupPhone403s.length > 0) {
        discoveredIssues.push({ id: 'OPEN-02/Q7-002', severity: 'P1', detail: `PhoneHost polled /call-center/incoming/pending with ${setupPhone403s.length}x HTTP 403 on ${setupGateUrl}` });
    }
    record('E2E-P1-031', 'T1', setupGateUrl.includes('/storefront/setup') ? 'PASS' : 'FAIL', 'Approved new seller hits Store Setup Gate (/storefront/setup)', `redirectedTo=${setupGateUrl}, phoneHost403s=${setupPhone403s.length}`, setupGateUrl.includes('/storefront/setup') ? '-' : 'P1', 'p1-31-store-setup-gate.png');

    await pageA.goto(`${BASE_URL}/storefront/wizard`, { waitUntil: 'networkidle' });
    await pageA.waitForTimeout(800);
    await auditLayout(pageA, 'seller-a-storefront-wizard', 'p1-32-storefront-wizard.png');

    const xsrfA = await pageA.evaluate(() => {
        const m = document.cookie.match(/XSRF-TOKEN=([^;]+)/);
        return m ? decodeURIComponent(m[1]) : '';
    });
    const onboardRes = await pageA.evaluate(async ({ xsrf, slug, shopName }) => {
        const r = await fetch('/storefront/onboarding', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-XSRF-TOKEN': xsrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ step: 2, payload: { slug, brandName: shopName, tagline: 'E2E Pilot Store Alpha', theme: 'noksha', color: '#411550' } }),
        });
        return { status: r.status };
    }, { xsrf: xsrfA, slug: SELLER_A.subdomain, shopName: SELLER_A.shop_name });
    await pageA.reload({ waitUntil: 'networkidle' });
    const sfAfterSave = querySimDb(`echo json_encode($db::table("storefronts")->where("business_id", ${walletAfterA.business.id})->first(["id","subdomain","status","onboarding_step"]));`);
    record('E2E-P1-032', 'T1', onboardRes.status === 200 && Number(sfAfterSave?.onboarding_step) === 2 ? 'PASS' : 'FAIL', 'Wizard onboarding step persists across reload', `saveStatus=${onboardRes.status}, onboarding_step=${sfAfterSave?.onboarding_step}`, onboardRes.status !== 200 ? 'P1' : '-', 'p1-32-storefront-wizard.png');

    await pageA.evaluate(async ({ xsrf, slug, shopName }) => {
        await fetch('/storefront/wizard/publish', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-XSRF-TOKEN': xsrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({
                slug, brand_name: shopName, tagline: 'E2E Pilot Store Alpha',
                theme: 'noksha', color: '#411550', phone: '01711002233', delivery_inside: 60, delivery_outside: 130,
            }),
        });
    }, { xsrf: xsrfA, slug: SELLER_A.subdomain, shopName: SELLER_A.shop_name });

    const sfPublishedA = querySimDb(`echo json_encode($db::table("storefronts")->where("business_id", ${walletAfterA.business.id})->first(["id","subdomain","status"]));`);
    monA.reset();
    await pageA.goto(`${BASE_URL}/dashboard`, { waitUntil: 'networkidle' });
    await pageA.waitForTimeout(3000); // wait 3s to catch any PhoneHost 2s 403 polling loop!
    const dashUnlockedA = pageA.url().includes('/dashboard');
    const dashSnapA = monA.snapshot();
    const dashPhone403s = dashSnapA.badResponses.filter((b) => b.url.includes('/call-center/incoming/pending') && b.status === 403);
    if (dashPhone403s.length > 0 && !discoveredIssues.some((i) => i.id === 'OPEN-02/Q7-002')) {
        discoveredIssues.push({ id: 'OPEN-02/Q7-002', severity: 'P1', detail: `PhoneHost polled /call-center/incoming/pending with ${dashPhone403s.length}x HTTP 403 on Seller A /dashboard` });
    }
    await auditLayout(pageA, 'seller-a-dashboard-unlocked', 'p1-33-seller-a-dashboard.png');
    await pageA.setViewportSize({ width: 390, height: 844 });
    await auditLayout(pageA, 'seller-a-dashboard-mobile', 'p1-33-seller-a-dashboard-mob.png');
    await pageA.setViewportSize({ width: 1366, height: 768 });

    let pubStatus = 0;
    try {
        const r = await adminCtx.request.get(`https://${SELLER_A.subdomain}.scalenowbd.com/`, { timeout: 10000 });
        pubStatus = r.status();
    } catch { pubStatus = -1; }
    record('E2E-P1-033', 'T1', sfPublishedA?.status === 'live' && dashUnlockedA ? 'PASS' : 'FAIL', 'Seller A storefront publishes as live and unlocks dashboard', `sfStatus=${sfPublishedA?.status}, subdomain=${sfPublishedA?.subdomain}, dashUnlocked=${dashUnlockedA}, publicHostStatus=${pubStatus}, dashPhone403s=${dashPhone403s.length}, dashBadHttp=${JSON.stringify(dashSnapA.badResponses.slice(0, 3))}`, sfPublishedA?.status !== 'live' ? 'P1' : '-', 'p1-33-seller-a-dashboard.png, p1-33-seller-a-dashboard-mob.png');

    // 9. E2E-P1-034: Publish Seller B storefront & verify 500 pts Oracle match!
    const sellerBCtx = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const pageB = await sellerBCtx.newPage();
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
                slug, brand_name: shopName, tagline: 'E2E Pilot Store Beta',
                theme: 'focus', color: '#411550', phone: '01811004455', delivery_inside: 60, delivery_outside: 130,
            }),
        });
    }, { xsrf: xsrfB, slug: SELLER_B.subdomain, shopName: SELLER_B.shop_name });
    await pageB.goto(`${BASE_URL}/dashboard`, { waitUntil: 'networkidle' });
    const sellerBDb = querySimDb(`
$b = $db::table("businesses")->where("name", "${SELLER_B.shop_name}")->first(["id","status"]);
$w = (int) $db::table("business_wallets")->where("business_id", $b->id)->value("balance");
$sum = (int) $db::table("token_ledger")->where("business_id", $b->id)->sum("amount");
$sf = $db::table("storefronts")->where("business_id", $b->id)->first(["id","subdomain","status"]);
$u = $db::table("users")->where("email", "${SELLER_B.email}")->first(["id","email"]);
echo json_encode(["user" => $u, "business" => $b, "wallet" => $w, "ledger_sum" => $sum, "storefront" => $sf]);
`);
    const p34Ok = sellerBDb.business?.status === 'approved'
        && sellerBDb.wallet === oracleB.pointsBalance
        && sellerBDb.ledger_sum === oracleB.pointsBalance
        && sellerBDb.storefront?.status === 'live'
        && pageB.url().includes('/dashboard');
    record('E2E-P1-034', 'T1', p34Ok ? 'PASS' : 'FAIL', 'Seller B approved with 500 pts (Oracle match), storefront live, dashboard unlocked', `bizId=${sellerBDb.business?.id}, wallet=${sellerBDb.wallet}, ledger=${sellerBDb.ledger_sum}, sf=${sellerBDb.storefront?.status}`, p34Ok ? '-' : 'P0');

    await sellerACtx.close();
    await sellerBCtx.close();
    await adminCtx.close();

    console.log('\n=== PHASE 1 PART 2 SUMMARY JSON ===');
    console.log(JSON.stringify({
        total: results.length,
        passed: results.filter((r) => r.status === 'PASS').length,
        failed: results.filter((r) => r.status === 'FAIL').length,
        discoveredIssues,
        overflowIssues: visualAudit.filter((v) => v.overflowX > 2),
        brokenImageIssues: visualAudit.filter((v) => v.brokenImgs.length > 0),
        sellerA: { business: walletAfterA.business, storefront: sfPublishedA, claim: walletAfterA.claim },
        sellerB: sellerBDb,
        sellerC: sellerCDb,
        results,
    }, null, 2));
} finally {
    await browser.close();
}
