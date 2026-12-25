import React, { useState } from 'react';
import { Link } from '@inertiajs/react';
import axios from 'axios';
import {
    HelpCircle,
    LayoutDashboard,
    Landmark,
    Receipt,
    ArrowLeftRight,
    FileSpreadsheet,
    ArrowUpRight,
    ArrowDownLeft,
    Zap,
    AlertTriangle,
} from 'lucide-react';
import '@/../css/finance-ui.css';
import { cn } from '@/lib/cn';
import { getLocale, t } from '@/lib/i18n';
import {
    formatMoney,
    formatExactTooltip,
    MONEY_MODE_EXACT,
    MONEY_MODE_WHOLE,
    normalizePrecisionMode,
} from '@/lib/moneyFormat';
import { Button } from '@/Components/shadcn/button';
import { Badge } from '@/Components/shadcn/badge';
import { ToggleGroup, ToggleGroupItem } from '@/Components/shadcn/toggle-group';
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/Components/shadcn/tooltip';
import { Popover, PopoverContent, PopoverTrigger } from '@/Components/shadcn/popover';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/Components/shadcn/dialog';
import ModuleSettingsShortcut from '@/Components/ModuleSettingsShortcut';

export function useMoneyPrecision(initialMode = MONEY_MODE_WHOLE) {
    const [mode, setModeState] = useState(() => normalizePrecisionMode(initialMode));
    const [saving, setSaving] = useState(false);

    const setMode = (next) => {
        const clean = normalizePrecisionMode(next);
        if (!next || clean === mode) return;
        setModeState(clean);
        setSaving(true);
        axios.post('/finance/preferences/precision', { mode: clean }).catch(() => {}).finally(() => setSaving(false));
    };

    return [mode, setMode, saving];
}

export function MoneyText({ value, mode = MONEY_MODE_WHOLE, signed = false, ledger = false, className = '' }) {
    const locale = getLocale() === 'bn' ? 'bn' : 'en';
    const display = formatMoney(value, { mode, locale, signed, ledger });
    const exact = formatExactTooltip(value, locale, signed);

    if (normalizePrecisionMode(mode) === MONEY_MODE_EXACT) {
        return <span className={cn('fin-num', className)}>{display}</span>;
    }

    return (
        <Tooltip>
            <TooltipTrigger asChild>
                <span className={cn('fin-num cursor-help underline decoration-dotted decoration-muted-foreground/40 underline-offset-4', className)}>
                    {display}
                </span>
            </TooltipTrigger>
            <TooltipContent>
                <span>{t('Exact amount')}: {exact}</span>
            </TooltipContent>
        </Tooltip>
    );
}

export function HelpTip({ title, children, className = '' }) {
    return (
        <Popover>
            <PopoverTrigger asChild>
                <button
                    type="button"
                    className={cn(
                        'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-medium text-primary bg-secondary hover:bg-secondary/80 transition-colors cursor-pointer',
                        className,
                    )}
                >
                    <HelpCircle className="h-3 w-3 shrink-0" />
                    <span>{t('What is this?')}</span>
                </button>
            </PopoverTrigger>
            <PopoverContent align="start" className="space-y-1.5">
                {title && <div className="font-semibold text-foreground text-xs">{title}</div>}
                <div className="text-xs text-muted-foreground leading-relaxed">{children}</div>
            </PopoverContent>
        </Popover>
    );
}

export const SOURCE_META = {
    manual: { label: 'Manual entry', variant: 'outline' },
    order: { label: 'Order', variant: 'secondary' },
    pos: { label: 'POS Sale', variant: 'secondary' },
    courier: { label: 'Courier Settlement', variant: 'secondary' },
    purchase: { label: 'Supplier Payment', variant: 'warning' },
    payroll: { label: 'Staff Salary', variant: 'secondary' },
    ads: { label: 'Ad Spend', variant: 'secondary' },
    sms: { label: 'SMS Cost', variant: 'muted' },
    warranty: { label: 'Warranty Refund', variant: 'warning' },
    damage: { label: 'Damage Loss', variant: 'destructive' },
};

export function SourceBadge({ source }) {
    const meta = SOURCE_META[source || 'manual'] || { label: source || 'System', variant: 'muted' };
    return <Badge variant={meta.variant}>{t(meta.label)}</Badge>;
}

export function PrecisionToggle({ mode, onChange, disabled = false }) {
    return (
        <ToggleGroup
            type="single"
            value={normalizePrecisionMode(mode)}
            onValueChange={(v) => v && onChange(v)}
            aria-label={t('Money display mode')}
            className="shrink-0"
        >
            <ToggleGroupItem value={MONEY_MODE_WHOLE} disabled={disabled}>
                {t('Whole Taka')}
            </ToggleGroupItem>
            <ToggleGroupItem value={MONEY_MODE_EXACT} disabled={disabled}>
                {t('With Paisa')}
            </ToggleGroupItem>
        </ToggleGroup>
    );
}

export function QuickActionButtons({ onOpen, showQuick = true }) {
    return (
        <div className="flex items-center gap-2 flex-wrap">
            {showQuick && (
                <Button size="sm" onClick={() => onOpen('expense', true)}>
                    <Zap className="h-3.5 w-3.5" />
                    <span>{t('Quick expense')}</span>
                </Button>
            )}
            <Button size="sm" variant={showQuick ? 'outline' : 'default'} onClick={() => onOpen('expense', false)}>
                <ArrowUpRight className="h-3.5 w-3.5" />
                <span>{t('Add expense')}</span>
            </Button>
            <Button size="sm" variant="outline" onClick={() => onOpen('income', false)}>
                <ArrowDownLeft className="h-3.5 w-3.5" />
                <span>{t('Add income')}</span>
            </Button>
            <Button size="sm" variant="outline" onClick={() => onOpen('transfer', false)}>
                <ArrowLeftRight className="h-3.5 w-3.5" />
                <span>{t('Transfer')}</span>
            </Button>
        </div>
    );
}

