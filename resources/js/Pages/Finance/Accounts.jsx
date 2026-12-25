import React, { useMemo, useState } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    Banknote,
    Smartphone,
    Landmark,
    Plus,
    Pencil,
    ArrowRight,
    Wallet,
    Trash2,
    AlertCircle,
    Check,
    Power,
    ShieldCheck,
    Building2,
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
import { Textarea } from '@/Components/shadcn/textarea';
import { Badge } from '@/Components/shadcn/badge';
import { Alert, AlertDescription, AlertTitle } from '@/Components/shadcn/alert';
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
    HelpTip,
    MoneyText,
    QuickActionButtons,
    useMoneyPrecision,
} from './FinanceShell';
import EntrySheet from './EntrySheet';

const ACCOUNT_TYPES = [
    { value: 'cash', label: 'Cash', icon: Banknote, desc: 'Shop cash drawer or petty cash' },
    { value: 'mobile', label: 'bKash / Nagad', icon: Smartphone, desc: 'Mobile banking wallets (bKash, Nagad, Rocket)' },
    { value: 'bank', label: 'Bank', icon: Landmark, desc: 'Business bank accounts' },
];

const TYPE_MAP = Object.fromEntries(ACCOUNT_TYPES.map((item) => [item.value, item]));

export default function FinanceAccounts({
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
    const [addOpen, setAddOpen] = useState(false);
    const [editAcc, setEditAcc] = useState(null);
    const [deleteAcc, setDeleteAcc] = useState(null);

    const addForm = useForm({
        name: '',
        type: 'mobile',
        opening_balance: '0',
        bank_name: '',
        account_number: '',
        branch_name: '',
        routing_number: '',
        note: '',
    });

    const editForm = useForm({
        name: '',
        type: 'cash',
        opening_balance: '0',
        active: true,
        bank_name: '',
        account_number: '',
        branch_name: '',
        routing_number: '',
        note: '',
    });

    const activeAccounts = useMemo(() => accounts.filter((a) => a.active !== false), [accounts]);
    const cashAccounts = useMemo(() => activeAccounts.filter((a) => a.type === 'cash'), [activeAccounts]);
    const mobileAccounts = useMemo(() => activeAccounts.filter((a) => a.type === 'mobile'), [activeAccounts]);
    const bankAccounts = useMemo(() => activeAccounts.filter((a) => a.type === 'bank'), [activeAccounts]);

    const sumBal = (list) => list.reduce((s, a) => s + (Number(a.balance) || 0), 0);
    const totalBalance = useMemo(() => sumBal(activeAccounts), [activeAccounts]);
    const todayInSum = useMemo(() => activeAccounts.reduce((s, a) => s + (Number(a.today_in) || 0), 0), [activeAccounts]);
    const todayOutSum = useMemo(() => activeAccounts.reduce((s, a) => s + (Number(a.today_out) || 0), 0), [activeAccounts]);
    const showRoundingNote = useMemo(
        () => canSee && hasRoundingDifference(totalBalance, activeAccounts.map((a) => a.balance), precision),
        [canSee, totalBalance, activeAccounts, precision],
    );

    const openEdit = (a) => {
        setEditAcc(a);
        editForm.clearErrors();
        editForm.setData({
            name: a.name || '',
            type: a.type || 'cash',
            opening_balance: a.opening !== null && a.opening !== undefined ? String(a.opening) : '0',
            active: a.active !== false,
            bank_name: a.bank_name || '',
            account_number: a.account_number || '',
            branch_name: a.branch_name || '',
            routing_number: a.routing_number || '',
            note: a.note || '',
        });
    };

    const submitAdd = (e) => {
        e.preventDefault();
        addForm.post('/finance/accounts', {
            preserveScroll: true,
            onSuccess: () => {
                addForm.reset();
                setAddOpen(false);
            },
        });
    };

    const submitEdit = (e) => {
        e.preventDefault();
        if (!editAcc) return;
        editForm.patch(`/finance/accounts/${editAcc.id}`, {
            preserveScroll: true,
            onSuccess: () => setEditAcc(null),
        });
    };

    const toggleActive = (a) => {
        router.patch(
            `/finance/accounts/${a.id}`,
            { name: a.name, type: a.type, active: !a.active },
            { preserveScroll: true },
        );
    };

    const confirmDelete = () => {
        if (!deleteAcc) return;
        router.delete(`/finance/accounts/${deleteAcc.id}`, {
            preserveScroll: true,
            onSuccess: () => setDeleteAcc(null),
        });
    };

    const renderBankFields = (form, prefix) => {
        if (form.data.type === 'cash') return null;
        const isBank = form.data.type === 'bank';
        return (
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 rounded-xl border border-border bg-muted/35 p-3.5">
                <div className="sm:col-span-2 flex items-center gap-1.5 text-xs font-semibold text-foreground">
                    <Building2 className="h-3.5 w-3.5 text-primary" />
                    <span>{isBank ? t('Bank account details (optional)') : t('Wallet details (optional)')}</span>
                </div>
                {isBank && (
                    <div className="space-y-1.5">
                        <Label htmlFor={`${prefix}-bank-name`}>{t('Bank name')}</Label>
                        <Input
                            id={`${prefix}-bank-name`}
                            placeholder={t('e.g. Dutch-Bangla Bank')}
                            value={form.data.bank_name}
                            onChange={(e) => form.setData('bank_name', e.target.value)}
                        />
                    </div>
                )}
                <div className="space-y-1.5">
                    <Label htmlFor={`${prefix}-acc-num`}>
                        {isBank ? t('Account number') : t('Wallet number')}
                    </Label>
                    <Input
                        id={`${prefix}-acc-num`}
                        placeholder={isBank ? '101.110.0045123' : '017XXXXXXXX'}
                        value={form.data.account_number}
                        onChange={(e) => form.setData('account_number', e.target.value)}
                    />
                </div>
                {isBank && (
                    <>
                        <div className="space-y-1.5">
                            <Label htmlFor={`${prefix}-branch`}>{t('Branch name')}</Label>
                            <Input
                                id={`${prefix}-branch`}
                                placeholder={t('e.g. Dhanmondi Branch')}
                                value={form.data.branch_name}
                                onChange={(e) => form.setData('branch_name', e.target.value)}
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor={`${prefix}-routing`}>{t('Routing number')}</Label>
                            <Input
                                id={`${prefix}-routing`}
                                placeholder="090261188"
                                value={form.data.routing_number}
                                onChange={(e) => form.setData('routing_number', e.target.value)}
                            />
                        </div>
                    </>
                )}
            </div>
        );
    };

    return (
        <AppLayout title={t('Accounts & Bank')}>
            <Head title={t('Accounts & Bank')} />

            <FinanceShell
                title={t('Accounts & Bank')}
                subtitle={t('Every cash drawer, bKash, Nagad, and bank account where your shop holds money.')}
                activeNav="accounts"
                precision={precision}
                onPrecisionChange={setPrecision}
                canSee={canSee}
                actions={
                    <div className="flex items-center gap-2 flex-wrap">
                        <QuickActionButtons
                            showQuick={false}
                            onOpen={(kind, quick) => setSheetState({ open: true, kind, quick })}
                        />
                        {canSee && (
                            <Button
                                size="sm"
                                onClick={() => {
                                    addForm.clearErrors();
                                    setAddOpen(true);
                                }}
                            >
                                <Plus className="h-4 w-4" />
                                <span>{t('Add account')}</span>
                            </Button>
                        )}
                    </div>
                }
            >
                {!canSee ? (
                    <Alert variant="info">
                        <ShieldCheck className="h-5 w-5 text-primary shrink-0 mt-0.5" />
                        <div>
                            <AlertTitle>{t('Balances hidden for entry-only access')}</AlertTitle>
                            <AlertDescription>
                                {t('You can record transactions using these accounts, while account balances and settings are visible to the shop owner only.')}
                            </AlertDescription>
                        </div>
                    </Alert>
                ) : (
                    <>
                        {/* Summary KPI Strip */}
                        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3.5">
                            <Card className="fin-hero-plum">
                                <CardContent className="p-4 space-y-1.5">
                                    <div className="flex items-center justify-between text-xs opacity-90">
                                        <span>{t('Total active balance')}</span>
                                        <Wallet className="h-4 w-4" />
                                    </div>
                                    <div className="text-2xl font-bold tracking-tight">
                                        <MoneyText value={totalBalance} mode={precision} className="text-white" />
                                    </div>
                                    <div className="text-[11px] opacity-85">
                                        {toLocaleDigits(activeAccounts.length)} {activeAccounts.length === 1 ? t('active account') : t('active accounts')}
                                    </div>
                                </CardContent>
                            </Card>

                            <Card>
                                <CardContent className="p-4 space-y-1.5">
                                    <div className="flex items-center justify-between text-xs text-muted-foreground">
                                        <span>{t('Cash in hand')}</span>
                                        <Banknote className="h-4 w-4 text-primary" />
                                    </div>
                                    <div className="text-xl font-bold">
                                        <MoneyText value={sumBal(cashAccounts)} mode={precision} />
                                    </div>
                                    <div className="text-[11px] text-muted-foreground">
                                        {toLocaleDigits(cashAccounts.length)} {cashAccounts.length === 1 ? t('account') : t('accounts')}
                                    </div>
                                </CardContent>
                            </Card>

                            <Card>
                                <CardContent className="p-4 space-y-1.5">
                                    <div className="flex items-center justify-between text-xs text-muted-foreground">
                                        <span>{t('bKash / Nagad')}</span>
                                        <Smartphone className="h-4 w-4 text-primary" />
                                    </div>
                                    <div className="text-xl font-bold">
                                        <MoneyText value={sumBal(mobileAccounts)} mode={precision} />
                                    </div>
                                    <div className="text-[11px] text-muted-foreground">
                                        {toLocaleDigits(mobileAccounts.length)} {mobileAccounts.length === 1 ? t('wallet') : t('wallets')}
                                    </div>
                                </CardContent>
                            </Card>

                            <Card>
                                <CardContent className="p-4 space-y-1.5">
                                    <div className="flex items-center justify-between text-xs text-muted-foreground">
                                        <span>{t('Bank accounts')}</span>
                                        <Landmark className="h-4 w-4 text-primary" />
                                    </div>
                                    <div className="text-xl font-bold">
                                        <MoneyText value={sumBal(bankAccounts)} mode={precision} />
                                    </div>
                                    <div className="text-[11px] text-muted-foreground">
                                        {t('Today')}: <span className="fin-ok-text font-medium">+<MoneyText value={todayInSum} mode={precision} /></span> / <span className="text-destructive font-medium">-<MoneyText value={todayOutSum} mode={precision} /></span>
                                    </div>
                                </CardContent>
                            </Card>
                        </div>

                        {showRoundingNote && (
                            <p className="text-xs text-muted-foreground">
                                {t('Note: Small ৳1 difference between the total and individual rounded cards is due to paisa rounding. Switch to "With Paisa" to inspect exact decimals.')}
                            </p>
                        )}
                    </>
                )}

                {/* Accounts Grid */}
                {accounts.length === 0 ? (
                    <Card>
                        <CardContent className="py-12 flex flex-col items-center text-center gap-3">
                            <div className="h-12 w-12 rounded-2xl bg-secondary flex items-center justify-center text-primary">
                                <Wallet className="h-6 w-6" />
                            </div>
                            <div className="space-y-1">
                                <h3 className="text-base font-semibold">{t('No accounts added yet')}</h3>
                                <p className="text-xs text-muted-foreground max-w-sm">
                                    {t('Add your cash drawer, bKash, Nagad, or bank account so every Taka in your shop is tracked automatically.')}
                                </p>
                            </div>
                            {canSee && (
                                <Button onClick={() => setAddOpen(true)}>
                                    <Plus className="h-4 w-4" />
                                    <span>{t('Add first account')}</span>
                                </Button>
                            )}
                        </CardContent>
                    </Card>
                ) : (
                    <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
                        {accounts.map((a) => {
                            const meta = TYPE_MAP[a.type] || TYPE_MAP.cash;
                            const Icon = meta.icon;
                            const isActive = a.active !== false;
                            return (
                                <Card key={a.id} className={cn('flex flex-col justify-between transition-shadow hover:shadow-md', !isActive && 'opacity-70 bg-muted/30')}>
                                    <CardHeader className="pb-3">
                                        <div className="flex items-start justify-between gap-3">
                                            <div className="flex items-center gap-2.5 min-w-0">
                                                <div className="h-10 w-10 rounded-xl bg-secondary text-primary flex items-center justify-center shrink-0">
                                                    <Icon className="h-5 w-5" />
                                                </div>
                                                <div className="min-w-0">
                                                    <CardTitle className="truncate">{a.name}</CardTitle>
                                                    <div className="flex items-center gap-1.5 mt-1 flex-wrap">
                                                        <Badge variant="secondary">{t(meta.label)}</Badge>
                                                        <Badge variant={isActive ? 'success' : 'muted'}>
                                                            {isActive ? t('Active') : t('Inactive')}
                                                        </Badge>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </CardHeader>

                                    <CardContent className="space-y-3">
                                        {canSee && (
                                            <div className="rounded-xl bg-muted/50 px-3.5 py-3 flex items-baseline justify-between gap-2">
                                                <span className="text-xs text-muted-foreground">{t('Current balance')}</span>
                                                <span className={cn('text-xl font-bold', Number(a.balance) < 0 ? 'text-destructive' : 'text-foreground')}>
                                                    <MoneyText value={a.balance} mode={precision} />
                                                </span>
                                            </div>
                                        )}

                                        {canSee && (
                                            <div className="grid grid-cols-2 gap-2 text-xs">
                                                <div className="rounded-lg border border-border px-3 py-2">
                                                    <div className="text-[11px] text-muted-foreground">{t('Today money in')}</div>
                                                    <div className="font-semibold fin-ok-text mt-0.5">
                                                        +<MoneyText value={a.today_in} mode={precision} />
                                                    </div>
                                                </div>
                                                <div className="rounded-lg border border-border px-3 py-2">
                                                    <div className="text-[11px] text-muted-foreground">{t('Today money out')}</div>
                                                    <div className="font-semibold text-destructive mt-0.5">
                                                        -<MoneyText value={a.today_out} mode={precision} />
                                                    </div>
                                                </div>
                                            </div>
                                        )}

                                        {/* Bank / Wallet Metadata */}
                                        {(a.bank_name || a.account_number || a.branch_name || a.routing_number || a.note) && (
                                            <div className="rounded-lg border border-border/80 bg-card px-3 py-2.5 space-y-1 text-xs">
                                                {a.bank_name && (
                                                    <div className="flex justify-between gap-2">
                                                        <span className="text-muted-foreground">{t('Bank')}</span>
                                                        <span className="font-medium text-right">{a.bank_name}</span>
                                                    </div>
                                                )}
                                                {a.account_number && (
                                                    <div className="flex justify-between gap-2">
                                                        <span className="text-muted-foreground">{t('Account no.')}</span>
                                                        <span className="font-mono font-medium text-right">{a.account_number}</span>
                                                    </div>
                                                )}
                                                {a.branch_name && (
                                                    <div className="flex justify-between gap-2">
                                                        <span className="text-muted-foreground">{t('Branch')}</span>
                                                        <span className="font-medium text-right">{a.branch_name}</span>
                                                    </div>
                                                )}
                                                {a.routing_number && (
                                                    <div className="flex justify-between gap-2">
                                                        <span className="text-muted-foreground">{t('Routing')}</span>
                                                        <span className="font-mono font-medium text-right">{a.routing_number}</span>
                                                    </div>
                                                )}
                                                {a.note && (
                                                    <p className="text-[11px] text-muted-foreground pt-1 border-t border-border/60">{a.note}</p>
                                                )}
                                            </div>
                                        )}

                                        {/* Actions */}
                                        <div className="flex items-center justify-between gap-2 pt-2 border-t border-border">
                                            <Button variant="outline" size="sm" asChild>
                                                <Link href={`/finance/cash-flow?account=${a.id}`}>
                                                    <span>{t('View history')}</span>
                                                    <ArrowRight className="h-3.5 w-3.5" />
                                                </Link>
                                            </Button>

                                            {canSee && (
                                                <div className="flex items-center gap-1">
                                                    <Button variant="ghost" size="sm" onClick={() => openEdit(a)}>
                                                        <Pencil className="h-3.5 w-3.5" />
                                                        <span>{t('Edit')}</span>
                                                    </Button>
                                                    <Button
                                                        variant="ghost"
                                                        size="icon"
                                                        title={isActive ? t('Switch off account') : t('Switch on account')}
                                                        onClick={() => toggleActive(a)}
                                                    >
                                                        <Power className={cn('h-4 w-4', isActive ? 'fin-ok-text' : 'text-muted-foreground')} />
                                                    </Button>
                                                    {a.can_delete && (
                                                        <Button
                                                            variant="ghost"
                                                            size="icon"
                                                            title={t('Delete unused account')}
                                                            onClick={() => setDeleteAcc(a)}
                                                            className="text-destructive hover:text-destructive"
                                                        >
                                                            <Trash2 className="h-4 w-4" />
                                                        </Button>
                                                    )}
                                                </div>
                                            )}
                                        </div>
                                    </CardContent>
                                </Card>
                            );
                        })}
                    </div>
                )}
            </FinanceShell>

            {/* Centered Add Account Modal */}
            <Dialog open={addOpen} onOpenChange={setAddOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('Add a new account')}</DialogTitle>
                        <DialogDescription>
                            {t('Add your cash box, bKash/Nagad wallet, or business bank account.')}
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={submitAdd} className="space-y-4">
                        {Object.keys(addForm.errors || {}).length > 0 && (
                            <Alert variant="destructive">
                                <AlertCircle className="h-4 w-4 shrink-0 mt-0.5" />
                                <AlertDescription>{Object.values(addForm.errors)[0]}</AlertDescription>
                            </Alert>
                        )}

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                            <div className="space-y-1.5 sm:col-span-2">
                                <Label htmlFor="add-acc-name">{t('Account name')}</Label>
                                <Input
                                    id="add-acc-name"
                                    placeholder={t('e.g. bKash Merchant, Shop Cash, DBBL Current')}
                                    value={addForm.data.name}
                                    onChange={(e) => addForm.setData('name', e.target.value)}
                                    required
                                />
                            </div>

                            <div className="space-y-1.5">
                                <Label>{t('Account type')}</Label>
                                <Select value={addForm.data.type} onValueChange={(v) => addForm.setData('type', v)}>
                                    <SelectTrigger>
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {ACCOUNT_TYPES.map((item) => (
                                            <SelectItem key={item.value} value={item.value}>{t(item.label)}</SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>

                            <div className="space-y-1.5">
                                <div className="flex items-center justify-between gap-2">
                                    <Label htmlFor="add-acc-open">{t('Opening balance')} (৳)</Label>
                                    <HelpTip title={t('Opening balance')}>
                                        {t('Money you already had before starting on Scalenow Bd. It sets your starting balance and is never counted as sales or profit.')}
                                    </HelpTip>
                                </div>
                                <Input
                                    id="add-acc-open"
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    inputMode="decimal"
                                    value={addForm.data.opening_balance}
                                    onChange={(e) => addForm.setData('opening_balance', e.target.value)}
                                />
                            </div>
                        </div>

                        {renderBankFields(addForm, 'add')}

                        <div className="space-y-1.5">
                            <Label htmlFor="add-acc-note">{t('Note')} ({t('Optional')})</Label>
                            <Textarea
                                id="add-acc-note"
                                rows={2}
                                placeholder={t('Short note about who uses this account or settlement schedule')}
                                value={addForm.data.note}
                                onChange={(e) => addForm.setData('note', e.target.value)}
                            />
                        </div>

                        <DialogFooter>
                            <Button variant="outline" onClick={() => setAddOpen(false)}>{t('Cancel')}</Button>
                            <Button type="submit" disabled={addForm.processing}>
                                <Check className="h-4 w-4" />
                                <span>{t('Save account')}</span>
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Centered Edit Account Modal */}
            <Dialog open={Boolean(editAcc)} onOpenChange={(v) => { if (!v) setEditAcc(null); }}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('Edit account')}: {editAcc?.name}</DialogTitle>
                        <DialogDescription>
                            {t('Update account name, bank details, opening balance, or switch it on/off.')}
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={submitEdit} className="space-y-4">
                        {Object.keys(editForm.errors || {}).length > 0 && (
                            <Alert variant="destructive">
                                <AlertCircle className="h-4 w-4 shrink-0 mt-0.5" />
                                <AlertDescription>{Object.values(editForm.errors)[0]}</AlertDescription>
                            </Alert>
                        )}

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                            <div className="space-y-1.5 sm:col-span-2">
                                <Label htmlFor="edit-acc-name">{t('Account name')}</Label>
                                <Input
                                    id="edit-acc-name"
                                    value={editForm.data.name}
                                    onChange={(e) => editForm.setData('name', e.target.value)}
                                    required
                                />
                            </div>

                            <div className="space-y-1.5">
                                <Label>{t('Account type')}</Label>
                                <Select value={editForm.data.type} onValueChange={(v) => editForm.setData('type', v)}>
                                    <SelectTrigger>
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {ACCOUNT_TYPES.map((item) => (
                                            <SelectItem key={item.value} value={item.value}>{t(item.label)}</SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>

                            <div className="space-y-1.5">
                                <div className="flex items-center justify-between gap-2">
                                    <Label htmlFor="edit-acc-open">{t('Opening balance')} (৳)</Label>
                                    <HelpTip title={t('Opening balance rule')}>
                                        {closedThrough
                                            ? t('Previous months are closed through :month, so opening balance cannot be changed directly.', { month: closedThrough })
                                            : t('Adjusting opening balance updates the starting balance only and never counts as profit.')}
                                    </HelpTip>
                                </div>
                                <Input
                                    id="edit-acc-open"
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    inputMode="decimal"
                                    disabled={Boolean(closedThrough)}
                                    value={editForm.data.opening_balance}
                                    onChange={(e) => editForm.setData('opening_balance', e.target.value)}
                                />
                            </div>
                        </div>

                        {renderBankFields(editForm, 'edit')}

                        <div className="space-y-1.5">
                            <Label htmlFor="edit-acc-note">{t('Note')}</Label>
                            <Textarea
                                id="edit-acc-note"
                                rows={2}
                                value={editForm.data.note}
                                onChange={(e) => editForm.setData('note', e.target.value)}
                            />
                        </div>

                        <label className="flex items-center gap-2.5 rounded-lg border border-border px-3 py-2.5 text-sm cursor-pointer">
                            <input
                                type="checkbox"
                                className="rounded border-input text-primary focus:ring-ring"
                                checked={editForm.data.active}
                                onChange={(e) => editForm.setData('active', e.target.checked)}
                            />
                            <div>
                                <div className="font-medium text-xs">{t('Active account')}</div>
                                <div className="text-[11px] text-muted-foreground">
                                    {t('Switched-off accounts disappear from entry dropdowns while keeping past history intact.')}
                                </div>
                            </div>
                        </label>

                        <DialogFooter>
                            <Button variant="outline" onClick={() => setEditAcc(null)}>{t('Cancel')}</Button>
                            <Button type="submit" disabled={editForm.processing}>
                                <Check className="h-4 w-4" />
                                <span>{t('Save changes')}</span>
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Safe Delete Unused Account Confirmation */}
            <Dialog open={Boolean(deleteAcc)} onOpenChange={(v) => { if (!v) setDeleteAcc(null); }}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('Delete unused account?')}</DialogTitle>
                        <DialogDescription>
                            {t('":name" has no transaction history yet and can be permanently removed. Accounts with history can only be switched off.', { name: deleteAcc?.name || '' })}
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDeleteAcc(null)}>{t('Cancel')}</Button>
                        <Button variant="destructive" onClick={confirmDelete}>
                            <Trash2 className="h-4 w-4" />
                            <span>{t('Delete account')}</span>
                        </Button>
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
