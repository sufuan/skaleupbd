import React from 'react';
import { Head, Link } from '@inertiajs/react';
import { Boxes, AlertTriangle, Layers, MapPin, ArrowRight } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/Components/shadcn/card';
import { Badge } from '@/Components/shadcn/badge';
import { Alert, AlertDescription, AlertTitle } from '@/Components/shadcn/alert';
import { Button } from '@/Components/shadcn/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/Components/shadcn/table';
import { ReportsShell, MoneyText, useMoneyPrecision, fmtNum } from './parts';

export default function Valuation({
    preset = 'month',
    from = '',
    to = '',
    dateBasis = 'snapshot',
    moneyPrecision = 'whole',
    valuation = { total_value: '0.00', total_units: 0, zero_cost_count: 0, zero_cost_items: [], by_category: [], by_branch: [] },
}) {
    const [precision, setPrecision] = useMoneyPrecision(moneyPrecision);

    return (
        <AppLayout title={t('Inventory Valuation')}>
            <Head title={t('Inventory Valuation')} />

            <ReportsShell
                title="Inventory Valuation"
                sub="Exact physical stock value across simple products and variants (combos excluded to avoid double counting)."
                preset={preset}
                from={from}
                to={to}
                base="/reports/valuation"
                exportKey="valuation"
                dateBasis={dateBasis}
                hideDatePicker
                precision={precision}
                onPrecisionChange={setPrecision}
            >
                <div className="grid grid-cols-1 md:grid-cols-3 gap-3.5">
                    <Card className="border-primary/25 bg-gradient-to-br from-primary to-plum-700 text-primary-foreground">
                        <CardContent className="p-5 space-y-1">
                            <div className="flex items-center justify-between text-xs opacity-90">
                                <span>{t('Total warehouse stock value')}</span>
                                <Boxes className="h-4 w-4" />
                            </div>
                            <div className="text-2xl sm:text-3xl font-bold">
                                <MoneyText value={valuation.total_value || 0} mode={precision} className="text-primary-foreground" />
                            </div>
                            <div className="text-[11px] opacity-85">{t('Matches Finance Dashboard 100%')}</div>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardContent className="p-5 space-y-1">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Physical units in stock')}</span>
                                <Layers className="h-4 w-4 text-primary" />
                            </div>
                            <div className="text-2xl font-bold fin-num">{fmtNum(valuation.total_units)}</div>
                            <div className="text-[11px] text-muted-foreground">{t('Simple & variant units combined')}</div>
                        </CardContent>
                    </Card>

                    <Card className={valuation.zero_cost_count > 0 ? 'border-amber-500/40' : ''}>
                        <CardContent className="p-5 space-y-1">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Missing cost warnings')}</span>
                                <AlertTriangle className="h-4 w-4 fin-warn-text" />
                            </div>
                            <div className="text-2xl font-bold fin-num">{fmtNum(valuation.zero_cost_count)}</div>
                            <div className="text-[11px] text-muted-foreground">{t('Stocked SKUs with ৳0 purchase cost')}</div>
                        </CardContent>
                    </Card>
                </div>

                {valuation.zero_cost_count > 0 && (
                    <Alert variant="warning">
                        <AlertTriangle className="h-4 w-4 shrink-0 mt-0.5" />
                        <div className="space-y-2 w-full">
                            <div className="flex items-center justify-between gap-2 flex-wrap">
                                <AlertTitle>{t(':count stocked products have ৳0 cost', { count: valuation.zero_cost_count })}</AlertTitle>
                                <Button size="sm" variant="outline" asChild>
                                    <Link href="/inventory/products">
                                        <span>{t('Update costs in Inventory')}</span>
                                        <ArrowRight className="h-3.5 w-3.5" />
                                    </Link>
                                </Button>
                            </div>
                            <AlertDescription>
                                {t('These items are valued at ৳0 until you set their purchase cost. Updating their cost makes both Valuation and Profit & Loss accurate.')}
                            </AlertDescription>
                            <div className="flex flex-wrap gap-1.5 pt-1">
                                {(valuation.zero_cost_items || []).slice(0, 12).map((item, idx) => (
                                    <Badge key={idx} variant="outline">
                                        {item.name} ({fmtNum(item.stock_qty)})
                                    </Badge>
                                ))}
                            </div>
                        </div>
                    </Alert>
                )}

                <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('Valuation by category')}</CardTitle>
                            <CardDescription>{t('Stock value grouped by product category')}</CardDescription>
                        </CardHeader>
                        <CardContent>
                            {(valuation.by_category || []).length === 0 ? (
                                <p className="py-8 text-center text-sm text-muted-foreground">{t('No active stocked products found.')}</p>
                            ) : (
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>{t('Category')}</TableHead>
                                            <TableHead className="text-right">{t('Units')}</TableHead>
                                            <TableHead className="text-right">{t('Stock Value')}</TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {valuation.by_category.map((c, idx) => (
                                            <TableRow key={idx}>
                                                <TableCell className="font-medium">{c.name}</TableCell>
                                                <TableCell className="text-right fin-num">{fmtNum(c.units)}</TableCell>
                                                <TableCell className="text-right font-semibold"><MoneyText value={c.value} mode={precision} /></TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>
                            )}
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle className="flex items-center gap-2">
                                <MapPin className="h-4 w-4 text-primary" />
                                <span>{t('Valuation by branch')}</span>
                            </CardTitle>
                            <CardDescription>{t('Per-branch physical stock value when branch tracking is enabled')}</CardDescription>
                        </CardHeader>
                        <CardContent>
                            {(valuation.by_branch || []).length === 0 ? (
                                <p className="py-8 text-center text-sm text-muted-foreground">{t('Single-warehouse mode active (no multi-branch stock split).')}</p>
                            ) : (
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>{t('Branch')}</TableHead>
                                            <TableHead className="text-right">{t('Units')}</TableHead>
                                            <TableHead className="text-right">{t('Stock Value')}</TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {valuation.by_branch.map((b) => (
                                            <TableRow key={b.branch_id}>
                                                <TableCell className="font-medium">{b.name}</TableCell>
                                                <TableCell className="text-right fin-num">{fmtNum(b.units)}</TableCell>
                                                <TableCell className="text-right font-semibold"><MoneyText value={b.value} mode={precision} /></TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>
                            )}
                        </CardContent>
                    </Card>
                </div>
            </ReportsShell>
        </AppLayout>
    );
}
