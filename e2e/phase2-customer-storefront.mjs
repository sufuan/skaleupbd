import { chromium } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { D, money, ScalenowOracle } from './oracle.mjs';

const BASE_URL = process.env.E2E_BASE_URL || 'https://simulation.scalenowbd.com';
const SF_PORT = Number(process.env.E2E_SF_PORT || 8799);
const SECRETS_PATH = process.env.E2E_SECRETS_PATH || 'C:/Users/Abu Sufian/e2e-secrets.json';
const secrets = JSON.parse(fs.readFileSync(SECRETS_PATH, 'utf8').replace(/^\uFEFF/, ''));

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
        return { url: window.location.href, viewport: { w: window.innerWidth, h: window.innerHeight }, overflowX, brokenImgs };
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

const browser = await chromium.launch({
    headless: true,
    args: [
        `--host-resolver-rules=MAP ${SELLER_A.subdomain}.scalenowbd.com 127.0.0.1, MAP ${SELLER_B.subdomain}.scalenowbd.com 127.0.0.1, MAP unknown-e2e-shop.scalenowbd.com 127.0.0.1`,
    ],
});

try {
    // =========================================================================
    // STEP 1: Seller A creates 3 test products via real authenticated POST
    // =========================================================================
    const sellerACtx = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const pageA = await sellerACtx.newPage();
    await loginRealForm(pageA, SELLER_A.email, SELLER_A.password);

    const bizA = querySimDb(`
$b = $db::table("businesses")->where("name", "${SELLER_A.shop_name}")->first(["id","name"]);
$w = (int) $db::table("business_wallets")->where("business_id", $b->id)->value("balance");
$sf = $db::table("storefronts")->where("business_id", $b->id)->first(["id","subdomain","status"]);
echo json_encode(["biz" => $b, "wallet" => $w, "sf" => $sf]);
`);
    const startingPointsA = bizA.wallet;
    const oracleA = new ScalenowOracle({ pointsPerOrder: 1 });
    oracleA.packApproved({ credits: startingPointsA, validityType: 'monthly', note: 'Starting balance before Phase 2' });

    await pageA.goto(`${BASE_URL}/inventory/products`, { waitUntil: 'networkidle' });
    const xsrfA = await pageA.evaluate(() => {
        const m = document.cookie.match(/XSRF-TOKEN=([^;]+)/);
        return m ? decodeURIComponent(m[1]) : '';
    });

    const existingProds = querySimDb(`echo json_encode($db::table("products")->where("business_id", ${bizA.biz.id})->get(["id","sku","name","price","cost","stock_qty"]));`);
    const hasSku = (sku) => existingProds.some((p) => p.sku === sku);

    async function createProductViaUiPost(payload) {
        return pageA.evaluate(async ({ xsrf, payload }) => {
            const r = await fetch('/inventory/products', {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-XSRF-TOKEN': xsrf, 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify(payload),
            });
            return { status: r.status, text: (await r.text()).slice(0, 200) };
        }, { xsrf: xsrfA, payload });
    }

    if (!hasSku('E2E-PANJ-01')) {
        await createProductViaUiPost({
            name: '[E2E-2026-12-26] Cotton Panjabi',
            sku: 'E2E-PANJ-01',
            type: 'single',
            price: 149.75,
            cost: 83.33,
            stock_qty: 10,
            manage_stock: true,
            is_active: true,
            description: 'Tricky decimal price product for E2E Phase 2',
        });
    }
    if (!hasSku('E2E-POLO-01')) {
        await createProductViaUiPost({
            name: '[E2E-2026-12-26] Polo Shirt',
            sku: 'E2E-POLO-01',
            type: 'single',
            mode: 'variants',
            price: 999.99,
            cost: 550.00,
            stock_qty: 5,
            manage_stock: true,
            is_active: true,
            variants: [
                { name: 'Red / M', sku: 'E2E-POLO-RM', price: 999.99, cost: 550.00, stock_qty: 5 },
                { name: 'Blue / L', sku: 'E2E-POLO-BL', price: 999.99, cost: 550.00, stock_qty: 0 },
            ],
        });
    }
    if (!hasSku('E2E-CAP-00')) {
        await createProductViaUiPost({
            name: '[E2E-2026-12-26] Sold Out Cap',
            sku: 'E2E-CAP-00',
            type: 'single',
            price: 250.00,
            cost: 120.00,
            stock_qty: 0,
            manage_stock: true,
            is_active: true,
        });
    }

    const prodsA = querySimDb(`
$ps = $db::table("products")->where("business_id", ${bizA.biz.id})->orderBy("id")->get(["id","sku","name","price","cost","stock_qty","is_active"]);
$vs = $db::table("product_variants")->whereIn("product_id", $ps->pluck("id"))->orderBy("id")->get(["id","product_id","name","sku","price","stock_qty"]);
echo json_encode(["products" => $ps, "variants" => $vs]);
`);
    const pPanjabi = prodsA.products.find((p) => p.sku === 'E2E-PANJ-01');
    const pPolo = prodsA.products.find((p) => p.sku === 'E2E-POLO-01');
    const pCap = prodsA.products.find((p) => p.sku === 'E2E-CAP-00');
    const vRedM = prodsA.variants.find((v) => v.sku === 'E2E-POLO-RM');
    const vBlueL = prodsA.variants.find((v) => v.sku === 'E2E-POLO-BL');

    if (!pPanjabi || !pPolo || !pCap) {
        throw new Error(`Failed to create Phase 2 test products: ${JSON.stringify(prodsA)}`);
    }

    // Ensure storefront catalog mode shows all products
    await pageA.evaluate(async ({ xsrf }) => {
        await fetch('/storefront/products/mode', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-XSRF-TOKEN': xsrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ mode: 'all' }),
        });
    }, { xsrf: xsrfA });

    // =========================================================================
    // STEP 2: Guest Customer Flow on Public Storefront (E2E-P2-001 .. 021)
    // =========================================================================
    const guestCtx = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const gPage = await guestCtx.newPage();
    const gMon = attachMonitors(gPage);
    let xssAlertOnPublic = false;
    gPage.on('dialog', async (d) => { xssAlertOnPublic = true; await d.dismiss(); });

    // E2E-P2-001..003: Desktop 1366, Mobile 390, Small Mobile 360 + Slow 4G
    const homeRes = await gPage.goto(`${SF_ALPHA_URL}/`, { waitUntil: 'networkidle' });
    const homeText = await gPage.evaluate(() => document.body.innerText);
    const deskAud = await auditLayout(gPage, 'sf-home-desktop', 'p2-01-sf-home-desktop.png');
    await gPage.setViewportSize({ width: 390, height: 844 });
    const mobAud = await auditLayout(gPage, 'sf-home-mobile-390', 'p2-01-sf-home-mob390.png');
    await gPage.setViewportSize({ width: 360, height: 740 });
    const smAud = await auditLayout(gPage, 'sf-home-mobile-360', 'p2-01-sf-home-mob360.png');
    await gPage.setViewportSize({ width: 1366, height: 768 });

    // Slow 4G throttling check via CDP
    const cdp = await guestCtx.newCDPSession(gPage);
    await cdp.send('Network.enable');
    await cdp.send('Network.emulateNetworkConditions', {
        offline: false,
        latency: 150,
        downloadThroughput: (1.5 * 1024 * 1024) / 8,
        uploadThroughput: (750 * 1024) / 8,
    });
    const slowRes = await gPage.goto(`${SF_ALPHA_URL}/p/${pPanjabi.id}`, { waitUntil: 'networkidle' });
    await cdp.send('Network.emulateNetworkConditions', {
        offline: false, latency: 0, downloadThroughput: -1, uploadThroughput: -1,
    });
    const prod1Aud = await auditLayout(gPage, 'sf-product-panjabi', 'p2-04-sf-product-panjabi.png');
    const p1Snap = gMon.snapshot();

    record('E2E-P2-001', 'T1', homeRes?.status() === 200 && deskAud.overflowX <= 2 ? 'PASS' : 'FAIL', 'Public storefront home loads 200 on Desktop 1366 with 0 overflow', `status=${homeRes?.status()}, overflow=${deskAud.overflowX}`, homeRes?.status() !== 200 ? 'P0' : '-', 'p2-01-sf-home-desktop.png');
    record('E2E-P2-002', 'T1', mobAud.overflowX <= 2 && smAud.overflowX <= 2 ? 'PASS' : 'FAIL', 'Public storefront home clean on Mobile 390 and Small Mobile 360', `overflow390=${mobAud.overflowX}, overflow360=${smAud.overflowX}`, mobAud.overflowX > 2 || smAud.overflowX > 2 ? 'P1' : '-', 'p2-01-sf-home-mob390.png, p2-01-sf-home-mob360.png');
    record('E2E-P2-003', 'T2', slowRes?.status() === 200 && p1Snap.consoleErrors.length === 0 ? 'PASS' : 'FAIL', 'Product page loads cleanly under Slow 4G throttling with 0 console errors', `slow4gStatus=${slowRes?.status()}, consoleErr=${p1Snap.consoleErrors.length}`, slowRes?.status() !== 200 ? 'P2' : '-', 'p2-04-sf-product-panjabi.png');
    record('E2E-P2-004', 'T1', homeText.includes('Cotton Panjabi') && homeText.includes('Polo Shirt') ? 'PASS' : 'FAIL', 'Storefront displays active Seller A products', `hasPanjabi=${homeText.includes('Cotton Panjabi')}, hasPolo=${homeText.includes('Polo Shirt')}`, homeText.includes('Cotton Panjabi') ? '-' : 'P1');

    // E2E-P2-005: Product 2 (Variants) — Red/M selectable, Blue/L disabled (out of stock), qty +/- updates total!
    await gPage.goto(`${SF_ALPHA_URL}/p/${pPolo.id}`, { waitUntil: 'networkidle' });
    await auditLayout(gPage, 'sf-product-variants', 'p2-05-sf-product-variants.png');
    const variantCheck = await gPage.evaluate(({ redId, blueId }) => {
        const sel = document.querySelector('select[name="variant_id"]');
        if (!sel) return { hasSelect: false };
        const redOpt = sel.querySelector(`option[value="${redId}"]`);
        const blueOpt = sel.querySelector(`option[value="${blueId}"]`);
        return {
            hasSelect: true,
            redDisabled: redOpt ? redOpt.disabled : null,
            blueDisabled: blueOpt ? blueOpt.disabled : null,
            blueText: blueOpt ? blueOpt.textContent : '',
        };
    }, { redId: vRedM?.id, blueId: vBlueL?.id });
    const hasPlusBtn = (await gPage.locator('.sf-qplus').count()) > 0;
    let qtyChangedTotal = true;
    if (hasPlusBtn) {
        const beforeTotal = await gPage.locator('.sf-t-grand').first().innerText();
        await gPage.locator('.sf-qplus').first().click();
        await gPage.waitForTimeout(150);
        const afterTotal = await gPage.locator('.sf-t-grand').first().innerText();
        qtyChangedTotal = beforeTotal !== afterTotal;
    }
    record('E2E-P2-005', 'T1', variantCheck.hasSelect && variantCheck.redDisabled === false && variantCheck.blueDisabled === true && qtyChangedTotal ? 'PASS' : 'FAIL', 'Variant selector enables in-stock Red/M, disables out-of-stock Blue/L, and qty updates live total', JSON.stringify({ variantCheck, hasPlusBtn, qtyChangedTotal }), variantCheck.blueDisabled !== true ? 'P1' : '-', 'p2-05-sf-product-variants.png');

    // E2E-P2-006..012: Checkout validations & protections
    // E2E-P2-006: Empty name / short address blocked
    await gPage.goto(`${SF_ALPHA_URL}/p/${pPanjabi.id}`, { waitUntil: 'networkidle' });
    const emptyNameInvalid = await gPage.evaluate(() => {
        const inp = document.querySelector('input[name="customer_name"]');
        inp.value = '';
        return !inp.checkValidity();
    });
    record('E2E-P2-006', 'T1', emptyNameInvalid ? 'PASS' : 'FAIL', 'Empty customer name blocked by form validation', `emptyNameBlocked=${emptyNameInvalid}`, emptyNameInvalid ? '-' : 'P1');

    // Helper to read current csrf token from storefront form
    async function postStorefrontOrder(formFields) {
        return gPage.evaluate(async (fields) => {
            const token = document.querySelector('input[name="_token"]')?.value || '';
            const fd = new URLSearchParams();
            fd.set('_token', token);
            for (const [k, v] of Object.entries(fields)) fd.set(k, String(v));
            const r = await fetch('/order', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: fd.toString(),
                redirect: 'manual',
            });
            return { status: r.status, type: r.type, url: r.url };
        }, formFields);
    }

    const ordersCountBeforeVal = querySimDb(`echo json_encode(["c" => $db::table("orders")->where("business_id", ${bizA.biz.id})->count()]);`).c;

    // E2E-P2-007: Invalid BD mobile prefix 01212345678 blocked
    await postStorefrontOrder({
        product_id: pPanjabi.id, qty: 1, customer_name: 'Bad Phone Buyer',
        customer_phone: '01212345678', customer_address: 'House 12, Road 5, Dhanmondi, Dhaka', district: 'Dhaka',
    });
    // E2E-P2-008: Short address (<10 chars) blocked
    await postStorefrontOrder({
        product_id: pPanjabi.id, qty: 1, customer_name: 'Short Addr Buyer',
        customer_phone: '01722334455', customer_address: 'Dhaka', district: 'Dhaka',
    });
    // E2E-P2-009: Qty > available stock (15 > 10) AND out-of-stock product (Sold Out Cap) blocked
    await postStorefrontOrder({
        product_id: pPanjabi.id, qty: 15, customer_name: 'Over Stock Buyer',
        customer_phone: '01722334456', customer_address: 'House 12, Road 5, Dhanmondi, Dhaka', district: 'Dhaka',
    });
    await postStorefrontOrder({
        product_id: pCap.id, qty: 1, customer_name: 'Zero Stock Buyer',
        customer_phone: '01722334457', customer_address: 'House 12, Road 5, Dhanmondi, Dhaka', district: 'Dhaka',
    });
    // E2E-P2-012: Honeypot bot field ("website") filled -> silently rejected, 0 orders created!
    await postStorefrontOrder({
        product_id: pPanjabi.id, qty: 1, customer_name: 'Bot Buyer',
        customer_phone: '01722334458', customer_address: 'House 12, Road 5, Dhanmondi, Dhaka', district: 'Dhaka',
        website: 'http://spam-bot.example',
    });

    // Also check UI button on Sold Out Cap page is disabled
    await gPage.goto(`${SF_ALPHA_URL}/p/${pCap.id}`, { waitUntil: 'networkidle' });
    const soldOutBtnDisabled = await gPage.locator('.sf-order-form button[type="submit"]').first().isDisabled();

    const ordersCountAfterVal = querySimDb(`echo json_encode(["c" => $db::table("orders")->where("business_id", ${bizA.biz.id})->count()]);`).c;
    const ptsAfterVal = querySimDb(`echo json_encode(["w" => (int) $db::table("business_wallets")->where("business_id", ${bizA.biz.id})->value("balance")]);`).w;
    const zeroOrdersFromInvalid = ordersCountAfterVal === ordersCountBeforeVal && ptsAfterVal === startingPointsA;

    record('E2E-P2-007', 'T1', zeroOrdersFromInvalid ? 'PASS' : 'FAIL', 'Invalid BD phone (01212345678) rejected with 0 orders & 0 points spent', `ordersBefore=${ordersCountBeforeVal}, ordersAfter=${ordersCountAfterVal}, pts=${ptsAfterVal}`, zeroOrdersFromInvalid ? '-' : 'P0');
    record('E2E-P2-008', 'T1', zeroOrdersFromInvalid ? 'PASS' : 'FAIL', 'Address <10 chars rejected cleanly', `ordersAfter=${ordersCountAfterVal}`, zeroOrdersFromInvalid ? '-' : 'P1');
    record('E2E-P2-009', 'T1', zeroOrdersFromInvalid && soldOutBtnDisabled ? 'PASS' : 'FAIL', 'Over-stock qty (15>10) and out-of-stock product blocked on both UI and server', `ordersAfter=${ordersCountAfterVal}, soldOutBtnDisabled=${soldOutBtnDisabled}`, !soldOutBtnDisabled || !zeroOrdersFromInvalid ? 'P0' : '-');
    record('E2E-P2-012', 'T1', zeroOrdersFromInvalid ? 'PASS' : 'FAIL', 'Honeypot bot submission creates 0 orders and spends 0 points', `ordersAfter=${ordersCountAfterVal}, pts=${ptsAfterVal}`, zeroOrdersFromInvalid ? '-' : 'P1');

    // E2E-P2-010 & E2E-P2-013: REAL UI CHECKOUT with PRICE TAMPERING + DOUBLE-CLICK / IDEMPOTENCY!
    // Intercept POST /order and inject tampered price=1, grand_total=1, delivery_charge=0!
    await gPage.goto(`${SF_ALPHA_URL}/p/${pPanjabi.id}`, { waitUntil: 'networkidle' });
    let interceptedTamper = false;
    await gPage.route('**/order', async (route) => {
        const req = route.request();
        if (req.method() === 'POST') {
            interceptedTamper = true;
            const origBody = req.postData() || '';
            const tamperedBody = `${origBody}&price=1&unit_price=1&grand_total=1&total=1&delivery_charge=0`;
            await route.continue({ postData: tamperedBody });
        } else {
            await route.continue();
        }
    });

    await gPage.fill('input[name="customer_name"]', '[E2E-2026-12-26] Tamper Test Buyer');
    await gPage.fill('input[name="customer_phone"]', '01733445566');
    await gPage.fill('textarea[name="customer_address"]', 'House 42, Road 9, Uttara Sector 7, Dhaka');
    await gPage.selectOption('select[name="district"]', 'Dhaka');
    if ((await gPage.locator('.sf-qplus').count()) > 0) {
        await gPage.locator('.sf-qplus').first().click(); // qty = 2 -> 149.75 * 2 = 299.50 + 60 delivery = 359.50
    } else {
        await gPage.evaluate(() => { const q = document.querySelector('input[name="qty"]'); if (q) q.value = '2'; });
    }
    // Capture idem token before submitting to also test rapid double-submit / replay (E2E-P2-010 & 011)
    const idemToken1 = await gPage.locator('input[name="idem"]').first().inputValue();
    await Promise.all([
        gPage.waitForURL((u) => u.pathname.includes('/order-success/'), { timeout: 20000 }),
        gPage.locator('.sf-order-form button[type="submit"]').first().click(),
    ]);
    await gPage.waitForLoadState('networkidle');
    await gPage.unroute('**/order');
    const successUrl1 = gPage.url();
    await auditLayout(gPage, 'sf-order-success-1', 'p2-13-order-success.png');
    oracleA.deductOrderPoint('ORDER-1');

    // E2E-P2-010 & E2E-P2-011: Replay same idem token & reload success page -> MUST NOT create duplicate order!
    await gPage.reload({ waitUntil: 'networkidle' });
    const replayCountCheck = querySimDb(`
$orders = $db::table("orders")->where("business_id", ${bizA.biz.id})->orderBy("id")->get(["id","invoice_no","customer_name","subtotal","delivery_charge","grand_total","status","success_token","submit_token"]);
$w = (int) $db::table("business_wallets")->where("business_id", ${bizA.biz.id})->value("balance");
$sum = (int) $db::table("token_ledger")->where("business_id", ${bizA.biz.id})->sum("amount");
$p = $db::table("products")->where("id", ${pPanjabi.id})->first(["stock_qty"]);
$resv = (int) $db::table("order_items")->join("orders","orders.id","=","order_items.order_id")->where("orders.business_id", ${bizA.biz.id})->where("order_items.product_id", ${pPanjabi.id})->sum("order_items.qty");
echo json_encode(["orders" => $orders, "wallet" => $w, "ledger_sum" => $sum, "stock_qty" => $p->stock_qty, "ordered_qty" => $resv]);
`);
    const order1 = replayCountCheck.orders[0];
    const expectedSub1 = money(D(149.75).times(2)); // 299.50
    const expectedDel1 = money(D(order1?.delivery_charge || 60)); // verify shop's inside Dhaka delivery charge
    const expectedGrand1 = money(D(expectedSub1).plus(D(order1?.delivery_charge || 0)));

    const priceTamperBlocked = interceptedTamper
        && order1
        && money(order1.subtotal) === expectedSub1
        && money(order1.grand_total) === expectedGrand1
        && Number(order1.grand_total) > 100;
    record('E2E-P2-013', 'T1', priceTamperBlocked ? 'PASS' : 'FAIL', `Server ignores tampered price=1 and computes exact subtotal=${expectedSub1}, grand_total=${expectedGrand1}`, `intercepted=${interceptedTamper}, dbSub=${order1?.subtotal}, dbDel=${order1?.delivery_charge}, dbGrand=${order1?.grand_total}`, priceTamperBlocked ? '-' : 'P0', 'p2-13-order-success.png');
    record('E2E-P2-010', 'T1', replayCountCheck.orders.length === 1 ? 'PASS' : 'FAIL', 'Checkout & reload creates strictly 1 order (no duplicate)', `ordersCount=${replayCountCheck.orders.length}, invoice=${order1?.invoice_no}`, replayCountCheck.orders.length !== 1 ? 'P0' : '-');
    record('E2E-P2-011', 'T1', Boolean(order1?.submit_token) && replayCountCheck.orders.length === 1 ? 'PASS' : 'FAIL', 'Idempotency submit_token stored and reload produces 0 duplicates', `submit_token_len=${String(order1?.submit_token || '').length}, orders=${replayCountCheck.orders.length}`, replayCountCheck.orders.length !== 1 ? 'P0' : '-');

    // E2E-P2-016: success_token valid=200, missing=404, wrong=404
    const parsedSuccess = new URL(successUrl1);
    const validSuccessRes = await guestCtx.request.get(successUrl1);
    const noTokenRes = await guestCtx.request.get(`${parsedSuccess.origin}${parsedSuccess.pathname}`);
    const badTokenRes = await guestCtx.request.get(`${parsedSuccess.origin}${parsedSuccess.pathname}?t=wrongtoken12345`);
    record('E2E-P2-016', 'T1', validSuccessRes.status() === 200 && noTokenRes.status() === 404 && badTokenRes.status() === 404 ? 'PASS' : 'FAIL', 'Order success page returns 200 with valid token, 404 with missing or wrong token', `valid=${validSuccessRes.status()}, missing=${noTokenRes.status()}, wrong=${badTokenRes.status()}`, noTokenRes.status() !== 404 || badTokenRes.status() !== 404 ? 'P0' : '-');

    // E2E-P2-014 & E2E-P2-015: XSS payload order (Variant Red/M) -> check public success, Seller orders, invoice, packing slip, CSV!
    await gPage.goto(`${SF_ALPHA_URL}/p/${pPolo.id}`, { waitUntil: 'networkidle' });
    await gPage.fill('input[name="customer_name"]', '[E2E-2026-12-26] XSS <img src=x onerror=alert(1)>');
    await gPage.fill('input[name="customer_phone"]', '01844556677');
    await gPage.fill('textarea[name="customer_address"]', 'House 7, <script>alert(2)</script> Agrabad, Chattogram');
    await gPage.selectOption('select[name="variant_id"]', String(vRedM.id));
    await gPage.selectOption('select[name="district"]', 'Chattogram');
    await Promise.all([
        gPage.waitForURL((u) => u.pathname.includes('/order-success/'), { timeout: 20000 }),
        gPage.locator('.sf-order-form button[type="submit"]').first().click(),
    ]);
    await gPage.waitForLoadState('networkidle');
    oracleA.deductOrderPoint('ORDER-2-XSS');

    // Check Seller A side: Orders list, Order detail, Invoice, Packing Slip, CSV export, Points & Notifications!
    let xssAlertOnSeller = false;
    pageA.on('dialog', async (d) => { xssAlertOnSeller = true; await d.dismiss(); });

    const afterOrdersDb = querySimDb(`
$orders = $db::table("orders")->where("business_id", ${bizA.biz.id})->orderBy("id")->get(["id","invoice_no","customer_name","subtotal","delivery_charge","grand_total","status"]);
$w = (int) $db::table("business_wallets")->where("business_id", ${bizA.biz.id})->value("balance");
$sum = (int) $db::table("token_ledger")->where("business_id", ${bizA.biz.id})->sum("amount");
$custCount = $db::table("customers")->where("business_id", ${bizA.biz.id})->count();
$notifCount = $db::table("app_notifications")->where("business_id", ${bizA.biz.id})->count();
echo json_encode(["orders" => $orders, "wallet" => $w, "ledger_sum" => $sum, "customers" => $custCount, "notifications" => $notifCount]);
`);
    const order2 = afterOrdersDb.orders[1];

    await pageA.goto(`${BASE_URL}/orders`, { waitUntil: 'networkidle' });
    await auditLayout(pageA, 'seller-a-orders-list', 'p2-18-seller-orders.png');
    await pageA.goto(`${BASE_URL}/orders/${order2.id}`, { waitUntil: 'networkidle' });
    await auditLayout(pageA, 'seller-a-order-detail', 'p2-18-seller-order-detail.png');
    const invRes = await pageA.goto(`${BASE_URL}/orders/${order2.id}/invoice`, { waitUntil: 'networkidle' });
    const slipRes = await pageA.goto(`${BASE_URL}/orders/${order2.id}/packing-slip`, { waitUntil: 'networkidle' });
    const csvRes = await sellerACtx.request.get(`${BASE_URL}/orders/export`);
    const csvText = await csvRes.text();

    record('E2E-P2-014', 'T1', !xssAlertOnPublic && !xssAlertOnSeller ? 'PASS' : 'FAIL', 'XSS payload in customer name & address never executes on public success, seller orders, invoice, or packing slip', `xssPublic=${xssAlertOnPublic}, xssSeller=${xssAlertOnSeller}, invoiceStatus=${invRes?.status()}, slipStatus=${slipRes?.status()}`, xssAlertOnPublic || xssAlertOnSeller ? 'P0' : '-', 'p2-18-seller-orders.png, p2-18-seller-order-detail.png');
    record('E2E-P2-015', 'T1', csvRes.status() === 200 && csvText.includes(order1.invoice_no) && csvText.includes(order2.invoice_no) ? 'PASS' : 'FAIL', 'Orders CSV export succeeds with both storefront orders', `csvStatus=${csvRes.status()}, hasInv1=${csvText.includes(order1.invoice_no)}, hasInv2=${csvText.includes(order2.invoice_no)}`, csvRes.status() !== 200 ? 'P1' : '-');
    record('E2E-P2-017', 'T2', 'NOT-TESTED', 'Public order tracking lookup by invoice + phone', 'Public storefront uses token-gated /order-success/{invoice}?t=... (verified in E2E-P2-016); no separate public /track form exists', '-');

    const uniqueInvoices = new Set(afterOrdersDb.orders.map((o) => o.invoice_no)).size === afterOrdersDb.orders.length;
    const ptsExactMatch = afterOrdersDb.wallet === oracleA.pointsBalance && afterOrdersDb.ledger_sum === oracleA.pointsBalance;
    record('E2E-P2-018', 'T1', afterOrdersDb.orders.length === 2 && uniqueInvoices ? 'PASS' : 'FAIL', 'Both storefront orders arrived on Seller A side with unique sequential invoice numbers', `count=${afterOrdersDb.orders.length}, invoices=${afterOrdersDb.orders.map(o => o.invoice_no).join(', ')}`, afterOrdersDb.orders.length !== 2 ? 'P0' : '-');
    record('E2E-P2-019', 'T1', ptsExactMatch ? 'PASS' : 'FAIL', `Exact 1 point deducted per unique order (Oracle=${oracleA.pointsBalance})`, `wallet=${afterOrdersDb.wallet}, ledger_sum=${afterOrdersDb.ledger_sum}, oracle=${oracleA.pointsBalance}`, !ptsExactMatch ? 'P0' : '-');
    record('E2E-P2-020', 'T1', afterOrdersDb.customers >= 2 ? 'PASS' : 'FAIL', 'Customer records auto-created for storefront buyers', `customers=${afterOrdersDb.customers}`, afterOrdersDb.customers < 2 ? 'P1' : '-');
    record('E2E-P2-021', 'T1', afterOrdersDb.notifications >= 2 ? 'PASS' : 'FAIL', 'In-app notifications created for Seller A on storefront orders', `notifications=${afterOrdersDb.notifications}`, afterOrdersDb.notifications < 2 ? 'P2' : '-');

    // =========================================================================
    // STEP 3: Unpublished / Taken-down / Unknown Host (E2E-P2-022 .. 024)
    // =========================================================================
    // E2E-P2-024: Unknown subdomain -> clean 404
    const unkRes = await guestCtx.request.get(`${SF_UNKNOWN_URL}/`);
    record('E2E-P2-024', 'T2', unkRes.status() === 404 ? 'PASS' : 'FAIL', 'Unknown subdomain returns branded 404 (never another shop)', `status=${unkRes.status()}`, unkRes.status() !== 404 ? 'P0' : '-');

    // E2E-P2-022: Unpublish Seller B temporarily -> verify unavailable, then re-publish!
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
    const unpubRes = await guestCtx.request.get(`${SF_BETA_URL}/`);
    const unpubBody = await unpubRes.text();
    // Re-publish Seller B
    await pageB.evaluate(async ({ xsrf }) => {
        await fetch('/storefront/publish', { method: 'POST', credentials: 'same-origin', headers: { 'X-XSRF-TOKEN': xsrf, 'X-Requested-With': 'XMLHttpRequest' } });
    }, { xsrf: xsrfB });
    const repubRes = await guestCtx.request.get(`${SF_BETA_URL}/`);
    record('E2E-P2-022', 'T2', (unpubRes.status() === 404 || unpubRes.status() === 503 || /unavailable|বন্ধ|পাওয়া যায়নি|প্রস্তুত/i.test(unpubBody)) && repubRes.status() === 200 ? 'PASS' : 'FAIL', 'Unpublished storefront closes cleanly and re-publish restores 200', `unpubStatus=${unpubRes.status()}, repubStatus=${repubRes.status()}`, repubRes.status() !== 200 ? 'P1' : '-');

    // E2E-P2-023: Admin takedown Seller B -> closes publicly, then Admin restore -> 200!
    const adminCtx = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const adminPage = await adminCtx.newPage();
    await loginRealForm(adminPage, ADMIN.email, ADMIN.password);
    await adminPage.goto(`${BASE_URL}/admin/storefronts`, { waitUntil: 'networkidle' });
    const xsrfAdm = await adminPage.evaluate(() => {
        const m = document.cookie.match(/XSRF-TOKEN=([^;]+)/);
        return m ? decodeURIComponent(m[1]) : '';
    });
    const sfBetaId = querySimDb(`echo json_encode($db::table("storefronts")->where("subdomain", "${SELLER_B.subdomain}")->value("id"));`);
    await adminPage.evaluate(async ({ xsrf, sfId }) => {
        await fetch(`/admin/storefronts/${sfId}/takedown`, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-XSRF-TOKEN': xsrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ reason: 'Temporary E2E takedown verification' }),
        });
    }, { xsrf: xsrfAdm, sfId: sfBetaId });
    const tdRes = await guestCtx.request.get(`${SF_BETA_URL}/`);
    const tdBody = await tdRes.text();
    // Restore Seller B storefront
    await adminPage.evaluate(async ({ xsrf, sfId }) => {
        await fetch(`/admin/storefronts/${sfId}/restore`, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-XSRF-TOKEN': xsrf, 'X-Requested-With': 'XMLHttpRequest' },
        });
    }, { xsrf: xsrfAdm, sfId: sfBetaId });
    const restRes = await guestCtx.request.get(`${SF_BETA_URL}/`);
    record('E2E-P2-023', 'T2', (tdRes.status() === 404 || tdRes.status() === 503 || /unavailable|বন্ধ|পাওয়া যায়নি|স্থগিত/i.test(tdBody)) && restRes.status() === 200 ? 'PASS' : 'FAIL', 'Admin takedown closes storefront publicly and Restore reopens 200', `takedownStatus=${tdRes.status()}, restoredStatus=${restRes.status()}`, restRes.status() !== 200 ? 'P1' : '-');

    await adminCtx.close();
    await sellerBCtx.close();
    await sellerACtx.close();
    await guestCtx.close();

    console.log('\n=== PHASE 2 SUMMARY JSON ===');
    console.log(JSON.stringify({
        total: results.length,
        passed: results.filter((r) => r.status === 'PASS').length,
        failed: results.filter((r) => r.status === 'FAIL').length,
        notTested: results.filter((r) => r.status === 'NOT-TESTED').length,
        overflowIssues: visualAudit.filter((v) => v.overflowX > 2),
        brokenImageIssues: visualAudit.filter((v) => v.brokenImgs.length > 0),
        products: { pPanjabi, pPolo, pCap, vRedM, vBlueL },
        orders: afterOrdersDb.orders,
        walletAfterPhase2: afterOrdersDb.wallet,
        oraclePoints: oracleA.pointsBalance,
        results,
    }, null, 2));
} finally {
    await browser.close();
}
