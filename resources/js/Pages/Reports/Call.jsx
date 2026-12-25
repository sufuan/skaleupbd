import React, { useMemo } from 'react';
import { Head, Link } from '@inertiajs/react';
import { PhoneCall, PhoneIncoming, ShoppingBag, Clock, ArrowUpRight, Sparkles, Info } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { Button } from '@/Components/shadcn/button';
import { Card, CardContent } from '@/Components/shadcn/card';
import { Alert, AlertDescription } from '@/Components/shadcn/alert';
import { ReportsShell, ReportBarChart, fmtNum, fmtPct } from './parts';

export default function CallReport({
    preset = 'month',
    from = '',
    to = '',
    dateBasis = 'created',
    kpis = {},
    best_slot = null,
}) {
    const total = Number(kpis.total || 0);
    const answeredPct = Math.min(100, Math.max(0, Number(kpis.answered_pct || 0)));
    const answeredCount = kpis.answered_count !== undefined && kpis.answered_count !== null
        ? Number(kpis.answered_count)
        : Math.round((total * answeredPct) / 100);
    const orders = Number(kpis.orders || 0);
    const conversionPct = answeredCount > 0 ? Math.round((orders / answeredCount) * 1000) / 10 : 0;

    const funnelItems = useMemo(() => {
        if (total <= 0) return [];
        return [
            {
                key: 'total',
                label: t('Total calls placed & received'),
                value: total,
                displayValue: fmtNum(total),
                secondary: fmtPct(100),
                tone: 'brand',
            },
            {
                key: 'answered',
                label: t('Calls answered'),
                value: answeredCount,
                displayValue: fmtNum(answeredCount),
                secondary: `${fmtPct(answeredPct)} ${t('answer rate')}`,
                tone: 'ok',
            },
            {
                key: 'orders',
                label: t('Orders confirmed from calls'),
                value: orders,
                displayValue: fmtNum(orders),
                secondary: `${fmtPct(conversionPct)} ${t('of answered')}`,
                tone: 'ok',
            },
        ];
    }, [total, answeredCount, answeredPct, orders, conversionPct]);

    return (
        <AppLayout title={t('Call report')}>
            <Head title={t('Call report')} />

            <ReportsShell
                title="Call report"
                sub="Call volume, answer rate, confirmed orders, average talk time, and best calling window."
                preset={preset}
                from={from}
                to={to}
                base="/reports/call"
                exportKey="call"
                dateBasis={dateBasis}
            >
                {/* 4 Hero KPIs */}
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3.5">
                    <Card>
                        <CardContent className="p-5 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Total calls')}</span>
                                <PhoneCall className="h-4 w-4 text-primary" />
                            </div>
                            <div className="text-2xl font-bold fin-num">{fmtNum(total)}</div>
                            <div className="text-[11px] text-muted-foreground">{t('Incoming & outgoing calls')}</div>
                        </CardContent>
                    </Card>

                    <Card className="border-emerald-500/30">
                        <CardContent className="p-5 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Answered')}</span>
                                <PhoneIncoming className="h-4 w-4 text-emerald-600" />
                            </div>
                            <div className="text-2xl font-bold fin-num fin-ok-text">{fmtPct(answeredPct)}</div>
                            <div className="text-[11px] text-muted-foreground fin-num">{fmtNum(answeredCount)} {t('connected calls')}</div>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardContent className="p-5 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Orders from calls')}</span>
                                <ShoppingBag className="h-4 w-4 text-primary" />
                            </div>
                            <div className="text-2xl font-bold fin-num">{fmtNum(orders)}</div>
                            <div className="text-[11px] text-muted-foreground fin-num">{fmtPct(conversionPct)} {t('conversion on answered')}</div>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardContent className="p-5 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Average talk time')}</span>
                                <Clock className="h-4 w-4 text-primary" />
                            </div>
                            <div className="text-2xl font-bold fin-num">{kpis.avg || '0:00'}</div>
                            <div className="text-[11px] text-muted-foreground">{t('Per connected call')}</div>
                        </CardContent>
                    </Card>
                </div>

                {best_slot && (
                    <Card className="border-primary/25 bg-secondary/35">
                        <CardContent className="p-4 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                            <div className="flex items-center gap-3">
                                <div className="flex h-9 w-9 items-center justify-center rounded-lg bg-primary/10 text-primary shrink-0">
                                    <Sparkles className="h-4 w-4" />
                                </div>
                                <div>
                                    <div className="text-xs text-muted-foreground">{t('Best time window to call customers')}</div>
                                    <div className="text-base font-bold fin-num">{best_slot}</div>
                                </div>
                            </div>
                            <Button variant="outline" size="sm" asChild className="shrink-0">
                                <Link href="/call-center/report">
                                    <span>{t('Detailed call center report')}</span>
                                    <ArrowUpRight className="h-3.5 w-3.5" />
                                </Link>
                            </Button>
                        </CardContent>
                    </Card>
                )}

                {funnelItems.length > 0 ? (
                    <ReportBarChart
                        title={t('Call-to-order funnel')}
                        subtitle={t('Directly derived from the combined Call Center evidence and call logs')}
                        items={funnelItems}
                    />
                ) : (
                    <Card>
                        <CardContent className="py-12 px-4 text-center space-y-3">
                            <div className="mx-auto flex h-11 w-11 items-center justify-center rounded-full bg-muted">
                                <PhoneCall className="h-5 w-5 text-muted-foreground" />
                            </div>
                            <div className="space-y-1">
                                <p className="text-sm font-semibold">{t('No calls recorded in this period')}</p>
                                <p className="text-xs text-muted-foreground max-w-md mx-auto">
                                    {t('Place confirmation calls from the Call Center to see performance here.')}
                                </p>
                            </div>
                            <Button size="sm" asChild>
                                <Link href="/call-center/report">{t('Open Call Center')}</Link>
                            </Button>
                        </CardContent>
                    </Card>
                )}

                <Alert>
                    <Info className="h-4 w-4" />
                    <AlertDescription>
                        {t('Combines live Call Center call evidence and legacy call logs automatically without double-counting.')}
                    </AlertDescription>
                </Alert>
            </ReportsShell>
        </AppLayout>
    );
}
