import AppLayout from '@/Layouts/AppLayout';
import ModuleSettingsShortcut from '@/Components/ModuleSettingsShortcut';
import { Head, Link, router } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import {
    computeChannelShares,
    computeProfitWaterfall,
    filterCampaigns,
    reconcileAdsSummary,
} from '@/lib/step13Modules';
import {
    AlertCircle,
    BarChart3,
    CheckCircle2,
    Coins,
    Info,
    PauseCircle,
    RefreshCw,
    Search,
    ShoppingBag,
    SlidersHorizontal,
    Sparkles,
    TrendingUp,
} from 'lucide-react';
import { CampaignOrders, ConnectChips, Days, RoasDial, Shortcuts, tk, num, useAdsAutoSync } from './shared';

export default function Dashboard({ ads }) {
    const [showOptions, setShowOptions] = useState(false);
    const [usdRate, setUsdRate] = useState(ads?.meta?.usd_rate || 120);
    const [active, setActive] = useState(Boolean(ads?.meta?.active));
    const [financeSync, setFinanceSync] = useState(Boolean(ads?.meta?.finance_sync));
    const [syncing, setSyncing] = useState(false);
    const [savingOpts, setSavingOpts] = useState(false);
    const [campStatus, setCampStatus] = useState('all');
    const [campQuery, setCampQuery] = useState('');

    useAdsAutoSync(ads);
    const campaigns = Array.isArray(ads?.campaigns) ? ads.campaigns : [];
    const noData = !ads?.meta?.connected && campaigns.length === 0 && Number(ads?.recorded_spend || 0) === 0;

    const summary = reconcileAdsSummary({
        metaSpend: ads?.meta_spend ?? 0,
        recordedSpend: ads?.recorded_spend ?? 0,
        revenue: ads?.revenue ?? 0,
        cogs: ads?.cogs ?? 0,
        delivery: ads?.delivery ?? 0,
        orders: ads?.orders ?? 0,
    });

    const spendVal = ads?.spend ?? summary.totalSpend;
    const profitVal = ads?.profit ?? summary.profit;
    const roasVal = ads?.roas !== undefined ? ads.roas : summary.roas;
    const cpoVal = summary.costPerOrder;

    const waterfall = computeProfitWaterfall({
        revenue: ads?.revenue ?? 0,
        cogs: ads?.cogs ?? 0,
        delivery: ads?.delivery ?? 0,
        spend: spendVal,
        profit: profitVal,
        roas: roasVal,
    });

    const shares = computeChannelShares({
        metaSpend: ads?.meta_spend ?? 0,
        recordedSpend: ads?.recorded_spend ?? 0,
        tiktokSpend: ads?.tiktok_spend ?? 0,
        googleSpend: ads?.google_spend ?? 0,
    });

    const filteredCampaigns = useMemo(
        () => filterCampaigns(campaigns, { status: campStatus, query: campQuery }),
        [campaigns, campStatus, campQuery],
    );

    const maxCampaignSpend = useMemo(
        () => Math.max(1, ...campaigns.map((c) => Number(c?.spend || 0))),
        [campaigns],
    );

    const handleSyncAll = () => {
        setSyncing(true);
        router.post('/ads/sync-all', {}, {
            preserveScroll: true,
            onFinish: () => setSyncing(false),
        });
    };

    const handleSaveOptions = (e) => {
        e.preventDefault();
        setSavingOpts(true);
        router.post('/ads/options', { usd_rate: usdRate, active, finance_sync: financeSync }, {
            preserveScroll: true,
            onSuccess: () => setShowOptions(false),
            onFinish: () => setSavingOpts(false),
        });
    };

    return (
        <AppLayout>
            <Head title={t('Ads Dashboard')} />
            <div className="adsx-shell">
                <div className="adsx-head">
                    <div>
                        <span className="adsx-kicker">
                            <TrendingUp size={13} strokeWidth={2.4} aria-hidden="true" />
                            <span>{t('Ads Telemetry')}</span>
                        </span>
                        <h1>{t('Ads Dashboard')}</h1>
                        <p>
                            {t('Ad spend, tracked revenue and true profit from your real orders — last')} {num(ads?.days || 30)} {t('days')}.
                        </p>
                    </div>
                    <div className="adsx-sp">
                        <Days base="/ads" days={ads?.days || 30} />
                        <ModuleSettingsShortcut href="/settings?group=api&tab=ads" label="Ads & Pixel Settings" className="btn" />
                        <button type="button" className="btn" onClick={() => setShowOptions((v) => !v)}>
                            <SlidersHorizontal size={15} strokeWidth={2} aria-hidden="true" />
                            <span>{t('Options')}</span>
                        </button>
                        <button type="button" className="btn pri" disabled={syncing} onClick={handleSyncAll}>
                            <RefreshCw size={15} strokeWidth={2} aria-hidden="true" />
                            <span>{syncing ? t('Syncing...') : t('Sync All')}</span>
                        </button>
                    </div>
                </div>

                <div className="adsx-connect-bar">
                    <ConnectChips ads={ads} />
                    {ads?.meta?.last_sync && (
                        <span className="adsx-sub" style={{ margin: 0 }}>
                            {t('Meta last synced')}: {toLocaleDigits(ads.meta.last_sync)}
                        </span>
                    )}
                </div>

                <Shortcuts />

                <CampaignOrders data={ads?.campaign_orders} />

                {showOptions && (
                    <form className="adsx-card" onSubmit={handleSaveOptions}>
                        <h3>{t('Options')}</h3>
                        <div className="adsx-sub">
                            {t('USD rate is yours to set - the rate you bought your dollars at. It converts a USD-billed Meta account into taka. Turning the account off stops its spend counting here.')}
                        </div>
                        <label className="adsx-fld" style={{ maxWidth: 240 }}>
                            {t('USD rate (৳ per $1)')}
                            <input
                                type="number"
                                step="0.01"
                                min="1"
                                value={usdRate}
                                onChange={(e) => setUsdRate(e.target.value)}
                            />
                        </label>
                        <div className="adsx-row">
                            <span className="adsx-k">{t('Meta account active')}</span>
                            <button
                                type="button"
                                aria-label={t('Meta account active')}
                                className={`adsx-toggle ${active ? 'on' : ''}`}
                                onClick={() => setActive((v) => !v)}
                            />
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
                                {t('Your choice. On means synced Meta spend lowers Finance profit at your USD rate, never counted twice with hand-recorded Meta spend. Off keeps it on the Ads pages only.')}
                            </span>
                        </div>
                        <div className="adsx-actions">
                            <button type="submit" className="btn pri" disabled={savingOpts}>
                                {t('Save options')}
                            </button>
                        </div>
                    </form>
                )}

                {!ads?.meta?.connected && (
                    <div className="adsx-warn">
                        <div className="adsx-warn-main">
                            <Info size={18} strokeWidth={2} className="adsx-warn-ic" aria-hidden="true" />
                            <span>
                                {t('No Meta ad account is connected yet, so campaign spend cannot sync automatically. Connect with your own token using our step-by-step guide, or record spend by hand.')}
                            </span>
                        </div>
                        <div className="adsx-warn-actions">
                            <Link className="btn pri" href="/settings?group=api&tab=ads">{t('Connect Meta Ads')}</Link>
                            <Link className="btn" href="/ads/record-spend">{t('Add spend manually')}</Link>
                        </div>
                    </div>
                )}

                {ads?.meta?.connected && !ads?.meta?.active && (
                    <div className="adsx-warn">
                        <div className="adsx-warn-main">
                            <AlertCircle size={18} strokeWidth={2} className="adsx-warn-ic" aria-hidden="true" />
                            <span>{t('Your Meta ad account is switched off in Options, so its spend is not counted in the totals below.')}</span>
                        </div>
                    </div>
                )}

                {/* Unique Editorial Bento Cockpit */}
                <div className="adsx-bento">
                    <section className="adsx-hero-panel" aria-label={t('Adjusted Profit')}>
                        <div className="adsx-hero-top">
                            <div>
                                <span className="adsx-hero-eyebrow">
                                    <TrendingUp size={13} strokeWidth={2.3} aria-hidden="true" />
                                    <span>{t('Adjusted Profit')}</span>
                                </span>
                                <div className={`adsx-hero-val ${Number(profitVal) < 0 ? 'is-loss' : Number(profitVal) > 0 ? 'is-pos' : ''}`}>
                                    {tk(profitVal)}
                                </div>
                                <div className="adsx-hero-sub">
                                    {t('Revenue − product cost − delivery − spend')}
                                    {cpoVal !== null && ` · ${t('Cost per order')}: ${tk(cpoVal)}`}
                                </div>
                            </div>
                            <RoasDial roas={roasVal} gaugePct={waterfall.roasGaugePct} />
                        </div>

                        <div className="adsx-hero-waterfall">
                            <div className="adsx-wf-head">
                                <span>{t('Revenue breakdown')}</span>
                                <span>
                                    {summary.marginPct !== null
                                        ? `${toLocaleDigits(summary.marginPct)}% ${t('Net margin')}`
                                        : t('No revenue recorded yet')}
                                </span>
                            </div>
                            <div className="adsx-wf-track" aria-hidden="true">
                                <div style={{ width: `${waterfall.cogsPct}%`, background: '#94A3B8' }} />
                                <div style={{ width: `${waterfall.deliveryPct}%`, background: '#38BDF8' }} />
                                <div style={{ width: `${waterfall.spendPct}%`, background: '#FBBF24' }} />
                                {!waterfall.isLoss && waterfall.profitPct > 0 && (
                                    <div style={{ width: `${waterfall.profitPct}%`, background: '#4ADE80' }} />
                                )}
                            </div>
                            <div className="adsx-wf-legend">
                                <div>
                                    <span>{t('Product Cost')}</span>
                                    <strong>{tk(ads?.cogs)}</strong>
                                </div>
                                <div>
                                    <span>{t('Delivery')}</span>
                                    <strong>{tk(ads?.delivery)}</strong>
                                </div>
                                <div>
                                    <span>{t('Ad Spend')}</span>
                                    <strong>{tk(spendVal)}</strong>
                                </div>
                                <div>
                                    <span>{t('Net profit')}</span>
                                    <strong style={{ color: waterfall.isLoss ? '#FCA5A5' : '#86EFAC' }}>{tk(profitVal)}</strong>
                                </div>
                            </div>
                        </div>
                    </section>

                    <div className="adsx-matrix">
                        <div className="adsx-tile">
                            <div className="adsx-tile-top">
                                <span>{t('Ad Spend')}</span>
                                <span className="adsx-tile-ic" aria-hidden="true"><Coins size={15} strokeWidth={2.2} /></span>
                            </div>
                            <div className="adsx-tile-val">{tk(spendVal)}</div>
                            <div className="adsx-tile-foot">
                                {t('Synced')} {tk(ads?.meta_spend)} + {t('recorded')} {tk(ads?.recorded_spend)}
                            </div>
                        </div>

                        <div className="adsx-tile">
                            <div className="adsx-tile-top">
                                <span>{t('Tracked Revenue')}</span>
                                <span className="adsx-tile-ic" aria-hidden="true"><BarChart3 size={15} strokeWidth={2.2} /></span>
                            </div>
                            <div className="adsx-tile-val">{tk(ads?.revenue)}</div>
                            <div className="adsx-tile-foot">{t('Orders from ads, grand total')}</div>
                        </div>

                        <div className="adsx-tile">
                            <div className="adsx-tile-top">
                                <span>{t('Orders from Ads')}</span>
                                <span className="adsx-tile-ic" aria-hidden="true"><ShoppingBag size={15} strokeWidth={2.2} /></span>
                            </div>
                            <div className="adsx-tile-val">{num(ads?.orders)}</div>
                            <div className="adsx-tile-foot">
                                {num(ads?.impressions)} {t('impressions')} · {num(ads?.clicks)} {t('clicks')}
                            </div>
                        </div>

                        <div className="adsx-tile">
                            <div className="adsx-tile-top">
                                <span>{t('True ROAS')}</span>
                                <span className="adsx-tile-ic" aria-hidden="true"><TrendingUp size={15} strokeWidth={2.2} /></span>
                            </div>
                            <div className={`adsx-tile-val ${roasVal !== null && Number(roasVal) >= 2 ? 'pos' : ''}`}>
                                {roasVal === null ? '—' : `${toLocaleDigits(Number(roasVal).toFixed(2))}x`}
                            </div>
                            <div className="adsx-tile-foot">
                                {cpoVal === null ? t('Tracked revenue / ad spend') : `${t('Cost per order')}: ${tk(cpoVal)}`}
                            </div>
                        </div>

                        <div className="adsx-tile wide">
                            <div className="adsx-tile-top">
                                <span>{t('Spend share across channels')}</span>
                                <span style={{ fontWeight: 700, color: 'var(--ink)' }}>{tk(shares.total)}</span>
                            </div>
                            <div className="adsx-mix-bar" aria-hidden="true">
                                <div style={{ width: `${shares.metaPct}%`, background: '#411550' }} />
                                <div style={{ width: `${shares.recordedPct}%`, background: '#D97706' }} />
                                <div style={{ width: `${shares.tiktokPct}%`, background: '#0F766E' }} />
                                <div style={{ width: `${shares.googlePct}%`, background: '#2563EB' }} />
                            </div>
                            <div className="adsx-mix-meta">
                                <span>Meta {toLocaleDigits(shares.metaPct)}%</span>
                                <span>{t('Recorded Spend')} {toLocaleDigits(shares.recordedPct)}%</span>
                                <span>TikTok {toLocaleDigits(shares.tiktokPct)}%</span>
                                <span>Google {toLocaleDigits(shares.googlePct)}%</span>
                            </div>
                        </div>
                    </div>
                </div>

                {/* Swipeable Channel Strip (Mobile Snap Scroll / 4-col Desktop) */}
                <div className="adsx-channel-rail">
                    <div className="adsx-ch-card">
                        <div className="adsx-ch-top">
                            <span className="adsx-ch-name">Meta</span>
                            <span className={`adsx-ch-dot ${ads?.meta?.connected ? 'on' : ''}`} aria-hidden="true" />
                        </div>
                        <div className="adsx-ch-val">{tk(ads?.meta_spend)}</div>
                        <div className="adsx-ch-sub">
                            {ads?.meta?.connected
                                ? `${ads.meta.name || ads.meta.ad_account_id} · ${ads.meta.currency || 'BDT'} ${num(ads?.meta_spend_raw)} ${t('synced')}`
                                : t('Not connected')}
                        </div>
                    </div>

                    <div className="adsx-ch-card">
                        <div className="adsx-ch-top">
                            <span className="adsx-ch-name">TikTok</span>
                            <span className={`adsx-ch-dot ${ads?.tiktok?.connected ? 'on' : ''}`} aria-hidden="true" />
                        </div>
                        <div className="adsx-ch-val">{tk(ads?.tiktok_spend)}</div>
                        <div className="adsx-ch-sub">
                            {ads?.tiktok?.connected
                                ? t('Advertiser saved — sync not live yet, record spend by hand')
                                : t('Not connected')}
                        </div>
                    </div>

                    <div className="adsx-ch-card">
                        <div className="adsx-ch-top">
                            <span className="adsx-ch-name">Google</span>
                            <span className={`adsx-ch-dot ${ads?.google?.connected ? 'on' : ''}`} aria-hidden="true" />
                        </div>
                        <div className="adsx-ch-val">{tk(ads?.google_spend)}</div>
                        <div className="adsx-ch-sub">
                            {ads?.google?.connected
                                ? t('Advertiser saved — sync not live yet, record spend by hand')
                                : t('Not connected')}
                        </div>
                    </div>

                    <div className="adsx-ch-card">
                        <div className="adsx-ch-top">
                            <span className="adsx-ch-name">{t('Recorded Spend')}</span>
                            <span className="adsx-ch-dot on" aria-hidden="true" />
                        </div>
                        <div className="adsx-ch-val">{tk(ads?.recorded_spend)}</div>
                        <div className="adsx-ch-sub">{t('Hand-recorded in Finance expenses')}</div>
                    </div>
                </div>

                {noData ? (
                    <div className="adsx-card adsx-empty">
                        <div className="adsx-empty-ic">
                            <Sparkles size={20} strokeWidth={2} aria-hidden="true" />
                        </div>
                        <b>{t('No campaign data yet')}</b>
                        <p>{t('Connect Meta and sync, or record your ad spend by hand, and this dashboard fills with real numbers.')}</p>
                        <div className="adsx-actions" style={{ justifyContent: 'center' }}>
                            <Link className="btn pri" href="/ads/meta">{t('Connect Meta Ads')}</Link>
                            <Link className="btn" href="/ads/record-spend">{t('Add spend manually')}</Link>
                            <Link className="btn" href="/ads?days=30">{t('Show last 30 days')}</Link>
                        </div>
                    </div>
                ) : (
                    <div className="adsx-card">
                        <h3>{t('Campaigns')}</h3>
                        <div className="adsx-sub">
                            {num(campaigns.length)} {t('campaigns synced from Meta')}
                            {ads?.meta?.last_sync ? ` · ${t('last sync')} ${toLocaleDigits(ads.meta.last_sync)}` : ''}
                        </div>
                        {campaigns.length === 0 ? (
                            <div className="adsx-empty" style={{ padding: '20px 12px' }}>
                                <p style={{ marginBottom: 12 }}>{t('No campaigns synced yet for this period.')}</p>
                                <button type="button" className="btn pri" disabled={syncing} onClick={handleSyncAll}>
                                    {t('Sync All')}
                                </button>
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

                                {filteredCampaigns.length === 0 ? (
                                    <div className="adsx-empty" style={{ padding: '20px 12px' }}>
                                        <p style={{ marginBottom: 0 }}>{t('No campaigns match this filter.')}</p>
                                    </div>
                                ) : (
                                    <>
                                        <div className="adsx-tbl-wrap adsx-tbl-desktop" style={{ marginBottom: 0 }}>
                                            <table className="adsx-tbl">
                                                <thead>
                                                    <tr>
                                                        <th>{t('Campaign')}</th>
                                                        <th>{t('Status')}</th>
                                                        <th>{t('Objective')}</th>
                                                        <th className="num">{t('Daily budget')}</th>
                                                        <th className="num">{t('Spend')}</th>
                                                        <th className="num">{t('Clicks')}</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    {filteredCampaigns.map((c) => {
                                                        const isAct = String(c.status || '').toUpperCase() === 'ACTIVE';
                                                        const pct = Math.min(100, Math.round((Number(c.spend || 0) / maxCampaignSpend) * 100));
                                                        return (
                                                            <tr key={c.id}>
                                                                <td>
                                                                    <div style={{ fontWeight: 600 }}>{c.name}</div>
                                                                    <div style={{ width: 120, height: 4, borderRadius: 99, background: 'var(--line)', marginTop: 6, overflow: 'hidden' }} aria-hidden="true">
                                                                        <div style={{ width: `${pct}%`, height: '100%', background: isAct ? 'var(--brand, #411550)' : '#94A3B8' }} />
                                                                    </div>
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
                                                                <td className="num">{c.daily_budget === null || c.daily_budget === undefined ? '—' : tk(c.daily_budget)}</td>
                                                                <td className="num">{c.spend === undefined ? '—' : tk(c.spend)}</td>
                                                                <td className="num">{c.clicks === undefined ? '—' : num(c.clicks)}</td>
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
                                                            <strong style={{ fontSize: 14 }}>{c.name}</strong>
                                                            <span className={`adsx-state ${isAct ? 'green' : 'amber'}`}>
                                                                {c.status || '—'}
                                                            </span>
                                                        </div>
                                                        <div className="adsx-mobile-meta">
                                                            <span>{c.objective || '—'}</span>
                                                            <span>{t('Daily budget')}: {c.daily_budget == null ? '—' : tk(c.daily_budget)}</span>
                                                            {c.spend !== undefined && <span>{t('Spend')}: {tk(c.spend)}</span>}
                                                            {c.clicks !== undefined && <span>{t('Clicks')}: {num(c.clicks)}</span>}
                                                        </div>
                                                    </div>
                                                );
                                            })}
                                        </div>
                                    </>
                                )}
                            </>
                        )}
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
