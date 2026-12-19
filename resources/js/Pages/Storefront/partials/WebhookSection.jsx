import { AlertTriangle, Check, ChevronDown, Copy, KeyRound, Power, Send, Webhook, X } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';

const BASE = '/storefront/integrations/webhook';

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

export default function WebhookSection({ t }) {
    const [data, setData] = useState(null);
    const [url, setUrl] = useState('');
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState(null);
    const [secret, setSecret] = useState(null);
    const [copied, setCopied] = useState(false);
    const [devOpen, setDevOpen] = useState(false);
    const [rotateOpen, setRotateOpen] = useState(false);
    const poll = useRef(null);

    const load = useCallback(async () => {
        const r = await call('GET', '');
        if (r.ok) {
            setData(r.json);
            setUrl((cur) => cur || r.json.url || '');
        }
        return r;
    }, []);

    useEffect(() => {
        load();
        return () => clearInterval(poll.current);
    }, [load]);

    const topicName = (topic) =>
        ({
            'order.confirmed': t('Order confirmed'),
            'order.shipped': t('Order shipped'),
            'order.delivered': t('Order delivered'),
            'order.returned': t('Order returned'),
            'order.cancelled': t('Order cancelled'),
            'stock.updated': t('Stock changed'),
            'webhook.test': t('Test update'),
        })[topic] || topic;

    const resultBadge = (d) => {
        if (d.outcome === 'delivered') return { cls: 'sf-badge-ok', text: t('Delivered') };
        const code = d.http_status ? ` (${d.http_status})` : '';
        if (d.next_retry_at) return { cls: 'sf-badge-warn', text: `${t('Retrying')}${code}` };
        return { cls: 'sf-badge-danger', text: `${d.outcome === 'blocked' ? t('Blocked') : t('Failed')}${code}` };
    };

    const run = async (fn) => {
        setBusy(true);
        setMessage(null);
        const r = await fn();
        setBusy(false);
        if (!r.ok) {
            setMessage(r.json.message ? t(r.json.message) : t('Something went wrong. Please try again.'));
            return null;
        }
        if (r.json.webhook) setData(r.json.webhook);
        if (r.json.secret) {
            setSecret(r.json.secret);
            setCopied(false);
        }
        return r;
    };

    const save = () => run(() => call('PUT', '', { url }));

    const sendTest = async () => {
        const r = await run(() => call('POST', '/test'));
        if (!r) return;
        setMessage(t('Test update sent. It can take up to one minute to arrive.'));
        let tries = 0;
        clearInterval(poll.current);
        poll.current = setInterval(async () => {
            tries += 1;
            await load();
            if (tries >= 10) clearInterval(poll.current);
        }, 4000);
    };

    const confirmNewSecret = async () => {
        setRotateOpen(false);
        await run(() => call('POST', '/secret'));
    };

    const copySecret = async () => {
        try {
            await navigator.clipboard.writeText(secret);
            setCopied(true);
        } catch {
            setCopied(false);
        }
    };

    if (!data) return null;

    const configured = Boolean(data.configured);
    const status = data.status;

    return (
        <section className="sn-card sf-section-card">
            <div className="sf-sec-head-between">
                <div className="sf-sec-head">
                    <Webhook size={17} strokeWidth={1.9} aria-hidden="true" />
                    <div>
                        <div className="sf-cell-main">
                            <h2 className="sf-card-title">{t('Order updates to your website')}</h2>
                            {configured && status === 'active' && <span className="sf-badge sf-badge-ok">{t('Active')}</span>}
                            {status === 'paused' && <span className="sf-badge sf-badge-warn">{t('Paused')}</span>}
                            {status === 'disabled' && <span className="sf-badge sf-badge-neutral">{t('Off')}</span>}
                        </div>
                        <p className="sf-muted sf-sm" style={{ margin: '2px 0 0' }}>
                            {t('When an order changes here, we notify your website with the new status and courier tracking number.')}
                        </p>
                    </div>
                </div>
            </div>

            {status === 'paused' && (
                <div className="sf-alert sf-alert-warn" role="status">
                    <AlertTriangle size={17} strokeWidth={2} aria-hidden="true" />
                    <div style={{ flex: 1 }}>
                        <strong>{t('Paused: your points have run out')}</strong>
                        <div className="sf-sm" style={{ marginTop: 2 }}>
                            {t('Your website keeps selling normally, and queued updates will resume automatically when you top up.')}
                            {data.waiting > 0 ? ` (${data.waiting} ${t('waiting')})` : ''}
                        </div>
                    </div>
                    <a className="sn-btn sn-btn-primary sn-btn-sm" href={data.top_up_url || '/billing'}>
                        {t('Top up points')}
                    </a>
                </div>
            )}

            {status === 'disabled' && (
                <div className="sf-alert sf-alert-warn" role="status">
                    <AlertTriangle size={17} strokeWidth={2} aria-hidden="true" />
                    <div style={{ flex: 1 }}>
                        <strong>{t('Updates are turned off')}</strong>
                        {data.last_error && <div className="sf-sm">{t(data.last_error)}</div>}
                    </div>
                    <button type="button" className="sn-btn sn-btn-primary sn-btn-sm" disabled={busy} onClick={() => run(() => call('POST', '/enable'))}>
                        {t('Turn updates on')}
                    </button>
                </div>
            )}

            {status === 'degraded' && data.last_error && (
                <div className="sf-alert sf-alert-danger" role="alert">
                    <AlertTriangle size={17} strokeWidth={2} aria-hidden="true" />
                    <div>
                        <strong>{t('Your website is not accepting some updates')}</strong>
                        <div className="sf-sm">{t(data.last_error)}</div>
                    </div>
                </div>
            )}

            <div className="sf-field">
                <label className="sf-lbl" htmlFor="webhook-url">{t('Address on your website that receives updates')}</label>
                <div className="sf-input-cta-row">
                    <input
                        id="webhook-url"
                        className="sn-input"
                        type="url"
                        dir="ltr"
                        value={url}
                        placeholder="https://yourwebsite.com/api/scalenow/webhook"
                        onChange={(e) => setUrl(e.target.value)}
                    />
                    <button type="button" className="sn-btn sn-btn-primary" disabled={busy || !url.trim()} onClick={save}>
                        {configured ? t('Save address') : t('Turn on updates')}
                    </button>
                </div>
            </div>

            {configured && status !== 'disabled' && (
                <div className="sf-btn-row">
                    <button type="button" className="sn-btn sn-btn-secondary sn-btn-sm" disabled={busy || status === 'paused'} onClick={sendTest}>
                        <Send size={14} strokeWidth={1.9} aria-hidden="true" />
                        <span>{t('Send a test update')}</span>
                    </button>
                    <button type="button" className="sn-btn sn-btn-secondary sn-btn-sm" disabled={busy} onClick={() => setRotateOpen(true)}>
                        <KeyRound size={14} strokeWidth={1.9} aria-hidden="true" />
                        <span>{t('Make a new secret')}</span>
                    </button>
                    <button type="button" className="sn-btn sn-btn-ghost sn-btn-sm" disabled={busy} onClick={() => run(() => call('POST', '/disable'))}>
                        <Power size={14} strokeWidth={1.9} aria-hidden="true" />
                        <span>{t('Turn updates off')}</span>
                    </button>
                </div>
            )}

            {message && <div className="sf-status-callout is-info">{message}</div>}

            {secret && (
                <div className="sf-fresh-key" role="status">
                    <div className="sf-lbl">{t('Your signing secret (shown once)')}</div>
                    <code dir="ltr">{secret}</code>
                    <p className="sf-muted sf-sm" style={{ margin: '6px 0 10px' }}>
                        {t('Copy it now and give it to your developer. For your safety we cannot show it again.')}
                    </p>
                    <div className="sf-btn-row">
                        <button type="button" className="sn-btn sn-btn-primary sn-btn-sm" onClick={copySecret}>
                            {copied ? <Check size={14} strokeWidth={2.2} aria-hidden="true" /> : <Copy size={14} strokeWidth={2} aria-hidden="true" />}
                            <span>{copied ? t('Copied') : t('Copy secret')}</span>
                        </button>
                        <button type="button" className="sn-btn sn-btn-ghost sn-btn-sm" onClick={() => setSecret(null)}>
                            {t('I saved it')}
                        </button>
                    </div>
                </div>
            )}

            {configured && (
                <div className="sf-api-meta-grid">
                    <div className="sf-api-meta-item">
                        <span className="sf-lbl">{t('Last successful update')}</span>
                        <strong>{when(data.last_success_at) || t('None yet')}</strong>
                    </div>
                    {data.secret_last4 && (
                        <div className="sf-api-meta-item">
                            <span className="sf-lbl">{t('Signing secret')}</span>
                            <code dir="ltr">whsec_••••{data.secret_last4}</code>
                        </div>
                    )}
                </div>
            )}

            {configured && Array.isArray(data.deliveries) && data.deliveries.length > 0 && (
                <div className="sf-table-wrap">
                    <table className="sf-table">
                        <thead>
                            <tr>
                                <th>{t('Time')}</th>
                                <th>{t('Update')}</th>
                                <th>{t('Result')}</th>
                                <th className="num">{t('Try')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {data.deliveries.map((d) => {
                                const b = resultBadge(d);
                                return (
                                    <tr key={d.id}>
                                        <td className="sf-muted sf-sm">{when(d.at)}</td>
                                        <td><strong>{topicName(d.topic)}</strong></td>
                                        <td>
                                            <span className={`sf-badge ${b.cls}`}>{b.text}</span>
                                            {d.error && <div className="sf-muted sf-sm" style={{ marginTop: 2 }}>{t(d.error)}</div>}
                                        </td>
                                        <td className="num">{d.attempt}</td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            )}

            {configured && (
                <div className="sf-disclosure">
                    <button
                        type="button"
                        className="sf-disclosure-trigger"
                        aria-expanded={devOpen}
                        onClick={() => setDevOpen((v) => !v)}
                    >
                        <span>{t('Signature verification details for your developer')}</span>
                        <ChevronDown size={15} strokeWidth={2} className={`sf-chev ${devOpen ? 'open' : ''}`} aria-hidden="true" />
                    </button>
                    {devOpen && (
                        <div className="sf-disclosure-body">
                            <p className="sf-muted sf-sm" style={{ margin: '0 0 8px' }}>
                                {t('Every update is a POST with a JSON body and these headers:')}
                            </p>
                            <div className="sf-header-chips" dir="ltr">
                                <code>X-Skale-Event-Id</code>
                                <code>X-Skale-Event</code>
                                <code>X-Skale-Timestamp</code>
                                <code>X-Skale-Signature</code>
                            </div>
                            <p className="sf-muted sf-sm" style={{ margin: '8px 0 0' }}>
                                {t('The signature is HMAC SHA-256 of timestamp + "." + rawBody using your signing secret. Reject updates older than 5 minutes and respond 2xx quickly.')}
                            </p>
                        </div>
                    )}
                </div>
            )}

            {rotateOpen && (
                <div className="sf-modal-backdrop" role="presentation" onClick={() => setRotateOpen(false)}>
                    <div className="sf-dialog" role="dialog" aria-modal="true" aria-label={t('Make a new signing secret')} onClick={(e) => e.stopPropagation()}>
                        <div className="sf-dialog-head">
                            <h2>{t('Make a new signing secret?')}</h2>
                            <button type="button" className="sn-btn sn-btn-ghost sn-btn-sm" onClick={() => setRotateOpen(false)} aria-label={t('Close')}>
                                <X size={16} strokeWidth={2} aria-hidden="true" />
                            </button>
                        </div>
                        <div className="sf-dialog-body">
                            <p className="sf-muted" style={{ margin: 0 }}>
                                {t('The old signing secret stops working immediately, so update your website webhook handler right away.')}
                            </p>
                        </div>
                        <div className="sf-dialog-foot">
                            <button type="button" className="sn-btn sn-btn-ghost" onClick={() => setRotateOpen(false)}>{t('Cancel')}</button>
                            <button type="button" className="sn-btn sn-btn-primary" disabled={busy} onClick={confirmNewSecret}>{t('Generate new secret')}</button>
                        </div>
                    </div>
                </div>
            )}
        </section>
    );
}
