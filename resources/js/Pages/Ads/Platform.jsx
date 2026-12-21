import AppLayout from '@/Layouts/AppLayout';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { t } from '@/lib/i18n';
import { confirmDialog } from '@/lib/confirm';
import { maskTokenDisplay, validatePlatformConnect } from '@/lib/step13Modules';
import { AlertCircle, CheckCircle2, Info, ShieldCheck } from 'lucide-react';
import { Shortcuts, Stat, tk, num } from './shared';
import { TikTokAdsHelp } from './ConnectHelp';

const COPY = {
    tiktok: {
        title: 'TikTok Ads',
        idLabel: 'Advertiser ID',
        idPh: '7000000000000000000',
        help: 'Save your TikTok advertiser ID and access token. Campaign sync for TikTok is not live yet — nothing here is faked: until sync ships, record TikTok spend by hand and it counts in Ad Profit.',
    },
    google: {
        title: 'Google Ads',
        idLabel: 'Customer ID',
        idPh: '123-456-7890',
        help: 'Save your Google Ads customer ID and access token. Campaign sync for Google is not live yet — nothing here is faked: until sync ships, record Google spend by hand and it counts in Ad Profit.',
    },
};

export default function Platform({ platform = 'tiktok', config = {}, ads = {} }) {
    const activePlatform = platform === 'google' ? 'google' : 'tiktok';
    const c = COPY[activePlatform];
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
    }, [activePlatform, config?.advertiser_id, config?.name]);

    const spend = activePlatform === 'tiktok' ? ads?.tiktok_spend : ads?.google_spend;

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
        form.post(`/ads/platform/${activePlatform}/connect`, {
            preserveScroll: true,
            onSuccess: () => form.reset('token'),
        });
    };

    const handleDisconnect = async () => {
        if (!(await confirmDialog(t('Disconnect this advertiser account?')))) return;
        router.post(`/ads/platform/${activePlatform}/disconnect`, {}, { preserveScroll: true });
    };

    return (
        <AppLayout>
            <Head title={t(c.title)} />
            <div className="adsx-shell">
                <div className="adsx-head">
                    <div>
                        <span className="adsx-kicker">
                            <ShieldCheck size={13} strokeWidth={2.4} aria-hidden="true" />
                            <span>{t('Advertiser Vault')}</span>
                        </span>
                        <h1>{t(c.title)}</h1>
                        <p>{t(c.help)}</p>
                    </div>
                    <div className="adsx-sp">
                        <div className="adsx-days" role="group" aria-label={t('Ad platform')}>
                            <Link href="/ads/tiktok" className={activePlatform === 'tiktok' ? 'on' : ''}>TikTok Ads</Link>
                            <Link href="/ads/google" className={activePlatform === 'google' ? 'on' : ''}>Google Ads</Link>
                        </div>
                    </div>
                </div>

                <Shortcuts />

                <div className="adsx-warn">
                    <div className="adsx-warn-main">
                        <Info size={18} strokeWidth={2} className="adsx-warn-ic" aria-hidden="true" />
                        <span>
                            {t('Automatic campaign sync for this platform is not live yet — Scalenow Bd never invents synced spend. Record spend manually below so your Profit and Finance reports stay accurate.')}
                        </span>
                    </div>
                    <div className="adsx-warn-actions">
                        <Link className="btn pri" href="/ads/record-spend">{t('Add spend manually')}</Link>
                    </div>
                </div>

                <div className="adsx-stats4">
                    <Stat
                        label={t('Status')}
                        value={config?.connected ? t('Saved') : t('Not connected')}
                        tone={config?.connected ? 'pos' : ''}
                        sub={config?.connected ? `${config.name || t(c.idLabel)} · ${config.advertiser_id}` : t('No advertiser saved yet')}
                    />
                    <Stat label={t('Synced Spend')} value={tk(spend || 0)} sub={t('Sync not live yet — no invented numbers')} />
                    <Stat label={t('Recorded Spend')} value={tk(ads?.recorded_spend || 0)} sub={t('This platform only, hand-recorded')} />
                    <Stat label={t('Orders from Ads')} value={num(ads?.orders || 0)} sub={`${t('Tracked revenue')} ${tk(ads?.revenue || 0)}`} />
                </div>

                <div className="adsx-card">
                    <h3>
                        <span>{config?.connected ? t('Advertiser account') : `${t('Connect')} ${t(c.title)}`}</span>
                        {config?.connected && (
                            <span className="adsx-state green">
                                <CheckCircle2 size={14} strokeWidth={2.2} aria-hidden="true" />
                                <span>{t('Saved')}</span>
                            </span>
                        )}
                    </h3>
                    <div className="adsx-sub">
                        {t('The token is stored encrypted and never shown again. Pixel events for this platform live in Settings, Website Integration.')}
                    </div>
                    {config?.connected && (
                        <div className="adsx-row" style={{ marginBottom: 12 }}>
                            <span className="adsx-k">{t('Access token')}</span>
                            <span className="adsx-state green">
                                <ShieldCheck size={14} strokeWidth={2.2} aria-hidden="true" />
                                <span>{t('Stored encrypted — never shown again')}</span>
                            </span>
                        </div>
                    )}
                    {clientErr && (
                        <div className="adsx-feedback err">
                            <AlertCircle size={16} strokeWidth={2.2} style={{ flexShrink: 0, marginTop: 1 }} aria-hidden="true" />
                            <span>{clientErr}</span>
                        </div>
                    )}
                    <form onSubmit={handleSubmit}>
                        <label className="adsx-fld">
                            {t(c.idLabel)}
                            <input
                                value={form.data.advertiser_id}
                                onChange={(e) => form.setData('advertiser_id', e.target.value)}
                                placeholder={c.idPh}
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
                        <label className="adsx-fld">
                            {t('Access token')}
                            <input
                                type="password"
                                autoComplete="new-password"
                                value={form.data.token}
                                onChange={(e) => form.setData('token', e.target.value)}
                                placeholder={t(maskTokenDisplay(Boolean(config?.connected)))}
                            />
                        </label>
                        <div className="adsx-actions">
                            <button type="submit" className="btn pri" disabled={form.processing}>
                                {config?.connected ? t('Save advertiser') : `${t('Connect')} ${t(c.title)}`}
                            </button>
                            {config?.connected && (
                                <button type="button" className="btn" onClick={handleDisconnect}>
                                    {t('Disconnect')}
                                </button>
                            )}
                            <Link className="btn" href="/ads/record-spend">{t('Add spend manually')}</Link>
                            <Link className="btn" href="/settings?group=api&tab=website">{t('Pixel settings')}</Link>
                        </div>
                        {activePlatform === 'tiktok' && <TikTokAdsHelp defaultOpen={!config?.connected} />}
                    </form>
                </div>
            </div>
        </AppLayout>
    );
}
