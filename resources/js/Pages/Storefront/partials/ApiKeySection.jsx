import { Check, Copy, KeyRound, Plus, Trash2, X } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';

const BASE = '/storefront/integrations/keys';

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

const SCOPE_LABELS = {
    'orders.read': 'Read orders',
    'orders.write': 'Create orders',
    'products.write': 'Push products',
    'products.read': 'Read products',
    'stock.read': 'Check stock',
};

const ALL_SCOPES = Object.keys(SCOPE_LABELS);

function when(iso) {
    if (!iso) return null;
    try {
        return new Date(iso).toLocaleString();
    } catch {
        return iso;
    }
}

export default function ApiKeySection({ t }) {
    const [keys, setKeys] = useState(null);
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState(null);
    const [newKey, setNewKey] = useState(null);
    const [newKeyCopied, setNewKeyCopied] = useState(false);
    const [creating, setCreating] = useState(false);
    const [revokeTarget, setRevokeTarget] = useState(null);
    const [selectedScopes, setSelectedScopes] = useState(['orders.read', 'orders.write', 'products.write', 'stock.read']);

    const load = useCallback(async () => {
        const r = await call('GET', '/');
        if (r.ok) setKeys(r.json.keys ?? []);
    }, []);

    useEffect(() => {
        load();
    }, [load]);

    const run = async (fn) => {
        setBusy(true);
        setMessage(null);
        const r = await fn();
        setBusy(false);
        if (!r.ok) {
            setMessage(r.json.message ? t(r.json.message) : t('Something went wrong. Please try again.'));
            return null;
        }
        return r;
    };

    const toggleScope = (scope) => {
        setSelectedScopes((cur) =>
            cur.includes(scope) ? cur.filter((s) => s !== scope) : [...cur, scope],
        );
    };

    const create = async () => {
        if (selectedScopes.length === 0) return;
        const r = await run(() => call('POST', '/', { scopes: selectedScopes }));
        if (!r) return;
        setNewKey(r.json.key);
        setNewKeyCopied(false);
        setCreating(false);
        await load();
    };

    const confirmRevoke = async () => {
        if (!revokeTarget) return;
        const id = revokeTarget.id;
        setRevokeTarget(null);
        const r = await run(() => call('DELETE', '/' + id));
        if (r) await load();
    };

    const copyKey = async () => {
        try {
            await navigator.clipboard.writeText(newKey);
            setNewKeyCopied(true);
        } catch {
            setNewKeyCopied(false);
        }
    };

    if (keys === null) return null;

    return (
        <section className="sn-card sf-section-card">
            <div className="sf-sec-head-between">
                <div className="sf-sec-head">
                    <KeyRound size={17} strokeWidth={1.9} aria-hidden="true" />
                    <div>
                        <h2 className="sf-card-title">{t('Scoped API keys')}</h2>
                        <p className="sf-muted sf-sm" style={{ margin: '2px 0 0' }}>
                            {t('Give each website or script its own key so you can revoke one without affecting others.')}
                        </p>
                    </div>
                </div>
                {!creating && (
                    <button type="button" className="sn-btn sn-btn-secondary sn-btn-sm" disabled={busy} onClick={() => setCreating(true)}>
                        <Plus size={14} strokeWidth={2} aria-hidden="true" />
                        <span>{t('Create a new key')}</span>
                    </button>
                )}
            </div>

            {newKey && (
                <div className="sf-fresh-key" role="status">
                    <div className="sf-lbl">{t('Your new key (shown once)')}</div>
                    <code dir="ltr">{newKey}</code>
                    <p className="sf-muted sf-sm" style={{ margin: '6px 0 10px' }}>
                        {t('Copy it now and save it somewhere safe. We cannot show it again.')}
                    </p>
                    <div className="sf-btn-row">
                        <button type="button" className="sn-btn sn-btn-primary sn-btn-sm" onClick={copyKey}>
                            {newKeyCopied ? <Check size={14} strokeWidth={2.2} aria-hidden="true" /> : <Copy size={14} strokeWidth={2} aria-hidden="true" />}
                            <span>{newKeyCopied ? t('Copied') : t('Copy key')}</span>
                        </button>
                        <button type="button" className="sn-btn sn-btn-ghost sn-btn-sm" onClick={() => setNewKey(null)}>
                            {t('I saved it')}
                        </button>
                    </div>
                </div>
            )}

            {message && <div className="sf-alert sf-alert-warn">{message}</div>}

            {creating && (
                <div className="sf-sub-panel">
                    <div className="sf-lbl" style={{ marginBottom: 8 }}>{t('Choose what this key can do')}</div>
                    <div className="sf-scope-grid">
                        {ALL_SCOPES.map((scope) => (
                            <label key={scope} className="sf-check-opt">
                                <input
                                    type="checkbox"
                                    checked={selectedScopes.includes(scope)}
                                    onChange={() => toggleScope(scope)}
                                />
                                <span>{t(SCOPE_LABELS[scope])}</span>
                            </label>
                        ))}
                    </div>
                    <div className="sf-btn-row" style={{ marginTop: 12 }}>
                        <button type="button" className="sn-btn sn-btn-primary sn-btn-sm" disabled={busy || selectedScopes.length === 0} onClick={create}>
                            {t('Create key')}
                        </button>
                        <button type="button" className="sn-btn sn-btn-ghost sn-btn-sm" disabled={busy} onClick={() => setCreating(false)}>
                            {t('Cancel')}
                        </button>
                    </div>
                </div>
            )}

            {keys.length > 0 ? (
                <div className="sf-table-wrap">
                    <table className="sf-table">
                        <thead>
                            <tr>
                                <th>{t('Key ends in')}</th>
                                <th>{t('Permissions')}</th>
                                <th>{t('Last used')}</th>
                                <th className="act">{t('Actions')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {keys.map((k) => (
                                <tr key={k.id}>
                                    <td><code dir="ltr">•••• {k.last4}</code></td>
                                    <td>
                                        <div className="sf-cell-main">
                                            {(k.scopes ?? ['*']).includes('*') ? (
                                                <span className="sf-badge sf-badge-pri">{t('Full access')}</span>
                                            ) : (
                                                (k.scopes ?? []).map((s) => (
                                                    <span key={s} className="sf-badge sf-badge-neutral">{t(SCOPE_LABELS[s] ?? s)}</span>
                                                ))
                                            )}
                                        </div>
                                    </td>
                                    <td className="sf-muted sf-sm">{when(k.lastUsedAt) || t('Never')}</td>
                                    <td className="act">
                                        <button
                                            type="button"
                                            className="sn-btn sn-btn-ghost sn-btn-xs sf-danger-icon"
                                            disabled={busy}
                                            onClick={() => setRevokeTarget(k)}
                                        >
                                            <Trash2 size={13} strokeWidth={2} aria-hidden="true" />
                                            <span>{t('Revoke')}</span>
                                        </button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            ) : (
                <div className="sf-empty-inline-sm">
                    {t('No scoped API keys created yet.')}
                </div>
            )}

            {revokeTarget && (
                <div className="sf-modal-backdrop" role="presentation" onClick={() => setRevokeTarget(null)}>
                    <div className="sf-dialog" role="dialog" aria-modal="true" aria-label={t('Revoke API key')} onClick={(e) => e.stopPropagation()}>
                        <div className="sf-dialog-head">
                            <h2>{t('Revoke key ending in :last4?', { last4: revokeTarget.last4 })}</h2>
                            <button type="button" className="sn-btn sn-btn-ghost sn-btn-sm" onClick={() => setRevokeTarget(null)} aria-label={t('Close')}>
                                <X size={16} strokeWidth={2} aria-hidden="true" />
                            </button>
                        </div>
                        <div className="sf-dialog-body">
                            <p className="sf-muted" style={{ margin: 0 }}>
                                {t('Any website using this key will lose access immediately. Make sure you updated your website first.')}
                            </p>
                        </div>
                        <div className="sf-dialog-foot">
                            <button type="button" className="sn-btn sn-btn-ghost" onClick={() => setRevokeTarget(null)}>{t('Cancel')}</button>
                            <button type="button" className="sn-btn sn-btn-danger" disabled={busy} onClick={confirmRevoke}>{t('Revoke key')}</button>
                        </div>
                    </div>
                </div>
            )}
        </section>
    );
}
