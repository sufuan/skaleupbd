import React, { useMemo } from 'react';
import { Head, Link } from '@inertiajs/react';
import { PhoneCall, PhoneIncoming, ShoppingBag, Clock, ArrowRight, Sparkles } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { RepHead, ReportBarChart, fmtNum } from './parts';

export default function CallReport({ preset = 'month', kpis = {}, best_slot }) {
    const total = Number(kpis.total || 0);
    const answeredPct = Math.min(100, Math.max(0, Number(kpis.answered_pct || 0)));
    const answeredEst = Math.round((total * answeredPct) / 100);
    const orders = Number(kpis.orders || 0);
    const conversionPct = answeredEst > 0 ? Math.round((orders / answeredEst) * 1000) / 10 : 0;

    const funnelItems = useMemo(() => {
        if (total <= 0) return [];
        return [
            {
                key: 'total',
                label: t('Total calls placed & received'),
                value: total,
                displayValue: fmtNum(total),
                secondary: '100%',
                tone: 'brand',
            },
            {
                key: 'answered',
                label: t('Calls answered'),
                value: answeredEst,
                displayValue: fmtNum(answeredEst),
                secondary: `${answeredPct}% ${t('answer rate')}`,
                tone: 'ok',
            },
            {
                key: 'orders',
                label: t('Orders confirmed from calls'),
                value: orders,
                displayValue: fmtNum(orders),
                secondary: `${conversionPct}% ${t('of answered')}`,
                tone: 'ok',
            },
        ];
    }, [total, answeredEst, answeredPct, orders, conversionPct]);

    return (
        <AppLayout title={t('Call report')}>
            <Head title={t('Call report')} />

            <div className="fin-page">
                <RepHead
                    title="Call report"
                    sub="Call volume, answer rate, confirmed orders, average talk time, and best calling window."
                    preset={preset}
                    base="/reports/call"
                    exportKey="call"
                />

                <section className="fin-kpi-grid">
                    <div className="card fin-kpi-card">
                        <div className="fin-kpi-top">
                            <span className="fin-kpi-label">{t('Total calls')}</span>
                            <PhoneCall size={17} strokeWidth={2} />
                        </div>
                        <div className="fin-kpi-val">{fmtNum(total)}</div>
                        <div className="fin-kpi-meta">{t('Incoming & outgoing calls')}</div>
                    </div>

                    <div className="card fin-kpi-card tone-ok">
                        <div className="fin-kpi-top">
                            <span className="fin-kpi-label">{t('Answered')}</span>
                            <PhoneIncoming size={17} strokeWidth={2} />
                        </div>
                        <div className="fin-kpi-val pos">{answeredPct}%</div>
                        <div className="fin-kpi-meta">~{fmtNum(answeredEst)} {t('connected calls')}</div>
                    </div>

                    <div className="card fin-kpi-card">
                        <div className="fin-kpi-top">
                            <span className="fin-kpi-label">{t('Orders from calls')}</span>
                            <ShoppingBag size={17} strokeWidth={2} />
                        </div>
                        <div className="fin-kpi-val">{fmtNum(orders)}</div>
                        <div className="fin-kpi-meta">{conversionPct}% {t('conversion on answered')}</div>
                    </div>

                    <div className="card fin-kpi-card">
                        <div className="fin-kpi-top">
                            <span className="fin-kpi-label">{t('Average talk time')}</span>
                            <Clock size={17} strokeWidth={2} />
                        </div>
                        <div className="fin-kpi-val">{kpis.avg || '0s'}</div>
                        <div className="fin-kpi-meta">{t('Per connected call')}</div>
                    </div>
                </section>

                {best_slot && (
                    <div className="card fin-card rep-best-slot">
                        <div className="rep-best-left">
                            <Sparkles size={18} strokeWidth={2} aria-hidden="true" />
                            <div>
                                <div className="muted">{t('Best time window to call customers')}</div>
                                <strong>{best_slot}</strong>
                            </div>
                        </div>
                        <Link href="/call-center/report" className="btn ghost sm no-print">
                            <span>{t('Detailed call center report')}</span>
                            <ArrowRight size={13} />
                        </Link>
                    </div>
                )}

                {funnelItems.length > 0 ? (
                    <ReportBarChart
                        title={t('Call-to-order funnel')}
                        subtitle={t('Directly derived from the call summary figures above')}
                        items={funnelItems}
                    />
                ) : (
                    <section className="card fin-card">
                        <div className="fin-empty">
                            <h4>{t('No calls recorded in this period')}</h4>
                            <p className="muted">{t('Place confirmation calls from the Call Center to see performance here.')}</p>
                            <Link href="/call-center/report" className="btn ghost sm">
                                {t('Open Call Center')}
                            </Link>
                        </div>
                    </section>
                )}
            </div>
        </AppLayout>
    );
}
