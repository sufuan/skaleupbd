import { useEffect, useState } from 'react';
import { Link, router, useForm } from '@inertiajs/react';
import { t } from '@/lib/i18n';
import PasswordInput from '@/Components/PasswordInput';
import { confirmDialog } from '@/lib/confirm';
import { toLocaleDigits } from '@/lib/money';
import { maskTokenDisplay, validateMetaConnect, validatePlatformConnect } from '@/lib/step13Modules';
import {
    AlertCircle,
    ArrowUpRight,
    CheckCircle2,
    CircleDashed,
    KeyRound,
    PauseCircle,
    PlugZap,
    RefreshCw,
    ShieldCheck,
} from 'lucide-react';
import PixelSettings from './PixelSettings';
import SmartSecretInput from '@/Components/SmartSecretInput';
import { MetaTokenHelp, TikTokAdsHelp } from '../Ads/ConnectHelp';
import '../Ads/ads.css';

function MetaAdAccountCard({ meta }) {
    const m = meta || {};
    const form = useForm({ ad_account_id: '', token: '' });
    const [manual, setManual] = useState(!m.connected);
    const [usdRate, setUsdRate] = useState(m.usd_rate || 120);
    const [billedTo, setBilledTo] = useState(m.billed_to || '');
    const [active, setActive] = useState(Boolean(m.active));
    const [financeSync, setFinanceSync] = useState(Boolean(m.finance_sync));
    const [clientErr, setClientErr] = useState('');
    const [connTest, setConnTest] = useState(null);
    const [busyAction, setBusyAction] = useState('');
    const [foundAccounts, setFoundAccounts] = useState(null);
    const [finding, setFinding] = useState(false);
    const [showManualId, setShowManualId] = useState(false);
    const [connectingId, setConnectingId] = useState('');

    useEffect(() => {
        setUsdRate(m.usd_rate || 120);
        setBilledTo(m.billed_to || '');
        setActive(Boolean(m.active));
        setFinanceSync(Boolean(m.finance_sync));
    }, [m.usd_rate, m.billed_to, m.active, m.finance_sync]);

    const handleSaveOptions = () => {
        setBusyAction('save');
        router.post('/ads/options', { usd_rate: usdRate, billed_to: billedTo, active, finance_sync: financeSync }, {
            preserveScroll: true,
            onSuccess: () => setConnTest({ ok: true, msg: t('Account options saved.') }),
            onFinish: () => setBusyAction(''),
        });
    };

    const handleTestConnection = () => {
        setBusyAction('test');
        setConnTest(null);
        router.post('/ads/test-connection', {}, {
            preserveScroll: true,
            onSuccess: () => {
                setConnTest({
                    ok: true,
                    msg: `${t('Meta Graph API answered OK for')} ${m.name || m.ad_account_id}. ${t('ads_read permission active.')}`,
                });
            },
            onError: () => {
                setConnTest({
                    ok: false,
                    msg: t('Connection test failed. Check that your token has ads_read permission and is not expired.'),
                });
            },
            onFinish: () => setBusyAction(''),
        });
    };

    const handleSync = () => {
        setBusyAction('sync');
        router.post('/ads/sync', {}, {
            preserveScroll: true,
            onFinish: () => setBusyAction(''),
        });
    };

    const handleDisconnect = async () => {
        if (!(await confirmDialog(t('Disconnect this Meta ad account? Synced history stays, but automatic syncing will stop.')))) {
            return;
        }
        setBusyAction('disconnect');
        router.post('/ads/disconnect', {}, {
            preserveScroll: true,
            onFinish: () => setBusyAction(''),
        });
    };

    const handleFindAccounts = async () => {
        setClientErr('');
        setFoundAccounts(null);
        const token = String(form.data.token || '').trim();
        if (!token) { setClientErr(t('Paste your Meta access token with ads_read permission.')); return; }
        if (token.length < 20) { setClientErr(t('That token looks incomplete. Meta access tokens are usually over 100 characters long.')); return; }
        setFinding(true);
        try {
            const res = await fetch('/ads/accounts', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({ token }),
            });
            const data = await res.json().catch(() => null);
            if (!res.ok || !data?.ok) setClientErr(data?.error || t('Meta could not be reached. Check the connection and try again.'));
            else setFoundAccounts(data.accounts || []);
        } catch {
            setClientErr(t('Meta could not be reached. Check the connection and try again.'));
        }
        setFinding(false);
    };

    const handlePickAccount = (account) => {
        setConnectingId(account.id);
        router.post('/ads/connect', { ad_account_id: account.id, token: String(form.data.token || '').trim() }, {
            preserveScroll: true,
            onSuccess: () => { form.reset('token'); setFoundAccounts(null); setManual(false); },
            onFinish: () => setConnectingId(''),
        });
    };

    const handleConnectSubmit = (e) => {
        e.preventDefault();
        setClientErr('');
        const check = validateMetaConnect({ ad_account_id: form.data.ad_account_id, token: form.data.token });
        if (!check.ok) {
            setClientErr(t(check.error));
            return;
        }
        form.post('/ads/connect', {
            preserveScroll: true,
            onSuccess: () => {
                form.reset('token');
                setManual(false);
            },
        });
    };

    const hasAccountIssue = m.account_extra?.account_status !== null
        && m.account_extra?.account_status !== undefined
        && Number(m.account_extra.account_status) !== 1;

    return (
        <div id="settings-ads-meta-card" className="adsx-card" style={{ scrollMarginTop: 88 }}>
            <h3>
                <span>{t('Meta Ads Account')}</span>
                <span style={{ display: 'inline-flex', alignItems: 'center', gap: 8 }}>
                    {m.connected && (
                        <span className={`adsx-state ${hasAccountIssue ? 'red' : active ? 'green' : 'amber'}`}>
                            {hasAccountIssue ? (
                                <AlertCircle size={14} strokeWidth={2.2} aria-hidden="true" />
                            ) : active ? (
                                <CheckCircle2 size={14} strokeWidth={2.2} aria-hidden="true" />
                            ) : (
                                <PauseCircle size={14} strokeWidth={2.2} aria-hidden="true" />
                            )}
                            <span>{hasAccountIssue ? t('Not connected') : active ? t('Connected') : t('Paused')}</span>
                        </span>
                    )}
                    <Link className="btn" href="/ads/meta" style={{ fontSize: 12.5, padding: '6px 10px' }}>
                        <span>{t('Open Campaigns')}</span>
                        <ArrowUpRight size={14} aria-hidden="true" />
                    </Link>
                </span>
            </h3>
            <div className="adsx-sub">
                {t('Connect your Meta ad account in one step: paste your token, pick your ad account, and campaigns sync automatically.')}
            </div>

            {m.connected ? (
                <>
                    <div className="adsx-row">
                        <span className="adsx-k">{t('Account name')}</span>
                        <span className="adsx-v">{m.name || '—'}</span>
                        <span className="adsx-sub" style={{ margin: 0 }}>{m.ad_account_id}</span>
                    </div>
                    <div className="adsx-row">
                        <span className="adsx-k">{t('Access token')}</span>
                        <span className="adsx-state green">
                            <ShieldCheck size={14} strokeWidth={2.2} aria-hidden="true" />
                            <span>{t('Saved encrypted')}</span>
                        </span>
                    </div>
                    <div className="adsx-row">
                        <span className="adsx-k">{t('Billed to (optional)')}</span>
                        <input
                            className="adsx-inline-input"
                            value={billedTo}
                            onChange={(e) => setBilledTo(e.target.value)}
                            placeholder={t('Optional — name on the Meta bill')}
                        />
                    </div>
                    <div className="adsx-row">
                        <span className="adsx-k">{t('Currency')}</span>
                        <span className="adsx-v">{m.currency || '—'}</span>
                        {m.currency === 'USD' && (
                            <span style={{ display: 'inline-flex', alignItems: 'center', gap: 6 }}>
                                <span>{t('USD rate')} ৳</span>
                                <input
                                    type="number"
                                    step="0.01"
                                    min="1"
                                    value={usdRate}
                                    onChange={(e) => setUsdRate(e.target.value)}
                                    className="adsx-inline-input"
                                    style={{ width: 92 }}
                                />
                                <span>{t('per $1')}</span>
                            </span>
                        )}
                    </div>
                    <div className="adsx-row">
                        <span className="adsx-k">{t('Active')}</span>
                        <button
                            type="button"
                            aria-label={t('Active')}
                            className={`adsx-toggle ${active ? 'on' : ''}`}
                            onClick={() => setActive((v) => !v)}
                        />
                        <span className="adsx-sub" style={{ margin: 0 }}>
                            {t("Off stops this account's spend counting on the dashboard.")}
                        </span>
                    </div>
                    <div className="adsx-row">
                        <span className="adsx-k">{t('Count synced Meta spend in Finance')}</span>
                        <button
                            type="button"
                            aria-label={t('Count synced Meta spend in Finance')}
                            className={`adsx-toggle ${financeSync ? 'on' : ''}`}
                            onClick={() => setFinanceSync((v) => !v)}
                        />
                        <span className="adsx-sub" style={{ margin: 0 }}>
                            {t('Synced Meta spend lowers Finance profit at your USD rate.')}
                        </span>
                    </div>
                    <div className="adsx-row">
                        <span className="adsx-k">{t('Last sync')}</span>
                        <span className="adsx-v">{m.last_sync ? toLocaleDigits(m.last_sync) : t('Never synced yet')}</span>
                    </div>

                    {hasAccountIssue && (
                        <div className="adsx-feedback err">
                            <AlertCircle size={16} strokeWidth={2.2} style={{ flexShrink: 0, marginTop: 1 }} aria-hidden="true" />
                            <span>{t('Meta does not show this ad account as fully active (disabled, unsettled or under review). Check it in Meta Ads Manager.')}</span>
                        </div>
                    )}

                    {connTest && (
                        <div className={`adsx-feedback ${connTest.ok ? 'ok' : 'err'}`}>
                            {connTest.ok ? (
                                <CheckCircle2 size={16} strokeWidth={2.2} style={{ flexShrink: 0, marginTop: 1 }} aria-hidden="true" />
                            ) : (
                                <AlertCircle size={16} strokeWidth={2.2} style={{ flexShrink: 0, marginTop: 1 }} aria-hidden="true" />
                            )}
                            <span>{connTest.msg}</span>
                        </div>
                    )}

                    <div className="adsx-actions">
                        <button type="button" className="btn pri" disabled={busyAction === 'save'} onClick={handleSaveOptions}>
                            {t('Save')}
                        </button>
                        <button type="button" className="btn" disabled={busyAction === 'sync'} onClick={handleSync}>
                            <RefreshCw size={14} strokeWidth={2} aria-hidden="true" />
                            <span>{busyAction === 'sync' ? t('Syncing...') : t('Sync now')}</span>
                        </button>
                        <button type="button" className="btn" disabled={busyAction === 'test'} onClick={handleTestConnection}>
                            <PlugZap size={14} strokeWidth={2} aria-hidden="true" />
                            <span>{busyAction === 'test' ? t('Testing...') : t('Test Connection')}</span>
                        </button>
                        <button type="button" className="btn" onClick={() => setManual((v) => !v)}>
                            <KeyRound size={14} strokeWidth={2} aria-hidden="true" />
                            <span>{t('Replace Token')}</span>
                        </button>
                        <button type="button" className="btn" disabled={busyAction === 'disconnect'} onClick={handleDisconnect}>
                            {t('Disconnect')}
                        </button>
                    </div>
                </>
            ) : (
                <div className="adsx-actions" style={{ marginTop: 4 }}>
                    <button type="button" className="btn pri" onClick={() => setManual(true)}>
                        {t('Connect Facebook Ads')}
                    </button>
                </div>
            )}

            {manual && (
                <form style={{ marginTop: 16 }} onSubmit={handleConnectSubmit}>
                    <div className="adsx-sub">
                        {t('Paste your Meta access token with ads_read permission. We will find your ad accounts automatically so you just click to connect.')}
                    </div>
                    {clientErr && (
                        <div className="adsx-feedback err">
                            <AlertCircle size={16} strokeWidth={2.2} style={{ flexShrink: 0, marginTop: 1 }} aria-hidden="true" />
                            <span>{clientErr}</span>
                        </div>
                    )}
                    <label className="adsx-fld">
                        {t('Access token')}
                        <PasswordInput
                            autoComplete="new-password"
                            value={form.data.token}
                            onChange={(e) => { form.setData('token', e.target.value); setFoundAccounts(null); }}
                            placeholder="EAAB..."
                        />
                    </label>
                    {!showManualId && (
                        <button type="button" className="btn pri" disabled={finding} onClick={handleFindAccounts}>
                            {finding ? t('Looking for your ad accounts...') : t('Find my ad accounts')}
                        </button>
                    )}
                    {foundAccounts && foundAccounts.length > 0 && (
                        <div style={{ marginTop: 14 }}>
                            <div className="adsx-sub">{t('Pick the ad account for this shop. Connecting syncs its campaigns and spend right away.')}</div>
                            {foundAccounts.map((a) => (
                                <div key={a.id} className="adsx-row">
                                    <span className="adsx-v">
                                        <b>{a.name}</b>
                                        <span style={{ display: 'block', fontSize: 12, color: 'var(--mut)' }}>
                                            {a.id}{a.currency ? ` · ${a.currency}` : ''}{Number(a.account_status) === 1 ? ` · ${t('Active')}` : ''}
                                        </span>
                                    </span>
                                    <button
                                        type="button"
                                        className="btn pri"
                                        disabled={connectingId !== ''}
                                        onClick={() => handlePickAccount(a)}
                                    >
                                        {connectingId === a.id ? t('Connecting and syncing...') : t('Connect this account')}
                                    </button>
                                </div>
                            ))}
                        </div>
                    )}
                    <div className="adsx-actions">
                        <button type="button" className="btn" onClick={() => setShowManualId((v) => !v)}>
                            {showManualId ? t('Back to easy auto-detect') : t('Enter the account ID manually instead')}
                        </button>
                    </div>
                    {showManualId && (
                        <>
                            <label className="adsx-fld">
                                {t('Ad account ID')}
                                <input
                                    value={form.data.ad_account_id}
                                    onChange={(e) => form.setData('ad_account_id', e.target.value)}
                                    placeholder="1234567890"
                                />
                            </label>
                            <button type="submit" className="btn pri" disabled={form.processing}>
                                {form.processing ? t('Connecting and syncing...') : t('Connect Facebook Ads')}
                            </button>
                        </>
                    )}
                    <MetaTokenHelp defaultOpen={!m.connected} />
                </form>
            )}
        </div>
    );
}

