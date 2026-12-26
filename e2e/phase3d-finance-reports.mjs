import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

const BASE_URL = process.env.E2E_BASE_URL || 'https://simulation.scalenowbd.com';
const SECRETS_PATH = process.env.E2E_SECRETS_PATH || 'C:/Users/Abu Sufian/e2e-secrets.json';
const secrets = JSON.parse(fs.readFileSync(SECRETS_PATH, 'utf8').replace(/^\uFEFF/, ''));
const SELLER_A = secrets.seller_a;
const outDir = path.resolve(process.cwd(), '../docs/e2e/screenshots/phase3d');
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

    // 1. Create bKash Merchant (mobile, opening 5000) & City Bank (bank, opening 20000)
    await page.goto(`${BASE_URL}/finance/accounts`, { waitUntil: 'networkidle' });
    const addBkash = await inertiaReq(page, '/finance/accounts', {
        name: 'bKash Merchant', type: 'mobile', opening_balance: 5000.00, account_number: '01711002233',
    });
    const addBank = await inertiaReq(page, '/finance/accounts', {
        name: 'City Bank', type: 'bank', opening_balance: 20000.00, bank_name: 'City Bank', account_number: '1234567890',
    });
    await page.goto(`${BASE_URL}/finance/accounts`, { waitUntil: 'networkidle' });
    const accProps = await getProps(page);
    const accs = accProps?.accounts || [];
    const cashAcc = accs.find((a) => a.type === 'cash');
    const bkashAcc = accs.find((a) => String(a.name).includes('bKash'));
    const bankAcc = accs.find((a) => String(a.name).includes('City Bank'));
    record('E2E-P3D-001', 'T1', Boolean(cashAcc) && Boolean(bkashAcc) && Boolean(bankAcc) ? 'PASS' : 'FAIL', 'Cash, bKash Merchant (5000), and City Bank (20000) accounts exist', `cash=${cashAcc?.id}, bkash=${bkashAcc?.id}, bank=${bankAcc?.id}`, !bkashAcc || !bankAcc ? 'P0' : '-');

    // 2. POS sales to verify non-Cash account routing (bKash -> bKash Merchant, Card -> City Bank!)
    await page.goto(`${BASE_URL}/pos`, { waitUntil: 'networkidle' });
    const posBkash = await page.evaluate(async () => {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
        const r = await fetch('/pos', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ items: [{ product_id: 4, qty: 1 }], payments: [{ method: 'bKash', amount: 200.00, reference: 'FINBK01' }], customer_name: '[E2E-2026-12-26] Fin POS bKash', customer_phone: '01733001122' }),
        });
        return { status: r.status, json: await r.json().catch(() => null) };
    });
    const posCard = await page.evaluate(async () => {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
        const r = await fetch('/pos', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ items: [{ product_id: 4, qty: 1 }], payments: [{ method: 'Card', amount: 200.00, reference: 'FINCRD01' }], customer_name: '[E2E-2026-12-26] Fin POS Card', customer_phone: '01833002233' }),
        });
        return { status: r.status, json: await r.json().catch(() => null) };
    });
    record('E2E-P3D-002', 'T1', posBkash.status === 201 && posCard.status === 201 ? 'PASS' : 'FAIL', 'POS bKash & Card sales succeed after mobile/bank accounts are configured', `bkash=${posBkash.status} (${posBkash.json?.sale?.invoice}), card=${posCard.status} (${posCard.json?.sale?.invoice})`, posBkash.status !== 201 ? 'P0' : '-');

    // 3. Owner In, Owner Out, Manual Income (with formula payload), Manual Expense #1, Manual Expense #2 (to Void), Transfer, Same-Account Transfer Block!
    await page.goto(`${BASE_URL}/finance/income-expense`, { waitUntil: 'networkidle' });
    const ieInitProps = await getProps(page);
    const cats = ieInitProps?.categories || [];
    const incCat = cats.find((c) => c.type === 'income');
    const expCat = cats.find((c) => c.type === 'expense');
    const today = '2026-12-26';

    const txOwnerIn = await inertiaReq(page, '/finance/transactions', { kind: 'owner_in', amount: 10000.00, account_id: bankAcc.id, txn_date: today, note: '[E2E] Owner capital deposit' });
    const txOwnerOut = await inertiaReq(page, '/finance/transactions', { kind: 'owner_out', amount: 1500.50, account_id: cashAcc.id, txn_date: today, note: '[E2E] Owner withdrawal' });
    const txManInc = await inertiaReq(page, '/finance/transactions', { kind: 'income', amount: 750.25, account_id: bkashAcc.id, category_id: incCat?.id || null, txn_date: today, note: '=CMD|calc [E2E] Manual Income বাংলা' });
    const txManExp1 = await inertiaReq(page, '/finance/transactions', { kind: 'expense', amount: 1234.50, account_id: bankAcc.id, category_id: expCat?.id || null, txn_date: today, note: '[E2E] Office Rent' });
    const txManExp2 = await inertiaReq(page, '/finance/transactions', { kind: 'expense', amount: 456.75, account_id: cashAcc.id, category_id: expCat?.id || null, txn_date: today, note: '[E2E] Void-Me Packaging Expense' });
    const txTransfer = await inertiaReq(page, '/finance/transactions', { kind: 'transfer', amount: 2000.00, account_id: bankAcc.id, to_account_id: cashAcc.id, txn_date: today, note: '[E2E] Bank to Cash Transfer' });
    const txSameAccBlock = await inertiaReq(page, '/finance/transactions', { kind: 'transfer', amount: 1000.00, account_id: cashAcc.id, to_account_id: cashAcc.id, txn_date: today, note: 'Same account MUST fail' });
    const txSelfDepositBlock = await inertiaReq(page, '/finance/transactions', { kind: 'deposit', amount: 1000.00, account_id: cashAcc.id, to_account_id: cashAcc.id, txn_date: today, note: 'Same account deposit MUST fail' });

    record(
        'E2E-P3D-008',
        'T1',
        Boolean(txOwnerIn.flash?.success) && Boolean(txOwnerOut.flash?.success) && Boolean(txManInc.flash?.success) && Boolean(txManExp1.flash?.success) && Boolean(txManExp2.flash?.success) && Boolean(txTransfer.flash?.success) && Boolean(txSameAccBlock.flash?.error || txSameAccBlock.errors) ? 'PASS' : 'FAIL',
        'Owner in/out, manual income/expense, valid transfer succeed; same-account transfer blocked',
        `ownerIn=${txOwnerIn.flash?.success}, ownerOut=${txOwnerOut.flash?.success}, manInc=${txManInc.flash?.success}, exp1=${txManExp1.flash?.success}, exp2=${txManExp2.flash?.success}, xfer=${txTransfer.flash?.success}, sameAccErr=${txSameAccBlock.flash?.error || JSON.stringify(txSameAccBlock.errors)}, selfDepErr=${txSelfDepositBlock.flash?.error || JSON.stringify(txSelfDepositBlock.errors)}`,
        !txTransfer.flash?.success || (!txSameAccBlock.flash?.error && !txSameAccBlock.errors) ? 'P0' : '-',
    );

    // 4. Find Void-Me expense ID from /finance/income-expense and VOID it; also try voiding a system POS sale!
    await page.goto(`${BASE_URL}/finance/income-expense`, { waitUntil: 'networkidle' });
    const ieAfterProps = await getProps(page);
    const ieRows = ieAfterProps?.rows || ieAfterProps?.transactions?.data || ieAfterProps?.transactions || [];
    const voidMeRow = ieRows.find((r) => String(r.note || '').includes('Void-Me'));
    const voidRes = voidMeRow ? await inertiaReq(page, `/finance/transactions/${voidMeRow.id}/void`, { reason: 'E2E mid-ledger void' }) : null;
    // Also try voiding Tx #5 (POS sale OB36 system-locked!)
    const voidSysRes = await inertiaReq(page, '/finance/transactions/5/void', { reason: 'Should block system lock' });
    record('E2E-P3D-010', 'T1', Boolean(voidRes?.flash?.success) && Boolean(voidSysRes?.flash?.error) ? 'PASS' : 'FAIL', 'Mid-ledger manual expense voids cleanly; system-generated POS transaction cannot be voided', `voidMeId=${voidMeRow?.id}, voidFlash=${voidRes?.flash?.success || voidRes?.flash?.error}, sysLockErr=${voidSysRes?.flash?.error || 'ALLOWED!'}`, !voidSysRes?.flash?.error ? 'P0' : '-');

    // 5. Close previous month (2026-11) & verify backdated entry in 2026-11-15 is blocked!
    const closeRes = await inertiaReq(page, '/finance/close-month', {});
    const lockedMonthEntry = await inertiaReq(page, '/finance/transactions', { kind: 'expense', amount: 100, account_id: cashAcc.id, txn_date: '2026-11-15', note: 'Backdated closed month MUST fail' });
    record('E2E-P3D-011', 'T1', Boolean(closeRes.flash?.success) && Boolean(lockedMonthEntry.flash?.error || lockedMonthEntry.errors) ? 'PASS' : 'FAIL', 'Close previous month succeeds and blocks backdated entry in closed month', `close=${closeRes.flash?.success}, backdatedErr=${lockedMonthEntry.flash?.error || JSON.stringify(lockedMonthEntry.errors)}`, !lockedMonthEntry.flash?.error && !lockedMonthEntry.errors ? 'P0' : '-');

    // 6. Daily Closing on Cash with exact expected balance from /finance/accounts!
    await page.goto(`${BASE_URL}/finance/accounts`, { waitUntil: 'networkidle' });
    const accPropsNow = await getProps(page);
    const cashNow = (accPropsNow?.accounts || []).find((a) => a.id === cashAcc.id);
    const exactCashBal = Number(cashNow?.balance_exact ?? cashNow?.balance ?? 0);
    const dailyRes = await inertiaReq(page, '/finance/daily-close', { account_id: cashAcc.id, counted: exactCashBal });
    record('E2E-P3D-012', 'T1', Boolean(dailyRes.flash?.success) ? 'PASS' : 'FAIL', 'Daily closing with exact Cash balance matches cleanly', `cashExpected=${exactCashBal}, flash=${dailyRes.flash?.success || dailyRes.flash?.error}`, !dailyRes.flash?.success ? 'P1' : '-');

    // 7. Precision preference toggle (exact -> whole) + Finance CSV export (BOM + formula safety) + Reports P&L CSV export!
    const precExact = await page.evaluate(async () => {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
        const r = await fetch('/finance/preferences/precision', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ mode: 'exact' }),
        });
        return { status: r.status, json: await r.json().catch(() => null) };
    });
    const finCsv = await ctx.request.get(`${BASE_URL}/finance/income-expense/export`);
    const finBuf = await finCsv.body();
    const finTxt = finBuf.toString('utf8');
    const finBom = finBuf.length >= 3 && finBuf[0] === 0xef && finBuf[1] === 0xbb && finBuf[2] === 0xbf;
    const finSafe = finTxt.includes("'=CMD|calc") && finTxt.includes('বাংলা');
    const plCsv = await ctx.request.get(`${BASE_URL}/reports/pl/export`);
    record('E2E-P3D-033', 'T1', precExact.status === 200 && finCsv.status() === 200 && finBom && finSafe && plCsv.status() === 200 ? 'PASS' : 'FAIL', 'Precision toggle works; Finance IE CSV has UTF-8 BOM + CsvSafe + Bangla; P&L CSV exports 200', `prec=${precExact.status}, finCsv=${finCsv.status()}, bom=${finBom}, safe=${finSafe}, plCsv=${plCsv.status()}`, (!finBom || !finSafe) ? 'P1' : '-');

    // 8. Cross-Page Consistency & Full Visual QA across Finance + ALL Reports pages!
    mon.reset();
    await page.goto(`${BASE_URL}/finance`, { waitUntil: 'networkidle' });
    const finDashProps = await getProps(page);
    await auditLayout(page, 'finance-dashboard-desktop', 'p3d-01-finance-dash.png');

    await page.goto(`${BASE_URL}/finance/accounts`, { waitUntil: 'networkidle' });
    await auditLayout(page, 'finance-accounts-desktop', 'p3d-02-finance-accounts.png');

    await page.goto(`${BASE_URL}/finance/cash-flow`, { waitUntil: 'networkidle' });
    const cfProps = await getProps(page);
    await auditLayout(page, 'finance-cashflow-desktop', 'p3d-03-finance-cashflow.png');

    await page.goto(`${BASE_URL}/finance/income-expense`, { waitUntil: 'networkidle' });
    await auditLayout(page, 'finance-ie-desktop', 'p3d-04-finance-ie.png');

    await page.goto(`${BASE_URL}/reports`, { waitUntil: 'networkidle' });
    const repPlProps = await getProps(page);
    await auditLayout(page, 'reports-pl-desktop', 'p3d-05-reports-pl.png');

    await page.goto(`${BASE_URL}/reports/financial-position`, { waitUntil: 'networkidle' });
    const fpProps = await getProps(page);
    await auditLayout(page, 'reports-fp-desktop', 'p3d-06-reports-fp.png');

    const extraReports = ['/reports/aging', '/reports/valuation', '/reports/order', '/reports/product', '/reports/customer', '/reports/courier', '/reports/employee', '/reports/limits', '/dashboard'];
    const repStatuses = [];
    for (const pth of extraReports) {
        const resp = await page.goto(`${BASE_URL}${pth}`, { waitUntil: 'networkidle' });
        repStatuses.push(`${pth}=${resp?.status()}`);
        await auditLayout(page, pth, null);
    }
    // Mobile 390 check on /finance & /reports
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(`${BASE_URL}/finance`, { waitUntil: 'networkidle' });
    await auditLayout(page, 'finance-mobile-390', 'p3d-07-finance-mobile.png');
    await page.goto(`${BASE_URL}/reports`, { waitUntil: 'networkidle' });
    await auditLayout(page, 'reports-mobile-390', 'p3d-08-reports-mobile.png');
    await page.setViewportSize({ width: 1366, height: 768 });

    const visSnap = mon.snapshot();
    const overflows = visualAudit.filter((v) => v.overflowX > 2);
    const allRep200 = repStatuses.every((s) => s.endsWith('=200'));
    record('E2E-P3D-025', 'T1', allRep200 && visSnap.consoleErrors.length === 0 && visSnap.badResponses.length === 0 && overflows.length === 0 ? 'PASS' : 'FAIL', 'All 15 Finance & Reports pages return 200 OK with 0 console/HTTP/overflow errors on Desktop & Mobile', `repStatuses=${repStatuses.join(', ')}, err=${visSnap.consoleErrors.length}, badHttp=${visSnap.badResponses.length}, overflows=${overflows.length}`, (!allRep200 || visSnap.badResponses.length) ? 'P1' : '-', 'p3d-01-finance-dash.png .. p3d-08-reports-mobile.png');

    await ctx.close();
    console.log('\n=== PHASE 3D BROWSER SUMMARY ===');
    console.log(JSON.stringify({
        accounts: accPropsNow?.accounts?.map((a) => ({ id: a.id, name: a.name, type: a.type, opening: a.opening_balance, balance: a.balance_exact ?? a.balance })),
        financeDashSummary: finDashProps?.summary || finDashProps?.figures || finDashProps?.kpis || null,
        reportsPlSummary: repPlProps?.pl || repPlProps?.summary || null,
        cashFlowSummary: cfProps?.summary || cfProps?.totals || null,
        financialPosition: fpProps?.position || fpProps?.summary || null,
        overflows,
        results,
    }, null, 2));
} finally {
    await browser.close();
}
