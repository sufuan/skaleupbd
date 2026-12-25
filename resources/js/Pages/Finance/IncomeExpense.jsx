import React, { useMemo, useState } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    Download,
    PieChart,
    ArrowUpRight,
    ArrowDownLeft,
    Sliders,
    Pencil,
    Ban,
    Trash2,
    Plus,
    Check,
    ArrowRight,
    Lock,
    ExternalLink,
    Truck,
    ShieldCheck,
    AlertCircle,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { cn } from '@/lib/cn';
import { t } from '@/lib/i18n';
import { normalizeTransactionList, reconcileCategoryBreakdown } from '@/lib/step12Modules';
import { Button } from '@/Components/shadcn/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/Components/shadcn/card';
import { Input } from '@/Components/shadcn/input';
import { Label } from '@/Components/shadcn/label';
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
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/Components/shadcn/dialog';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/Components/shadcn/select';
import FinanceShell, {
    CancelImpactDialog,
    MoneyText,
    QuickActionButtons,
    SourceBadge,
    useMoneyPrecision,
} from './FinanceShell';
import EntrySheet from './EntrySheet';

const TABS = [
    { v: 'overview', label: 'Overview', icon: PieChart },
    { v: 'expense', label: 'Operating expenses', icon: ArrowUpRight },
    { v: 'supplier', label: 'Supplier payments', icon: Truck },
    { v: 'income', label: 'Other income', icon: ArrowDownLeft },
    { v: 'settings', label: 'Categories', icon: Sliders },
];

const PERIODS = [
    { v: 'today', label: 'Today' },
    { v: '7d', label: 'Last 7 days' },
    { v: 'month', label: 'This month' },
    { v: 'last_month', label: 'Last month' },
];

