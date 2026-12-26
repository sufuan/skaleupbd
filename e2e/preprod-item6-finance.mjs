import { chromium } from '@playwright/test';
import fs from 'node:fs';

const BASE_URL = process.env.E2E_BASE_URL || 'https://simulation.scalenowbd.com';
const SECRETS_PATH = process.env.E2E_SECRETS_PATH || 'C:/Users/Abu Sufian/e2e-secrets.json';
const secrets = JSON.parse(fs.readFileSync(SECRETS_PATH, 'utf8').replace(/^\uFEFF/, ''));
const SELLER_A = secrets.seller_a;

async function login(page) {
    await page.goto(`${BASE_URL}/admin/login`, { waitUntil: 'networkidle' });
    await page.fill('input#email', SELLER_A.email);
    await page.fill('input#password', SELLER_A.password);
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
        const j = await r.json().catch(() => null);
        return { status: r.status, url: r.url, flash: j?.props?.flash || null, errors: j?.props?.errors || null, props: j?.props || null };
    }, { url, body, method });
}

async function getCashBal(page) {
    await page.goto(`${BASE_URL}/finance/accounts`, { waitUntil: 'networkidle' });
    return page.evaluate(() => {
        const accs = JSON.parse(document.getElementById('app')?.dataset?.page || '{}')?.props?.accounts || [];
        const c = accs.find((a) => a.id === 3);
        return Number(c?.balance_exact ?? c?.balance ?? 0);
    });
}

const browser = await chromium.launch({ headless: true });

