import React from 'react';
import { Link, router } from '@inertiajs/react';
import { Download, Printer } from 'lucide-react';
import { t } from '@/lib/i18n';

export const fmt = (n) => '৳' + Math.round(Number(n || 0)).toLocaleString('en-IN');
export const fmtNum = (n) => Math.round(Number(n || 0)).toLocaleString('en-IN');
export const fmtSigned = (n) => {
    const v = Math.round(Number(n || 0));
    if (v > 0) return '+৳' + v.toLocaleString('en-IN');
    if (v < 0) return '−৳' + Math.abs(v).toLocaleString('en-IN');
    return '৳0';
};

const PRESETS = [
    ['today', 'Today'],
    ['7d', 'Last 7 days'],
    ['month', 'This month'],
];

const REPORT_NAV = [
    ['/reports', 'Profit & Loss'],
    ['/reports/order', 'Orders'],
    ['/reports/product', 'Products'],
    ['/reports/courier', 'Couriers'],
    ['/reports/customer', 'Customers'],
    ['/reports/employee', 'Team'],
    ['/reports/call', 'Calls'],
];

export function RepHead({ title, sub, preset = 'month', base, exportKey }) {
    return (
        <div className="rep-head-wrap">
            <div className="rep-head">
                <div>
                    <h1>{t(title)}</h1>
                    {sub && <p className="muted">{t(sub)}</p>}
                </div>
                <div className="rep-head-actions no-print">
                    <div className="fin-period-group" role="group" aria-label={t('Date range')}>
                        {PRESETS.map(([p, label]) => (
                            <button
                                key={p}
                                type="button"
                                className={`fin-seg-btn ${preset === p ? 'active' : ''}`}
                                onClick={() => router.get(base, { preset: p }, { preserveScroll: true })}
                            >
                                {t(label)}
                            </button>
                        ))}
                    </div>
                    <button
                        type="button"
                        className="btn ghost sm"
                        onClick={() => typeof window !== 'undefined' && window.print()}
                    >
                        <Printer size={14} strokeWidth={2} aria-hidden="true" />
                        <span>{t('Print')}</span>
                    </button>
                    {exportKey && (
                        <a href={`/reports/${exportKey}/export?preset=${preset}`} className="btn ghost sm">
                            <Download size={14} strokeWidth={2} aria-hidden="true" />
                            <span>{t('CSV')}</span>
                        </a>
                    )}
                </div>
            </div>

            <nav className="rep-subnav no-print" aria-label={t('Report sections')}>
                {REPORT_NAV.map(([href, label]) => {
                    const active = base === href || (href === '/reports' && base === '/reports/pl');
                    return (
                        <Link key={href} href={href} className={`rep-nav-tab ${active ? 'active' : ''}`}>
                            {t(label)}
                        </Link>
                    );
                })}
            </nav>
        </div>
    );
}

/**
 * Reusable horizontal bar chart whose bars come directly from the table rows below.
 * Guarantees 100% chart-to-table numeric match.
 */
export function ReportBarChart({ title, subtitle, items = [] }) {
    if (!items || items.length === 0) return null;
    const maxVal = Math.max(1, ...items.map((it) => Math.abs(Number(it.value || 0))));

    return (
        <section className="card fin-card rep-chart-card">
            <div className="fin-card-head">
                <div>
                    <h3>{title}</h3>
                    {subtitle && <p className="muted">{subtitle}</p>}
                </div>
            </div>
            <div className="rep-bars">
                {items.map((it, idx) => {
                    const pct = Math.max(3, Math.round((Math.abs(Number(it.value || 0)) / maxVal) * 100));
                    const tone = it.tone || (Number(it.value || 0) < 0 ? 'bad' : 'brand');
                    return (
                        <div key={it.key || idx} className={`rep-bar-row ${it.highlight ? 'highlight' : ''}`}>
                            <div className="rep-bar-meta">
                                <span className="rep-bar-label">{it.label}</span>
                                <span className={`rep-bar-val tone-${tone}`}>
                                    {it.displayValue}
                                    {it.secondary ? <span className="rep-bar-sec"> · {it.secondary}</span> : null}
                                </span>
                            </div>
                            <div className="fin-mini-bar lg">
                                <div className={`fin-mini-bar-fill tone-${tone}`} style={{ width: `${pct}%` }} />
                            </div>
                        </div>
                    );
                })}
            </div>
        </section>
    );
}
