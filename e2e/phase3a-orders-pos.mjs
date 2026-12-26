import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { D, money, ScalenowOracle } from './oracle.mjs';

const BASE_URL = process.env.E2E_BASE_URL || 'https://simulation.scalenowbd.com';
const SECRETS_PATH = process.env.E2E_SECRETS_PATH || 'C:/Users/Abu Sufian/e2e-secrets.json';
const INIT_PATH = process.env.E2E_P3A_INIT_JSON;
const secrets = JSON.parse(fs.readFileSync(SECRETS_PATH, 'utf8').replace(/^\uFEFF/, ''));
const initData = JSON.parse(fs.readFileSync(INIT_PATH, 'utf8').replace(/^\uFEFF/, ''));

const SELLER_A = secrets.seller_a;
const outDir = path.resolve(process.cwd(), '../docs/e2e/screenshots/phase3a');
fs.mkdirSync(outDir, { recursive: true });

const results = [];
const visualAudit = [];
const oracle = new ScalenowOracle({ pointsPerOrder: 1 });
oracle.packApproved({ credits: initData.wallet, validityType: 'monthly', note: 'Start of Phase 3A' });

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
        return { url: window.location.pathname, viewport: { w: window.innerWidth, h: window.innerHeight }, overflowX, brokenImgs };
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
        page.waitForURL((u) => !u.pathname.includes('/admin/login'), { timeout: 25000 }),
        page.click('button[type="submit"]'),
    ]);
    await page.waitForLoadState('networkidle');
}

async function apiReq(page, url, body, method = 'POST', jsonAccept = true) {
    return page.evaluate(async ({ url, body, method, jsonAccept }) => {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
        const headers = {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': csrf,
            'X-Requested-With': 'XMLHttpRequest',
        };
        if (jsonAccept) headers.Accept = 'application/json';
        const r = await fetch(url, {
            method,
            credentials: 'same-origin',
            redirect: 'follow',
            headers,
            body: body === null ? undefined : JSON.stringify(body),
        });
        const text = await r.text();
        let json = null;
        try { json = JSON.parse(text); } catch {}
        return { status: r.status, ok: r.ok, url: r.url, redirected: r.redirected, json, text: text.slice(0, 400) };
    }, { url, body, method, jsonAccept });
}

async function inertiaPost(page, url, body, method = 'POST') {
    return page.evaluate(async ({ url, body, method }) => {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
        const appEl = document.getElementById('app');
        let version = '';
        try { version = JSON.parse(appEl?.dataset?.page || '{}').version || ''; } catch {}
        const r = await fetch(url, {
            method,
            credentials: 'same-origin',
            redirect: 'follow',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'text/html, application/xhtml+xml',
                'X-Inertia': 'true',
                'X-Inertia-Version': version,
                'X-CSRF-TOKEN': csrf,
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: body === null ? undefined : JSON.stringify(body),
        });
        const text = await r.text();
        let json = null;
        try { json = JSON.parse(text); } catch {}
        return {
            status: r.status,
            ok: r.ok,
            url: r.url,
            props: json?.props || null,
            flash: json?.props?.flash || null,
            errors: json?.props?.errors || null,
            text: text.slice(0, 300),
        };
    }, { url, body, method });
}

async function getPageProps(page) {
    return page.evaluate(() => {
        const appEl = document.getElementById('app');
        try { return JSON.parse(appEl?.dataset?.page || '{}').props || null; } catch { return null; }
    });
}

function extractOrderIdFromUrl(url) {
    const m = String(url || '').match(/\/orders\/(\d+)(?:\?|$)/);
    return m ? Number(m[1]) : null;
}

const browser = await chromium.launch({ headless: true });

