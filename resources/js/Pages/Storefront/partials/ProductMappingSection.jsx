import { CheckCircle2, Link2, Sparkles, X } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';

const BASE = '/storefront/integrations/products';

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

function useDebounce(value, ms) {
    const [debounced, setDebounced] = useState(value);
    useEffect(() => {
        const id = setTimeout(() => setDebounced(value), ms);
        return () => clearTimeout(id);
    }, [value, ms]);
    return debounced;
}

function ProductPicker({ extId, t, onMatch }) {
    const [q, setQ] = useState('');
    const [results, setResults] = useState([]);
    const [busy, setBusy] = useState(false);
    const debouncedQ = useDebounce(q, 250);

    useEffect(() => {
        if (debouncedQ.trim() === '') {
            setResults([]);
            return;
        }
        call('GET', '/local?q=' + encodeURIComponent(debouncedQ)).then((r) => {
            if (r.ok) setResults(r.json.products ?? []);
        });
    }, [debouncedQ]);

    const save = async (localId) => {
        setBusy(true);
        await call('POST', '/match', { externalProductId: extId, localProductId: localId });
        setBusy(false);
        onMatch();
    };

    return (
        <div className="sf-picker-wrap">
            <input
                className="sn-input"
                type="text"
                placeholder={t('Search by name or SKU')}
                value={q}
                onChange={(e) => setQ(e.target.value)}
                autoFocus
            />
            {results.length > 0 && (
                <div className="sf-picker-results">
                    {results.map((p) => (
                        <button
                            key={p.id}
                            type="button"
                            className="sf-picker-opt"
                            disabled={busy}
                            onClick={() => save(p.id)}
                        >
                            <strong>{p.name}</strong>
                            {p.sku && <span className="sf-muted sf-sm">SKU: {p.sku}</span>}
                        </button>
                    ))}
                </div>
            )}
        </div>
    );
}

export default function ProductMappingSection({ t }) {
    const [summary, setSummary] = useState(null);
    const [items, setItems] = useState([]);
    const [page, setPage] = useState(1);
    const [total, setTotal] = useState(0);
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState(null);
    const [openPicker, setOpenPicker] = useState(null);

    const loadSummary = useCallback(async () => {
        const r = await call('GET', '/summary');
        if (r.ok) setSummary(r.json);
    }, []);

    const loadItems = useCallback(async (p = 1) => {
        const r = await call('GET', '/unmatched?page=' + p);
        if (r.ok) {
            const rows = r.json.items ?? r.json.data ?? [];
            setItems(rows);
            setTotal(r.json.total ?? rows.length);
            setPage(p);
        }
    }, []);

    useEffect(() => {
        loadSummary();
        loadItems(1);
    }, [loadSummary, loadItems]);

    const afterMatch = () => {
        setOpenPicker(null);
        loadSummary();
        loadItems(page);
    };

    const autoMatch = async () => {
        setBusy(true);
        setMessage(null);
        const r = await call('POST', '/auto-match');
        setBusy(false);
        if (r.ok) {
            setMessage(
                `${t('Auto-match done.')} ${r.json.matched ?? 0} ${t('newly matched.')} ${r.json.stillUnmatched ?? 0} ${t('still need matching.')}`,
            );
            loadSummary();
            loadItems(1);
        }
    };

    if (!summary || summary.unmatched === 0) return null;

    const perPage = 50;
    const totalPages = Math.max(1, Math.ceil(total / perPage));

    return (
        <section className="sn-card sf-section-card">
            <div className="sf-sec-head-between">
                <div className="sf-sec-head">
                    <Link2 size={17} strokeWidth={1.9} aria-hidden="true" />
                    <div>
                        <div className="sf-cell-main">
                            <h2 className="sf-card-title">{t('Products that need matching')}</h2>
                            <span className="sf-badge sf-badge-ok">{summary.matched} {t('matched')}</span>
                            <span className="sf-badge sf-badge-warn">{summary.unmatched} {t('unmatched')}</span>
                        </div>
                        <p className="sf-muted sf-sm" style={{ margin: '2px 0 0' }}>
                            {t('Orders still import normally. Link products only if you want live stock sync between your website and dashboard.')}
                        </p>
                    </div>
                </div>
                <button type="button" className="sn-btn sn-btn-secondary sn-btn-sm" disabled={busy} onClick={autoMatch}>
                    <Sparkles size={14} strokeWidth={2} aria-hidden="true" />
                    <span>{busy ? t('Matching...') : t('Auto-match by SKU')}</span>
                </button>
            </div>

            {message && (
                <div className="sf-status-callout is-ok" role="status">
                    <CheckCircle2 size={16} strokeWidth={2} aria-hidden="true" />
                    <span>{message}</span>
                </div>
            )}

            <div className="sf-table-wrap">
                <table className="sf-table">
                    <thead>
                        <tr>
                            <th>{t('From your website')}</th>
                            <th>{t('SKU')}</th>
                            <th className="act">{t('Match to')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {items.map((item) => (
                            <tr key={item.id}>
                                <td>
                                    <strong>{item.name || item.externalId || item.external_id}</strong>
                                    {(item.externalId || item.external_id) && item.name && (
                                        <div className="sf-muted sf-sm" dir="ltr">{item.externalId || item.external_id}</div>
                                    )}
                                    {item.variationId && (
                                        <div className="sf-muted sf-sm">{t('Variation')}: {item.variationId}</div>
                                    )}
                                </td>
                                <td>
                                    {item.sku ? <code dir="ltr">{item.sku}</code> : <span className="sf-muted sf-sm">{t('No SKU')}</span>}
                                </td>
                                <td className="act">
                                    {openPicker === item.id ? (
                                        <div className="sf-picker-inline">
                                            <ProductPicker extId={item.id} t={t} onMatch={afterMatch} />
                                            <button
                                                type="button"
                                                className="sn-btn sn-btn-ghost sn-btn-xs"
                                                onClick={() => setOpenPicker(null)}
                                                aria-label={t('Cancel')}
                                            >
                                                <X size={13} strokeWidth={2} aria-hidden="true" />
                                            </button>
                                        </div>
                                    ) : (
                                        <button
                                            type="button"
                                            className="sn-btn sn-btn-primary sn-btn-xs"
                                            onClick={() => setOpenPicker(item.id)}
                                        >
                                            {t('Choose product')}
                                        </button>
                                    )}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            {totalPages > 1 && (
                <div className="sf-btn-row" style={{ marginTop: 12 }}>
                    <button type="button" className="sn-btn sn-btn-ghost sn-btn-xs" disabled={page <= 1} onClick={() => loadItems(page - 1)}>
                        {t('Previous')}
                    </button>
                    <span className="sf-muted sf-sm">{page} / {totalPages}</span>
                    <button type="button" className="sn-btn sn-btn-ghost sn-btn-xs" disabled={page >= totalPages} onClick={() => loadItems(page + 1)}>
                        {t('Next')}
                    </button>
                </div>
            )}
        </section>
    );
}
