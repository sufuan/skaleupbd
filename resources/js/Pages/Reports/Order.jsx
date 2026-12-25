import React, { useMemo } from 'react';
import { Head } from '@inertiajs/react';
import { ShoppingBag, CheckCircle2, RotateCcw, XCircle } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { cn } from '@/lib/cn';
import { t } from '@/lib/i18n';
import { reconcileOrderRows } from '@/lib/step12Modules';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/Components/shadcn/card';
import { Badge } from '@/Components/shadcn/badge';
import {
    Table,
    TableBody,
    TableCell,
    TableFooter,
    TableHead,
    TableHeader,
    TableRow,
} from '@/Components/shadcn/table';
import {
    ReportsShell,
    ReportBarChart,
    DeltaBadge,
    MoneyText,
    useMoneyPrecision,
    fmt,
    fmtNum,
    fmtPct,
} from './parts';

export default function OrderReport({
    preset = 'month',
    from = '',
    to = '',
    dateBasis = 'created',
    moneyPrecision = 'whole',
    kpis = {},
    comparison = {},
    rows = [],
}) {
    const [precision, setPrecision] = useMoneyPrecision(moneyPrecision);
    const rec = useMemo(() => reconcileOrderRows(rows), [rows]);

    const chartItems = useMemo(
        () =>
            rows.map((r) => ({
                key: r.source,
                label: r.source,
                value: Number(r.sales || 0),
                displayValue: fmt(r.sales, precision),
                secondary: `${fmtNum(r.orders)} ${Number(r.orders) === 1 ? t('order') : t('orders')} · ${fmtPct(r.delivered_pct)} ${t('delivered')}`,
                tone: 'brand',
            })),
        [rows, precision],
    );

    return (
        <AppLayout title={t('Order report')}>
            <Head title={t('Order report')} />

            <ReportsShell
                title="Order report"
                sub="Orders, delivery success, return rate, and delivered sales broken down by channel."
                preset={preset}
                from={from}
                to={to}
                base="/reports/order"
                exportKey="order"
                dateBasis={dateBasis}
                allowBasisToggle
                precision={precision}
                onPrecisionChange={setPrecision}
            >
                {/* 4 Hero KPIs */}
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3.5">
                    <Card>
                        <CardContent className="p-5 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Total orders')}</span>
                                <ShoppingBag className="h-4 w-4 text-primary" />
                            </div>
                            <div className="text-2xl font-bold fin-num">{fmtNum(kpis.total)}</div>
                            <div className="flex items-center gap-2 flex-wrap">
                                <span className="text-[11px] text-muted-foreground">
                                    <MoneyText value={rec.totalSales} mode={precision} /> {t('delivered sales')}
                                </span>
                                <DeltaBadge pct={comparison?.total_delta_pct ?? kpis.total_delta_pct} />
                            </div>
                        </CardContent>
                    </Card>

                    <Card className="border-emerald-500/30">
                        <CardContent className="p-5 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Delivered')}</span>
                                <CheckCircle2 className="h-4 w-4 text-emerald-600" />
                            </div>
                            <div className="text-2xl font-bold fin-num fin-ok-text">{fmtPct(kpis.delivered_pct ?? 0)}</div>
                            <div className="text-[11px] text-muted-foreground">{t('Completed deliveries')}</div>
                        </CardContent>
                    </Card>

                    <Card className="border-amber-500/30">
                        <CardContent className="p-5 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Returned (RTO)')}</span>
                                <RotateCcw className="h-4 w-4 text-amber-600" />
                            </div>
                            <div className="text-2xl font-bold fin-num text-amber-600">{fmtPct(kpis.returned_pct ?? 0)}</div>
                            <div className="text-[11px] text-muted-foreground">{t('Parcels returned by courier')}</div>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardContent className="p-5 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Cancelled')}</span>
                                <XCircle className="h-4 w-4 text-destructive" />
                            </div>
                            <div className="text-2xl font-bold fin-num text-destructive">{fmtPct(kpis.cancelled_pct ?? 0)}</div>
                            <div className="text-[11px] text-muted-foreground">{t('Cancelled before dispatch')}</div>
                        </CardContent>
                    </Card>
                </div>

                <ReportBarChart
                    title={t('Delivered sales by channel')}
                    subtitle={t('Matches the channel breakdown table below 100%')}
                    items={chartItems}
                />

                <Card>
                    <CardHeader className="pb-3">
                        <CardTitle>{t('By sales channel')}</CardTitle>
                        <CardDescription>{t('Where your orders come from and how reliably each channel delivers')}</CardDescription>
                    </CardHeader>
                    <CardContent className="p-0 sm:p-6 sm:pt-0">
                        {rows.length === 0 ? (
                            <div className="py-12 px-4 text-center space-y-1.5">
                                <p className="text-sm font-semibold">{t('No orders in this period')}</p>
                                <p className="text-xs text-muted-foreground">{t('Switch the date range above or wait for new orders to arrive.')}</p>
                            </div>
                        ) : (
                            <>
                                <div className="hidden md:block">
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>{t('Source')}</TableHead>
                                                <TableHead className="text-right">{t('Orders')}</TableHead>
                                                <TableHead className="text-right">{t('Delivered')}</TableHead>
                                                <TableHead className="text-right">{t('Returned')}</TableHead>
                                                <TableHead className="text-right">{t('Delivered %')}</TableHead>
                                                <TableHead className="text-right">{t('Returned %')}</TableHead>
                                                <TableHead className="text-right">{t('Delivered sales')}</TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {rows.map((r) => (
                                                <TableRow key={r.source}>
                                                    <TableCell className="font-semibold">{r.source}</TableCell>
                                                    <TableCell className="text-right fin-num">{fmtNum(r.orders)}</TableCell>
                                                    <TableCell className="text-right fin-num">{fmtNum(r.delivered ?? 0)}</TableCell>
                                                    <TableCell className="text-right fin-num">{fmtNum(r.returned ?? 0)}</TableCell>
                                                    <TableCell className="text-right fin-num fin-ok-text font-medium">{fmtPct(r.delivered_pct)}</TableCell>
                                                    <TableCell className="text-right fin-num">
                                                        <Badge variant={Number(r.returned_pct) >= 10 ? 'destructive' : 'secondary'} className="fin-num">
                                                            {fmtPct(r.returned_pct)}
                                                        </Badge>
                                                    </TableCell>
                                                    <TableCell className="text-right font-semibold">
                                                        <MoneyText value={r.sales} mode={precision} />
                                                    </TableCell>
                                                </TableRow>
                                            ))}
                                        </TableBody>
                                        <TableFooter>
                                            <TableRow>
                                                <TableCell className="font-bold">{t('Total')}</TableCell>
                                                <TableCell className="text-right font-bold fin-num">{fmtNum(rec.totalOrders)}</TableCell>
                                                <TableCell className="text-right font-bold fin-num">{fmtNum(rows.reduce((s, r) => s + Number(r.delivered || 0), 0))}</TableCell>
                                                <TableCell className="text-right font-bold fin-num">{fmtNum(rows.reduce((s, r) => s + Number(r.returned || 0), 0))}</TableCell>
                                                <TableCell className="text-right font-bold fin-num fin-ok-text">{fmtPct(rec.weightedDeliveredPct)}</TableCell>
                                                <TableCell className="text-right font-bold fin-num">{fmtPct(rec.weightedReturnedPct)}</TableCell>
                                                <TableCell className="text-right font-bold">
                                                    <MoneyText value={rec.totalSales} mode={precision} />
                                                </TableCell>
                                            </TableRow>
                                        </TableFooter>
                                    </Table>
                                </div>

                                <div className="md:hidden divide-y divide-border px-4">
                                    {rows.map((r) => (
                                        <div key={r.source} className="py-3 space-y-1">
                                            <div className="flex items-center justify-between gap-2">
                                                <span className="font-semibold text-sm">{r.source}</span>
                                                <span className="font-bold text-sm">
                                                    <MoneyText value={r.sales} mode={precision} />
                                                </span>
                                            </div>
                                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                                <span className="fin-num">{fmtNum(r.orders)} {Number(r.orders) === 1 ? t('order') : t('orders')}</span>
                                                <span className="fin-num">
                                                    <span className="fin-ok-text font-medium">{fmtPct(r.delivered_pct)} {t('del.')}</span>
                                                    {' · '}
                                                    <span className={cn(Number(r.returned_pct) >= 10 ? 'text-destructive font-medium' : '')}>
                                                        {fmtPct(r.returned_pct)} {t('ret.')}
                                                    </span>
                                                </span>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            </>
                        )}
                    </CardContent>
                </Card>
            </ReportsShell>
        </AppLayout>
    );
}