export default function IncomeExpense({
    tab = 'overview',
    period = 'month',
    from = '',
    to = '',
    categoryFilter = null,
    byCategory = [],
    list = [],
    listTotal = null,
    listPage = null,
    totalIncome = null,
    totalExpense = null,
    operatingExpenseTotal = null,
    supplierPaidTotal = null,
    accounts = [],
    categories = [],
    recentCategoryIds = [],
    courierMethods = [],
    moneyPrecision = 'whole',
    canSee = true,
}) {
    const activeTab = ['overview', 'expense', 'supplier', 'income', 'settings'].includes(tab) ? tab : 'overview';
    const [precision, setPrecision] = useMoneyPrecision(moneyPrecision);
    const [sheetState, setSheetState] = useState({ open: false, kind: 'expense', quick: false });
    const [editTxn, setEditTxn] = useState(null);
    const [cancelTxn, setCancelTxn] = useState(null);
    const [editCat, setEditCat] = useState(null);
    const [deleteCat, setDeleteCat] = useState(null);
    const [customFrom, setCustomFrom] = useState(from || '');
    const [customTo, setCustomTo] = useState(to || '');

    const txnForm = useForm({ amount: '', txn_date: '', category_id: '', note: '' });
    const addCat = useForm({ name: '', kind: 'expense' });
    const renameCat = useForm({ name: '' });

    const rows = useMemo(() => normalizeTransactionList(list), [list]);
    const catSummary = useMemo(() => reconcileCategoryBreakdown(byCategory), [byCategory]);

    const go = (extra = {}) => {
        const params = {
            tab: activeTab,
            period,
            category: categoryFilter || '',
            ...(period === 'custom' ? { from: customFrom, to: customTo } : {}),
            ...extra,
        };
        if (params.period && params.period !== 'custom') {
            delete params.from;
            delete params.to;
        }
        router.get('/finance/income-expense', params, { preserveScroll: true });
    };

    const applyCustomDates = (e) => {
        e.preventDefault();
        if (!customFrom || !customTo) return;
        router.get('/finance/income-expense', {
            tab: activeTab,
            period: 'custom',
            from: customFrom,
            to: customTo,
            category: categoryFilter || '',
        }, { preserveScroll: true });
    };

    const startEditTxn = (x) => {
        setEditTxn(x);
        txnForm.clearErrors();
        txnForm.setData({
            amount: String(x.amount_exact ?? x.amount),
            txn_date: x.date_full || x.date, // Fixed: always use ISO date_full!
            category_id: x.category_id ? String(x.category_id) : '',
            note: x.note_raw ?? x.note ?? '',
        });
    };

    const saveTxn = (e) => {
        e.preventDefault();
        if (!editTxn) return;
        txnForm.patch(`/finance/transactions/${editTxn.id}`, {
            preserveScroll: true,
            onSuccess: () => setEditTxn(null),
        });
    };

    const confirmCancelTxn = (x) => {
        router.post(`/finance/transactions/${x.id}/void`, {}, {
            preserveScroll: true,
            onSuccess: () => setCancelTxn(null),
        });
    };

    const saveCat = (e) => {
        e.preventDefault();
        addCat.post('/finance/categories', {
            preserveScroll: true,
            onSuccess: () => addCat.reset('name'),
        });
    };

    const saveRename = (e) => {
        e.preventDefault();
        if (!editCat) return;
        renameCat.patch(`/finance/categories/${editCat.id}`, {
            preserveScroll: true,
            onSuccess: () => setEditCat(null),
        });
    };

    const confirmDeleteCat = () => {
        if (!deleteCat) return;
        router.delete(`/finance/categories/${deleteCat.id}`, {
            preserveScroll: true,
            onSuccess: () => setDeleteCat(null),
        });
    };

    const opExp = Number(operatingExpenseTotal ?? totalExpense ?? 0);
    const supPaid = Number(supplierPaidTotal ?? 0);
    const othInc = Number(totalIncome ?? 0);

    return (
        <AppLayout title={t('Income & Expense')}>
            <Head title={t('Income & Expense')} />

            <FinanceShell
                title={t('Income & Expense')}
                subtitle={t('Operating expenses separated cleanly from supplier purchases, with category breakdowns and CSV export.')}
                activeNav="income-expense"
                precision={precision}
                onPrecisionChange={setPrecision}
                canSee={canSee}
                actions={
                    <div className="flex items-center gap-2 flex-wrap">
                        <QuickActionButtons
                            onOpen={(kind, quick) => setSheetState({ open: true, kind, quick })}
                        />
                        {canSee && (
                            <Button variant="outline" size="sm" asChild>
                                <a href={`/finance/income-expense/export?mode=${precision}`}>
                                    <Download className="h-3.5 w-3.5" />
                                    <span>{t('Export CSV')}</span>
                                </a>
                            </Button>
                        )}
                    </div>
                }
            >
                {/* Date Range & Period Filter Bar */}
                <Card>
                    <CardContent className="p-3.5 flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3">
                        <div className="flex items-center gap-1 flex-wrap">
                            {PERIODS.map((p) => (
                                <button
                                    key={p.v}
                                    type="button"
                                    onClick={() => go({ period: p.v })}
                                    className={cn(
                                        'rounded-md px-3 py-1.5 text-xs font-medium transition-colors cursor-pointer',
                                        period === p.v
                                            ? 'bg-primary text-primary-foreground shadow-sm'
                                            : 'bg-muted/70 text-muted-foreground hover:text-foreground',
                                    )}
                                >
                                    {t(p.label)}
                                </button>
                            ))}
                        </div>

                        <form onSubmit={applyCustomDates} className="flex items-center gap-2 flex-wrap">
                            <Input
                                type="date"
                                aria-label={t('From date')}
                                value={customFrom}
                                onChange={(e) => setCustomFrom(e.target.value)}
                                className="h-8 w-36 text-xs"
                            />
                            <span className="text-xs text-muted-foreground">{t('to')}</span>
                            <Input
                                type="date"
                                aria-label={t('To date')}
                                value={customTo}
                                onChange={(e) => setCustomTo(e.target.value)}
                                className="h-8 w-36 text-xs"
                            />
                            <Button type="submit" size="sm" variant="outline">{t('Apply')}</Button>
                        </form>
                    </CardContent>
                </Card>

                {/* Tabs */}
                <div className="flex items-center gap-1.5 overflow-x-auto pb-1" role="tablist">
                    {TABS.filter((tb) => canSee || tb.v !== 'settings').map((tb) => {
                        const Icon = tb.icon;
                        const active = activeTab === tb.v;
                        return (
                            <button
                                key={tb.v}
                                type="button"
                                role="tab"
                                aria-selected={active}
                                onClick={() => go({ tab: tb.v, category: '' })}
                                className={cn(
                                    'inline-flex items-center gap-1.5 rounded-lg border px-3 py-2 text-xs font-medium whitespace-nowrap transition-all cursor-pointer',
                                    active
                                        ? 'border-primary bg-primary text-primary-foreground shadow-sm'
                                        : 'border-border bg-card text-foreground hover:bg-secondary',
                                )}
                            >
                                <Icon className="h-3.5 w-3.5 shrink-0" />
                                <span>{t(tb.label)}</span>
                            </button>
                        );
                    })}
                </div>

                {!canSee && (
                    <Alert variant="info">
                        <ShieldCheck className="h-5 w-5 text-primary shrink-0 mt-0.5" />
                        <div>
                            <AlertTitle>{t('Showing your own recorded entries only')}</AlertTitle>
                            <AlertDescription>
                                {t('Totals and shop-wide breakdowns are visible to the shop owner.')}
                            </AlertDescription>
                        </div>
                    </Alert>
                )}

                {/* OVERVIEW TAB */}
                {activeTab === 'overview' && canSee && (
                    <div className="space-y-4">
                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-3.5">
                            <Card>
                                <CardContent className="p-5 space-y-1.5">
                                    <div className="flex items-center justify-between text-xs text-muted-foreground">
                                        <span>{t('Operating expenses')}</span>
                                        <ArrowUpRight className="h-4 w-4 text-destructive" />
                                    </div>
                                    <div className="text-2xl font-bold text-destructive">
                                        <MoneyText value={opExp} mode={precision} />
                                    </div>
                                    <div className="text-[11px] text-muted-foreground">
                                        {t('Ads, salary, rent, packaging & other P&L costs')} ({from} - {to})
                                    </div>
                                </CardContent>
                            </Card>

                            <Card>
                                <CardContent className="p-5 space-y-1.5">
                                    <div className="flex items-center justify-between text-xs text-muted-foreground">
                                        <span>{t('Supplier payments')}</span>
                                        <Truck className="h-4 w-4 text-primary" />
                                    </div>
                                    <div className="text-2xl font-bold">
                                        <MoneyText value={supPaid} mode={precision} />
                                    </div>
                                    <div className="text-[11px] text-muted-foreground">
                                        {t('Stock purchases (counted as inventory, not operating expense)')}
                                    </div>
                                </CardContent>
                            </Card>

                            <Card>
                                <CardContent className="p-5 space-y-1.5">
                                    <div className="flex items-center justify-between text-xs text-muted-foreground">
                                        <span>{t('Other income')}</span>
                                        <ArrowDownLeft className="h-4 w-4 fin-ok-text" />
                                    </div>
                                    <div className="text-2xl font-bold fin-ok-text">
                                        +<MoneyText value={othInc} mode={precision} />
                                    </div>
                                    <div className="text-[11px] text-muted-foreground">
                                        {t('Non-order shop income (order sales are in Profit & Loss)')}
                                    </div>
                                </CardContent>
                            </Card>
                        </div>

                        <Card>
                            <CardHeader>
                                <CardTitle>{t('Operating breakdown by category')}</CardTitle>
                                <CardDescription>{t('Click any category to inspect its exact entries')}</CardDescription>
                            </CardHeader>
                            <CardContent>
                                {byCategory.length === 0 ? (
                                    <div className="py-10 text-center text-sm text-muted-foreground">
                                        {t('No operating income or expense recorded in this date range.')}
                                    </div>
                                ) : (
                                    <div className="space-y-2.5">
                                        {byCategory.map((c) => {
                                            const isInc = c.kind === 'income';
                                            const denom = isInc ? Math.max(1, othInc) : Math.max(1, opExp);
                                            const share = Math.round((Number(c.total || 0) / denom) * 100);
                                            const barPct = catSummary.maxAmount > 0
                                                ? Math.min(100, Math.round((Number(c.total || 0) / catSummary.maxAmount) * 100))
                                                : 0;
                                            return (
                                                <button
                                                    key={`${c.kind}-${c.id}`}
                                                    type="button"
                                                    onClick={() => go({ tab: isInc ? 'income' : 'expense', category: c.id })}
                                                    className="w-full rounded-xl border border-border bg-card p-3.5 text-left transition-colors hover:bg-secondary/50 cursor-pointer space-y-2"
                                                >
                                                    <div className="flex items-center justify-between gap-2">
                                                        <div className="flex items-center gap-2 min-w-0">
                                                            <span className="font-semibold text-sm truncate">{c.name}</span>
                                                            <Badge variant={isInc ? 'success' : 'destructive'}>
                                                                {isInc ? t('Income') : t('Expense')}
                                                            </Badge>
                                                        </div>
                                                        <div className="flex items-center gap-2 shrink-0 text-sm">
                                                            <span className={cn('font-bold', isInc ? 'fin-ok-text' : 'text-destructive')}>
                                                                {isInc ? '+' : '-'}<MoneyText value={c.total} mode={precision} />
                                                            </span>
                                                            <span className="text-xs text-muted-foreground">({share}%)</span>
                                                            <ArrowRight className="h-3.5 w-3.5 text-muted-foreground" />
                                                        </div>
                                                    </div>
                                                    <div className="h-2 w-full rounded-full bg-muted overflow-hidden">
                                                        <div
                                                            className={cn('h-full rounded-full transition-all', isInc ? 'bg-emerald-600' : 'bg-primary')}
                                                            style={{ width: `${barPct}%` }}
                                                        />
                                                    </div>
                                                </button>
                                            );
                                        })}
                                    </div>
                                )}
                            </CardContent>
                        </Card>
                    </div>
                )}

                {/* OPERATING EXPENSE / SUPPLIER / OTHER INCOME LIST TABS */}
                {(activeTab === 'expense' || activeTab === 'supplier' || activeTab === 'income' || (!canSee && activeTab === 'overview')) && (
                    <Card>
                        <CardHeader className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 space-y-0">
                            <div>
                                <CardTitle>
                                    {activeTab === 'supplier'
                                        ? t('Supplier payments')
                                        : activeTab === 'income'
                                            ? t('Other income entries')
                                            : t('Operating expense entries')}
                                </CardTitle>
                                <CardDescription>
                                    {canSee && listTotal !== null
                                        ? `${t('Net total in view')}: `
                                        : `${rows.length} ${t('entries shown')}`}
                                    {canSee && listTotal !== null && (
                                        <strong className="text-foreground"><MoneyText value={Math.abs(listTotal)} mode={precision} /></strong>
                                    )}
                                </CardDescription>
                            </div>
                            {categoryFilter && (
                                <Button size="sm" variant="outline" onClick={() => go({ category: '' })}>
                                    {t('Show all categories')}
                                </Button>
                            )}
                        </CardHeader>
                        <CardContent>
                            {rows.length === 0 ? (
                                <div className="py-10 text-center space-y-2">
                                    <p className="text-sm text-muted-foreground">{t('No entries found in this period.')}</p>
                                    <Button size="sm" onClick={() => setSheetState({ open: true, kind: activeTab === 'income' ? 'income' : 'expense', quick: activeTab === 'expense' })}>
                                        <Plus className="h-4 w-4" />
                                        <span>{activeTab === 'income' ? t('Add income') : t('Add expense')}</span>
                                    </Button>
                                </div>
                            ) : (
                                <>
                                    {/* Desktop Table */}
                                    <div className="hidden sm:block">
                                        <Table>
                                            <TableHeader>
                                                <TableRow>
                                                    <TableHead>{t('Date')}</TableHead>
                                                    <TableHead>{t('Category & note')}</TableHead>
                                                    <TableHead>{t('Account')}</TableHead>
                                                    <TableHead>{t('Source')}</TableHead>
                                                    <TableHead className="text-right">{t('Amount')}</TableHead>
                                                    <TableHead className="text-right">{t('Actions')}</TableHead>
                                                </TableRow>
                                            </TableHeader>
                                            <TableBody>
                                                {rows.map((x) => (
                                                    <TableRow key={x.id} className={x.voided ? 'opacity-55 line-through' : ''}>
                                                        <TableCell className="whitespace-nowrap text-xs text-muted-foreground fin-num">{x.date}</TableCell>
                                                        <TableCell>
                                                            <div className="font-medium text-sm">{x.category || t('Uncategorised')}</div>
                                                            <div className="text-xs text-muted-foreground">{x.note}</div>
                                                        </TableCell>
                                                        <TableCell className="text-xs font-medium">{x.account}</TableCell>
                                                        <TableCell>
                                                            <SourceBadge source={x.source} />
                                                        </TableCell>
                                                        <TableCell className={cn('text-right font-semibold', x.direction === 'in' ? 'fin-ok-text' : 'text-destructive')}>
                                                            {x.direction === 'in' ? '+' : '-'}
                                                            <MoneyText value={x.amount} mode={precision} ledger />
                                                        </TableCell>
                                                        <TableCell className="text-right">
                                                            {x.voided ? (
                                                                <Badge variant="muted">{t('Cancelled')}</Badge>
                                                            ) : x.locked ? (
                                                                <div className="inline-flex items-center gap-1.5 text-xs text-muted-foreground">
                                                                    <Lock className="h-3.5 w-3.5" />
                                                                    {x.origin_url ? (
                                                                        <Link href={x.origin_url} className="text-primary font-medium hover:underline inline-flex items-center gap-1">
                                                                            <span>{t('Go to source')}</span>
                                                                            <ExternalLink className="h-3 w-3" />
                                                                        </Link>
                                                                    ) : (
                                                                        <span>{t('Locked')}</span>
                                                                    )}
                                                                </div>
                                                            ) : (
                                                                <div className="inline-flex items-center gap-1">
                                                                    <Button variant="ghost" size="sm" onClick={() => startEditTxn(x)}>
                                                                        <Pencil className="h-3.5 w-3.5" />
                                                                        <span>{t('Edit')}</span>
                                                                    </Button>
                                                                    <Button variant="ghost" size="sm" className="text-destructive hover:text-destructive" onClick={() => setCancelTxn(x)}>
                                                                        <Ban className="h-3.5 w-3.5" />
                                                                        <span>{t('Cancel')}</span>
                                                                    </Button>
                                                                </div>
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
                                                        <div className="font-semibold text-sm truncate">{x.category || t('Uncategorised')}</div>
                                                        <div className="text-xs text-muted-foreground truncate">{x.note}</div>
                                                        <div className="text-[11px] text-muted-foreground mt-0.5">{x.date} · {x.account}</div>
                                                    </div>
                                                    <div className={cn('font-bold text-sm shrink-0', x.direction === 'in' ? 'fin-ok-text' : 'text-destructive')}>
                                                        {x.direction === 'in' ? '+' : '-'}
                                                        <MoneyText value={x.amount} mode={precision} ledger />
                                                    </div>
                                                </div>
                                                <div className="flex items-center justify-between gap-2 pt-2 border-t border-border">
                                                    <SourceBadge source={x.source} />
                                                    {x.voided ? (
                                                        <Badge variant="muted">{t('Cancelled')}</Badge>
                                                    ) : x.locked ? (
                                                        x.origin_url ? (
                                                            <Link href={x.origin_url} className="text-xs text-primary font-medium inline-flex items-center gap-1">
                                                                <Lock className="h-3 w-3" />
                                                                <span>{t('Go to source')}</span>
                                                            </Link>
                                                        ) : (
                                                            <span className="text-xs text-muted-foreground inline-flex items-center gap-1">
                                                                <Lock className="h-3 w-3" /> {t('Locked')}
                                                            </span>
                                                        )
                                                    ) : (
                                                        <div className="flex items-center gap-1.5">
                                                            <Button variant="outline" size="sm" onClick={() => startEditTxn(x)}>{t('Edit')}</Button>
                                                            <Button variant="ghost" size="sm" className="text-destructive" onClick={() => setCancelTxn(x)}>{t('Cancel')}</Button>
                                                        </div>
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

                {/* CATEGORIES TAB (Mobile-friendly cards + Add/Edit) */}
                {activeTab === 'settings' && canSee && (
                    <div className="space-y-4">
                        <Card>
                            <CardHeader>
                                <CardTitle>{t('Add a category')}</CardTitle>
                                <CardDescription>{t('Organize your shop expenses and non-order income clearly.')}</CardDescription>
                            </CardHeader>
                            <CardContent>
                                <form onSubmit={saveCat} className="grid grid-cols-1 sm:grid-cols-4 gap-3 items-end">
                                    <div className="space-y-1.5 sm:col-span-2">
                                        <Label htmlFor="cat-name">{t('Category name')}</Label>
                                        <Input
                                            id="cat-name"
                                            placeholder={t('e.g. Packaging, Office snacks, Shop rent')}
                                            value={addCat.data.name}
                                            onChange={(e) => addCat.setData('name', e.target.value)}
                                            required
                                        />
                                    </div>
                                    <div className="space-y-1.5">
                                        <Label>{t('Type')}</Label>
                                        <Select value={addCat.data.kind} onValueChange={(v) => addCat.setData('kind', v)}>
                                            <SelectTrigger><SelectValue /></SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value="expense">{t('Expense')}</SelectItem>
                                                <SelectItem value="income">{t('Income')}</SelectItem>
                                            </SelectContent>
                                        </Select>
                                    </div>
                                    <Button type="submit" disabled={addCat.processing}>
                                        <Plus className="h-4 w-4" />
                                        <span>{t('Add category')}</span>
                                    </Button>
                                </form>
                            </CardContent>
                        </Card>

                        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                            {categories.map((c) => (
                                <Card key={c.id}>
                                    <CardContent className="p-4 flex items-center justify-between gap-3">
                                        <div className="min-w-0 space-y-1">
                                            <div className="font-semibold text-sm truncate">{c.name}</div>
                                            <div className="flex items-center gap-1.5">
                                                <Badge variant={c.kind === 'income' ? 'success' : 'secondary'}>
                                                    {c.kind === 'income' ? t('Income') : t('Expense')}
                                                </Badge>
                                                {c.is_system && <Badge variant="muted">{t('System')}</Badge>}
                                            </div>
                                        </div>
                                        {!c.is_system && (
                                            <div className="flex items-center gap-1 shrink-0">
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    onClick={() => {
                                                        setEditCat(c);
                                                        renameCat.setData('name', c.name);
                                                    }}
                                                    title={t('Rename')}
                                                >
                                                    <Pencil className="h-3.5 w-3.5" />
                                                </Button>
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    className="text-destructive hover:text-destructive"
                                                    onClick={() => setDeleteCat(c)}
                                                    title={t('Delete')}
                                                >
                                                    <Trash2 className="h-3.5 w-3.5" />
                                                </Button>
                                            </div>
                                        )}
                                    </CardContent>
                                </Card>
                            ))}
                        </div>
                    </div>
                )}
            </FinanceShell>

            {/* Centered Edit Entry Modal (uses date_full!) */}
            <Dialog open={Boolean(editTxn)} onOpenChange={(v) => { if (!v) setEditTxn(null); }}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('Edit entry')}</DialogTitle>
                        <DialogDescription>{t('Update amount, date, category, or note for this manual entry.')}</DialogDescription>
                    </DialogHeader>
                    <form onSubmit={saveTxn} className="space-y-4">
                        {Object.keys(txnForm.errors || {}).length > 0 && (
                            <Alert variant="destructive">
                                <AlertCircle className="h-4 w-4 shrink-0 mt-0.5" />
                                <AlertDescription>{Object.values(txnForm.errors)[0]}</AlertDescription>
                            </Alert>
                        )}
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                            <div className="space-y-1.5">
                                <Label htmlFor="edit-txn-amt">{t('Amount')} (৳)</Label>
                                <Input
                                    id="edit-txn-amt"
                                    type="number"
                                    step="0.01"
                                    min="0.01"
                                    value={txnForm.data.amount}
                                    onChange={(e) => txnForm.setData('amount', e.target.value)}
                                    required
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="edit-txn-date">{t('Date')}</Label>
                                <Input
                                    id="edit-txn-date"
                                    type="date"
                                    value={txnForm.data.txn_date}
                                    onChange={(e) => txnForm.setData('txn_date', e.target.value)}
                                    required
                                />
                            </div>
                            <div className="space-y-1.5 sm:col-span-2">
                                <Label>{t('Category')}</Label>
                                <Select value={String(txnForm.data.category_id || '')} onValueChange={(v) => txnForm.setData('category_id', v)}>
                                    <SelectTrigger><SelectValue placeholder={t('Choose category...')} /></SelectTrigger>
                                    <SelectContent>
                                        {categories
                                            .filter((c) => c.kind === (editTxn?.direction === 'in' ? 'income' : 'expense'))
                                            .map((c) => (
                                                <SelectItem key={c.id} value={String(c.id)}>{c.name}</SelectItem>
                                            ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="space-y-1.5 sm:col-span-2">
                                <Label htmlFor="edit-txn-note">{t('Note')}</Label>
                                <Input
                                    id="edit-txn-note"
                                    value={txnForm.data.note}
                                    onChange={(e) => txnForm.setData('note', e.target.value)}
                                />
                            </div>
                        </div>
                        <DialogFooter>
                            <Button variant="outline" onClick={() => setEditTxn(null)}>{t('Cancel')}</Button>
                            <Button type="submit" disabled={txnForm.processing}>
                                <Check className="h-4 w-4" />
                                <span>{t('Save changes')}</span>
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Rename Category Modal */}
            <Dialog open={Boolean(editCat)} onOpenChange={(v) => { if (!v) setEditCat(null); }}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('Rename category')}</DialogTitle>
                    </DialogHeader>
                    <form onSubmit={saveRename} className="space-y-4">
                        <div className="space-y-1.5">
                            <Label htmlFor="rename-cat-input">{t('Category name')}</Label>
                            <Input id="rename-cat-input" value={renameCat.data.name} onChange={(e) => renameCat.setData('name', e.target.value)} required />
                        </div>
                        <DialogFooter>
                            <Button variant="outline" onClick={() => setEditCat(null)}>{t('Cancel')}</Button>
                            <Button type="submit" disabled={renameCat.processing}>{t('Save changes')}</Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Delete Category Modal */}
            <Dialog open={Boolean(deleteCat)} onOpenChange={(v) => { if (!v) setDeleteCat(null); }}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('Delete category?')}</DialogTitle>
                        <DialogDescription>
                            {t('":name" will be removed if no transactions use it.', { name: deleteCat?.name || '' })}
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDeleteCat(null)}>{t('Cancel')}</Button>
                        <Button variant="destructive" onClick={confirmDeleteCat}>{t('Delete')}</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <CancelImpactDialog
                open={Boolean(cancelTxn)}
                onOpenChange={(v) => { if (!v) setCancelTxn(null); }}
                txn={cancelTxn}
                mode={precision}
                onConfirm={confirmCancelTxn}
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
