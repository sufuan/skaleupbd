import AppLayout from '@/Layouts/AppLayout';
import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { ConnectChips, Days, Shortcuts, Stat, tk, num } from './shared';

export default function Dashboard({ ads }) {
    const [showOptions, setShowOptions] = useState(false);
    const [usdRate, setUsdRate] = useState(ads.meta.usd_rate || 120);
    const [active, setActive] = useState(!!ads.meta.active);
    const noData = !ads.meta.connected && ads.campaigns.length === 0;
    return (
        <AppLayout><Head title="AI Ads Dashboard" />
            <div className="adsx-head">
                <div><h1>AI Ads Dashboard</h1>
                    <p>Ad spend, tracked revenue and true profit from your real orders — last {ads.days} days.</p></div>
                <div className="adsx-sp">
                    <Days base="/ads" days={ads.days} />
                    <button className="btn" onClick={() => setShowOptions(!showOptions)}>Options</button>
                    <button className="btn pri" onClick={() => router.post('/ads/sync-all', {}, { preserveScroll: true })}>Sync All</button>
                </div>
            </div>

            <div className="adsx-card"><ConnectChips ads={ads} />
                {ads.meta.last_sync && <div className="adsx-sub" style={{ margin: '10px 0 0' }}>Meta last synced {ads.meta.last_sync}</div>}
            </div>
            <Shortcuts />

            {showOptions && (
                <form className="adsx-card" onSubmit={(e) => { e.preventDefault(); router.post('/ads/options', { usd_rate: usdRate, active }, { preserveScroll: true }); }}>
                    <h3>Options</h3>
                    <div className="adsx-sub">USD rate converts a USD-billed Meta account into taka. Turning the account off stops its spend counting here.</div>
                    <label className="adsx-fld" style={{ maxWidth: 220 }}>USD rate (৳ per $1)
                        <input type="number" step="0.01" min="1" value={usdRate} onChange={(e) => setUsdRate(e.target.value)} /></label>
                    <div className="adsx-row"><span className="adsx-k">Meta account active</span>
                        <button type="button" aria-label="Meta account active" className={`adsx-toggle ${active ? 'on' : ''}`} onClick={() => setActive(!active)} /></div>
                    <div className="adsx-actions"><button className="btn pri">Save options</button></div>
                </form>
            )}

            {!ads.meta.connected && (
                <div className="adsx-warn">
                    <span>No Meta ad account is connected, so campaign spend cannot sync. Connect it with your own token, or record spend by hand.</span>
                    <Link href="/ads/meta">Connect Meta Ads</Link>
                    <Link href="/ads/record-spend">Record Ad Spend</Link>
                </div>
            )}
            {ads.meta.connected && !ads.meta.active && (
                <div className="adsx-warn"><span>Your Meta ad account is switched off in Options, so its spend is not counted in the totals below.</span></div>
            )}

            <div className="adsx-stats">
                <Stat label="Ad Spend" value={tk(ads.spend)} sub={`Synced ${tk(ads.meta_spend)} + recorded ${tk(ads.recorded_spend)}`} />
                <Stat label="Tracked Revenue" value={tk(ads.revenue)} sub="Orders from ads, grand total" />
                <Stat label="True ROAS" value={ads.roas === null ? '—' : ads.roas.toFixed(2) + 'x'} sub="Tracked revenue / ad spend" />
                <Stat label="Adjusted Profit" value={tk(ads.profit)} sub="Revenue − product cost − delivery − spend" />
                <Stat label="Orders from Ads" value={num(ads.orders)} sub={`${num(ads.impressions)} impressions · ${num(ads.clicks)} clicks`} />
            </div>

            <div className="adsx-stats4">
                <Stat label="Meta" value={tk(ads.meta_spend)}
                    sub={ads.meta.connected ? `${ads.meta.name || ads.meta.ad_account_id} · ${ads.meta.currency || ''} ${num(ads.meta_spend_raw)} synced` : 'Not connected'} />
                <Stat label="TikTok" value={tk(ads.tiktok_spend)}
                    sub={ads.tiktok.connected ? 'Advertiser saved — sync not live yet, record spend by hand' : 'Not connected'} />
                <Stat label="Google" value={tk(ads.google_spend)}
                    sub={ads.google.connected ? 'Advertiser saved — sync not live yet, record spend by hand' : 'Not connected'} />
                <Stat label="Recorded Spend" value={tk(ads.recorded_spend)} sub="Hand-recorded in Finance expenses" />
            </div>

            {noData ? (
                <div className="adsx-card adsx-empty">
                    <b>No campaign data yet</b>
                    <p>Connect Meta and sync, or record your ad spend by hand, and this dashboard fills with real numbers.</p>
                    <div className="adsx-actions" style={{ justifyContent: 'center' }}>
                        <Link className="btn pri" href="/ads/meta">Connect Meta Ads</Link>
                        <Link className="btn" href="/ads?days=30">Show last 30 days</Link>
                    </div>
                </div>
            ) : (
                <div className="adsx-card">
                    <h3>Campaigns</h3>
                    <div className="adsx-sub">{ads.campaigns.length} campaign(s) synced from Meta{ads.meta.last_sync ? ` · last sync ${ads.meta.last_sync}` : ''}</div>
                    {ads.campaigns.length === 0
                        ? <p className="adsx-sub">No campaigns synced yet. <button className="btn" onClick={() => router.post('/ads/sync-all', {}, { preserveScroll: true })}>Sync All</button></p>
                        : <div className="adsx-tbl-wrap" style={{ marginBottom: 0 }}><table className="adsx-tbl">
                            <thead><tr><th>Campaign</th><th>Status</th><th>Objective</th><th>Daily budget</th></tr></thead>
                            <tbody>{ads.campaigns.map((c) => (
                                <tr key={c.id}><td>{c.name}</td>
                                    <td><span className={`adsx-pill ${c.status === 'ACTIVE' ? 'green' : ''}`}>{c.status || '—'}</span></td>
                                    <td>{c.objective || '—'}</td><td>{c.daily_budget === null ? '—' : num(c.daily_budget)}</td></tr>
                            ))}</tbody></table></div>}
                </div>
            )}
        </AppLayout>
    );
}
