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

async function inertiaPost(page, url, body = {}, method = 'POST') {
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
            body: JSON.stringify(body),
        });
        const j = await r.json().catch(() => null);
        return { status: r.status, url: r.url, flash: j?.props?.flash || null, errors: j?.props?.errors || null };
    }, { url, body, method });
}

async function createProduct(page, name, sku, stockQty = 1) {
    await page.goto(`${BASE_URL}/inventory/products`, { waitUntil: 'networkidle' });
    await page.evaluate(async ({ name, sku, stockQty }) => {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
        await fetch('/inventory/products', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ name, sku, type: 'single', price: 300, cost: 150, stock_qty: stockQty, manage_stock: true, is_active: true }),
        });
    }, { name, sku, stockQty });
    await page.goto(`${BASE_URL}/pos`, { waitUntil: 'networkidle' });
    return page.evaluate((sku) => {
        const prods = JSON.parse(document.getElementById('app')?.dataset?.page || '{}')?.props?.products || [];
        return prods.find((p) => p.sku === sku) || null;
    }, sku);
}

const ts = String(Date.now()).slice(-4);
const browser = await chromium.launch({ headless: true });

try {
    const ctx1 = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const ctx2 = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const p1 = await ctx1.newPage();
    const p2 = await ctx2.newPage();
    await Promise.all([login(p1), login(p2)]);

    // =========================================================================
    // RACE 1: Dashboard Order Create (approve_now=true) for Last 1 Unit
    // =========================================================================
    const prodDash = await createProduct(p1, `[E2E] Race Dash ${ts}`, `E2E-RDASH-${ts}`, 1);
    await Promise.all([
        p1.goto(`${BASE_URL}/orders/create`, { waitUntil: 'networkidle' }),
        p2.goto(`${BASE_URL}/orders/create`, { waitUntil: 'networkidle' }),
    ]);
    const [d1, d2] = await Promise.all([
        inertiaPost(p1, '/orders', {
            customer_name: '[E2E] Race Dash 1', customer_phone: '01791001111',
            customer_address: 'House 1, Mirpur, Dhaka', district: 'Dhaka', source: 'Facebook',
            approve_now: true, delivery_charge: 60,
            items: [{ product_id: prodDash.id, name: prodDash.name, sku: prodDash.sku, qty: 1, price: 300 }],
        }),
        inertiaPost(p2, '/orders', {
            customer_name: '[E2E] Race Dash 2', customer_phone: '01791002222',
            customer_address: 'House 2, Mirpur, Dhaka', district: 'Dhaka', source: 'Facebook',
            approve_now: true, delivery_charge: 60,
            items: [{ product_id: prodDash.id, name: prodDash.name, sku: prodDash.sku, qty: 1, price: 300 }],
        }),
    ]);

    // =========================================================================
    // RACE 2: Order Approve (2 Pending orders competing for Last 1 Unit)
    // =========================================================================
    const prodApp = await createProduct(p1, `[E2E] Race Approve ${ts}`, `E2E-RAPP-${ts}`, 1);
    await p1.goto(`${BASE_URL}/orders/create`, { waitUntil: 'networkidle' });
    const oA = await inertiaPost(p1, '/orders', {
        customer_name: '[E2E] Race App A', customer_phone: '01792001111',
        customer_address: 'House 3, Uttara, Dhaka', district: 'Dhaka', source: 'Facebook',
        delivery_charge: 60,
        items: [{ product_id: prodApp.id, name: prodApp.name, sku: prodApp.sku, qty: 1, price: 300 }],
    });
    const oB = await inertiaPost(p1, '/orders', {
        customer_name: '[E2E] Race App B', customer_phone: '01792002222',
        customer_address: 'House 4, Uttara, Dhaka', district: 'Dhaka', source: 'Facebook',
        delivery_charge: 60,
        items: [{ product_id: prodApp.id, name: prodApp.name, sku: prodApp.sku, qty: 1, price: 300 }],
    });
    const idA = Number(String(oA.url || '').match(/\/orders\/(\d+)/)?.[1] || 0);
    const idB = Number(String(oB.url || '').match(/\/orders\/(\d+)/)?.[1] || 0);
    await Promise.all([
        p1.goto(`${BASE_URL}/orders/${idA}`, { waitUntil: 'networkidle' }),
        p2.goto(`${BASE_URL}/orders/${idB}`, { waitUntil: 'networkidle' }),
    ]);
    const [a1, a2] = await Promise.all([
        inertiaPost(p1, `/orders/${idA}/approve`, {}),
        inertiaPost(p2, `/orders/${idB}/approve`, {}),
    ]);

    // =========================================================================
    // RACE 3: Add Item on 2 Processing Orders for Last 1 Unit
    // =========================================================================
    const prodAdd = await createProduct(p1, `[E2E] Race AddItem ${ts}`, `E2E-RADD-${ts}`, 1);
    await Promise.all([
        p1.goto(`${BASE_URL}/orders/4`, { waitUntil: 'networkidle' }),
        p2.goto(`${BASE_URL}/orders/45`, { waitUntil: 'networkidle' }),
    ]);
    const [add1, add2] = await Promise.all([
        inertiaPost(p1, '/orders/4/items', { product_id: prodAdd.id, name: prodAdd.name, sku: prodAdd.sku, qty: 1, price: 300 }),
        inertiaPost(p2, '/orders/45/items', { product_id: prodAdd.id, name: prodAdd.name, sku: prodAdd.sku, qty: 1, price: 300 }),
    ]);

    // =========================================================================
    // RACE 4: Update Item (qty 1 -> 2) on 2 Processing Orders for Last 1 Unit
    // =========================================================================
    const prodUpd = await createProduct(p1, `[E2E] Race UpdateItem ${ts}`, `E2E-RUPD-${ts}`, 3);
    await p1.goto(`${BASE_URL}/orders/4`, { waitUntil: 'networkidle' });
    await inertiaPost(p1, '/orders/4/items', { product_id: prodUpd.id, name: prodUpd.name, sku: prodUpd.sku, qty: 1, price: 300 });
    await p1.goto(`${BASE_URL}/orders/4`, { waitUntil: 'networkidle' });
    const item4Id = await p1.evaluate(({ pid, sku }) => {
        const items = JSON.parse(document.getElementById('app')?.dataset?.page || '{}')?.props?.order?.items || [];
        return items.find((i) => Number(i.product_id) === Number(pid) || i.sku === sku)?.id || 0;
    }, { pid: prodUpd.id, sku: prodUpd.sku });

    await p2.goto(`${BASE_URL}/orders/45`, { waitUntil: 'networkidle' });
    await inertiaPost(p2, '/orders/45/items', { product_id: prodUpd.id, name: prodUpd.name, sku: prodUpd.sku, qty: 1, price: 300 });
    await p2.goto(`${BASE_URL}/orders/45`, { waitUntil: 'networkidle' });
    const item45Id = await p2.evaluate(({ pid, sku }) => {
        const items = JSON.parse(document.getElementById('app')?.dataset?.page || '{}')?.props?.order?.items || [];
        return items.find((i) => Number(i.product_id) === Number(pid) || i.sku === sku)?.id || 0;
    }, { pid: prodUpd.id, sku: prodUpd.sku });

    const [upd1, upd2] = await Promise.all([
        inertiaPost(p1, `/orders/4/items/${item4Id}`, { qty: 2, price: 300 }, 'PATCH'),
        inertiaPost(p2, `/orders/45/items/${item45Id}`, { qty: 2, price: 300 }, 'PATCH'),
    ]);

    console.log(JSON.stringify({
        ts,
        raceDashCreate: {
            productId: prodDash.id,
            s1: { url: d1.url, flash: d1.flash, errors: d1.errors },
            s2: { url: d2.url, flash: d2.flash, errors: d2.errors },
        },
        raceOrderApprove: {
            productId: prodApp.id, orderIds: [idA, idB],
            s1: { flash: a1.flash, errors: a1.errors },
            s2: { flash: a2.flash, errors: a2.errors },
        },
        raceAddItem: {
            productId: prodAdd.id,
            s1: { flash: add1.flash, errors: add1.errors },
            s2: { flash: add2.flash, errors: add2.errors },
        },
        raceUpdateItem: {
            productId: prodUpd.id, itemIds: [item4Id, item45Id],
            s1: { flash: upd1.flash, errors: upd1.errors },
            s2: { flash: upd2.flash, errors: upd2.errors },
        },
    }, null, 2));

    await ctx1.close();
    await ctx2.close();
} finally {
    await browser.close();
}
