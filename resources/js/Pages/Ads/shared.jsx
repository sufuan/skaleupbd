import { Link, router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { CheckCircle2, CircleDashed, Coins, Layers, Settings, SlidersHorizontal, TrendingUp, Wallet } from 'lucide-react';
import './ads.css';

export const tk = (v) =>
    toLocaleDigits('৳' + Number(v || 0).toLocaleString('en-IN', { maximumFractionDigits: 2 }));

export const num = (v) => toLocaleDigits(Number(v || 0).toLocaleString('en-IN'));

export function Days({ base, days }) {
    return (
        <div className="adsx-days" role="group" aria-label={t('Date range')}>
            {[7, 30, 90].map((d) => (
                <Link key={d} href={`${base}?days=${d}`} className={Number(days) === d ? 'on' : ''}>
                    {d === 30 ? t('Last 30 days') : t(`Last ${d} days`)}
                </Link>
            ))}
        </div>
    );
}

export function ConnectChips({ ads }) {
    const items = [
        { key: 'meta', label: 'Meta', on: Boolean(ads?.meta?.connected), href: '/settings?group=api&tab=ads' },
        { key: 'tiktok', label: 'TikTok', on: Boolean(ads?.tiktok?.connected), href: '/settings?group=api&tab=ads' },
        { key: 'google', label: 'Google', on: Boolean(ads?.google?.connected), href: '/settings?group=api&tab=ads' },
    ];
    return (
        <div className="adsx-connect">
            <span className="adsx-lbl">{t('Connect')}</span>
            {items.map((item) => (
                <Link key={item.key} href={item.href} className={`adsx-chip ${item.on ? 'on' : ''}`}>
                    {item.on ? (
                        <CheckCircle2 size={14} strokeWidth={2.2} aria-hidden="true" />
                    ) : (
                        <CircleDashed size={14} strokeWidth={2} aria-hidden="true" />
                    )}
                    <span>
                        {item.label} · {item.on ? t('Connected') : t('Not connected')}
                    </span>
                </Link>
            ))}
            <Link href="/settings?group=api&tab=ads" className="adsx-chip">
                <Settings size={14} strokeWidth={2} aria-hidden="true" />
                <span>{t('Ad & Pixel Settings')}</span>
            </Link>
        </div>
    );
}

const ADS_NAV_ITEMS = [
    { href: '/ads', label: 'Ads Dashboard', shortLabel: 'Home', Icon: Layers },
    { href: '/ads/meta', label: 'Meta Ads', shortLabel: 'Meta', Icon: SlidersHorizontal },
    { href: '/ads/record-spend', label: 'Add spend manually', shortLabel: 'Spend', Icon: Coins },
    { href: '/ads/ad-profit', label: 'Ad Profit', shortLabel: 'Profit', Icon: TrendingUp },
    { href: '/finance/income-expense', label: 'All Expenses', shortLabel: 'Finance', Icon: Wallet },
    { href: '/settings?group=api&tab=ads', label: 'Ad Settings', shortLabel: 'Settings', Icon: Settings },
];

export function Shortcuts() {
    const page = usePage();
    const current = (page.url || '').split('?')[0];
    return (
        <>
            <nav className="adsx-shortcuts" aria-label={t('Ads navigation')}>
                <span className="adsx-lbl">{t('Shortcuts')}</span>
                {ADS_NAV_ITEMS.map(({ href, label, Icon }) => {
                    const active = current === href;
                    return (
                        <Link key={href} href={href} className={active ? 'act' : ''}>
                            <Icon size={14} strokeWidth={2} aria-hidden="true" />
                            <span>{t(label)}</span>
                        </Link>
                    );
                })}
            </nav>
            <nav className="adsx-thumb-dock" aria-label={t('Ads quick dock')}>
                {ADS_NAV_ITEMS.map(({ href, shortLabel, Icon }) => {
                    const active = current === href;
                    return (
                        <Link key={href} href={href} className={active ? 'act' : ''}>
                            <Icon size={16} strokeWidth={2.1} aria-hidden="true" />
                            <span>{t(shortLabel)}</span>
                        </Link>
                    );
                })}
            </nav>
        </>
    );
}

export function RoasDial({ roas, gaugePct }) {
    const radius = 40;
    const circ = 2 * Math.PI * radius;
    const pct = Math.max(0, Math.min(100, Number(gaugePct || 0)));
    const dash = circ - (pct / 100) * circ;
    const display = roas === null || roas === undefined ? '—' : `${toLocaleDigits(Number(roas).toFixed(2))}x`;

    return (
        <div className="adsx-hero-dial" aria-label={`${t('True ROAS')}: ${display}`}>
            <svg className="adsx-dial-svg" viewBox="0 0 100 100" role="img" aria-hidden="true">
                <circle cx="50" cy="50" r={radius} fill="none" stroke="rgba(255,255,255,0.16)" strokeWidth="9" />
                <circle
                    cx="50"
                    cy="50"
                    r={radius}
                    fill="none"
                    stroke={roas !== null && Number(roas) < 1 ? '#F87171' : '#4ADE80'}
                    strokeWidth="9"
                    strokeLinecap="round"
                    strokeDasharray={circ}
                    strokeDashoffset={dash}
                    transform="rotate(-90 50 50)"
                />
                <text x="50" y="48" textAnchor="middle" fill="#FFFFFF" fontSize="17" fontWeight="800">
                    {display}
                </text>
                <text x="50" y="64" textAnchor="middle" fill="rgba(255,255,255,0.72)" fontSize="9.5" fontWeight="600">
                    {t('True ROAS')}
                </text>
            </svg>
        </div>
    );
}

export function Stat({ label, value, sub, tone = '' }) {
    return (
        <div className="adsx-stat">
            <span>{label}</span>
            <b className={tone}>{value}</b>
            {sub && <small>{sub}</small>}
        </div>
    );
}

/** Automatic refresh (owner 2026-12-20): the page renders from cache at
 *  once, then - only if the server says the data is stale - one background
 *  sync runs and the page quietly reloads its numbers. While the page
 *  stays open it checks again every 15 minutes; the server re-decides
 *  staleness, so Meta is never polled harder than its own update rate.
 *  The Sync button stays as a secondary control, never a requirement. */
export function useAdsAutoSync(ads) {
    const busy = useRef(false);
    const connected = Boolean(ads?.meta?.connected);
    const stale = Boolean(ads?.sync_stale);
    const lastSync = ads?.meta?.last_sync || '';
    useEffect(() => {
        if (!connected) return undefined;
        const run = async () => {
            if (busy.current || document.hidden) return;
            busy.current = true;
            try {
                const res = await fetch('/ads/auto-sync', {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                });
                const data = res.ok ? await res.json() : null;
                if (data?.synced) router.reload({ preserveScroll: true });
            } catch { /* cache stays on screen; the next check retries */ }
            busy.current = false;
        };
        if (stale) run();
        const id = setInterval(run, 15 * 60 * 1000);
        return () => clearInterval(id);
    }, [connected, stale, lastSync]);
}

/** Campaign -> orders, first on the Ads dashboard (owner 2026-12-20).
 *  Only what a seller decides with: orders, delivered, revenue, spend,
 *  profit, cost per order. Attribution is the utm_campaign captured at
 *  order time - untagged orders sit in their own row, never spread
 *  across campaigns. Long lists fold behind one button. */
export function CampaignOrders({ data }) {
    const [all, setAll] = useState(false);
    const rows = Array.isArray(data?.rows) ? data.rows : [];
    const unmatched = Array.isArray(data?.unmatched) ? data.unmatched : [];
    const untagged = data?.untagged || null;
    if (rows.length === 0 && unmatched.length === 0) return null;
    const shown = all ? rows : rows.slice(0, 8);
    const dash = (v, fmt) => (v === null || v === undefined ? '—' : fmt(v));
    const profitCell = (v) => (v === null || v === undefined ? '—' : (
        <b style={{ color: Number(v) < 0 ? '#B42318' : '#15803D' }}>{tk(v)}</b>
    ));
    const extra = [
        ...unmatched.map((u) => ({ ...u, name: u.tag, note: t('Tag matches no synced campaign') })),
        ...(untagged && untagged.orders > 0
            ? [{ ...untagged, name: t('Orders with no campaign tag'), note: t('Chat, phone and untagged website orders') }]
            : []),
    ];
    return (
        <div className="adsx-card">
            <h3>{t('Which campaign brought which orders')}</h3>
            <div className="adsx-sub">
                {t('Last 30 days. An order counts for a campaign only when its ad link carried that campaign tag — nothing is guessed. Revenue and profit count delivered orders.')}
            </div>
            {Number(data?.attributed_orders || 0) === 0 && (
                <div className="adsx-feedback ok" style={{ marginBottom: 12 }}>
                    <span>
                        {t('No order carries a campaign tag yet. Add this to the website URL of your Meta ads, and every order from then on will name its campaign by itself:')}
                        {' '}<b style={{ wordBreak: 'break-all' }}>utm_source=facebook&amp;utm_medium=paid&amp;utm_campaign={'{{campaign.name}}'}</b>
                    </span>
                </div>
            )}
            <div className="adsx-tbl-wrap adsx-tbl-desktop" style={{ marginBottom: 0 }}>
                <table className="adsx-tbl">
                    <thead>
                        <tr>
                            <th>{t('Campaign')}</th>
                            <th className="num">{t('Orders')}</th>
                            <th className="num">{t('Delivered')}</th>
                            <th className="num">{t('Revenue')}</th>
                            <th className="num">{t('Spend')}</th>
                            <th className="num">{t('Profit')}</th>
                            <th className="num">{t('Cost per order')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {shown.map((c) => (
                            <tr key={c.id}>
                                <td>
                                    <span style={{ fontWeight: 600 }}>{c.name}</span>
                                    <span style={{ display: 'block', fontSize: 12, color: 'var(--mut)' }}>{c.status || ''}</span>
                                </td>
                                <td className="num"><b>{num(c.orders)}</b></td>
                                <td className="num">{num(c.delivered)}</td>
                                <td className="num">{tk(c.revenue)}</td>
                                <td className="num">{dash(c.spend, tk)}</td>
                                <td className="num">{profitCell(c.profit)}</td>
                                <td className="num">{dash(c.cost_per_order, tk)}</td>
                            </tr>
                        ))}
                        {extra.map((c) => (
                            <tr key={c.name}>
                                <td>
                                    <span style={{ fontWeight: 600 }}>{c.name}</span>
                                    <span style={{ display: 'block', fontSize: 12, color: 'var(--mut)' }}>{c.note}</span>
                                </td>
                                <td className="num"><b>{num(c.orders)}</b></td>
                                <td className="num">{num(c.delivered)}</td>
                                <td className="num">{tk(c.revenue)}</td>
                                <td className="num">—</td>
                                <td className="num">—</td>
                                <td className="num">—</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            <div className="adsx-mobile-list">
                {[...shown, ...extra].map((c) => (
                    <div key={c.id || c.name} className="adsx-mobile-card">
                        <div className="adsx-mobile-top">
                            <strong style={{ fontSize: 14 }}>{c.name}</strong>
                            <b style={{ fontSize: 14.5 }}>{num(c.orders)} {t('orders')}</b>
                        </div>
                        <div className="adsx-mobile-meta">
                            <span>{t('Delivered')}: {num(c.delivered)}</span>
                            <span>{t('Revenue')}: {tk(c.revenue)}</span>
                            <span>{t('Spend')}: {dash(c.spend, tk)}</span>
                            <span>{t('Profit')}: {profitCell(c.profit)}</span>
                            <span>{t('Cost per order')}: {dash(c.cost_per_order, tk)}</span>
                        </div>
                    </div>
                ))}
            </div>
            {rows.length > 8 && (
                <div className="adsx-actions">
                    <button type="button" className="btn" onClick={() => setAll((v) => !v)}>
                        {all ? t('Show fewer campaigns') : `${t('Show all')} ${num(rows.length)} ${t('campaigns')}`}
                    </button>
                </div>
            )}
        </div>
    );
}
