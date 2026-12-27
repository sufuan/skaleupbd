import React, { useMemo, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import {
    ArrowLeft,
    ArrowUpRight,
    Calendar,
    Coins,
    Receipt,
    ShoppingBag,
    TrendingDown,
    TrendingUp,
    Wallet,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/Components/shadcn/card';
import { Badge } from '@/Components/shadcn/badge';
import { Button } from '@/Components/shadcn/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/Components/shadcn/table';
import { getLocale, t } from '@/lib/i18n';
import { tk, toLocaleDigits } from '@/lib/money';

const PRESETS = [
    { key: 'today', label: 'Today' },
    { key: 'yesterday', label: 'Yesterday' },
    { key: '7d', label: 'Last 7 days' },
    { key: '30d', label: 'Last 30 days' },
    { key: 'month', label: 'This month' },
];

const SECTIONS = [
    { key: 'sales', label: 'Sales & Delivered' },
    { key: 'orders', label: 'All Orders' },
    { key: 'cash_in', label: 'Cash Received' },
    { key: 'customer_due', label: 'Customer Due' },
    { key: 'expenses', label: 'Expenses & Outflow' },
    { key: 'profit', label: 'Profit & COGS' },
    { key: 'cash_hand', label: 'Cash in Hand' },
    { key: 'courier', label: 'Courier Orders' },
];

const fmtNum = (n) => toLocaleDigits(Math.round(Number(n || 0)).toLocaleString('en-IN'));
const fmtMoney = (n) => {
    const val = Math.round(Number(n || 0));
    return val < 0 ? `-${tk(Math.abs(val))}` : tk(val);
};

export default function DashboardLedger({
    section = 'sales',
    preset = 'today',
    from = '',
    to = '',
    channel = 'all',
    data = {},
}) {
    const isBn = getLocale() === 'bn';
    const [customFrom, setCustomFrom] = useState(from || '');
    const [customTo, setCustomTo] = useState(to || '');

    const summary = data?.summary || {};
    const orders = Array.isArray(data?.orders) ? data.orders : [];
    const inflows = Array.isArray(data?.inflows) ? data.inflows : [];
    const outflows = Array.isArray(data?.outflows) ? data.outflows : [];

    const navigate = (patch = {}) => {
        const next = {
            section,
            preset,
            channel,
            ...(preset === 'custom' ? { from: customFrom, to: customTo } : {}),
            ...patch,
        };
        if (next.preset && next.preset !== 'custom') {
            delete next.from;
            delete next.to;
        }
        router.get('/dashboard/ledger', next, { preserveScroll: true });
    };

    const applyCustom = (e) => {
        e.preventDefault();
        if (!customFrom || !customTo) return;
        router.get('/dashboard/ledger', {
            section,
            preset: 'custom',
            from: customFrom,
            to: customTo,
            channel,
        }, { preserveScroll: true });
    };

    const filteredOrders = useMemo(() => {
        if (section === 'sales' || section === 'profit') {
            return orders.filter((o) => o.status === 'Delivered');
        }
        if (section === 'customer_due') {
            return orders.filter((o) => Number(o.due_amount || 0) > 0.005);
        }
        if (section === 'courier') {
            return orders.filter((o) => o.channel !== 'POS');
        }
        return orders;
    }, [orders, section]);

    const showOrdersTable = ['sales', 'orders', 'customer_due', 'profit', 'courier'].includes(section);
    const showInflowsTable = ['cash_in', 'cash_hand'].includes(section);
    const showOutflowsTable = ['expenses', 'cash_hand'].includes(section);

    return (
        <AppLayout title={t('Daily Ledger Details')}>
            <Head title={t('Daily Ledger Details')} />
            <div className="fin-ui max-w-[1440px] mx-auto px-4 sm:px-6 py-5 space-y-5">
                {/* Top Header */}
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="space-y-1">
                        <div className="flex items-center gap-2 flex-wrap">
                            <Link href="/dashboard">
                                <Button variant="outline" size="sm" data-testid="ledger-back-dashboard">
                                    <ArrowLeft className="h-3.5 w-3.5" />
                                    <span>{t('Back to Dashboard')}</span>
                                </Button>
                            </Link>
                            <Badge variant="secondary" className="font-mono text-[11px]">
                                {toLocaleDigits(from)} {from !== to ? `→ ${toLocaleDigits(to)}` : ''}
                            </Badge>
                        </div>
                        <h1 className="text-xl sm:text-2xl font-extrabold tracking-tight text-foreground mt-1">
                            {isBn ? 'হিসাবের বিস্তারিত বিবরণ' : t('Daily Ledger Breakdown')}
                        </h1>
                        <p className="text-xs text-muted-foreground">
                            {isBn
                                ? 'প্রতিটি অর্ডার, প্রোডাক্টের সংখ্যা, হাতে আসা টাকা, বাকি ও খরচের ভাঙা হিসাব।'
                                : t('Itemized breakdown of orders, product quantities, cash received, customer dues, and expenses.')}
                        </p>
                    </div>
                    <div className="flex items-center gap-2">
                        <Link href="/reports">
                            <Button variant="outline" size="sm">
                                <span>{t('Full Reports')}</span>
                                <ArrowUpRight className="h-3.5 w-3.5" />
                            </Button>
                        </Link>
                    </div>
                </div>

                {/* Filter Bar: Date Presets + Custom Range + Channel */}
                <Card>
                    <CardContent className="p-4 space-y-3">
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <div className="flex flex-wrap items-center gap-1.5" role="group" aria-label={t('Date range presets')}>
                                {PRESETS.map((p) => (
                                    <Button
                                        key={p.key}
                                        type="button"
                                        size="sm"
                                        variant={preset === p.key ? 'default' : 'outline'}
                                        onClick={() => navigate({ preset: p.key })}
                                        data-testid={`ledger-preset-${p.key}`}
                                    >
                                        {t(p.label)}
                                    </Button>
                                ))}
                            </div>

                            <form onSubmit={applyCustom} className="flex flex-wrap items-center gap-2">
                                <Calendar className="h-4 w-4 text-muted-foreground hidden sm:block" />
                                <input
                                    type="date"
                                    className="sn-input h-8 text-xs w-36"
                                    value={customFrom}
                                    onChange={(e) => setCustomFrom(e.target.value)}
                                />
                                <span className="text-xs text-muted-foreground">–</span>
                                <input
                                    type="date"
                                    className="sn-input h-8 text-xs w-36"
                                    value={customTo}
                                    onChange={(e) => setCustomTo(e.target.value)}
                                />
                                <Button type="submit" size="sm" variant="secondary">{t('Apply')}</Button>
                            </form>
                        </div>

                        <div className="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-border">
                            <div className="flex flex-wrap items-center gap-1.5" role="tablist">
                                {SECTIONS.map((s) => (
                                    <button
                                        key={s.key}
                                        type="button"
                                        role="tab"
                                        aria-selected={section === s.key}
                                        onClick={() => navigate({ section: s.key })}
                                        data-testid={`ledger-section-${s.key}`}
                                        className={`px-3 py-1.5 rounded-lg text-xs font-semibold transition-colors cursor-pointer ${
                                            section === s.key
                                                ? 'bg-primary text-primary-foreground'
                                                : 'bg-muted text-muted-foreground hover:text-foreground'
                                        }`}
                                    >
                                        {t(s.label)}
                                    </button>
                                ))}
                            </div>

                            {showOrdersTable && (
                                <div className="flex items-center gap-1.5">
                                    {[
                                        { key: 'all', label: t('All Channels') },
                                        { key: 'pos', label: 'POS' },
                                        { key: 'web', label: t('Web / Online') },
                                    ].map((ch) => (
                                        <button
                                            key={ch.key}
                                            type="button"
                                            onClick={() => navigate({ channel: ch.key })}
                                            className={`px-2.5 py-1 rounded-md text-xs font-semibold border cursor-pointer ${
                                                channel === ch.key
                                                    ? 'border-primary bg-secondary text-primary'
                                                    : 'border-border bg-card text-muted-foreground hover:text-foreground'
                                            }`}
                                        >
                                            {ch.label}
                                        </button>
                                    ))}
                                </div>
                            )}
                        </div>
                    </CardContent>
                </Card>

                {/* Reconciled 6-Card Summary Strip */}
                <div className="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-6 gap-3">
                    {[
                        { key: 'sales', label: isBn ? 'মোট বিক্রি' : t('Delivered Sales'), val: fmtMoney(summary.sales_total), sub: `${fmtNum(summary.sales_orders_count)} ${t('orders')} · ${fmtNum(summary.sales_units_count)} ${t('pcs')}` },
                        { key: 'cash_in', label: isBn ? 'টাকা হাতে এসেছে' : t('Cash Received'), val: fmtMoney(summary.cash_in), sub: `POS ${fmtMoney(summary.pos_received)} · Web ${fmtMoney(summary.web_received)}` },
                        { key: 'customer_due', label: isBn ? 'কাস্টমার বাকি' : t('Customer Due'), val: fmtMoney(summary.customer_due), sub: `${fmtNum(summary.due_orders_count)} ${t('orders with due')}` },
                        { key: 'expenses', label: isBn ? 'মোট খরচ গেছে' : t('Total Outflow'), val: fmtMoney(summary.cash_out), sub: `${t('Supplier')} ${fmtMoney(summary.supplier_paid)} · OpEx ${fmtMoney(summary.opex_paid)}` },
                        { key: 'profit', label: isBn ? 'মোট লাভ' : t('Net Profit'), val: fmtMoney(summary.profit), sub: `${t('COGS')} ${fmtMoney(summary.cogs)}` },
                        { key: 'cash_hand', label: isBn ? 'এখন হাতে টাকা' : t('Net Cash in Hand'), val: fmtMoney(summary.net_cash_hand), sub: `${t('Till')}: ${fmtMoney(summary.total_till_balance)}`, highlight: true },
                    ].map((card) => (
                        <button
                            key={card.key}
                            type="button"
                            onClick={() => navigate({ section: card.key })}
                            className={`text-left rounded-xl border p-3.5 transition-all cursor-pointer ${
                                section === card.key
                                    ? 'border-primary ring-2 ring-primary/20 bg-secondary/40'
                                    : card.highlight
                                        ? 'border-primary/30 bg-card'
                                        : 'border-border bg-card hover:border-primary/40'
                            }`}
                        >
                            <div className="text-[11px] font-semibold text-muted-foreground">{card.label}</div>
                            <div className="text-lg font-extrabold text-foreground sn-num mt-0.5">{card.val}</div>
                            <div className="text-[11px] text-muted-foreground truncate mt-0.5">{card.sub}</div>
                        </button>
                    ))}
                </div>

                {/* Orders / Sales / Due / Profit / Courier Itemized Table */}
                {showOrdersTable && (
                    <Card>
                        <CardHeader className="pb-3">
                            <div className="flex items-center justify-between flex-wrap gap-2">
                                <div>
                                    <CardTitle className="flex items-center gap-2 text-base">
                                        <ShoppingBag className="h-4 w-4 text-primary" />
                                        <span>{t(SECTIONS.find((s) => s.key === section)?.label || 'Orders')}</span>
                                    </CardTitle>
                                    <CardDescription>
                                        {fmtNum(filteredOrders.length)} {t('orders')} · {fmtNum(filteredOrders.reduce((s, o) => s + Number(o.total_qty || 0), 0))} {t('total units')}
                                    </CardDescription>
                                </div>
                            </div>
                        </CardHeader>
                        <CardContent>
                            {filteredOrders.length === 0 ? (
                                <div className="py-10 text-center text-sm text-muted-foreground">
                                    {t('No matching orders in this date range.')}
                                </div>
                            ) : (
                                <div className="overflow-x-auto">
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>{t('Invoice')}</TableHead>
                                                <TableHead>{t('Channel')}</TableHead>
                                                <TableHead>{t('Customer')}</TableHead>
                                                <TableHead>{t('Items (Qty × Price)')}</TableHead>
                                                <TableHead>{t('Status')}</TableHead>
                                                <TableHead className="text-right">{t('Total')}</TableHead>
                                                <TableHead className="text-right">{t('Paid')}</TableHead>
                                                <TableHead className="text-right">{t('Due')}</TableHead>
                                                <TableHead className="text-right">{t('Cost / Profit')}</TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {filteredOrders.map((o) => (
                                                <TableRow key={o.id}>
                                                    <TableCell className="whitespace-nowrap">
                                                        <Link href={`/orders/${o.id}`} className="font-mono font-bold text-primary hover:underline">
                                                            {o.invoice}
                                                        </Link>
                                                        <div className="text-[11px] text-muted-foreground sn-num">{o.date} · {o.time}</div>
                                                    </TableCell>
                                                    <TableCell>
                                                        <Badge variant={o.channel === 'POS' ? 'secondary' : 'outline'}>
                                                            {o.channel}
                                                        </Badge>
                                                    </TableCell>
                                                    <td>
                                                        <div className="font-semibold text-xs text-foreground">{o.customer_name}</div>
                                                        {o.customer_phone && (
                                                            <div className="text-[11px] font-mono text-muted-foreground">{toLocaleDigits(o.customer_phone)}</div>
                                                        )}
                                                    </td>
                                                    <TableCell>
                                                        <div className="space-y-0.5 text-xs">
                                                            {(o.items || []).map((it, idx) => (
                                                                <div key={idx} className="sn-num">
                                                                    <span className="font-semibold text-foreground">{it.name}</span>{' '}
                                                                    <span className="text-muted-foreground">
                                                                        × {fmtNum(it.qty)} @ {fmtMoney(it.price)}
                                                                        {section === 'profit' ? ` (cost ${fmtMoney(it.cost)})` : ''}
                                                                    </span>
                                                                </div>
                                                            ))}
                                                        </div>
                                                    </TableCell>
                                                    <TableCell>
                                                        <Badge variant={o.status === 'Delivered' ? 'success' : o.status === 'Cancelled' ? 'destructive' : 'secondary'}>
                                                            {t(o.status)}
                                                        </Badge>
                                                    </TableCell>
                                                    <TableCell className="text-right font-bold sn-num">{fmtMoney(o.grand_total)}</TableCell>
                                                    <TableCell className="text-right font-semibold text-emerald-700 sn-num">{fmtMoney(o.paid_amount)}</TableCell>
                                                    <TableCell className={`text-right font-semibold sn-num ${Number(o.due_amount) > 0 ? 'text-destructive' : 'text-muted-foreground'}`}>
                                                        {Number(o.due_amount) > 0 ? fmtMoney(o.due_amount) : '—'}
                                                    </TableCell>
                                                    <TableCell className="text-right sn-num">
                                                        <div className="text-xs text-muted-foreground">{t('COGS')}: {fmtMoney(o.cogs)}</div>
                                                        {o.status === 'Delivered' && (
                                                            <div className={`text-xs font-bold ${Number(o.profit) >= 0 ? 'text-emerald-700' : 'text-destructive'}`}>
                                                                {t('Profit')}: {fmtMoney(o.profit)}
                                                            </div>
                                                        )}
                                                    </TableCell>
                                                </TableRow>
                                            ))}
                                        </TableBody>
                                    </Table>
                                </div>
                            )}
                        </CardContent>
                    </Card>
                )}

                {/* Cash Inflows Table */}
                {showInflowsTable && (
                    <Card>
                        <CardHeader className="pb-3">
                            <CardTitle className="flex items-center gap-2 text-base">
                                <TrendingUp className="h-4 w-4 text-emerald-600" />
                                <span>{isBn ? 'টাকা হাতে এসেছে (Cash Inflows)' : t('Cash Received (Inflows)')}</span>
                            </CardTitle>
                            <CardDescription>
                                {fmtNum(inflows.length)} {t('entries')} · {t('Total')}: <strong className="sn-num text-foreground">{fmtMoney(summary.cash_in)}</strong>
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            {inflows.length === 0 ? (
                                <div className="py-8 text-center text-sm text-muted-foreground">
                                    {t('No cash inflows recorded in this date range.')}
                                </div>
                            ) : (
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>{t('Date')}</TableHead>
                                            <TableHead>{t('Source')}</TableHead>
                                            <TableHead>{t('Description')}</TableHead>
                                            <TableHead>{t('Account')}</TableHead>
                                            <TableHead className="text-right">{t('Amount')}</TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {inflows.map((row) => (
                                            <TableRow key={row.id}>
                                                <TableCell className="sn-num text-xs whitespace-nowrap">{toLocaleDigits(row.date)}</TableCell>
                                                <TableCell><Badge variant="secondary">{row.category}</Badge></TableCell>
                                                <TableCell className="text-xs">
                                                    {row.description}
                                                    {row.order_id && (
                                                        <Link href={`/orders/${row.order_id}`} className="ml-2 text-primary font-semibold hover:underline">
                                                            {t('View Order')} →
                                                        </Link>
                                                    )}
                                                </TableCell>
                                                <TableCell className="text-xs text-muted-foreground">{row.account}</TableCell>
                                                <TableCell className="text-right font-bold text-emerald-700 sn-num">+{fmtMoney(row.amount)}</TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>
                            )}
                        </CardContent>
                    </Card>
                )}

                {/* Expenses & Supplier Payments Outflow Table */}
                {showOutflowsTable && (
                    <Card>
                        <CardHeader className="pb-3">
                            <CardTitle className="flex items-center gap-2 text-base">
                                <TrendingDown className="h-4 w-4 text-destructive" />
                                <span>{isBn ? 'খরচ ও সাপ্লায়ার পেমেন্ট (Cash Outflows)' : t('Expenses & Supplier Payments (Outflows)')}</span>
                            </CardTitle>
                            <CardDescription>
                                {fmtNum(outflows.length)} {t('entries')} · {t('Total')}: <strong className="sn-num text-destructive">{fmtMoney(summary.cash_out)}</strong>
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            {outflows.length === 0 ? (
                                <div className="py-8 text-center text-sm text-muted-foreground">
                                    {t('No expenses or supplier payments recorded in this date range.')}
                                </div>
                            ) : (
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>{t('Date')}</TableHead>
                                            <TableHead>{t('Type')}</TableHead>
                                            <TableHead>{t('Category / Details')}</TableHead>
                                            <TableHead>{t('Account')}</TableHead>
                                            <TableHead className="text-right">{t('Amount')}</TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {outflows.map((row) => (
                                            <TableRow key={row.id}>
                                                <TableCell className="sn-num text-xs whitespace-nowrap">{toLocaleDigits(row.date)}</TableCell>
                                                <TableCell>
                                                    <Badge variant={row.kind === 'Supplier Payment' ? 'secondary' : 'outline'}>
                                                        {t(row.kind)}
                                                    </Badge>
                                                </TableCell>
                                                <TableCell className="text-xs">
                                                    <div className="font-semibold text-foreground">{row.category}</div>
                                                    <div className="text-muted-foreground">{row.description}</div>
                                                </TableCell>
                                                <TableCell className="text-xs text-muted-foreground">{row.account}</TableCell>
                                                <TableCell className="text-right font-bold text-destructive sn-num">−{fmtMoney(row.amount)}</TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>
                            )}
                        </CardContent>
                    </Card>
                )}
            </div>
        </AppLayout>
    );
}
