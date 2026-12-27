import { router, useForm } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import {
    AlertTriangle,
    Check,
    CheckCircle2,
    Copy,
    Globe,
    KeyRound,
    Link2,
    Pencil,
    RefreshCw,
    Store,
    Trash2,
    Webhook,
    Wrench,
} from 'lucide-react';
import { t } from '@/lib/i18n';
import { confirmDialog } from '@/lib/confirm';

const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';

/**
 * Zernio Messenger Transport (Platform Admin only, shadcn/ui #411550).
 * Encrypted API key & webhook secret, automatic production webhook health + repair,
 * live Zernio account discovery with 1-click link/unlink, persistent seller toggles,
 * and full Facebook/TikTok/Instagram account-to-shop mapping CRUD.
 */
export default function ZernioSettingsCard({ zernio = null, highlighted = false }) {
    const keys = useForm({
        api_key: '',
        api_key_label: zernio?.api_key_label ?? '',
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
    const [whLoading, setWhLoading] = useState(false);
    const [whFixing, setWhFixing] = useState(false);
    const [whData, setWhData] = useState(null);
    const [whFixNote, setWhFixNote] = useState(null);

    // Step 2: Bulletproof per-shop toggle state (prevents double-click bounce and confirms DB persistence)
    const [shopOverrides, setShopOverrides] = useState({});
    const [busyToggle, setBusyToggle] = useState(null);
    const [toggleNote, setToggleNote] = useState(null);

    // Step 3: 1-click inline link state for Live Connected Accounts table
    const [quickShopByAcc, setQuickShopByAcc] = useState({});
    const [quickBusyAcc, setQuickBusyAcc] = useState(null);
    const [quickNote, setQuickNote] = useState(null);

    const shopSelectRef = useRef(null);
    const formRef = useRef(null);
    const apiKeyInputRef = useRef(null);

    useEffect(() => {
        if (zernio?.max_connected_accounts !== undefined) {
            keys.setData('max_connected_accounts', zernio.max_connected_accounts);
        }
    }, [zernio?.max_connected_accounts]);

    useEffect(() => {
        if (zernio?.api_key_label !== undefined) {
            keys.setData('api_key_label', zernio.api_key_label || '');
        }
    }, [zernio?.api_key_label]);

    // Clear stale local overrides once server props refresh
    useEffect(() => {
        setShopOverrides({});
    }, [zernio?.shops]);

    const fetchWebhookStatus = useCallback(async () => {
        if (!zernio?.api_key_set) {
            setWhData(null);
            return;
        }
        setWhLoading(true);
        try {
            const res = await fetch('/admin/settings/zernio/webhook-status', {
                headers: { Accept: 'application/json' },
            });
            const body = await res.json().catch(() => ({}));
            setWhData(body && typeof body === 'object' ? { ...body, status: body.status ?? res.status } : {
                ok: false,
                healthy: false,
                status: res.status,
                error: `Webhook status check failed (HTTP ${res.status}).`,
            });
        } catch {
            setWhData({
                ok: false,
                healthy: false,
                status: 0,
                error: t('Network error while checking Zernio webhook status.'),
            });
        } finally {
            setWhLoading(false);
        }
    }, [zernio?.api_key_set]);

    const fixWebhookNow = async () => {
        if (whFixing) return;
        setWhFixing(true);
        setWhFixNote(null);
        try {
            const res = await fetch('/admin/settings/zernio/webhook-fix', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrf(),
                },
                body: JSON.stringify({}),
            });
            const body = await res.json().catch(() => ({}));
            if (!res.ok || !body.ok) {
                setWhFixNote({
                    ok: false,
                    text: body.error || `Failed to fix webhook (HTTP ${res.status}).`,
                });
                if (body.permission_error || res.status === 401) {
                    setWhData((prev) => ({
                        ...(prev || {}),
                        ok: false,
                        healthy: false,
                        status: body.status ?? res.status,
                        permission_error: Boolean(body.permission_error),
                        error: body.error,
                    }));
                }
            } else {
                const cleaned = (body.stale_cleaned || []).length;
                const actionWord = body.action === 'created' ? t('Created production webhook') : t('Updated & synced production webhook');
                const cleanMsg = cleaned > 0 ? ` · ${t('Cleaned')} ${cleaned} ${t('stale webhook(s)')}` : '';
                const testMsg = body.test_result
                    ? (body.test_result.ok ? ` · ${t('Test event delivered')}` : ` · ${t('Test event failed')}: ${body.test_result.error || body.test_result.status}`)
                    : '';
                setWhFixNote({ ok: true, text: `${actionWord}${cleanMsg}${testMsg}.` });
                if (body.webhook_status) {
                    setWhData(body.webhook_status);
                } else {
                    await fetchWebhookStatus();
                }
                router.reload({ only: ['zernio'] });
            }
        } catch {
            setWhFixNote({ ok: false, text: t('Network error while fixing webhook.') });
        } finally {
            setWhFixing(false);
        }
    };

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
                    status: body.status ?? res.status,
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
                status: 0,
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
            fetchWebhookStatus();
        }
    }, [zernio?.api_key_set, zernio?.active_connected_accounts, fetchLiveAccounts, fetchWebhookStatus]);

    if (!zernio) return null;

    const shops = (zernio.shops || []).map((s) => ({
        ...s,
        ...(shopOverrides[s.id] || {}),
    }));

    const isHandlePlatform = mapping.data.platform === 'tiktok' || mapping.data.platform === 'instagram';
    const handlePlatformChange = (nextPlatform) => {
        mapping.setData({
            ...mapping.data,
            platform: nextPlatform,
            page_id: nextPlatform === 'facebook' ? mapping.data.page_id : '',
            username: nextPlatform === 'facebook' ? '' : mapping.data.username,
        });
        mapping.clearErrors();
    };

    const prefillFromRemote = (acct) => {
        const rawPlat = String(acct.platform || 'facebook').toLowerCase();
        const plat = ['facebook', 'tiktok', 'instagram'].includes(rawPlat) ? rawPlat : 'facebook';
        mapping.setData({
            platform: plat,
            business_id: acct.linked_shop_id ? String(acct.linked_shop_id) : (quickShopByAcc[acct.account_id] || ''),
            account_id: acct.account_id || '',
            profile_id: acct.profile_id || '',
            page_id: plat === 'facebook' ? (acct.page_id || '') : '',
            username: plat !== 'facebook' ? (acct.username ? `@${acct.username}` : '') : '',
            display_name: acct.display_name || '',
        });
        mapping.clearErrors();
        formRef.current?.scrollIntoView({ behavior: 'smooth', block: 'center' });
        setTimeout(() => shopSelectRef.current?.focus(), 200);
    };

    const quickLinkRemote = async (acct) => {
        const chosenShopId = quickShopByAcc[acct.account_id] || (shops.length === 1 ? String(shops[0].id) : '');
        if (!chosenShopId) {
            setQuickNote({ ok: false, text: t('Please select a shop first before clicking Link.') });
            return;
        }
        if (quickBusyAcc) return;
        setQuickBusyAcc(acct.account_id);
        setQuickNote(null);
        const rawPlat = String(acct.platform || 'facebook').toLowerCase();
        const plat = ['facebook', 'tiktok', 'instagram'].includes(rawPlat) ? rawPlat : 'facebook';
        try {
            const res = await fetch('/admin/settings/zernio/mapping', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrf(),
                },
                body: JSON.stringify({
                    platform: plat,
                    business_id: Number(chosenShopId),
                    account_id: acct.account_id,
                    profile_id: acct.profile_id || '',
                    page_id: plat === 'facebook' ? (acct.page_id || '') : '',
                    username: plat !== 'facebook' ? (acct.username || acct.display_name || '') : '',
                    display_name: acct.display_name || '',
                }),
            });
            const body = await res.json().catch(() => ({}));
            if (!res.ok || !body.ok) {
                setQuickNote({ ok: false, text: body.error || `Failed to link account (HTTP ${res.status}).` });
            } else {
                setQuickNote({ ok: true, text: body.message || t('Account linked to shop.') });
                await fetchLiveAccounts();
                router.reload({ only: ['zernio'] });
            }
        } catch {
            setQuickNote({ ok: false, text: t('Network error while linking account.') });
        } finally {
            setQuickBusyAcc(null);
        }
    };

    const quickUnlinkRemote = async (acct) => {
        if (!acct.linked_connection_id || quickBusyAcc) return;
        const ok = await confirmDialog({
            title: t('Unlink Zernio account?'),
            message: t('Remove this shop mapping from Scalenow Bd? You can immediately re-link it to this or another shop anytime.'),
            confirmText: t('Unlink'),
            danger: true,
        });
        if (!ok) return;
        setQuickBusyAcc(acct.account_id);
        setQuickNote(null);
        try {
            const res = await fetch(`/admin/settings/zernio/mapping/${acct.linked_connection_id}`, {
                method: 'DELETE',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrf(),
                },
            });
            const body = await res.json().catch(() => ({}));
            if (!res.ok || !body.ok) {
                setQuickNote({ ok: false, text: body.error || `Failed to unlink (HTTP ${res.status}).` });
            } else {
                setQuickNote({ ok: true, text: t('Account unlinked cleanly. Ready to link to any shop.') });
                await fetchLiveAccounts();
                router.reload({ only: ['zernio'] });
            }
        } catch {
            setQuickNote({ ok: false, text: t('Network error while unlinking account.') });
        } finally {
            setQuickBusyAcc(null);
        }
    };

    const editExistingMapping = (m) => {
        const rawPlat = String(m.platform || 'facebook').toLowerCase();
        const plat = ['facebook', 'tiktok', 'instagram'].includes(rawPlat) ? rawPlat : 'facebook';
        mapping.setData({
            platform: plat,
            business_id: String(m.business_id || ''),
            account_id: m.account_id || '',
            profile_id: m.profile_id || '',
            page_id: plat === 'facebook' ? (m.page_id || '') : '',
            username: plat !== 'facebook' ? (m.username ? `@${m.username}` : '') : '',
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
                setTimeout(() => {
                    fetchLiveAccounts();
                    fetchWebhookStatus();
                }, 150);
            },
        });
    };

    const clearBillingBlock = () => {
        router.post('/admin/settings/zernio', { clear_billing_block: true }, { preserveScroll: true });
    };

    // Step 2: Single-flight JSON toggle -> verifies DB persistence -> reloads Inertia zernio prop
    const toggleSeller = async (shop) => {
        const lockKey = `connect:${shop.id}`;
        if (busyToggle) return;
        const nextVal = !Boolean(shop.zernio_connect_enabled);
        setBusyToggle(lockKey);
        setToggleNote(null);
        try {
            const res = await fetch(`/admin/settings/zernio/seller/${shop.id}`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrf(),
                },
                body: JSON.stringify({ zernio_connect_enabled: nextVal }),
            });
            const body = await res.json().catch(() => ({}));
            if (!res.ok || !body.ok) {
                setToggleNote({ ok: false, text: body.error || `Failed to update 1-click connect (HTTP ${res.status}).` });
            } else {
                const persisted = Boolean(body.zernio_connect_enabled);
                setShopOverrides((prev) => ({
                    ...prev,
                    [shop.id]: { ...(prev[shop.id] || {}), zernio_connect_enabled: persisted },
                }));
                setToggleNote({ ok: true, text: body.message || (persisted ? t('1-click connect enabled') : t('1-click connect disabled')) });
                router.reload({ only: ['zernio'], preserveScroll: true });
            }
        } catch {
            setToggleNote({ ok: false, text: t('Network error while saving 1-click connect setting.') });
        } finally {
            setBusyToggle(null);
        }
    };

    const toggleSellerTikTok = async (shop) => {
        const lockKey = `tiktok:${shop.id}`;
        if (busyToggle) return;
        const nextVal = !Boolean(shop.tiktok_enabled);
        setBusyToggle(lockKey);
        setToggleNote(null);
        try {
            const res = await fetch(`/admin/sellers/${shop.id}/tiktok`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrf(),
                },
                body: JSON.stringify({ tiktok_enabled: nextVal }),
            });
            const body = await res.json().catch(() => ({}));
            if (!res.ok || !body.ok) {
                setToggleNote({ ok: false, text: body.error || `Failed to update TikTok access (HTTP ${res.status}).` });
            } else {
                const persisted = Boolean(body.tiktok_enabled);
                setShopOverrides((prev) => ({
                    ...prev,
                    [shop.id]: { ...(prev[shop.id] || {}), tiktok_enabled: persisted },
                }));
                setToggleNote({ ok: true, text: body.message || (persisted ? t('TikTok enabled') : t('TikTok disabled')) });
                router.reload({ only: ['zernio'], preserveScroll: true });
            }
        } catch {
            setToggleNote({ ok: false, text: t('Network error while saving TikTok access setting.') });
        } finally {
            setBusyToggle(null);
        }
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

    const focusApiKeyInput = () => {
        apiKeyInputRef.current?.scrollIntoView({ behavior: 'smooth', block: 'center' });
        setTimeout(() => apiKeyInputRef.current?.focus(), 200);
    };

    const isApiKey401 = (liveData && !liveData.ok && Number(liveData.status) === 401)
        || (whData && !whData.ok && Number(whData.status) === 401);

    const hasTopWebhookAlert = zernio.api_key_set && !isApiKey401 && whData && !whData.healthy;
    const savedKeyTitle = zernio.api_key_label
        ? `"${zernio.api_key_label}" (....${zernio.api_key_last4})`
        : (zernio.api_key_last4 ? `....${zernio.api_key_last4}` : t('Saved API Key'));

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
                                {Number(liveData.status) === 401 ? t('API Key Invalid (401)') : t('Zernio API error')}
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
                        {zernio.billing_blocked_reason ? `: ${zernio.billing_blocked_reason}` : ''}
                    </div>
                    <button type="button" className="btn" onClick={clearBillingBlock}>{t('Resume Zernio')}</button>
                </div>
            )}

            {/* Step 4: Clear HTTP 401 API Key Rejected Banner with Saved Key Name & Quick Replace */}
            {isApiKey401 && (
                <div className="sx-alert is-danger" role="alert" style={{ marginBottom: 14 }} data-testid="zernio-401-banner">
                    <AlertTriangle size={16} aria-hidden="true" style={{ flexShrink: 0 }} />
                    <div style={{ flex: 1 }}>
                        <strong>{t('Zernio API Key Rejected (HTTP 401)')}</strong>
                        <div>
                            {t('Active key')}: <code>{savedKeyTitle}</code>. {t('Zernio rejected this key as invalid or revoked. Paste a valid Account-wide (All Profiles) Read & Write key below and click Save.')}
                        </div>
                    </div>
                    <button type="button" className="btn pri" onClick={focusApiKeyInput} data-testid="zernio-401-replace-btn">
                        {t('Replace API Key')}
                    </button>
                </div>
            )}

            {/* Step 4: Prominent Red Production Webhook Failure Banner */}
            {hasTopWebhookAlert && (
                <div className="sx-alert is-danger" role="alert" style={{ marginBottom: 14 }} data-testid="zernio-top-webhook-banner">
                    <AlertTriangle size={16} aria-hidden="true" style={{ flexShrink: 0 }} />
                    <div style={{ flex: 1 }}>
                        <strong>
                            {whData.permission_error
                                ? t('Zernio API Key Cannot Manage Webhooks (HTTP 403)')
                                : (whData.last_delivery?.status === 'failed'
                                    ? `${t('Webhook Delivery Failed')}${whData.last_delivery.status_code ? ` (HTTP ${whData.last_delivery.status_code})` : ''}${whData.last_delivery.created_at ? ` · ${whData.last_delivery.created_at}` : ''}`
                                    : t('Production Webhook Attention Required'))}
                        </strong>
                        <div>
                            {whData.error || (whData.issues || []).join(' ')}
                        </div>
                    </div>
                    {whData.permission_error ? (
                        <button type="button" className="btn pri" onClick={focusApiKeyInput}>
                            {t('Replace API Key')}
                        </button>
                    ) : (
                        <button
                            type="button"
                            className="btn pri"
                            disabled={whFixing}
                            onClick={fixWebhookNow}
                            data-testid="zernio-top-fix-webhook-btn"
                        >
                            <Wrench size={12} aria-hidden="true" style={{ marginRight: 5 }} />
                            <span>{whFixing ? t('Fixing...') : t('Fix Webhook Now')}</span>
                        </button>
                    )}
                </div>
            )}

            {/* Webhook Copy Row */}
            <div className="sx-copy-box" style={{ marginBottom: 16 }}>
                <div style={{ minWidth: 0, flex: 1 }}>
                    <div className="sx-copy-label">{t('Production Webhook URL (Auto-managed)')}</div>
                    <code className="sx-copy-val">{zernio.webhook_url}</code>
                </div>
                <button type="button" className="btn" onClick={copyWebhook}>
                    {copiedUrl ? <Check size={13} aria-hidden="true" /> : <Copy size={13} aria-hidden="true" />}
                    <span>{copiedUrl ? t('Copied') : t('Copy')}</span>
                </button>
            </div>

            {/* Step 1: Automatic Production Webhook Status + Fix Webhook Now */}
            {zernio.api_key_set && (
                <div className="sx-subcard" style={{ marginBottom: 16 }} data-testid="zernio-webhook-status-card">
                    <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 10, flexWrap: 'wrap', marginBottom: 10 }}>
                        <div style={{ display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
                            <div className="sx-section-label" style={{ margin: 0 }}>
                                <Webhook size={14} aria-hidden="true" />
                                <span>{t('Automatic Production Webhook')}</span>
                            </div>
                            {whData && (
                                whData.healthy ? (
                                    <span className="sx-pill is-ok" data-testid="zernio-webhook-health-pill">
                                        <CheckCircle2 size={12} aria-hidden="true" style={{ marginRight: 4 }} />
                                        {t('Healthy & Active')}
                                    </span>
                                ) : (
                                    <span
                                        className="sx-pill is-warn"
                                        style={{ background: 'var(--bad-bg, #fee2e2)', color: 'var(--bad, #b91c1c)' }}
                                        data-testid="zernio-webhook-health-pill"
                                    >
                                        <AlertTriangle size={12} aria-hidden="true" style={{ marginRight: 4 }} />
                                        {Number(whData.status) === 401
                                            ? t('Invalid Key (401)')
                                            : (whData.permission_error ? t('Profile-Scoped Key (403)') : t('Webhook Needs Fix'))}
                                    </span>
                                )
                            )}
                        </div>
                        <div style={{ display: 'flex', alignItems: 'center', gap: 6, flexWrap: 'wrap' }}>
                            <button
                                type="button"
                                className="btn"
                                disabled={whLoading || whFixing}
                                onClick={fetchWebhookStatus}
                                data-testid="zernio-check-webhook-btn"
                                style={{ padding: '4px 10px', fontSize: 12 }}
                            >
                                <RefreshCw size={12} aria-hidden="true" style={{ marginRight: 5 }} />
                                <span>{whLoading ? t('Checking...') : t('Check')}</span>
                            </button>
                            <button
                                type="button"
                                className="btn pri"
                                disabled={whFixing || whLoading}
                                onClick={fixWebhookNow}
                                data-testid="zernio-fix-webhook-btn"
                                style={{ padding: '4px 12px', fontSize: 12 }}
                            >
                                <Wrench size={12} aria-hidden="true" style={{ marginRight: 5 }} />
                                <span>{whFixing ? t('Fixing...') : t('Fix Webhook Now')}</span>
                            </button>
                        </div>
                    </div>

                    {whFixNote && (
                        <div
                            className={`sx-alert ${whFixNote.ok ? 'is-ok' : 'is-danger'}`}
                            role="status"
                            style={{ marginBottom: 10 }}
                            data-testid="zernio-fix-webhook-result"
                        >
                            {whFixNote.ok
                                ? <CheckCircle2 size={15} aria-hidden="true" style={{ flexShrink: 0 }} />
                                : <AlertTriangle size={15} aria-hidden="true" style={{ flexShrink: 0 }} />}
                            <div style={{ flex: 1 }}>{whFixNote.text}</div>
                        </div>
                    )}

                    {whLoading && !whData && (
                        <div className="sm mut">{t('Checking live webhook configuration in Zernio...')}</div>
                    )}

                    {whData && !whData.ok && (
                        <div className="sx-alert is-danger" role="alert" data-testid="zernio-webhook-error">
                            <AlertTriangle size={16} aria-hidden="true" style={{ flexShrink: 0 }} />
                            <div style={{ flex: 1 }}>
                                <strong>{whData.permission_error ? t('API Key Scope Required:') : t('Webhook Check Failed:')}</strong> {whData.error}
                            </div>
                        </div>
                    )}

                    {whData?.ok && (
                        <div style={{ display: 'grid', gap: 8 }}>
                            {!whData.healthy && (whData.issues || []).length > 0 && (
                                <div className="sx-alert is-danger" role="alert" data-testid="zernio-webhook-issues">
                                    <AlertTriangle size={16} aria-hidden="true" style={{ flexShrink: 0 }} />
                                    <div style={{ flex: 1 }}>
                                        {(whData.issues || []).map((iss, idx) => (
                                            <div key={idx}>{iss}</div>
                                        ))}
                                    </div>
                                </div>
                            )}
                            <div style={{ display: 'flex', flexWrap: 'wrap', gap: 14, fontSize: 12.5 }}>
                                <div>
                                    <span className="mut">{t('Production Webhook')}: </span>
                                    <strong>{whData.webhook ? (whData.webhook.is_active ? t('Active') : t('Inactive')) : t('Missing')}</strong>
                                </div>
                                <div>
                                    <span className="mut">{t('Events')}: </span>
                                    <strong>
                                        {whData.webhook
                                            ? `${whData.webhook.required_events_count - (whData.webhook.missing_events || []).length} / ${whData.webhook.required_events_count}`
                                            : `0 / ${(whData.missing_events || []).length}`}
                                    </strong>
                                </div>
                                <div>
                                    <span className="mut">{t('Secret Sync')}: </span>
                                    <strong>{whData.webhook?.secret_synced ? t('Synced') : t('Needs Sync')}</strong>
                                </div>
                                <div>
                                    <span className="mut">{t('Last Delivery')}: </span>
                                    {whData.last_delivery ? (
                                        <strong style={{ color: whData.last_delivery.status === 'failed' ? 'var(--bad, #b91c1c)' : 'var(--ok, #15803d)' }}>
                                            {whData.last_delivery.status === 'failed' ? t('Failed') : t('Success')}
                                            {whData.last_delivery.status_code ? ` (HTTP ${whData.last_delivery.status_code})` : ''}
                                            {whData.last_delivery.event ? ` · ${whData.last_delivery.event}` : ''}
                                            {whData.last_delivery.created_at ? ` · ${whData.last_delivery.created_at}` : ''}
                                        </strong>
                                    ) : (
                                        <span className="mut">{t('No deliveries yet')}</span>
                                    )}
                                </div>
                            </div>
                        </div>
                    )}
                </div>
            )}

            {/* Credentials Form */}
            <form onSubmit={saveKeys} className="sx-subcard" style={{ marginBottom: 16 }}>
                <div className="sx-grid-3">
                    <div className="frow" style={{ marginBottom: 0 }}>
                        <label className="fl">{t('Zernio API Key')} {badge(zernio.api_key_set, zernio.api_key_last4)}</label>
                        <input
                            ref={apiKeyInputRef}
                            className="inp"
                            type="password"
                            autoComplete="new-password"
                            value={keys.data.api_key}
                            onChange={(e) => keys.setData('api_key', e.target.value)}
                            placeholder={zernio.api_key_set ? t('Leave blank to keep saved key') : t('Paste Account-wide Zernio API key')}
                            data-testid="zernio-api-key-input"
                        />
                    </div>
                    <div className="frow" style={{ marginBottom: 0 }}>
                        <label className="fl">{t('API Key Name (Reference)')}</label>
                        <input
                            className="inp"
                            type="text"
                            value={keys.data.api_key_label}
                            onChange={(e) => keys.setData('api_key_label', e.target.value)}
                            placeholder={t('e.g. Scalenow Bd Production (All Profiles)')}
                            data-testid="zernio-api-key-label-input"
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
                            placeholder={zernio.webhook_secret_set ? t('Auto-synced (leave blank to keep)') : t('Auto-generated on Save / Fix')}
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
                            data-testid="zernio-max-accounts-input"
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

            {/* Step 2: Inline feedback for Seller Access Switches */}
            {toggleNote && (
                <div
                    className={`sx-alert ${toggleNote.ok ? 'is-ok' : 'is-danger'}`}
                    role="status"
                    style={{ marginBottom: 14 }}
                    data-testid="zernio-toggle-feedback"
                >
                    {toggleNote.ok
                        ? <CheckCircle2 size={15} aria-hidden="true" style={{ flexShrink: 0 }} />
                        : <AlertTriangle size={15} aria-hidden="true" style={{ flexShrink: 0 }} />}
                    <div style={{ flex: 1 }}>{toggleNote.text}</div>
                </div>
            )}

            {/* Seller Self-Connect Grid */}
            {shops.length > 0 && (
                <div className="sx-subcard" style={{ marginBottom: 16 }}>
                    <div className="sx-section-label" style={{ marginTop: 0 }}>
                        <Store size={14} aria-hidden="true" />
                        <span>{t('Seller 1-Click Connect Access (Off by default)')}</span>
                    </div>
                    <div className="sx-module-grid">
                        {shops.map((s) => {
                            const isBusy = busyToggle === `connect:${s.id}`;
                            return (
                                <div
                                    key={s.id}
                                    className={`sx-module-tile ${s.zernio_connect_enabled ? 'is-on' : 'is-off'}`}
                                    style={{ cursor: 'default' }}
                                    data-testid={`zernio-connect-tile-${s.id}`}
                                >
                                    <div style={{ minWidth: 0 }}>
                                        <div className="sx-module-name">{s.name}</div>
                                        <div className="sx-module-state">
                                            {isBusy
                                                ? t('Saving...')
                                                : (s.zernio_connect_enabled ? t('1-click connect enabled') : t('Disabled'))}
                                        </div>
                                    </div>
                                    <button
                                        type="button"
                                        role="switch"
                                        aria-checked={!!s.zernio_connect_enabled}
                                        disabled={Boolean(busyToggle)}
                                        className={`switch ${s.zernio_connect_enabled ? 'on' : ''}`}
                                        onClick={() => toggleSeller(s)}
                                        data-testid={`zernio-connect-toggle-${s.id}`}
                                    />
                                </div>
                            );
                        })}
                    </div>
                </div>
            )}

            {/* Seller TikTok Access Grid */}
            {shops.length > 0 && (
                <div className="sx-subcard" style={{ marginBottom: 16 }} data-testid="admin-tiktok-enable-section">
                    <div className="sx-section-label" style={{ marginTop: 0 }}>
                        <Store size={14} aria-hidden="true" />
                        <span>{t('Seller TikTok Access (Off by default)')}</span>
                    </div>
                    <div className="sx-module-grid">
                        {shops.map((s) => {
                            const isBusy = busyToggle === `tiktok:${s.id}`;
                            return (
                                <div
                                    key={s.id}
                                    className={`sx-module-tile ${s.tiktok_enabled ? 'is-on' : 'is-off'}`}
                                    style={{ cursor: 'default' }}
                                    data-testid={`tiktok-enable-tile-${s.id}`}
                                >
                                    <div style={{ minWidth: 0 }}>
                                        <div className="sx-module-name">{s.name}</div>
                                        <div className="sx-module-state">
                                            {isBusy
                                                ? t('Saving...')
                                                : (s.tiktok_enabled ? t('TikTok enabled') : t('Disabled'))}
                                        </div>
                                    </div>
                                    <button
                                        type="button"
                                        role="switch"
                                        aria-checked={!!s.tiktok_enabled}
                                        disabled={Boolean(busyToggle)}
                                        className={`switch ${s.tiktok_enabled ? 'on' : ''}`}
                                        onClick={() => toggleSellerTikTok(s)}
                                        data-testid={`tiktok-enable-toggle-${s.id}`}
                                    />
                                </div>
                            );
                        })}
                    </div>
                </div>
            )}

            {/* Live Zernio Connected Accounts (Step 3: true 1-click Link & Unlink right in the table) */}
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

                    {quickNote && (
                        <div
                            className={`sx-alert ${quickNote.ok ? 'is-ok' : 'is-danger'}`}
                            role="status"
                            style={{ marginBottom: 10 }}
                            data-testid="zernio-quick-link-note"
                        >
                            {quickNote.ok
                                ? <CheckCircle2 size={15} aria-hidden="true" style={{ flexShrink: 0 }} />
                                : <AlertTriangle size={15} aria-hidden="true" style={{ flexShrink: 0 }} />}
                            <div style={{ flex: 1 }}>{quickNote.text}</div>
                        </div>
                    )}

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
                                        <th style={{ textAlign: 'right' }}>{t('Quick Action')}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {liveData.accounts.map((a) => {
                                        const isTt = a.platform === 'tiktok';
                                        const isIg = a.platform === 'instagram';
                                        const platLabel = isTt ? 'TikTok' : (isIg ? 'Instagram' : (a.platform === 'facebook' ? 'Facebook' : a.platform));
                                        const isRowBusy = quickBusyAcc === a.account_id;
                                        const selectedShopId = quickShopByAcc[a.account_id] ?? (shops.length === 1 ? String(shops[0].id) : '');
                                        return (
                                            <tr key={a.account_id} data-testid={`zernio-live-row-${a.account_id}`}>
                                                <td>
                                                    <span className={`sx-pill ${isTt ? 'is-brand' : 'is-muted'}`}>{platLabel}</span>
                                                </td>
                                                <td className="sm">
                                                    {a.display_name ? <strong>{a.display_name}</strong> : null}
                                                    {(isTt || isIg) && a.username ? <span>{a.display_name ? ' ' : ''}(@{a.username})</span> : null}
                                                    {(a.display_name || ((isTt || isIg) && a.username)) ? ' · ' : null}
                                                    <code>{a.account_id}</code>
                                                    {!isTt && !isIg && a.page_id ? ` · Page ${a.page_id}` : ''}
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
                                                <td style={{ textAlign: 'right', whiteSpace: 'nowrap' }}>
                                                    {!a.linked ? (
                                                        <div style={{ display: 'inline-flex', alignItems: 'center', gap: 6 }}>
                                                            <select
                                                                className="inp"
                                                                style={{ width: 'auto', minWidth: 130, padding: '4px 8px', fontSize: 12, height: 30 }}
                                                                value={selectedShopId}
                                                                onChange={(e) => setQuickShopByAcc((prev) => ({ ...prev, [a.account_id]: e.target.value }))}
                                                                data-testid={`zernio-quick-shop-${a.account_id}`}
                                                            >
                                                                <option value="">{t('Choose shop')}</option>
                                                                {shops.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
                                                            </select>
                                                            <button
                                                                type="button"
                                                                className="btn pri"
                                                                disabled={Boolean(quickBusyAcc)}
                                                                style={{ padding: '4px 10px', fontSize: 12 }}
                                                                onClick={() => quickLinkRemote(a)}
                                                                data-testid={`zernio-quick-link-btn-${a.account_id}`}
                                                            >
                                                                {isRowBusy ? t('Linking...') : t('Link')}
                                                            </button>
                                                            <button
                                                                type="button"
                                                                className="btn"
                                                                style={{ padding: '4px 8px', fontSize: 12 }}
                                                                onClick={() => prefillFromRemote(a)}
                                                                title={t('Prefill manual form')}
                                                                data-testid={`zernio-prefill-link-${a.account_id}`}
                                                            >
                                                                <Pencil size={12} aria-hidden="true" />
                                                            </button>
                                                        </div>
                                                    ) : (
                                                        <button
                                                            type="button"
                                                            className="btn"
                                                            disabled={Boolean(quickBusyAcc)}
                                                            style={{ padding: '4px 10px', fontSize: 12, color: 'var(--bad, #b91c1c)' }}
                                                            onClick={() => quickUnlinkRemote(a)}
                                                            data-testid={`zernio-quick-unlink-btn-${a.account_id}`}
                                                        >
                                                            <Trash2 size={12} aria-hidden="true" style={{ marginRight: 4 }} />
                                                            <span>{isRowBusy ? t('Unlinking...') : t('Unlink')}</span>
                                                        </button>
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

            {/* Link Account to Shop (Manual / Edit Form) */}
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
                            <option value="instagram">{t('Instagram')}</option>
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
                            {shops.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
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
                    {isHandlePlatform ? (
                        <>
                            <div className="frow" style={{ marginBottom: 0 }}>
                                <label className="fl">{mapping.data.platform === 'instagram' ? t('Instagram username') : t('TikTok username')}</label>
                                <input
                                    className="inp"
                                    required={mapping.data.platform === 'tiktok'}
                                    placeholder={mapping.data.platform === 'instagram' ? '@shop.handle' : '@amira.fabrics4'}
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
                                    const platLabel = plat === 'tiktok' ? 'TikTok' : (plat === 'instagram' ? 'Instagram' : 'Facebook');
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
                                                {(plat === 'tiktok' || plat === 'instagram') && m.username ? (
                                                    <span>{m.display_name ? ' ' : ''}(@{m.username})</span>
                                                ) : null}
                                                {(m.display_name || ((plat === 'tiktok' || plat === 'instagram') && m.username)) ? ' · ' : null}
                                                <code>{m.account_id}</code>
                                                {plat === 'facebook' && m.page_id ? ` · Page ${m.page_id}` : ''}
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
