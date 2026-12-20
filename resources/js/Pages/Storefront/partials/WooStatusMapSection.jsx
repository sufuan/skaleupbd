import { AlertTriangle, ArrowLeftRight, CheckCircle2, ChevronDown, RefreshCw, Save } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';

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

const OUR_LABEL = {
    Processing: 'Processing (Ready to Ship)',
};

export default function WooStatusMapSection({ t }) {
    const [data, setData] = useState(null);
    const [inboundMap, setInboundMap] = useState({});
    const [pushMap, setPushMap] = useState({});
    const [busy, setBusy] = useState(false);
    const [refreshing, setRefreshing] = useState(false);
    const [message, setMessage] = useState(null);
    const [open, setOpen] = useState(true);

    const apply = useCallback((json) => {
        setData(json);
        const inbound = { ...(json.inboundMap ?? {}) };
        for (const [slug, suggestion] of Object.entries(json.suggestions ?? {})) {
            if (!inbound[slug]) inbound[slug] = suggestion;
        }
        setInboundMap(inbound);
        setPushMap(json.pushMap ?? {});
        if ((json.unmapped ?? []).length > 0) setOpen(true);
    }, []);

    const load = useCallback(async (refresh = false) => {
        const r = await call('GET', '/status-map' + (refresh ? '?refresh=1' : ''));
        if (r.ok) apply(r.json);
        return r;
    }, [apply]);

    useEffect(() => {
        load();
    }, [load]);

    const refresh = async () => {
        setRefreshing(true);
        setMessage(null);
        const r = await load(true);
        setRefreshing(false);
        if (!r.ok) {
            setMessage({ type: 'error', text: r.json.message || t('Could not fetch statuses from your store just now.') });
        } else if (r.json.fetched === false) {
            setMessage({ type: 'error', text: t('Could not fetch statuses from your store just now. Showing the last saved list.') });
        }
    };

    const save = async () => {
        setBusy(true);
        setMessage(null);
        const r = await call('PUT', '/status-map', { inboundMap, pushMap });
        setBusy(false);
        if (r.ok) {
            setMessage({ type: 'ok', text: t('Status map saved.') });
            load();
        } else {
            setMessage({ type: 'error', text: r.json.message || t('Something went wrong. Please try again.') });
        }
    };

    if (!data || data.connected === false) return null;

    const storeStatuses = data.storeStatuses ?? [];
    const ourStatuses = data.ourStatuses ?? [];
    const pushable = data.pushableStatuses ?? ['Confirmed', 'Processing', 'Shipped', 'Delivered', 'Cancelled'];
    const unmapped = data.unmapped ?? [];
    const label = (s) => t(OUR_LABEL[s] ?? s);
    const storeRowLabel = (row) => {
        const title = row.name || row.label || row.slug;
        return title !== row.slug ? `${title} (${row.slug})` : row.slug;
    };

    return (
        <section className="sn-card sf-section-card">
            <button
                type="button"
                className="sf-accordion-head"
                aria-expanded={open}
                onClick={() => setOpen((v) => !v)}
            >
                <div className="sf-sec-head">
                    <ArrowLeftRight size={17} strokeWidth={1.9} aria-hidden="true" />
                    <div style={{ textAlign: 'left' }}>
                        <div className="sf-cell-main">
                            <h2 className="sf-card-title">{t('Order status mapping')}</h2>
                            {unmapped.length > 0 ? (
                                <span className="sf-badge sf-badge-warn">
                                    {t(':count status needs mapping', { count: unmapped.length })}
                                </span>
                            ) : (
                                <span className="sf-badge sf-badge-ok">{t('Synced both ways')}</span>
                            )}
                        </div>
                        <div className="sf-muted sf-sm">
                            {t('Match your WooCommerce order statuses with Scalenow Bd statuses so updates stay in step.')}
                        </div>
                    </div>
                </div>
                <ChevronDown size={17} strokeWidth={2} className={`sf-chev ${open ? 'open' : ''}`} aria-hidden="true" />
            </button>

            {open && (
                <div className="sf-accordion-body">
                    {unmapped.length > 0 && (
                        <div className="sf-alert sf-alert-warn" role="status">
                            <AlertTriangle size={17} strokeWidth={2} aria-hidden="true" />
                            <div>
                                {unmapped.map((u) => (
                                    <div key={u.wooStatus}>
                                        {t('Orders arrived in the status ":status" (:count orders). Choose what it means below and save.', {
                                            status: u.wooStatus,
                                            count: u.orders,
                                        })}
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}

                    <div className="sf-map-grid">
                        <div className="sf-map-col">
                            <div className="sf-sec-head-between">
                                <h3 className="sf-sub-title">{t('From your website → Scalenow Bd')}</h3>
                                <button type="button" className="sn-btn sn-btn-ghost sn-btn-xs" disabled={refreshing} onClick={refresh}>
                                    <RefreshCw size={12} strokeWidth={2} aria-hidden="true" />
                                    <span>{refreshing ? t('Fetching...') : t('Fetch statuses')}</span>
                                </button>
                            </div>
                            <p className="sf-muted sf-sm" style={{ margin: '0 0 10px' }}>
                                {t('Tell us what each WooCommerce status means inside your dashboard.')}
                            </p>
                            <div className="sf-map-list">
                                {storeStatuses.map((row) => (
                                    <div key={row.slug} className="sf-map-row">
                                        <label className="sf-map-lbl" htmlFor={`woo-in-${row.slug}`}>
                                            <span>{storeRowLabel(row)}</span>
                                            {row.total > 0 && <span className="sf-muted sf-sm"> · {row.total}</span>}
                                        </label>
                                        <select
                                            id={`woo-in-${row.slug}`}
                                            className="sn-select"
                                            value={inboundMap[row.slug] ?? ''}
                                            onChange={(e) => setInboundMap((m) => ({ ...m, [row.slug]: e.target.value }))}
                                        >
                                            <option value="">{t('(not mapped)')}</option>
                                            {ourStatuses.map((s) => (
                                                <option key={s} value={s}>{label(s)}</option>
                                            ))}
                                        </select>
                                    </div>
                                ))}
                            </div>
                        </div>

                        <div className="sf-map-col">
                            <h3 className="sf-sub-title">{t('From Scalenow Bd → Your website')}</h3>
                            <p className="sf-muted sf-sm" style={{ margin: '4px 0 10px' }}>
                                {t('When an order status changes here, choose which WooCommerce status to update.')}
                            </p>
                            <div className="sf-map-list">
                                {pushable.map((ourStatus) => (
                                    <div key={ourStatus} className="sf-map-row">
                                        <label className="sf-map-lbl" htmlFor={`woo-out-${ourStatus}`}>
                                            {label(ourStatus)}
                                        </label>
                                        <select
                                            id={`woo-out-${ourStatus}`}
                                            className="sn-select"
                                            value={pushMap[ourStatus] ?? ''}
                                            onChange={(e) => setPushMap((m) => ({ ...m, [ourStatus]: e.target.value || null }))}
                                        >
                                            <option value="">{t('(no update)')}</option>
                                            {storeStatuses.map((row) => (
                                                <option key={row.slug} value={row.slug}>{storeRowLabel(row)}</option>
                                            ))}
                                        </select>
                                    </div>
                                ))}
                            </div>
                        </div>
                    </div>

                    <div className="sf-btn-row" style={{ marginTop: 14 }}>
                        <button type="button" className="sn-btn sn-btn-primary sn-btn-sm" disabled={busy} onClick={save}>
                            <Save size={14} strokeWidth={2} aria-hidden="true" />
                            <span>{busy ? t('Saving...') : t('Save status mapping')}</span>
                        </button>
                        {message && (
                            <span className={message.type === 'error' ? 'sf-txt-danger' : 'sf-saved-txt'} role={message.type === 'error' ? 'alert' : 'status'}>
                                {message.type === 'error'
                                    ? <AlertTriangle size={14} strokeWidth={2.2} aria-hidden="true" />
                                    : <CheckCircle2 size={14} strokeWidth={2.2} aria-hidden="true" />}
                                <span>{message.text}</span>
                            </span>
                        )}
                    </div>
                </div>
            )}
        </section>
    );
}
