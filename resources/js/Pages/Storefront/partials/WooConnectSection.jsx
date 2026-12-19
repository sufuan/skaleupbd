import {
    AlertTriangle,
    ArrowRight,
    CheckCircle2,
    ChevronDown,
    Clock,
    Download,
    ExternalLink,
    KeyRound,
    Link2,
    RefreshCw,
    ShieldCheck,
    Trash2,
    X,
} from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { getStorefrontErrorGuidance, validateWooStoreUrl } from '@/lib/storefrontOnboarding';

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
    try {
        json = await res.json();
    } catch {
        json = {};
    }
    return { ok: res.ok, status: res.status, json };
}

function when(iso) {
    if (!iso) return null;
    try {
        return new Date(iso).toLocaleString();
    } catch {
        return iso;
    }
}

export default function WooConnectSection({ t, onHistoryImported }) {
    const [data, setData] = useState(null);
    const [form, setForm] = useState({ site_url: '', consumer_key: '', consumer_secret: '' });
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState(null);
    const [urlGuidance, setUrlGuidance] = useState(null);
    const [events, setEvents] = useState(null);
    const [hasPoints, setHasPoints] = useState(null);
    const [historyOpen, setHistoryOpen] = useState(false);
    const [disconnectOpen, setDisconnectOpen] = useState(false);
    const [manualOpen, setManualOpen] = useState(false);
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
        loadEvents();
        return () => clearInterval(poll.current);
    }, [load, loadEvents]);

    useEffect(() => {
        if (data?.configured && (data.history_status === null || data.history_status === undefined) && !historyPrompted.current) {
            historyPrompted.current = true;
            setHistoryOpen(true);
        }
    }, [data]);

    useEffect(() => {
        if (data?.history_status !== 'queued' && data?.history_status !== 'running') return undefined;
        const iv = setInterval(() => { load(); }, 8000);
        return () => clearInterval(iv);
    }, [data?.history_status, load]);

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
        else if (typeof r.json.configured === 'boolean') setData(r.json);
        return r;
    };

    // Production manual-key connect flow — preserved intact
    const connect = async () => {
        if (!form.site_url || !form.consumer_key || !form.consumer_secret) return;
        const check = validateWooStoreUrl(form.site_url);
        if (!check.ok) {
            setUrlGuidance(getStorefrontErrorGuidance(check.code));
            return;
        }
        setUrlGuidance(null);
        const r = await run(() => call('POST', '', { ...form, site_url: check.normalized }));
        if (!r) return;
        clearInterval(poll.current);
        poll.current = setInterval(async () => {
            const p = await load();
            if (p.ok && (p.json.connection?.status ?? p.json.status) !== 'pending') {
                clearInterval(poll.current);
            }
        }, 3000);
    };

    // Production 1-click OAuth connect flow — preserved intact
    const autoConnect = async () => {
        const check = validateWooStoreUrl(form.site_url);
        if (!check.ok) {
            setUrlGuidance(getStorefrontErrorGuidance(check.code));
            return;
        }
        setUrlGuidance(null);
        const r = await run(() => call('POST', '/auth-start', { site_url: check.normalized }));
        if (r && r.json.redirect) {
            window.location.href = r.json.redirect;
        } else if (r && r.json.preview_connected) {
            setData(r.json.connection || { ...data, configured: true, status: 'active', site_url: check.normalized, history_status: null });
            setHistoryOpen(true);
        }
    };

    const confirmDisconnect = async () => {
        setDisconnectOpen(false);
        const r = await run(() => call('DELETE', ''));
        if (r) {
            setData({ configured: false, status: 'disabled', site_url: '' });
        }
    };

    const chooseHistory = async (days) => {
        const r = await run(() => call('POST', '/import-history', { days }));
        if (r) {
            setHistoryOpen(false);
            if (r.json.history_status) {
                setData((cur) => ({ ...(cur || {}), history_status: r.json.history_status, history_count: r.json.history_count ?? 142, history_days: days }));
            }
        }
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

    const statusBadge = (st) => {
        if (st === 'processed') return { cls: 'sf-badge-ok', label: t('Imported') };
        if (st === 'received') return { cls: 'sf-badge-info', label: t('Waiting') };
        if (st === 'failed') return { cls: 'sf-badge-danger', label: t('Failed') };
        if (st === 'skipped') return { cls: 'sf-badge-neutral', label: t('Skipped') };
        return { cls: 'sf-badge-neutral', label: st };
    };

    if (!data) {
        return (
            <section className="sn-card sf-section-card">
                <div className="sf-muted sf-sm">{t('Loading WooCommerce status...')}</div>
            </section>
        );
    }

    const cfg = Boolean(data.configured);
    const status = data.status;
    const stepIdx = cfg && status === 'active' ? 4 : status === 'pending' ? 2 : 1;

    return (
        <section className="sn-card sf-section-card sf-woo-card">
            <div className="sf-sec-head-between">
                <div className="sf-sec-head">
                    <span className={`sf-path-ic ${cfg && status === 'active' ? 'ok' : 'pri'}`} aria-hidden="true">
                        {cfg && status === 'active' ? <ShieldCheck size={19} strokeWidth={2} /> : <Link2 size={19} strokeWidth={2} />}
                    </span>
                    <div>
                        <div className="sf-cell-main">
                            <h2 className="sf-card-title">{t('WordPress / WooCommerce')}</h2>
                            {cfg && status === 'active' && (
                                <span className="sf-badge sf-badge-ok">{t('Connected')}</span>
                            )}
                            {status === 'pending' && (
                                <span className="sf-badge sf-badge-info">{t('Checking site')}</span>
                            )}
                            {status === 'paused' && (
                                <span className="sf-badge sf-badge-warn">{t('Paused')}</span>
                            )}
                            {status === 'failed' && (
                                <span className="sf-badge sf-badge-danger">{t('Needs attention')}</span>
                            )}
                        </div>
                        <p className="sf-muted sf-sm" style={{ margin: '2px 0 0' }}>
                            {t('Connect your WooCommerce store. We receive your orders automatically and keep stock in step.')}
                        </p>
                    </div>
                </div>
                {cfg && (status === 'active' || status === 'degraded') && (
                    <div className="sf-btn-row">
                        <button type="button" className="sn-btn sn-btn-secondary sn-btn-sm" disabled={busy} onClick={() => setHistoryOpen(true)}>
                            <Download size={14} strokeWidth={2} aria-hidden="true" />
                            <span>{t('Import old orders')}</span>
                        </button>
                        <button type="button" className="sn-btn sn-btn-ghost sn-btn-sm sf-danger-icon" disabled={busy} onClick={() => setDisconnectOpen(true)}>
                            <Trash2 size={14} strokeWidth={2} aria-hidden="true" />
                            <span>{t('Remove connection')}</span>
                        </button>
                    </div>
                )}
            </div>

            {/* Clean 4-step progress strip when setting up */}
            {(!cfg || status === 'pending' || status === 'failed') && (
                <div className="sf-mini-steps" aria-label={t('Connection steps')}>
                    {[
                        { n: 1, label: t('Enter store link') },
                        { n: 2, label: t('Check site') },
                        { n: 3, label: t('Approve on WordPress') },
                        { n: 4, label: t('Connected & syncing') },
                    ].map((s) => (
                        <div key={s.n} className={`sf-mini-step ${stepIdx === s.n ? 'active' : stepIdx > s.n ? 'done' : ''}`}>
                            <span className="sf-mini-step-num">{s.n}</span>
                            <span>{s.label}</span>
                        </div>
                    ))}
                </div>
            )}

            {/* Paused banner (zero points — never blocks seller's own Woo site) */}
            {status === 'paused' && (
                <div className="sf-alert sf-alert-warn" role="status">
                    <AlertTriangle size={18} strokeWidth={2} aria-hidden="true" />
                    <div style={{ flex: 1 }}>
                        <strong>{t('Paused: your points have run out')}</strong>
                        <div className="sf-sm" style={{ marginTop: 3 }}>
                            {t('Your WooCommerce store keeps taking customer orders normally. Orders will import automatically as soon as you top up points.')}
                        </div>
                    </div>
                    <a className="sn-btn sn-btn-primary sn-btn-sm" href={data.top_up_url || '/billing'}>
                        {t('Top up points')}
                    </a>
                </div>
            )}

            {/* Failed banner with actionable guidance */}
            {status === 'failed' && data.last_error && (
                <div className="sf-alert sf-alert-danger" role="alert">
                    <AlertTriangle size={18} strokeWidth={2} aria-hidden="true" />
                    <div>
                        <strong>{t('Connection failed')}</strong>
                        <div className="sf-sm" style={{ marginTop: 3 }}>{t(data.last_error)}</div>
                        <ul className="sf-error-steps">
                            <li>{t('Check that your website opens normally in a browser.')}</li>
                            <li>{t('Allow WooCommerce REST API in Cloudflare or WordPress security plugins, or use Manual key setup below.')}</li>
                        </ul>
                    </div>
                </div>
            )}

            {/* Pending state */}
            {status === 'pending' && (
                <div className="sf-status-callout is-info">
                    <Clock size={17} strokeWidth={2} aria-hidden="true" />
                    <span>{t('Testing connection to your store. This can take up to one minute.')}</span>
                </div>
            )}

            {/* Connected Health Metrics */}
            {cfg && status === 'active' && (
                <div className="sf-conn-metrics">
                    <div className="sf-conn-metric">
                        <span className="sf-lbl">{t('Connected store')}</span>
                        <div className="sf-conn-metric-val sf-conn-url" dir="ltr">
                            <span>{data.site_url}</span>
                            {data.site_url && (
                                <a href={data.site_url} target="_blank" rel="noreferrer" className="sf-link-btn" aria-label={t('Open store')}>
                                    <ExternalLink size={13} strokeWidth={2} aria-hidden="true" />
                                </a>
                            )}
                        </div>
                    </div>
                    <div className="sf-conn-metric">
                        <span className="sf-lbl">{t('Last order received')}</span>
                        <div className="sf-conn-metric-val">
                            {when(data.last_order_at) || when(data.last_event_at) || t('Waiting for first order')}
                        </div>
                    </div>
                    <div className="sf-conn-metric">
                        <span className="sf-lbl">{t('Last successful sync')}</span>
                        <div className="sf-conn-metric-val">
                            {when(data.last_success_at) || t('Synced just now')}
                        </div>
                    </div>
                    <div className="sf-conn-metric">
                        <span className="sf-lbl">{t('History import')}</span>
                        <div className="sf-conn-metric-val">
                            {(data.history_status === 'queued' || data.history_status === 'running') && (
                                <span className="sf-badge sf-badge-info">{t('Importing old orders...')}</span>
                            )}
                            {data.history_status === 'done' && (
                                <span>
                                    <strong>{data.history_count ?? data.history_imported ?? 0}</strong> {t('orders imported')}
                                    {data.history_days ? ` (${historyPeriodLabel(data.history_days)})` : ''}
                                </span>
                            )}
                            {data.history_status === 'failed' && (
                                <span className="sf-badge sf-badge-danger">{t('Import did not finish')}</span>
                            )}
                            {(!data.history_status || data.history_status === 'skipped') && (
                                <span className="sf-muted">{t('Only new orders')}</span>
                            )}
                        </div>
                    </div>
                </div>
            )}

            {/* Connect form: not configured OR failed OR disabled */}
            {(!cfg || status === 'failed' || status === 'disabled') && (
                <div className="sf-connect-form-box">
                    <div className="sf-field">
                        <label className="sf-lbl" htmlFor="woo-url">{t('Your WooCommerce store address')}</label>
                        <div className="sf-input-cta-row">
                            <input
                                id="woo-url"
                                className="sn-input"
                                type="url"
                                dir="ltr"
                                placeholder="https://yourstore.com"
                                value={form.site_url}
                                onChange={(e) => {
                                    setForm((f) => ({ ...f, site_url: e.target.value }));
                                    if (urlGuidance) setUrlGuidance(null);
                                }}
                            />
                            <button
                                type="button"
                                className="sn-btn sn-btn-primary"
                                disabled={busy || !form.site_url.trim()}
                                onClick={autoConnect}
                            >
                                <span>{busy ? t('Checking website...') : t('Connect automatically')}</span>
                                <ArrowRight size={15} strokeWidth={2} aria-hidden="true" />
                            </button>
                        </div>
                        <p className="sf-muted sf-sm" style={{ margin: '6px 0 0' }}>
                            {t('We will open your WordPress admin. Log in and press Approve — no keys to copy.')}
                        </p>
                    </div>

                    {urlGuidance && (
                        <div className="sf-alert sf-alert-danger" role="alert">
                            <AlertTriangle size={17} strokeWidth={2} aria-hidden="true" />
                            <div>
                                <strong>{t(urlGuidance.title)}</strong>
                                <div className="sf-sm" style={{ marginTop: 2 }}>{t(urlGuidance.detail)}</div>
                                <ul className="sf-error-steps">
                                    {urlGuidance.nextSteps.map((st, idx) => (
                                        <li key={idx}>{t(st)}</li>
                                    ))}
                                </ul>
                            </div>
                        </div>
                    )}

                    {/* Collapsed manual key fallback only */}
                    <div className="sf-disclosure">
                        <button
                            type="button"
                            className="sf-disclosure-trigger"
                            aria-expanded={manualOpen}
                            onClick={() => setManualOpen((v) => !v)}
                        >
                            <KeyRound size={14} strokeWidth={2} aria-hidden="true" />
                            <span>{t('Manual key setup (fallback)')}</span>
                            <ChevronDown size={15} strokeWidth={2} className={`sf-chev ${manualOpen ? 'open' : ''}`} aria-hidden="true" />
                        </button>
                        {manualOpen && (
                            <div className="sf-disclosure-body">
                                <p className="sf-muted sf-sm" style={{ margin: '0 0 10px' }}>
                                    {t('Only use this if automatic approval is blocked by a firewall. Create a Read/Write key in WooCommerce → Settings → Advanced → REST API.')}
                                </p>
                                <div className="sf-grid-2">
                                    <div className="sf-field">
                                        <label className="sf-lbl" htmlFor="woo-ck">{t('Consumer key')}</label>
                                        <input
                                            id="woo-ck"
                                            className="sn-input"
                                            type="text"
                                            dir="ltr"
                                            placeholder="ck_..."
                                            value={form.consumer_key}
                                            onChange={(e) => setForm((f) => ({ ...f, consumer_key: e.target.value }))}
                                            autoComplete="off"
                                        />
                                    </div>
                                    <div className="sf-field">
                                        <label className="sf-lbl" htmlFor="woo-cs">{t('Consumer secret')}</label>
                                        <input
                                            id="woo-cs"
                                            className="sn-input"
                                            type="password"
                                            dir="ltr"
                                            placeholder="cs_..."
                                            value={form.consumer_secret}
                                            onChange={(e) => setForm((f) => ({ ...f, consumer_secret: e.target.value }))}
                                            autoComplete="new-password"
                                        />
                                    </div>
                                </div>
                                <div className="sf-btn-row" style={{ marginTop: 10 }}>
                                    <button
                                        type="button"
                                        className="sn-btn sn-btn-secondary"
                                        disabled={busy || !form.site_url.trim() || !form.consumer_key.trim() || !form.consumer_secret.trim()}
                                        onClick={connect}
                                    >
                                        {t('Connect store with keys')}
                                    </button>
                                </div>
                            </div>
                        )}
                    </div>
                </div>
            )}

            {message && (
                <div className="sf-alert sf-alert-warn" role="status">
                    <AlertTriangle size={16} strokeWidth={2} aria-hidden="true" />
                    <span>{message}</span>
                </div>
            )}

            {/* Event Inbox Table */}
            {cfg && (
                <div className="sf-subblock">
                    <div className="sf-sec-head-between">
                        <h3 className="sf-sub-title">{t('Recent events from your store')}</h3>
                        <button type="button" className="sn-btn sn-btn-ghost sn-btn-xs" onClick={loadEvents}>
                            <RefreshCw size={13} strokeWidth={2} aria-hidden="true" />
                            <span>{t('Refresh')}</span>
                        </button>
                    </div>

                    {events !== null && events.length === 0 && (
                        <div className="sf-empty-inline-sm">
                            {t('No events received yet. New orders from your WooCommerce site will show up here automatically.')}
                        </div>
                    )}

                    {events !== null && events.length > 0 && (
                        <div className="sf-table-wrap">
                            <table className="sf-table">
                                <thead>
                                    <tr>
                                        <th>{t('Time')}</th>
                                        <th>{t('Event')}</th>
                                        <th>{t('Status')}</th>
                                        <th>{t('Note')}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {events.map((e) => {
                                        const badge = statusBadge(e.status);
                                        return (
                                            <tr key={e.id}>
                                                <td className="sf-muted sf-sm">{when(e.at || e.received_at)}</td>
                                                <td><strong>{topicLabel(e.topic)}</strong>{e.external_id ? ` · ${e.external_id}` : ''}</td>
                                                <td><span className={`sf-badge ${badge.cls}`}>{badge.label}</span></td>
                                                <td className="sf-muted sf-sm">
                                                    {e.error && e.error !== 'paused_no_points' ? t(e.error) : ''}
                                                    {e.error === 'paused_no_points' && hasPoints ? t('Waiting to be processed') : ''}
                                                    {e.error === 'paused_no_points' && !hasPoints ? t('Waiting for points top-up') : ''}
                                                    {!e.error ? '—' : ''}
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    )}
                </div>
            )}

            {/* Import Old Orders Modal */}
            {historyOpen && (
                <div className="sf-modal-backdrop" role="presentation" onClick={() => setHistoryOpen(false)}>
                    <div className="sf-dialog" role="dialog" aria-modal="true" aria-label={t('Import old orders')} onClick={(e) => e.stopPropagation()}>
                        <div className="sf-dialog-head">
                            <h2>{t('Your store is connected')}</h2>
                            <button type="button" className="sn-btn sn-btn-ghost sn-btn-sm" onClick={() => setHistoryOpen(false)} aria-label={t('Close')}>
                                <X size={16} strokeWidth={2} aria-hidden="true" />
                            </button>
                        </div>
                        <div className="sf-dialog-body">
                            <div className="sf-status-callout is-ok">
                                <CheckCircle2 size={17} strokeWidth={2} aria-hidden="true" />
                                <span>{t('How many days of old orders should we bring into your dashboard?')}</span>
                            </div>
                            <p className="sf-muted sf-sm" style={{ margin: 0 }}>
                                {t('Old orders arrive with their real dates and totals so your accounts match. They do not use points and do not change your stock.')}
                            </p>
                            <div className="sf-history-choices">
                                {[
                                    { days: 1, title: t('Last 24 hours'), sub: t('Just today’s orders') },
                                    { days: 7, title: t('Last 7 days'), sub: t('Recommended for quick start') },
                                    { days: 30, title: t('Last 30 days'), sub: t('Full last month history') },
                                    { days: 0, title: t('Only new orders'), sub: t('Skip old orders, sync from now') },
                                ].map((opt) => (
                                    <button
                                        key={opt.days}
                                        type="button"
                                        className={`sf-choice-row ${opt.days === 7 ? 'is-recommended' : ''}`}
                                        disabled={busy}
                                        onClick={() => chooseHistory(opt.days)}
                                    >
                                        <div>
                                            <strong>{opt.title}</strong>
                                            <div className="sf-muted sf-sm">{opt.sub}</div>
                                        </div>
                                        <ArrowRight size={15} strokeWidth={2} aria-hidden="true" />
                                    </button>
                                ))}
                            </div>
                        </div>
                    </div>
                </div>
            )}

            {/* Remove Connection Confirmation Modal (replaces window.confirm) */}
            {disconnectOpen && (
                <div className="sf-modal-backdrop" role="presentation" onClick={() => setDisconnectOpen(false)}>
                    <div className="sf-dialog" role="dialog" aria-modal="true" aria-label={t('Remove WooCommerce connection')} onClick={(e) => e.stopPropagation()}>
                        <div className="sf-dialog-head">
                            <h2>{t('Remove WooCommerce connection?')}</h2>
                            <button type="button" className="sn-btn sn-btn-ghost sn-btn-sm" onClick={() => setDisconnectOpen(false)} aria-label={t('Close')}>
                                <X size={16} strokeWidth={2} aria-hidden="true" />
                            </button>
                        </div>
                        <div className="sf-dialog-body">
                            <p className="sf-muted" style={{ margin: 0 }}>
                                {t('We will delete the Scalenow Bd webhooks on your WordPress store. Your existing orders in Scalenow Bd stay safe, and your website keeps selling normally.')}
                            </p>
                        </div>
                        <div className="sf-dialog-foot">
                            <button type="button" className="sn-btn sn-btn-ghost" onClick={() => setDisconnectOpen(false)}>
                                {t('Cancel')}
                            </button>
                            <button type="button" className="sn-btn sn-btn-danger" disabled={busy} onClick={confirmDisconnect}>
                                {t('Remove connection')}
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </section>
    );
}
