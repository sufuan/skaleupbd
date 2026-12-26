import { chromium } from '@playwright/test';
import fs from 'node:fs';

const BASE_URL = process.env.E2E_BASE_URL || 'https://simulation.scalenowbd.com';
const SF_PORT = Number(process.env.E2E_SF_PORT || 8799);
const SECRETS_PATH = process.env.E2E_SECRETS_PATH || 'C:/Users/Abu Sufian/e2e-secrets.json';
const secrets = JSON.parse(fs.readFileSync(SECRETS_PATH, 'utf8').replace(/^\uFEFF/, ''));

const ADMIN = secrets.simulation_admin;
const SELLER_B = secrets.seller_b;
const SF_BETA_URL = `http://${SELLER_B.subdomain}.scalenowbd.com:${SF_PORT}`;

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
    args: [`--host-resolver-rules=MAP ${SELLER_B.subdomain}.scalenowbd.com 127.0.0.1`],
});

try {
    const guestCtx = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const gPage = await guestCtx.newPage();

    const sellerBCtx = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const pageB = await sellerBCtx.newPage();
    await loginRealForm(pageB, SELLER_B.email, SELLER_B.password);

    // E2E-P2-022: Seller B unpublishes via meta csrf-token POST /storefront/unpublish
    await pageB.goto(`${BASE_URL}/storefront`, { waitUntil: 'networkidle' });
    const csrfB = await pageB.evaluate(() => document.querySelector('meta[name="csrf-token"]')?.content || '');
    const unpubPost = await pageB.evaluate(async (csrf) => {
        const r = await fetch('/storefront/unpublish', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
        });
        return r.status;
    }, csrfB);
    const unpubPubRes = await gPage.goto(`${SF_BETA_URL}/`, { waitUntil: 'domcontentloaded' });
    const unpubText = (await gPage.evaluate(() => document.body.innerText)).replace(/\s+/g, ' ').slice(0, 120);

    // Re-publish Seller B
    const pubPost = await pageB.evaluate(async (csrf) => {
        const r = await fetch('/storefront/publish', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
        });
        return r.status;
    }, csrfB);
    const repubPubRes = await gPage.goto(`${SF_BETA_URL}/`, { waitUntil: 'domcontentloaded' });

    const p22Pass = (unpubPubRes?.status() === 404 || unpubPubRes?.status() === 503 || /unavailable|offline|বন্ধ|প্রস্তুত|not open|coming soon/i.test(unpubText))
        && repubPubRes?.status() === 200;
    console.log(`[${p22Pass ? 'PASS' : 'FAIL'}] E2E-P2-022 (T2): unpubPost=${unpubPost}, unpubStatus=${unpubPubRes?.status()}, unpubText="${unpubText}", pubPost=${pubPost}, repubStatus=${repubPubRes?.status()}`);

    // E2E-P2-023: Admin takedown with `note` -> closes publicly -> Admin restore -> Seller B re-publishes -> 200
    const adminCtx = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'Asia/Dhaka' });
    const adminPage = await adminCtx.newPage();
    await loginRealForm(adminPage, ADMIN.email, ADMIN.password);
    await adminPage.goto(`${BASE_URL}/admin/storefronts`, { waitUntil: 'networkidle' });
    const csrfAdm = await adminPage.evaluate(() => document.querySelector('meta[name="csrf-token"]')?.content || '');
    const tdPost = await adminPage.evaluate(async (csrf) => {
        const r = await fetch('/admin/storefronts/3/takedown', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
            body: JSON.stringify({ note: 'Temporary E2E takedown verification' }),
        });
        return r.status;
    }, csrfAdm);
    const tdPubRes = await gPage.goto(`${SF_BETA_URL}/`, { waitUntil: 'domcontentloaded' });
    const tdText = (await gPage.evaluate(() => document.body.innerText)).replace(/\s+/g, ' ').slice(0, 120);

    // Admin restore (returns to draft) -> Seller B re-publishes -> 200
    const restPost = await adminPage.evaluate(async (csrf) => {
        const r = await fetch('/admin/storefronts/3/restore', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
        });
        return r.status;
    }, csrfAdm);
    await pageB.evaluate(async (csrf) => {
        await fetch('/storefront/publish', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
        });
    }, csrfB);
    const afterRestRes = await gPage.goto(`${SF_BETA_URL}/`, { waitUntil: 'domcontentloaded' });

    const p23Pass = (tdPubRes?.status() === 404 || tdPubRes?.status() === 503 || /unavailable|offline|বন্ধ|প্রস্তুত|not open|coming soon/i.test(tdText))
        && afterRestRes?.status() === 200;
    console.log(`[${p23Pass ? 'PASS' : 'FAIL'}] E2E-P2-023 (T2): tdPost=${tdPost}, tdStatus=${tdPubRes?.status()}, tdText="${tdText}", restPost=${restPost}, afterRestStatus=${afterRestRes?.status()}`);

    await adminCtx.close();
    await sellerBCtx.close();
    await guestCtx.close();
} finally {
    await browser.close();
}
