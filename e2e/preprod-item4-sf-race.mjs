import { chromium } from '@playwright/test';
import fs from 'node:fs';

const BASE_URL = 'https://simulation.scalenowbd.com';
const SF_URL = 'http://e2e-alpha-1226.scalenowbd.com:8798';
const SECRETS_PATH = 'C:/Users/Abu Sufian/e2e-secrets.json';
const secrets = JSON.parse(fs.readFileSync(SECRETS_PATH, 'utf8').replace(/^\uFEFF/, ''));
const SELLER_A = secrets.seller_a;

const ts = String(Date.now()).slice(-4);
const browser = await chromium.launch({
    headless: true,
    args: ['--host-resolver-rules=MAP e2e-alpha-1226.scalenowbd.com 127.0.0.1'],
});

try {
    // 1. Create a fresh stock=1 product on Seller A
    const sCtx = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const sPage = await sCtx.newPage();
    await sPage.goto(`${BASE_URL}/admin/login`, { waitUntil: 'networkidle' });
    await sPage.fill('input#email', SELLER_A.email);
    await sPage.fill('input#password', SELLER_A.password);
    await Promise.all([
        sPage.waitForURL((u) => !u.pathname.includes('/admin/login'), { timeout: 25000 }),
        sPage.click('button[type="submit"]'),
    ]);
    await sPage.goto(`${BASE_URL}/inventory/products`, { waitUntil: 'networkidle' });
    const sku = `E2E-RSF-${ts}`;
    await sPage.evaluate(async ({ name, sku }) => {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
        await fetch('/inventory/products', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ name, sku, type: 'single', price: 350, cost: 180, stock_qty: 1, manage_stock: true, is_active: true }),
        });
    }, { name: `[E2E] Race SF ${ts}`, sku });
    await sPage.goto(`${BASE_URL}/pos`, { waitUntil: 'networkidle' });
    const prod = await sPage.evaluate((sku) => {
        const prods = JSON.parse(document.getElementById('app')?.dataset?.page || '{}')?.props?.products || [];
        return prods.find((p) => p.sku === sku) || null;
    }, sku);
    await sCtx.close();

    // 2. Open 2 separate guest browser sessions on the product page over the SSH tunnel
    const g1 = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const g2 = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const gp1 = await g1.newPage();
    const gp2 = await g2.newPage();
    await Promise.all([
        gp1.goto(`${SF_URL}/p/${prod.id}`, { waitUntil: 'networkidle' }),
        gp2.goto(`${SF_URL}/p/${prod.id}`, { waitUntil: 'networkidle' }),
    ]);

    const checkout = async (pg, name, phone, idem) => {
        return pg.evaluate(async ({ productId, name, phone, idem }) => {
            const token = document.querySelector('input[name="_token"]')?.value || '';
            const fd = new URLSearchParams();
            fd.set('_token', token);
            fd.set('product_id', String(productId));
            fd.set('qty', '1');
            fd.set('customer_name', name);
            fd.set('customer_phone', phone);
            fd.set('customer_address', 'House 12, Road 4, Uttara Sector 7, Dhaka');
            fd.set('district', 'Dhaka');
            fd.set('idem', idem);
            const r = await fetch('/order', {
                method: 'POST', credentials: 'same-origin', redirect: 'follow',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: fd.toString(),
            });
            return { status: r.status, url: r.url, isSuccess: r.url.includes('/order-success/') };
        }, { productId: prod.id, name, phone, idem });
    };

    const [r1, r2] = await Promise.all([
        checkout(gp1, `[E2E] SF Race Buyer 1`, '01794001111', `sf-race-1-${ts}`),
        checkout(gp2, `[E2E] SF Race Buyer 2`, '01794002222', `sf-race-2-${ts}`),
    ]);

    await g1.close();
    await g2.close();
    console.log(JSON.stringify({ productId: prod.id, sku, buyer1: r1, buyer2: r2, bothSucceeded: r1.isSuccess && r2.isSuccess }, null, 2));
} finally {
    await browser.close();
}
