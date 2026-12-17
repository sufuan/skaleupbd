// WooCommerce two-way status mapping (owner-approved 2026-12-17).
//
// Section 1 (inbound): every status on the seller's store, custom
// plugin statuses included, asked in plain words — "On your website
// *shipping* means what here?" — with a name-matched suggestion
// pre-filled so the seller only confirms.
// Section 2 (push): what Woo status we set when an order changes
// here, custom store statuses selectable, blank = send no update.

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
    try { json = await res.json(); } catch (e) { json = {}; }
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

    const apply = useCallback((json) => {
        setData(json);
        // Pre-fill unmapped store statuses with the suggestion so the
        // seller only checks and saves.
        const inbound = { ...(json.inboundMap ?? {}) };
        for (const [slug, suggestion] of Object.entries(json.suggestions ?? {})) {
            if (!inbound[slug]) inbound[slug] = suggestion;
        }
        setInboundMap(inbound);
        setPushMap(json.pushMap ?? {});
    }, []);

    const load = useCallback(async (refresh = false) => {
        const r = await call('GET', '/status-map' + (refresh ? '?refresh=1' : ''));
        if (r.ok) apply(r.json);
        return r;
    }, [apply]);

    useEffect(() => { load(); }, [load]);

    const refresh = async () => {
        setRefreshing(true);
        setMessage(null);
        const r = await load(true);
        setRefreshing(false);
        if (r.ok && r.json.fetched === false) {
            setMessage(t('Could not fetch statuses from your store just now. Showing the last saved list.'));
        }
    };

    const save = async () => {
        setBusy(true);
        setMessage(null);
        const r = await call('PUT', '/status-map', { inboundMap, pushMap });
        setBusy(false);
        if (r.ok) {
            setMessage(t('Status map saved.'));
            load();
        } else {
            setMessage(r.json.message || t('Something went wrong. Please try again.'));
        }
    };

    if (!data) return null;

    const storeStatuses = data.storeStatuses ?? [];
    const ourStatuses = data.ourStatuses ?? [];
    const pushable = data.pushableStatuses ?? [];
    const unmapped = data.unmapped ?? [];
    const label = (s) => t(OUR_LABEL[s] ?? s);

    return (
        <details style={{ marginTop: 16 }} open={unmapped.length > 0}>
            <summary style={{ cursor: 'pointer', fontWeight: 600 }}>
                {t('Order status mapping')}
                {unmapped.length > 0 && (
                    <span style={{ marginLeft: 8, color: '#b45309', fontWeight: 600 }}>
                        {t(':count status needs mapping', { count: unmapped.length })}
                    </span>
                )}
            </summary>

            {unmapped.length > 0 && (
                <div style={{ margin: '10px 0', padding: '10px 12px', borderRadius: 10, background: '#fffbeb', border: '1px solid #fde68a', fontSize: 13.5 }}>
                    {unmapped.map((u) => (
                        <div key={u.wooStatus}>
                            {t('Orders arrived in the status ":status" (:count orders). It is not mapped yet, so nothing was guessed. Choose what it means below and save.', { status: u.wooStatus, count: u.orders })}
                        </div>
                    ))}
                </div>
            )}

            <h4 style={{ margin: '14px 0 4px', fontSize: 14.5 }}>{t('Statuses on your website')}</h4>
            <p style={{ margin: '0 0 10px', fontSize: 13.5, color: '#555' }}>
                {t('Your website may have its own statuses from a plugin. Tell us what each one means here. We already filled our best guess — just check and save.')}
            </p>

            <div style={{ display: 'flex', flexDirection: 'column', gap: 8, maxWidth: 560 }}>
                {storeStatuses.map((row) => (
                    <div key={row.slug} style={{ display: 'flex', flexWrap: 'wrap', gap: '6px 16px', alignItems: 'center' }}>
                        <label className="lbl" style={{ margin: 0, fontWeight: 400, flex: '1 1 230px' }}>
                            {t('On your website, ":status" means what here?', { status: row.name !== row.slug ? `${row.name} (${row.slug})` : row.slug })}
                            {row.total > 0 && <span style={{ color: '#777' }}> · {row.total}</span>}
                        </label>
                        <select
                            className="fld"
                            style={{ padding: '4px 8px', flex: '0 1 230px', minWidth: 180 }}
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

            <button className="btn" style={{ marginTop: 10 }} disabled={refreshing} onClick={refresh}>
                {refreshing ? t('Fetching...') : t('Fetch statuses from my store again')}
            </button>

            <h4 style={{ margin: '18px 0 4px', fontSize: 14.5 }}>{t('Status updates to WooCommerce')}</h4>
            <p style={{ margin: '0 0 6px', fontSize: 13.5 }}>
                {t('When an order changes here, we update the status on your WooCommerce store. Choose what WooCommerce status to set for each change.')}
            </p>
            <p style={{ margin: '0 0 12px', fontSize: 13, color: '#555' }}>
                {t('Leave blank to send no update for that status.')}
            </p>

            <div style={{ display: 'flex', flexDirection: 'column', gap: 8, maxWidth: 520 }}>
                {pushable.map((ourStatus) => (
                    <div key={ourStatus} style={{ display: 'flex', flexWrap: 'wrap', gap: '6px 16px', alignItems: 'center' }}>
                        <label className="lbl" style={{ margin: 0, flex: '1 1 180px' }}>
                            {label(ourStatus)}
                        </label>
                        <select
                            className="fld"
                            style={{ padding: '4px 8px', flex: '0 1 250px', minWidth: 190 }}
                            value={pushMap[ourStatus] ?? ''}
                            onChange={(e) => setPushMap((m) => ({ ...m, [ourStatus]: e.target.value || null }))}
                        >
                            <option value="">{t('(no update)')}</option>
                            {storeStatuses.map((row) => (
                                <option key={row.slug} value={row.slug}>
                                    {row.name !== row.slug ? `${row.name} (${row.slug})` : row.slug}
                                </option>
                            ))}
                        </select>
                    </div>
                ))}
            </div>

            <div style={{ marginTop: 14, display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                <button className="btn pri" disabled={busy} onClick={save}>
                    {t('Save')}
                </button>
                {message && <span style={{ fontSize: 13 }}>{message}</span>}
            </div>
        </details>
    );
}
