import React from 'react';
import { Head, Link } from '@inertiajs/react';
import {
    Wallet,
    Package,
    Truck,
    Users,
    Receipt,
    Scale,
    ArrowLeftRight,
    TrendingUp,
    TrendingDown,
    ArrowRight,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { cn } from '@/lib/cn';
import { t } from '@/lib/i18n';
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
import { ReportsShell, MoneyText, useMoneyPrecision } from './parts';

export default function FinancialPosition({
    preset = 'month',
    from = '',
    to = '',
    dateBasis = 'cash',
    moneyPrecision = 'whole',
    position = {},
    accounts = [],
    period_cashflow = {},
    reconciliation = {},
}) {
    const [precision, setPrecision] = useMoneyPrecision(moneyPrecision);

    return (
        <AppLayout title={t('Financial Position & Cash Flow')}>
            <Head title={t('Financial Position & Cash Flow')} />

            <ReportsShell
                title="Financial Position & Cash Flow"
                sub="Complete snapshot of cash, stock value, receivables, payables, and cash flow (with internal transfers kept separate)."
                preset={preset}
                from={from}
                to={to}
                base="/reports/financial-position"
                exportKey="financial-position"
                dateBasis={dateBasis}
                precision={precision}
                onPrecisionChange={setPrecision}
            >
                {/* Hero Net Position + Assets / Liabilities */}
                <div className="grid grid-cols-1 md:grid-cols-3 gap-3.5">
                    <Card className="fin-hero-plum">
                        <CardContent className="p-5 space-y-1.5">
                            <div className="flex items-center justify-between text-xs opacity-90">
                                <span>{t('Estimated net business position')}</span>
                                <Scale className="h-4 w-4" />
                            </div>
                            <div className="text-2xl sm:text-3xl font-bold">
                                <MoneyText value={position.net_position || 0} mode={precision} className="text-white" />
                            </div>
                            <div className="text-[11px] opacity-85">
                                {t('Assets minus supplier payables & customer advances')}
                            </div>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardContent className="p-5 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Total assets (Cash + Stock + Receivables)')}</span>
                                <TrendingUp className="h-4 w-4 fin-ok-text" />
                            </div>
                            <div className="text-2xl font-bold fin-ok-text">
                                <MoneyText value={position.total_assets || 0} mode={precision} />
                            </div>
                            <div className="text-[11px] text-muted-foreground">
                                {t('Cash, bank, warehouse stock & money owed to shop')}
                            </div>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardContent className="p-5 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Total liabilities (Payables + Advances)')}</span>
                                <TrendingDown className="h-4 w-4 text-destructive" />
                            </div>
                            <div className="text-2xl font-bold text-destructive">
                                <MoneyText value={position.total_liabilities || 0} mode={precision} />
                            </div>
                            <div className="text-[11px] text-muted-foreground">
                                {t('Owed to suppliers + unfulfilled customer advances')}
                            </div>
                        </CardContent>
                    </Card>
                </div>

                {/* 6 Position Components */}
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3.5">
                    <Card>
                        <CardContent className="p-4 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Cash, bKash/Nagad & Bank')}</span>
                                <Wallet className="h-4 w-4 text-primary" />
                            </div>
                            <div className="text-xl font-bold"><MoneyText value={position.cash_total || 0} mode={precision} /></div>
                            <div className="text-[11px] text-muted-foreground">
                                {t('Cash')}: <MoneyText value={position.cash_by_type?.cash || 0} mode={precision} /> · {t('Mobile')}: <MoneyText value={position.cash_by_type?.mobile || 0} mode={precision} /> · {t('Bank')}: <MoneyText value={position.cash_by_type?.bank || 0} mode={precision} />
                            </div>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardContent className="p-4 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Inventory Valuation')}</span>
                                <Package className="h-4 w-4 text-primary" />
                            </div>
                            <div className="text-xl font-bold"><MoneyText value={position.inventory_valuation || 0} mode={precision} /></div>
                            <Link href="/reports/valuation" className="text-xs text-primary font-medium inline-flex items-center gap-1 hover:underline">
                                <span>{t('See category & branch breakdown')}</span>
                                <ArrowRight className="h-3 w-3" />
                            </Link>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardContent className="p-4 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Courier Receivable')}</span>
                                <Truck className="h-4 w-4 text-primary" />
                            </div>
                            <div className="text-xl font-bold"><MoneyText value={position.courier_receivable || 0} mode={precision} /></div>
                            <Link href="/reports/aging" className="text-xs text-primary font-medium inline-flex items-center gap-1 hover:underline">
                                <span>{t('Open Aging breakdown')}</span>
                                <ArrowRight className="h-3 w-3" />
                            </Link>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardContent className="p-4 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('POS & Customer Dues')}</span>
                                <Users className="h-4 w-4 text-primary" />
                            </div>
                            <div className="text-xl font-bold"><MoneyText value={position.pos_dues || 0} mode={precision} /></div>
                            <div className="text-[11px] text-muted-foreground">{t('Open order COD & counter credit dues')}</div>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardContent className="p-4 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Supplier Payables')}</span>
                                <Receipt className="h-4 w-4 text-destructive" />
                            </div>
                            <div className="text-xl font-bold text-destructive"><MoneyText value={position.supplier_payables || 0} mode={precision} /></div>
                            <div className="text-[11px] text-muted-foreground">{t('Unpaid supplier purchase bills')}</div>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardContent className="p-4 space-y-1.5">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Customer Advances Held')}</span>
                                <ArrowLeftRight className="h-4 w-4 text-destructive" />
                            </div>
                            <div className="text-xl font-bold text-destructive"><MoneyText value={position.customer_advances || 0} mode={precision} /></div>
                            <div className="text-[11px] text-muted-foreground">{t('Advances collected on undelivered orders')}</div>
                        </CardContent>
                    </Card>
                </div>

                {/* Period Cash Flow Summary (External vs Internal Transfers) */}
                <Card>
                    <CardHeader>
                        <CardTitle>{t('Period Cash Flow Statement')} ({from} - {to})</CardTitle>
                        <CardDescription>{t('Internal transfers between your own accounts are separated from operating Cash In and Cash Out')}</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                            <div className="rounded-xl border border-border p-3.5">
                                <div className="text-xs text-muted-foreground">{t('External cash in')}</div>
                                <div className="text-lg font-bold fin-ok-text mt-1">+<MoneyText value={period_cashflow.external_in || 0} mode={precision} /></div>
                            </div>
                            <div className="rounded-xl border border-border p-3.5">
                                <div className="text-xs text-muted-foreground">{t('External cash out')}</div>
                                <div className="text-lg font-bold text-destructive mt-1">-<MoneyText value={period_cashflow.external_out || 0} mode={precision} /></div>
                            </div>
                            <div className="rounded-xl border border-border p-3.5">
                                <div className="text-xs text-muted-foreground">{t('Net period cash flow')}</div>
                                <div className={cn('text-lg font-bold mt-1', Number(period_cashflow.net || 0) < 0 ? 'text-destructive' : 'fin-ok-text')}>
                                    <MoneyText value={period_cashflow.net || 0} mode={precision} signed />
                                </div>
                            </div>
                            <div className="rounded-xl border border-border bg-muted/40 p-3.5">
                                <div className="text-xs text-muted-foreground">{t('Internal transfers')}</div>
                                <div className="text-lg font-bold mt-1"><MoneyText value={period_cashflow.internal_transfers || 0} mode={precision} /></div>
                            </div>
                        </div>
                    </CardContent>
                </Card>

                {/* Per-Account Reconciliation Table */}
                <Card>
                    <CardHeader>
                        <CardTitle>{t('Account Reconciliation Statement')}</CardTitle>
                        <CardDescription>{t('Opening Balance + Total In - Total Out = Exact Current Balance')}</CardDescription>
                    </CardHeader>
                    <CardContent className="p-0 sm:p-6 sm:pt-0">
                        <div className="hidden md:block">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>{t('Account')}</TableHead>
                                        <TableHead>{t('Type')}</TableHead>
                                        <TableHead className="text-right">{t('Opening balance')}</TableHead>
                                        <TableHead className="text-right">{t('Total In')}</TableHead>
                                        <TableHead className="text-right">{t('Total Out')}</TableHead>
                                        <TableHead className="text-right">{t('Closing Balance')}</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {accounts.map((a) => (
                                        <TableRow key={a.id} className={!a.active ? 'opacity-60' : ''}>
                                            <TableCell className="font-medium">
                                                <Link href={`/finance/cash-flow?account=${a.id}`} className="text-primary hover:underline">
                                                    {a.name}
                                                </Link>
                                                {!a.active && <Badge variant="muted" className="ml-2">{t('Inactive')}</Badge>}
                                            </TableCell>
                                            <TableCell className="text-xs capitalize text-muted-foreground">{t(a.type)}</TableCell>
                                            <TableCell className="text-right"><MoneyText value={a.opening} mode={precision} /></TableCell>
                                            <TableCell className="text-right fin-ok-text">+<MoneyText value={a.in} mode={precision} /></TableCell>
                                            <TableCell className="text-right text-destructive">-<MoneyText value={a.out} mode={precision} /></TableCell>
                                            <TableCell className="text-right font-bold"><MoneyText value={a.balance} mode={precision} /></TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                                <TableFooter>
                                    <TableRow>
                                        <TableCell colSpan={2}>{t('All active accounts total')}</TableCell>
                                        <TableCell className="text-right"><MoneyText value={reconciliation.opening || 0} mode={precision} /></TableCell>
                                        <TableCell className="text-right fin-ok-text">+<MoneyText value={reconciliation.total_in || 0} mode={precision} /></TableCell>
                                        <TableCell className="text-right text-destructive">-<MoneyText value={reconciliation.total_out || 0} mode={precision} /></TableCell>
                                        <TableCell className="text-right"><MoneyText value={reconciliation.closing || 0} mode={precision} /></TableCell>
                                    </TableRow>
                                </TableFooter>
                            </Table>
                        </div>

                        <div className="md:hidden divide-y divide-border px-4">
                            {accounts.map((a) => (
                                <div key={a.id} className={cn('py-3 space-y-1.5', !a.active && 'opacity-60')}>
                                    <div className="flex items-center justify-between gap-2">
                                        <Link href={`/finance/cash-flow?account=${a.id}`} className="font-semibold text-sm text-primary hover:underline">
                                            {a.name}
                                        </Link>
                                        <span className="font-bold text-sm"><MoneyText value={a.balance} mode={precision} /></span>
                                    </div>
                                    <div className="flex items-center justify-between gap-2 text-xs text-muted-foreground">
                                        <span>{t('Opening balance')}: <MoneyText value={a.opening} mode={precision} /></span>
                                        <span className="flex items-center gap-2">
                                            <span className="fin-ok-text">+<MoneyText value={a.in} mode={precision} /></span>
                                            <span className="text-destructive">-<MoneyText value={a.out} mode={precision} /></span>
                                        </span>
                                    </div>
                                </div>
                            ))}
                            <div className="py-3 bg-muted/40 rounded-lg px-3 my-2 space-y-1">
                                <div className="flex items-center justify-between text-xs font-bold">
                                    <span>{t('All active accounts total')}</span>
                                    <MoneyText value={reconciliation.closing || 0} mode={precision} />
                                </div>
                                <div className="flex items-center justify-between text-[11px] text-muted-foreground">
                                    <span>{t('Opening balance')}: <MoneyText value={reconciliation.opening || 0} mode={precision} /></span>
                                    <span className="flex items-center gap-2">
                                        <span className="fin-ok-text">+<MoneyText value={reconciliation.total_in || 0} mode={precision} /></span>
                                        <span className="text-destructive">-<MoneyText value={reconciliation.total_out || 0} mode={precision} /></span>
                                    </span>
                                </div>
                            </div>
                        </div>
                    </CardContent>
                </Card>
            </ReportsShell>
        </AppLayout>
    );
}
