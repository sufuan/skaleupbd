import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

const BASE_URL = process.env.E2E_BASE_URL || 'https://simulation.scalenowbd.com';
const SECRETS_PATH = process.env.E2E_SECRETS_PATH || 'C:/Users/Abu Sufian/e2e-secrets.json';
const secrets = JSON.parse(fs.readFileSync(SECRETS_PATH, 'utf8').replace(/^\uFEFF/, ''));
const SELLER_A = secrets.seller_a;
const outDir = path.resolve(process.cwd(), '../docs/e2e/screenshots/phase3a');
fs.mkdirSync(outDir, { recursive: true });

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

async function inertiaPost(page, url, body = {}) {
    return page.evaluate(async ({ url, body }) => {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
        const appEl = document.getElementById('app');
        let version = '';
        try { version = JSON.parse(appEl?.dataset?.page || '{}').version || ''; } catch {}
        const r = await fetch(url, {
            method: 'POST',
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
            body: JSON.stringify(body),
        });
        const text = await r.text();
        let json = null;
        try { json = JSON.parse(text); } catch {}
        return { status: r.status, flash: json?.props?.flash || null, errors: json?.props?.errors || null };
    }, { url, body });
}

const browser = await chromium.launch({ headless: true });
try {
    const ctx = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const page = await ctx.newPage();
    await loginRealForm(page, SELLER_A.email, SELLER_A.password);

    // 1. E2E-P3A-029 live re-verify: /orders/export & /orders/dashboard/export
    const exp1 = await ctx.request.get(`${BASE_URL}/orders/export`);
    const buf1 = await exp1.body();
    const text1 = buf1.toString('utf8');
    const bom1 = buf1.length >= 3 && buf1[0] === 0xef && buf1[1] === 0xbb && buf1[2] === 0xbf;
    const safe1 = text1.includes("'=CMD|calc") && text1.includes('বাংলা কাস্টমার');

    const exp2 = await ctx.request.get(`${BASE_URL}/orders/dashboard/export`);
    const buf2 = await exp2.body();
    const text2 = buf2.toString('utf8');
    const bom2 = buf2.length >= 3 && buf2[0] === 0xef && buf2[1] === 0xbb && buf2[2] === 0xbf;
    const safe2 = text2.includes("'=CMD|calc");

    // 2. E2E-P3A-022 live: Restore deleted order OB35 (deletion_logs id=1)
    await page.goto(`${BASE_URL}/settings`, { waitUntil: 'networkidle' });
    const restore = await inertiaPost(page, '/settings/deletion-logs/1/restore', {});

    // 3. E2E-P3A-043 live: POS Cash over-tender (bill 200, tendered Cash 500 -> collected 200, change 300)
    await page.goto(`${BASE_URL}/pos`, { waitUntil: 'networkidle' });
    const cashChangeSale = await page.evaluate(async () => {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
        const r = await fetch('/pos', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({
                items: [{ product_id: 4, qty: 1 }], // Bulk Test Tee 200
                discount: 0,
                payments: [{ method: 'Cash', amount: 500.00 }],
                customer_name: '[E2E-2026-12-26] POS Cash Change',
                customer_phone: '01777009988',
            }),
        });
        return { status: r.status, json: await r.json() };
    });

    // 4. POS dark mode + Bangla check
    const bnBtn = page.locator('button:has-text("বাংলা")').first();
    if (await bnBtn.isVisible().catch(() => false)) {
        await bnBtn.click();
        await page.waitForTimeout(600);
        await page.screenshot({ path: path.join(outDir, 'p3a-35-pos-bn.png'), fullPage: true });
        const enBtn = page.locator('button:has-text("EN")').first();
        if (await enBtn.isVisible().catch(() => false)) {
            await enBtn.click();
            await page.waitForTimeout(400);
        }
    }

    console.log(JSON.stringify({
        csvExport: { status: exp1.status(), bom: bom1, safeAndBangla: safe1 },
        dashboardCsvExport: { status: exp2.status(), bom: bom2, safe: safe2 },
        restoreOB35: restore,
        posCashOverTender: {
            status: cashChangeSale.status,
            id: cashChangeSale.json?.sale?.id,
            invoice: cashChangeSale.json?.sale?.invoice,
            total: cashChangeSale.json?.sale?.total,
            paid: cashChangeSale.json?.sale?.paid,
            due: cashChangeSale.json?.sale?.due,
        },
    }, null, 2));

    await ctx.close();
} finally {
    await browser.close();
}
