import React, { useMemo } from 'react';
import { Head, Link } from '@inertiajs/react';
import { Users, CheckCircle2, RotateCcw, CalendarCheck, ArrowUpRight, Wallet } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { cn } from '@/lib/cn';
import { t } from '@/lib/i18n';
import { reconcileEmployeeRows } from '@/lib/step12Modules';
import { Button } from '@/Components/shadcn/button';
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
    MoneyText,
    useMoneyPrecision,
    fmtNum,
    fmtPct,
} from './parts';

export default function EmployeeReport({
    preset = 'month',
    from = '',
    to = '',
    dateBasis = 'approved',
    moneyPrecision = 'whole',
    rows = [],
}) {
    const [precision, setPrecision] = useMoneyPrecision(moneyPrecision);
    const rec = useMemo(() => reconcileEmployeeRows(rows), [rows]);
    const totalSales = useMemo(() => rows.reduce((s, r) => s + Number(r.sales || 0), 0), [rows]);
    const totalDelivered = useMemo(() => rows.reduce((s, r) => s + Number(r.delivered || 0), 0), [rows]);
    const totalReturned = useMemo(() => rows.reduce((s, r) => s + Number(r.returned || 0), 0), [rows]);

    const chartItems = useMemo(
        () =>
            rows.map((r, i) => ({
                key: `${r.name}-${i}`,
                label: r.name,
                value: Number(r.processed || 0),
                displayValue: `${fmtNum(r.processed)} ${Number(r.processed) === 1 ? t('order') : t('orders')}`,
                secondary: `${fmtPct(r.delivered_pct)} ${t('delivered')} · ${fmtPct(r.return_pct)} ${t('returned')}`,
                tone: Number(r.return_pct) >= 12 ? 'warn' : 'ok',
            })),
        [rows],
    );

    return (
        <AppLayout title={t('Team report')}>
            <Head title={t('Team report')} />

            <ReportsShell
                title="Team report"
                sub="Orders handled, delivery success rate, return rate, and delivered sales for each team member."
                preset={preset}
                from={from}
                to={to}
                base="/reports/employee"
                exportKey="employee"
                dateBasis={dateBasis}
                precision={precision}
                onPrecisionChange={setPrecision}
            >
                {/* 4 Hero KPIs */}
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3.5">
                    <Card>
                        <CardContent className="p-5 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Total orders processed')}</span>
                                <Users className="h-4 w-4 text-primary" />
                            </div>
                            <div className="text-2xl font-bold fin-num">{fmtNum(rec.totalProcessed)}</div>
                            <div className="text-[11px] text-muted-foreground">{fmtNum(rows.length)} {t('active staff')}</div>
                        </CardContent>
                    </Card>

                    <Card className="border-emerald-500/30">
                        <CardContent className="p-5 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Team delivery rate')}</span>
                                <CheckCircle2 className="h-4 w-4 text-emerald-600" />
                            </div>
                            <div className="text-2xl font-bold fin-num fin-ok-text">{fmtPct(rec.avgDeliveredPct)}</div>
                            <div className="text-[11px] text-muted-foreground">{t('Weighted across staff orders')}</div>
                        </CardContent>
                    </Card>

                    <Card className="border-amber-500/30">
                        <CardContent className="p-5 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Team return rate')}</span>
                                <RotateCcw className="h-4 w-4 text-amber-600" />
                            </div>
                            <div className="text-2xl font-bold fin-num text-amber-600">{fmtPct(rec.avgReturnPct)}</div>
                            <div className="text-[11px] text-muted-foreground">{t('Returns on processed orders')}</div>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardContent className="p-5 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Delivered sales')}</span>
                                <Wallet className="h-4 w-4 text-primary" />
                            </div>
                            <div className="text-2xl font-bold">
                                <MoneyText value={totalSales} mode={precision} />
                            </div>
                            <div className="text-[11px] text-muted-foreground">{t('Confirmed & delivered by team')}</div>
                        </CardContent>
                    </Card>
                </div>

                <ReportBarChart
                    title={t('Orders processed by staff')}
                    subtitle={t('Matches the team performance table below 100%')}
                    items={chartItems}
                />

                <Card>
                    <CardHeader className="pb-3 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
                        <div>
                            <CardTitle>{t('Staff performance')}</CardTitle>
                            <CardDescription>{t('Track who confirms clean orders with high delivery and low returns')}</CardDescription>
                        </div>
                        <Button variant="outline" size="sm" asChild className="shrink-0">
                            <Link href="/hrm/attendance">
                                <CalendarCheck className="h-3.5 w-3.5" />
                                <span>{t('Attendance & payroll')}</span>
                                <ArrowUpRight className="h-3.5 w-3.5" />
                            </Link>
                        </Button>
                    </CardHeader>

                    <CardContent className="p-0 sm:p-6 sm:pt-0">
                        {rows.length === 0 ? (
                            <div className="py-12 px-4 text-center space-y-1.5">
                                <p className="text-sm font-semibold">{t('No staff order activity in this period')}</p>
                                <p className="text-xs text-muted-foreground">{t('Assign orders to team members to track delivery and return quality.')}</p>
                            </div>
                        ) : (
                            <>
                                <div className="hidden md:block">
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>{t('Staff member')}</TableHead>
                                                <TableHead className="text-right">{t('Orders processed')}</TableHead>
                                                <TableHead className="text-right">{t('Delivered')}</TableHead>
                                                <TableHead className="text-right">{t('Returned')}</TableHead>
                                                <TableHead className="text-right">{t('Delivered %')}</TableHead>
                                                <TableHead className="text-right">{t('Return %')}</TableHead>
                                                <TableHead className="text-right">{t('Delivered sales')}</TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {rows.map((r, i) => (
                                                <TableRow key={`${r.name}-${i}`}>
                                                    <TableCell className="font-semibold">{r.name}</TableCell>
                                                    <TableCell className="text-right font-semibold fin-num">{fmtNum(r.processed)}</TableCell>
                                                    <TableCell className="text-right fin-num">{fmtNum(r.delivered ?? 0)}</TableCell>
                                                    <TableCell className="text-right fin-num text-muted-foreground">{fmtNum(r.returned ?? 0)}</TableCell>
                                                    <TableCell className="text-right fin-num fin-ok-text font-medium">{fmtPct(r.delivered_pct)}</TableCell>
                                                    <TableCell className="text-right fin-num">
                                                        <Badge variant={Number(r.return_pct) >= 12 ? 'destructive' : 'secondary'} className="fin-num">
                                                            {fmtPct(r.return_pct)}
                                                        </Badge>
                                                    </TableCell>
                                                    <TableCell className="text-right font-semibold">
                                                        <MoneyText value={r.sales ?? 0} mode={precision} />
                                                    </TableCell>
                                                </TableRow>
                                            ))}
                                        </TableBody>
                                        <TableFooter>
                                            <TableRow>
                                                <TableCell className="font-bold">{t('Team total / weighted avg')}</TableCell>
                                                <TableCell className="text-right font-bold fin-num">{fmtNum(rec.totalProcessed)}</TableCell>
                                                <TableCell className="text-right font-bold fin-num">{fmtNum(totalDelivered)}</TableCell>
                                                <TableCell className="text-right font-bold fin-num">{fmtNum(totalReturned)}</TableCell>
                                                <TableCell className="text-right font-bold fin-num fin-ok-text">{fmtPct(rec.avgDeliveredPct)}</TableCell>
                                                <TableCell className="text-right font-bold fin-num">{fmtPct(rec.avgReturnPct)}</TableCell>
                                                <TableCell className="text-right font-bold">
                                                    <MoneyText value={totalSales} mode={precision} />
                                                </TableCell>
                                            </TableRow>
                                        </TableFooter>
                                    </Table>
                                </div>

                                <div className="md:hidden divide-y divide-border px-4">
                                    {rows.map((r, i) => (
                                        <div key={`${r.name}-${i}`} className="py-3 space-y-1">
                                            <div className="flex items-center justify-between gap-2">
                                                <span className="font-semibold text-sm">{r.name}</span>
                                                <span className="font-bold text-sm">
                                                    <MoneyText value={r.sales ?? 0} mode={precision} />
                                                </span>
                                            </div>
                                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                                <span className="fin-num">{fmtNum(r.processed)} {Number(r.processed) === 1 ? t('order') : t('orders')}</span>
                                                <span className="fin-num">
                                                    <span className="fin-ok-text font-medium">{t('Delivered')}: {fmtPct(r.delivered_pct)}</span>
                                                    {' · '}
                                                    <span className={cn(Number(r.return_pct) >= 12 ? 'text-destructive font-medium' : '')}>
                                                        {t('Return')}: {fmtPct(r.return_pct)}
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
