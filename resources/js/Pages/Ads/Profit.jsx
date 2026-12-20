import AppLayout from '@/Layouts/AppLayout';
import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { computeDailyChartBars, computeProfitWaterfall, reconcileAdsSummary } from '@/lib/step13Modules';
import { TrendingUp } from 'lucide-react';
import { Days, RoasDial, Shortcuts, Stat, tk, num, useAdsAutoSync } from './shared';

export default function Profit({ data }) {
    const s = data?.summary || {};
    const rows = Array.isArray(data?.rows) ? data.rows : [];
    const [selectedBar, setSelectedBar] = useState(null);
    useAdsAutoSync(s);

    const summaryCheck = reconcileAdsSummary({
        metaSpend: s.meta_spend ?? 0,
        recordedSpend: s.recorded_spend ?? 0,
        revenue: s.revenue ?? 0,
        cogs: s.cogs ?? 0,
        delivery: s.delivery ?? 0,
        orders: s.orders ?? 0,
    });

    const waterfall = computeProfitWaterfall({
        revenue: s.revenue ?? 0,
        cogs: s.cogs ?? 0,
        delivery: s.delivery ?? 0,
        spend: s.spend ?? summaryCheck.totalSpend,
        profit: s.profit ?? summaryCheck.profit,
        roas: s.roas,
    });

    const chart = computeDailyChartBars(rows);
    const activeDay = selectedBar || chart.bars[chart.bars.length - 1] || null;
    const revTotal = Number(s.revenue || 0);

    return (
        <AppLayout>
            <Head title={t('Ad Profit')} />
            <div className="adsx-shell">
                <div className="adsx-head">
                    <div>
                        <span className="adsx-kicker">
                            <TrendingUp size={13} strokeWidth={2.4} aria-hidden="true" />
                            <span>{t('Unit Economics')}</span>
                        </span>
                        <h1>{t('Ad Profit')}</h1>
                        <p>
                            {t('Computed from real orders from ads minus product cost, delivery and ad spend — last')} {num(data?.days || 30)} {t('days')}.
                        </p>
                    </div>
                    <div className="adsx-sp">
                        <Days base="/ads/ad-profit" days={data?.days || 30} />
                    </div>
                </div>

                <Shortcuts />

                <div className="adsx-hero-panel" style={{ marginBottom: 16 }}>
                    <div className="adsx-hero-top">
                        <div>
                            <span className="adsx-hero-eyebrow">{t('Adjusted Profit')}</span>
                            <div className={`adsx-hero-val ${Number(s.profit) < 0 ? 'is-loss' : Number(s.profit) > 0 ? 'is-pos' : ''}`}>
                                {tk(s.profit)}
                            </div>
                            <div className="adsx-hero-sub">
                                {s.roas === null || s.roas === undefined
                                    ? t('No spend yet, so no ROAS')
                                    : `${t('True ROAS')} ${toLocaleDigits(Number(s.roas).toFixed(2))}x${
                                          summaryCheck.costPerOrder !== null ? ` · ${t('Cost per order')} ${tk(summaryCheck.costPerOrder)}` : ''
                                      }`}
                            </div>
                        </div>
                        <RoasDial roas={s.roas} gaugePct={waterfall.roasGaugePct} />
                    </div>
                    {revTotal > 0 && (
                        <div className="adsx-hero-waterfall">
                            <div className="adsx-wf-head">
                                <span>{t('Revenue breakdown')}</span>
                                <span>{t('How every ৳100 splits')}</span>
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
                                <div><span>{t('Product Cost')}</span><strong>৳{toLocaleDigits(waterfall.per100.cogs)}</strong></div>
                                <div><span>{t('Delivery')}</span><strong>৳{toLocaleDigits(waterfall.per100.delivery)}</strong></div>
                                <div><span>{t('Ad Spend')}</span><strong>৳{toLocaleDigits(waterfall.per100.spend)}</strong></div>
                                <div><span>{t('Net profit')}</span><strong>৳{toLocaleDigits(waterfall.per100.profit)}</strong></div>
                            </div>
                        </div>
                    )}
                </div>

                <div className="adsx-stats4">
                    <Stat label={t('Tracked Revenue')} value={tk(s.revenue)} sub={`${num(s.orders)} ${t('orders from ads')}`} />
                    <Stat label={t('Product Cost')} value={tk(s.cogs)} sub={t('Item cost on those orders')} />
                    <Stat label={t('Delivery')} value={tk(s.delivery)} sub={t('Delivery charge on those orders')} />
                    <Stat
                        label={t('Ad Spend')}
                        value={tk(s.spend)}
                        sub={`${t('Synced')} ${tk(s.meta_spend)} + ${t('recorded')} ${tk(s.recorded_spend)}`}
                    />
                </div>

                {chart.bars.length > 0 && (
                    <div className="adsx-chart-box">
                        <div className="adsx-chart-top">
                            <div>
                                <strong style={{ fontSize: 13.5, display: 'block' }}>{t('Daily Spend vs Net Profit')}</strong>
                                {activeDay && (
                                    <span style={{ fontSize: 12, color: 'var(--mut)' }}>
                                        {toLocaleDigits(activeDay.date)} · {t('Spend')}: {tk(activeDay.spend)} ·{' '}
                                        <b style={{ color: activeDay.isLoss ? '#B42318' : '#15803D' }}>{tk(activeDay.profit)}</b>
                                    </span>
                                )}
                            </div>
                            <div className="adsx-bar-legend">
                                <span><i className="adsx-swatch" style={{ background: '#F59E0B' }} /> {t('Ad spend')}</span>
                                <span><i className="adsx-swatch" style={{ background: '#16A34A' }} /> {t('Profit')}</span>
                                <span><i className="adsx-swatch" style={{ background: '#DC2626' }} /> {t('Loss')}</span>
                            </div>
                        </div>
                        <div className="adsx-chart-scroll">
                            <svg
                                className="adsx-bars-svg"
                                viewBox={`0 0 ${Math.max(480, chart.bars.length * 44)} 172`}
                                role="img"
                                aria-label={t('Daily Spend vs Net Profit')}
                            >
                                <line x1="0" y1="96" x2={Math.max(480, chart.bars.length * 44)} y2="96" stroke="currentColor" strokeOpacity="0.2" />
                                {chart.bars.map((b, idx) => {
                                    const x = idx * 44 + 12;
                                    const profitH = Math.max(4, Math.round(b.profitRatio * 74));
                                    const spendH = Math.max(3, Math.round(b.spendRatio * 74));
                                    const py = b.isLoss ? 96 : 96 - profitH;
                                    const sy = 96 - spendH;
                                    return (
                                        <g
                                            key={b.date || idx}
                                            style={{ cursor: 'pointer' }}
                                            onMouseEnter={() => setSelectedBar(b)}
                                            onClick={() => setSelectedBar(b)}
                                        >
                                            <rect x={x} y={sy} width="10" height={spendH} rx="3" fill="#F59E0B" />
                                            <rect
                                                x={x + 12}
                                                y={py}
                                                width="12"
                                                height={profitH}
                                                rx="3"
                                                fill={b.isLoss ? '#DC2626' : '#16A34A'}
                                            />
                                            <text x={x + 12} y="164" textAnchor="middle" fontSize="9.5" fill="#64748B">
                                                {toLocaleDigits(b.label)}
                                            </text>
                                        </g>
                                    );
                                })}
                            </svg>
                        </div>
                    </div>
                )}

                <div className="adsx-card">
                    <h3>{t('Day by day')}</h3>
                    <div className="adsx-sub">
                        {t('Daily spend is the synced Meta spend of that day plus any spend you added manually — the same money as the cards above, split by day.')}
                    </div>
                    {rows.length === 0 ? (
                        <div className="adsx-empty">
                            <div className="adsx-empty-ic">
                                <TrendingUp size={20} strokeWidth={2} aria-hidden="true" />
                            </div>
                            <b>{t('No ad orders or ad spend yet')}</b>
                            <p>{t('Orders from Facebook, Instagram, TikTok or a tracked link will appear here with their real profit.')}</p>
                            <Link className="btn pri" href="/ads/record-spend">{t('Add spend manually')}</Link>
                        </div>
                    ) : (
                        <>
                            <div className="adsx-tbl-wrap adsx-tbl-desktop" style={{ marginBottom: 0 }}>
                                <table className="adsx-tbl">
                                    <thead>
                                        <tr>
                                            <th>{t('Date')}</th>
                                            <th className="num">{t('Orders')}</th>
                                            <th className="num">{t('Revenue')}</th>
                                            <th className="num">{t('Product cost')}</th>
                                            <th className="num">{t('Delivery')}</th>
                                            <th className="num">{t('Ad spend')}</th>
                                            <th className="num">{t('Profit')}</th>
                                            <th className="num">{t('ROAS')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {rows.map((r) => (
                                            <tr key={r.date}>
                                                <td style={{ whiteSpace: 'nowrap', fontWeight: 600 }}>{toLocaleDigits(r.date)}</td>
                                                <td className="num">{num(r.orders)}</td>
                                                <td className="num">{tk(r.revenue)}</td>
                                                <td className="num">{tk(r.cogs)}</td>
                                                <td className="num">{tk(r.delivery)}</td>
                                                <td className="num">{tk(r.spend)}</td>
                                                <td className="num">
                                                    <b style={{ color: Number(r.profit) < 0 ? '#B42318' : '#15803D' }}>
                                                        {tk(r.profit)}
                                                    </b>
                                                </td>
                                                <td className="num">
                                                    {r.roas === null || r.roas === undefined ? '—' : `${toLocaleDigits(Number(r.roas).toFixed(2))}x`}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                            <div className="adsx-mobile-list">
                                {rows.map((r) => (
                                    <div key={r.date} className="adsx-mobile-card">
                                        <div className="adsx-mobile-top">
                                            <strong style={{ fontSize: 14 }}>{toLocaleDigits(r.date)}</strong>
                                            <b style={{ fontSize: 14.5, color: Number(r.profit) < 0 ? '#B42318' : '#15803D', fontVariantNumeric: 'tabular-nums' }}>
                                                {tk(r.profit)}
                                            </b>
                                        </div>
                                        <div className="adsx-mobile-meta">
                                            <span>{num(r.orders)} {t('orders')}</span>
                                            <span>{t('Revenue')}: {tk(r.revenue)}</span>
                                            <span>{t('Product cost')}: {tk(r.cogs)}</span>
                                            <span>{t('Delivery')}: {tk(r.delivery)}</span>
                                            <span>{t('Ad spend')}: {tk(r.spend)}</span>
                                            <span>{t('ROAS')}: {r.roas == null ? '—' : `${toLocaleDigits(Number(r.roas).toFixed(2))}x`}</span>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </>
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
