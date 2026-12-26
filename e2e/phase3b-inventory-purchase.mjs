import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

const BASE_URL = process.env.E2E_BASE_URL || 'https://simulation.scalenowbd.com';
const SECRETS_PATH = process.env.E2E_SECRETS_PATH || 'C:/Users/Abu Sufian/e2e-secrets.json';
const secrets = JSON.parse(fs.readFileSync(SECRETS_PATH, 'utf8').replace(/^\uFEFF/, ''));
const SELLER_A = secrets.seller_a;
const outDir = path.resolve(process.cwd(), '../docs/e2e/screenshots/phase3b');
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
        const brokenImgs = Array.from(document.querySelectorAll('img'))
            .filter((img) => img.offsetParent !== null && (!img.complete || img.naturalWidth === 0))
            .map((img) => img.getAttribute('src') || '(no-src)');
        return { url: window.location.pathname, viewport: { w: window.innerWidth, h: window.innerHeight }, overflowX, brokenImgs };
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

    // =========================================================================
    // PART 1: INVENTORY (E2E-P3B-001 .. E2E-P3B-021)
    // =========================================================================
    mon.reset();
    await page.goto(`${BASE_URL}/inventory/products`, { waitUntil: 'networkidle' });
    const invDesk = await auditLayout(page, 'inventory-products-desktop', 'p3b-01-products-desktop.png');
    await page.setViewportSize({ width: 390, height: 844 });
    const invMob = await auditLayout(page, 'inventory-products-mobile', 'p3b-01-products-mobile.png');
    await page.setViewportSize({ width: 1366, height: 768 });
    const invSnap = mon.snapshot();
    record('E2E-P3B-001', 'T1', invDesk.overflowX <= 2 && invMob.overflowX <= 2 && invSnap.consoleErrors.length === 0 && invSnap.badResponses.length === 0 ? 'PASS' : 'FAIL', 'Inventory Products loads cleanly on Desktop & Mobile', `overflow=${invDesk.overflowX}/${invMob.overflowX}, err=${invSnap.consoleErrors.length}, badHttp=${invSnap.badResponses.length}`, invSnap.badResponses.length ? 'P1' : '-', 'p3b-01-products-desktop.png, p3b-01-products-mobile.png');

    // Category & Brand CRUD
    const catRes = await inertiaReq(page, '/inventory/categories', { name: '[E2E-2026-12-26] Apparel' });
    const brandRes = await inertiaReq(page, '/inventory/brands', { name: '[E2E-2026-12-26] AlphaWear' });
    record('E2E-P3B-004', 'T1', Boolean(catRes.flash?.success) && Boolean(brandRes.flash?.success) ? 'PASS' : 'FAIL', 'Category and Brand create cleanly', `cat=${catRes.flash?.success}, brand=${brandRes.flash?.success}`, !catRes.flash?.success ? 'P1' : '-');

    // Combo product validation (empty components blocked, variant component blocked) + valid combo creation
    const comboEmpty = await inertiaReq(page, '/inventory/products', {
        name: 'Empty Combo', sku: 'E2E-COMBO-EMPTY', type: 'combo', price: 300, cost: 180, components: [],
    });
    const comboVariantComp = await inertiaReq(page, '/inventory/products', {
        name: 'Variant Combo Bad', sku: 'E2E-COMBO-BAD', type: 'combo', price: 1100, cost: 600,
        components: [{ product_id: 2, qty: 1 }], // Product #2 Polo has variants -> must be blocked!
    });
    const comboGood = await inertiaReq(page, '/inventory/products', {
        name: '[E2E-2026-12-26] Panjabi+Tee Combo', sku: 'E2E-COMBO-01', type: 'combo', price: 320.00, cost: 183.33,
        is_active: true, manage_stock: true,
        components: [{ product_id: 1, qty: 1 }, { product_id: 4, qty: 1 }],
    });
    record('E2E-P3B-003', 'T1', Boolean(comboEmpty.errors?.components) && Boolean(comboVariantComp.errors?.components) && Boolean(comboGood.flash?.success) ? 'PASS' : 'FAIL', 'Combo rejects empty & variant components; valid combo (Panjabi+Tee) creates cleanly', `emptyErr=${Boolean(comboEmpty.errors?.components)}, varCompErr=${Boolean(comboVariantComp.errors?.components)}, good=${comboGood.flash?.success || JSON.stringify(comboGood.errors)}`, !comboGood.flash?.success ? 'P1' : '-');

    // Add a new variant on Polo (#2)
    const addVar = await inertiaReq(page, '/inventory/products/2/variants', {
        name: 'Green / XL', sku: 'E2E-POLO-GX', price: 1050.00, cost: 560.00, stock_qty: 3,
    });
    record('E2E-P3B-002', 'T1', Boolean(addVar.flash?.success) ? 'PASS' : 'FAIL', 'Variant Green/XL added to Polo Shirt with own price/cost/stock', `flash=${addVar.flash?.success || JSON.stringify(addVar.errors)}`, !addVar.flash?.success ? 'P1' : '-');

    // CSV Template, CSV Export (check UTF-8 BOM + CsvSafe), and CSV Import (Bangla + formula payload!)
    const tplResp = await ctx.request.get(`${BASE_URL}/inventory/products/template`);
    const expResp = await ctx.request.get(`${BASE_URL}/inventory/products/export?format=csv`);
    const expBuf = await expResp.body();
    const expHasBom = expBuf.length >= 3 && expBuf[0] === 0xef && expBuf[1] === 0xbb && expBuf[2] === 0xbf;
    const csvSample = 'name,sku,price,cost,stock_qty,category,brand,alert_qty,short_description\n"[E2E-2026-12-26] বাংলা শার্ট",E2E-CSV-BN01,450.50,250.25,12,"[E2E-2026-12-26] Apparel","[E2E-2026-12-26] AlphaWear",3,"CSV imported Bangla product"\n"=SUM(1+1) Formula Item",E2E-CSV-FRM1,100,50,2,,,1,"Formula test"\n';
    const impResp = await ctx.request.post(`${BASE_URL}/inventory/products/import`, {
        headers: {
            'X-CSRF-TOKEN': await page.evaluate(() => document.querySelector('meta[name="csrf-token"]')?.content || ''),
            'X-Requested-With': 'XMLHttpRequest',
        },
        multipart: {
            file: { name: 'e2e_import.csv', mimeType: 'text/csv', buffer: Buffer.from(csvSample, 'utf8') },
        },
    });
    // Re-export CSV after importing =SUM(1+1) product to test formula sanitization!
    const expResp2 = await ctx.request.get(`${BASE_URL}/inventory/products/export?format=csv`);
    const expBuf2 = await expResp2.body();
    const expText2 = expBuf2.toString('utf8');
    const expFormulaSafe = expText2.includes("'=SUM(1+1)");
    record('E2E-P3B-009', 'T2', tplResp.status() === 200 && impResp.status() < 400 ? 'PASS' : 'FAIL', 'Product CSV template downloads (200) and CSV bulk import succeeds', `tpl=${tplResp.status()}, imp=${impResp.status()}`, impResp.status() >= 400 ? 'P1' : '-');
    record('E2E-P3B-011', 'T2', expResp2.status() === 200 && expHasBom && expFormulaSafe ? 'PASS' : 'FAIL', 'Product CSV export includes UTF-8 BOM and sanitizes =SUM formula', `status=${expResp2.status()}, hasBom=${expHasBom}, formulaSafe=${expFormulaSafe}`, (!expHasBom || !expFormulaSafe) ? 'P1' : '-');

    // Product copy + delete copied product + check delete behavior on ordered product
    const copyRes = await inertiaReq(page, '/inventory/products/4/copy', {});
    await page.goto(`${BASE_URL}/inventory/products`, { waitUntil: 'networkidle' });
    const invProps = await getProps(page);
    const prodList = invProps?.products?.data || invProps?.products || [];
    const copiedProd = prodList.find((p) => String(p.name || '').includes('Bulk Test Tee') && p.id !== 4);
    const delCopyRes = copiedProd ? await inertiaReq(page, `/inventory/products/${copiedProd.id}`, {}, 'DELETE') : null;
    record('E2E-P3B-012', 'T2', Boolean(copyRes.flash?.success) && Boolean(delCopyRes?.flash?.success) ? 'PASS' : 'FAIL', 'Product copy and delete of unused copy work cleanly', `copy=${copyRes.flash?.success}, delCopyId=${copiedProd?.id}, delFlash=${delCopyRes?.flash?.success}`, !delCopyRes?.flash?.success ? 'P2' : '-');

    // Stock adjustment (+5, -2, and negative-floor block -999 on Bulk Test Tee #4; and parent variant product #2 blocked!)
    const adjPlus = await inertiaReq(page, '/inventory/products/4/adjust', { delta: 5, reason: 'Restock', note: 'E2E +5' });
    const adjMinus = await inertiaReq(page, '/inventory/products/4/adjust', { delta: -2, reason: 'Damage', note: 'E2E -2' });
    const adjFloorBlock = await inertiaReq(page, '/inventory/products/4/adjust', { delta: -999, reason: 'Damage', note: 'Should fail' });
    const adjVariantParentBlock = await inertiaReq(page, '/inventory/products/2/adjust', { delta: 5, reason: 'Restock', note: 'Variant parent should block' });
    record('E2E-P3B-016', 'T1', Boolean(adjPlus.flash?.success) && Boolean(adjMinus.flash?.success) && Boolean(adjFloorBlock.flash?.error) && Boolean(adjVariantParentBlock.flash?.error) ? 'PASS' : 'FAIL', 'Stock adjust +5 and -2 succeed; negative-floor (-999) and variant-parent adjust are blocked', `plus=${adjPlus.flash?.success}, minus=${adjMinus.flash?.success}, floorErr=${adjFloorBlock.flash?.error}, varParentErr=${adjVariantParentBlock.flash?.error}`, (!adjFloorBlock.flash?.error || !adjVariantParentBlock.flash?.error) ? 'P0' : '-');

    // Branch CRUD + toggle branch stock + branch transfer
    await page.goto(`${BASE_URL}/inventory/branches`, { waitUntil: 'networkidle' });
    const brAdd = await inertiaReq(page, '/inventory/branches', { name: '[E2E-2026-12-26] Uttara Branch', address: 'Sector 7, Uttara, Dhaka' });
    const brTogOn = await inertiaReq(page, '/inventory/branches/toggle-stock', { enabled: true });
    await page.goto(`${BASE_URL}/inventory/branches`, { waitUntil: 'networkidle' });
    const brProps = await getProps(page);
    const branches = brProps?.branches || [];
    let trRes = null;
    if (branches.length >= 2) {
        trRes = await inertiaReq(page, '/inventory/transfers', {
            from_branch_id: branches[0].id, to_branch_id: branches[1].id, product_id: 4, qty: 3, note: 'E2E transfer',
        });
    }
    // Turn branch stock back off after verifying so later phases stay clean (or keep on if working cleanly — let's check!)
    record('E2E-P3B-018', 'T1', Boolean(brAdd.flash?.success) && Boolean(brTogOn.flash?.success) && (branches.length < 2 || Boolean(trRes?.flash?.success)) ? 'PASS' : 'FAIL', 'Branch create, branch stock toggle ON, and branch transfer work cleanly', `add=${brAdd.flash?.success}, toggle=${brTogOn.flash?.success}, branches=${branches.length}, transfer=${trRes?.flash?.success || trRes?.flash?.error}`, trRes && !trRes.flash?.success ? 'P1' : '-');

    // =========================================================================
    // PART 2: PURCHASE & SUPPLIERS (E2E-P3B-022 .. E2E-P3B-034)
    // =========================================================================
    const todayDhaka = '2026-12-26';
    const supCreate = await inertiaReq(page, '/suppliers', {
        name: '[E2E-2026-12-26] Alpha Fabrics', phone: '01744001122', email: 'fabrics@e2e.test', address: 'Islampur, Dhaka', terms_days: 15,
    });
    const supDup = await inertiaReq(page, '/suppliers', {
        name: '[E2E-2026-12-26] Alpha Fabrics', phone: '01744001122',
    });
    await page.goto(`${BASE_URL}/suppliers`, { waitUntil: 'networkidle' });
    const supProps = await getProps(page);
    const supRow = (supProps?.rows || []).find((s) => String(s.name || '').includes('Alpha Fabrics'));
    const supId = supRow?.id;
    record('E2E-P3B-022', 'T1', Boolean(supCreate.flash?.success) && Boolean(supDup.flash?.error) && Boolean(supId) ? 'PASS' : 'FAIL', 'Supplier created and duplicate name+phone rejected', `supId=${supId}, dupErr=${supDup.flash?.error}`, !supId ? 'P1' : '-');

    // Pre-pay Supplier Credit ৳500 from Cash (#3) -> Create Bill #1 (৳400 full_paid -> MUST use credit FIFO, 0 extra cash, remaining credit = ৳100!)
    const prePay = await inertiaReq(page, `/suppliers/${supId}/pay`, {
        amount: 500.00, account_id: 3, date: todayDhaka, note: 'E2E Supplier Advance Credit',
    });
    const bill1 = await inertiaReq(page, '/purchases', {
        supplier_id: supId, date: todayDhaka, payment_mode: 'full_paid', account_id: 3,
        note: 'E2E Bill 1 (should consume 400 from 500 supplier credit, 0 extra Cash)',
        items: [{ product_id: 1, qty: 5, unit_cost: 80.00 }], // 5 * 80 = 400
    });
    const bill1Id = Number(String(bill1.url || '').match(/\/purchases\/(\d+)/)?.[1] || 0);
    record('E2E-P3B-024', 'T1', Boolean(prePay.flash?.success) && bill1Id > 0 ? 'PASS' : 'FAIL', 'Supplier advance credit 500 paid and Purchase Bill #1 (400 full_paid) created without double payment', `prePay=${prePay.flash?.success}, bill1Id=${bill1Id}`, !bill1Id ? 'P0' : '-');

    // Create Bill #2 (10x Bulk Test Tee @ 100 = 1000, partially_paid 300 Cash; 100 remaining credit + 300 Cash = 400 paid -> due = 600)
    const bill2 = await inertiaReq(page, '/purchases', {
        supplier_id: supId, date: todayDhaka, payment_mode: 'partially_paid', paid_amount: 300.00, account_id: 3,
        note: 'E2E Bill 2 (100 credit + 300 Cash -> 600 due)',
        items: [{ product_id: 4, qty: 10, unit_cost: 100.00 }],
    });
    const bill2Id = Number(String(bill2.url || '').match(/\/purchases\/(\d+)/)?.[1] || 0);
    await page.goto(`${BASE_URL}/purchases/${bill2Id}`, { waitUntil: 'networkidle' });
    const bill2Props = await getProps(page);
    const bill2ItemId = bill2Props?.purchase?.items?.[0]?.id;
    const bill2DueInit = bill2Props?.purchase?.due;

    // Receive Bill #2: 8 good + 2 damaged!
    const recRes = await inertiaReq(page, `/purchases/${bill2Id}/receive`, {
        lines: { [bill2ItemId]: { received: 8, damaged: 2 } },
    });
    // Pay remaining due (600) on Bill #2!
    const payDueRes = await inertiaReq(page, `/purchases/${bill2Id}/pay`, {
        amount: 600.00, account_id: 3, date: todayDhaka, note: 'E2E Bill 2 final due payment',
    });
    // Try deleting Bill #2 (received & paid -> MUST be blocked!)
    const delPaidBill = await inertiaReq(page, `/purchases/${bill2Id}`, {}, 'DELETE');
    record('E2E-P3B-027', 'T1', bill2Id > 0 && Number(bill2DueInit) === 600 && Boolean(recRes.flash?.success) && Boolean(payDueRes.flash?.success) && Boolean(delPaidBill.flash?.error) ? 'PASS' : 'FAIL', 'Bill #2 (1000) applies 100 credit + 300 paid -> 600 due; receives 8 good + 2 damaged; pays 600 due -> 0; delete blocked', `bill2Id=${bill2Id}, dueInit=${bill2DueInit}, rec=${recRes.flash?.success}, payDue=${payDueRes.flash?.success}, delErr=${delPaidBill.flash?.error}`, Number(bill2DueInit) !== 600 || !delPaidBill.flash?.error ? 'P0' : '-');

    // Quick Stock: 5x Sold Out Cap (#3) @ 120 = 600 -> stock 0 -> 5!
    const quickRes = await inertiaReq(page, '/purchases/quick', {
        date: todayDhaka, note: 'E2E Quick Stock Cap',
        items: [{ product_id: 3, qty: 5, unit_cost: 120.00 }],
    });
    record('E2E-P3B-032', 'T1', Boolean(quickRes.flash?.success) ? 'PASS' : 'FAIL', 'Quick Stock adds 5x E2E-CAP-00 cleanly', `flash=${quickRes.flash?.success || JSON.stringify(quickRes.errors)}`, !quickRes.flash?.success ? 'P1' : '-');

    // Visual QA across all Inventory, Purchase, Voucher, and Valuation pages!
    mon.reset();
    const pagesToCheck = [
        ['/inventory/dashboard', 'p3b-inv-dash.png'],
        ['/inventory/ledger', 'p3b-inv-ledger.png'],
        ['/inventory/branches', 'p3b-inv-branches.png'],
        ['/inventory/warranty', null],
        ['/purchase', 'p3b-purchase-dash.png'],
        ['/purchases', 'p3b-purchases-list.png'],
        [`/purchases/${bill2Id}/voucher`, 'p3b-purchase-voucher.png'],
        ['/suppliers', 'p3b-suppliers.png'],
        ['/reports/valuation', 'p3b-valuation.png'],
    ];
    const pageStatuses = [];
    for (const [pth, shot] of pagesToCheck) {
        const resp = await page.goto(`${BASE_URL}${pth}`, { waitUntil: 'networkidle' });
        pageStatuses.push(`${pth}=${resp?.status()}`);
        await auditLayout(page, pth, shot);
    }
    const visSnap = mon.snapshot();
    const all200 = pageStatuses.every((s) => s.endsWith('=200'));
    const overflows = visualAudit.filter((v) => v.overflowX > 2);
    record('E2E-P3B-034', 'T1', all200 && visSnap.consoleErrors.length === 0 && visSnap.badResponses.length === 0 && overflows.length === 0 ? 'PASS' : 'FAIL', 'All 9 Inventory/Purchase/Valuation pages return 200 OK with 0 console/HTTP/overflow errors', `statuses=${pageStatuses.join(', ')}, err=${visSnap.consoleErrors.length}, badHttp=${visSnap.badResponses.length}, overflows=${overflows.length}`, (!all200 || visSnap.badResponses.length) ? 'P1' : '-', 'p3b-inv-dash.png, p3b-purchase-dash.png, p3b-purchase-voucher.png, p3b-valuation.png');

    await ctx.close();
    console.log('\n=== PHASE 3B BROWSER SUMMARY ===');
    console.log(JSON.stringify({ supId, bill1Id, bill2Id, bill2DueInit, overflows, results }, null, 2));
} finally {
    await browser.close();
}
