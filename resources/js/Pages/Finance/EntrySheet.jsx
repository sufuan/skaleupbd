import React, { useEffect, useMemo, useState } from 'react';
import { Link, useForm } from '@inertiajs/react';
import {
    ArrowUpRight,
    ArrowDownLeft,
    ArrowLeftRight,
    Landmark,
    Wallet,
    UserPlus,
    UserMinus,
    Truck,
    AlertCircle,
    Zap,
    Check,
} from 'lucide-react';
import { cn } from '@/lib/cn';
import { getLocale, t } from '@/lib/i18n';
import { dhakaToday } from '@/lib/dhakaDate';
import { formatMoney, MONEY_MODE_WHOLE } from '@/lib/moneyFormat';
import { validateFinanceEntry } from '@/lib/step12Modules';
import { Button } from '@/Components/shadcn/button';
import { Input } from '@/Components/shadcn/input';
import { Label } from '@/Components/shadcn/label';
import { Alert, AlertDescription } from '@/Components/shadcn/alert';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetFooter,
    SheetHeader,
    SheetTitle,
} from '@/Components/shadcn/sheet';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/Components/shadcn/select';

const KINDS = [
    { v: 'expense', label: 'Expense', icon: ArrowUpRight },
    { v: 'income', label: 'Income', icon: ArrowDownLeft },
    { v: 'transfer', label: 'Account transfer', icon: ArrowLeftRight },
    { v: 'deposit', label: 'Deposit to bank', icon: Landmark },
    { v: 'withdrawal', label: 'Withdraw from bank', icon: Wallet },
    { v: 'owner_in', label: 'Owner puts money in', icon: UserPlus },
    { v: 'owner_out', label: 'Owner takes money out', icon: UserMinus },
    { v: 'courier_payout', label: 'Courier payout received', icon: Truck },
];