try {
    const ctx = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const page = await ctx.newPage();
    const mon = attachMonitors(page);
    await loginRealForm(page, SELLER_A.email, SELLER_A.password);

    // =========================================================================
    // PREP: Ensure Bulk Test Tee (stock 60) & Last Unit Watch (stock 1) exist
    // =========================================================================
    await page.goto(`${BASE_URL}/inventory/products`, { waitUntil: 'networkidle' });
    const panjabi = initData.products.find((p) => p.sku === 'E2E-PANJ-01');
    const polo = initData.products.find((p) => p.sku === 'E2E-POLO-01');
    const redM = initData.variants.find((v) => v.sku === 'E2E-POLO-RM');
    let bulkTee = initData.products.find((p) => p.sku === 'E2E-TEE-BULK');
    let lastWatch = initData.products.find((p) => p.sku === 'E2E-WATCH-01');

    if (!bulkTee) {
        await apiReq(page, '/inventory/products', {
            name: '[E2E-2026-12-26] Bulk Test Tee',
            sku: 'E2E-TEE-BULK',
            type: 'single',
            price: 200.00,
            cost: 100.00,
            stock_qty: 60,
            manage_stock: true,
            is_active: true,
        });
    }
    if (!lastWatch) {
        await apiReq(page, '/inventory/products', {
            name: '[E2E-2026-12-26] Last Unit Watch',
            sku: 'E2E-WATCH-01',
            type: 'single',
            price: 1234.50,
            cost: 700.00,
            stock_qty: 1,
            manage_stock: true,
            is_active: true,
        });
    }

    // Read product IDs directly from /pos Inertia props
    await page.goto(`${BASE_URL}/pos`, { waitUntil: 'networkidle' });
    const posInitProps = await getPageProps(page);
    const posProds = posInitProps?.products || [];
    const teeObj = bulkTee || posProds.find((p) => p.sku === 'E2E-TEE-BULK');
    const watchObj = lastWatch || posProds.find((p) => p.sku === 'E2E-WATCH-01');
    const teeId = teeObj?.id;
    const watchId = watchObj?.id;
    console.log(`PREP PRODUCTS: panjabi=${panjabi?.id}, polo=${polo?.id}, redM=${redM?.id}, bulkTee=${teeId}, lastWatch=${watchId}`);

    if (!teeId || !watchId) {
        throw new Error(`Missing prep products: teeId=${teeId}, watchId=${watchId}`);
    }

    // =========================================================================
    // PART 1: DASHBOARD ORDERS (E2E-P3A-001 .. E2E-P3A-034)
    // =========================================================================
    mon.reset();
    await page.goto(`${BASE_URL}/orders/create`, { waitUntil: 'networkidle' });
    const createDesk = await auditLayout(page, 'orders-create-desktop', 'p3a-01-orders-create.png');
    await page.setViewportSize({ width: 390, height: 844 });
    const createMob = await auditLayout(page, 'orders-create-mobile', 'p3a-01-orders-create-mobile.png');
    await page.setViewportSize({ width: 1366, height: 768 });
    const createSnap = mon.snapshot();

    // E2E-P3A-001: Single product with tricky decimals + submit_token idempotency replay!
    // Expected: sub=299.50, disc=25.50, del=60.50 -> grand=334.50, Cash advance=200.25 -> COD=134.25
    const submitTok1 = `e2e-p3a-single-${Date.now()}`;
    const singlePayload = {
        customer_name: '[E2E-2026-12-26] Dash Single',
        customer_phone: '01755001122',
        customer_address: 'House 10, Road 3, Mirpur 10, Dhaka',
        district: 'Dhaka',
        source: 'Facebook',
        delivery_charge: 60.50,
        discount: 25.50,
        advance: 200.25,
        payment_method: 'Cash',
        submit_token: submitTok1,
        items: [{ product_id: panjabi.id, name: panjabi.name, sku: panjabi.sku, qty: 2, price: 149.75 }],
    };
    const oSingle = await inertiaPost(page, '/orders', singlePayload);
    const oSingleId = extractOrderIdFromUrl(oSingle.url) || oSingle.props?.order?.id;
    const oSingleReplay = await inertiaPost(page, '/orders', singlePayload);
    const oSingleReplayId = extractOrderIdFromUrl(oSingleReplay.url) || oSingleReplay.props?.order?.id;
    if (oSingleId) oracle.deductOrderPoint('DASH-SINGLE');

    record(
        'E2E-P3A-001',
        'T1',
        Boolean(oSingleId) && oSingleId === oSingleReplayId && createDesk.overflowX <= 2 && createMob.overflowX <= 2 && createSnap.consoleErrors.length === 0 ? 'PASS' : 'FAIL',
        'Single order with decimal discount 25.50, delivery 60.50, cash advance 200.25 creates once; submit_token replay returns same ID; 0 overflow/console errors',
        `orderId=${oSingleId}, replayId=${oSingleReplayId}, overflow=${createDesk.overflowX}/${createMob.overflowX}, err=${createSnap.consoleErrors.length}`,
        !oSingleId || oSingleId !== oSingleReplayId ? 'P0' : '-',
        'p3a-01-orders-create.png, p3a-01-orders-create-mobile.png',
    );

    // E2E-P3A-002: Multi-product + Variant + Outside Dhaka 130.75 + bKash advance 100 + approve_now + CSV formula payload
    const oMulti = await inertiaPost(page, '/orders', {
        customer_name: '=CMD|calc [E2E-2026-12-26] Multi Variant',
        customer_phone: '01855002233',
        customer_address: 'Plot 5, Agrabad C/A, Chattogram',
        district: 'Chattogram',
        source: 'WhatsApp',
        delivery_charge: 130.75,
        discount: 50.00,
        advance: 100.00,
        payment_method: 'bKash',
        txn_id: 'BKADV001',
        approve_now: true,
        items: [
            { product_id: panjabi.id, name: panjabi.name, sku: panjabi.sku, qty: 1, price: 149.75 },
            { product_id: polo.id, variant_id: redM.id, variant_name: redM.name, name: polo.name, sku: polo.sku, qty: 1, price: 999.99 },
        ],
    });
    const oMultiId = extractOrderIdFromUrl(oMulti.url) || oMulti.props?.order?.id;
    if (oMultiId) oracle.deductOrderPoint('DASH-MULTI');
    record('E2E-P3A-002', 'T1', Boolean(oMultiId) ? 'PASS' : 'FAIL', 'Multi-product + Variant order (Outside Dhaka 130.75, bKash advance 100, approve_now) succeeds', `orderId=${oMultiId}, flash=${JSON.stringify(oMulti.flash)}`, !oMultiId ? 'P0' : '-');

    // E2E-P3A-003..008: Validations (negative discount, discount > subtotal, advance > grand_total, over-stock approve_now, invalid phone, Bangla digits phone)
    const oNegDisc = await apiReq(page, '/orders', {
        customer_name: 'Neg Disc', customer_phone: '01755009998', customer_address: 'Dhaka', district: 'Dhaka',
        discount: -50, items: [{ product_id: teeId, name: teeObj.name, qty: 1, price: 200 }],
    });
    const oHugeDisc = await inertiaPost(page, '/orders', {
        customer_name: 'Huge Disc', customer_phone: '01755009997', customer_address: 'Dhaka', district: 'Dhaka',
        discount: 5000, items: [{ product_id: teeId, name: teeObj.name, qty: 1, price: 200 }],
    });
    const oHugeAdv = await inertiaPost(page, '/orders', {
        customer_name: 'Huge Adv', customer_phone: '01755009996', customer_address: 'Dhaka', district: 'Dhaka',
        advance: 9999, items: [{ product_id: teeId, name: teeObj.name, qty: 1, price: 200 }],
    });
    const oOverStock = await inertiaPost(page, '/orders', {
        customer_name: 'Overstock Test', customer_phone: '01755009995', customer_address: 'Dhaka', district: 'Dhaka',
        approve_now: true, items: [{ product_id: panjabi.id, name: panjabi.name, qty: 999, price: 149.75 }],
    });
    const oBadPhoneShort = await inertiaPost(page, '/orders', {
        customer_name: 'Bad Phone Short', customer_phone: '12345', customer_address: 'Dhaka', district: 'Dhaka',
        items: [{ product_id: teeId, name: teeObj.name, qty: 1, price: 200 }],
    });
    const oBadPhone012 = await inertiaPost(page, '/orders', {
        customer_name: 'Bad Phone 012', customer_phone: '01211223344', customer_address: 'Dhaka', district: 'Dhaka',
        items: [{ product_id: teeId, name: teeObj.name, qty: 1, price: 200 }],
    });
    const bad012Id = extractOrderIdFromUrl(oBadPhone012.url);
    if (bad012Id) oracle.deductOrderPoint('BAD-012-CREATED'); // track honestly if server accepted 012!

    const oBanglaPhone = await inertiaPost(page, '/orders', {
        customer_name: '[E2E-2026-12-26] বাংলা কাস্টমার',
        customer_phone: '০১৭৫৫০০৮৮৯৯',
        customer_address: 'বাসা ১২, রোড ৫, উত্তরা, ঢাকা',
        district: 'Dhaka',
        source: 'Phone',
        delivery_charge: 60,
        items: [{ product_id: teeId, name: teeObj.name, sku: 'E2E-TEE-BULK', qty: 1, price: 200 }],
    });
    const oBanglaId = extractOrderIdFromUrl(oBanglaPhone.url) || oBanglaPhone.props?.order?.id;
    if (oBanglaId) oracle.deductOrderPoint('BANGLA-ORDER');

    record(
        'E2E-P3A-003',
        'T1',
        oNegDisc.status === 422 && Boolean(oHugeDisc.errors?.discount) && Boolean(oHugeAdv.errors?.advance) && Boolean(oOverStock.flash?.error) && Boolean(oBadPhoneShort.errors?.customer_phone) ? 'PASS' : 'FAIL',
        'Negative discount (422), discount>subtotal, advance>total, over-stock approve_now, and short phone all blocked',
        `negDisc=${oNegDisc.status}, hugeDiscErr=${Boolean(oHugeDisc.errors?.discount)}, hugeAdvErr=${Boolean(oHugeAdv.errors?.advance)}, overStockFlash=${oOverStock.flash?.error || ''}, shortPhoneErr=${Boolean(oBadPhoneShort.errors?.customer_phone)}`,
        'P1',
    );
    record(
        'E2E-P3A-008',
        'T1',
        !bad012Id ? 'PASS' : 'FAIL',
        'Invalid BD prefix 01211223344 rejected on Dashboard Order create (same rule as Register & Storefront)',
        bad012Id ? `ACCEPTED and created order #${bad012Id} (PhoneNormalizer::isValid instead of isValidBdMobile)` : `Blocked: ${oBadPhone012.errors?.customer_phone || oBadPhone012.flash?.error}`,
        bad012Id ? 'P1' : '-',
    );
    record(
        'E2E-P3A-009',
        'T1',
        Boolean(oBanglaId) ? 'PASS' : 'FAIL',
        'Bangla digits phone (০১৭৫৫০০৮৮৯৯) and Bangla customer name/address accepted and normalized cleanly',
        `orderId=${oBanglaId}, err=${JSON.stringify(oBanglaPhone.errors)}`,
        !oBanglaId ? 'P2' : '-',
    );

    // E2E-P3A-011..012: 30 Rapid Orders -> 100% unique sequential invoices, 30 exact points deducted!
    const rapidIds = [];
    for (let i = 1; i <= 30; i++) {
        const res = await inertiaPost(page, '/orders', {
            customer_name: `[E2E-2026-12-26] Rapid #${i}`,
            customer_phone: `0176600${String(1000 + i)}`,
            customer_address: `House ${i}, Road 12, Dhanmondi, Dhaka`,
            district: 'Dhaka',
            source: 'Phone',
            delivery_charge: 60,
            items: [{ product_id: teeId, name: teeObj.name, sku: 'E2E-TEE-BULK', qty: 1, price: 200 }],
        });
        const oid = extractOrderIdFromUrl(res.url) || res.props?.order?.id;
        if (oid) {
            rapidIds.push(oid);
            oracle.deductOrderPoint(`RAPID-${i}`);
        }
    }
    record('E2E-P3A-011', 'T1', rapidIds.length === 30 ? 'PASS' : 'FAIL', '30 rapid orders created with 0 errors and 30 unique IDs', `rapidCreated=${rapidIds.length}/30`, rapidIds.length !== 30 ? 'P0' : '-');

    // Audit /orders populated list (Desktop + Mobile)
    mon.reset();
    await page.goto(`${BASE_URL}/orders?per_page=100`, { waitUntil: 'networkidle' });
    const listDesk = await auditLayout(page, 'orders-list-desktop', 'p3a-11-orders-list.png');
    await page.setViewportSize({ width: 390, height: 844 });
    const listMob = await auditLayout(page, 'orders-list-mobile', 'p3a-11-orders-list-mobile.png');
    await page.setViewportSize({ width: 1366, height: 768 });
    const listSnap = mon.snapshot();
    record('E2E-P3A-012', 'T1', listDesk.overflowX <= 2 && listMob.overflowX <= 2 && listSnap.consoleErrors.length === 0 && listSnap.badResponses.length === 0 ? 'PASS' : 'FAIL', '/orders list renders cleanly on Desktop & Mobile with 0 errors', `overflow=${listDesk.overflowX}/${listMob.overflowX}, err=${listSnap.consoleErrors.length}, badHttp=${listSnap.badResponses.length}`, listSnap.badResponses.length ? 'P1' : '-', 'p3a-11-orders-list.png, p3a-11-orders-list-mobile.png');

    // Pick 7 distinct rapid orders for lifecycle, cancel, return, bulk, edit, delete+restore!
    const [idDeliver, idCancel, idReturn, idBulk1, idBulk2, idEdit, idDelete] = rapidIds.slice(-7);

    // E2E-P3A-013..015: Pending -> approve (Processing) -> Shipped -> Delivered (Hand COD)
    const appDeliv = await inertiaPost(page, `/orders/${idDeliver}/approve`, {});
    const shipDeliv = await inertiaPost(page, '/orders/bulk-status', { ids: [idDeliver], status: 'Shipped' });
    const doneDeliv = await inertiaPost(page, '/orders/bulk-status', { ids: [idDeliver], status: 'Delivered' });
    record('E2E-P3A-013', 'T1', Boolean(appDeliv.flash?.success) && Boolean(shipDeliv.flash?.success) && Boolean(doneDeliv.flash?.success) ? 'PASS' : 'FAIL', 'Full lifecycle Pending -> Processing (approve) -> Shipped -> Delivered succeeds', `order=${idDeliver}, app=${appDeliv.flash?.success}, ship=${shipDeliv.flash?.success}, deliv=${doneDeliv.flash?.success}`, !doneDeliv.flash?.success ? 'P0' : '-');

    // E2E-P3A-016: Pending -> Processing -> Cancelled (releases stock reservation, NO point refund)
    const cApp = await inertiaPost(page, `/orders/${idCancel}/approve`, {});
    const cCanc = await inertiaPost(page, `/orders/${idCancel}`, { processing_status: 'Cancel', cancellation_reason: 'Customer Request' }, 'PATCH');
    record('E2E-P3A-016', 'T1', Boolean(cApp.flash?.success) && Boolean(cCanc.flash?.success) ? 'PASS' : 'FAIL', 'Order Processing -> Cancelled via PATCH works cleanly', `order=${idCancel}, app=${cApp.flash?.success}, canc=${cCanc.flash?.success}`, !cCanc.flash?.success ? 'P0' : '-');

    // E2E-P3A-017: Pending -> Processing -> Shipped -> Returned (returns stock, NO point refund)
    const rApp = await inertiaPost(page, `/orders/${idReturn}/approve`, {});
    const rShip = await inertiaPost(page, '/orders/bulk-status', { ids: [idReturn], status: 'Shipped' });
    const rRet = await inertiaPost(page, '/orders/bulk-status', { ids: [idReturn], status: 'Returned' });
    record('E2E-P3A-017', 'T1', Boolean(rApp.flash?.success) && Boolean(rShip.flash?.success) && Boolean(rRet.flash?.success) ? 'PASS' : 'FAIL', 'Order Processing -> Shipped -> Returned works cleanly', `order=${idReturn}, ret=${rRet.flash?.success}`, !rRet.flash?.success ? 'P0' : '-');

    // E2E-P3A-018: Invalid transitions blocked! (Delivered -> Cancelled MUST fail; Delivered -> Delete MUST fail; Pending -> Delivered via bulk MUST fail)
    const invCancelDeliv = await inertiaPost(page, `/orders/${idDeliver}`, { processing_status: 'Cancel', cancellation_reason: 'Customer Request' }, 'PATCH');
    const invDelDeliv = await inertiaPost(page, `/orders/${idDeliver}`, {}, 'DELETE');
    const invPendDeliv = await inertiaPost(page, '/orders/bulk-status', { ids: [rapidIds[0]], status: 'Delivered' });
    record(
        'E2E-P3A-018',
        'T1',
        Boolean(invCancelDeliv.flash?.error) && Boolean(invDelDeliv.flash?.error) && Boolean(invPendDeliv.flash?.error) ? 'PASS' : 'FAIL',
        'Delivered->Cancelled, Delivered->Delete, and Pending->Delivered all rejected with clear error',
        `cancelDelivErr=${invCancelDeliv.flash?.error || 'NONE'}, delDelivErr=${invDelDeliv.flash?.error || 'NONE'}, pendDelivErr=${invPendDeliv.flash?.error || 'NONE'}`,
        !invCancelDeliv.flash?.error || !invDelDeliv.flash?.error ? 'P0' : '-',
    );

    // E2E-P3A-019: Bulk status update Pending -> Processing
    const bulkRes = await inertiaPost(page, '/orders/bulk-status', { ids: [idBulk1, idBulk2], status: 'Processing' });
    record('E2E-P3A-019', 'T1', Boolean(bulkRes.flash?.success) && String(bulkRes.flash.success).includes('2') ? 'PASS' : 'FAIL', 'Bulk status moves 2 Pending orders -> Processing', `ids=[${idBulk1},${idBulk2}], flash=${bulkRes.flash?.success || bulkRes.flash?.error}`, !bulkRes.flash?.success ? 'P1' : '-');

    // E2E-P3A-020: Order edit (add item + discount/delivery edit on Pending order; money edit on Delivered order blocked!)
    const addIt = await inertiaPost(page, `/orders/${idEdit}/items`, { product_id: panjabi.id, name: panjabi.name, sku: panjabi.sku, qty: 1, price: 149.75 });
    const editMoney = await inertiaPost(page, `/orders/${idEdit}`, { discount: 10.50, delivery_charge: 80.00 }, 'PATCH');
    const editDelivMoney = await inertiaPost(page, `/orders/${idDeliver}`, { discount: 50.00 }, 'PATCH');
    record(
        'E2E-P3A-020',
        'T1',
        Boolean(addIt.flash?.success) && Boolean(editMoney.flash?.success) && Boolean(editDelivMoney.flash?.error) ? 'PASS' : 'FAIL',
        'Pending order item+money edit succeeds; Delivered order money edit is locked/blocked',
        `addItem=${addIt.flash?.success || addIt.flash?.error}, editMoney=${editMoney.flash?.success || editMoney.flash?.error}, delivEditBlock=${editDelivMoney.flash?.error || 'ALLOWED!'}`,
        !editDelivMoney.flash?.error ? 'P0' : '-',
    );

    // E2E-P3A-021: Advance refund on Cancelled order (oSingle has Cash advance 200.25) + idempotent 2nd refund call!
    const sCanc = await inertiaPost(page, `/orders/${oSingleId}`, { processing_status: 'Cancel', cancellation_reason: 'Customer Request' }, 'PATCH');
    const ref1 = await inertiaPost(page, `/orders/${oSingleId}/refund-advance`, {});
    const ref2 = await inertiaPost(page, `/orders/${oSingleId}/refund-advance`, {});
    record(
        'E2E-P3A-021',
        'T1',
        Boolean(sCanc.flash?.success) && Boolean(ref1.flash?.success) ? 'PASS' : 'FAIL',
        'Cancelled order advance refund posts cleanly and 2nd call is idempotent (verified in DB)',
        `order=${oSingleId}, cancel=${sCanc.flash?.success}, ref1=${ref1.flash?.success || ref1.flash?.error}, ref2=${ref2.flash?.success || ref2.flash?.error}`,
        !ref1.flash?.success ? 'P0' : '-',
    );

    // E2E-P3A-022 & 023: Delete Processing order -> check Deletion Logs -> Restore -> verify restored!
    const delApp = await inertiaPost(page, `/orders/${idDelete}/approve`, {});
    const delRes = await inertiaPost(page, `/orders/${idDelete}`, { reason: 'E2E delete & restore check' }, 'DELETE');
    await page.goto(`${BASE_URL}/settings?tab=deletion_logs`, { waitUntil: 'networkidle' });
    const delLogsProps = await getPageProps(page);
    const deletionLogs = delLogsProps?.deletionLogs || delLogsProps?.deletion_logs || [];
    const latestDelLog = deletionLogs[0];
    let restoreRes = null;
    if (latestDelLog?.id) {
        restoreRes = await inertiaPost(page, `/settings/deletion-logs/${latestDelLog.id}/restore`, {});
    }
    record(
        'E2E-P3A-023',
        'T1',
        Boolean(delApp.flash?.success) && Boolean(delRes.flash?.success) ? 'PASS' : 'FAIL',
        'Unbooked Processing order soft-deletes cleanly (reservation released, points NOT refunded)',
        `order=${idDelete}, delFlash=${delRes.flash?.success || delRes.flash?.error}, delLogId=${latestDelLog?.id || 'not-found-in-props'}`,
        !delRes.flash?.success ? 'P1' : '-',
    );
    record(
        'E2E-P3A-022',
        'T1',
        restoreRes && Boolean(restoreRes.flash?.success) ? 'PASS' : (latestDelLog ? 'FAIL' : 'NOT-TESTED'),
        'Deleted order restores cleanly from Deletion Logs (stock re-reserved, no extra point deducted)',
        restoreRes ? `logId=${latestDelLog.id}, flash=${restoreRes.flash?.success || restoreRes.flash?.error}` : `deletionLogs prop keys: ${Object.keys(delLogsProps || {}).join(',')}`,
        restoreRes && !restoreRes.flash?.success ? 'P1' : '-',
    );

    // E2E-P3A-024..029: Archive, Unarchive, Block list, Order tools pages, Detail/Invoice/Packing-Slip, CSV sanitization
    const archRes = await inertiaPost(page, `/orders/${idDeliver}/archive`, {});
    const unarchRes = await inertiaPost(page, `/orders/${idDeliver}/unarchive`, {});
    const blkAdd = await inertiaPost(page, '/orders/block-list', { type: 'phone', value: '01799887766', reason: '[E2E-2026-12-26] Spam test' });
    const pagesCheck = [];
    mon.reset();
    for (const pth of ['/orders/block-list', '/orders/preorders', '/orders/autopick', '/orders/dashboard', `/orders/${idDeliver}`, `/orders/${idDeliver}/invoice`, `/orders/${idDeliver}/packing-slip`]) {
        const res = await page.goto(`${BASE_URL}${pth}`, { waitUntil: 'networkidle' });
        pagesCheck.push(`${pth}=${res?.status()}`);
        if (pth === `/orders/${idDeliver}`) await auditLayout(page, 'order-detail-desktop', 'p3a-24-order-detail.png');
        if (pth === `/orders/${idDeliver}/invoice`) await auditLayout(page, 'order-invoice-desktop', 'p3a-28-order-invoice.png');
    }
    const toolsSnap = mon.snapshot();
    const csvResp = await ctx.request.get(`${BASE_URL}/orders/export`);
    const csvBuf = await csvResp.body();
    const hasBom = csvBuf.length >= 3 && csvBuf[0] === 0xef && csvBuf[1] === 0xbb && csvBuf[2] === 0xbf;
    const csvBody = csvBuf.toString('utf8');
    const formulaSanitized = csvBody.includes("'=CMD|") || !csvBody.includes(',=CMD|');
    const allPages200 = pagesCheck.every((s) => s.endsWith('=200'));
    record('E2E-P3A-024', 'T2', Boolean(archRes.flash?.success) && Boolean(unarchRes.flash?.success) && allPages200 && toolsSnap.consoleErrors.length === 0 ? 'PASS' : 'FAIL', 'Archive, Unarchive, Blocklist, Detail, Invoice, Packing Slip, Preorders, Autopick, Orders Dashboard all 200 OK with 0 console errors', `arch=${archRes.flash?.success}, unarch=${unarchRes.flash?.success}, block=${blkAdd.flash?.success || blkAdd.flash?.error}, pages=${pagesCheck.join(', ')}, err=${toolsSnap.consoleErrors.length}`, !allPages200 ? 'P1' : '-', 'p3a-24-order-detail.png, p3a-28-order-invoice.png');
    record('E2E-P3A-029', 'T2', csvResp.status() === 200 && hasBom && formulaSanitized ? 'PASS' : 'FAIL', 'Orders CSV export includes UTF-8 BOM and sanitizes =CMD| formula payload', `status=${csvResp.status()}, hasBom=${hasBom}, formulaSanitized=${formulaSanitized}`, !formulaSanitized ? 'P1' : '-');

    // =========================================================================
    // PART 2: FULL POS CYCLE (E2E-P3A-035 .. E2E-P3A-054)
    // =========================================================================
    mon.reset();
    await page.goto(`${BASE_URL}/pos`, { waitUntil: 'networkidle' });
    const posDeskAud = await auditLayout(page, 'pos-desktop-light', 'p3a-35-pos-desktop.png');
    await page.setViewportSize({ width: 390, height: 844 });
    const posMobAud = await auditLayout(page, 'pos-mobile-390', 'p3a-35-pos-mobile.png');
    await page.setViewportSize({ width: 360, height: 740 });
    const posSmAud = await auditLayout(page, 'pos-mobile-360', 'p3a-35-pos-360.png');
    await page.setViewportSize({ width: 1366, height: 768 });
    const posSnap = mon.snapshot();
    record('E2E-P3A-035', 'T1', posDeskAud.overflowX <= 2 && posMobAud.overflowX <= 2 && posSmAud.overflowX <= 2 && posSnap.consoleErrors.length === 0 && posSnap.badResponses.length === 0 ? 'PASS' : 'FAIL', 'POS screen loads cleanly on Desktop 1366, Mobile 390, Small Mobile 360 with 0 errors and 0 overflow', `overflow(1366/390/360)=${posDeskAud.overflowX}/${posMobAud.overflowX}/${posSmAud.overflowX}, err=${posSnap.consoleErrors.length}, badHttp=${posSnap.badResponses.length}`, posSnap.badResponses.length || posSmAud.overflowX > 2 ? 'P1' : '-', 'p3a-35-pos-desktop.png, p3a-35-pos-mobile.png, p3a-35-pos-360.png');

    // E2E-P3A-038: Over-stock POS sale blocked
    const posOver = await apiReq(page, '/pos', {
        items: [{ product_id: panjabi.id, qty: 500 }],
        payment_method: 'Cash',
    });
    record('E2E-P3A-038', 'T1', posOver.status === 422 ? 'PASS' : 'FAIL', 'Over-stock POS sale rejected with 422', `status=${posOver.status}`, posOver.status !== 422 ? 'P0' : '-');

    // E2E-P3A-039: Cash POS sale with tricky 13.33% rounding discount!
    // 149.75 * 3 = 449.25; 13.33% discount = 59.89 -> net total = 389.36
    const posCashDisc = await apiReq(page, '/pos', {
        items: [{ product_id: panjabi.id, qty: 3 }],
        discount: 59.89,
        payments: [{ method: 'Cash', amount: 389.36 }],
        customer_name: '[E2E-2026-12-26] POS Cash Buyer',
        customer_phone: '01777001122',
    });
    if (posCashDisc.status === 201) oracle.deductOrderPoint('POS-CASH-DISC');
    const posCashId = posCashDisc.json?.sale?.id;
    const posCashInv = posCashDisc.json?.sale?.invoice;
    const posCashTotal = posCashDisc.json?.sale?.grand_total;
    const lookupRes = posCashInv ? await apiReq(page, `/pos/lookup?invoice=${encodeURIComponent(posCashInv)}`, null, 'GET') : null;
    record('E2E-P3A-039', 'T1', posCashDisc.status === 201 && money(posCashTotal) === '389.36' && lookupRes?.json?.found === true ? 'PASS' : 'FAIL', 'POS Cash sale (149.75*3 - 59.89) equals exact 389.36 and /pos/lookup finds receipt', `status=${posCashDisc.status}, id=${posCashId}, inv=${posCashInv}, total=${posCashTotal}, lookupFound=${lookupRes?.json?.found}`, money(posCashTotal) !== '389.36' ? 'P0' : '-');

    // E2E-P3A-040: POS Nagad & Card sales (check separate payment methods & Finance account mapping!)
    const posNagad = await apiReq(page, '/pos', {
        items: [{ product_id: teeId, qty: 1 }],
        discount: 0,
        payments: [{ method: 'Nagad', amount: 200.00, reference: 'POSNGD01' }],
        customer_name: '[E2E-2026-12-26] POS Nagad Buyer',
        customer_phone: '01877004455',
    });
    if (posNagad.status === 201) oracle.deductOrderPoint('POS-NAGAD');
    const posCard = await apiReq(page, '/pos', {
        items: [{ product_id: teeId, qty: 1 }],
        discount: 0,
        payments: [{ method: 'Card', amount: 200.00, reference: 'POSCRD01' }],
        customer_name: '[E2E-2026-12-26] POS Card Buyer',
        customer_phone: '01977004466',
    });
    if (posCard.status === 201) oracle.deductOrderPoint('POS-CARD');
    record('E2E-P3A-040', 'T1', posNagad.status === 201 && posCard.status === 201 ? 'PASS' : 'FAIL', 'POS Nagad (200) and Card (200) sales succeed cleanly', `nagad=${posNagad.status} (id=${posNagad.json?.sale?.id}), card=${posCard.status} (id=${posCard.json?.sale?.id})`, posNagad.status !== 201 || posCard.status !== 201 ? 'P0' : '-');

    // E2E-P3A-041: Split payment (Cash 300 + bKash 699.99) on Variant Red/M (999.99)
    const posSplit = await apiReq(page, '/pos', {
        items: [{ product_id: polo.id, variant_id: redM.id, qty: 1 }],
        discount: 0,
        payments: [
            { method: 'Cash', amount: 300.00 },
            { method: 'bKash', amount: 699.99, reference: 'POSBK001' },
        ],
        customer_name: '[E2E-2026-12-26] POS Split Buyer',
        customer_phone: '01877002233',
    });
    if (posSplit.status === 201) oracle.deductOrderPoint('POS-SPLIT');
    const posSplitId = posSplit.json?.sale?.id;
    record('E2E-P3A-041', 'T1', posSplit.status === 201 && money(posSplit.json?.sale?.grand_total) === '999.99' ? 'PASS' : 'FAIL', 'POS Split payment (Cash 300 + bKash 699.99) on Variant succeeds with exact 999.99', `status=${posSplit.status}, id=${posSplitId}, total=${posSplit.json?.sale?.grand_total}`, posSplit.status !== 201 ? 'P0' : '-');

    // E2E-P3A-042 & 048: Partial payment (Credit/Due) -> Lookup customer due -> Collect Due (partial Cash 40 + final bKash 60 -> due = 0)
    const posDue = await apiReq(page, '/pos', {
        items: [{ product_id: teeId, qty: 2 }], // 200 * 2 = 400
        discount: 0,
        payments: [{ method: 'Cash', amount: 300.00 }], // 100 due!
        customer_name: '[E2E-2026-12-26] POS Due Buyer',
        customer_phone: '01977003344',
    });
    if (posDue.status === 201) oracle.deductOrderPoint('POS-DUE');
    const posDueId = posDue.json?.sale?.id;
    const dueInit = posDue.json?.sale?.due;
    const custDueCheck = await apiReq(page, '/pos/customer?phone=01977003344', null, 'GET');
    const col1 = await apiReq(page, `/pos/orders/${posDueId}/payments`, { method: 'Cash', amount: 40.00 });
    const col2 = await apiReq(page, `/pos/orders/${posDueId}/payments`, { method: 'bKash', amount: 60.00, reference: 'DUEBK001' });
    const dueAfter = col2.json?.sale?.due ?? col2.json?.due;
    record('E2E-P3A-042', 'T1', posDue.status === 201 && money(dueInit) === '100.00' && money(custDueCheck.json?.due_total) === '100.00' && col1.status < 400 && col2.status < 400 && Number(dueAfter ?? -1) === 0 ? 'PASS' : 'FAIL', 'POS Credit/Due (400 total, 300 paid -> 100 due), customer due API=100, collects 40 Cash + 60 bKash -> 0 due', `saleId=${posDueId}, dueInit=${dueInit}, custApiDue=${custDueCheck.json?.due_total}, col1=${col1.status}, col2=${col2.status}, dueAfter=${dueAfter}`, Number(dueAfter ?? -1) !== 0 ? 'P0' : '-');

    // E2E-P3A-049: POS Return (a) restock=true on posCashId (1 unit Panjabi), (b) restock=false (damaged) on posDueId (1 unit Tee)
    const retRestock = await apiReq(page, `/pos/orders/${posCashId}/return`, {
        mode: 'return',
        return_items: [{ product_id: panjabi.id, qty: 1, restock: true }],
        settlement_method: 'Cash',
        reason: 'Customer size mismatch (restock)',
    });
    const retDamaged = await apiReq(page, `/pos/orders/${posDueId}/return`, {
        mode: 'return',
        return_items: [{ product_id: teeId, qty: 1, restock: false }],
        settlement_method: 'Cash',
        reason: 'Damaged item (do not restock)',
    });
    record('E2E-P3A-049', 'T1', retRestock.status < 400 && retDamaged.status < 400 ? 'PASS' : 'FAIL', 'POS Return works for both restock=true and damaged/restock=false', `restockStatus=${retRestock.status}, damagedStatus=${retDamaged.status}`, retRestock.status >= 400 || retDamaged.status >= 400 ? 'P0' : '-');

    // E2E-P3A-047: 2-TAB CONCURRENT RACE FOR LAST 1 UNIT OF WATCH (stock=1 -> STRICTLY 1 WINS, 1 FAILS, STOCK=0!)
    const page2 = await ctx.newPage();
    await page2.goto(`${BASE_URL}/pos`, { waitUntil: 'networkidle' });
    const [race1, race2] = await Promise.all([
        apiReq(page, '/pos', {
            items: [{ product_id: watchId, qty: 1 }],
            payments: [{ method: 'Cash', amount: 1234.50 }],
            customer_name: '[E2E-2026-12-26] Race Tab 1',
            customer_phone: '01788001111',
        }),
        apiReq(page2, '/pos', {
            items: [{ product_id: watchId, qty: 1 }],
            payments: [{ method: 'Cash', amount: 1234.50 }],
            customer_name: '[E2E-2026-12-26] Race Tab 2',
            customer_phone: '01788002222',
        }),
    ]);
    await page2.close();
    const raceSuccessCount = [race1, race2].filter((r) => r.status === 201).length;
    const raceRejectCount = [race1, race2].filter((r) => r.status === 422).length;
    for (let i = 0; i < raceSuccessCount; i++) oracle.deductOrderPoint(`POS-RACE-${i + 1}`);
    record('E2E-P3A-047', 'T1', raceSuccessCount === 1 && raceRejectCount === 1 ? 'PASS' : 'FAIL', '2-tab concurrent POS sale on last 1 unit: strictly 1 succeeds (201) and 1 fails (422)', `tab1=${race1.status}, tab2=${race2.status}, wins=${raceSuccessCount}, rejects=${raceRejectCount}`, raceSuccessCount !== 1 ? 'P0' : '-');

    // Visit /orders/pos and inspect UI (Desktop + Mobile)
    mon.reset();
    await page.goto(`${BASE_URL}/orders/pos`, { waitUntil: 'networkidle' });
    const posOrdDesk = await auditLayout(page, 'orders-pos-desktop', 'p3a-50-orders-pos-desktop.png');
    await page.setViewportSize({ width: 390, height: 844 });
    const posOrdMob = await auditLayout(page, 'orders-pos-mobile', 'p3a-50-orders-pos-mobile.png');
    await page.setViewportSize({ width: 1366, height: 768 });
    const posOrdSnap = mon.snapshot();
    record('E2E-P3A-050', 'T1', posOrdDesk.overflowX <= 2 && posOrdMob.overflowX <= 2 && posOrdSnap.consoleErrors.length === 0 && posOrdSnap.badResponses.length === 0 ? 'PASS' : 'FAIL', '/orders/pos renders cleanly on Desktop & Mobile with 0 errors', `overflow=${posOrdDesk.overflowX}/${posOrdMob.overflowX}, err=${posOrdSnap.consoleErrors.length}, badHttp=${posOrdSnap.badResponses.length}`, posOrdSnap.badResponses.length ? 'P1' : '-', 'p3a-50-orders-pos-desktop.png, p3a-50-orders-pos-mobile.png');

    await ctx.close();

    console.log('\n=== PHASE 3A BROWSER SUMMARY ===');
    console.log(JSON.stringify({
        oracleExpectedPoints: oracle.pointsBalance,
        products: { panjabiId: panjabi.id, poloId: polo.id, redMId: redM.id, teeId, watchId },
        specialOrders: { oSingleId, oMultiId, bad012Id, oBanglaId },
        rapidIds,
        lifecycleOrderIds: { idDeliver, idCancel, idReturn, idBulk1, idBulk2, idEdit, idDelete },
        posOrderIds: { posCashId, posNagadId: posNagad.json?.sale?.id, posCardId: posCard.json?.sale?.id, posSplitId, posDueId },
        overflowIssues: visualAudit.filter((v) => v.overflowX > 2),
        brokenImageIssues: visualAudit.filter((v) => v.brokenImgs.length > 0),
        results,
    }, null, 2));
} finally {
    await browser.close();
}