export function CancelImpactDialog({ open, onOpenChange, txn, mode, onConfirm, processing = false }) {
    if (!txn) return null;
    const locale = getLocale() === 'bn' ? 'bn' : 'en';
    const isOut = txn.direction === 'out';
    const impactSign = isOut ? '+' : '-';
    const formattedAmt = formatMoney(txn.amount, { mode, locale });
    const exactAmt = formatExactTooltip(txn.amount, locale);

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle className="flex items-center gap-2">
                        <AlertTriangle className="h-5 w-5 text-destructive shrink-0" />
                        <span>{t('Cancel this entry?')}</span>
                    </DialogTitle>
                    <DialogDescription>
                        {t('Cancelling keeps the original record crossed out for safety and posts a matching adjustment so your balance stays accurate.')}
                    </DialogDescription>
                </DialogHeader>

                <div className="rounded-xl border border-border bg-muted/40 p-4 space-y-2.5 text-sm">
                    <div className="flex items-center justify-between gap-2">
                        <span className="text-muted-foreground text-xs">{t('Entry')}</span>
                        <span className="font-medium text-right">{txn.note || txn.category || t('Manual entry')}</span>
                    </div>
                    <div className="flex items-center justify-between gap-2">
                        <span className="text-muted-foreground text-xs">{t('Account affected')}</span>
                        <span className="font-semibold">{txn.account || t('Account')}</span>
                    </div>
                    <div className="flex items-center justify-between gap-2 pt-2 border-t border-border">
                        <span className="text-muted-foreground text-xs">{t('Balance change')}</span>
                        <span className={cn('font-bold fin-num', isOut ? 'fin-ok-text' : 'text-destructive')}>
                            {impactSign}{formattedAmt}
                            {mode === MONEY_MODE_WHOLE && formattedAmt !== exactAmt ? ` (${exactAmt})` : ''}
                        </span>
                    </div>
                    <p className="text-[11px] text-muted-foreground pt-1">
                        {isOut
                            ? t(':account balance will increase by :amount.', { account: txn.account || t('Account'), amount: formattedAmt })
                            : t(':account balance will decrease by :amount.', { account: txn.account || t('Account'), amount: formattedAmt })}
                    </p>
                </div>

                <DialogFooter>
                    <Button variant="outline" onClick={() => onOpenChange(false)} disabled={processing}>
                        {t('Keep entry')}
                    </Button>
                    <Button variant="destructive" onClick={() => onConfirm(txn)} disabled={processing}>
                        {t('Yes, cancel entry')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

const NAV_ITEMS = [
    { key: 'dashboard', href: '/finance', label: 'Finance Dashboard', icon: LayoutDashboard },
    { key: 'accounts', href: '/finance/accounts', label: 'Accounts & Bank', icon: Landmark },
    { key: 'income-expense', href: '/finance/income-expense', label: 'Income & Expense', icon: Receipt },
    { key: 'cash-flow', href: '/finance/cash-flow', label: 'Cash Flow', icon: ArrowLeftRight },
    { key: 'reports', href: '/reports', label: 'Profit & Loss', icon: FileSpreadsheet },
];

export default function FinanceShell({
    title,
    subtitle,
    activeNav = 'dashboard',
    precision,
    onPrecisionChange,
    canSee = true,
    actions,
    children,
}) {
    return (
        <TooltipProvider delayDuration={180}>
            <div className="fin-ui w-full max-w-[1380px] mx-auto px-3 sm:px-6 py-4 sm:py-6 space-y-5">
                {/* Header */}
                <header className="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                    <div className="space-y-1 min-w-0">
                        <h1 className="text-2xl font-bold tracking-tight text-foreground leading-tight">{title}</h1>
                        {subtitle && <p className="text-sm text-muted-foreground max-w-2xl">{subtitle}</p>}
                    </div>
                    <div className="flex flex-wrap items-center gap-2 shrink-0">
                        {canSee && onPrecisionChange && (
                            <PrecisionToggle mode={precision} onChange={onPrecisionChange} />
                        )}
                        <ModuleSettingsShortcut href="/settings?group=gateway" label={t('Finance Settings')} className="sn-btn" />
                        {actions}
                    </div>
                </header>

                {/* Clean Sub-Navigation */}
                <nav aria-label={t('Finance sections')} className="flex items-center gap-1.5 overflow-x-auto pb-1 border-b border-border">
                    {NAV_ITEMS.filter((item) => canSee || item.key !== 'reports').map((item) => {
                        const Icon = item.icon;
                        const active = activeNav === item.key;
                        return (
                            <Link
                                key={item.key}
                                href={item.href}
                                className={cn(
                                    'inline-flex items-center gap-1.5 rounded-lg px-3 py-2 text-xs font-medium whitespace-nowrap transition-colors',
                                    active
                                        ? 'bg-primary text-primary-foreground shadow-sm'
                                        : 'text-muted-foreground hover:bg-secondary hover:text-secondary-foreground',
                                )}
                            >
                                <Icon className="h-3.5 w-3.5 shrink-0" />
                                <span>{t(item.label)}</span>
                            </Link>
                        );
                    })}
                </nav>

                {children}
            </div>
        </TooltipProvider>
    );
}
