import React, { useMemo } from 'react';
import { Head, Link } from '@inertiajs/react';
import { Users, UserPlus, Repeat, Wallet, ArrowUpRight } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { Button } from '@/Components/shadcn/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/Components/shadcn/card';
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
    fmt,
    fmtNum,
    fmtPct,
} from './parts';

export default function CustomerReport({
    preset = 'month',
    from = '',
    to = '',
    dateBasis = 'created',
    moneyPrecision = 'whole',
    kpis = {},
    rows = [],
}) {
    const [precision, setPrecision] = useMoneyPrecision(moneyPrecision);

    const chartItems = useMemo(
        () =>
            rows.slice(0, 12).map((r, i) => ({
                key: `${r.name}-${i}`,
                label: r.name,
                value: Number(r.spent || 0),
                displayValue: fmt(r.spent, precision),
                secondary: `${fmtNum(r.orders)} ${Number(r.orders) === 1 ? t('order') : t('orders')}`,
                tone: 'brand',
            })),
        [rows, precision],
    );

    const topSpentSum = useMemo(() => rows.reduce((s, r) => s + Number(r.spent || 0), 0), [rows]);
    const topOrdersSum = useMemo(() => rows.reduce((s, r) => s + Number(r.orders || 0), 0), [rows]);
    const topDeliveredSum = useMemo(
        () => rows.reduce((s, r) => s + Number(r.delivered_orders ?? r.orders ?? 0), 0),
        [rows],
    );

    return (
        <AppLayout title={t('Customer report')}>
            <Head title={t('Customer report')} />

            <ReportsShell
                title="Customer report"
                sub="Active buyers, first-time vs repeat customers, average delivered order value, and top spenders."
                preset={preset}
                from={from}
                to={to}
                base="/reports/customer"
                exportKey="customer"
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
                                <span>{t('Total customers')}</span>
                                <Users className="h-4 w-4 text-primary" />
                            </div>
                            <div className="text-2xl font-bold fin-num">{fmtNum(kpis.total)}</div>
                            <div className="text-[11px] text-muted-foreground">{t('Unique buyers in period')}</div>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardContent className="p-5 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('New customers')}</span>
                                <UserPlus className="h-4 w-4 text-primary" />
                            </div>
                            <div className="text-2xl font-bold fin-num">{fmtNum(kpis.new)}</div>
                            <div className="text-[11px] text-muted-foreground">{t('First-time orders')}</div>
                        </CardContent>
                    </Card>

                    <Card className="border-emerald-500/30">
                        <CardContent className="p-5 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Repeat buyers')}</span>
                                <Repeat className="h-4 w-4 text-emerald-600" />
                            </div>
                            <div className="text-2xl font-bold fin-num fin-ok-text">{fmtPct(kpis.repeat_pct ?? 0)}</div>
                            <div className="text-[11px] text-muted-foreground">{t('Customers who came back')}</div>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardContent className="p-5 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Average order value')}</span>
                                <Wallet className="h-4 w-4 text-primary" />
                            </div>
                            <div className="text-2xl font-bold">
                                <MoneyText value={kpis.avg_value || 0} mode={precision} />
                            </div>
                            <div className="text-[11px] text-muted-foreground">{t('Per delivered order')}</div>
                        </CardContent>
                    </Card>
                </div>

                <ReportBarChart
                    title={t('Top customers by spend')}
                    subtitle={t('Delivered spend matching the top customers table below')}
                    items={chartItems}
                />

                <Card>
                    <CardHeader className="pb-3 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
                        <div>
                            <CardTitle>{t('Top customers')}</CardTitle>
                            <CardDescription>{t('Your highest-value buyers in this period (ranked by delivered spend)')}</CardDescription>
                        </div>
                        <Button variant="outline" size="sm" asChild className="shrink-0">
                            <Link href="/customers">
                                <span>{t('All customers')}</span>
                                <ArrowUpRight className="h-3.5 w-3.5" />
                            </Link>
                        </Button>
                    </CardHeader>

                    <CardContent className="p-0 sm:p-6 sm:pt-0">
                        {rows.length === 0 ? (
                            <div className="py-12 px-4 text-center space-y-1.5">
                                <p className="text-sm font-semibold">{t('No customer purchases in this period')}</p>
                                <p className="text-xs text-muted-foreground">{t('Top customers appear here once orders are completed.')}</p>
                            </div>
                        ) : (
                            <>
                                <div className="hidden md:block">
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>{t('Customer')}</TableHead>
                                                <TableHead className="text-right">{t('Orders')}</TableHead>
                                                <TableHead className="text-right">{t('Delivered')}</TableHead>
                                                <TableHead className="text-right">{t('Total spent')}</TableHead>
                                                <TableHead className="text-right">{t('Avg / delivered order')}</TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {rows.map((r, i) => {
                                                const delCount = Number(r.delivered_orders ?? r.orders ?? 0);
                                                return (
                                                    <TableRow key={`${r.name}-${i}`}>
                                                        <TableCell>
                                                            <div className="font-semibold">{r.name}</div>
                                                            {r.phone && <div className="text-[11px] text-muted-foreground fin-num">{r.phone}</div>}
                                                        </TableCell>
                                                        <TableCell className="text-right fin-num">{fmtNum(r.orders)}</TableCell>
                                                        <TableCell className="text-right fin-num">{fmtNum(delCount)}</TableCell>
                                                        <TableCell className="text-right font-semibold">
                                                            <MoneyText value={r.spent} mode={precision} />
                                                        </TableCell>
                                                        <TableCell className="text-right text-muted-foreground">
                                                            <MoneyText value={delCount > 0 ? Number(r.spent || 0) / delCount : 0} mode={precision} />
                                                        </TableCell>
                                                    </TableRow>
                                                );
                                            })}
                                        </TableBody>
                                        <TableFooter>
                                            <TableRow>
                                                <TableCell className="font-bold">{t('Top customers subtotal')}</TableCell>
                                                <TableCell className="text-right font-bold fin-num">{fmtNum(topOrdersSum)}</TableCell>
                                                <TableCell className="text-right font-bold fin-num">{fmtNum(topDeliveredSum)}</TableCell>
                                                <TableCell className="text-right font-bold">
                                                    <MoneyText value={topSpentSum} mode={precision} />
                                                </TableCell>
                                                <TableCell className="text-right font-bold">
                                                    <MoneyText value={topDeliveredSum > 0 ? topSpentSum / topDeliveredSum : 0} mode={precision} />
                                                </TableCell>
                                            </TableRow>
                                        </TableFooter>
                                    </Table>
                                </div>

                                <div className="md:hidden divide-y divide-border px-4">
                                    {rows.map((r, i) => {
                                        const delCount = Number(r.delivered_orders ?? r.orders ?? 0);
                                        return (
                                            <div key={`${r.name}-${i}`} className="py-3 space-y-1">
                                                <div className="flex items-center justify-between gap-2">
                                                    <div>
                                                        <div className="font-semibold text-sm">{r.name}</div>
                                                        {r.phone && <div className="text-[11px] text-muted-foreground fin-num">{r.phone}</div>}
                                                    </div>
                                                    <span className="font-bold text-sm">
                                                        <MoneyText value={r.spent} mode={precision} />
                                                    </span>
                                                </div>
                                                <div className="flex items-center justify-between text-xs text-muted-foreground">
                                                    <span className="fin-num">{fmtNum(r.orders)} {Number(r.orders) === 1 ? t('order') : t('orders')} ({fmtNum(delCount)} {t('del.')})</span>
                                                    <span>
                                                        {t('Avg')}: <MoneyText value={delCount > 0 ? Number(r.spent || 0) / delCount : 0} mode={precision} />
                                                    </span>
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>
                            </>
                        )}
                    </CardContent>
                </Card>
            </ReportsShell>
        </AppLayout>
    );
}
