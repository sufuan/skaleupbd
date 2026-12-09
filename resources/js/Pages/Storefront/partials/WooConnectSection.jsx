// Goes in: resources/js/Pages/Storefront/partials/WooConnectSection.jsx (new file).
// Extends Connect.jsx. Import and render it inside the platform chooser on the Connect page.
// In Connect.jsx, add:
//   import WooConnectSection from './partials/WooConnectSection';
//   ...render <WooConnectSection t={t} /> in the WooCommerce branch of the platform selector.
//
// UX flow:
//   Not configured → show 3-field form (URL, consumer key, consumer secret) + link to WC docs
//   Pending → spinner + "Testing connection..." poll
//   Failed  → error message, plain fix text, try again button
//   Active  → health card (last event, last success, pending events count)
//   Paused  → paused banner + top-up button
//   Disabled → reconnect prompt
//
// No "Done / To do" checklist. Only what needs action is shown.

import { useCallback, useEffect, useRef, useState } from 'react';

const BASE = '/storefront/integrations/woo';

function xsrf() {
    const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
}

async function call(method, path, body) {
    const res = await fetch(BASE + path, {
        method,
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': xsrf(),
        },
        body: body ? JSON.stringify(body) : undefined,
    });
    let json = {};
    try { json = await res.json(); } catch (e) { json = {}; }
    return { ok: res.ok, status: res.status, json };
}

function when(iso) {
    return iso ? new Date(iso).toLocaleString() : null;
}