function PlatformAdCard({ platform, config }) {
    const isGoogle = platform === 'google';
    const title = isGoogle ? 'Google Ads Account' : 'TikTok Ads Account';
    const idLabel = isGoogle ? 'Customer ID' : 'Advertiser ID';
    const idPh = isGoogle ? '123-456-7890' : '7000000000000000000';
    const form = useForm({
        advertiser_id: config?.advertiser_id || '',
        token: '',
        name: config?.name || '',
    });
    const [clientErr, setClientErr] = useState('');

    useEffect(() => {
        form.setData({
            advertiser_id: config?.advertiser_id || '',
            token: '',
            name: config?.name || '',
        });
        setClientErr('');
    }, [platform, config?.advertiser_id, config?.name]);

    const handleSubmit = (e) => {
        e.preventDefault();
        setClientErr('');
        const check = validatePlatformConnect({
            advertiser_id: form.data.advertiser_id,
            token: form.data.token,
            connected: Boolean(config?.connected),
        });
        if (!check.ok) {
            setClientErr(t(check.error));
            return;
        }
        form.post(`/ads/platform/${platform}/connect`, {
            preserveScroll: true,
            onSuccess: () => form.reset('token'),
        });
    };

    const handleDisconnect = async () => {
        if (!(await confirmDialog(t('Disconnect this advertiser account?')))) return;
        router.post(`/ads/platform/${platform}/disconnect`, {}, { preserveScroll: true });
    };

    return (
        <form
            id={`settings-ads-${platform}-card`}
            className="adsx-card"
            style={{ marginTop: 16, scrollMarginTop: 88 }}
            onSubmit={handleSubmit}
        >
            <h3>
                <span>{t(title)}</span>
                <span style={{ display: 'inline-flex', alignItems: 'center', gap: 8 }}>
                    {config?.connected && (
                        <span className="adsx-state green">
                            <CheckCircle2 size={14} strokeWidth={2.2} aria-hidden="true" />
                            <span>{t('Connected')}</span>
                        </span>
                    )}
                    <Link className="btn" href={`/ads/${platform}`} style={{ fontSize: 12.5, padding: '6px 10px' }}>
                        <span>{t('Open Report')}</span>
                        <ArrowUpRight size={14} aria-hidden="true" />
                    </Link>
                </span>
            </h3>
            <div className="adsx-sub">
                {isGoogle
                    ? t('Save your Google Ads customer ID and access token securely. Manual ad spend in Ads module counts directly in Ad Profit.')
                    : t('Save your TikTok advertiser ID and access token securely. Manual ad spend in Ads module counts directly in Ad Profit.')}
            </div>
            {clientErr && (
                <div className="adsx-feedback err">
                    <AlertCircle size={16} strokeWidth={2.2} style={{ flexShrink: 0, marginTop: 1 }} aria-hidden="true" />
                    <span>{clientErr}</span>
                </div>
            )}
            <div className="setx-form2">
                <label className="adsx-fld">
                    {t(idLabel)}
                    <input
                        value={form.data.advertiser_id}
                        onChange={(e) => form.setData('advertiser_id', e.target.value)}
                        placeholder={idPh}
                    />
                </label>
                <label className="adsx-fld">
                    {t('Account name (optional)')}
                    <input
                        value={form.data.name}
                        onChange={(e) => form.setData('name', e.target.value)}
                        placeholder={t('Your ad account name')}
                    />
                </label>
            </div>
            <label className="adsx-fld">
                {t('Access token')}
                <SmartSecretInput
                    value={form.data.token}
                    onChange={(v) => form.setData('token', v)}
                    saved={Boolean(config?.connected)}
                    placeholder={t('Paste access token')}
                />
            </label>
            <div className="adsx-actions">
                <button type="submit" className="btn pri" disabled={form.processing}>
                    {config?.connected ? t('Save Changes') : t('Connect')}
                </button>
                {config?.connected && (
                    <button type="button" className="btn" onClick={handleDisconnect}>
                        {t('Disconnect')}
                    </button>
                )}
            </div>
            {!isGoogle && <TikTokAdsHelp defaultOpen={!config?.connected} />}
        </form>
    );
}

