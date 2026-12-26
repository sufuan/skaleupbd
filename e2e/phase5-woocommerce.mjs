import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

const BASE_URL = process.env.E2E_BASE_URL || 'https://simulation.scalenowbd.com';
const SECRETS_PATH = process.env.E2E_SECRETS_PATH || 'C:/Users/Abu Sufian/e2e-secrets.json';
const secrets = JSON.parse(fs.readFileSync(SECRETS_PATH, 'utf8').replace(/^\uFEFF/, ''));
const SELLER_B = secrets.seller_b;
const WOO = secrets.woocommerce;
const outDir = path.resolve(process.cwd(), '../docs/e2e/screenshots/phase5');
fs.mkdirSync(outDir, { recursive: true });

const results = [];
function record(id, tier, status, expected, actual, severity = '-', evidence = '') {
    results.push({ id, tier, status, expected, actual, severity, evidence });
    console.log(`[${status}] ${id} (${tier}): ${actual}`);
}

const browser = await chromium.launch({ headless: true });

try {
    const ctx = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const page = await ctx.newPage();

    // 1. Log into WordPress Admin (https://woosim.scalenowbd.com/wp-admin)
    await page.goto(WOO.admin_url, { waitUntil: 'domcontentloaded', timeout: 30000 });
    if (page.url().includes('wp-login.php')) {
        await page.fill('#user_login', WOO.username);
        await page.fill('#user_pass', WOO.password);
        await Promise.all([
            page.waitForURL((u) => !u.pathname.includes('wp-login.php'), { timeout: 30000 }),
            page.click('#wp-submit'),
        ]);
    }
    await page.waitForLoadState('networkidle');

    // Inspect existing WooCommerce products & orders in wp-admin!
    await page.goto(`${WOO.url}/wp-admin/edit.php?post_type=product`, { waitUntil: 'networkidle' });
    const wooProducts = await page.evaluate(() => {
        const rows = [];
        document.querySelectorAll('#the-list tr').forEach((tr) => {
            const title = tr.querySelector('.row-title')?.innerText?.trim();
            const sku = tr.querySelector('.sku')?.innerText?.trim();
            const stock = tr.querySelector('.is_in_stock')?.innerText?.trim();
            const price = tr.querySelector('.price')?.innerText?.trim();
            if (title) rows.push({ title, sku, stock, price });
        });
        return rows;
    });
    await page.screenshot({ path: path.join(outDir, 'p5-00-wp-products.png'), fullPage: true });

    // Check WooCommerce orders (HPOS or legacy post_type=shop_order)
    await page.goto(`${WOO.url}/wp-admin/admin.php?page=wc-orders`, { waitUntil: 'networkidle' });
    let wooOrders = await page.evaluate(() => {
        const rows = [];
        document.querySelectorAll('#the-list tr').forEach((tr) => {
            const name = tr.querySelector('.order-view')?.innerText?.trim();
            const status = tr.querySelector('.order-status')?.innerText?.trim();
            const total = tr.querySelector('.order_total')?.innerText?.trim();
            if (name) rows.push({ name, status, total });
        });
        return rows;
    });
    if (wooOrders.length === 0) {
        await page.goto(`${WOO.url}/wp-admin/edit.php?post_type=shop_order`, { waitUntil: 'networkidle' });
        wooOrders = await page.evaluate(() => {
            const rows = [];
            document.querySelectorAll('#the-list tr').forEach((tr) => {
                const name = tr.querySelector('.order-view')?.innerText?.trim();
                const status = tr.querySelector('.order-status')?.innerText?.trim();
                const total = tr.querySelector('.order_total')?.innerText?.trim();
                if (name) rows.push({ name, status, total });
            });
            return rows;
        });
    }
    await page.screenshot({ path: path.join(outDir, 'p5-00-wp-orders.png'), fullPage: true });
    console.log('WP ADMIN SNAPSHOT:', JSON.stringify({ wooProductCount: wooProducts.length, wooProducts, wooOrderCount: wooOrders.length, wooOrders }, null, 2));

    // 2. Log into Simulation as Seller B (Biz 5, Shop Beta — clean shop for WooCommerce E2E!)
    await page.goto(`${BASE_URL}/admin/login`, { waitUntil: 'networkidle' });
    await page.fill('input#email', SELLER_B.email);
    await page.fill('input#password', SELLER_B.password);
    await Promise.all([
        page.waitForURL((u) => !u.pathname.includes('/admin/login'), { timeout: 25000 }),
        page.click('button[type="submit"]'),
    ]);
    await page.waitForLoadState('networkidle');
    await page.goto(`${BASE_URL}/storefront/connect`, { waitUntil: 'networkidle' });

    // Check current Woo state first
    const wooStateBefore = await page.evaluate(async () => {
        const r = await fetch('/storefront/integrations/woo', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        return r.json();
    });

    // 3. E2E-P5-001: One-click WooCommerce Auth Start -> Approve on woosim.scalenowbd.com!
    let authApproved = false;
    if (!wooStateBefore?.connected) {
        const authStart = await page.evaluate(async (siteUrl) => {
            const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
            const r = await fetch('/storefront/integrations/woo/auth-start', {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ site_url: siteUrl }),
            });
            return { status: r.status, json: await r.json().catch(() => null) };
        }, WOO.url);

        if (authStart.status === 200 && authStart.json?.redirect) {
            await page.goto(authStart.json.redirect, { waitUntil: 'networkidle', timeout: 30000 });
            await page.screenshot({ path: path.join(outDir, 'p5-01-woo-auth-approve.png'), fullPage: true });
            const approveBtn = page.locator('a.wc-auth-approve, button.wc-auth-approve, a:has-text("Approve"), button:has-text("Approve")').first();
            if (await approveBtn.isVisible().catch(() => false)) {
                await Promise.all([
                    page.waitForURL((u) => u.hostname.includes('simulation.scalenowbd.com'), { timeout: 35000 }),
                    approveBtn.click(),
                ]);
                await page.waitForLoadState('networkidle');
                authApproved = true;
            }
        }
    } else {
        authApproved = true;
    }

    // Check Woo state after approval!
    const wooStateAfterAuth = await page.evaluate(async () => {
        const r = await fetch('/storefront/integrations/woo', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        return r.json();
    });
    record('E2E-P5-001', 'T1', authApproved && (wooStateAfterAuth?.connected || wooStateAfterAuth?.status === 'pending' || wooStateAfterAuth?.status === 'connected' || wooStateAfterAuth?.status === 'active') ? 'PASS' : 'FAIL', 'One-click WooCommerce auth approves on woosim.scalenowbd.com and saves encrypted connection on Simulation', `approved=${authApproved}, state=${JSON.stringify(wooStateAfterAuth).slice(0, 300)}`, !authApproved ? 'P1' : '-', 'p5-01-woo-auth-approve.png');

    // 4. Trigger historical order import (30 days)
    const impHist = await page.evaluate(async () => {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
        const r = await fetch('/storefront/integrations/woo/import-history', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ days: 30 }),
        });
        return { status: r.status, json: await r.json().catch(() => null) };
    });

    // Trigger product sync if route exists (check connect page screenshot too)
    await page.goto(`${BASE_URL}/storefront/connect`, { waitUntil: 'networkidle' });
    await page.screenshot({ path: path.join(outDir, 'p5-02-connect-status.png'), fullPage: true });
    console.log('IMPORT HISTORY RESPONSE:', JSON.stringify(impHist));

    await ctx.close();
    console.log('\n=== PHASE 5 STEP 1 SUMMARY ===');
    console.log(JSON.stringify({ wooProducts, wooOrders, wooStateAfterAuth, results }, null, 2));
} finally {
    await browser.close();
}
