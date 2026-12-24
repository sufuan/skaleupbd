import AppLayout from '@/Layouts/AppLayout';
import { Head, Link } from '@inertiajs/react';
import { t } from '@/lib/i18n';
import { CheckCircle2, Info, Settings, ShieldCheck } from 'lucide-react';
import { Shortcuts, Stat, tk, num } from './shared';

const COPY = {
    tiktok: {
        title: 'TikTok Ads',
        idLabel: 'Advertiser ID',
        help: 'Track TikTok ad spend and attributed orders. Account connection and TikTok Pixel live in Settings → Connect Accounts → Ads.',
    },
    google: {
        title: 'Google Ads',
        idLabel: 'Customer ID',
        help: 'Track Google ad spend and attributed orders. Account connection and GA4 tracking live in Settings → Connect Accounts → Ads.',
    },
};

export default function Platform({ platform = 'tiktok', config = {}, ads = {} }) {
    const activePlatform = platform === 'google' ? 'google' : 'tiktok';
    const c = COPY[activePlatform];
    const spend = activePlatform === 'tiktok' ? ads?.tiktok_spend : ads?.google_spend;

    return (
        <AppLayout>
            <Head title={t(c.title)} />
            <div className="adsx-shell">
                <div className="adsx-head">
                    <div>
                        <span className="adsx-kicker">
                            <ShieldCheck size={13} strokeWidth={2.4} aria-hidden="true" />
                            <span>{t('Ad Performance')}</span>
                        </span>
                        <h1>{t(c.title)}</h1>
                        <p>{t(c.help)}</p>
                    </div>
                    <div className="adsx-sp">
                        <div className="adsx-days" role="group" aria-label={t('Ad platform')}>
                            <Link href="/ads/tiktok" className={activePlatform === 'tiktok' ? 'on' : ''}>TikTok Ads</Link>
                            <Link href="/ads/google" className={activePlatform === 'google' ? 'on' : ''}>Google Ads</Link>
                        </div>
                        <Link className="btn" href="/settings?group=api&tab=ads">
                            <Settings size={15} strokeWidth={2} aria-hidden="true" />
                            <span>{t('Ad Settings')}</span>
                        </Link>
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
                        value={config?.connected ? t('Connected') : t('Not connected')}
                        tone={config?.connected ? 'pos' : ''}
                        sub={config?.connected ? `${config.name || t(c.idLabel)} · ${config.advertiser_id}` : t('No advertiser saved yet')}
                    />
                    <Stat label={t('Synced Spend')} value={tk(spend || 0)} sub={t('Sync not live yet — no invented numbers')} />
                    <Stat label={t('Recorded Spend')} value={tk(ads?.recorded_spend || 0)} sub={t('This platform only, hand-recorded')} />
                    <Stat label={t('Orders from Ads')} value={num(ads?.orders || 0)} sub={`${t('Tracked revenue')} ${tk(ads?.revenue || 0)}`} />
                </div>

                <div className="adsx-card">
                    <h3>
                        <span>{t(c.title)} {t('Connection')}</span>
                        {config?.connected && (
                            <span className="adsx-state green">
                                <CheckCircle2 size={14} strokeWidth={2.2} aria-hidden="true" />
                                <span>{t('Connected')}</span>
                            </span>
                        )}
                    </h3>
                    <div className="adsx-sub">
                        {config?.connected
                            ? `${config.name || t(c.idLabel)} (${config.advertiser_id}) — ${t('credentials and pixel settings are managed in Settings → Connect Accounts → Ads.')}`
                            : t('Connect your advertiser account and configure tracking pixels under Settings → Connect Accounts → Ads.')}
                    </div>
                    <div className="adsx-actions">
                        <Link className="btn pri" href="/settings?group=api&tab=ads">
                            <Settings size={14} strokeWidth={2} aria-hidden="true" />
                            <span>{t('Manage in Ad Settings')}</span>
                        </Link>
                        <Link className="btn" href="/ads/record-spend">{t('Add spend manually')}</Link>
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
