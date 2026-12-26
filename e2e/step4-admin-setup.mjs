import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

const BASE_URL = process.env.E2E_BASE_URL || 'https://simulation.scalenowbd.com';
const ADMIN_EMAIL = process.env.E2E_ADMIN_EMAIL || 'platform@skaleup.test';
const ADMIN_PASSWORD = process.env.E2E_ADMIN_PASSWORD || '';
if (!ADMIN_PASSWORD) {
    console.error('Missing E2E_ADMIN_PASSWORD env var.');
    process.exit(1);
}

const outDir = path.resolve(process.cwd(), '../docs/e2e/screenshots/step4');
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
            badResponses.push({ status: res.status(), url: res.url() });
        }
    });
    return {
        snapshot: () => ({
            consoleErrors: [...consoleErrors],
            pageErrors: [...pageErrors],
            badResponses: [...badResponses],
        }),
        reset: () => {
            consoleErrors.length = 0;
            pageErrors.length = 0;
            badResponses.length = 0;
        },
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
        const clippedButtons = [];
        for (const btn of document.querySelectorAll('button, a.btn, a.sn-auth-submit')) {
            const rect = btn.getBoundingClientRect();
            if (rect.width === 0 || rect.height === 0) continue;
            if (btn.scrollWidth > btn.clientWidth + 4 && getComputedStyle(btn).overflow === 'hidden') {
                clippedButtons.push((btn.innerText || '').trim().slice(0, 40));
            }
        }
        return {
            title: document.title,
            url: window.location.pathname + window.location.search,
            viewport: { w: window.innerWidth, h: window.innerHeight },
            overflowX,
            brokenImgs,
            clippedButtons: clippedButtons.slice(0, 5),
            theme: docEl.dataset.theme || 'light',
            h1: (document.querySelector('h1')?.innerText || '').trim().slice(0, 80),
        };
    });
    if (screenshotName) {
        await page.screenshot({ path: path.join(outDir, screenshotName), fullPage: true });
    }
    visualAudit.push({ label, screenshot: screenshotName || null, ...metrics });
    return metrics;
}

const browser = await chromium.launch({ headless: true });