export default function WooConnectSection({ t, onHistoryImported }) {
    const [data, setData] = useState(null);
    const [form, setForm] = useState({ site_url: '', consumer_key: '', consumer_secret: '' });
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState(null);
    const [events, setEvents] = useState(null);
    const [hasPoints, setHasPoints] = useState(null);
    const [historyOpen, setHistoryOpen] = useState(false);
    const historyPrompted = useRef(false);
    const poll = useRef(null);

    const load = useCallback(async () => {
        const r = await call('GET', '');
        if (r.ok) setData(r.json);
        return r;
    }, []);

    const loadEvents = useCallback(async () => {
        const r = await call('GET', '/events');
        if (r.ok) {
            setEvents(r.json.events ?? []);
            setHasPoints(r.json.has_points ?? null);
        }
    }, []);

    useEffect(() => {
        load();
        // The event list loads on its own (Round 2 finding 25): a
        // seller checking a stalled import must see whether the event
        // arrived without having to discover a Load button first.
        loadEvents();
        return () => clearInterval(poll.current);
    }, [load, loadEvents]);

    // Connect wizard (2026-12-09): a fresh connection has never been
    // asked how many days of old orders to bring in (history_status is
    // null) — ask once, the moment the connected state first shows.
    useEffect(() => {
        if (data?.configured && (data.history_status === null || data.history_status === undefined) && !historyPrompted.current) {
            historyPrompted.current = true;
            setHistoryOpen(true);
        }
    }, [data]);

    // While the old-order import is queued or running, keep refreshing
    // the state until it lands on done / failed / skipped.
    useEffect(() => {
        if (data?.history_status !== 'queued' && data?.history_status !== 'running') return undefined;
        const iv = setInterval(() => { load(); }, 8000);
        return () => clearInterval(iv);
    }, [data?.history_status, load]);

    // When the import lands, tell the page once: page-level props fed
    // by the same orders (the "Latest orders from your website" table)
    // can then refresh themselves instead of showing the pre-import
    // snapshot until a manual reload.
    const historyDoneNotified = useRef(false);
    useEffect(() => {
        if (data?.history_status === 'queued' || data?.history_status === 'running') {
            historyDoneNotified.current = false;
        }
        if (data?.history_status === 'done' && !historyDoneNotified.current) {
            historyDoneNotified.current = true;
            if (onHistoryImported) onHistoryImported();
        }
    }, [data?.history_status, onHistoryImported]);

    const run = async (fn) => {
        setBusy(true);
        setMessage(null);
        const r = await fn();
        setBusy(false);
        if (!r.ok) {
            setMessage(r.json.message ? t(r.json.message) : t('Something went wrong. Please try again.'));
            return null;
        }
        if (r.json.connection) setData(r.json.connection);
        return r;
    };

    const connect = async () => {
        if (!form.site_url || !form.consumer_key || !form.consumer_secret) return;
        const r = await run(() => call('POST', '', form));
        if (!r) return;
        // Poll while pending
        clearInterval(poll.current);
        poll.current = setInterval(async () => {
            const p = await load();
            if (p.ok && (p.json.connection?.status ?? p.json.status) !== 'pending') {
                clearInterval(poll.current);
            }
        }, 3000);
    };

    // One-click connect (2026-12-07): the seller types only the store
    // address; WooCommerce's own approval screen sends us the keys.
    const autoConnect = async () => {
        if (!form.site_url) return;
        const r = await run(() => call('POST', '/auth-start', { site_url: form.site_url }));
        if (r && r.json.redirect) {
            window.location.href = r.json.redirect;
        }
    };

    const disconnect = async () => {
        if (!window.confirm(t('Remove the WooCommerce connection? We will delete the webhooks on your store.'))) return;
        await run(() => call('DELETE', ''));
    };

    // The wizard's answer: 1 / 7 / 30 days of old orders, or 0 for
    // "only new orders". The import job starts immediately server-side.
    const chooseHistory = async (days) => {
        const r = await run(() => call('POST', '/import-history', { days }));
        if (r) setHistoryOpen(false);
    };

    const historyPeriodLabel = (days) => ({
        1: t('Last 24 hours'),
        7: t('Last 7 days'),
        30: t('Last 30 days'),
    })[days] || '';

    const topicLabel = (topic) => ({
        'order.created': t('Order created'),
        'order.updated': t('Order updated'),
        'product.created': t('Product created'),
        'product.updated': t('Product updated'),
    })[topic] || topic;

    const statusLabel = (status) => ({
        'processed': t('Imported'),
        'received':  t('Waiting'),
        'failed':    t('Failed'),
        'skipped':   t('Skipped'),
    })[status] || status;

    if (!data) return null;

    const cfg   = data.configured;
    const status = data.status;

    return (
        <div className="card" style={{ marginTop: 16 }}>
            <h3 style={{ margin: 0 }}>{t('WooCommerce')}</h3>
            <p style={{ marginTop: 6 }}>
                {t('Connect your WooCommerce store. We receive your orders automatically and keep stock in step.')}
            </p>

            {/* Paused banner */}
            {status === 'paused' && (
                <div style={{ border: '1px solid #411550', borderRadius: 8, padding: 14, margin: '12px 0' }}>
                    <div style={{ fontWeight: 700, fontSize: 18 }}>{t('Paused: your points have run out')}</div>
                    <p style={{ margin: '6px 0 10px' }}>
                        {t('Orders from your store are not being imported. They will be recovered automatically when you top up.')}
                    </p>
                    <a className="btn pri" href={data.top_up_url}>{t('Top up points')}</a>
                </div>
            )}

            {/* Failed banner */}
            {status === 'failed' && data.last_error && (
                <div style={{ border: '1px solid #411550', borderRadius: 8, padding: 14, margin: '12px 0' }}>
                    <div style={{ fontWeight: 700 }}>{t('Connection failed')}</div>
                    <p style={{ margin: '6px 0 10px' }}>{t(data.last_error)}</p>
                </div>
            )}

            {/* Pending: testing */}
            {status === 'pending' && (
                <div style={{ padding: '14px 0', fontStyle: 'italic' }}>
                    {t('Testing connection to your store. This can take up to one minute.')}
                </div>
            )}

            {/* Connected health card */}
            {cfg && status === 'active' && (
                <div style={{ marginTop: 12 }}>
                    <div style={{ display: 'flex', gap: 32, flexWrap: 'wrap' }}>
                        <div>
                            <div className="lbl">{t('Store')}</div>
                            <div style={{ fontWeight: 700 }}>{data.site_url}</div>
                        </div>
                        <div>
                            <div className="lbl">{t('Last order received')}</div>
                            <div style={{ fontWeight: 700, fontSize: 20 }}>{when(data.last_order_at) || when(data.last_event_at) || t('None yet')}</div>
                        </div>
                        <div>
                            <div className="lbl">{t('Last success')}</div>
                            <div>{when(data.last_success_at) || t('None yet')}</div>
                        </div>
                        {data.pending_in > 0 && (
                            <div>
                                <div className="lbl">{t('Orders waiting to import')}</div>
                                <div style={{ fontWeight: 700, fontSize: 20 }}>{data.pending_in}</div>
                            </div>
                        )}
                    </div>
                </div>
            )}

            {/* Connect form: not configured OR failed (allow re-submit) */}
            {(!cfg || status === 'failed' || status === 'disabled') && (
                <div style={{ marginTop: 16 }}>
                    <div style={{ marginBottom: 10 }}>
                        <label className="lbl" htmlFor="woo-url">{t('Your WooCommerce store address')}</label>
                        <input
                            id="woo-url"
                            className="fld"
                            type="url"
                            placeholder="https://yourstore.com"
                            value={form.site_url}
                            onChange={(e) => setForm((f) => ({ ...f, site_url: e.target.value }))}
                        />
                    </div>
                    <button
                        className="btn pri"
                        disabled={busy || !form.site_url}
                        onClick={autoConnect}
                    >
                        {t('Connect automatically')}
                    </button>
                    <p style={{ fontSize: 13, color: 'var(--muted)', margin: '8px 0 4px' }}>
                        {t('We will take you to your own website. Log in there and press Approve - your store connects itself. No keys to copy.')}
                    </p>
                    <details style={{ marginTop: 12 }}>
                        <summary style={{ cursor: 'pointer', fontSize: 14, fontWeight: 600 }}>{t('Or enter keys by hand')}</summary>
                        <div style={{ marginTop: 12 }}>
                    <div style={{ marginBottom: 10 }}>
                        <label className="lbl" htmlFor="woo-ck">{t('Consumer key')}</label>
                        <input
                            id="woo-ck"
                            className="fld"
                            type="text"
                            placeholder="ck_..."
                            value={form.consumer_key}
                            onChange={(e) => setForm((f) => ({ ...f, consumer_key: e.target.value }))}
                            autoComplete="off"
                        />
                    </div>
                    <div style={{ marginBottom: 10 }}>
                        <label className="lbl" htmlFor="woo-cs">{t('Consumer secret')}</label>
                        <input
                            id="woo-cs"
                            className="fld"
                            type="password"
                            placeholder="cs_..."
                            value={form.consumer_secret}
                            onChange={(e) => setForm((f) => ({ ...f, consumer_secret: e.target.value }))}
                            autoComplete="new-password"
                        />
                    </div>
                    <p style={{ fontSize: 13, margin: '0 0 12px' }}>
                        {t('Create a key in WooCommerce: Settings > Advanced > REST API. Set Read/Write access.')}
                    </p>
                    <button
                        className="btn pri"
                        disabled={busy || !form.site_url || !form.consumer_key || !form.consumer_secret}
                        onClick={connect}
                    >
                        {t('Connect store')}
                    </button>
                        </div>
                    </details>
                </div>
            )}

            {message && <p style={{ marginTop: 10 }}>{message}</p>}

            {/* Disconnect button (only when active or degraded) */}
            {cfg && (status === 'active' || status === 'degraded') && (
                <div style={{ marginTop: 16 }}>
                    <button className="btn" disabled={busy} onClick={disconnect}>
                        {t('Remove connection')}
                    </button>
                </div>
            )}

            {/* Old-order history import: progress + result + re-run */}
            {cfg && status !== 'disabled' && data.history_status !== null && data.history_status !== undefined && (
                <div style={{ marginTop: 16 }}>
                    {(data.history_status === 'queued' || data.history_status === 'running') && (
                        <p style={{ margin: 0, fontStyle: 'italic' }}>
                            {t('Bringing in your old orders... this takes about 2-3 minutes.')}
                        </p>
                    )}
                    {data.history_status === 'done' && (
                        <p style={{ margin: '0 0 8px' }}>
                            {t('Old orders brought in')}: <strong>{data.history_count}</strong>
                            {data.history_days ? ` (${historyPeriodLabel(data.history_days)})` : ''}
                        </p>
                    )}
                    {data.history_status === 'failed' && (
                        <p style={{ margin: '0 0 8px' }}>{t('The old-order import did not finish.')}</p>
                    )}
                    {(data.history_status === 'done' || data.history_status === 'failed' || data.history_status === 'skipped') && (
                        <button className="btn" disabled={busy} onClick={() => setHistoryOpen(true)}>
                            {t('Import old orders')}
                        </button>
                    )}
                </div>
            )}

            {/* Event inbox */}
            {cfg && (
                <div style={{ marginTop: 16 }}>
                    <div style={{ display: 'flex', alignItems: 'center', gap: 12 }}>
                        <div style={{ fontWeight: 600 }}>{t('Recent events from your store')}</div>
                        <button className="btn" style={{ padding: '2px 10px', fontSize: 13 }} onClick={() => { loadEvents(); }}>
                            {t('Refresh')}
                        </button>
                    </div>

                    {events === null && (
                        <button className="btn" style={{ marginTop: 8 }} onClick={loadEvents}>
                            {t('Load events')}
                        </button>
                    )}

                    {events !== null && events.length === 0 && (
                        <p style={{ marginTop: 8, fontStyle: 'italic' }}>{t('No events yet.')}</p>
                    )}

                    {events !== null && events.length > 0 && (
                        <div className="tbl-wrap" style={{ marginTop: 10 }}>
                            <table className="tbl">
                                <thead>
                                    <tr>
                                        <th>{t('Time')}</th>
                                        <th>{t('Event')}</th>
                                        <th>{t('Status')}</th>
                                        <th>{t('Note')}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {events.map((e) => (
                                        <tr key={e.id}>
                                            <td>{when(e.at)}</td>
                                            <td>{topicLabel(e.topic)}</td>
                                            <td>{statusLabel(e.status)}</td>
                                            <td style={{ fontSize: 13 }}>
                                                {e.error && e.error !== 'paused_no_points' ? t(e.error) : ''}
                                                {e.error === 'paused_no_points' && hasPoints ? t('Waiting to be processed') : ''}
                                                {e.error === 'paused_no_points' && !hasPoints ? t('Waiting for points top-up') : ''}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </div>
            )}

            {/* Connect wizard: how many days of old orders? */}
            {historyOpen && (
                <div style={{ position: 'fixed', inset: 0, background: 'rgba(0,0,0,0.45)', display: 'flex', alignItems: 'center', justifyContent: 'center', zIndex: 1000, padding: 16 }}>
                    <div className="card" style={{ maxWidth: 520, width: '100%', margin: 0 }}>
                        <h3 style={{ margin: 0 }}>{t('Your store is connected')}</h3>
                        <p style={{ marginTop: 8 }}>
                            {t('How many days of old orders should we bring into your dashboard? They arrive as records with their real dates and totals, so your accounts match your store. Old orders do not use points and do not change your stock.')}
                        </p>
                        <div style={{ display: 'grid', gap: 10, marginTop: 14 }}>
                            <button className="btn pri" disabled={busy} onClick={() => chooseHistory(1)}>
                                {t('Last 24 hours')}
                            </button>
                            <button className="btn pri" disabled={busy} onClick={() => chooseHistory(7)}>
                                {t('Last 7 days')}
                            </button>
                            <button className="btn pri" disabled={busy} onClick={() => chooseHistory(30)}>
                                {t('Last 30 days')}
                            </button>
                            <button className="btn" disabled={busy} onClick={() => chooseHistory(0)}>
                                {t('Only new orders')}
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