try {
    const ctx = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const page = await ctx.newPage();
    await login(page);

    const cash0 = await getCashBal(page);

    // 1. COURIER INVOICE UPLOAD (FAKE CSV FOR OB32: COD 260, Paid 200) -> UPLOAD TWICE TO VERIFY NO DOUBLE POST!
    await page.goto(`${BASE_URL}/delivery/invoice`, { waitUntil: 'networkidle' });
    const fakeCsv = 'Invoice,Paid Amount\nOB32,200.00\n';
    const preview1 = await page.evaluate(async (csvText) => {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
        const fd = new FormData();
        fd.append('file', new File([csvText], 'fake-courier-statement.csv', { type: 'text/csv' }));
        const r = await fetch('/delivery/invoice/preview', {
            method: 'POST', credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: fd,
        });
        return { status: r.status, json: await r.json().catch(() => null) };
    }, fakeCsv);

    const confirm1 = await inertiaReq(page, '/delivery/invoice/confirm', {
        lines: preview1.json?.lines || [{ invoice: 'OB32', paid_amount: 200 }],
        source: 'upload',
        deposit_account: 'Cash',
    });
    const cashAfterCourier1 = await getCashBal(page);

    // Upload & Confirm the EXACT SAME parcel OB32 a 2nd time -> MUST NOT double-post!
    await page.goto(`${BASE_URL}/delivery/invoice`, { waitUntil: 'networkidle' });
    const confirm2 = await inertiaReq(page, '/delivery/invoice/confirm', {
        lines: [{ invoice: 'OB32', paid_amount: 200 }],
        source: 'upload',
        deposit_account: 'Cash',
    });
    const cashAfterCourier2 = await getCashBal(page);

    // 2. ORDER RESTORE WITH ADVANCE (create Pending order with ৳150 Cash advance -> delete -> restore!)
    await page.goto(`${BASE_URL}/orders/create`, { waitUntil: 'networkidle' });
    const ordAdv = await inertiaReq(page, '/orders', {
        customer_name: '[E2E] Advance Restore Check',
        customer_phone: '01793001122',
        customer_address: 'House 8, Banani, Dhaka',
        district: 'Dhaka',
        source: 'Facebook',
        delivery_charge: 60,
        advance: 150.00,
        payment_method: 'Cash',
        items: [{ product_id: 4, name: '[E2E-2026-12-26] Bulk Test Tee', sku: 'E2E-TEE-BULK', qty: 1, price: 200 }],
    });
    const ordAdvId = Number(String(ordAdv.url || '').match(/\/orders\/(\d+)/)?.[1] || 0);
    const cashAfterOrdAdv = await getCashBal(page);

    // Delete order -> advance should reverse (-150)!
    await page.goto(`${BASE_URL}/orders/${ordAdvId}`, { waitUntil: 'networkidle' });
    const delOrdAdv = await inertiaReq(page, `/orders/${ordAdvId}`, { reason: 'E2E Item 6 advance restore check' }, 'DELETE');
    const cashAfterDelAdv = await getCashBal(page);

    // Find newest deletion log ID via /settings?tab=security or settings props -> wait, we know #1 was OB35, so this is #2! Let's check /settings deletion logs or restore #2!
    await page.goto(`${BASE_URL}/settings`, { waitUntil: 'networkidle' });
    const restOrdAdv = await inertiaReq(page, '/settings/deletion-logs/2/restore', {});
    const cashAfterRestAdv = await getCashBal(page);

    // 3. DELIVERED ORDER MONEY EDIT CHECK (OB29 is Hand-COD Delivered: try editing discount/delivery_charge)
    await page.goto(`${BASE_URL}/orders/29`, { waitUntil: 'networkidle' });
    const editDeliv = await inertiaReq(page, '/orders/29', { delivery_charge: 100, discount: 20 }, 'PATCH');

    // 4. DAMAGED STOCK CHECK: record -1 Damage on Bulk Test Tee (#4, cost 100) and check Finance P&L damageLoss!
    await page.goto(`${BASE_URL}/reports`, { waitUntil: 'networkidle' });
    const plBeforeDmg = await page.evaluate(() => JSON.parse(document.getElementById('app')?.dataset?.page || '{}')?.props);
    await page.goto(`${BASE_URL}/inventory/products`, { waitUntil: 'networkidle' });
    const dmgAdj = await inertiaReq(page, '/inventory/products/4/adjust', { delta: -1, reason: 'Damage', note: 'E2E Item 6 damage cost test' });
    await page.goto(`${BASE_URL}/reports`, { waitUntil: 'networkidle' });
    const plAfterDmg = await page.evaluate(() => JSON.parse(document.getElementById('app')?.dataset?.page || '{}')?.props);

    // 5. CHECK AD SPEND LINE IN /reports P&L!
    const plRows = plAfterDmg?.rows || [];

    console.log(JSON.stringify({
        cash0,
        courierUpload: {
            previewOk: preview1.json?.ok,
            previewMatched: preview1.json?.matched?.length,
            confirm1Flash: confirm1.flash,
            cashAfterCourier1,
            delta1: Number((cashAfterCourier1 - cash0).toFixed(2)),
            confirm2Flash: confirm2.flash,
            cashAfterCourier2,
            delta2: Number((cashAfterCourier2 - cashAfterCourier1).toFixed(2)),
        },
        advanceRestore: {
            ordAdvId,
            cashBefore: cashAfterCourier2,
            cashAfterCreate: cashAfterOrdAdv,
            createDelta: Number((cashAfterOrdAdv - cashAfterCourier2).toFixed(2)),
            delFlash: delOrdAdv.flash,
            cashAfterDelete: cashAfterDelAdv,
            deleteDelta: Number((cashAfterDelAdv - cashAfterOrdAdv).toFixed(2)),
            restoreStatus: restOrdAdv.status,
            restoreFlash: restOrdAdv.flash,
            cashAfterRestore: cashAfterRestAdv,
            restoreDelta: Number((cashAfterRestAdv - cashAfterDelAdv).toFixed(2)),
        },
        deliveredEditBlock: editDeliv.flash,
        damageLoss: {
            adjFlash: dmgAdj.flash,
            beforeRows: (plBeforeDmg?.rows || []).filter((r) => /Damage|Ad cost|Net profit/i.test(r.label)),
            afterRows: plRows.filter((r) => /Damage|Ad cost|Net profit/i.test(r.label)),
        },
    }, null, 2));

    await ctx.close();
} finally {
    await browser.close();
}
