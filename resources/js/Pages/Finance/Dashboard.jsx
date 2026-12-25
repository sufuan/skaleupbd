import React, { useMemo, useState } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    Wallet,
    Banknote,
    Smartphone,
    Landmark,
    TrendingUp,
    TrendingDown,
    Truck,
    AlertTriangle,
    CheckCircle2,
    ArrowRight,
    ShieldCheck,
    Package,
    Users,
    Receipt,
    Lock,
    RefreshCw,
    Scale,
    ExternalLink,
    X,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { cn } from '@/lib/cn';
import { toLocaleDigits } from '@/lib/money';
import { t } from '@/lib/i18n';
import { hasRoundingDifference } from '@/lib/moneyFormat';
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
import FinanceShell, {
    HelpTip,
    MoneyText,
    QuickActionButtons,
    SourceBadge,
    useMoneyPrecision,
} from './FinanceShell';
import EntrySheet from './EntrySheet';

const PERIODS = [
    { value: 'today', label: 'Today' },
    { value: 'week', label: 'This week' },
    { value: 'month', label: 'This month' },
    { value: 'last_month', label: 'Last month' },
];

function PersistentSetupWizard({ steps = { cash: false, mobile: false, bank: false }, compact = false }) {
    const firstMissing = !steps.cash ? 1 : !steps.mobile ? 2 : 3;
    const [activeStep, setActiveStep] = useState(firstMissing);
    const cashForm = useForm({ name: 'Shop Cash Drawer', type: 'cash', opening_balance: '0' });
    const mobileForm = useForm({ name: 'bKash Merchant', type: 'mobile', opening_balance: '0' });
    const bankForm = useForm({ name: 'Business Bank', type: 'bank', opening_balance: '0' });

    const doneCount = [steps.cash, steps.mobile, steps.bank].filter(Boolean).length;

    const handleSave = (form, nextStep) => (e) => {
        e.preventDefault();
        form.post('/finance/accounts', {
            preserveScroll: true,
            onSuccess: () => {
                if (nextStep) setActiveStep(nextStep);
            },
        });
    };

    const dismiss = () => {
        router.post('/finance/wizard/dismiss', {}, { preserveScroll: true });
    };

    const stepDefs = [
        { num: 1, key: 'cash', label: 'Cash in hand', done: steps.cash, icon: Banknote },
        { num: 2, key: 'mobile', label: 'bKash / Nagad', done: steps.mobile, icon: Smartphone },
        { num: 3, key: 'bank', label: 'Bank account', done: steps.bank, icon: Landmark },
    ];

    return (
        <Card className="border-primary/25 shadow-sm">
            <CardHeader className="pb-3">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="space-y-1">
                        <div className="flex items-center gap-2 flex-wrap">
                            <CardTitle>{t('Set up your shop accounts (3 quick steps)')}</CardTitle>
                            <Badge variant="secondary">{doneCount}/3 {t('completed')}</Badge>
                        </div>
                        <CardDescription>
                            {t('Opening balances record money you already had before Scalenow Bd. They are never counted as new sales or profit.')}
                        </CardDescription>
                    </div>
                    {compact && (
                        <Button variant="ghost" size="sm" onClick={dismiss}>
                            <X className="h-3.5 w-3.5" />
                            <span>{t('Finish later')}</span>
                        </Button>
                    )}
                </div>

                {/* Progress Bar */}
                <div className="grid grid-cols-3 gap-2 pt-3">
                    {stepDefs.map((s) => {
                        const Icon = s.icon;
                        const active = activeStep === s.num;
                        return (
                            <button
                                key={s.key}
                                type="button"
                                onClick={() => setActiveStep(s.num)}
                                className={cn(
                                    'flex items-center gap-2 rounded-lg border px-3 py-2 text-left text-xs font-medium transition-all cursor-pointer',
                                    s.done
                                        ? 'border-emerald-500/30 fin-ok-bg'
                                        : active
                                            ? 'border-primary bg-secondary text-primary'
                                            : 'border-border bg-card text-muted-foreground hover:bg-muted/60',
                                )}
                            >
                                {s.done ? <CheckCircle2 className="h-4 w-4 shrink-0" /> : <Icon className="h-4 w-4 shrink-0" />}
                                <span className="truncate">{s.num}. {t(s.label)}</span>
                            </button>
                        );
                    })}
                </div>
            </CardHeader>

            <CardContent className="pt-1">
                {activeStep === 1 && (
                    <form onSubmit={handleSave(cashForm, 2)} className="grid grid-cols-1 sm:grid-cols-3 gap-3 items-end">
                        <div className="space-y-1.5">
                            <Label htmlFor="wiz-cash-name">{t('Cash account name')}</Label>
                            <Input id="wiz-cash-name" value={cashForm.data.name} onChange={(e) => cashForm.setData('name', e.target.value)} required />
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="wiz-cash-bal">{t('Cash in drawer today')} (৳)</Label>
                            <Input id="wiz-cash-bal" type="number" step="0.01" min="0" value={cashForm.data.opening_balance} onChange={(e) => cashForm.setData('opening_balance', e.target.value)} />
                        </div>
                        <div className="flex items-center gap-2">
                            <Button type="submit" className="w-full" disabled={cashForm.processing || steps.cash}>
                                <span>{steps.cash ? t('Cash added') : t('Save Cash & next')}</span>
                                {!steps.cash && <ArrowRight className="h-4 w-4" />}
                            </Button>
                        </div>
                    </form>
                )}

                {activeStep === 2 && (
                    <form onSubmit={handleSave(mobileForm, 3)} className="grid grid-cols-1 sm:grid-cols-3 gap-3 items-end">
                        <div className="space-y-1.5">
                            <Label htmlFor="wiz-mob-name">{t('Wallet name (bKash / Nagad)')}</Label>
                            <Input id="wiz-mob-name" value={mobileForm.data.name} onChange={(e) => mobileForm.setData('name', e.target.value)} required />
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="wiz-mob-bal">{t('Current balance')} (৳)</Label>
                            <Input id="wiz-mob-bal" type="number" step="0.01" min="0" value={mobileForm.data.opening_balance} onChange={(e) => mobileForm.setData('opening_balance', e.target.value)} />
                        </div>
                        <div className="flex items-center gap-2">
                            <Button type="submit" className="flex-1" disabled={mobileForm.processing || steps.mobile}>
                                <span>{steps.mobile ? t('Wallet added') : t('Save wallet & next')}</span>
                            </Button>
                            <Button variant="outline" size="sm" onClick={() => setActiveStep(3)}>{t('Skip')}</Button>
                        </div>
                    </form>
                )}

                {activeStep === 3 && (
                    <form onSubmit={handleSave(bankForm, null)} className="grid grid-cols-1 sm:grid-cols-3 gap-3 items-end">
                        <div className="space-y-1.5">
                            <Label htmlFor="wiz-bank-name">{t('Bank account name')}</Label>
                            <Input id="wiz-bank-name" value={bankForm.data.name} onChange={(e) => bankForm.setData('name', e.target.value)} required />
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="wiz-bank-bal">{t('Current balance')} (৳)</Label>
                            <Input id="wiz-bank-bal" type="number" step="0.01" min="0" value={bankForm.data.opening_balance} onChange={(e) => bankForm.setData('opening_balance', e.target.value)} />
                        </div>
                        <div className="flex items-center gap-2">
                            <Button type="submit" className="flex-1" disabled={bankForm.processing || steps.bank}>
                                <CheckCircle2 className="h-4 w-4" />
                                <span>{steps.bank ? t('Bank added') : t('Save & finish')}</span>
                            </Button>
                            {compact && (
                                <Button variant="outline" size="sm" onClick={dismiss}>{t('Done')}</Button>
                            )}
                        </div>
                    </form>
                )}
            </CardContent>
        </Card>
    );
}

