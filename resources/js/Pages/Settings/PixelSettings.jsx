import { router, useForm } from '@inertiajs/react';
import { MetaPixelHelp } from '../Ads/ConnectHelp';
import '../Ads/ads.css';

const PROVIDERS = [
    ['meta', 'Meta Pixel / Conversions API', 'Pixel / Dataset ID', '1234567890123456',
        'Server-side Purchase events go to this dataset when an order is approved. Find the ID and generate an access token in Events Manager, Settings.'],
    ['tiktok', 'TikTok Pixel / Events API', 'Pixel ID', 'C1234567890ABCDEF',
        'Server-side CompletePayment events go to this pixel when an order is approved. Find the ID and access token in TikTok Events Manager.'],
    ['ga4', 'Google Analytics 4', 'Measurement ID', 'G-XXXXXXXXXX',
        'Server-side purchase events go to this GA4 property when an order is approved. The access token is the Measurement Protocol API secret from GA4 Admin, Data Streams.'],
];

function ProviderCard({ provider, title, idLabel, idPh, help, data }) {
    const d = data || { id: '', has_token: false, test_event_code: '', health: { sent: 0, pending: 0, failed: 0 }, last: null };
    const form = useForm({ id: d.id || '', token: '', test_event_code: d.test_event_code || '' });
    const h = d.health || {};
    return (
        <form className="card" style={{ marginTop: 16 }} onSubmit={(e) => { e.preventDefault(); form.post(`/settings/pixel/${provider}`, { preserveScroll: true }); }}>
            <h3>{title}</h3>
            <div className="card-sub">{help}</div>
            <div style={{ margin: '6px 0 10px' }}>
                <span className={`pill ${d.id && d.has_token ? 'green' : 'amber'}`}>{d.id && d.has_token ? 'Configured' : 'Not configured'}</span>
            </div>
            <label className="adsx-fld">{idLabel}
                <input value={form.data.id} onChange={(e) => form.setData('id', e.target.value)} placeholder={idPh} /></label>
            <label className="adsx-fld">Access token
                <input type="password" value={form.data.token} onChange={(e) => form.setData('token', e.target.value)}
                    placeholder={d.has_token ? 'Saved (encrypted) — leave blank to keep it' : 'Paste access token'} /></label>
            <label className="adsx-fld">Test Event Code
                <input value={form.data.test_event_code} onChange={(e) => form.setData('test_event_code', e.target.value)}
                    placeholder={provider === 'ga4' ? 'Not needed for GA4 — test uses the debug endpoint' : 'TEST12345'} /></label>
            <div className="adsx-actions">
                <button className="btn pri" disabled={form.processing}>Save</button>
                <button type="button" className="btn"
                    onClick={() => router.post(`/settings/pixel/${provider}/test`, {}, { preserveScroll: true })}>Send Test Event</button>
            </div>
            <div className="adsx-health">
                <span style={{ fontSize: 12.5, fontWeight: 700, color: '#411550' }}>Delivery Health</span>
                <span className="adsx-pill green">{h.sent || 0} sent</span>
                <span className="adsx-pill amber">{h.pending || 0} pending</span>
                <span className="adsx-pill" style={(h.failed || 0) > 0 ? { background: '#FDECEC', color: '#B42318' } : {}}>{h.failed || 0} failed</span>
            </div>
            {d.last && (
                <div className="adsx-sub" style={{ margin: '8px 0 0' }}>
                    Last: {d.last.event} — {d.last.status} · {d.last.at}{d.last.response ? ` · ${d.last.response}` : ''}
                </div>
            )}
            {provider === 'meta' && <MetaPixelHelp defaultOpen={!d.id} />}
        </form>
    );
}

export default function PixelSettings({ pixel }) {
    if (!pixel) return null;
    return (
        <>
            {PROVIDERS.map(([p, title, idLabel, idPh, help]) => (
                <ProviderCard key={p} provider={p} title={title} idLabel={idLabel} idPh={idPh} help={help} data={pixel[p]} />
            ))}
        </>
    );
}