export default function EntrySheet({
    open,
    initialKind = 'expense',
    quickExpense = false,
    accounts = [],
    categories = [],
    recentCategoryIds = [],
    courierMethods = [],
    precision = MONEY_MODE_WHOLE,
    canSee = true,
    onClose,
}) {
    const locale = getLocale() === 'bn' ? 'bn' : 'en';
    const activeAccounts = useMemo(() => accounts.filter((a) => a.active !== false), [accounts]);
    const defaultFrom = activeAccounts[0]?.id ? String(activeAccounts[0].id) : '';
    const defaultTo = activeAccounts[1]?.id ? String(activeAccounts[1].id) : '';

    const form = useForm({
        kind: initialKind,
        amount: '',
        account_id: defaultFrom,
        to_account_id: defaultTo,
        category_id: '',
        courier_method_id: '',
        note: '',
        txn_date: dhakaToday(),
    });

    const [clientError, setClientError] = useState('');
    const [isQuickMode, setIsQuickMode] = useState(Boolean(quickExpense));

    useEffect(() => {
        if (!open) return;
        setClientError('');
        setIsQuickMode(Boolean(quickExpense && initialKind === 'expense'));
        const validFrom = activeAccounts.some((a) => String(a.id) === String(form.data.account_id))
            ? String(form.data.account_id)
            : defaultFrom;
        const otherAcc = activeAccounts.find((a) => String(a.id) !== validFrom);
        const validTo = otherAcc ? String(otherAcc.id) : '';
        form.setData((d) => ({
            ...d,
            kind: initialKind,
            account_id: validFrom,
            to_account_id: validTo,
            category_id: '',
            courier_method_id: courierMethods[0]?.id ? String(courierMethods[0].id) : '',
            txn_date: dhakaToday(),
        }));
    }, [open, initialKind, quickExpense, defaultFrom, defaultTo]);

    const needsTo = ['transfer', 'deposit', 'withdrawal'].includes(form.data.kind);
    const needsCat = ['expense', 'income'].includes(form.data.kind);
    const isCourier = form.data.kind === 'courier_payout';
    const cats = useMemo(
        () => categories.filter((c) => c.kind === (form.data.kind === 'income' ? 'income' : 'expense')),
        [categories, form.data.kind],
    );

    const orderedExpenseCats = useMemo(() => {
        const exp = categories.filter((c) => c.kind === 'expense');
        const recentSet = new Map(recentCategoryIds.map((id, idx) => [Number(id), idx]));
        return [...exp].sort((a, b) => {
            const ra = recentSet.has(Number(a.id)) ? recentSet.get(Number(a.id)) : 999;
            const rb = recentSet.has(Number(b.id)) ? recentSet.get(Number(b.id)) : 999;
            return ra - rb;
        });
    }, [categories, recentCategoryIds]);

    const transferImpossible = needsTo && activeAccounts.length < 2;
    const sameAccountTransfer = needsTo && form.data.account_id && form.data.account_id === form.data.to_account_id;

    const accountLabel = (a) => {
        if (!canSee || a.balance === null || a.balance === undefined) return a.name;
        return `${a.name} (${formatMoney(a.balance, { mode: precision, locale })})`;
    };

    const submit = (e) => {
        e.preventDefault();
        if (transferImpossible) {
            setClientError(t('You need at least two active accounts to make a transfer, deposit, or withdrawal.'));
            return;
        }
        if (sameAccountTransfer) {
            setClientError(t('Transfer within the same account is not possible.'));
            return;
        }
        const check = validateFinanceEntry(form.data);
        if (!check.valid) {
            setClientError(t(check.error));
            return;
        }
        if (isCourier && courierMethods.length > 0 && !form.data.courier_method_id) {
            setClientError(t('Please select a courier method to link this payout safely.'));
            return;
        }
        setClientError('');
        form.post('/finance/transactions', {
            preserveScroll: true,
            onSuccess: () => {
                form.reset('amount', 'note');
                setClientError('');
                onClose();
            },
        });
    };

    const serverErr = Object.values(form.errors || {})[0];

    return (
        <Sheet open={Boolean(open)} onOpenChange={(v) => { if (!v) onClose(); }}>
            <SheetContent side="right" className="sm:max-w-lg">
                <SheetHeader>
                    <SheetTitle className="flex items-center gap-2">
                        {isQuickMode ? <Zap className="h-4 w-4 text-primary" /> : null}
                        <span>{isQuickMode ? t('Quick expense (3 taps)') : t('Record money entry')}</span>
                    </SheetTitle>
                    <SheetDescription>
                        {isQuickMode
                            ? t('Pick a category, type the amount, and save in seconds.')
                            : t('Record cash, bKash, Nagad, bank, or linked courier money movements.')}
                    </SheetDescription>
                </SheetHeader>

                <form onSubmit={submit} className="flex flex-col flex-1 gap-4">
                    {/* Quick Expense Mode vs Full Form Toggle */}
                    {form.data.kind === 'expense' && (
                        <div className="flex items-center justify-between gap-2 rounded-lg bg-secondary/60 px-3 py-2 text-xs">
                            <span className="font-medium text-secondary-foreground">
                                {isQuickMode ? t('3-tap quick mode') : t('Full entry form')}
                            </span>
                            <button
                                type="button"
                                className="text-primary font-semibold hover:underline cursor-pointer"
                                onClick={() => setIsQuickMode((v) => !v)}
                            >
                                {isQuickMode ? t('Switch to all entry types') : t('Use 3-tap quick expense')}
                            </button>
                        </div>
                    )}

                    {/* Kind Picker (hidden in 3-tap quick expense mode) */}
                    {!isQuickMode && (
                        <div className="grid grid-cols-2 gap-2" role="radiogroup" aria-label={t('Transaction type')}>
                            {KINDS.map((k) => {
                                const Icon = k.icon;
                                const active = form.data.kind === k.v;
                                return (
                                    <button
                                        key={k.v}
                                        type="button"
                                        role="radio"
                                        aria-checked={active}
                                        onClick={() => {
                                            setClientError('');
                                            form.setData((d) => ({
                                                ...d,
                                                kind: k.v,
                                                category_id: '',
                                            }));
                                        }}
                                        className={cn(
                                            'flex items-center gap-2 rounded-lg border px-3 py-2.5 text-left text-xs font-medium transition-all cursor-pointer min-h-[42px]',
                                            active
                                                ? 'border-primary bg-primary text-primary-foreground shadow-sm'
                                                : 'border-border bg-card text-foreground hover:bg-secondary/70',
                                        )}
                                    >
                                        <Icon className="h-3.5 w-3.5 shrink-0" />
                                        <span className="leading-tight">{t(k.label)}</span>
                                    </button>
                                );
                            })}
                        </div>
                    )}

                    {/* 3-Tap Quick Expense Category Chips (Recent categories on top!) */}
                    {isQuickMode && (
                        <div className="space-y-2">
                            <Label>{t('1. Pick expense category')}</Label>
                            <div className="grid grid-cols-2 sm:grid-cols-3 gap-2">
                                {orderedExpenseCats.slice(0, 9).map((c) => {
                                    const picked = String(form.data.category_id) === String(c.id);
                                    return (
                                        <button
                                            key={c.id}
                                            type="button"
                                            onClick={() => {
                                                setClientError('');
                                                form.setData('category_id', String(c.id));
                                            }}
                                            className={cn(
                                                'flex items-center justify-between gap-1 rounded-lg border px-3 py-2.5 text-xs font-medium transition-all cursor-pointer min-h-[42px]',
                                                picked
                                                    ? 'border-primary bg-primary text-primary-foreground shadow-sm'
                                                    : 'border-border bg-card text-foreground hover:bg-secondary',
                                            )}
                                        >
                                            <span className="truncate">{c.name}</span>
                                            {picked && <Check className="h-3.5 w-3.5 shrink-0" />}
                                        </button>
                                    );
                                })}
                            </div>
                        </div>
                    )}

                    {(clientError || serverErr) && (
                        <Alert variant="destructive">
                            <AlertCircle className="h-4 w-4 shrink-0 mt-0.5" />
                            <AlertDescription>{clientError || serverErr}</AlertDescription>
                        </Alert>
                    )}

                    {transferImpossible && (
                        <Alert variant="warning">
                            <AlertCircle className="h-4 w-4 shrink-0 mt-0.5" />
                            <AlertDescription>
                                {t('You currently have fewer than 2 active accounts. Add a second account in Accounts & Bank first to record a transfer.')}
                            </AlertDescription>
                        </Alert>
                    )}

                    {activeAccounts.length === 0 && (
                        <Alert variant="warning">
                            <AlertCircle className="h-4 w-4 shrink-0 mt-0.5" />
                            <AlertDescription>
                                {t('No active account found. Please add or activate an account first.')}
                            </AlertDescription>
                        </Alert>
                    )}

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        <div className="space-y-1.5">
                            <Label htmlFor="fin-amount">{isQuickMode ? t('2. Amount (৳)') : `${t('Amount')} (৳)`}</Label>
                            <Input
                                id="fin-amount"
                                type="number"
                                step="0.01"
                                min="0.01"
                                inputMode="decimal"
                                required
                                autoFocus
                                placeholder="0.00"
                                className="fin-num text-base font-semibold"
                                value={form.data.amount}
                                onChange={(e) => {
                                    setClientError('');
                                    form.setData('amount', e.target.value);
                                }}
                            />
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="fin-date">{t('Date')}</Label>
                            <Input
                                id="fin-date"
                                type="date"
                                value={form.data.txn_date}
                                onChange={(e) => form.setData('txn_date', e.target.value)}
                                required
                            />
                        </div>

                        <div className="space-y-1.5 sm:col-span-2">
                            <Label>{needsTo ? t('From account') : t('Account')}</Label>
                            <Select
                                value={String(form.data.account_id || '')}
                                onValueChange={(val) => {
                                    setClientError('');
                                    form.setData((d) => {
                                        const nextTo = d.to_account_id === val
                                            ? String(activeAccounts.find((a) => String(a.id) !== val)?.id || '')
                                            : d.to_account_id;
                                        return { ...d, account_id: val, to_account_id: nextTo };
                                    });
                                }}
                            >
                                <SelectTrigger>
                                    <SelectValue placeholder={t('Select account')} />
                                </SelectTrigger>
                                <SelectContent>
                                    {activeAccounts.map((a) => (
                                        <SelectItem key={a.id} value={String(a.id)}>
                                            {accountLabel(a)}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>

                        {needsTo && !transferImpossible && (
                            <div className="space-y-1.5 sm:col-span-2">
                                <Label>{t('To account')}</Label>
                                <Select
                                    value={String(form.data.to_account_id || '')}
                                    onValueChange={(val) => {
                                        setClientError('');
                                        form.setData('to_account_id', val);
                                    }}
                                >
                                    <SelectTrigger>
                                        <SelectValue placeholder={t('Select destination account')} />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {activeAccounts
                                            .filter((a) => String(a.id) !== String(form.data.account_id))
                                            .map((a) => (
                                                <SelectItem key={a.id} value={String(a.id)}>
                                                    {accountLabel(a)}
                                                </SelectItem>
                                            ))}
                                    </SelectContent>
                                </Select>
                            </div>
                        )}

                        {needsCat && !isQuickMode && (
                            <div className="space-y-1.5 sm:col-span-2">
                                <Label>{t('Category')}</Label>
                                <Select
                                    value={String(form.data.category_id || '')}
                                    onValueChange={(val) => {
                                        setClientError('');
                                        form.setData('category_id', val);
                                    }}
                                >
                                    <SelectTrigger>
                                        <SelectValue placeholder={t('Choose category...')} />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {cats.map((c) => (
                                            <SelectItem key={c.id} value={String(c.id)}>
                                                {c.name}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                        )}

                        {isCourier && courierMethods.length > 0 && (
                            <div className="space-y-1.5 sm:col-span-2">
                                <Label>{t('Courier')}</Label>
                                <Select
                                    value={String(form.data.courier_method_id || '')}
                                    onValueChange={(val) => {
                                        setClientError('');
                                        form.setData('courier_method_id', val);
                                    }}
                                >
                                    <SelectTrigger>
                                        <SelectValue placeholder={t('Select courier')} />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {courierMethods.map((m) => (
                                            <SelectItem key={m.id} value={String(m.id)}>
                                                {m.name}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <p className="text-[11px] text-muted-foreground">
                                    {t('Automatically synced with Courier Ledger so courier money is never counted twice.')}{' '}
                                    <Link href="/delivery/ledger" className="text-primary underline">
                                        {t('Open Courier Ledger')}
                                    </Link>
                                </p>
                            </div>
                        )}

                        <div className="space-y-1.5 sm:col-span-2">
                            <Label htmlFor="fin-note">{t('Note')} ({t('Optional')})</Label>
                            <Input
                                id="fin-note"
                                type="text"
                                placeholder={t('e.g. Facebook ads bill, packaging tape, shop rent')}
                                value={form.data.note}
                                onChange={(e) => form.setData('note', e.target.value)}
                            />
                        </div>
                    </div>

                    <SheetFooter>
                        <Button variant="outline" onClick={onClose} disabled={form.processing}>
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" disabled={form.processing || transferImpossible || activeAccounts.length === 0}>
                            <Check className="h-4 w-4" />
                            <span>{isQuickMode ? t('3. Save expense') : t('Save entry')}</span>
                        </Button>
                    </SheetFooter>
                </form>
            </SheetContent>
        </Sheet>
    );
}

// Re-export legacy helper names so any external imports stay compatible
export function FinActions({ onOpen }) {
    return (
        <div className="flex items-center gap-2 flex-wrap">
            <Button size="sm" onClick={() => onOpen('expense')}>
                <ArrowUpRight className="h-3.5 w-3.5" />
                <span>{t('Add expense')}</span>
            </Button>
            <Button size="sm" variant="outline" onClick={() => onOpen('income')}>
                <ArrowDownLeft className="h-3.5 w-3.5" />
                <span>{t('Add income')}</span>
            </Button>
            <Button size="sm" variant="outline" onClick={() => onOpen('transfer')}>
                <ArrowLeftRight className="h-3.5 w-3.5" />
                <span>{t('Transfer')}</span>
            </Button>
        </div>
    );
}

export const fmt = (n) => formatMoney(n, { mode: MONEY_MODE_WHOLE, locale: getLocale(), currency: false });
export const fmtSigned = (n) => formatMoney(n, { mode: MONEY_MODE_WHOLE, locale: getLocale(), signed: true });
export const fmtMoney = (n) => formatMoney(n, { mode: MONEY_MODE_WHOLE, locale: getLocale() });
