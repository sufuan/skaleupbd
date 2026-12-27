import { router, useForm } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import {
    AlertTriangle,
    Check,
    Copy,
    Globe,
    KeyRound,
    Link2,
    Pencil,
    RefreshCw,
    Store,
    Trash2,
} from 'lucide-react';
import { t } from '@/lib/i18n';
import { confirmDialog } from '@/lib/confirm';

/**
 * Zernio Messenger Transport (Platform Admin only, shadcn/ui #411550).
 * Encrypted API key & webhook secret, live Zernio account discovery, seller access toggles,
 * and full Facebook/TikTok account-to-shop mapping CRUD.
 */
export default function ZernioSettingsCard({ zernio = null, highlighted = false }) {
    const keys = useForm({
        api_key: '',
        webhook_secret: '',
        max_connected_accounts: zernio?.max_connected_accounts ?? 2,
    });
    const mapping = useForm({
        platform: 'facebook',
        business_id: '',
        account_id: '',
        profile_id: '',
        page_id: '',
        username: '',
        display_name: '',
    });
    const [copiedUrl, setCopiedUrl] = useState(false);
    const [liveLoading, setLiveLoading] = useState(false);
    const [liveData, setLiveData] = useState(null);
    const shopSelectRef = useRef(null);
    const formRef = useRef(null);

    const fetchLiveAccounts = useCallback(async () => {
        if (!zernio?.api_key_set) {
            setLiveData(null);
            return;
        }
        setLiveLoading(true);
        try {
            const res = await fetch('/admin/settings/zernio/accounts', {
                headers: { Accept: 'application/json' },
            });
            const body = await res.json().catch(() => ({}));
            if (!res.ok || !body.ok) {
                setLiveData({
                    ok: false,
                    configured: body.configured ?? true,
                    total: 0,
                    accounts: [],
                    error: body.error || `Zernio API request failed (HTTP ${res.status}).`,
                });
            } else {
                setLiveData(body);
            }
        } catch {
            setLiveData({
                ok: false,
                configured: true,
                total: 0,
                accounts: [],
                error: t('Network error while checking Zernio API. Could not load live accounts.'),
            });
        } finally {
            setLiveLoading(false);
        }
    }, [zernio?.api_key_set]);

    useEffect(() => {
        if (zernio?.api_key_set) {
            fetchLiveAccounts();
        }
    }, [zernio?.api_key_set, zernio?.active_connected_accounts, fetchLiveAccounts]);

    if (!zernio) return null;

    const isTikTok = mapping.data.platform === 'tiktok';
    const handlePlatformChange = (nextPlatform) => {
        mapping.setData({
            ...mapping.data,
            platform: nextPlatform,
            page_id: nextPlatform === 'tiktok' ? '' : mapping.data.page_id,
            username: nextPlatform === 'facebook' ? '' : mapping.data.username,
        });
        mapping.clearErrors();
    };

    const prefillFromRemote = (acct) => {
        const plat = acct.platform === 'tiktok' ? 'tiktok' : 'facebook';
        mapping.setData({
            platform: plat,
            business_id: acct.linked_shop_id ? String(acct.linked_shop_id) : '',
            account_id: acct.account_id || '',
            profile_id: acct.profile_id || '',
            page_id: plat === 'facebook' ? (acct.page_id || '') : '',
            username: plat === 'tiktok' ? (acct.username ? `@${acct.username}` : '') : '',
            display_name: acct.display_name || '',
        });
        mapping.clearErrors();
        formRef.current?.scrollIntoView({ behavior: 'smooth', block: 'center' });
        setTimeout(() => shopSelectRef.current?.focus(), 200);
    };

    const editExistingMapping = (m) => {
        const plat = (m.platform || 'facebook').toLowerCase() === 'tiktok' ? 'tiktok' : 'facebook';
        mapping.setData({
            platform: plat,
            business_id: String(m.business_id || ''),
            account_id: m.account_id || '',
            profile_id: m.profile_id || '',
            page_id: plat === 'facebook' ? (m.page_id || '') : '',
            username: plat === 'tiktok' ? (m.username ? `@${m.username}` : '') : '',
            display_name: m.display_name || '',
        });
        mapping.clearErrors();
        formRef.current?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    };

    const unlinkMapping = async (m) => {
        const ok = await confirmDialog({
            title: t('Unlink Zernio account?'),
            message: t('Remove this shop mapping from Scalenow Bd? (The account stays connected in Zernio and can be linked again anytime.)'),
            confirmText: t('Unlink'),
            danger: true,
        });
        if (!ok) return;
        router.delete(`/admin/settings/zernio/mapping/${m.id}`, {
            preserveScroll: true,
            onSuccess: () => fetchLiveAccounts(),
        });
    };

    const saveKeys = (e) => {
        e.preventDefault();
        keys.post('/admin/settings/zernio', {
            preserveScroll: true,
            onSuccess: () => {
                keys.setData({ ...keys.data, api_key: '', webhook_secret: '' });
                setTimeout(() => fetchLiveAccounts(), 150);
            },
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
    const toggleSellerTikTok = (shop) => {
        router.post(`/admin/sellers/${shop.id}/tiktok`, {
            tiktok_enabled: !shop.tiktok_enabled,
        }, { preserveScroll: true });
    };
    const saveMapping = (e) => {
        e.preventDefault();
        mapping.post('/admin/settings/zernio/mapping', {
            preserveScroll: true,
            onSuccess: () => {
                mapping.reset('account_id', 'profile_id', 'page_id', 'username', 'display_name');
                fetchLiveAccounts();
            },
        });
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
                <div style={{ display: 'flex', flexDirection: 'column', alignItems: 'flex-end', gap: 4 }}>
                    <div style={{ display: 'flex', alignItems: 'center', gap: 6, flexWrap: 'wrap', justifyContent: 'flex-end' }}>
                        <span className="sx-pill is-brand" data-testid="zernio-linked-count-pill">
                            {zernio.active_connected_accounts ?? 0} / {zernio.max_connected_accounts ?? 2} {t('linked to shops')}
                        </span>
                        {liveData?.ok && (
                            <span className="sx-pill is-ok" data-testid="zernio-live-count-pill">
                                {liveData.total} {t('live in Zernio')}
                            </span>
                        )}
                        {liveData && !liveData.ok && liveData.configured && (
                            <span className="sx-pill is-warn" style={{ background: 'var(--bad-bg, #fee2e2)', color: 'var(--bad, #b91c1c)' }} data-testid="zernio-live-error-pill">
                                {t('Zernio API error')}
                            </span>
                        )}
                    </div>
                    <div className="sm mut" style={{ fontSize: 11 }} data-testid="zernio-count-clarification">
                        {t('Linked count = accounts mapped to a shop in our DB (not total accounts inside Zernio).')}
                    </div>
                </div>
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
                                    data-testid={`zernio-connect-toggle-${s.id}`}
                                />
                            </div>
                        ))}
                    </div>
                </div>
            )}

            {/* Seller TikTok Access Grid (uses existing POST /admin/sellers/{business}/tiktok) */}
            {(zernio.shops || []).length > 0 && (
                <div className="sx-subcard" style={{ marginBottom: 16 }} data-testid="admin-tiktok-enable-section">
                    <div className="sx-section-label" style={{ marginTop: 0 }}>
                        <Store size={14} aria-hidden="true" />
                        <span>{t('Seller TikTok Access (Off by default)')}</span>
                    </div>
                    <div className="sx-module-grid">
                        {zernio.shops.map((s) => (
                            <div
                                key={s.id}
                                className={`sx-module-tile ${s.tiktok_enabled ? 'is-on' : 'is-off'}`}
                                onClick={() => toggleSellerTikTok(s)}
                                data-testid={`tiktok-enable-tile-${s.id}`}
                            >
                                <div style={{ minWidth: 0 }}>
                                    <div className="sx-module-name">{s.name}</div>
                                    <div className="sx-module-state">
                                        {s.tiktok_enabled ? t('TikTok enabled') : t('Disabled')}
                                    </div>
                                </div>
                                <button
                                    type="button"
                                    role="switch"
                                    aria-checked={!!s.tiktok_enabled}
                                    className={`switch ${s.tiktok_enabled ? 'on' : ''}`}
                                    onClick={(e) => { e.stopPropagation(); toggleSellerTikTok(s); }}
                                    data-testid={`tiktok-enable-toggle-${s.id}`}
                                />
                            </div>
                        ))}
                    </div>
                </div>
            )}

            {/* Live Zernio Connected Accounts (Step 5: real Zernio API verification + 1-click prefill) */}
            {zernio.api_key_set && (
                <div className="sx-subcard" style={{ marginBottom: 16 }} data-testid="zernio-live-accounts-box">
                    <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 10, flexWrap: 'wrap', marginBottom: 10 }}>
                        <div className="sx-section-label" style={{ margin: 0 }}>
                            <Globe size={14} aria-hidden="true" />
                            <span>{t('Live Connected Accounts in Zernio')}</span>
                        </div>
                        <button
                            type="button"
                            className="btn"
                            disabled={liveLoading}
                            onClick={fetchLiveAccounts}
                            data-testid="zernio-refresh-accounts-btn"
                            style={{ padding: '4px 10px', fontSize: 12 }}
                        >
                            <RefreshCw size={12} aria-hidden="true" style={{ marginRight: 5 }} />
                            <span>{liveLoading ? t('Checking...') : t('Refresh from Zernio')}</span>
                        </button>
                    </div>

                    {liveData && !liveData.ok && (
                        <div className="sx-alert is-danger" role="alert" data-testid="zernio-live-error">
                            <AlertTriangle size={16} aria-hidden="true" style={{ flexShrink: 0 }} />
                            <div style={{ flex: 1 }}>
                                <strong>{t('Zernio API verification failed:')}</strong> {liveData.error}
                            </div>
                        </div>
                    )}

                    {liveLoading && !liveData && (
                        <div className="sm mut">{t('Loading live accounts from Zernio API...')}</div>
                    )}

                    {liveData?.ok && (liveData.accounts || []).length === 0 && (
                        <div className="sm mut">{t('Zernio API responded OK, but 0 accounts are connected in Zernio yet.')}</div>
                    )}

                    {liveData?.ok && (liveData.accounts || []).length > 0 && (
                        <div className="sx-table-wrap">
                            <table className="sx-table">
                                <thead>
                                    <tr>
                                        <th>{t('Platform')}</th>
                                        <th>{t('Zernio Account')}</th>
                                        <th>{t('Shop Link Status')}</th>
                                        <th style={{ textAlign: 'right' }}>{t('Action')}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {liveData.accounts.map((a) => {
                                        const isTt = a.platform === 'tiktok';
                                        const platLabel = isTt ? 'TikTok' : (a.platform === 'facebook' ? 'Facebook' : a.platform);
                                        return (
                                            <tr key={a.account_id} data-testid={`zernio-live-row-${a.account_id}`}>
                                                <td>
                                                    <span className={`sx-pill ${isTt ? 'is-brand' : 'is-muted'}`}>{platLabel}</span>
                                                </td>
                                                <td className="sm">
                                                    {a.display_name ? <strong>{a.display_name}</strong> : null}
                                                    {isTt && a.username ? <span>{a.display_name ? ' ' : ''}(@{a.username})</span> : null}
                                                    {(a.display_name || (isTt && a.username)) ? ' · ' : null}
                                                    <code>{a.account_id}</code>
                                                    {!isTt && a.page_id ? ` · Page ${a.page_id}` : ''}
                                                </td>
                                                <td>
                                                    {a.linked ? (
                                                        <span className="sx-pill is-ok">
                                                            {t('Linked')} · {a.linked_shop_name}
                                                        </span>
                                                    ) : (
                                                        <span className="sx-pill is-warn">{t('Not linked to a shop')}</span>
                                                    )}
                                                </td>
                                                <td style={{ textAlign: 'right' }}>
                                                    {!a.linked ? (
                                                        <button
                                                            type="button"
                                                            className="btn pri"
                                                            style={{ padding: '4px 10px', fontSize: 12 }}
                                                            onClick={() => prefillFromRemote(a)}
                                                            data-testid={`zernio-prefill-link-${a.account_id}`}
                                                        >
                                                            {t('Link')}
                                                        </button>
                                                    ) : (
                                                        <span className="sm mut">{t('Active')}</span>
                                                    )}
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

            {/* Link Account to Shop */}
            <form ref={formRef} onSubmit={saveMapping} className="sx-subcard" data-testid="zernio-mapping-form">
                <div className="sx-section-label" style={{ marginTop: 0 }}>
                    <Link2 size={14} aria-hidden="true" />
                    <span>{t('Link Zernio Account to Shop')}</span>
                </div>
                <div className="sx-grid-3">
                    <div className="frow" style={{ marginBottom: 0 }}>
                        <label className="fl">{t('Platform')}</label>
                        <select
                            className="inp"
                            required
                            value={mapping.data.platform}
                            onChange={(e) => handlePlatformChange(e.target.value)}
                            data-testid="zernio-mapping-platform"
                        >
                            <option value="facebook">{t('Facebook')}</option>
                            <option value="tiktok">{t('TikTok')}</option>
                        </select>
                        {mapping.errors.platform && <div className="sm" style={{ color: 'var(--bad)', marginTop: 4 }}>{mapping.errors.platform}</div>}
                    </div>
                    <div className="frow" style={{ marginBottom: 0 }}>
                        <label className="fl">{t('Shop')}</label>
                        <select
                            ref={shopSelectRef}
                            className="inp"
                            required
                            value={mapping.data.business_id}
                            onChange={(e) => mapping.setData('business_id', e.target.value)}
                            data-testid="zernio-mapping-shop"
                        >
                            <option value="">{t('Choose shop')}</option>
                            {(zernio.shops || []).map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
                        </select>
                        {mapping.errors.business_id && <div className="sm" style={{ color: 'var(--bad)', marginTop: 4 }}>{mapping.errors.business_id}</div>}
                    </div>
                    <div className="frow" style={{ marginBottom: 0 }}>
                        <label className="fl">Zernio accountId</label>
                        <input
                            className="inp"
                            required
                            value={mapping.data.account_id}
                            onChange={(e) => mapping.setData('account_id', e.target.value)}
                            data-testid="zernio-mapping-account-id"
                        />
                        {mapping.errors.account_id && <div className="sm" style={{ color: 'var(--bad)', marginTop: 4 }}>{mapping.errors.account_id}</div>}
                    </div>
                    <div className="frow" style={{ marginBottom: 0 }}>
                        <label className="fl">Zernio profileId</label>
                        <input
                            className="inp"
                            value={mapping.data.profile_id}
                            onChange={(e) => mapping.setData('profile_id', e.target.value)}
                            data-testid="zernio-mapping-profile-id"
                        />
                        {mapping.errors.profile_id && <div className="sm" style={{ color: 'var(--bad)', marginTop: 4 }}>{mapping.errors.profile_id}</div>}
                    </div>
                    {isTikTok ? (
                        <>
                            <div className="frow" style={{ marginBottom: 0 }}>
                                <label className="fl">{t('TikTok username')}</label>
                                <input
                                    className="inp"
                                    required
                                    placeholder="@amira.fabrics4"
                                    value={mapping.data.username}
                                    onChange={(e) => mapping.setData('username', e.target.value)}
                                    data-testid="zernio-mapping-username"
                                />
                                {mapping.errors.username && <div className="sm" style={{ color: 'var(--bad)', marginTop: 4 }}>{mapping.errors.username}</div>}
                            </div>
                            <div className="frow" style={{ marginBottom: 0 }}>
                                <label className="fl">{t('Display name')}</label>
                                <input
                                    className="inp"
                                    placeholder="AMIRA FABRICS"
                                    value={mapping.data.display_name}
                                    onChange={(e) => mapping.setData('display_name', e.target.value)}
                                    data-testid="zernio-mapping-display-name"
                                />
                                {mapping.errors.display_name && <div className="sm" style={{ color: 'var(--bad)', marginTop: 4 }}>{mapping.errors.display_name}</div>}
                            </div>
                        </>
                    ) : (
                        <>
                            <div className="frow" style={{ marginBottom: 0 }}>
                                <label className="fl">{t('Facebook Page ID')}</label>
                                <input
                                    className="inp"
                                    value={mapping.data.page_id}
                                    onChange={(e) => mapping.setData('page_id', e.target.value)}
                                    data-testid="zernio-mapping-page-id"
                                />
                                {mapping.errors.page_id && <div className="sm" style={{ color: 'var(--bad)', marginTop: 4 }}>{mapping.errors.page_id}</div>}
                            </div>
                            <div className="frow" style={{ marginBottom: 0 }}>
                                <label className="fl">{t('Page Name')}</label>
                                <input
                                    className="inp"
                                    value={mapping.data.display_name}
                                    onChange={(e) => mapping.setData('display_name', e.target.value)}
                                    data-testid="zernio-mapping-display-name"
                                />
                                {mapping.errors.display_name && <div className="sm" style={{ color: 'var(--bad)', marginTop: 4 }}>{mapping.errors.display_name}</div>}
                            </div>
                        </>
                    )}
                </div>
                <div className="setx-save" style={{ marginTop: 14 }}>
                    <span className="spacer" />
                    <button type="submit" className="btn pri" disabled={mapping.processing} data-testid="zernio-mapping-submit">
                        {t('Link Shop')}
                    </button>
                </div>

                {(zernio.mappings || []).length > 0 && (
                    <div className="sx-table-wrap" style={{ marginTop: 14 }} data-testid="zernio-mappings-table">
                        <table className="sx-table">
                            <thead>
                                <tr>
                                    <th>{t('Platform')}</th>
                                    <th>{t('Shop')}</th>
                                    <th>{t('Account / Page')}</th>
                                    <th>{t('Status')}</th>
                                    <th style={{ textAlign: 'right' }}>{t('Actions')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {zernio.mappings.map((m) => {
                                    const plat = (m.platform || 'facebook').toLowerCase();
                                    const platLabel = plat === 'tiktok' ? 'TikTok' : 'Facebook';
                                    return (
                                        <tr key={m.id} data-testid={`zernio-mapping-row-${m.account_id}`}>
                                            <td>
                                                <span className={`sx-pill ${plat === 'tiktok' ? 'is-brand' : 'is-muted'}`}>
                                                    {platLabel}
                                                </span>
                                            </td>
                                            <td style={{ fontWeight: 600 }}>{m.shop}</td>
                                            <td className="sm">
                                                {m.display_name ? <strong>{m.display_name}</strong> : null}
                                                {plat === 'tiktok' && m.username ? (
                                                    <span>{m.display_name ? ' ' : ''}(@{m.username})</span>
                                                ) : null}
                                                {(m.display_name || (plat === 'tiktok' && m.username)) ? ' · ' : null}
                                                <code>{m.account_id}</code>
                                                {plat !== 'tiktok' && m.page_id ? ` · Page ${m.page_id}` : ''}
                                            </td>
                                            <td>
                                                <span className={`sx-pill ${m.status === 'connected' ? 'is-ok' : 'is-warn'}`}>
                                                    {m.status}
                                                </span>
                                            </td>
                                            <td style={{ textAlign: 'right', whiteSpace: 'nowrap' }}>
                                                <button
                                                    type="button"
                                                    className="btn"
                                                    style={{ padding: '4px 8px', fontSize: 12, marginRight: 6 }}
                                                    onClick={() => editExistingMapping(m)}
                                                    data-testid={`zernio-edit-mapping-${m.account_id}`}
                                                >
                                                    <Pencil size={12} aria-hidden="true" style={{ marginRight: 4 }} />
                                                    <span>{t('Edit')}</span>
                                                </button>
                                                <button
                                                    type="button"
                                                    className="btn"
                                                    style={{ padding: '4px 8px', fontSize: 12, color: 'var(--bad, #b91c1c)' }}
                                                    onClick={() => unlinkMapping(m)}
                                                    data-testid={`zernio-unlink-mapping-${m.account_id}`}
                                                >
                                                    <Trash2 size={12} aria-hidden="true" style={{ marginRight: 4 }} />
                                                    <span>{t('Unlink')}</span>
                                                </button>
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}
            </form>
        </div>
    );
}