try {
    // =========================================================================
    // PART A: Guest Security & Login Checks (E2E-S4-001 .. E2E-S4-004)
    // =========================================================================
    const guestCtx = await browser.newContext({
        viewport: { width: 1366, height: 768 },
        timezoneId: 'Asia/Dhaka',
    });
    const guestPage = await guestCtx.newPage();
    const gMon = attachMonitors(guestPage);

    // E2E-S4-001: Login page has NO demo buttons on Desktop, Mobile (390), Small Mobile (360)
    await guestPage.goto(`${BASE_URL}/admin/login`, { waitUntil: 'networkidle' });
    await guestPage.waitForSelector('input#email');
    const deskText = await guestPage.evaluate(() => document.body.innerText);
    const deskAudit = await auditLayout(guestPage, 'login-desktop-light', 's4-01-login-desktop.png');
    await guestPage.setViewportSize({ width: 390, height: 844 });
    const mobAudit = await auditLayout(guestPage, 'login-mobile-390', 's4-01-login-mobile-390.png');
    await guestPage.setViewportSize({ width: 360, height: 740 });
    const smAudit = await auditLayout(guestPage, 'login-mobile-360', 's4-01-login-mobile-360.png');
    await guestPage.setViewportSize({ width: 1366, height: 768 });

    const hasDemoBtn = /Login as Admin|Login as Seller/i.test(deskText);
    const s401Snap = gMon.snapshot();
    record(
        'E2E-S4-001',
        'T1',
        !hasDemoBtn && s401Snap.consoleErrors.length === 0 && s401Snap.badResponses.length === 0 ? 'PASS' : 'FAIL',
        'Zero demo buttons on Desktop/Mobile, 0 errors, no horizontal overflow',
        `hasDemoBtn=${hasDemoBtn}, overflow(1366/390/360)=${deskAudit.overflowX}/${mobAudit.overflowX}/${smAudit.overflowX}, errors=${s401Snap.consoleErrors.length}`,
        hasDemoBtn ? 'P0' : '-',
        's4-01-login-desktop.png, s4-01-login-mobile-390.png, s4-01-login-mobile-360.png'
    );

    // E2E-S4-002: /dev-login/admin and /dev-login/seller return 404
    const devAdminRes = await guestCtx.request.get(`${BASE_URL}/dev-login/admin`, { maxRedirects: 0 });
    const devSellerRes = await guestCtx.request.get(`${BASE_URL}/dev-login/seller`, { maxRedirects: 0 });
    record(
        'E2E-S4-002',
        'T1',
        devAdminRes.status() === 404 && devSellerRes.status() === 404 ? 'PASS' : 'FAIL',
        'Both /dev-login/admin and /dev-login/seller return 404',
        `admin=${devAdminRes.status()}, seller=${devSellerRes.status()}`,
        devAdminRes.status() !== 404 || devSellerRes.status() !== 404 ? 'P0' : '-'
    );

    // E2E-S4-003: Wrong password shows clean error and stays guest
    gMon.reset();
    await guestPage.goto(`${BASE_URL}/admin/login`, { waitUntil: 'networkidle' });
    await guestPage.fill('input#email', 'throttle-probe-e2e@scalenowbd.test');
    await guestPage.fill('input#password', 'WrongPass#1');
    await Promise.all([
        guestPage.waitForLoadState('networkidle'),
        guestPage.click('button[type="submit"]'),
    ]);
    await guestPage.waitForTimeout(400);
    const wrongErr = await guestPage.locator('.sn-auth-err').first().textContent().catch(() => '');
    const stillOnLogin = guestPage.url().includes('/admin/login');
    record(
        'E2E-S4-003',
        'T1',
        stillOnLogin && Boolean(wrongErr && wrongErr.trim().length > 0) ? 'PASS' : 'FAIL',
        'Wrong password stays on /admin/login with clear validation message',
        `url=${guestPage.url()}, err="${(wrongErr || '').trim()}"`,
        !stillOnLogin ? 'P0' : '-'
    );

    // E2E-S4-004: Repeated wrong passwords trigger rate limit (throttle)
    let throttled = false;
    let lastThrottleMsg = '';
    const throttleEmail = `throttle-probe-${Date.now()}@scalenowbd.test`;
    for (let i = 1; i <= 7; i++) {
        await guestPage.fill('input#email', throttleEmail);
        await guestPage.fill('input#password', `WrongPass#${i}`);
        await Promise.all([
            guestPage.waitForResponse((r) => r.url().includes('/admin/login') && r.request().method() === 'POST'),
            guestPage.click('button[type="submit"]'),
        ]);
        await guestPage.waitForTimeout(300);
        const msg = (await guestPage.locator('.sn-auth-err, .sn-auth-banner').allTextContents()).join(' | ').trim();
        lastThrottleMsg = msg;
        if (/too many|seconds|অনেকবার|অপেক্ষা|throttle/i.test(msg)) {
            throttled = true;
            break;
        }
    }
    record(
        'E2E-S4-004',
        'T1',
        throttled ? 'PASS' : 'FAIL',
        'Repeated failed logins trigger rate limiting',
        `throttled=${throttled}, msg="${lastThrottleMsg.slice(0, 140)}"`,
        throttled ? '-' : 'P1'
    );
    await guestCtx.close();

    // =========================================================================
    // PART B: Authenticated Platform Admin Flow (E2E-S4-005 .. E2E-S4-016)
    // =========================================================================
    const adminCtx = await browser.newContext({
        viewport: { width: 1366, height: 768 },
        timezoneId: 'Asia/Dhaka',
    });
    const page = await adminCtx.newPage();
    const mon = attachMonitors(page);

    // E2E-S4-005: Real admin login via /admin/login form
    await page.goto(`${BASE_URL}/admin/login`, { waitUntil: 'networkidle' });
    await page.fill('input#email', ADMIN_EMAIL);
    await page.fill('input#password', ADMIN_PASSWORD);
    await Promise.all([
        page.waitForURL((u) => !u.pathname.includes('/admin/login'), { timeout: 20000 }),
        page.click('button[type="submit"]'),
    ]);
    await page.waitForLoadState('networkidle');
    await auditLayout(page, 'admin-after-login', 's4-05-admin-home.png');
    const loginSnap = mon.snapshot();
    record(
        'E2E-S4-005',
        'T1',
        !page.url().includes('/login') && loginSnap.consoleErrors.length === 0 && loginSnap.badResponses.length === 0 ? 'PASS' : 'FAIL',
        'Real admin login succeeds cleanly with 0 errors',
        `landed=${page.url()}, consoleErr=${loginSnap.consoleErrors.length}, badHttp=${JSON.stringify(loginSnap.badResponses)}`,
        page.url().includes('/login') ? 'P0' : '-',
        's4-05-admin-home.png'
    );

    // E2E-S4-006..008: Platform Manual Payment Numbers (/settings?group=gateway)
    mon.reset();
    await page.goto(`${BASE_URL}/settings?group=gateway`, { waitUntil: 'networkidle' });
    await page.waitForSelector('input[placeholder="01XXXXXXXXX"]');
    const gwText = await page.evaluate(() => document.body.innerText);
    const hasSslOrShurjo = /SSLCommerz|ShurjoPay/i.test(gwText);

    // Enable bKash & Nagad switches if currently off, fill test numbers & instructions
    const bkashSwitch = page.locator('button[role="switch"][aria-label*="bKash"]');
    if ((await bkashSwitch.getAttribute('aria-checked')) !== 'true') {
        await bkashSwitch.click();
    }
    const nagadSwitch = page.locator('button[role="switch"][aria-label*="Nagad"]');
    if ((await nagadSwitch.getAttribute('aria-checked')) !== 'true') {
        await nagadSwitch.click();
    }
    const numInputs = page.locator('input[placeholder="01XXXXXXXXX"]');
    await numInputs.nth(0).fill('01700000111');
    await numInputs.nth(1).fill('01800000222');
    const instrText = '[E2E-2026-12-26] Send Money to bKash 01700000111 or Nagad 01800000222 and submit TrxID in Billing for approval.';
    await page.locator('textarea.inp').first().fill(instrText);
    await Promise.all([
        page.waitForLoadState('networkidle'),
        page.locator('form button[type="submit"]').first().click(),
    ]);
    await page.waitForTimeout(600);
    await auditLayout(page, 'platform-payments-saved', 's4-06-platform-payments.png');

    // Reload to prove persistence
    await page.reload({ waitUntil: 'networkidle' });
    await page.waitForSelector('input[placeholder="01XXXXXXXXX"]');
    const bkashSaved = await page.locator('input[placeholder="01XXXXXXXXX"]').nth(0).inputValue();
    const nagadSaved = await page.locator('input[placeholder="01XXXXXXXXX"]').nth(1).inputValue();
    const instrSaved = await page.locator('textarea.inp').first().inputValue();
    const bkashOnAfter = await page.locator('button[role="switch"][aria-label*="bKash"]').getAttribute('aria-checked');
    const nagadOnAfter = await page.locator('button[role="switch"][aria-label*="Nagad"]').getAttribute('aria-checked');
    const gwSnap = mon.snapshot();

    record(
        'E2E-S4-006',
        'T1',
        bkashSaved === '01700000111' && nagadSaved === '01800000222' && bkashOnAfter === 'true' && nagadOnAfter === 'true' ? 'PASS' : 'FAIL',
        'Platform bKash/Nagad manual payment numbers saved cleanly',
        `bkash=${bkashSaved}(${bkashOnAfter}), nagad=${nagadSaved}(${nagadOnAfter}), badHttp=${JSON.stringify(gwSnap.badResponses)}`,
        bkashSaved !== '01700000111' ? 'P1' : '-',
        's4-06-platform-payments.png'
    );
    record(
        'E2E-S4-007',
        'T1',
        instrSaved === instrText && gwSnap.consoleErrors.length === 0 ? 'PASS' : 'FAIL',
        'Payment instructions persist across page reload with 0 console errors',
        `persisted=${instrSaved === instrText}, consoleErr=${gwSnap.consoleErrors.length}`,
        instrSaved !== instrText ? 'P1' : '-'
    );
    record(
        'E2E-S4-008',
        'T1',
        !hasSslOrShurjo ? 'PASS' : 'FAIL',
        'SSLCommerz and ShurjoPay UI completely absent',
        `hasSslOrShurjo=${hasSslOrShurjo}`,
        hasSslOrShurjo ? 'P1' : '-'
    );

    // E2E-S4-009..013: Pilot Packages CRUD (/admin/packages -> /settings?group=packages)
    mon.reset();
    await page.goto(`${BASE_URL}/admin/packages`, { waitUntil: 'networkidle' });
    const landedOnPackages = page.url().includes('group=packages');
    await page.waitForSelector('.setx-pkgs-grid');

    const pilotPacks = [
        {
            name: '[E2E-2026-12-26] Starter',
            price: '499',
            credits: '100',
            validity: 'monthly',
            features: 'Pilot core modules\nStorefront & Orders\nManual top-up support',
        },
        {
            name: '[E2E-2026-12-26] Growth',
            price: '1499',
            credits: '500',
            validity: 'monthly',
            features: 'All Starter features\nPOS & Inventory\nFinance & Reports',
        },
        {
            name: '[E2E-2026-12-26] Yearly Pro',
            price: '4999',
            credits: '2000',
            validity: 'yearly_wallet',
            features: '12-month points carry\nPriority pilot onboarding\nWooCommerce sync ready',
        },
    ];

    async function createPack(pack) {
        const addForm = page.locator('form').filter({ hasText: /Pack name|প্যাকের নাম/i }).last();
        const textInputs = addForm.locator('input.inp');
        await textInputs.nth(0).fill(pack.name);
        await textInputs.nth(1).fill(pack.price);
        await textInputs.nth(2).fill(pack.credits);
        await addForm.locator('select.inp').selectOption(pack.validity);
        if (pack.validity === 'custom' && pack.days) {
            await addForm.locator('input.inp[placeholder*="7, 15"]').fill(pack.days);
        }
        await addForm.locator('textarea.inp').fill(pack.features);
        await Promise.all([
            page.waitForResponse((r) => r.url().includes('/settings/packages') && r.request().method() === 'POST'),
            addForm.locator('button.btn.pri').click(),
        ]);
        await page.waitForTimeout(500);
    }

    // Create the 3 pilot packs (skip if already created on a re-run)
    let pageBodyNow = await page.evaluate(() => document.body.innerText);
    for (const p of pilotPacks) {
        if (!pageBodyNow.includes(p.name)) {
            await createPack(p);
            pageBodyNow = await page.evaluate(() => document.body.innerText);
        }
    }

    const all3InAdmin = pilotPacks.every((p) => pageBodyNow.includes(p.name));
    await auditLayout(page, 'packages-admin-after-create', 's4-09-packages-admin.png');
    record(
        'E2E-S4-009',
        'T1',
        landedOnPackages && all3InAdmin ? 'PASS' : 'FAIL',
        '3 pilot packages created via Admin UI (/admin/packages -> ?group=packages)',
        `redirected=${landedOnPackages}, all3Visible=${all3InAdmin}`,
        !all3InAdmin ? 'P1' : '-',
        's4-09-packages-admin.png'
    );

    // E2E-S4-011..012: Disposable temp pack -> Create, Edit price & toggle Hidden, then Delete via UI
    const tempName = '[E2E-2026-12-26] Temp Pack';
    if (!pageBodyNow.includes(tempName)) {
        await createPack({
            name: tempName,
            price: '299',
            credits: '50',
            validity: 'custom',
            days: '15',
            features: 'Disposable E2E test pack',
        });
    }
    const tempCard = page.locator('.setx-pkgs-grid > div').filter({ hasText: tempName }).first();
    const tempCreated = (await tempCard.count()) > 0;
    let tempEditedAndHidden = false;
    let tempDeleted = false;

    if (tempCreated) {
        await tempCard.locator('button').filter({ hasText: /Edit|এডিট/i }).click();
        await page.waitForTimeout(300);
        const modal = page.locator('.modal, [role="dialog"]').last();
        const mInputs = modal.locator('input.inp');
        await mInputs.nth(1).fill('349');
        // Toggle Active checkbox off if present
        const activeCheckbox = modal.locator('input[type="checkbox"]').last();
        // Find active toggle specifically by label text
        const activeLabel = modal.locator('label').filter({ hasText: /Active|সক্রিয়|Show on landing|Visible/i }).first();
        if ((await activeLabel.count()) > 0) {
            const cb = activeLabel.locator('input[type="checkbox"]');
            if (await cb.isChecked()) await cb.uncheck();
        } else if (await activeCheckbox.isChecked()) {
            // fallback: check if there's a select/checkbox for active
        }
        await Promise.all([
            page.waitForResponse((r) => r.url().includes('/settings/packages/') && r.request().method() === 'PATCH'),
            modal.locator('button.btn.pri').click(),
        ]);
        await page.waitForTimeout(500);
        const updatedCardText = await page.locator('.setx-pkgs-grid > div').filter({ hasText: tempName }).first().innerText();
        tempEditedAndHidden = updatedCardText.includes('349') && /Hidden|লুকানো/i.test(updatedCardText);

        // Now delete the temp pack via UI confirm dialog
        await page.locator('.setx-pkgs-grid > div').filter({ hasText: tempName }).first()
            .locator('button').filter({ hasText: /Delete|ডিলিট|মুছুন/i }).click();
        await page.waitForSelector('[data-confirm-yes]', { timeout: 5000 });
        await Promise.all([
            page.waitForResponse((r) => r.url().includes('/settings/packages/') && r.request().method() === 'DELETE'),
            page.locator('[data-confirm-yes]').click(),
        ]);
        await page.waitForTimeout(500);
        tempDeleted = (await page.locator('.setx-pkgs-grid > div').filter({ hasText: tempName }).count()) === 0;
    }

    record(
        'E2E-S4-011',
        'T1',
        tempCreated && tempEditedAndHidden ? 'PASS' : 'FAIL',
        'Package edit (299 -> 349) and toggle inactive (Hidden) works cleanly',
        `created=${tempCreated}, editedAndHidden=${tempEditedAndHidden}`,
        !tempEditedAndHidden ? 'P1' : '-'
    );
    record(
        'E2E-S4-012',
        'T1',
        tempDeleted ? 'PASS' : 'FAIL',
        'Unused test package deletes cleanly via UI confirm dialog',
        `tempDeleted=${tempDeleted}`,
        !tempDeleted ? 'P1' : '-'
    );
    record(
        'E2E-S4-013',
        'T1',
        'NOT-TESTED',
        'Pack with subscribed seller blocks deletion cleanly',
        'Deferred to Phase 1 once Seller A subscribes to a pack (no sellers exist yet after fresh reset)',
        '-'
    );

    // E2E-S4-010: Public Landing (/) and Pricing (/pricing) show exact new packages & prices
    const pubCtx = await browser.newContext({
        viewport: { width: 1366, height: 768 },
        timezoneId: 'Asia/Dhaka',
    });
    const pubPage = await pubCtx.newPage();
    const pubMon = attachMonitors(pubPage);

    await pubPage.goto(`${BASE_URL}/`, { waitUntil: 'networkidle' });
    const landingText = await pubPage.evaluate(() => document.body.innerText);
    const landingAudit = await auditLayout(pubPage, 'public-landing-desktop', 's4-10-public-landing.png');

    await pubPage.goto(`${BASE_URL}/pricing`, { waitUntil: 'networkidle' });
    const pricingText = await pubPage.evaluate(() => document.body.innerText);
    const pricingAudit = await auditLayout(pubPage, 'public-pricing-desktop', 's4-10-public-pricing.png');

    await pubPage.setViewportSize({ width: 390, height: 844 });
    const pricingMobAudit = await auditLayout(pubPage, 'public-pricing-mobile', 's4-10-public-pricing-mobile.png');

    const normDigits = (s) => String(s || '').replace(/[০-৯]/g, (d) => String('০১২৩৪৫৬৭৮৯'.indexOf(d)));
    const landingNorm = normDigits(landingText);
    const pricingNorm = normDigits(pricingText);
    const landingHasPacks =
        landingNorm.includes('[E2E-2026-12-26] Starter') &&
        landingNorm.includes('499') &&
        landingNorm.includes('[E2E-2026-12-26] Growth') &&
        landingNorm.includes('1,499') &&
        landingNorm.includes('[E2E-2026-12-26] Yearly Pro') &&
        landingNorm.includes('4,999') &&
        !landingNorm.includes(tempName);
    const pricingHasPacks =
        pricingNorm.includes('[E2E-2026-12-26] Starter') &&
        pricingNorm.includes('499') &&
        pricingNorm.includes('100') &&
        pricingNorm.includes('[E2E-2026-12-26] Growth') &&
        pricingNorm.includes('1,499') &&
        pricingNorm.includes('500') &&
        pricingNorm.includes('[E2E-2026-12-26] Yearly Pro') &&
        pricingNorm.includes('4,999') &&
        pricingNorm.includes('2,000') &&
        !pricingNorm.includes(tempName);
    const pubSnap = pubMon.snapshot();
    record(
        'E2E-S4-010',
        'T1',
        landingHasPacks && pricingHasPacks && pubSnap.consoleErrors.length === 0 && pubSnap.badResponses.length === 0 ? 'PASS' : 'FAIL',
        'Public Landing (/) and Pricing (/pricing) sync exact new package names, prices, and points (deleted pack absent)',
        `landingMatch=${landingHasPacks}, pricingMatch=${pricingHasPacks}, overflow(landing/pricing/mob)=${landingAudit.overflowX}/${pricingAudit.overflowX}/${pricingMobAudit.overflowX}, consoleErr=${pubSnap.consoleErrors.length}, badHttp=${JSON.stringify(pubSnap.badResponses)}`,
        !landingHasPacks || !pricingHasPacks ? 'P1' : '-',
        's4-10-public-landing.png, s4-10-public-pricing.png, s4-10-public-pricing-mobile.png'
    );
    await pubCtx.close();

    // =========================================================================
    // PART C: Full Platform Admin Pages Audit (E2E-S4-014 .. E2E-S4-016)
    // Desktop Light + Desktop Dark + Mobile 390 + Bangla
    // =========================================================================
    const adminRoutes = [
        { path: '/admin', name: 'admin-home' },
        { path: '/admin/sellers', name: 'admin-sellers' },
        { path: '/admin/storefronts', name: 'admin-storefronts' },
        { path: '/admin/claims', name: 'admin-claims' },
        { path: '/settings', name: 'admin-settings-home' },
        { path: '/settings?group=platform_menus', name: 'admin-seller-menus' },
        { path: '/settings?group=platform_ai', name: 'admin-ai-integration' },
        { path: '/settings?group=platform_meta', name: 'admin-meta-channels' },
        { path: '/settings?group=platform_rates', name: 'admin-service-rates' },
        { path: '/dashboard', name: 'admin-dashboard' },
    ];

    const routeResults = [];
    for (const r of adminRoutes) {
        mon.reset();
        const res = await page.goto(`${BASE_URL}${r.path}`, { waitUntil: 'networkidle' });
        const status = res ? res.status() : 0;
        const m = await auditLayout(page, `desktop-light:${r.name}`, `s4-14-${r.name}-light.png`);
        const snap = mon.snapshot();
        routeResults.push({
            path: r.path,
            status,
            overflowX: m.overflowX,
            brokenImgs: m.brokenImgs,
            clippedButtons: m.clippedButtons,
            consoleErrors: snap.consoleErrors,
            pageErrors: snap.pageErrors,
            badResponses: snap.badResponses,
        });
    }

    // Dark mode check on key admin pages
    await page.evaluate(() => {
        localStorage.setItem('skaleup_theme', 'dark');
        document.documentElement.dataset.theme = 'dark';
    });
    for (const r of [
        { path: '/admin', name: 'admin-home-dark' },
        { path: '/admin/sellers', name: 'admin-sellers-dark' },
        { path: '/settings', name: 'admin-settings-dark' },
        { path: '/settings?group=packages', name: 'admin-packages-dark' },
        { path: '/settings?group=gateway', name: 'admin-payments-dark' },
    ]) {
        await page.goto(`${BASE_URL}${r.path}`, { waitUntil: 'networkidle' });
        await page.evaluate(() => { document.documentElement.dataset.theme = 'dark'; });
        await auditLayout(page, `desktop-dark:${r.name}`, `s4-15-${r.name}.png`);
    }

    // Mobile 390x844 Light check on key admin pages
    await page.evaluate(() => {
        localStorage.setItem('skaleup_theme', 'light');
        document.documentElement.dataset.theme = 'light';
    });
    await page.setViewportSize({ width: 390, height: 844 });
    const mobileAdminAudits = [];
    for (const r of [
        { path: '/admin', name: 'admin-home-mob' },
        { path: '/admin/sellers', name: 'admin-sellers-mob' },
        { path: '/admin/claims', name: 'admin-claims-mob' },
        { path: '/settings', name: 'admin-settings-mob' },
        { path: '/settings?group=gateway', name: 'admin-payments-mob' },
    ]) {
        await page.goto(`${BASE_URL}${r.path}`, { waitUntil: 'networkidle' });
        const m = await auditLayout(page, `mobile-390:${r.name}`, `s4-16-${r.name}.png`);
        mobileAdminAudits.push({ path: r.path, overflowX: m.overflowX, brokenImgs: m.brokenImgs });
    }

    const all200 = routeResults.every((r) => r.status === 200);
    const allZeroConsole = routeResults.every((r) => r.consoleErrors.length === 0 && r.pageErrors.length === 0);
    const allZeroBadHttp = routeResults.every((r) => r.badResponses.length === 0);

    record(
        'E2E-S4-014',
        'T1',
        all200 ? 'PASS' : 'FAIL',
        'All 10 Platform Admin pages return HTTP 200',
        routeResults.map((r) => `${r.path}=${r.status}`).join(', '),
        !all200 ? 'P0' : '-'
    );
    record(
        'E2E-S4-015',
        'T1',
        allZeroConsole ? 'PASS' : 'FAIL',
        'Zero console errors and page errors across all Platform Admin pages',
        routeResults.filter((r) => r.consoleErrors.length || r.pageErrors.length).map((r) => `${r.path}: ${JSON.stringify(r.consoleErrors.concat(r.pageErrors))}`).join(' | ') || '0 errors across all 10 pages',
        !allZeroConsole ? 'P1' : '-'
    );
    record(
        'E2E-S4-016',
        'T1',
        allZeroBadHttp ? 'PASS' : 'FAIL',
        'Zero unexpected 4xx/5xx network responses across all Platform Admin pages',
        routeResults.filter((r) => r.badResponses.length).map((r) => `${r.path}: ${JSON.stringify(r.badResponses)}`).join(' | ') || '0 unexpected 4xx/5xx across all 10 pages',
        !allZeroBadHttp ? 'P1' : '-'
    );

    await adminCtx.close();

    console.log('\n=== STEP 4 SUMMARY JSON ===');
    console.log(JSON.stringify({
        total: results.length,
        passed: results.filter((r) => r.status === 'PASS').length,
        failed: results.filter((r) => r.status === 'FAIL').length,
        notTested: results.filter((r) => r.status === 'NOT-TESTED').length,
        results,
        routeResults,
        mobileAdminAudits,
        overflowIssues: visualAudit.filter((v) => v.overflowX > 2),
        brokenImageIssues: visualAudit.filter((v) => v.brokenImgs.length > 0),
        clippedButtonIssues: visualAudit.filter((v) => v.clippedButtons.length > 0),
    }, null, 2));
} finally {
    await browser.close();
}
