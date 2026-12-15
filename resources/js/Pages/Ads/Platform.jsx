import AppLayout from '@/Layouts/AppLayout';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { Shortcuts, Stat, tk } from './shared';

const COPY = {
    tiktok: { title: 'TikTok Ads', idLabel: 'Advertiser ID', idPh: '7000000000000000000',
        help: 'Save your TikTok advertiser ID and access token. Campaign sync for TikTok is not live yet — nothing here is faked: until sync ships, record TikTok spend by hand and it counts in Ad Profit.' },
    google: { title: 'Google Ads', idLabel: 'Customer ID', idPh: '123-456-7890',
        help: 'Save your Google Ads customer ID and access token. Campaign sync for Google is not live yet — nothing here is faked: until sync ships, record Google spend by hand and it counts in Ad Profit.' },
};

export default function Platform({ platform, config, ads }) {
    const c = COPY[platform];
    const form = useForm({ advertiser_id: config.advertiser_id || '', token: '', name: config.name || '' });
    const spend = platform === 'tiktok' ? ads.tiktok_spend : ads.google_spend;
    return (
        <AppLayout><Head title={c.title} />
            <div className="adsx-head">
                <div><h1>{c.title}</h1><p>{c.help}</p></div>
            </div>
            <Shortcuts />
            <div className="adsx-stats4">
                <Stat label="Status" value={config.connected ? 'Saved' : 'Not connected'}
                    sub={config.connected ? `${config.name || c.idLabel} · ${config.advertiser_id}` : 'No advertiser saved yet'} />
                <Stat label="Synced Spend" value={tk(spend)} sub="Sync not live yet — no invented numbers" />
                <Stat label="Recorded Spend" value={tk(ads.recorded_spend)} sub="All platforms, hand-recorded" />
                <Stat label="Orders from Ads" value={ads.orders} sub={`Tracked revenue ${tk(ads.revenue)}`} />
            </div>
            <div className="adsx-card">
                <h3>{config.connected ? 'Advertiser account' : `Connect ${c.title}`}</h3>
                <div className="adsx-sub">The token is stored encrypted and never shown again. Pixel events for this platform live in Settings, Website Integration.</div>
                <form onSubmit={(e) => { e.preventDefault(); form.post(`/ads/platform/${platform}/connect`, { preserveScroll: true }); }}>
                    <label className="adsx-fld">{c.idLabel}
                        <input value={form.data.advertiser_id} onChange={(e) => form.setData('advertiser_id', e.target.value)} placeholder={c.idPh} /></label>
                    <label className="adsx-fld">Account name (optional)
                        <input value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} /></label>
                    <label className="adsx-fld">Access token
                        <input type="password" value={form.data.token} onChange={(e) => form.setData('token', e.target.value)} /></label>
                    <div className="adsx-actions">
                        <button className="btn pri" disabled={form.processing}>{config.connected ? 'Save advertiser' : `Connect ${c.title}`}</button>
                        {config.connected && <button type="button" className="btn"
                            onClick={() => router.post(`/ads/platform/${platform}/disconnect`, {}, { preserveScroll: true })}>Disconnect</button>}
                        <Link className="btn" href="/ads/record-spend">Record Ad Spend</Link>
                        <Link className="btn" href="/settings?group=api">Pixel settings</Link>
                    </div>
                </form>
            </div>
        </AppLayout>
    );
}
