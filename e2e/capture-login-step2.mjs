import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

const phase = process.argv[2] || 'before';
const baseUrl = process.argv[3] || 'http://127.0.0.1:8765';
const outDir = path.resolve(process.cwd(), '../docs/e2e/screenshots/step2');
fs.mkdirSync(outDir, { recursive: true });

const cases = [
    { name: `${phase}-desktop-light.png`, viewport: { width: 1366, height: 768 }, theme: 'light' },
    { name: `${phase}-desktop-dark.png`, viewport: { width: 1366, height: 768 }, theme: 'dark' },
    { name: `${phase}-mobile-light.png`, viewport: { width: 390, height: 844 }, theme: 'light' },
    { name: `${phase}-mobile-dark.png`, viewport: { width: 390, height: 844 }, theme: 'dark' },
];

const browser = await chromium.launch({ headless: true });
const summary = [];

try {
    for (const c of cases) {
        const context = await browser.newContext({
            viewport: c.viewport,
            timezoneId: 'Asia/Dhaka',
            colorScheme: c.theme,
        });
        await context.addInitScript((theme) => {
            try {
                window.localStorage.setItem('skaleup_theme', theme);
                document.documentElement.dataset.theme = theme;
            } catch {}
        }, c.theme);
        const page = await context.newPage();
        const consoleErrors = [];
        const pageErrors = [];
        const failedRequests = [];
        page.on('console', (msg) => {
            if (msg.type() === 'error') consoleErrors.push(msg.text());
        });
        page.on('pageerror', (err) => pageErrors.push(err.message));
        page.on('response', (res) => {
            if (res.status() >= 400) failedRequests.push(`${res.status()} ${res.url()}`);
        });

        await page.goto(`${baseUrl}/admin/login`, { waitUntil: 'networkidle' });
        await page.waitForSelector('form input#email');
        await page.evaluate((theme) => {
            document.documentElement.dataset.theme = theme;
        }, c.theme);
        await page.waitForTimeout(300);

        const metrics = await page.evaluate(() => {
            const buttons = Array.from(document.querySelectorAll('button')).map((b) => (b.innerText || '').trim());
            const links = Array.from(document.querySelectorAll('a')).map((a) => ({
                text: (a.innerText || '').trim(),
                href: a.getAttribute('href'),
            }));
            const hasEmail = Boolean(document.querySelector('input#email'));
            const hasPassword = Boolean(document.querySelector('input#password'));
            const hasRemember = Boolean(document.querySelector('input[name="remember"]'));
            const theme = document.documentElement.dataset.theme || '';
            return { buttons, links, hasEmail, hasPassword, hasRemember, theme };
        });

        const filePath = path.join(outDir, c.name);
        await page.screenshot({ path: filePath, fullPage: true });
        summary.push({
            file: c.name,
            viewport: c.viewport,
            theme: c.theme,
            metrics,
            consoleErrors,
            pageErrors,
            failedRequests,
        });
        await context.close();
    }
} finally {
    await browser.close();
}

console.log(JSON.stringify(summary, null, 2));
