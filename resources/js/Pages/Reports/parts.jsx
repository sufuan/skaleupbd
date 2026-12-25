import React, { useEffect, useMemo, useRef, useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import {
    Download,
    FileSpreadsheet,
    Printer,
    TrendingUp,
    TrendingDown,
    Calendar,
    BarChart3,
    Scale,
    Clock,
    Package,
    ShoppingBag,
    Truck,
    Users,
    UserCheck,
    PhoneCall,
    Boxes,
} from 'lucide-react';
import '@/../css/finance-ui.css';
import { cn } from '@/lib/cn';
import { getLocale, t } from '@/lib/i18n';
import { formatMoney, MONEY_MODE_WHOLE, toBanglaDigits } from '@/lib/moneyFormat';
import { Button } from '@/Components/shadcn/button';
import { Input } from '@/Components/shadcn/input';
import { Badge } from '@/Components/shadcn/badge';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/Components/shadcn/card';
import { TooltipProvider } from '@/Components/shadcn/tooltip';
import { MoneyText, PrecisionToggle, useMoneyPrecision } from '@/Pages/Finance/FinanceShell';

export { MoneyText, PrecisionToggle, useMoneyPrecision };

export const fmt = (n, mode = MONEY_MODE_WHOLE) =>
    formatMoney(n, { mode, locale: getLocale() === 'bn' ? 'bn' : 'en' });

export const fmtNum = (n) => {
    const str = Math.round(Number(n || 0)).toLocaleString('en-IN');
    return getLocale() === 'bn' ? toBanglaDigits(str) : str;
};

export const fmtSigned = (n, mode = MONEY_MODE_WHOLE) =>
    formatMoney(n, { mode, locale: getLocale() === 'bn' ? 'bn' : 'en', signed: true });

export const fmtPct = (n) => {
    const s = `${Number(n || 0)}%`;
    return getLocale() === 'bn' ? toBanglaDigits(s) : s;
};

const PRESETS = [
    { v: 'today', label: 'Today' },
    { v: 'yesterday', label: 'Yesterday' },
    { v: '7d', label: 'Last 7 days' },
    { v: '30d', label: 'Last 30 days' },
    { v: 'month', label: 'This month' },
    { v: 'last_month', label: 'Last month' },
    { v: 'year', label: 'This year' },
];

const REPORT_NAV = [
    { href: '/reports', label: 'Profit & Loss', icon: BarChart3 },
    { href: '/reports/financial-position', label: 'Financial Position', icon: Scale },
    { href: '/reports/aging', label: 'Aging', icon: Clock },
    { href: '/reports/valuation', label: 'Stock Value', icon: Boxes },
    { href: '/reports/order', label: 'Orders', icon: ShoppingBag },
    { href: '/reports/product', label: 'Products', icon: Package },
    { href: '/reports/courier', label: 'Couriers', icon: Truck },
    { href: '/reports/customer', label: 'Customers', icon: Users },
    { href: '/reports/employee', label: 'Team', icon: UserCheck },
    { href: '/reports/call', label: 'Calls', icon: PhoneCall },
];

const BASIS_LABELS = {
    delivered: 'Delivered Date basis',
    created: 'Order Date basis',
    shipped: 'Shipped Date basis',
    approved: 'Approved Date basis',
    cash: 'Cash & Balance Sheet basis',
    snapshot: 'Current Snapshot (all-time)',
};

export function DeltaBadge({ pct }) {
    if (pct === null || pct === undefined) return null;
    const positive = pct >= 0;
    return (
        <Badge variant={positive ? 'success' : 'destructive'} className="text-[10px]">
            {positive ? <TrendingUp className="h-3 w-3" /> : <TrendingDown className="h-3 w-3" />}
            <span>{positive ? '+' : ''}{fmtPct(pct)} {t('vs prev')}</span>
        </Badge>
    );
}

export function ReportsShell({
    title,
    sub,
    preset = 'month',
    from = '',
    to = '',
    base = '/reports',
    exportKey = '',
    dateBasis = 'delivered',
    allowBasisToggle = false,
    hideDatePicker = false,
    precision,
    onPrecisionChange,
    children,
}) {
    const { props } = usePage();
    const activePillRef = useRef(null);
    const [customFrom, setCustomFrom] = useState(from || '');
    const [customTo, setCustomTo] = useState(to || '');

    const navItems = useMemo(() => {
        const isAdmin = Boolean(props?.auth?.user?.is_platform_admin);
        const sections = props?.nav?.sections || [];
        const hasHref = (href) => sections.some((sec) =>
            (sec.items || []).some((it) => it?.href === href || (it.children || []).some((c) => c?.href === href)),
        );
        return REPORT_NAV.filter((item) => {
            if (item.href !== '/reports/call') return true;
            return isAdmin || base === '/reports/call' || sections.length === 0 || hasHref('/reports/call');
        });
    }, [props?.auth?.user?.is_platform_admin, props?.nav?.sections, base]);

    useEffect(() => {
        try {
            activePillRef.current?.scrollIntoView({ inline: 'center', block: 'nearest' });
        } catch { /* ignore */ }
    }, [base]);

    const navigate = (extra = {}) => {
        const params = {
            preset,
            ...(allowBasisToggle ? { basis: dateBasis } : {}),
            ...(preset === 'custom' ? { from: customFrom, to: customTo } : {}),
            ...extra,
        };
        if (params.preset && params.preset !== 'custom') {
            delete params.from;
            delete params.to;
        }
        router.get(base, params, { preserveScroll: true });
    };

    const applyCustom = (e) => {
        e.preventDefault();
        if (!customFrom || !customTo) return;
        router.get(base, {
            preset: 'custom',
            from: customFrom,
            to: customTo,
            ...(allowBasisToggle ? { basis: dateBasis } : {}),
        }, { preserveScroll: true });
    };

    const exportQuery = new URLSearchParams({
        preset,
        mode: precision || MONEY_MODE_WHOLE,
        ...(preset === 'custom' && customFrom && customTo ? { from: customFrom, to: customTo } : {}),
        ...(allowBasisToggle ? { basis: dateBasis } : {}),
    }).toString();

    return (
        <TooltipProvider delayDuration={180}>
            <div className="fin-ui w-full max-w-[1380px] mx-auto px-3 sm:px-6 py-4 sm:py-6 space-y-5">
                {/* Header */}
                <header className="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                    <div className="space-y-1.5 min-w-0">
                        <div className="flex items-center gap-2 flex-wrap">
                            <h1 className="text-2xl font-bold tracking-tight text-foreground">{t(title)}</h1>
                            <Badge variant="secondary">
                                <Calendar className="h-3 w-3" />
                                <span>{t(BASIS_LABELS[dateBasis] || 'Delivered Date basis')}</span>
                            </Badge>
                        </div>
                        {sub && <p className="text-sm text-muted-foreground max-w-2xl">{t(sub)}</p>}
                    </div>

                    <div className="flex flex-wrap items-center gap-2 shrink-0 no-print">
                        {onPrecisionChange && (
                            <PrecisionToggle mode={precision} onChange={onPrecisionChange} />
                        )}
                        <Button variant="outline" size="sm" onClick={() => typeof window !== 'undefined' && window.print()}>
                            <Printer className="h-3.5 w-3.5" />
                            <span>{t('Print')}</span>
                        </Button>
                        {exportKey && (
                            <>
                                <Button variant="outline" size="sm" asChild>
                                    <a href={`/reports/${exportKey}/export?${exportQuery}&format=csv`}>
                                        <Download className="h-3.5 w-3.5" />
                                        <span>{t('CSV')}</span>
                                    </a>
                                </Button>
                                <Button size="sm" asChild>
                                    <a href={`/reports/${exportKey}/export?${exportQuery}&format=xlsx`}>
                                        <FileSpreadsheet className="h-3.5 w-3.5" />
                                        <span>{t('Excel')}</span>
                                    </a>
                                </Button>
                            </>
                        )}
                    </div>
                </header>

                {/* Sub-Navigation across accessible Reports */}
                <nav aria-label={t('Report sections')} className="flex items-center gap-1.5 overflow-x-auto pb-1.5 border-b border-border no-print">
                    {navItems.map((item) => {
                        const Icon = item.icon;
                        const active = base === item.href || (item.href === '/reports' && base === '/reports/pl');
                        return (
                            <Link
                                key={item.href}
                                ref={active ? activePillRef : null}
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

                {/* Date Range & Basis Toolbar */}
                {!hideDatePicker && (
                    <Card className="no-print">
                        <CardContent className="p-3.5 flex flex-col xl:flex-row xl:items-center xl:justify-between gap-3">
                            <div className="flex items-center gap-1 flex-wrap">
                                {PRESETS.map((p) => (
                                    <button
                                        key={p.v}
                                        type="button"
                                        onClick={() => navigate({ preset: p.v })}
                                        className={cn(
                                            'rounded-md px-2.5 py-1.5 text-xs font-medium transition-colors cursor-pointer',
                                            preset === p.v
                                                ? 'bg-primary text-primary-foreground shadow-sm'
                                                : 'bg-muted/70 text-muted-foreground hover:text-foreground',
                                        )}
                                    >
                                        {t(p.label)}
                                    </button>
                                ))}
                            </div>

                            <div className="flex flex-wrap items-center gap-2">
                                {allowBasisToggle && (
                                    <div className="inline-flex items-center rounded-lg border border-border bg-muted/60 p-0.5 gap-0.5">
                                        <button
                                            type="button"
                                            onClick={() => navigate({ basis: 'created' })}
                                            className={cn(
                                                'rounded-md px-2.5 py-1 text-xs font-medium cursor-pointer',
                                                dateBasis === 'created' ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground',
                                            )}
                                        >
                                            {t('Order Date')}
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => navigate({ basis: 'delivered' })}
                                            className={cn(
                                                'rounded-md px-2.5 py-1 text-xs font-medium cursor-pointer',
                                                dateBasis === 'delivered' ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground',
                                            )}
                                        >
                                            {t('Delivered Date')}
                                        </button>
                                    </div>
                                )}

                                <form onSubmit={applyCustom} className="flex items-center gap-1.5 flex-wrap">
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
                            </div>
                        </CardContent>
                    </Card>
                )}

                {children}
            </div>
        </TooltipProvider>
    );
}

// Keep RepHead alias for backward compatibility
export function RepHead(props) {
    return <ReportsShell {...props} />;
}

export function ReportBarChart({ title, subtitle, items = [] }) {
    if (!items || items.length === 0) return null;
    const maxVal = Math.max(1, ...items.map((it) => Math.abs(Number(it.value || 0))));

    return (
        <Card>
            <CardHeader className="pb-3">
                <CardTitle>{title}</CardTitle>
                {subtitle && <CardDescription>{subtitle}</CardDescription>}
            </CardHeader>
            <CardContent className="space-y-3">
                {items.map((it, idx) => {
                    const rawVal = Math.abs(Number(it.value || 0));
                    const pct = rawVal > 0 ? Math.max(3, Math.round((rawVal / maxVal) * 100)) : 0;
                    const tone = it.tone || (Number(it.value || 0) < 0 ? 'bad' : 'brand');
                    return (
                        <div key={it.key || idx} className={cn('space-y-1.5', it.highlight && 'rounded-lg bg-secondary/50 p-2.5 border border-primary/20')}>
                            <div className="flex items-center justify-between gap-2 text-xs">
                                <span className={cn('font-medium truncate', it.highlight && 'font-bold text-primary')}>{it.label}</span>
                                <span className={cn(
                                    'font-semibold fin-num shrink-0',
                                    tone === 'bad' ? 'text-destructive' : tone === 'ok' ? 'fin-ok-text' : 'text-foreground',
                                )}>
                                    {it.displayValue}
                                    {it.secondary ? <span className="text-muted-foreground font-normal"> · {it.secondary}</span> : null}
                                </span>
                            </div>
                            <div className="h-2 w-full rounded-full bg-muted overflow-hidden">
                                {pct > 0 && (
                                    <div
                                        className={cn(
                                            'h-full rounded-full transition-all',
                                            tone === 'bad' ? 'bg-destructive' : tone === 'ok' ? 'bg-emerald-600' : tone === 'warn' ? 'bg-amber-500' : 'bg-primary',
                                        )}
                                        style={{ width: `${pct}%` }}
                                    />
                                )}
                            </div>
                        </div>
                    );
                })}
            </CardContent>
        </Card>
    );
}
