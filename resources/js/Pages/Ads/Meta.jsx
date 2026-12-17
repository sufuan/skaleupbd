import AppLayout from '@/Layouts/AppLayout';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Days, Shortcuts, Stat, tk, num } from './shared';
import { MetaTokenHelp } from './ConnectHelp';

export default function Meta({ ads }) {
    const m = ads.meta;
    const form = useForm({ ad_account_id: '', token: '' });
    const [manual, setManual] = useState(!m.connected);
    const [usdRate, setUsdRate] = useState(m.usd_rate || 120);
    const [billedTo, setBilledTo] = useState(m.billed_to || '');
    const [active, setActive] = useState(!!m.active);
    return (
        <AppLayout><Head title="Meta Ads" />
            <div className="adsx-head">
                <div><h1>Meta Ads</h1><p>Your own ad account, connected with your token. No Business Manager verification needed from us.</p></div>
                <div className="adsx-sp"><Days base="/ads/meta" days={ads.days} />
                    <button className="btn pri" onClick={() => router.post('/ads/sync', {}, { preserveScroll: true })}>Sync from Meta</button></div>
            </div>
            <Shortcuts />

            <div className="adsx-card">
                <h3>Ad accounts</h3>
                <div className="adsx-sub">One Meta ad account per shop, billed to you by Meta directly.</div>
                {m.connected ? (
                    <>
                        <div className="adsx-row"><span className="adsx-k">Account name</span><span className="adsx-v">{m.name || '—'}</span>
                            <span className={`adsx-pill ${active ? 'green' : 'amber'}`}>{active ? 'Active' : 'Off'}</span></div>
                        <div className="adsx-row"><span className="adsx-k">Account ID</span><span className="adsx-v">{m.ad_account_id}</span></div>
                        <div className="adsx-row"><span className="adsx-k">Billed to</span>
                            <input style={{ border: '1px solid #D1D5DB', borderRadius: 8, padding: '7px 10px', fontFamily: 'inherit' }}
                                value={billedTo} onChange={(e) => setBilledTo(e.target.value)} placeholder="Name on the Meta bill" /></div>
                        <div className="adsx-row"><span className="adsx-k">Currency</span><span className="adsx-v">{m.currency || '—'}</span>
                            {m.currency === 'USD' && <span>USD rate ৳<input type="number" step="0.01" min="1" value={usdRate}
                                onChange={(e) => setUsdRate(e.target.value)}
                                style={{ width: 90, border: '1px solid #D1D5DB', borderRadius: 8, padding: '7px 10px', fontFamily: 'inherit' }} /> per $1</span>}</div>
                        <div className="adsx-row"><span className="adsx-k">Active</span>
                            <button type="button" aria-label="Active" className={`adsx-toggle ${active ? 'on' : ''}`} onClick={() => setActive(!active)} />
                            <span className="adsx-sub" style={{ margin: 0 }}>Off stops this account's spend counting on the dashboard.</span></div>
                        <div className="adsx-row"><span className="adsx-k">Last sync</span><span className="adsx-v">{m.last_sync || 'Never synced yet'}</span></div>
                        <div className="adsx-actions">
                            <button className="btn pri" onClick={() => router.post('/ads/options', { usd_rate: usdRate, billed_to: billedTo, active }, { preserveScroll: true })}>Save</button>
                            <button className="btn" onClick={() => router.post('/ads/test-connection', {}, { preserveScroll: true })}>Test Connection</button>
                            <button className="btn" onClick={() => setManual(!manual)}>Manual token</button>
                            <button className="btn" onClick={() => router.post('/ads/disconnect', {}, { preserveScroll: true })}>Disconnect</button>
                        </div>
                    </>
                ) : (
                    <div className="adsx-actions" style={{ marginTop: 0 }}>
                        <button className="btn pri" onClick={() => setManual(true)}>Connect Facebook Ads</button>
                        <button className="btn" onClick={() => setManual(!manual)}>Manual token</button>
                    </div>
                )}
                {manual && (
                    <form style={{ marginTop: 16 }} onSubmit={(e) => { e.preventDefault(); form.post('/ads/connect', { preserveScroll: true }); }}>
                        <div className="adsx-sub">Paste the ad account ID and a token with ads_read permission. The token is stored encrypted and never shown again.</div>
                        <label className="adsx-fld">Ad account ID
                            <input value={form.data.ad_account_id} onChange={(e) => form.setData('ad_account_id', e.target.value)} placeholder="1234567890" /></label>
                        <label className="adsx-fld">Access token
                            <input type="password" value={form.data.token} onChange={(e) => form.setData('token', e.target.value)} placeholder="EAAB..." /></label>
                        <button className="btn pri" disabled={form.processing}>Connect Facebook Ads</button>
                        <MetaTokenHelp defaultOpen={!m.connected} />
                    </form>
                )}
            </div>

            <div className="adsx-stats4">
                <Stat label="Meta Spend" value={tk(ads.meta_spend)} sub={`${m.currency || ''} ${num(ads.meta_spend_raw)} last 30 days synced`} />
                <Stat label="Impressions" value={num(ads.impressions)} sub="Last 30 days synced" />
                <Stat label="Clicks" value={num(ads.clicks)} sub="Last 30 days synced" />
                <Stat label="Orders from Ads" value={num(ads.orders)} sub={`Tracked revenue ${tk(ads.revenue)}`} />
            </div>

            <div className="adsx-card">
                <h3>Campaigns</h3>
                <div className="adsx-sub">Synced from Meta{m.last_sync ? ` · last sync ${m.last_sync}` : ''}</div>
                {ads.campaigns.length === 0 ? (
                    <div className="adsx-empty"><b>No campaign data yet</b>
                        <p>{m.connected ? 'Sync from Meta to pull your campaigns in.' : 'Connect your ad account first, then sync.'}</p>
                        <button className="btn pri" onClick={() => router.post('/ads/sync', {}, { preserveScroll: true })}>Sync from Meta</button></div>
                ) : (
                    <div className="adsx-tbl-wrap" style={{ marginBottom: 0 }}><table className="adsx-tbl">
                        <thead><tr><th>Campaign</th><th>Status</th><th>Objective</th><th>Daily budget</th><th>Impressions</th><th>Clicks</th></tr></thead>
                        <tbody>{ads.campaigns.map((c) => (
                            <tr key={c.id}><td>{c.name}<span style={{ display: 'block', fontSize: 12, color: '#94A3B8' }}>{c.id}</span></td>
                                <td><span className={`adsx-pill ${c.status === 'ACTIVE' ? 'green' : ''}`}>{c.status || '—'}</span></td>
                                <td>{c.objective || '—'}</td><td>{c.daily_budget === null ? '—' : num(c.daily_budget)}</td>
                                <td>{num(c.impressions)}</td><td>{num(c.clicks)}</td></tr>
                        ))}</tbody></table></div>
                )}
                <div className="adsx-actions"><Link className="btn" href="/ads/record-spend">Record Ad Spend</Link>
                    <Link className="btn" href="/ads/ad-profit">Ad Profit</Link></div>
            </div>
        </AppLayout>
    );
}
