import React, { useMemo } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import {
    TrendingUp,
    TrendingDown,
    Percent,
    PackageCheck,
    ArrowUpRight,
    Info,
    Clock,
    Layers,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { cn } from '@/lib/cn';
import { t } from '@/lib/i18n';
import { resolvePlTraceLink } from '@/lib/step12Modules';
import { Button } from '@/Components/shadcn/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/Components/shadcn/card';
import { Badge } from '@/Components/shadcn/badge';
import { Alert, AlertDescription } from '@/Components/shadcn/alert';
import {
    Table,
    TableBody,
    TableCell,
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
    fmtSigned,
    fmtPct,
} from './parts';

export default function Pl({
    preset = 'month',
    from = '',
    to = '',
    dateBasis = 'delivered',
    moneyPrecision = 'whole',
    kpis = {},
    rows = [],
    tiers = [],
    monthly_trend = [],
    estimate_enabled = false,
    estimate = null,
}) {
    const [precision, setPrecision] = useMoneyPrecision(moneyPrecision);
    const profit = Number(kpis?.profit ?? 0);
    const isLoss = profit < 0;

    const toggleEstimate = () => {
        router.post('/reports/pl/estimate', { enabled: !estimate_enabled }, { preserveScroll: true });
    };

    const visibleTiers = useMemo(
        () => tiers.filter((r) => r.kind === 'subtotal' || r.kind === 'total' || Math.abs(Number(r.amount || 0)) > 0.001 || ['revenue', 'cogs', 'courier', 'ads'].includes(r.key)),
        [tiers],
    );

    const chartItems = useMemo(
        () =>
            rows.map((r, i) => ({
                key: `${r.label}-${i}`,
                label: t(r.label),
                value: Number(r.amount || 0),
                displayValue: r.total ? fmtSigned(r.amount, precision) : (Number(r.amount) < 0 ? fmtSigned(r.amount, precision) : fmt(r.amount, precision)),
                tone: r.total ? (Number(r.amount) < 0 ? 'bad' : 'ok') : (Number(r.amount) < 0 ? 'bad' : 'ok'),
                highlight: Boolean(r.total),
            })),
        [rows, precision],
    );

    const maxTrend = useMemo(
        () => Math.max(1, ...monthly_trend.map((m) => Math.max(Math.abs(Number(m.revenue || 0)), Math.abs(Number(m.profit || 0))))),
        [monthly_trend],
    );

    return (
        <AppLayout title={t('Profit & Loss')}>
            <Head title={t('Profit & Loss')} />

            <ReportsShell
                title="Profit & Loss"
                sub="Multi-tier profit statement tied 100% to Finance: delivered sales, COGS, courier/RTO, and category-wise operating expenses."
                preset={preset}
                from={from}
                to={to}
                base="/reports"
                exportKey="pl"
                dateBasis={dateBasis}
                precision={precision}
                onPrecisionChange={setPrecision}
            >
                {/* 4 Hero KPIs */}
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3.5">
                    <Link href="/reports/order">
                        <Card className="h-full transition-shadow hover:shadow-md">
                            <CardContent className="p-5 space-y-1.5">
                                <div className="flex items-center justify-between text-xs text-muted-foreground">
                                    <span>{t('Delivered sales')}</span>
                                    <PackageCheck className="h-4 w-4 text-primary" />
                                </div>
                                <div className="text-2xl font-bold">
                                    <MoneyText value={kpis.sales || 0} mode={precision} />
                                </div>
                                <div className="flex items-center gap-2 flex-wrap">
                                    <span className="text-[11px] text-muted-foreground fin-num">{fmtNum(kpis.delivered_orders ?? 0)} {Number(kpis.delivered_orders) === 1 ? t('delivered order') : t('delivered orders')}</span>
                                    <DeltaBadge pct={kpis.sales_delta_pct} />
                                </div>
                            </CardContent>
                        </Card>
                    </Link>

                    <Card className={cn(isLoss ? 'border-destructive/30 bg-destructive/5' : 'border-emerald-500/30')}>
                        <CardContent className="p-5 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{isLoss ? t('Net loss') : t('Net profit')}</span>
                                {isLoss ? <TrendingDown className="h-4 w-4 text-destructive" /> : <TrendingUp className="h-4 w-4 fin-ok-text" />}
                            </div>
                            <div className={cn('text-2xl font-bold', isLoss ? 'text-destructive' : 'fin-ok-text')}>
                                <MoneyText value={profit} mode={precision} signed />
                            </div>
                            <div className="flex items-center gap-2 flex-wrap">
                                <span className="text-[11px] text-muted-foreground">{t('Matches Finance Dashboard')}</span>
                                <DeltaBadge pct={kpis.profit_delta_pct} />
                            </div>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardContent className="p-5 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Gross profit & margin')}</span>
                                <Percent className="h-4 w-4 text-primary" />
                            </div>
                            <div className="text-2xl font-bold">
                                <MoneyText value={kpis.gross_profit || 0} mode={precision} />
                            </div>
                            <div className="text-[11px] text-muted-foreground">
                                {t('Net margin')}: <strong className={Number(kpis.margin) < 0 ? 'text-destructive' : 'text-foreground'}>{fmtPct(kpis.margin ?? 0)}</strong>
                            </div>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardContent className="p-5 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Avg profit / order')}</span>
                                <Layers className="h-4 w-4 text-primary" />
                            </div>
                            <div className={cn('text-2xl font-bold', Number(kpis.avg_profit) < 0 ? 'text-destructive' : 'fin-ok-text')}>
                                <MoneyText value={kpis.avg_profit || 0} mode={precision} signed />
                            </div>
                            <div className="text-[11px] text-muted-foreground">
                                {t('Contribution')}: <MoneyText value={kpis.contribution_margin || 0} mode={precision} />
                            </div>
                        </CardContent>
                    </Card>
                </div>

                <Alert variant="info">
                    <Info className="h-4 w-4 text-primary shrink-0 mt-0.5" />
                    <AlertDescription>
                        {t('Revenue counts Delivered orders only (Delivery Date basis). Supplier stock purchases, opening cash, and internal transfers are excluded from operating expenses.')}
                        {Number(kpis.estimated_courier_orders || 0) > 0 && ` ${t('Includes estimated courier rates on :count older orders without snapshots.', { count: fmtNum(kpis.estimated_courier_orders) })}`}
                    </AlertDescription>
                </Alert>

                {/* Multi-Tier Statement */}
                <Card>
                    <CardHeader>
                        <CardTitle>{t('Multi-tier Profit & Loss statement')}</CardTitle>
                        <CardDescription>{t('Revenue -> Product Cost -> Gross Profit -> Courier/RTO -> Contribution Margin -> Operating Expenses -> Net Profit')}</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <div className="hidden sm:block">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>{t('Line item')}</TableHead>
                                        <TableHead className="text-right">{t('Amount')}</TableHead>
                                        <TableHead className="text-right no-print">{t('Source')}</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {visibleTiers.map((r) => {
                                        const amt = Number(r.amount || 0);
                                        const isSub = r.kind === 'subtotal';
                                        const isTot = r.kind === 'total';
                                        const trace = resolvePlTraceLink(r.key || r.label);
                                        const sectionMap = {
                                            revenue: 'sales',
                                            cogs: 'profit',
                                            courier: 'courier',
                                            rto: 'orders',
                                            other_income: 'cash_in',
                                        };
                                        const ledgerSection = sectionMap[r.key] || (r.kind === 'opex' ? 'expenses' : 'sales');
                                        const ledgerQs = new URLSearchParams({
                                            section: ledgerSection,
                                            preset: preset || 'month',
                                            ...(from && to ? { from, to } : {}),
                                        }).toString();
                                        const sourceHref = `/dashboard/ledger?${ledgerQs}`;
                                        return (
                                            <TableRow
                                                key={r.key}
                                                className={cn(
                                                    isSub && 'bg-muted/50 font-semibold',
                                                    isTot && 'bg-secondary font-bold border-t-2 border-primary/30',
                                                )}
                                            >
                                                <TableCell className={cn(r.kind === 'opex' && 'pl-7 text-muted-foreground')}>
                                                    <div>
                                                        {isTot || isSub ? <strong>{t(r.label)}</strong> : t(r.label)}
                                                    </div>
                                                    {r.key === 'revenue' && Number(r.units_count || 0) > 0 && (
                                                        <div className="text-[11px] text-muted-foreground fin-num mt-0.5">
                                                            {fmtNum(r.orders_count)} {t('delivered orders')} · {fmtNum(r.units_count)} {t('pcs sold')} · {t('avg')} {fmt(r.avg_unit_amount || 0, precision)}/{t('pc')}
                                                        </div>
                                                    )}
                                                    {r.key === 'cogs' && Number(r.units_count || 0) > 0 && (
                                                        <div className="text-[11px] text-muted-foreground fin-num mt-0.5">
                                                            {fmtNum(r.units_count)} {t('pcs')} · {t('avg cost')} {fmt(r.avg_unit_amount || 0, precision)}/{t('pc')}
                                                        </div>
                                                    )}
                                                    {r.key === 'courier' && Number(r.orders_count || 0) > 0 && (
                                                        <div className="text-[11px] text-muted-foreground fin-num mt-0.5">
                                                            {fmtNum(r.orders_count)} {t('courier parcels')}
                                                        </div>
                                                    )}
                                                </TableCell>
                                                <TableCell className={cn(
                                                    'text-right font-semibold',
                                                    amt < 0 ? 'text-destructive' : (isTot || isSub || r.kind === 'in') ? 'fin-ok-text' : 'text-foreground',
                                                )}>
                                                    <MoneyText value={amt} mode={precision} signed={isTot || isSub || amt < 0} />
                                                </TableCell>
                                                <TableCell className="text-right no-print">
                                                    {isTot || isSub ? (
                                                        <Badge variant={isTot ? 'default' : 'secondary'}>
                                                            {isTot ? t('Reconciled total') : t('Subtotal')}
                                                        </Badge>
                                                    ) : (
                                                        <Link href={sourceHref} className="text-xs text-primary font-medium hover:underline inline-flex items-center gap-1" data-testid={`pl-source-${r.key}`}>
                                                            <span>{t(trace.label)}</span>
                                                            <ArrowUpRight className="h-3 w-3" />
                                                        </Link>
                                                    )}
                                                </TableCell>
                                            </TableRow>
                                        );
                                    })}
                                </TableBody>
                            </Table>
                        </div>

                        {/* Mobile Cards */}
                        <div className="sm:hidden space-y-2">
                            {visibleTiers.map((r) => {
                                const amt = Number(r.amount || 0);
                                const isTot = r.kind === 'total';
                                const isSub = r.kind === 'subtotal';
                                return (
                                    <div
                                        key={r.key}
                                        className={cn(
                                            'rounded-xl border border-border p-3 flex items-center justify-between gap-2 text-xs',
                                            isSub && 'bg-muted/60 font-semibold',
                                            isTot && 'bg-secondary border-primary/30 font-bold text-sm',
                                        )}
                                    >
                                        <span>{t(r.label)}</span>
                                        <span className={cn('font-bold', amt < 0 ? 'text-destructive' : 'fin-ok-text')}>
                                            <MoneyText value={amt} mode={precision} signed={isTot || isSub || amt < 0} />
                                        </span>
                                    </div>
                                );
                            })}
                        </div>
                    </CardContent>
                </Card>

                {/* Chart + 6-Month Trend */}
                <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                    <ReportBarChart
                        title={t('Where every taka went')}
                        subtitle={t('Matches the P&L statement above line-for-line')}
                        items={chartItems}
                    />

                    {monthly_trend.length > 0 && (
                        <Card>
                            <CardHeader className="pb-3">
                                <CardTitle>{t('6-month revenue vs profit trend')}</CardTitle>
                                <CardDescription>{t('Delivered revenue and net profit by Dhaka calendar month')}</CardDescription>
                            </CardHeader>
                            <CardContent>
                                <div className="grid grid-cols-6 gap-2 items-end h-44 pt-3">
                                    {monthly_trend.map((m) => {
                                        const revPct = m.revenue > 0 ? Math.max(6, Math.round((m.revenue / maxTrend) * 100)) : 0;
                                        const profPct = Math.abs(m.profit) > 0 ? Math.max(6, Math.round((Math.abs(m.profit) / maxTrend) * 100)) : 0;
                                        return (
                                            <div key={m.month} className="flex flex-col items-center gap-1.5 h-full">
                                                <div className="flex items-end justify-center gap-1 w-full flex-1 border-b border-border pb-1">
                                                    {revPct > 0 ? (
                                                        <div className="w-3 sm:w-4 rounded-t bg-primary" style={{ height: `${revPct}%` }} title={`${m.label} ${t('Sales')}: ${m.revenue}`} />
                                                    ) : <div className="w-3 sm:w-4" />}
                                                    {profPct > 0 ? (
                                                        <div className={cn('w-3 sm:w-4 rounded-t', m.profit < 0 ? 'bg-destructive' : 'bg-emerald-600')} style={{ height: `${profPct}%` }} title={`${m.label} ${t('Net profit')}: ${m.profit}`} />
                                                    ) : <div className="w-3 sm:w-4" />}
                                                </div>
                                                <div className="text-[10px] font-medium text-muted-foreground whitespace-nowrap">{t(m.label.split(' ')[0])}</div>
                                            </div>
                                        );
                                    })}
                                </div>
                                <div className="flex items-center justify-center gap-4 text-[11px] text-muted-foreground pt-3">
                                    <span className="inline-flex items-center gap-1.5"><span className="h-2.5 w-2.5 rounded-sm bg-primary" /> {t('Delivered sales')}</span>
                                    <span className="inline-flex items-center gap-1.5"><span className="h-2.5 w-2.5 rounded-sm bg-emerald-600" /> {t('Net profit')}</span>
                                    <span className="inline-flex items-center gap-1.5"><span className="h-2.5 w-2.5 rounded-sm bg-destructive" /> {t('Net loss')}</span>
                                </div>
                            </CardContent>
                        </Card>
                    )}
                </div>

                {/* In-Transit Estimate */}
                <Card className="no-print">
                    <CardHeader className="flex flex-row items-center justify-between gap-3 space-y-0">
                        <div>
                            <CardTitle>{t('In-transit estimate (separate from real profit)')}</CardTitle>
                            <CardDescription>
                                {t('Optional forecast for orders still on the road with couriers. Never mixed into real net profit.')}
                            </CardDescription>
                        </div>
                        <Button
                            size="sm"
                            variant={estimate_enabled ? 'default' : 'outline'}
                            role="switch"
                            aria-checked={Boolean(estimate_enabled)}
                            onClick={toggleEstimate}
                        >
                            {estimate_enabled ? t('Showing estimate') : t('Show estimate')}
                        </Button>
                    </CardHeader>
                    {estimate_enabled && estimate && (
                        <CardContent>
                            <Alert variant="info">
                                <Clock className="h-4 w-4 text-primary shrink-0 mt-0.5" />
                                <AlertDescription>
                                    <strong>
                                        {estimate.pending_orders} {t('orders on the road')} · {t('Expected extra profit')}: <MoneyText value={estimate.expected_profit} mode={precision} signed />
                                    </strong>
                                    <div className="mt-0.5">
                                        {t('Based on your recent delivery success rate of')} {estimate.delivery_rate}%. {t('Becomes real profit only after courier confirms delivery.')}
                                    </div>
                                </AlertDescription>
                            </Alert>
                        </CardContent>
                    )}
                </Card>
            </ReportsShell>
        </AppLayout>
    );
}
