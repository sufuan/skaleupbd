import { Link } from '@inertiajs/react';
import './ads.css';

export const tk = (v) => '৳' + Number(v || 0).toLocaleString('en-IN', { maximumFractionDigits: 2 });
export const num = (v) => Number(v || 0).toLocaleString('en-IN');

export function Days({ base, days }) {
    return (
        <div className="adsx-days">
            {[7, 30, 90].map((d) => (
                <Link key={d} href={`${base}?days=${d}`} className={days === d ? 'on' : ''}>
                    {d === 30 ? 'Last 30 days' : `Last ${d} days`}
                </Link>
            ))}
        </div>
    );
}

export function ConnectChips({ ads }) {
    const chip = (label, on, href) => (
        <Link key={label} href={href} className={`adsx-chip ${on ? 'on' : ''}`}>
            <i />{label}{on ? ' connected' : ''}
        </Link>
    );
    return (
        <div className="adsx-connect">
            <span className="adsx-lbl">CONNECT</span>
            {chip('Meta', ads.meta.connected, '/ads/meta')}
            {chip('Google', ads.google.connected, '/ads/google')}
            {chip('TikTok', ads.tiktok.connected, '/ads/tiktok')}
        </div>
    );
}

export function Shortcuts() {
    return (
        <div className="adsx-shortcuts">
            <span className="adsx-lbl">SHORTCUTS</span>
            <Link href="/ads/meta">Meta Ads</Link>
            <Link href="/ads/record-spend">Record Ad Spend</Link>
            <Link href="/ads/ad-profit">Ad Profit</Link>
            <Link href="/finance/income-expense">All Expenses</Link>
        </div>
    );
}

export function Stat({ label, value, sub }) {
    return (
        <div className="adsx-stat"><span>{label}</span><b>{value}</b>{sub && <small>{sub}</small>}</div>
    );
}
