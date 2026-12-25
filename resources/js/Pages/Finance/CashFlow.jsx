import React, { useMemo, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import {
    Lock,
    CalendarDays,
    RotateCcw,
    TrendingUp,
    TrendingDown,
    ArrowUpDown,
    ArrowLeftRight,
    Ban,
    FileText,
    Search,
    ExternalLink,
    ShieldCheck,
    Scale,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { cn } from '@/lib/cn';
import { t } from '@/lib/i18n';
import { normalizeTransactionList, reconcileCashFlowDays } from '@/lib/step12Modules';
import { Button } from '@/Components/shadcn/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/Components/shadcn/card';
import { Input } from '@/Components/shadcn/input';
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
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/Components/shadcn/select';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/Components/shadcn/dialog';
import FinanceShell, {
    CancelImpactDialog,
    HelpTip,
    MoneyText,
    QuickActionButtons,
    SourceBadge,
    useMoneyPrecision,
} from './FinanceShell';
import EntrySheet from './EntrySheet';

const SOURCE_OPTIONS = [
    { v: 'manual', label: 'Manual entry' },
    { v: 'order', label: 'Order' },
    { v: 'pos', label: 'POS Sale' },
    { v: 'courier', label: 'Courier Settlement' },
    { v: 'supplier', label: 'Supplier Payment' },
    { v: 'payroll', label: 'Staff Salary' },
    { v: 'ads', label: 'Ad Spend' },
    { v: 'warranty', label: 'Warranty Refund' },
];

export default function FinanceCashFlow({
    tab = 'ledger',
    days = [],
    internalTransfers7d = 0,
    reconciliation = null,
    list = [],
    filters = {},
    accounts = [],
    categories = [],
    recentCategoryIds = [],
    courierMethods = [],
    closedThrough = null,
    moneyPrecision = 'whole',
    canSee = true,
}) {
    const [precision, setPrecision] = useMoneyPrecision(moneyPrecision);
    const [sheetState, setSheetState] = useState({ open: false, kind: 'expense', quick: false });
    const [cancelTxn, setCancelTxn] = useState(null);
    const [closeMonthOpen, setCloseMonthOpen] = useState(false);
    const [searchText, setSearchText] = useState(filters?.q || '');
    const [fromDate, setFromDate] = useState(filters?.from || '');
    const [toDate, setToDate] = useState(filters?.to || '');

    const activeTab = tab === 'activity' ? 'activity' : 'ledger';
    const rows = useMemo(() => normalizeTransactionList(list), [list]);

    // Step 3.5: Chronological order (oldest -> newest, left to right) for chart & daily summary
    const chronologicalDays = useMemo(() => [...days].reverse(), [days]);
    const daysSummary = useMemo(() => reconcileCashFlowDays(chronologicalDays), [chronologicalDays]);

    const go = (extra = {}) => {
        router.get('/finance/cash-flow', {
            tab: activeTab,
            account: filters.account || '',
            category: filters.category || '',
            direction: filters.direction || '',
            source: filters.source || '',
            from: fromDate || '',
            to: toDate || '',
            q: searchText || '',
            ...extra,
        }, { preserveScroll: true });
    };

    const hasActiveFilters = Boolean(
        filters?.account || filters?.category || filters?.direction || filters?.source || filters?.from || filters?.to || filters?.q,
    );

    const confirmCancel = (x) => {
        router.post(`/finance/transactions/${x.id}/void`, {}, {
            preserveScroll: true,
            onSuccess: () => setCancelTxn(null),
        });
    };

    const confirmCloseMonth = () => {
        router.post('/finance/close-month', {}, {
            preserveScroll: true,
            onSuccess: () => setCloseMonthOpen(false),
        });
    };

    const showingRunning = Boolean(filters?.account && canSee);

    return (
        <AppLayout title={t('Cash Flow')}>
            <Head title={t('Cash Flow')} />

            <FinanceShell
                title={t('Cash Flow')}
                subtitle={t('Real cash coming in vs going out (excluding internal transfers), plus complete account-by-account history.')}
                activeNav="cash-flow"
                precision={precision}
                onPrecisionChange={setPrecision}
                canSee={canSee}
                actions={
                    <QuickActionButtons
                        onOpen={(kind, quick) => setSheetState({ open: true, kind, quick })}
                    />
                }
            >
                {/* View Tabs + Month Lock */}
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex items-center gap-1.5">
                        <Button
                            size="sm"
                            variant={activeTab === 'ledger' ? 'default' : 'outline'}
                            onClick={() => go({ tab: 'ledger' })}
                        >
                            <FileText className="h-3.5 w-3.5" />
                            <span>{t('Transaction history')}</span>
                        </Button>
                        {canSee && (
                            <Button
                                size="sm"
                                variant={activeTab === 'activity' ? 'default' : 'outline'}
                                onClick={() => go({ tab: 'activity' })}
                            >
                                <CalendarDays className="h-3.5 w-3.5" />
                                <span>{t('7-day summary')}</span>
                            </Button>
                        )}
                    </div>

                    {canSee && (
                        <div className="flex items-center gap-2 flex-wrap">
                            {closedThrough && (
                                <Badge variant="success">
                                    <Lock className="h-3 w-3" />
                                    <span>{t('Closed through')} {closedThrough}</span>
                                </Badge>
                            )}
                            <Button size="sm" variant="outline" onClick={() => setCloseMonthOpen(true)}>
                                <Lock className="h-3.5 w-3.5" />
                                <span>{t('Close previous month')}</span>
                            </Button>
                            <HelpTip title={t('Close previous month')}>
                                {t('Locking a completed month prevents accidental edits or deletions to past records so your monthly accounts stay trustworthy.')}
                            </HelpTip>
                        </div>
                    )}
                </div>

                {!canSee && (
                    <Alert variant="info">
                        <ShieldCheck className="h-5 w-5 text-primary shrink-0 mt-0.5" />
                        <div>
                            <AlertTitle>{t('Showing your own recorded entries only')}</AlertTitle>
                            <AlertDescription>
                                {t('7-day cash totals, running balances, and month close controls belong to the shop owner.')}
                            </AlertDescription>
                        </div>
                    </Alert>
                )}

                {/* 7-Day Cash In / Out / Net + Internal Transfers Separate Line + Chronological Chart */}
                {canSee && chronologicalDays.length > 0 && (
                    <div className="space-y-4">
                        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3.5">
                            <Card>
                                <CardContent className="p-4 space-y-1">
                                    <div className="flex items-center justify-between text-xs text-muted-foreground">
                                        <span>{t('7-day cash in')}</span>
                                        <TrendingUp className="h-4 w-4 fin-ok-text" />
                                    </div>
                                    <div className="text-xl font-bold fin-ok-text">
                                        +<MoneyText value={daysSummary.totalIn} mode={precision} />
                                    </div>
                                    <div className="text-[11px] text-muted-foreground">{t('External inflows only')}</div>
                                </CardContent>
                            </Card>

                            <Card>
                                <CardContent className="p-4 space-y-1">
                                    <div className="flex items-center justify-between text-xs text-muted-foreground">
                                        <span>{t('7-day cash out')}</span>
                                        <TrendingDown className="h-4 w-4 text-destructive" />
                                    </div>
                                    <div className="text-xl font-bold text-destructive">
                                        -<MoneyText value={daysSummary.totalOut} mode={precision} />
                                    </div>
                                    <div className="text-[11px] text-muted-foreground">{t('Expenses, payroll & supplier payments')}</div>
                                </CardContent>
                            </Card>

                            <Card>
                                <CardContent className="p-4 space-y-1">
                                    <div className="flex items-center justify-between text-xs text-muted-foreground">
                                        <span>{t('7-day net cash flow')}</span>
                                        <ArrowUpDown className="h-4 w-4 text-primary" />
                                    </div>
                                    <div className={cn('text-xl font-bold', daysSummary.totalNet < 0 ? 'text-destructive' : 'fin-ok-text')}>
                                        <MoneyText value={daysSummary.totalNet} mode={precision} signed />
                                    </div>
                                    <div className="text-[11px] text-muted-foreground">{t('Cash in minus cash out')}</div>
                                </CardContent>
                            </Card>

                            <Card className="bg-muted/30">
                                <CardContent className="p-4 space-y-1">
                                    <div className="flex items-center justify-between text-xs text-muted-foreground">
                                        <span>{t('Internal transfers (7d)')}</span>
                                        <ArrowLeftRight className="h-4 w-4 text-primary" />
                                    </div>
                                    <div className="text-xl font-bold text-foreground">
                                        <MoneyText value={internalTransfers7d || 0} mode={precision} />
                                    </div>
                                    <div className="text-[11px] text-muted-foreground">{t('Moved between own accounts (excluded from in/out)')}</div>
                                </CardContent>
                            </Card>
                        </div>

                        {/* Chronological Bar Chart (Oldest -> Newest, ZERO bars on ৳0 days!) */}
                        <Card>
                            <CardHeader className="flex flex-row items-center justify-between gap-2 space-y-0 pb-3">
                                <div>
                                    <CardTitle>{t('7-day cash in vs cash out (oldest to newest)')}</CardTitle>
                                    <CardDescription>{t('Internal transfers are kept out so real money movement stays clear')}</CardDescription>
                                </div>
                                <div className="flex items-center gap-3 text-xs text-muted-foreground">
                                    <span className="inline-flex items-center gap-1.5">
                                        <span className="h-2.5 w-2.5 rounded-sm bg-emerald-600" />
                                        {t('Cash in')}
                                    </span>
                                    <span className="inline-flex items-center gap-1.5">
                                        <span className="h-2.5 w-2.5 rounded-sm bg-primary" />
                                        {t('Cash out')}
                                    </span>
                                </div>
                            </CardHeader>
                            <CardContent>
                                <div className="grid grid-cols-7 gap-2 items-end h-44 pt-4" role="img" aria-label={t('7-day cash in versus cash out chart')}>
                                    {chronologicalDays.map((d) => {
                                        const inVal = Number(d.in || 0);
                                        const outVal = Number(d.out || 0);
                                        // Step 3.5: ZERO bar height for zero days (never fake 4% bars!)
                                        const inPct = inVal > 0 && daysSummary.maxBar > 0 ? Math.max(6, Math.round((inVal / daysSummary.maxBar) * 100)) : 0;
                                        const outPct = outVal > 0 && daysSummary.maxBar > 0 ? Math.max(6, Math.round((outVal / daysSummary.maxBar) * 100)) : 0;
                                        return (
                                            <div key={d.date} className="flex flex-col items-center gap-1.5 h-full">
                                                <div className="flex items-end justify-center gap-1 w-full flex-1 border-b border-border pb-1">
                                                    {inPct > 0 ? (
                                                        <div
                                                            className="w-3 sm:w-5 rounded-t bg-emerald-600 transition-all"
                                                            style={{ height: `${inPct}%` }}
                                                            title={`${d.label} ${t('Cash in')}: ${inVal}`}
                                                        />
                                                    ) : (
                                                        <div className="w-3 sm:w-5" />
                                                    )}
                                                    {outPct > 0 ? (
                                                        <div
                                                            className="w-3 sm:w-5 rounded-t bg-primary transition-all"
                                                            style={{ height: `${outPct}%` }}
                                                            title={`${d.label} ${t('Cash out')}: ${outVal}`}
                                                        />
                                                    ) : (
                                                        <div className="w-3 sm:w-5" />
                                                    )}
                                                </div>
                                                <div className="text-[11px] font-medium text-muted-foreground whitespace-nowrap">{d.label}</div>
                                            </div>
                                        );
                                    })}
                                </div>
                            </CardContent>
                        </Card>

                        {/* Reconciliation Summary Strip: Opening + In - Out = Closing */}
                        {reconciliation && (
                            <Card className="border-primary/20 bg-secondary/35">
                                <CardContent className="p-4 flex flex-col md:flex-row md:items-center md:justify-between gap-3">
                                    <div className="flex items-center gap-2">
                                        <Scale className="h-4 w-4 text-primary shrink-0" />
                                        <div>
                                            <div className="text-xs font-bold text-foreground">
                                                {t('Balance verification')}: {reconciliation.scope}
                                            </div>
                                            <div className="text-[11px] text-muted-foreground">
                                                {t('Opening balance + Total in - Total out = Current closing balance')}
                                            </div>
                                        </div>
                                    </div>
                                    <div className="flex flex-wrap items-center gap-2 text-xs fin-num">
                                        <span className="rounded-md bg-card border border-border px-2.5 py-1">
                                            {t('Opening')}: <strong><MoneyText value={reconciliation.opening} mode={precision} /></strong>
                                        </span>
                                        <span className="text-muted-foreground">+</span>
                                        <span className="rounded-md bg-card border border-border px-2.5 py-1 fin-ok-text">
                                            {t('In')}: <strong><MoneyText value={reconciliation.in} mode={precision} /></strong>
                                        </span>
                                        <span className="text-muted-foreground">-</span>
                                        <span className="rounded-md bg-card border border-border px-2.5 py-1 text-destructive">
                                            {t('Out')}: <strong><MoneyText value={reconciliation.out} mode={precision} /></strong>
                                        </span>
                                        <span className="text-muted-foreground">=</span>
                                        <span className="rounded-md bg-primary text-primary-foreground px-3 py-1 font-bold">
                                            {t('Closing')}: <MoneyText value={reconciliation.closing} mode={precision} className="text-primary-foreground" />
                                        </span>
                                    </div>
                                </CardContent>
                            </Card>
                        )}
                    </div>
                )}

                {/* 7-DAY DAILY TABLE VIEW */}
                {activeTab === 'activity' && canSee ? (
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('Daily cash flow breakdown')}</CardTitle>
                            <CardDescription>{t('Every day matches Cash In - Cash Out = Net, with internal transfers listed separately')}</CardDescription>
                        </CardHeader>
                        <CardContent>
                            <div className="hidden sm:block">
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>{t('Date')}</TableHead>
                                            <TableHead className="text-right">{t('Cash in')}</TableHead>
                                            <TableHead className="text-right">{t('Cash out')}</TableHead>
                                            <TableHead className="text-right">{t('Net')}</TableHead>
                                            <TableHead className="text-right">{t('Internal transfers')}</TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {chronologicalDays.map((d) => (
                                            <TableRow key={d.date}>
                                                <TableCell className="font-medium fin-num">{d.date} ({d.label})</TableCell>
                                                <TableCell className="text-right fin-ok-text font-medium">+<MoneyText value={d.in} mode={precision} /></TableCell>
                                                <TableCell className="text-right text-destructive font-medium">-<MoneyText value={d.out} mode={precision} /></TableCell>
                                                <TableCell className={cn('text-right font-bold', Number(d.net) < 0 ? 'text-destructive' : 'fin-ok-text')}>
                                                    <MoneyText value={d.net} mode={precision} signed />
                                                </TableCell>
                                                <TableCell className="text-right text-muted-foreground">
                                                    <MoneyText value={d.transfers || 0} mode={precision} />
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                    <TableFooter>
                                        <TableRow>
                                            <TableCell>{t('7-day total')}</TableCell>
                                            <TableCell className="text-right fin-ok-text">+<MoneyText value={daysSummary.totalIn} mode={precision} /></TableCell>
                                            <TableCell className="text-right text-destructive">-<MoneyText value={daysSummary.totalOut} mode={precision} /></TableCell>
                                            <TableCell className={cn('text-right', daysSummary.totalNet < 0 ? 'text-destructive' : 'fin-ok-text')}>
                                                <MoneyText value={daysSummary.totalNet} mode={precision} signed />
                                            </TableCell>
                                            <TableCell className="text-right"><MoneyText value={internalTransfers7d || 0} mode={precision} /></TableCell>
                                        </TableRow>
                                    </TableFooter>
                                </Table>
                            </div>

                            <div className="sm:hidden space-y-2.5">
                                {chronologicalDays.map((d) => (
                                    <div key={d.date} className="rounded-xl border border-border p-3.5 space-y-1.5 text-xs">
                                        <div className="flex justify-between font-semibold">
                                            <span>{d.date} ({d.label})</span>
                                            <span className={Number(d.net) < 0 ? 'text-destructive' : 'fin-ok-text'}>
                                                <MoneyText value={d.net} mode={precision} signed />
                                            </span>
                                        </div>
                                        <div className="flex justify-between text-muted-foreground">
                                            <span className="fin-ok-text">{t('In')}: +<MoneyText value={d.in} mode={precision} /></span>
                                            <span className="text-destructive">{t('Out')}: -<MoneyText value={d.out} mode={precision} /></span>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </CardContent>
                    </Card>
                ) : (
                    /* FULL TRANSACTION HISTORY WITH FILTERS & RUNNING BALANCE */
                    <Card>
                        <CardHeader className="space-y-3">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <CardTitle>{t('Transaction history')}</CardTitle>
                                    <CardDescription>
                                        {showingRunning
                                            ? t('Running balance shown after every entry for this account')
                                            : t('Select a single account below to view its step-by-step running balance')}
                                    </CardDescription>
                                </div>
                                {hasActiveFilters && (
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={() => {
                                            setSearchText('');
                                            setFromDate('');
                                            setToDate('');
                                            router.get('/finance/cash-flow', { tab: activeTab }, { preserveScroll: true });
                                        }}
                                    >
                                        <RotateCcw className="h-3.5 w-3.5" />
                                        <span>{t('Clear filters')}</span>
                                    </Button>
                                )}
                            </div>

                            {/* Filter & Search Grid */}
                            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-2.5">
                                <form
                                    onSubmit={(e) => {
                                        e.preventDefault();
                                        go({ q: searchText, from: fromDate, to: toDate });
                                    }}
                                    className="relative sm:col-span-2"
                                >
                                    <Search className="h-3.5 w-3.5 text-muted-foreground absolute left-3 top-1/2 -translate-y-1/2" />
                                    <Input
                                        placeholder={t('Search note, account, category...')}
                                        value={searchText}
                                        onChange={(e) => setSearchText(e.target.value)}
                                        className="pl-8 h-9 text-xs"
                                    />
                                </form>

                                <Select
                                    value={filters.account ? String(filters.account) : '__all'}
                                    onValueChange={(v) => go({ account: v === '__all' ? '' : v })}
                                >
                                    <SelectTrigger className="h-9 text-xs">
                                        <SelectValue placeholder={t('All accounts')} />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="__all">{t('All accounts')}</SelectItem>
                                        {accounts.map((a) => (
                                            <SelectItem key={a.id} value={String(a.id)}>{a.name}</SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>

                                <Select
                                    value={filters.source || '__all'}
                                    onValueChange={(v) => go({ source: v === '__all' ? '' : v })}
                                >
                                    <SelectTrigger className="h-9 text-xs">
                                        <SelectValue placeholder={t('All sources')} />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="__all">{t('All sources')}</SelectItem>
                                        {SOURCE_OPTIONS.map((s) => (
                                            <SelectItem key={s.v} value={s.v}>{t(s.label)}</SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>

                                <Input
                                    type="date"
                                    aria-label={t('From date')}
                                    value={fromDate}
                                    onChange={(e) => {
                                        setFromDate(e.target.value);
                                        go({ from: e.target.value });
                                    }}
                                    className="h-9 text-xs"
                                />

                                <Input
                                    type="date"
                                    aria-label={t('To date')}
                                    value={toDate}
                                    onChange={(e) => {
                                        setToDate(e.target.value);
                                        go({ to: e.target.value });
                                    }}
                                    className="h-9 text-xs"
                                />
                            </div>
                        </CardHeader>

                        <CardContent>
                            {rows.length === 0 ? (
                                <div className="py-10 text-center text-sm text-muted-foreground">
                                    {t('No transactions match the selected filters.')}
                                </div>
                            ) : (
                                <>
                                    {/* Desktop Table */}
                                    <div className="hidden sm:block">
                                        <Table>
                                            <TableHeader>
                                                <TableRow>
                                                    <TableHead>{t('Date')}</TableHead>
                                                    <TableHead>{t('Description')}</TableHead>
                                                    <TableHead>{t('Account')}</TableHead>
                                                    <TableHead>{t('Source')}</TableHead>
                                                    <TableHead className="text-right">{t('Amount')}</TableHead>
                                                    {showingRunning && <TableHead className="text-right">{t('Balance after')}</TableHead>}
                                                    <TableHead className="text-right">{t('Actions')}</TableHead>
                                                </TableRow>
                                            </TableHeader>
                                            <TableBody>
                                                {rows.map((x) => (
                                                    <TableRow key={x.id} className={x.voided ? 'opacity-55 line-through' : ''}>
                                                        <TableCell className="whitespace-nowrap text-xs text-muted-foreground fin-num">{x.date}</TableCell>
                                                        <TableCell>
                                                            <div className="font-medium text-sm">{x.note}</div>
                                                            <div className="text-xs text-muted-foreground">
                                                                {x.category || ''}
                                                                {x.is_reversal && <Badge variant="muted" className="ml-1.5">{t('Cancellation adjustment')}</Badge>}
                                                            </div>
                                                        </TableCell>
                                                        <TableCell className="text-xs font-medium">{x.account}</TableCell>
                                                        <TableCell><SourceBadge source={x.source} /></TableCell>
                                                        <TableCell className={cn('text-right font-semibold', x.direction === 'in' ? 'fin-ok-text' : 'text-destructive')}>
                                                            {x.direction === 'in' ? '+' : '-'}
                                                            <MoneyText value={x.amount} mode={precision} ledger />
                                                        </TableCell>
                                                        {showingRunning && (
                                                            <TableCell className="text-right font-semibold text-foreground">
                                                                {x.running !== undefined ? <MoneyText value={x.running} mode={precision} ledger /> : '-'}
                                                            </TableCell>
                                                        )}
                                                        <TableCell className="text-right">
                                                            {x.voided ? (
                                                                <Badge variant="muted">{t('Cancelled')}</Badge>
                                                            ) : x.locked ? (
                                                                x.origin_url ? (
                                                                    <Link href={x.origin_url} className="text-xs text-primary font-medium hover:underline inline-flex items-center gap-1">
                                                                        <Lock className="h-3 w-3" />
                                                                        <span>{t('Go to source')}</span>
                                                                        <ExternalLink className="h-3 w-3" />
                                                                    </Link>
                                                                ) : (
                                                                    <span className="text-xs text-muted-foreground inline-flex items-center gap-1">
                                                                        <Lock className="h-3 w-3" /> {t('Locked')}
                                                                    </span>
                                                                )
                                                            ) : (
                                                                <Button variant="ghost" size="sm" className="text-destructive hover:text-destructive" onClick={() => setCancelTxn(x)}>
                                                                    <Ban className="h-3.5 w-3.5" />
                                                                    <span>{t('Cancel')}</span>
                                                                </Button>
                                                            )}
                                                        </TableCell>
                                                    </TableRow>
                                                ))}
                                            </TableBody>
                                        </Table>
                                    </div>

                                    {/* Mobile Cards (<640px) */}
                                    <div className="sm:hidden space-y-2.5">
                                        {rows.map((x) => (
                                            <div key={x.id} className={cn('rounded-xl border border-border bg-card p-3.5 space-y-2', x.voided && 'opacity-55 line-through')}>
                                                <div className="flex items-start justify-between gap-2">
                                                    <div className="min-w-0">
                                                        <div className="font-semibold text-sm truncate">{x.note}</div>
                                                        <div className="text-xs text-muted-foreground">{x.date} · {x.account}</div>
                                                    </div>
                                                    <div className="text-right shrink-0">
                                                        <div className={cn('font-bold text-sm', x.direction === 'in' ? 'fin-ok-text' : 'text-destructive')}>
                                                            {x.direction === 'in' ? '+' : '-'}
                                                            <MoneyText value={x.amount} mode={precision} ledger />
                                                        </div>
                                                        {showingRunning && x.running !== undefined && (
                                                            <div className="text-[11px] text-muted-foreground">
                                                                {t('Bal')}: <MoneyText value={x.running} mode={precision} ledger />
                                                            </div>
                                                        )}
                                                    </div>
                                                </div>
                                                <div className="flex items-center justify-between gap-2 pt-2 border-t border-border">
                                                    <SourceBadge source={x.source} />
                                                    {x.voided ? (
                                                        <Badge variant="muted">{t('Cancelled')}</Badge>
                                                    ) : x.locked ? (
                                                        x.origin_url ? (
                                                            <Link href={x.origin_url} className="text-xs text-primary font-medium inline-flex items-center gap-1">
                                                                <Lock className="h-3 w-3" /> {t('Go to source')}
                                                            </Link>
                                                        ) : (
                                                            <span className="text-xs text-muted-foreground">{t('Locked')}</span>
                                                        )
                                                    ) : (
                                                        <Button variant="ghost" size="sm" className="text-destructive" onClick={() => setCancelTxn(x)}>
                                                            {t('Cancel')}
                                                        </Button>
                                                    )}
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                </>
                            )}
                        </CardContent>
                    </Card>
                )}
            </FinanceShell>

            {/* Close Month Confirmation Modal */}
            <Dialog open={closeMonthOpen} onOpenChange={setCloseMonthOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('Close previous month?')}</DialogTitle>
                        <DialogDescription>
                            {t('Once closed, no entries in that month can be edited, added, or cancelled. This protects your completed monthly accounts.')}
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setCloseMonthOpen(false)}>{t('Cancel')}</Button>
                        <Button onClick={confirmCloseMonth}>
                            <Lock className="h-4 w-4" />
                            <span>{t('Yes, close previous month')}</span>
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <CancelImpactDialog
                open={Boolean(cancelTxn)}
                onOpenChange={(v) => { if (!v) setCancelTxn(null); }}
                txn={cancelTxn}
                mode={precision}
                onConfirm={confirmCancel}
            />

            <EntrySheet
                open={sheetState.open}
                initialKind={sheetState.kind}
                quickExpense={sheetState.quick}
                accounts={accounts}
                categories={categories}
                recentCategoryIds={recentCategoryIds}
                courierMethods={courierMethods}
                precision={precision}
                canSee={canSee}
                onClose={() => setSheetState((s) => ({ ...s, open: false }))}
            />
        </AppLayout>
    );
}
