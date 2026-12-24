import AppLayout from '@/Layouts/AppLayout';
import { Head, Link, router } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { filterCampaigns } from '@/lib/step13Modules';
import {
    AlertCircle,
    CheckCircle2,
    PauseCircle,
    RefreshCw,
    Search,
    Settings,
    ShieldCheck,
} from 'lucide-react';
import { Days, Shortcuts, Stat, tk, num, useAdsAutoSync } from './shared';

export default function Meta({ ads }) {
    const m = ads?.meta || {};
    const [busyAction, setBusyAction] = useState('');
    const [campStatus, setCampStatus] = useState('all');
    const [campQuery, setCampQuery] = useState('');
    useAdsAutoSync(ads);

    const campaigns = Array.isArray(ads?.campaigns) ? ads.campaigns : [];
    const filteredCampaigns = useMemo(
        () => filterCampaigns(campaigns, { status: campStatus, query: campQuery }),
        [campaigns, campStatus, campQuery],
    );

    const handleSync = () => {
        setBusyAction('sync');
        router.post('/ads/sync', {}, {
            preserveScroll: true,
            onFinish: () => setBusyAction(''),
        });
    };

    const hasAccountIssue = m.account_extra?.account_status !== null
        && m.account_extra?.account_status !== undefined
        && Number(m.account_extra.account_status) !== 1;

    return (
        <AppLayout>
            <Head title={t('Meta Ads')} />
            <div className="adsx-shell">
                <div className="adsx-head">
                    <div>
                        <span className="adsx-kicker">
                            <ShieldCheck size={13} strokeWidth={2.4} aria-hidden="true" />
                            <span>{t('Meta Campaigns & Spend')}</span>
                        </span>
                        <h1>{t('Meta Ads')}</h1>
                        <p>{t('Synced Meta campaign spend, clicks, orders and performance metrics.')}</p>
                    </div>
                    <div className="adsx-sp">
                        <Days base="/ads/meta" days={ads?.days || 30} />
                        <Link className="btn" href="/settings?group=api&tab=ads">
                            <Settings size={15} strokeWidth={2} aria-hidden="true" />
                            <span>{t('Ad Settings')}</span>
                        </Link>
                        {m.connected && (
                            <button type="button" className="btn pri" disabled={busyAction === 'sync'} onClick={handleSync}>
                                <RefreshCw size={15} strokeWidth={2} aria-hidden="true" />
                                <span>{busyAction === 'sync' ? t('Syncing...') : t('Sync from Meta')}</span>
                            </button>
                        )}
                    </div>
                </div>

                <Shortcuts />

                {/* Clean Connection Status Summary (full setup lives in Settings -> Connect Accounts -> Ads) */}
                <div className="adsx-card">
                    <h3>
                        <span>{t('Connected Meta Ad Account')}</span>
                        {m.connected ? (
                            <span className={`adsx-state ${hasAccountIssue ? 'red' : m.active ? 'green' : 'amber'}`}>
                                {hasAccountIssue ? (
                                    <AlertCircle size={14} strokeWidth={2.2} aria-hidden="true" />
                                ) : m.active ? (
                                    <CheckCircle2 size={14} strokeWidth={2.2} aria-hidden="true" />
                                ) : (
                                    <PauseCircle size={14} strokeWidth={2.2} aria-hidden="true" />
                                )}
                                <span>{hasAccountIssue ? t('Needs attention') : m.active ? t('Connected') : t('Paused')}</span>
                            </span>
                        ) : null}
                    </h3>
                    {m.connected ? (
                        <>
                            <div className="adsx-row">
                                <span className="adsx-k">{t('Account')}</span>
                                <span className="adsx-v">
                                    <b>{m.name || '—'}</b>
                                    <span style={{ marginLeft: 8, fontSize: 12.5, color: 'var(--mut)' }}>{m.ad_account_id}</span>
                                </span>
                                <span className="adsx-sub" style={{ margin: 0 }}>
                                    {t('Last sync')}: {m.last_sync ? toLocaleDigits(m.last_sync) : t('Never synced yet')}
                                </span>
                            </div>
                            {hasAccountIssue && (
                                <div className="adsx-feedback err">
                                    <AlertCircle size={16} strokeWidth={2.2} style={{ flexShrink: 0, marginTop: 1 }} aria-hidden="true" />
                                    <span>{t('Meta does not show this ad account as fully active (disabled, unsettled or under review). Check it in Meta Ads Manager.')}</span>
                                </div>
                            )}
                        </>
                    ) : (
                        <div className="adsx-sub" style={{ marginBottom: 10 }}>
                            {t('No Meta ad account connected yet. Connect your Meta ad account and Pixels in Settings → Connect Accounts → Ads.')}
                        </div>
                    )}
                    <div className="adsx-actions" style={{ marginTop: 10 }}>
                        <Link className="btn pri" href="/settings?group=api&tab=ads">
                            <Settings size={14} strokeWidth={2} aria-hidden="true" />
                            <span>{m.connected ? t('Manage Ad Connection') : t('Connect in Ad Settings')}</span>
                        </Link>
                    </div>
                </div>

                <div className="adsx-stats4">
                    <Stat
                        label={t('Meta Spend')}
                        value={tk(ads?.meta_spend)}
                        sub={`${m.currency || 'BDT'} ${num(ads?.meta_spend_raw)} ${t('last')} ${num(ads?.days || 30)} ${t('days synced')}`}
                    />
                    <Stat label={t('Impressions')} value={num(ads?.impressions)} sub={`${t('Last')} ${num(ads?.days || 30)} ${t('days synced')}`} />
                    <Stat label={t('Clicks')} value={num(ads?.clicks)} sub={`${t('Last')} ${num(ads?.days || 30)} ${t('days synced')}`} />
                    <Stat label={t('Orders from Ads')} value={num(ads?.orders)} sub={`${t('Tracked revenue')} ${tk(ads?.revenue)}`} />
                </div>

                {m.connected && (
                    <div className="adsx-stats4">
                        <Stat label={t('Click rate (CTR)')} value={ads?.ctr === null || ads?.ctr === undefined ? '—' : `${num(ads.ctr)}%`} sub={t('Clicks per 100 views')} />
                        <Stat label={t('Cost per click')} value={ads?.cpc === null || ads?.cpc === undefined ? '—' : tk(ads.cpc)} sub={t('Meta spend divided by clicks')} />
                        <Stat label={t('Cost per 1,000 views')} value={ads?.cpm === null || ads?.cpm === undefined ? '—' : tk(ads.cpm)} sub={t('What reaching people costs')} />
                        <Stat
                            label={t('Purchases Meta reports')}
                            value={ads?.meta_purchases === null || ads?.meta_purchases === undefined ? '—' : num(ads.meta_purchases)}
                            sub={ads?.meta_messages ? `${num(ads.meta_messages)} ${t('conversations started')}` : t('From your pixel, not our orders')}
                        />
                    </div>
                )}

                <div className="adsx-card">
                    <h3>{t('Campaigns')}</h3>
                    <div className="adsx-sub">
                        {t('Synced from Meta')}
                        {m.last_sync ? ` · ${t('last sync')} ${toLocaleDigits(m.last_sync)}` : ''}
                    </div>
                    {campaigns.length === 0 ? (
                        <div className="adsx-empty">
                            <b>{t('No campaign data yet')}</b>
                            <p>{m.connected ? t('Sync from Meta to pull your campaigns in.') : t('Connect your Meta ad account in Settings first, then sync.')}</p>
                            {m.connected ? (
                                <button type="button" className="btn pri" disabled={busyAction === 'sync'} onClick={handleSync}>
                                    {t('Sync from Meta')}
                                </button>
                            ) : (
                                <Link className="btn pri" href="/settings?group=api&tab=ads">
                                    {t('Connect in Ad Settings')}
                                </Link>
                            )}
                        </div>
                    ) : (
                        <>
                            <div className="adsx-toolbar">
                                <div className="adsx-seg" role="group" aria-label={t('Filter campaigns')}>
                                    {[
                                        { k: 'all', label: t('All') },
                                        { k: 'active', label: t('Active') },
                                        { k: 'paused', label: t('Paused') },
                                    ].map((tab) => (
                                        <button
                                            key={tab.k}
                                            type="button"
                                            className={campStatus === tab.k ? 'on' : ''}
                                            onClick={() => setCampStatus(tab.k)}
                                        >
                                            {tab.label}
                                        </button>
                                    ))}
                                </div>
                                <div className="adsx-search">
                                    <Search size={14} strokeWidth={2} aria-hidden="true" />
                                    <input
                                        type="search"
                                        value={campQuery}
                                        onChange={(e) => setCampQuery(e.target.value)}
                                        placeholder={t('Search campaigns...')}
                                        aria-label={t('Search campaigns')}
                                    />
                                </div>
                            </div>
                            <div className="adsx-tbl-wrap adsx-tbl-desktop" style={{ marginBottom: 0 }}>
                                <table className="adsx-tbl">
                                    <thead>
                                        <tr>
                                            <th>{t('Campaign')}</th>
                                            <th>{t('Status')}</th>
                                            <th>{t('Objective')}</th>
                                            <th className="num">{t('Spend (30 days)')}</th>
                                            <th className="num">{t('Daily budget')}</th>
                                            <th className="num">{t('Impressions')}</th>
                                            <th className="num">{t('Clicks')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {filteredCampaigns.map((c) => {
                                            const isAct = String(c.status || '').toUpperCase() === 'ACTIVE';
                                            return (
                                                <tr key={c.id}>
                                                    <td>
                                                        <span style={{ fontWeight: 600 }}>{c.name}</span>
                                                        <span style={{ display: 'block', fontSize: 12, color: 'var(--mut)' }}>{c.id}</span>
                                                    </td>
                                                    <td>
                                                        <span className={`adsx-state ${isAct ? 'green' : 'amber'}`}>
                                                            {isAct ? (
                                                                <CheckCircle2 size={14} strokeWidth={2.2} aria-hidden="true" />
                                                            ) : (
                                                                <PauseCircle size={14} strokeWidth={2.2} aria-hidden="true" />
                                                            )}
                                                            <span>{c.status || '—'}</span>
                                                        </span>
                                                    </td>
                                                    <td>{c.objective || '—'}</td>
                                                    <td className="num"><b>{tk(c.spend)}</b></td>
                                                    <td className="num">{c.daily_budget === null || c.daily_budget === undefined ? '—' : tk(c.daily_budget)}</td>
                                                    <td className="num">{num(c.impressions)}</td>
                                                    <td className="num">{num(c.clicks)}</td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>
                            <div className="adsx-mobile-list">
                                {filteredCampaigns.map((c) => {
                                    const isAct = String(c.status || '').toUpperCase() === 'ACTIVE';
                                    return (
                                        <div key={c.id} className="adsx-mobile-card">
                                            <div className="adsx-mobile-top">
                                                <div>
                                                    <strong style={{ fontSize: 14, display: 'block' }}>{c.name}</strong>
                                                    <small style={{ color: 'var(--mut)', fontSize: 12 }}>{c.id}</small>
                                                </div>
                                                <span className={`adsx-state ${isAct ? 'green' : 'amber'}`}>{c.status || '—'}</span>
                                            </div>
                                            <div className="adsx-mobile-meta">
                                                <span>{c.objective || '—'}</span>
                                                <span>{t('Spend (30 days)')}: {tk(c.spend)}</span>
                                                <span>{t('Daily budget')}: {c.daily_budget == null ? '—' : tk(c.daily_budget)}</span>
                                                <span>{t('Impressions')}: {num(c.impressions)}</span>
                                                <span>{t('Clicks')}: {num(c.clicks)}</span>
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        </>
                    )}
                    <div className="adsx-actions">
                        <Link className="btn" href="/ads/record-spend">{t('Add spend manually')}</Link>
                        <Link className="btn" href="/ads/ad-profit">{t('Ad Profit')}</Link>
                        <Link className="btn" href="/settings?group=api&tab=ads">{t('Ad & Pixel Settings')}</Link>
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
