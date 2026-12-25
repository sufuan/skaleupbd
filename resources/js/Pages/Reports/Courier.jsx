import React, { useMemo } from 'react';
import { Head, Link } from '@inertiajs/react';
import { Award, Truck, ArrowUpRight, Info } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { CourierChip } from '@/Components/Delivery/CourierBadge';
import { SuccessRing, fmtInt } from '@/Pages/Orders/ui';
import { computeConnectedCourierPerformance } from '@/Pages/Delivery/deliveryHelpers';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { Button } from '@/Components/shadcn/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/Components/shadcn/card';
import { Badge } from '@/Components/shadcn/badge';
import { Alert, AlertDescription, AlertTitle } from '@/Components/shadcn/alert';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/Components/shadcn/table';
import { ReportsShell, ReportBarChart, fmtNum, fmtPct } from './parts';

export default function Courier({
    preset = 'month',
    from = '',
    to = '',
    dateBasis = 'shipped',
    word = '',
    rows = [],
    best = null,
    connectedCouriers = [],
}) {
    const perf = useMemo(
        () => computeConnectedCourierPerformance({
            reportRows: rows,
            connectedCouriers,
        }),
        [rows, connectedCouriers],
    );

    const bestName = best || perf.bestCourier;

    const chartItems = useMemo(
        () =>
            perf.rows.map((r) => ({
                key: r.key,
                label: r.courier,
                value: Number(r.successRate || 0),
                displayValue: fmtPct(r.successRate),
                secondary: `${t(':count pcs', { count: fmtInt(r.sent) })} · ${fmtPct(r.returnRate)} ${t('returned')}`,
                tone: Number(r.returnRate) <= 6 ? 'ok' : Number(r.returnRate) <= 12 ? 'brand' : 'warn',
            })),
        [perf.rows],
    );

    return (
        <AppLayout title={t('Courier Report')}>
            <Head title={t('Courier Report')} />

            <ReportsShell
                title="Courier Report"
                sub="Delivery success rate and average delivery time per connected courier. Settlement money lives in Delivery Courier Ledger."
                preset={preset}
                from={from}
                to={to}
                base="/reports/courier"
                exportKey="courier"
                dateBasis={dateBasis}
            >
                {bestName && perf.rows.length > 0 && (
                    <Alert className="border-primary/25 bg-secondary/40">
                        <Award className="h-4 w-4 text-primary" />
                        <AlertTitle>{t(word)} {t('is the best:')} {bestName}</AlertTitle>
                        <AlertDescription>
                            {t('Highest resolved delivery success rate and fastest average delivery time in this period.')}
                        </AlertDescription>
                    </Alert>
                )}

                {perf.rows.length > 0 && (
                    <ReportBarChart
                        title={t('Delivery success by courier')}
                        subtitle={t('Bars match the connected courier table below 100%')}
                        items={chartItems}
                    />
                )}

                <Card>
                    <CardHeader className="pb-3 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
                        <div>
                            <CardTitle>{t('Connected courier performance')}</CardTitle>
                            <CardDescription>
                                {t('Success rate = Delivered / (Delivered + Returned). Matches CSV and Excel exports.')}
                            </CardDescription>
                        </div>
                        <Button variant="outline" size="sm" asChild className="shrink-0">
                            <Link href="/delivery/ledger">
                                <span>{t('Courier Ledger')}</span>
                                <ArrowUpRight className="h-3.5 w-3.5" />
                            </Link>
                        </Button>
                    </CardHeader>

                    <CardContent className="p-0 sm:p-6 sm:pt-0">
                        {perf.rows.length === 0 ? (
                            <div className="py-12 px-4 text-center space-y-3">
                                <div className="mx-auto flex h-11 w-11 items-center justify-center rounded-full bg-muted">
                                    <Truck className="h-5 w-5 text-muted-foreground" />
                                </div>
                                <div className="space-y-1">
                                    <p className="text-sm font-semibold">{t('No parcel was sent in this period.')}</p>
                                    <p className="text-xs text-muted-foreground max-w-md mx-auto">
                                        {t('Book parcels via your connected couriers to track delivery success rates and speed.')}
                                    </p>
                                </div>
                                <Button size="sm" asChild>
                                    <Link href="/delivery/ready">{t('Go to Ready to Ship')}</Link>
                                </Button>
                            </div>
                        ) : (
                            <>
                                <div className="hidden md:block">
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>{t('Courier')}</TableHead>
                                                <TableHead className="text-right">{t('Sent')}</TableHead>
                                                <TableHead>{t('Resolved Success Rate')}</TableHead>
                                                <TableHead className="text-right">{t('Return Rate')}</TableHead>
                                                <TableHead className="text-right">{t('Average time')}</TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {perf.rows.map((r) => (
                                                <TableRow key={r.key}>
                                                    <TableCell>
                                                        <CourierChip name={r.courier} />
                                                    </TableCell>
                                                    <TableCell className="text-right fin-num font-semibold">
                                                        {t(':count pcs', { count: fmtInt(r.sent) })}
                                                    </TableCell>
                                                    <TableCell>
                                                        <div className="flex items-center gap-2.5">
                                                            <SuccessRing rate={r.successRate} size={36} />
                                                            <span className="text-xs text-muted-foreground fin-num">
                                                                {fmtNum(r.delivered)}/{fmtNum(r.resolvedTotal)} {t('resolved')}
                                                            </span>
                                                        </div>
                                                    </TableCell>
                                                    <TableCell className="text-right">
                                                        <Badge
                                                            variant={r.returnRate <= 6 ? 'success' : r.returnRate <= 12 ? 'warning' : 'destructive'}
                                                            className="fin-num"
                                                        >
                                                            {fmtPct(r.returnRate)}
                                                        </Badge>
                                                    </TableCell>
                                                    <TableCell className="text-right fin-num font-medium">
                                                        {r.avgDays !== null ? t(':count days', { count: toLocaleDigits(r.avgDays) }) : '-'}
                                                    </TableCell>
                                                </TableRow>
                                            ))}
                                        </TableBody>
                                    </Table>
                                </div>

                                <div className="md:hidden divide-y divide-border px-4">
                                    {perf.rows.map((r) => (
                                        <div key={r.key} className="py-3.5 space-y-2.5">
                                            <div className="flex items-center justify-between gap-2">
                                                <CourierChip name={r.courier} />
                                                <SuccessRing rate={r.successRate} size={38} />
                                            </div>
                                            <div className="grid grid-cols-3 gap-2 text-xs">
                                                <div>
                                                    <div className="text-muted-foreground">{t('Sent')}</div>
                                                    <div className="font-bold fin-num">{t(':count pcs', { count: fmtInt(r.sent) })}</div>
                                                </div>
                                                <div>
                                                    <div className="text-muted-foreground">{t('Return Rate')}</div>
                                                    <div className="font-bold fin-num">{fmtPct(r.returnRate)}</div>
                                                </div>
                                                <div>
                                                    <div className="text-muted-foreground">{t('Average time')}</div>
                                                    <div className="font-bold fin-num">
                                                        {r.avgDays !== null ? t(':count days', { count: toLocaleDigits(r.avgDays) }) : '-'}
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            </>
                        )}
                    </CardContent>
                </Card>

                <Alert>
                    <Info className="h-4 w-4" />
                    <AlertDescription>
                        {t('Parcels still in transit are counted under Sent, while Resolved Success Rate measures completed deliveries vs returns so web and export numbers always agree.')}
                    </AlertDescription>
                </Alert>
            </ReportsShell>
        </AppLayout>
    );
}
