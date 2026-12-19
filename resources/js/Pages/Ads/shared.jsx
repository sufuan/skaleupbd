import { Link, usePage } from '@inertiajs/react';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { CheckCircle2, CircleDashed, Coins, Layers, SlidersHorizontal, TrendingUp, Wallet } from 'lucide-react';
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
        { key: 'meta', label: 'Meta', on: Boolean(ads?.meta?.connected), href: '/ads/meta' },
        { key: 'tiktok', label: 'TikTok', on: Boolean(ads?.tiktok?.connected), href: '/ads/tiktok' },
        { key: 'google', label: 'Google', on: Boolean(ads?.google?.connected), href: '/ads/google' },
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
        </div>
    );
}

const ADS_NAV_ITEMS = [
    { href: '/ads', label: 'Ads Dashboard', shortLabel: 'Home', Icon: Layers },
    { href: '/ads/meta', label: 'Meta Ads', shortLabel: 'Meta', Icon: SlidersHorizontal },
    { href: '/ads/record-spend', label: 'Record Ad Spend', shortLabel: 'Spend', Icon: Coins },
    { href: '/ads/ad-profit', label: 'Ad Profit', shortLabel: 'Profit', Icon: TrendingUp },
    { href: '/finance/income-expense', label: 'All Expenses', shortLabel: 'Finance', Icon: Wallet },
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