export default function AdsSettingsPanel({ adsConnections, pixel }) {
    const metaOn = Boolean(adsConnections?.meta?.connected);
    const tiktokOn = Boolean(adsConnections?.tiktok?.connected);
    const googleOn = Boolean(adsConnections?.google?.connected);
    const pixelObj = pixel && !Array.isArray(pixel) ? pixel : {};
    const pixelCount = ['meta', 'tiktok', 'ga4'].filter((k) => Boolean(pixelObj[k]?.id)).length;

    const jump = (id) => {
        const el = document.getElementById(id);
        if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' });
    };

    return (
        <div>
            {/* Brand-Coded Ad & Pixel Overview Dock */}
            <div className="setx-quick-strip" role="navigation" aria-label={t('Ad connections overview')}>
                <button type="button" className="setx-quick-tile q-fb" onClick={() => jump('settings-ads-meta-card')}>
                    <span className="setx-quick-tile-top">
                        <span style={{ display: 'inline-flex', alignItems: 'center', gap: 8 }}>
                            <span className="setx-quick-badge">M</span>
                            <b>Meta Ads</b>
                        </span>
                        {metaOn ? <CheckCircle2 size={15} color="#16A34A" aria-hidden="true" /> : <CircleDashed size={15} color="var(--mut2)" aria-hidden="true" />}
                    </span>
                    <span className={`setx-quick-state ${metaOn ? 'is-ok' : ''}`}>
                        {metaOn ? (adsConnections?.meta?.name || t('Connected')) : t('Not connected')}
                    </span>
                </button>
                <button type="button" className="setx-quick-tile q-tt" onClick={() => jump('settings-ads-tiktok-card')}>
                    <span className="setx-quick-tile-top">
                        <span style={{ display: 'inline-flex', alignItems: 'center', gap: 8 }}>
                            <span className="setx-quick-badge">T</span>
                            <b>TikTok Ads</b>
                        </span>
                        {tiktokOn ? <CheckCircle2 size={15} color="#16A34A" aria-hidden="true" /> : <CircleDashed size={15} color="var(--mut2)" aria-hidden="true" />}
                    </span>
                    <span className={`setx-quick-state ${tiktokOn ? 'is-ok' : ''}`}>
                        {tiktokOn ? (adsConnections?.tiktok?.name || t('Connected')) : t('Not connected')}
                    </span>
                </button>
                <button type="button" className="setx-quick-tile q-gg" onClick={() => jump('settings-ads-google-card')}>
                    <span className="setx-quick-tile-top">
                        <span style={{ display: 'inline-flex', alignItems: 'center', gap: 8 }}>
                            <span className="setx-quick-badge">G</span>
                            <b>Google Ads</b>
                        </span>
                        {googleOn ? <CheckCircle2 size={15} color="#16A34A" aria-hidden="true" /> : <CircleDashed size={15} color="var(--mut2)" aria-hidden="true" />}
                    </span>
                    <span className={`setx-quick-state ${googleOn ? 'is-ok' : ''}`}>
                        {googleOn ? (adsConnections?.google?.name || t('Connected')) : t('Not connected')}
                    </span>
                </button>
                <button type="button" className="setx-quick-tile q-px" onClick={() => jump('settings-ads-pixels-section')}>
                    <span className="setx-quick-tile-top">
                        <span style={{ display: 'inline-flex', alignItems: 'center', gap: 8 }}>
                            <span className="setx-quick-badge">P</span>
                            <b>{t('Pixels & CAPI')}</b>
                        </span>
                        {pixelCount > 0 ? <CheckCircle2 size={15} color="#16A34A" aria-hidden="true" /> : <CircleDashed size={15} color="var(--mut2)" aria-hidden="true" />}
                    </span>
                    <span className={`setx-quick-state ${pixelCount > 0 ? 'is-ok' : ''}`}>
                        {pixelCount > 0 ? `${toLocaleDigits(pixelCount)} / ${toLocaleDigits(3)} ${t('Configured')}` : t('Not configured')}
                    </span>
                </button>
            </div>

            <MetaAdAccountCard meta={adsConnections?.meta} />
            <PlatformAdCard platform="tiktok" config={adsConnections?.tiktok} />
            <PlatformAdCard platform="google" config={adsConnections?.google} />

            <div id="settings-ads-pixels-section" style={{ marginTop: 22, scrollMarginTop: 88 }}>
                <div className="setx-section-divider">
                    <span>{t('Tracking Pixels & Conversions API')}</span>
                </div>
                <PixelSettings pixel={pixel} />
            </div>
        </div>
    );
}
