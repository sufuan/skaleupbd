import React, { useMemo } from 'react';
import { Head, Link } from '@inertiajs/react';
import { Package, TrendingUp, Percent, AlertTriangle, Wallet } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { cn } from '@/lib/cn';
import { t } from '@/lib/i18n';
import { reconcileProductRows } from '@/lib/step12Modules';
import { Button } from '@/Components/shadcn/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/Components/shadcn/card';
import { Badge } from '@/Components/shadcn/badge';
import { Alert, AlertDescription, AlertTitle } from '@/Components/shadcn/alert';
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
    fmtSigned,
    fmtPct,
} from './parts';

export default function ProductReport({
    preset = 'month',
    from = '',
    to = '',
    dateBasis = 'delivered',
    moneyPrecision = 'whole',
    rows = [],
    worst = null,
    zero_cost_count = 0,
}) {
    const [precision, setPrecision] = useMoneyPrecision(moneyPrecision);
    const rec = useMemo(() => reconcileProductRows(rows), [rows]);
    const totalCost = useMemo(() => rows.reduce((s, r) => s + Number(r.cost || 0), 0), [rows]);
    const totalReturned = useMemo(() => rows.reduce((s, r) => s + Number(r.returned_qty || 0), 0), [rows]);

    const chartItems = useMemo(
        () =>
            rows.map((r) => ({
                key: r.product,
                label: r.product,
                value: Number(r.profit || 0),
                displayValue: fmtSigned(r.profit, precision),
                secondary: `${fmtPct(r.margin)} ${t('margin')} · ${fmtNum(r.qty)} ${t('sold')}`,
                tone: Number(r.profit) < 0 ? 'bad' : Number(r.margin) < 20 ? 'warn' : 'ok',
            })),
        [rows, precision],
    );

    return (
        <AppLayout title={t('Product report')}>
            <Head title={t('Product report')} />

            <ReportsShell
                title="Product report"
                sub="Delivered units, revenue, variant-aware purchase cost, gross profit, and margin per product."
                preset={preset}
                from={from}
                to={to}
                base="/reports/product"
                exportKey="product"
                dateBasis={dateBasis}
                precision={precision}
                onPrecisionChange={setPrecision}
            >
                {zero_cost_count > 0 && (
                    <Alert variant="warning">
                        <AlertTriangle className="h-4 w-4" />
                        <AlertTitle>{t('Missing purchase cost detected')}</AlertTitle>
                        <AlertDescription className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
                            <span>
                                {fmtNum(zero_cost_count)} {t('sold products have zero purchase cost set, so their gross profit looks higher than actual.')}
                            </span>
                            <Button variant="outline" size="sm" asChild className="shrink-0">
                                <Link href="/inventory/products">{t('Update product costs')}</Link>
                            </Button>
                        </AlertDescription>
                    </Alert>
                )}

                {worst && rows.length > 0 && (
                    <Alert variant="warning">
                        <AlertTriangle className="h-4 w-4" />
                        <AlertTitle>{t('Lowest margin product')}: {worst}</AlertTitle>
                        <AlertDescription>
                            {t('Review purchase cost, selling price, or return rate on this item before increasing ad spend.')}
                        </AlertDescription>
                    </Alert>
                )}

                {/* 4 Hero KPIs */}
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3.5">
                    <Card>
                        <CardContent className="p-5 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Units delivered')}</span>
                                <Package className="h-4 w-4 text-primary" />
                            </div>
                            <div className="text-2xl font-bold fin-num">{fmtNum(rec.totalQty)}</div>
                            <div className="text-[11px] text-muted-foreground">
                                {fmtNum(rows.length)} {t('products sold')}
                                {totalReturned > 0 ? ` · ${fmtNum(totalReturned)} ${t('returned')}` : ''}
                            </div>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardContent className="p-5 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Delivered revenue')}</span>
                                <Wallet className="h-4 w-4 text-primary" />
                            </div>
                            <div className="text-2xl font-bold">
                                <MoneyText value={rec.totalRevenue} mode={precision} />
                            </div>
                            <div className="text-[11px] text-muted-foreground">
                                {t('Cost')}: <MoneyText value={totalCost} mode={precision} />
                            </div>
                        </CardContent>
                    </Card>

                    <Card className={cn(rec.totalProfit < 0 ? 'border-destructive/30 bg-destructive/5' : 'border-emerald-500/30')}>
                        <CardContent className="p-5 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Gross product profit')}</span>
                                <TrendingUp className={cn('h-4 w-4', rec.totalProfit < 0 ? 'text-destructive' : 'text-emerald-600')} />
                            </div>
                            <div className={cn('text-2xl font-bold', rec.totalProfit < 0 ? 'text-destructive' : 'fin-ok-text')}>
                                <MoneyText value={rec.totalProfit} mode={precision} signed />
                            </div>
                            <div className="text-[11px] text-muted-foreground">{t('Before ads, rent & salaries')}</div>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardContent className="p-5 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Blended margin')}</span>
                                <Percent className="h-4 w-4 text-primary" />
                            </div>
                            <div className="text-2xl font-bold fin-num">{fmtPct(rec.blendedMarginPct)}</div>
                            <div className="text-[11px] text-muted-foreground">{t('Weighted across products')}</div>
                        </CardContent>
                    </Card>
                </div>

                <ReportBarChart
                    title={t('Profit by product')}
                    subtitle={t('Bars match the product profitability table below 100%')}
                    items={chartItems}
                />

                <Card>
                    <CardHeader className="pb-3">
                        <CardTitle>{t('Product profitability')}</CardTitle>
                        <CardDescription>{t('Delivered quantity, returned units, revenue, COGS, profit, and margin')}</CardDescription>
                    </CardHeader>
                    <CardContent className="p-0 sm:p-6 sm:pt-0">
                        {rows.length === 0 ? (
                            <div className="py-12 px-4 text-center space-y-1.5">
                                <p className="text-sm font-semibold">{t('No delivered products in this period')}</p>
                                <p className="text-xs text-muted-foreground">{t('Products appear here once orders are marked delivered.')}</p>
                            </div>
                        ) : (
                            <>
                                <div className="hidden md:block">
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>{t('Product')}</TableHead>
                                                <TableHead className="text-right">{t('Sold')}</TableHead>
                                                <TableHead className="text-right">{t('Returned')}</TableHead>
                                                <TableHead className="text-right">{t('Revenue')}</TableHead>
                                                <TableHead className="text-right">{t('Cost')}</TableHead>
                                                <TableHead className="text-right">{t('Profit')}</TableHead>
                                                <TableHead className="text-right">{t('Margin')}</TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {rows.map((r, i) => (
                                                <TableRow key={`${r.product}-${i}`}>
                                                    <TableCell>
                                                        <div className="flex items-center gap-2 flex-wrap">
                                                            <span className="font-semibold">{r.product}</span>
                                                            {r.missing_cost && (
                                                                <Badge variant="warning" className="text-[10px]">{t('Cost = 0')}</Badge>
                                                            )}
                                                            {worst && r.product === worst && (
                                                                <Badge variant="destructive" className="text-[10px]">{t('Lowest margin')}</Badge>
                                                            )}
                                                        </div>
                                                    </TableCell>
                                                    <TableCell className="text-right fin-num">{fmtNum(r.qty)}</TableCell>
                                                    <TableCell className="text-right fin-num text-muted-foreground">{fmtNum(r.returned_qty ?? 0)}</TableCell>
                                                    <TableCell className="text-right">
                                                        <MoneyText value={r.revenue} mode={precision} />
                                                    </TableCell>
                                                    <TableCell className="text-right text-muted-foreground">
                                                        <MoneyText value={r.cost ?? 0} mode={precision} />
                                                    </TableCell>
                                                    <TableCell className={cn('text-right font-semibold', Number(r.profit) < 0 ? 'text-destructive' : 'fin-ok-text')}>
                                                        <MoneyText value={r.profit} mode={precision} signed />
                                                    </TableCell>
                                                    <TableCell className="text-right fin-num">
                                                        <Badge variant={Number(r.margin) < 20 ? 'warning' : 'success'} className="fin-num">
                                                            {fmtPct(r.margin)}
                                                        </Badge>
                                                    </TableCell>
                                                </TableRow>
                                            ))}
                                        </TableBody>
                                        <TableFooter>
                                            <TableRow>
                                                <TableCell className="font-bold">{t('Total')}</TableCell>
                                                <TableCell className="text-right font-bold fin-num">{fmtNum(rec.totalQty)}</TableCell>
                                                <TableCell className="text-right font-bold fin-num">{fmtNum(totalReturned)}</TableCell>
                                                <TableCell className="text-right font-bold">
                                                    <MoneyText value={rec.totalRevenue} mode={precision} />
                                                </TableCell>
                                                <TableCell className="text-right font-bold">
                                                    <MoneyText value={totalCost} mode={precision} />
                                                </TableCell>
                                                <TableCell className={cn('text-right font-bold', rec.totalProfit < 0 ? 'text-destructive' : 'fin-ok-text')}>
                                                    <MoneyText value={rec.totalProfit} mode={precision} signed />
                                                </TableCell>
                                                <TableCell className="text-right font-bold fin-num">{fmtPct(rec.blendedMarginPct)}</TableCell>
                                            </TableRow>
                                        </TableFooter>
                                    </Table>
                                </div>

                                <div className="md:hidden divide-y divide-border px-4">
                                    {rows.map((r, i) => (
                                        <div key={`${r.product}-${i}`} className="py-3 space-y-1.5">
                                            <div className="flex items-start justify-between gap-2">
                                                <div className="space-y-1">
                                                    <div className="font-semibold text-sm">{r.product}</div>
                                                    <div className="flex items-center gap-1.5 flex-wrap">
                                                        {r.missing_cost && <Badge variant="warning" className="text-[10px]">{t('Cost = 0')}</Badge>}
                                                        {worst && r.product === worst && <Badge variant="destructive" className="text-[10px]">{t('Lowest margin')}</Badge>}
                                                    </div>
                                                </div>
                                                <span className={cn('font-bold text-sm shrink-0', Number(r.profit) < 0 ? 'text-destructive' : 'fin-ok-text')}>
                                                    <MoneyText value={r.profit} mode={precision} signed />
                                                </span>
                                            </div>
                                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                                <span className="fin-num">
                                                    {fmtNum(r.qty)} {t('sold')} · {t('Rev')}: <MoneyText value={r.revenue} mode={precision} />
                                                </span>
                                                <span className="fin-num font-medium">{fmtPct(r.margin)} {t('margin')}</span>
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
