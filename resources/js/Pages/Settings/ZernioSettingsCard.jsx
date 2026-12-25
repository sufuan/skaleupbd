import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import {
    AlertTriangle,
    Check,
    Copy,
    KeyRound,
    Link2,
    Store,
} from 'lucide-react';
import { t } from '@/lib/i18n';

/**
 * Zernio Messenger Transport (Platform Admin only, shadcn/ui #411550).
 * Encrypted API key & webhook secret, seller self-connect toggles, and account-to-shop mappings.
 */
export default function ZernioSettingsCard({ zernio = null, highlighted = false }) {
    const keys = useForm({
        api_key: '',
        webhook_secret: '',
        max_connected_accounts: zernio?.max_connected_accounts ?? 2,
    });
    const mapping = useForm({ business_id: '', account_id: '', profile_id: '', page_id: '', display_name: '' });
    const [copiedUrl, setCopiedUrl] = useState(false);

    if (!zernio) return null;

    const saveKeys = (e) => {
        e.preventDefault();
        keys.post('/admin/settings/zernio', {
            preserveScroll: true,
            onSuccess: () => keys.setData({ ...keys.data, api_key: '', webhook_secret: '' }),
        });
    };
    const clearBillingBlock = () => {
        router.post('/admin/settings/zernio', { clear_billing_block: true }, { preserveScroll: true });
    };
    const toggleSeller = (shop) => {
        router.post(`/admin/settings/zernio/seller/${shop.id}`, {
            zernio_connect_enabled: !shop.zernio_connect_enabled,
        }, { preserveScroll: true });
    };
    const saveMapping = (e) => {
        e.preventDefault();
        mapping.post('/admin/settings/zernio/mapping', { preserveScroll: true });
    };
    const copyWebhook = () => {
        if (!zernio.webhook_url) return;
        navigator.clipboard?.writeText(zernio.webhook_url);
        setCopiedUrl(true);
        setTimeout(() => setCopiedUrl(false), 1800);
    };

    const badge = (set, last4) => (set
        ? <span className="sx-pill is-ok" style={{ marginLeft: 6 }}>....{last4}</span>
        : <span className="sx-pill is-warn" style={{ marginLeft: 6 }}>{t('Not set')}</span>);

    return (
        <div
            id="admin-zernio-transport-card"
            className="card setx-card"
            style={{
                scrollMarginTop: 88,
                ...(highlighted ? { outline: '2px solid var(--sx-primary)', outlineOffset: 2 } : {}),
            }}
        >
            <div className="sx-card-head">
                <div className="sx-card-head-left">
                    <span className="sx-icon-box">
                        <KeyRound size={18} aria-hidden="true" />
                    </span>
                    <div>
                        <h3>{t('Zernio Messenger Transport (Admin Only)')}</h3>
                        <div className="card-sub">
                            {t('Internal message transport for seller Facebook Messenger and TikTok OAuth connections.')}
                        </div>
                    </div>
                </div>
                <span className="sx-pill is-brand">
                    {zernio.active_connected_accounts ?? 0} / {zernio.max_connected_accounts ?? 2} {t('connected')}
                </span>
            </div>

            {zernio.billing_blocked && (
                <div className="sx-alert is-danger" style={{ marginBottom: 14 }}>
                    <AlertTriangle size={16} aria-hidden="true" style={{ flexShrink: 0 }} />
                    <div style={{ flex: 1 }}>
                        <strong>{t('Zernio billing blocked (HTTP 402)')}</strong>
                        {zernio.billing_blocked_reason ? ` — ${zernio.billing_blocked_reason}` : ''}
                    </div>
                    <button type="button" className="btn" onClick={clearBillingBlock}>{t('Resume Zernio')}</button>
                </div>
            )}

            {/* Webhook Copy Row */}
            <div className="sx-copy-box" style={{ marginBottom: 16 }}>
                <div style={{ minWidth: 0, flex: 1 }}>
                    <div className="sx-copy-label">{t('Webhook URL for Zernio Dashboard')}</div>
                    <code className="sx-copy-val">{zernio.webhook_url}</code>
                </div>
                <button type="button" className="btn" onClick={copyWebhook}>
                    {copiedUrl ? <Check size={13} aria-hidden="true" /> : <Copy size={13} aria-hidden="true" />}
                    <span>{copiedUrl ? t('Copied') : t('Copy')}</span>
                </button>
            </div>

            {/* Credentials Form */}
            <form onSubmit={saveKeys} className="sx-subcard" style={{ marginBottom: 16 }}>
                <div className="sx-grid-3">
                    <div className="frow" style={{ marginBottom: 0 }}>
                        <label className="fl">{t('Zernio API Key')} {badge(zernio.api_key_set, zernio.api_key_last4)}</label>
                        <input
                            className="inp"
                            type="password"
                            autoComplete="new-password"
                            value={keys.data.api_key}
                            onChange={(e) => keys.setData('api_key', e.target.value)}
                            placeholder={zernio.api_key_set ? t('Leave blank to keep saved key') : t('Paste Zernio API key')}
                        />
                    </div>
                    <div className="frow" style={{ marginBottom: 0 }}>
                        <label className="fl">{t('Webhook Secret')} {badge(zernio.webhook_secret_set, zernio.webhook_secret_last4)}</label>
                        <input
                            className="inp"
                            type="password"
                            autoComplete="new-password"
                            value={keys.data.webhook_secret}
                            onChange={(e) => keys.setData('webhook_secret', e.target.value)}
                            placeholder={zernio.webhook_secret_set ? t('Leave blank to keep saved key') : t('Same secret set in Zernio')}
                        />
                    </div>
                    <div className="frow" style={{ marginBottom: 0 }}>
                        <label className="fl">{t('Max Connected Accounts')}</label>
                        <input
                            className="inp"
                            type="number"
                            min="0"
                            max="100000"
                            value={keys.data.max_connected_accounts}
                            onChange={(e) => keys.setData('max_connected_accounts', Number(e.target.value))}
                        />
                    </div>
                </div>
                <div className="setx-save" style={{ marginTop: 14 }}>
                    <span className="spacer" />
                    <button type="submit" className="btn pri" disabled={keys.processing}>
                        {keys.processing ? t('Saving...') : t('Save Zernio Settings')}
                    </button>
                </div>
            </form>

            {/* Seller Self-Connect Grid */}
            {(zernio.shops || []).length > 0 && (
                <div className="sx-subcard" style={{ marginBottom: 16 }}>
                    <div className="sx-section-label" style={{ marginTop: 0 }}>
                        <Store size={14} aria-hidden="true" />
                        <span>{t('Seller 1-Click Connect Access (Off by default)')}</span>
                    </div>
                    <div className="sx-module-grid">
                        {zernio.shops.map((s) => (
                            <div
                                key={s.id}
                                className={`sx-module-tile ${s.zernio_connect_enabled ? 'is-on' : 'is-off'}`}
                                onClick={() => toggleSeller(s)}
                            >
                                <div style={{ minWidth: 0 }}>
                                    <div className="sx-module-name">{s.name}</div>
                                    <div className="sx-module-state">
                                        {s.zernio_connect_enabled ? t('1-click connect enabled') : t('Disabled')}
                                    </div>
                                </div>
                                <button
                                    type="button"
                                    role="switch"
                                    aria-checked={!!s.zernio_connect_enabled}
                                    className={`switch ${s.zernio_connect_enabled ? 'on' : ''}`}
                                    onClick={(e) => { e.stopPropagation(); toggleSeller(s); }}
                                />
                            </div>
                        ))}
                    </div>
                </div>
            )}

            {/* Link Account to Shop */}
            <form onSubmit={saveMapping} className="sx-subcard">
                <div className="sx-section-label" style={{ marginTop: 0 }}>
                    <Link2 size={14} aria-hidden="true" />
                    <span>{t('Link Zernio Account to Shop')}</span>
                </div>
                <div className="sx-grid-3">
                    <div className="frow" style={{ marginBottom: 0 }}>
                        <label className="fl">{t('Shop')}</label>
                        <select className="inp" required value={mapping.data.business_id} onChange={(e) => mapping.setData('business_id', e.target.value)}>
                            <option value="">{t('Choose shop')}</option>
                            {(zernio.shops || []).map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
                        </select>
                    </div>
                    <div className="frow" style={{ marginBottom: 0 }}>
                        <label className="fl">Zernio accountId</label>
                        <input className="inp" required value={mapping.data.account_id} onChange={(e) => mapping.setData('account_id', e.target.value)} />
                    </div>
                    <div className="frow" style={{ marginBottom: 0 }}>
                        <label className="fl">Zernio profileId</label>
                        <input className="inp" value={mapping.data.profile_id} onChange={(e) => mapping.setData('profile_id', e.target.value)} />
                    </div>
                    <div className="frow" style={{ marginBottom: 0 }}>
                        <label className="fl">{t('Facebook Page ID')}</label>
                        <input className="inp" value={mapping.data.page_id} onChange={(e) => mapping.setData('page_id', e.target.value)} />
                    </div>
                    <div className="frow" style={{ marginBottom: 0 }}>
                        <label className="fl">{t('Page Name')}</label>
                        <input className="inp" value={mapping.data.display_name} onChange={(e) => mapping.setData('display_name', e.target.value)} />
                    </div>
                </div>
                <div className="setx-save" style={{ marginTop: 14 }}>
                    <span className="spacer" />
                    <button type="submit" className="btn pri" disabled={mapping.processing}>{t('Link Shop')}</button>
                </div>

                {(zernio.mappings || []).length > 0 && (
                    <div className="sx-table-wrap" style={{ marginTop: 14 }}>
                        <table className="sx-table">
                            <thead>
                                <tr>
                                    <th>{t('Shop')}</th>
                                    <th>{t('Account / Page')}</th>
                                    <th>{t('Status')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {zernio.mappings.map((m) => (
                                    <tr key={m.id}>
                                        <td style={{ fontWeight: 600 }}>{m.shop}</td>
                                        <td className="sm">
                                            {m.display_name ? <strong>{m.display_name} · </strong> : null}
                                            <code>{m.account_id}</code>
                                            {m.page_id ? ` · Page ${m.page_id}` : ''}
                                        </td>
                                        <td>
                                            <span className={`sx-pill ${m.status === 'connected' ? 'is-ok' : 'is-warn'}`}>
                                                {m.status}
                                            </span>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </form>
        </div>
    );
}