function RecentTable({ recent = [], precision, canSee }) {
    if (recent.length === 0) {
        return (
            <div className="py-10 text-center text-sm text-muted-foreground">
                {t('No recent money movements recorded yet.')}
            </div>
        );
    }

    return (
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
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {recent.map((r) => (
                            <TableRow key={r.id} className={r.voided ? 'opacity-55 line-through' : ''}>
                                <TableCell className="whitespace-nowrap text-xs text-muted-foreground fin-num">{r.date}</TableCell>
                                <TableCell>
                                    <div className="font-medium text-sm">{r.note}</div>
                                    {r.category && <div className="text-xs text-muted-foreground">{r.category}</div>}
                                </TableCell>
                                <TableCell className="text-xs font-medium">{r.account}</TableCell>
                                <TableCell>
                                    <div className="flex items-center gap-1.5">
                                        <SourceBadge source={r.source} />
                                        {r.origin_url && canSee && (
                                            <Link href={r.origin_url} className="text-primary hover:underline text-[11px] inline-flex items-center gap-0.5">
                                                <span>{t('Go to source')}</span>
                                                <ExternalLink className="h-3 w-3" />
                                            </Link>
                                        )}
                                    </div>
                                </TableCell>
                                <TableCell className={cn('text-right font-semibold', r.direction === 'in' ? 'fin-ok-text' : 'text-destructive')}>
                                    {r.direction === 'in' ? '+' : '-'}
                                    <MoneyText value={r.amount} mode={precision} ledger />
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </div>

            {/* Mobile Cards (<640px) */}
            <div className="sm:hidden space-y-2.5">
                {recent.map((r) => (
                    <div key={r.id} className={cn('rounded-xl border border-border bg-card p-3.5 space-y-2', r.voided && 'opacity-55 line-through')}>
                        <div className="flex items-start justify-between gap-2">
                            <div className="min-w-0">
                                <div className="font-medium text-sm truncate">{r.note}</div>
                                <div className="text-xs text-muted-foreground">{r.date} · {r.account}</div>
                            </div>
                            <div className={cn('font-bold text-sm shrink-0', r.direction === 'in' ? 'fin-ok-text' : 'text-destructive')}>
                                {r.direction === 'in' ? '+' : '-'}
                                <MoneyText value={r.amount} mode={precision} ledger />
                            </div>
                        </div>
                        <div className="flex items-center justify-between gap-2">
                            <SourceBadge source={r.source} />
                            {r.origin_url && canSee && (
                                <Link href={r.origin_url} className="text-xs text-primary font-medium inline-flex items-center gap-1">
                                    <span>{t('Go to source')}</span>
                                    <ExternalLink className="h-3 w-3" />
                                </Link>
                            )}
                        </div>
                    </div>
                ))}
            </div>
        </>
    );
}

export default function FinanceDashboard({
    setupDone = false,
    wizardComplete = true,
    wizardSteps = { cash: false, mobile: false, bank: false },
    canSee = true,
    period = 'month',
    accounts = [],
    categories = [],
    recentCategoryIds = [],
    courierMethods = [],
    figures = null,
    bridge = null,
    dues = 0,
    duesCount = 0,
    totalCash = 0,
    inventoryValue = 0,
    inventoryZeroCostCount = 0,
    supplierDue = 0,
    stalePayouts = 0,
    stalePayoutAmount = 0,
    stalePayoutDays = 7,
    cashAccount = null,
    closingToday = null,
    dailyClosingOn = false,
    closedThrough = null,
    moneyPrecision = 'whole',
    syncFailuresCount = 0,
    syncFailures = [],
    recent = [],
}) {
    const [precision, setPrecision] = useMoneyPrecision(moneyPrecision);
    const [sheetState, setSheetState] = useState({ open: false, kind: 'expense', quick: false });
    const [syncModalOpen, setSyncModalOpen] = useState(false);
    const [counted, setCounted] = useState(cashAccount ? String(cashAccount.balance ?? '') : '');

    const activeAccounts = useMemo(() => accounts.filter((a) => a.active !== false), [accounts]);
    const cashSum = useMemo(() => activeAccounts.filter((a) => a.type === 'cash').reduce((s, a) => s + Number(a.balance || 0), 0), [activeAccounts]);
    const mobileSum = useMemo(() => activeAccounts.filter((a) => a.type === 'mobile').reduce((s, a) => s + Number(a.balance || 0), 0), [activeAccounts]);
    const bankSum = useMemo(() => activeAccounts.filter((a) => a.type === 'bank').reduce((s, a) => s + Number(a.balance || 0), 0), [activeAccounts]);
    const liveTotal = useMemo(() => (activeAccounts.length > 0 ? cashSum + mobileSum + bankSum : Number(totalCash || 0)), [activeAccounts.length, cashSum, mobileSum, bankSum, totalCash]);

    const showCashRoundingNote = useMemo(
        () => canSee && hasRoundingDifference(liveTotal, [cashSum, mobileSum, bankSum], precision),
        [canSee, liveTotal, cashSum, mobileSum, bankSum, precision],
    );

    const profitVal = Number(figures?.profit || 0);
    const isLoss = profitVal < 0;
    const expectedCash = Number(cashAccount?.balance || 0);
    const countedNum = counted === '' ? null : Number(counted);
    const cashDiff = countedNum !== null && !Number.isNaN(countedNum) ? countedNum - expectedCash : null;

    const setPeriod = (p) => router.get('/finance', { period: p }, { preserveScroll: true });

    const submitDailyClose = (e) => {
        e.preventDefault();
        if (!cashAccount) return;
        router.post('/finance/daily-close', { account_id: cashAccount.id, counted: Number(counted || 0) }, { preserveScroll: true });
    };

    return (
        <AppLayout title={t('Money & Finance')}>
            <Head title={t('Money & Finance')} />

            <FinanceShell
                title={t('Money & Finance')}
                subtitle={t('Real cash in your hands, delivered profit, and money waiting with couriers, suppliers, and customers.')}
                activeNav="dashboard"
                precision={precision}
                onPrecisionChange={setPrecision}
                canSee={canSee}
                actions={
                    setupDone && (
                        <QuickActionButtons
                            onOpen={(kind, quick) => setSheetState({ open: true, kind, quick })}
                        />
                    )
                }
            >
                {/* Persistent 3-step Setup Wizard (stays visible until completed or explicitly dismissed) */}
                {canSee && (!setupDone || !wizardComplete) && (
                    <PersistentSetupWizard steps={wizardSteps} compact={setupDone} />
                )}

                {/* Entry-only staff view: NO balances or totals ever rendered */}
                {setupDone && !canSee && (
                    <div className="space-y-4">
                        <Alert variant="info">
                            <ShieldCheck className="h-5 w-5 text-primary shrink-0 mt-0.5" />
                            <div>
                                <AlertTitle>{t('Owner-only balances hidden')}</AlertTitle>
                                <AlertDescription>
                                    {t('You can record shop expenses and income using the buttons above. Account balances, profit, and P&L belong to the shop owner.')}
                                </AlertDescription>
                            </div>
                        </Alert>

                        <Card>
                            <CardHeader>
                                <CardTitle>{t('Your recent entries')}</CardTitle>
                            </CardHeader>
                            <CardContent>
                                <RecentTable recent={recent} precision={precision} canSee={false} />
                            </CardContent>
                        </Card>
                    </div>
                )}

                {/* Full Owner / Accountant Dashboard */}
                {setupDone && canSee && (
                    <div className="space-y-6">
                        {/* Warning Badges Bar */}
                        {(syncFailuresCount > 0 || stalePayouts > 0 || !closedThrough || inventoryZeroCostCount > 0) && (
                            <div className="space-y-2.5">
                                {syncFailuresCount > 0 && (
                                    <Alert variant="destructive" className="items-center justify-between flex-wrap">
                                        <div className="flex items-start gap-2.5">
                                            <RefreshCw className="h-4 w-4 shrink-0 mt-0.5" />
                                            <div>
                                                <AlertTitle>
                                                    {t(':count automatic finance entry could not sync', { count: syncFailuresCount })}
                                                </AlertTitle>
                                                <AlertDescription>
                                                    {t('An order or settlement happened while a month was closed or temporarily locked. Inspect details to resolve safely.')}
                                                </AlertDescription>
                                            </div>
                                        </div>
                                        <Button size="sm" variant="outline" onClick={() => setSyncModalOpen(true)}>
                                            {t('View details')}
                                        </Button>
                                    </Alert>
                                )}

                                {stalePayouts > 0 && (
                                    <Alert variant="warning" className="items-center justify-between flex-wrap">
                                        <div className="flex items-start gap-2.5">
                                            <AlertTriangle className="h-4 w-4 shrink-0 mt-0.5" />
                                            <div>
                                                <AlertTitle>
                                                    {t(':count courier payouts waiting over :days days', { count: stalePayouts, days: stalePayoutDays })}
                                                </AlertTitle>
                                                <AlertDescription>
                                                    {t('Pending unsettled amount')}: <strong><MoneyText value={stalePayoutAmount} mode={precision} /></strong>
                                                </AlertDescription>
                                            </div>
                                        </div>
                                        <div className="flex items-center gap-2">
                                            <Button size="sm" variant="outline" asChild>
                                                <Link href="/delivery/ledger">{t('Open Courier Ledger')}</Link>
                                            </Button>
                                            <Button
                                                size="sm"
                                                variant="secondary"
                                                onClick={() => router.post('/finance/payout-task', {}, { preserveScroll: true })}
                                            >
                                                {t('Create follow-up task')}
                                            </Button>
                                        </div>
                                    </Alert>
                                )}

                                <div className="flex flex-wrap items-center gap-2">
                                    {closedThrough ? (
                                        <Badge variant="success">
                                            <Lock className="h-3 w-3" />
                                            <span>{t('Month closed through :month', { month: closedThrough })}</span>
                                        </Badge>
                                    ) : (
                                        <Badge variant="warning">
                                            <Lock className="h-3 w-3" />
                                            <span>{t('Previous month not closed yet')}</span>
                                        </Badge>
                                    )}
                                    {supplierDue > 0 && (
                                        <Link href="/suppliers">
                                            <Badge variant="warning">
                                                <span>{t('Supplier payable')}: <MoneyText value={supplierDue} mode={precision} /></span>
                                            </Badge>
                                        </Link>
                                    )}
                                    {inventoryZeroCostCount > 0 && (
                                        <Link href="/inventory/products">
                                            <Badge variant="destructive">
                                                <span>{t(':count stocked products missing purchase cost', { count: inventoryZeroCostCount })}</span>
                                            </Badge>
                                        </Link>
                                    )}
                                </div>
                            </div>
                        )}

                        {/* QUESTION 1: "আমার হাতে এখন কত টাকা" (Cash, bKash/Nagad, Bank separately + Total) */}
                        <section className="space-y-3">
                            <div className="flex items-center justify-between gap-2 flex-wrap">
                                <div>
                                    <h2 className="text-base font-bold text-foreground">{t('How much money do I have right now?')}</h2>
                                    <p className="text-xs text-muted-foreground">{t('Live balance across Cash, bKash/Nagad, and Bank accounts (all-time cash basis)')}</p>
                                </div>
                                <Button variant="outline" size="sm" asChild>
                                    <Link href="/finance/accounts">
                                        <span>{t('Manage accounts')}</span>
                                        <ArrowRight className="h-3.5 w-3.5" />
                                    </Link>
                                </Button>
                            </div>

                            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3.5">
                                <Card className="fin-hero-plum">
                                    <CardContent className="p-5 space-y-1.5">
                                        <div className="flex items-center justify-between text-xs opacity-90">
                                            <span>{t('Total money in hand & bank')}</span>
                                            <Wallet className="h-4 w-4" />
                                        </div>
                                        <div className="text-2xl sm:text-3xl font-bold tracking-tight">
                                            <MoneyText value={liveTotal} mode={precision} className="text-white" />
                                        </div>
                                        <div className="text-[11px] opacity-85">
                                            {toLocaleDigits(activeAccounts.length)} {activeAccounts.length === 1 ? t('active account') : t('active accounts')} · {t('Cash basis')}
                                        </div>
                                    </CardContent>
                                </Card>

                                <Card>
                                    <CardContent className="p-5 space-y-1.5">
                                        <div className="flex items-center justify-between text-xs text-muted-foreground">
                                            <span>{t('Cash')}</span>
                                            <Banknote className="h-4 w-4 text-primary" />
                                        </div>
                                        <div className="text-2xl font-bold">
                                            <MoneyText value={cashSum} mode={precision} />
                                        </div>
                                        <div className="text-[11px] text-muted-foreground">
                                            {activeAccounts.filter((a) => a.type === 'cash').map((a) => a.name).join(', ') || t('No cash account')}
                                        </div>
                                    </CardContent>
                                </Card>

                                <Card>
                                    <CardContent className="p-5 space-y-1.5">
                                        <div className="flex items-center justify-between text-xs text-muted-foreground">
                                            <span>{t('bKash / Nagad')}</span>
                                            <Smartphone className="h-4 w-4 text-primary" />
                                        </div>
                                        <div className="text-2xl font-bold">
                                            <MoneyText value={mobileSum} mode={precision} />
                                        </div>
                                        <div className="text-[11px] text-muted-foreground">
                                            {activeAccounts.filter((a) => a.type === 'mobile').map((a) => a.name).join(', ') || t('No mobile wallet')}
                                        </div>
                                    </CardContent>
                                </Card>

                                <Card>
                                    <CardContent className="p-5 space-y-1.5">
                                        <div className="flex items-center justify-between text-xs text-muted-foreground">
                                            <span>{t('Bank')}</span>
                                            <Landmark className="h-4 w-4 text-primary" />
                                        </div>
                                        <div className="text-2xl font-bold">
                                            <MoneyText value={bankSum} mode={precision} />
                                        </div>
                                        <div className="text-[11px] text-muted-foreground">
                                            {activeAccounts.filter((a) => a.type === 'bank').map((a) => a.name).join(', ') || t('No bank account')}
                                        </div>
                                    </CardContent>
                                </Card>
                            </div>

                            {showCashRoundingNote && (
                                <p className="text-xs text-muted-foreground">
                                    {t('Note: Minor rounding difference in whole taka view; hover any amount or switch to "With Paisa" for exact figures.')}
                                </p>
                            )}
                        </section>

                        {/* QUESTION 2: "আজ ও এই মাসে আয়-ব্যয়-লাভ" (Period basis clearly written under every number) */}
                        <section className="space-y-3">
                            <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                                <div>
                                    <h2 className="text-base font-bold text-foreground">{t('Income, expenses & net profit')}</h2>
                                    <p className="text-xs text-muted-foreground">{t('Calculated strictly on delivered orders (Delivery Date basis)')}</p>
                                </div>
                                <div className="inline-flex items-center rounded-lg border border-border bg-muted/60 p-0.5 gap-0.5 self-start">
                                    {PERIODS.map((p) => (
                                        <button
                                            key={p.value}
                                            type="button"
                                            onClick={() => setPeriod(p.value)}
                                            className={cn(
                                                'rounded-md px-3 py-1.5 text-xs font-medium transition-all cursor-pointer',
                                                period === p.value
                                                    ? 'bg-primary text-primary-foreground shadow-sm'
                                                    : 'text-muted-foreground hover:text-foreground',
                                            )}
                                        >
                                            {t(p.label)}
                                        </button>
                                    ))}
                                </div>
                            </div>

                            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3.5">
                                <Card>
                                    <CardContent className="p-5 space-y-1.5">
                                        <div className="flex items-center justify-between text-xs text-muted-foreground">
                                            <span>{t('Delivered sales')}</span>
                                            <TrendingUp className="h-4 w-4 fin-ok-text" />
                                        </div>
                                        <div className="text-2xl font-bold">
                                            <MoneyText value={figures?.sales || 0} mode={precision} />
                                        </div>
                                        <div className="text-[11px] text-muted-foreground">
                                            {figures?.deliveredOrders || 0} {t('delivered orders')} · {t('Delivered basis')}
                                        </div>
                                    </CardContent>
                                </Card>

                                <Card>
                                    <CardContent className="p-5 space-y-1.5">
                                        <div className="flex items-center justify-between text-xs text-muted-foreground">
                                            <span>{t('Product & courier cost')}</span>
                                            <Package className="h-4 w-4 text-primary" />
                                        </div>
                                        <div className="text-2xl font-bold">
                                            <MoneyText value={(Number(figures?.productCost || 0) + Number(figures?.courierCharges || 0) + Number(figures?.returnLoss || 0))} mode={precision} />
                                        </div>
                                        <div className="text-[11px] text-muted-foreground">
                                            {t('Goods')} <MoneyText value={figures?.productCost || 0} mode={precision} /> · {t('Courier/RTO')} <MoneyText value={(Number(figures?.courierCharges || 0) + Number(figures?.returnLoss || 0))} mode={precision} />
                                        </div>
                                    </CardContent>
                                </Card>

                                <Card>
                                    <CardContent className="p-5 space-y-1.5">
                                        <div className="flex items-center justify-between text-xs text-muted-foreground">
                                            <span>{t('Operating expenses')}</span>
                                            <Receipt className="h-4 w-4 text-destructive" />
                                        </div>
                                        <div className="text-2xl font-bold text-destructive">
                                            <MoneyText value={figures?.expenses || 0} mode={precision} />
                                        </div>
                                        <div className="text-[11px] text-muted-foreground">
                                            {t('Ads, salary, rent, SMS & damage')} · {t('Expense date basis')}
                                        </div>
                                    </CardContent>
                                </Card>

                                <Card className={cn(isLoss ? 'border-destructive/30 bg-destructive/5' : 'border-emerald-500/30')}>
                                    <CardContent className="p-5 space-y-1.5">
                                        <div className="flex items-center justify-between text-xs text-muted-foreground">
                                            <span>{t('Net profit')}</span>
                                            {isLoss ? <TrendingDown className="h-4 w-4 text-destructive" /> : <TrendingUp className="h-4 w-4 fin-ok-text" />}
                                        </div>
                                        <div className={cn('text-2xl font-bold', isLoss ? 'text-destructive' : 'fin-ok-text')}>
                                            <MoneyText value={profitVal} mode={precision} signed />
                                        </div>
                                        <div className="text-[11px] text-muted-foreground">
                                            {t('Margin')}: <strong>{figures?.margin || 0}%</strong>
                                            {Number(figures?.estimatedCourierOrders || 0) > 0 && ` · ${t('Includes estimated old courier rates')}`}
                                        </div>
                                    </CardContent>
                                </Card>
                            </div>
                        </section>

                        {/* QUESTION 3: "কুরিয়ার, সাপ্লায়ার ও গ্রাহকের বাকি" + Inventory Value */}
                        <section className="space-y-3">
                            <div>
                                <h2 className="text-base font-bold text-foreground">{t('Courier, supplier & customer dues')}</h2>
                                <p className="text-xs text-muted-foreground">{t('Money owed to your shop vs money you owe suppliers right now (all-time balance)')}</p>
                            </div>

                            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3.5">
                                <Card>
                                    <CardContent className="p-5 space-y-2">
                                        <div className="flex items-center justify-between text-xs text-muted-foreground">
                                            <span>{t('Waiting with courier')}</span>
                                            <Truck className="h-4 w-4 text-primary" />
                                        </div>
                                        <div className="text-2xl font-bold">
                                            <MoneyText value={bridge?.still || 0} mode={precision} />
                                        </div>
                                        <div className="text-[11px] text-muted-foreground space-y-0.5">
                                            <div>{t('COD collected')}: <MoneyText value={bridge?.sales || 0} mode={precision} /></div>
                                            <div>{t('Settled')}: <MoneyText value={bridge?.received || 0} mode={precision} /> · {t('Charge')}: <MoneyText value={bridge?.charges || 0} mode={precision} /></div>
                                        </div>
                                        <Link href="/delivery/ledger" className="text-xs text-primary font-medium inline-flex items-center gap-1 pt-1 hover:underline">
                                            <span>{t('Open Courier Ledger')}</span>
                                            <ArrowRight className="h-3 w-3" />
                                        </Link>
                                    </CardContent>
                                </Card>

                                <Card>
                                    <CardContent className="p-5 space-y-2">
                                        <div className="flex items-center justify-between text-xs text-muted-foreground">
                                            <span>{t('Owed to suppliers')}</span>
                                            <Receipt className="h-4 w-4 text-destructive" />
                                        </div>
                                        <div className="text-2xl font-bold text-destructive">
                                            <MoneyText value={supplierDue} mode={precision} />
                                        </div>
                                        <div className="text-[11px] text-muted-foreground">
                                            {t('Unpaid purchase bills net of damaged goods & supplier credit')}
                                        </div>
                                        <Link href="/suppliers" className="text-xs text-primary font-medium inline-flex items-center gap-1 pt-1 hover:underline">
                                            <span>{t('Pay suppliers')}</span>
                                            <ArrowRight className="h-3 w-3" />
                                        </Link>
                                    </CardContent>
                                </Card>

                                <Card>
                                    <CardContent className="p-5 space-y-2">
                                        <div className="flex items-center justify-between text-xs text-muted-foreground">
                                            <span>{t('Customer & POS dues')}</span>
                                            <Users className="h-4 w-4 text-primary" />
                                        </div>
                                        <div className="text-2xl font-bold">
                                            <MoneyText value={dues} mode={precision} />
                                        </div>
                                        <div className="text-[11px] text-muted-foreground">
                                            {duesCount} {t('open orders & POS credit sales')}
                                        </div>
                                        <Link href="/pos" className="text-xs text-primary font-medium inline-flex items-center gap-1 pt-1 hover:underline">
                                            <span>{t('Collect POS dues')}</span>
                                            <ArrowRight className="h-3 w-3" />
                                        </Link>
                                    </CardContent>
                                </Card>

                                <Card>
                                    <CardContent className="p-5 space-y-2">
                                        <div className="flex items-center justify-between text-xs text-muted-foreground">
                                            <span>{t('Stock value in warehouse')}</span>
                                            <Package className="h-4 w-4 text-primary" />
                                        </div>
                                        <div className="text-2xl font-bold">
                                            <MoneyText value={inventoryValue} mode={precision} />
                                        </div>
                                        <div className="text-[11px] text-muted-foreground">
                                            {t('Includes simple & variant stock at purchase cost')}
                                        </div>
                                        <Link href="/inventory/products" className="text-xs text-primary font-medium inline-flex items-center gap-1 pt-1 hover:underline">
                                            <span>{t('Inspect inventory')}</span>
                                            <ArrowRight className="h-3 w-3" />
                                        </Link>
                                    </CardContent>
                                </Card>
                            </div>
                        </section>

                        {/* Optional Daily Cash Closing Card */}
                        {cashAccount && (
                            <Card>
                                <CardHeader className="pb-3">
                                    <div className="flex items-center justify-between gap-2 flex-wrap">
                                        <div className="flex items-center gap-2">
                                            <Scale className="h-4 w-4 text-primary" />
                                            <CardTitle>{t('Daily cash check')} ({cashAccount.name})</CardTitle>
                                            <HelpTip title={t('Daily cash check')}>
                                                {t('Count the actual cash in your drawer at the end of the day and compare it with what Scalenow expects. Any difference is flagged immediately.')}
                                            </HelpTip>
                                        </div>
                                        {closingToday && (
                                            <Badge variant={Math.abs(Number(closingToday.difference || 0)) < 0.01 ? 'success' : 'warning'}>
                                                {Math.abs(Number(closingToday.difference || 0)) < 0.01
                                                    ? t('Matched today')
                                                    : `${t('Difference')}: ${closingToday.difference}`}
                                            </Badge>
                                        )}
                                    </div>
                                </CardHeader>
                                <CardContent>
                                    <form onSubmit={submitDailyClose} className="grid grid-cols-1 sm:grid-cols-4 gap-3 items-end">
                                        <div className="rounded-lg border border-border bg-muted/40 px-3.5 py-2">
                                            <div className="text-[11px] text-muted-foreground">{t('Expected in drawer')}</div>
                                            <div className="text-base font-bold mt-0.5">
                                                <MoneyText value={expectedCash} mode={precision} />
                                            </div>
                                        </div>
                                        <div className="space-y-1">
                                            <Label htmlFor="daily-counted">{t('Counted cash (optional)')} (৳)</Label>
                                            <Input
                                                id="daily-counted"
                                                type="number"
                                                step="0.01"
                                                min="0"
                                                inputMode="decimal"
                                                value={counted}
                                                onChange={(e) => setCounted(e.target.value)}
                                            />
                                        </div>
                                        <div className="rounded-lg border border-border bg-muted/40 px-3.5 py-2">
                                            <div className="text-[11px] text-muted-foreground">{t('Difference')}</div>
                                            <div className={cn('text-base font-bold mt-0.5', cashDiff === null ? 'text-muted-foreground' : Math.abs(cashDiff) < 0.01 ? 'fin-ok-text' : 'text-destructive')}>
                                                {cashDiff === null ? '-' : <MoneyText value={cashDiff} mode={precision} signed />}
                                            </div>
                                        </div>
                                        <Button type="submit" variant="outline">
                                            <CheckCircle2 className="h-4 w-4" />
                                            <span>{t('Save daily check')}</span>
                                        </Button>
                                    </form>
                                </CardContent>
                            </Card>
                        )}

                        {/* Recent Money Movements */}
                        <Card>
                            <CardHeader className="flex flex-row items-center justify-between gap-3 space-y-0 pb-3">
                                <div>
                                    <CardTitle>{t('Recent money movements')}</CardTitle>
                                    <CardDescription>{t('Latest 10 inflows and outflows across all accounts')}</CardDescription>
                                </div>
                                <Button variant="outline" size="sm" asChild>
                                    <Link href="/finance/cash-flow">
                                        <span>{t('See all history')}</span>
                                        <ArrowRight className="h-3.5 w-3.5" />
                                    </Link>
                                </Button>
                            </CardHeader>
                            <CardContent>
                                <RecentTable recent={recent} precision={precision} canSee={canSee} />
                            </CardContent>
                        </Card>
                    </div>
                )}
            </FinanceShell>

            {/* Sync Failures Details Dialog */}
            <Dialog open={syncModalOpen} onOpenChange={setSyncModalOpen}>
                <DialogContent className="max-w-xl">
                    <DialogHeader>
                        <DialogTitle>{t('Unsynced automatic finance entries')}</DialogTitle>
                        <DialogDescription>
                            {t('These events were recorded safely in their own modules, but could not post to Finance (for example because the month was closed).')}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-2 max-h-80 overflow-y-auto">
                        {syncFailures.map((f) => (
                            <div key={f.id} className="rounded-lg border border-border p-3 text-xs space-y-1">
                                <div className="flex items-center justify-between gap-2">
                                    <span className="font-semibold">{f.event_type} (#{f.reference_id})</span>
                                    <Badge variant="destructive">{f.reason}</Badge>
                                </div>
                                <div className="text-muted-foreground">{f.created_at} · {t('Attempts')}: {f.attempts}</div>
                            </div>
                        ))}
                    </div>
                    <DialogFooter>
                        <Button onClick={() => setSyncModalOpen(false)}>{t('Close')}</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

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
