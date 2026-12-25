import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowLeft,
    Award,
    Ban,
    Check,
    CheckCircle2,
    Copy,
    ExternalLink,
    Mail,
    MapPin,
    MessageSquare,
    Minus,
    Package,
    Pencil,
    Phone,
    Plus,
    Repeat,
    ShieldAlert,
    ShieldCheck,
    ShoppingBag,
    Smartphone,
    Trash2,
    TrendingUp,
    Truck,
    Wallet,
    X,
} from 'lucide-react';
import { useMemo, useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { tk, toLocaleDigits } from '@/lib/money';
import { getAvatarTone, getInitials } from '@/lib/step10Modules';

const TIER_STYLES = {
    VIP: 'bg-[#f4eef8] text-[#411550] border-[#411550]/25',
    Repeat: 'bg-emerald-50 text-emerald-700 border-emerald-200',
    New: 'bg-sky-50 text-sky-700 border-sky-200',
    Lead: 'bg-zinc-100 text-zinc-700 border-zinc-200',
    'At-Risk': 'bg-amber-50 text-amber-800 border-amber-200',
    Blocked: 'bg-red-50 text-red-700 border-red-200',
};

const ORDER_STATUS_BADGE = {
    Delivered: 'bg-emerald-50 text-emerald-700 border-emerald-200',
    Shipped: 'bg-sky-50 text-sky-700 border-sky-200',
    Processing: 'bg-indigo-50 text-indigo-700 border-indigo-200',
    Pending: 'bg-amber-50 text-amber-800 border-amber-200',
    Returned: 'bg-orange-50 text-orange-800 border-orange-200',
    Cancelled: 'bg-red-50 text-red-700 border-red-200',
};

export default function CustomerShow({
    customer = {},
    report = {},
    statuses = [],
    channels = [],
    products = [],
    risk = {},
    loyaltyLedger = [],
    conversations = [],
    smsSummary = {},
    orders = [],
    ordersTotal = 0,
}) {
    const [copied, setCopied] = useState(false);
    const [activeTab, setActiveTab] = useState('orders'); // orders | products | loyalty | comms
    const [statusFilter, setStatusFilter] = useState('all');
    const [editOpen, setEditOpen] = useState(false);
    const [loyaltyOpen, setLoyaltyOpen] = useState(false);
    const [deleteOpen, setDeleteOpen] = useState(false);

    const editForm = useForm({
        name: customer.name || '',
        email: customer.email || '',
        address: customer.address || '',
        district: customer.district || '',
        area: customer.area || '',
    });

    const loyaltyForm = useForm({
        type: 'earn',
        points: '',
        note: '',
    });

    const displayPhone = customer.phone880 || customer.phone || '-';
    const tier = customer.loyalty_tier || 'New';
    const tone = getAvatarTone(customer.name || customer.phone);

    const copyPhone = () => {
        if (!displayPhone || displayPhone === '-') return;
        navigator.clipboard?.writeText(displayPhone).catch(() => {});
        setCopied(true);
        setTimeout(() => setCopied(false), 1600);
    };

    const submitEdit = (e) => {
        e.preventDefault();
        editForm.patch(`/customers/${customer.id}`, {
            preserveScroll: true,
            onSuccess: () => setEditOpen(false),
        });
    };

    const submitLoyalty = (e) => {
        e.preventDefault();
        loyaltyForm.post(`/customers/${customer.id}/loyalty`, {
            preserveScroll: true,
            onSuccess: () => {
                loyaltyForm.reset();
                setLoyaltyOpen(false);
            },
        });
    };

    const toggleBlock = () => {
        router.post(`/customers/${customer.id}/blacklist`, {}, { preserveScroll: true });
    };

    const confirmDelete = () => {
        router.delete(`/customers/${customer.id}`, {
            onFinish: () => setDeleteOpen(false),
        });
    };

    const filteredOrders = useMemo(() => {
        if (statusFilter === 'all') return orders;
        return orders.filter((o) => o.status === statusFilter);
    }, [orders, statusFilter]);

    const waNumber = String(displayPhone).replace(/\D+/g, '');
    const waHref = waNumber ? `https://wa.me/${waNumber}` : null;

    return (
        <AppLayout title={customer.name || t('Customer Report')}>
            <Head title={`${customer.name || t('Customer')} | ${t('Customer Details Report')}`} />

            <div className="sn-page max-w-[1260px] mx-auto space-y-5">
                {/* Back Bar & Header */}
                <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div className="min-w-0 flex-1 space-y-2">
                        <Link
                            href="/customers"
                            className="inline-flex items-center gap-1.5 text-[12.5px] font-medium text-[var(--mut)] hover:text-[#411550]"
                        >
                            <ArrowLeft size={14} aria-hidden="true" />
                            <span>{t('Back to Customers')}</span>
                        </Link>
                        <div className="flex items-start gap-3">
                            <span className={`cust-avatar hrm-av-${tone} !w-12 !h-12 !text-[15px] shrink-0`}>
                                {getInitials(customer.name)}
                            </span>
                            <div className="min-w-0">
                                <div className="flex items-center gap-2 flex-wrap">
                                    <h1 className="text-[22px] font-bold tracking-tight text-[var(--ink)] m-0">
                                        {customer.name || t('Unnamed Customer')}
                                    </h1>
                                    <span className={`inline-flex items-center gap-1 rounded-full border px-2.5 py-0.5 text-[11.5px] font-semibold ${TIER_STYLES[tier] || TIER_STYLES.New}`}>
                                        {tier === 'VIP' && <Award size={11} aria-hidden="true" />}
                                        {tier === 'Repeat' && <Repeat size={11} aria-hidden="true" />}
                                        {tier === 'Blocked' && <Ban size={11} aria-hidden="true" />}
                                        {tier === 'At-Risk' && <AlertTriangle size={11} aria-hidden="true" />}
                                        <span>{t(tier)}</span>
                                    </span>
                                    <span className="text-[12px] text-[var(--mut)]">
                                        {t('Customer since')} {customer.since || '-'}
                                    </span>
                                </div>
                                <div className="mt-1.5 flex items-center gap-3 flex-wrap text-[13px] text-[var(--mut)]">
                                    <span className="inline-flex items-center gap-1.5 font-mono font-semibold text-[var(--ink)]" dir="ltr">
                                        <Phone size={13} className="text-[#411550]" aria-hidden="true" />
                                        {displayPhone}
                                        <button
                                            type="button"
                                            onClick={copyPhone}
                                            className="p-1 rounded hover:bg-[var(--track-bg)] text-[var(--mut)] hover:text-[#411550] cursor-pointer"
                                            title={t('Copy phone')}
                                            aria-label={t('Copy phone')}
                                        >
                                            {copied ? <Check size={12} className="text-emerald-600" /> : <Copy size={12} />}
                                        </button>
                                    </span>
                                    {(customer.address || customer.district) && (
                                        <span className="inline-flex items-center gap-1">
                                            <MapPin size={13} aria-hidden="true" />
                                            <span>{[customer.address, customer.area, customer.district].filter(Boolean).join(', ')}</span>
                                        </span>
                                    )}
                                    {customer.email && (
                                        <span className="inline-flex items-center gap-1">
                                            <Mail size={13} aria-hidden="true" />
                                            <span>{customer.email}</span>
                                        </span>
                                    )}
                                </div>
                            </div>
                        </div>
                    </div>

                    <div className="flex items-center gap-2 flex-wrap shrink-0">
                        {waHref && (
                            <a href={waHref} target="_blank" rel="noreferrer" className="sn-btn sn-btn-secondary sn-btn-sm">
                                <MessageSquare size={14} aria-hidden="true" />
                                <span>{t('WhatsApp')}</span>
                            </a>
                        )}
                        <button
                            type="button"
                            className="sn-btn sn-btn-primary sn-btn-sm"
                            onClick={() => setLoyaltyOpen(true)}
                        >
                            <Award size={14} aria-hidden="true" />
                            <span>{t('Adjust Points')}</span>
                        </button>
                        <button
                            type="button"
                            className="sn-btn sn-btn-secondary sn-btn-sm"
                            onClick={() => setEditOpen(true)}
                        >
                            <Pencil size={14} aria-hidden="true" />
                            <span>{t('Edit Info')}</span>
                        </button>
                        <button
                            type="button"
                            className={`sn-btn sn-btn-sm ${customer.blacklisted ? 'sn-btn-secondary' : 'sn-btn-ghost text-red-600'}`}
                            onClick={toggleBlock}
                        >
                            <Ban size={14} aria-hidden="true" />
                            <span>{customer.blacklisted ? t('Unblock') : t('Block')}</span>
                        </button>
                        {ordersTotal === 0 && (
                            <button
                                type="button"
                                className="sn-btn sn-btn-ghost sn-btn-sm text-red-600"
                                onClick={() => setDeleteOpen(true)}
                                title={t('Delete customer')}
                                aria-label={t('Delete customer')}
                            >
                                <Trash2 size={14} aria-hidden="true" />
                            </button>
                        )}
                    </div>
                </div>

                {/* Blocked Banner */}
                {customer.blacklisted && (
                    <div className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-[13px] text-red-800 flex items-center gap-2.5">
                        <ShieldAlert size={17} className="shrink-0" aria-hidden="true" />
                        <span>
                            {t('This customer is currently blocked and flagged in Order Review and the Shop Block List.')}
                        </span>
                    </div>
                )}

                {/* 6-Card Financial, Expense & Loyalty KPI Grid */}
                <div className="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-6 gap-3">
                    <div className="sn-card !p-4">
                        <div className="flex items-center justify-between text-[11px] font-semibold uppercase tracking-wide text-[var(--mut)]">
                            <span>{t('Total Orders')}</span>
                            <ShoppingBag size={14} className="text-[#411550]" aria-hidden="true" />
                        </div>
                        <div className="mt-1.5 text-[22px] font-bold sn-mono text-[var(--ink)]">
                            {toLocaleDigits(customer.orders || 0)}
                        </div>
                        <div className="mt-1 text-[11.5px] text-[var(--mut)]">
                            {toLocaleDigits(customer.delivered || 0)} {t('delivered')} / {toLocaleDigits(customer.returned || 0)} {t('returned')}
                        </div>
                    </div>

                    <div className="sn-card !p-4">
                        <div className="flex items-center justify-between text-[11px] font-semibold uppercase tracking-wide text-[var(--mut)]">
                            <span>{t('Delivered Sales')}</span>
                            <Wallet size={14} className="text-emerald-600" aria-hidden="true" />
                        </div>
                        <div className="mt-1.5 text-[22px] font-bold sn-mono text-emerald-700">
                            {tk(report.delivered_revenue || 0)}
                        </div>
                        <div className="mt-1 text-[11.5px] text-[var(--mut)]">
                            {t('AOV')}: {tk(report.aov || 0)}
                        </div>
                    </div>

                    <div className="sn-card !p-4 border-[#411550]/20 bg-[#f4eef8]/35">
                        <div className="flex items-center justify-between text-[11px] font-semibold uppercase tracking-wide text-[#411550]">
                            <span>{t('Loyalty Points')}</span>
                            <Award size={14} className="text-[#411550]" aria-hidden="true" />
                        </div>
                        <div className="mt-1.5 text-[22px] font-bold sn-mono text-[#411550]">
                            {toLocaleDigits(Number(customer.loyalty_points || 0).toLocaleString('en-IN'))}
                        </div>
                        <div className="mt-1 text-[11.5px] text-[var(--mut)]">
                            +{toLocaleDigits(report.loyalty_earned || 0)} / -{toLocaleDigits(report.loyalty_redeemed || 0)}
                        </div>
                    </div>

                    <div className="sn-card !p-4">
                        <div className="flex items-center justify-between text-[11px] font-semibold uppercase tracking-wide text-[var(--mut)]">
                            <span>{t('Paid / Due')}</span>
                            <CheckCircle2 size={14} className="text-sky-600" aria-hidden="true" />
                        </div>
                        <div className="mt-1.5 text-[20px] font-bold sn-mono text-[var(--ink)]">
                            {tk(report.total_paid || 0)}
                        </div>
                        <div className="mt-1 text-[11.5px] text-[var(--mut)]">
                            {Number(report.total_due || 0) > 0 ? (
                                <span className="text-amber-700 font-semibold">{t('POS Due')}: {tk(report.total_due)}</span>
                            ) : Number(report.pending_cod || 0) > 0 ? (
                                <span>{t('Pending COD')}: {tk(report.pending_cod)}</span>
                            ) : (
                                <span>{t('No due balance')}</span>
                            )}
                        </div>
                    </div>

                    <div className="sn-card !p-4">
                        <div className="flex items-center justify-between text-[11px] font-semibold uppercase tracking-wide text-[var(--mut)]">
                            <span>{t('Total Expense')}</span>
                            <Truck size={14} className="text-orange-600" aria-hidden="true" />
                        </div>
                        <div className="mt-1.5 text-[20px] font-bold sn-mono text-[var(--ink)]">
                            {tk(report.total_expense || 0)}
                        </div>
                        <div className="mt-1 text-[11.5px] text-[var(--mut)]">
                            {t('COGS')} {tk(report.total_cogs || 0)} · {t('RTO')} {tk(report.return_loss || 0)}
                        </div>
                    </div>

                    <div className="sn-card !p-4">
                        <div className="flex items-center justify-between text-[11px] font-semibold uppercase tracking-wide text-[var(--mut)]">
                            <span>{t('Net Profit')}</span>
                            <TrendingUp size={14} className={Number(report.net_profit || 0) >= 0 ? 'text-emerald-600' : 'text-red-600'} aria-hidden="true" />
                        </div>
                        <div className={`mt-1.5 text-[20px] font-bold sn-mono ${Number(report.net_profit || 0) >= 0 ? 'text-emerald-700' : 'text-red-600'}`}>
                            {tk(report.net_profit || 0)}
                        </div>
                        <div className="mt-1 text-[11.5px] text-[var(--mut)]">
                            {t('Discount')}: {tk(report.total_discount || 0)}
                        </div>
                    </div>
                </div>

                {/* Middle Row: Order Status Breakdown + Channel Sources + Success Rate & Expense Breakdown */}
                <div className="grid grid-cols-1 lg:grid-cols-3 gap-4">
                    {/* Order Status Breakdown */}
                    <section className="sn-card !p-4 space-y-3">
                        <div className="flex items-center justify-between">
                            <h2 className="text-[14px] font-semibold text-[var(--ink)] m-0">{t('Order Status Breakdown')}</h2>
                            <span className="text-[12px] text-[var(--mut)] sn-mono">
                                {t('Gross')}: {tk(report.gross_ordered || 0)}
                            </span>
                        </div>
                        <div className="grid grid-cols-2 gap-2">
                            {statuses.map((s) => (
                                <div
                                    key={s.status}
                                    className="rounded-lg border border-[var(--line)] bg-[var(--track-bg)]/30 px-3 py-2 flex items-center justify-between"
                                >
                                    <div>
                                        <div className="text-[12px] font-medium text-[var(--ink)]">{t(s.status)}</div>
                                        <div className="text-[11px] text-[var(--mut)] sn-mono">{tk(s.amount)}</div>
                                    </div>
                                    <span className={`inline-flex items-center justify-center min-w-[26px] h-6 px-2 rounded-full border text-[12px] font-bold sn-mono ${ORDER_STATUS_BADGE[s.status] || 'bg-zinc-100 text-zinc-700 border-zinc-200'}`}>
                                        {toLocaleDigits(s.count)}
                                    </span>
                                </div>
                            ))}
                        </div>
                    </section>

                    {/* Order Channel / Source Breakdown */}
                    <section className="sn-card !p-4 space-y-3">
                        <div className="flex items-center justify-between">
                            <h2 className="text-[14px] font-semibold text-[var(--ink)] m-0">{t('Orders by Channel')}</h2>
                            <span className="text-[12px] text-[var(--mut)]">{t('How orders arrive')}</span>
                        </div>
                        {channels.length === 0 ? (
                            <p className="text-[13px] text-[var(--mut)] py-6 text-center m-0">{t('No orders placed yet.')}</p>
                        ) : (
                            <div className="space-y-2.5">
                                {channels.map((ch) => (
                                    <div key={ch.channel} className="space-y-1">
                                        <div className="flex items-center justify-between text-[12.5px]">
                                            <span className="font-semibold text-[var(--ink)]">{ch.channel}</span>
                                            <span className="text-[var(--mut)] sn-mono">
                                                <strong className="text-[var(--ink)]">{toLocaleDigits(ch.orders)}</strong> ({ch.share_pct}%) · {tk(ch.delivered_amount)}
                                            </span>
                                        </div>
                                        <div className="h-2 rounded-full bg-[var(--track-bg)] overflow-hidden">
                                            <div
                                                className="h-full rounded-full bg-[#411550]"
                                                style={{ width: `${Math.max(4, ch.share_pct)}%` }}
                                            />
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </section>

                    {/* Delivery Reliability & Expense Summary */}
                    <section className="sn-card !p-4 space-y-3">
                        <div className="flex items-center justify-between">
                            <h2 className="text-[14px] font-semibold text-[var(--ink)] m-0">{t('Reliability & Cost Impact')}</h2>
                            {customer.success_rate !== null && customer.success_rate !== undefined ? (
                                <span className={`inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-[12px] font-bold sn-mono ${
                                    Number(customer.success_rate) >= 80
                                        ? 'bg-emerald-50 text-emerald-700'
                                        : Number(customer.success_rate) >= 55
                                            ? 'bg-amber-50 text-amber-800'
                                            : 'bg-red-50 text-red-700'
                                }`}>
                                    <ShieldCheck size={12} aria-hidden="true" />
                                    {toLocaleDigits(customer.success_rate)}%
                                </span>
                            ) : (
                                <span className="text-[12px] text-[var(--mut)]">{t('No decided parcels')}</span>
                            )}
                        </div>
                        <dl className="divide-y divide-[var(--line)] text-[12.5px] m-0">
                            <div className="py-1.5 flex items-center justify-between">
                                <dt className="text-[var(--mut)]">{t('Product Cost (COGS)')}</dt>
                                <dd className="font-semibold sn-mono m-0">{tk(report.total_cogs || 0)}</dd>
                            </div>
                            <div className="py-1.5 flex items-center justify-between">
                                <dt className="text-[var(--mut)]">{t('Courier Delivery Cost')}</dt>
                                <dd className="font-semibold sn-mono m-0">{tk(report.courier_expense || 0)}</dd>
                            </div>
                            <div className="py-1.5 flex items-center justify-between">
                                <dt className="text-[var(--mut)]">{t('Return / RTO Loss')}</dt>
                                <dd className={`font-semibold sn-mono m-0 ${Number(report.return_loss || 0) > 0 ? 'text-red-600' : ''}`}>
                                    {tk(report.return_loss || 0)}
                                </dd>
                            </div>
                            <div className="py-1.5 flex items-center justify-between">
                                <dt className="text-[var(--mut)]">{t('SMS Cost Spent')}</dt>
                                <dd className="font-semibold sn-mono m-0">{tk(report.sms_cost || 0)}</dd>
                            </div>
                            <div className="py-1.5 flex items-center justify-between">
                                <dt className="text-[var(--mut)]">{t('Points Rule')}</dt>
                                <dd className="font-medium m-0">1 pt / {tk(report.taka_per_point || 100)}</dd>
                            </div>
                        </dl>
                    </section>
                </div>

                {/* Detailed Tabs Card: Orders | Products/Services | Loyalty Ledger | Chats & SMS */}
                <section className="sn-card overflow-hidden">
                    <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 px-4 py-3 border-b border-[var(--line)] bg-[var(--track-bg)]/35">
                        <div className="flex items-center gap-1.5 flex-wrap" role="tablist">
                            {[
                                { id: 'orders', label: t('Order History'), count: ordersTotal, icon: ShoppingBag },
                                { id: 'products', label: t('Products & Services'), count: products.length, icon: Package },
                                { id: 'loyalty', label: t('Loyalty Points Ledger'), count: loyaltyLedger.length, icon: Award },
                                { id: 'comms', label: t('Chats & SMS'), count: conversations.length + (smsSummary.sent || 0), icon: Smartphone },
                            ].map((tab) => {
                                const Icon = tab.icon;
                                const active = activeTab === tab.id;
                                return (
                                    <button
                                        key={tab.id}
                                        type="button"
                                        role="tab"
                                        aria-selected={active}
                                        onClick={() => setActiveTab(tab.id)}
                                        className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-[12.5px] font-semibold transition-colors cursor-pointer ${
                                            active
                                                ? 'bg-[#411550] text-white'
                                                : 'bg-transparent text-[var(--mut)] hover:bg-[var(--card)] hover:text-[var(--ink)]'
                                        }`}
                                    >
                                        <Icon size={13} aria-hidden="true" />
                                        <span>{tab.label}</span>
                                        <span className={`rounded-full px-1.5 py-0.2 text-[11px] sn-mono ${active ? 'bg-white/20 text-white' : 'bg-[var(--track-bg)] text-[var(--ink)]'}`}>
                                            {toLocaleDigits(tab.count)}
                                        </span>
                                    </button>
                                );
                            })}
                        </div>

                        {activeTab === 'orders' && (
                            <select
                                className="sn-input !w-auto !min-h-[32px] !py-1 !text-[12px]"
                                value={statusFilter}
                                onChange={(e) => setStatusFilter(e.target.value)}
                                aria-label={t('Filter orders by status')}
                            >
                                <option value="all">{t('All statuses')}</option>
                                {['Pending', 'Processing', 'Shipped', 'Delivered', 'Returned', 'Cancelled'].map((s) => (
                                    <option key={s} value={s}>{t(s)}</option>
                                ))}
                            </select>
                        )}
                    </div>

                    {/* Tab 1: Complete Order History */}
                    {activeTab === 'orders' && (
                        <div className="overflow-x-auto">
                            <table className="w-full border-collapse text-left text-[13px]">
                                <thead>
                                    <tr className="border-b border-[var(--line)] bg-[var(--track-bg)]/40 text-[11px] font-semibold uppercase tracking-wide text-[var(--mut)]">
                                        <th className="px-4 py-2.5">{t('Invoice')}</th>
                                        <th className="px-3 py-2.5">{t('Date')}</th>
                                        <th className="px-3 py-2.5">{t('Channel')}</th>
                                        <th className="px-3 py-2.5">{t('Products / Items')}</th>
                                        <th className="px-3 py-2.5">{t('Status')}</th>
                                        <th className="px-3 py-2.5 text-right">{t('Total')}</th>
                                        <th className="px-4 py-2.5 text-right">{t('Paid / Due')}</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-[var(--line)]">
                                    {filteredOrders.length === 0 ? (
                                        <tr>
                                            <td colSpan={7} className="px-4 py-8 text-center text-[var(--mut)]">
                                                {t('No orders found for this customer.')}
                                            </td>
                                        </tr>
                                    ) : filteredOrders.map((o) => (
                                        <tr key={o.id} className="hover:bg-[var(--track-bg)]/30">
                                            <td className="px-4 py-3 font-mono font-semibold">
                                                <Link href={`/orders/${o.id}`} className="text-[#411550] hover:underline inline-flex items-center gap-1">
                                                    <span>{o.invoice}</span>
                                                    <ExternalLink size={11} aria-hidden="true" />
                                                </Link>
                                            </td>
                                            <td className="px-3 py-3 text-[var(--mut)] whitespace-nowrap">{o.date}</td>
                                            <td className="px-3 py-3 whitespace-nowrap">
                                                <span className="inline-flex items-center rounded-md bg-[var(--track-bg)] px-2 py-0.5 text-[11.5px] font-medium text-[var(--ink)]">
                                                    {o.source}
                                                </span>
                                            </td>
                                            <td className="px-3 py-3 max-w-[260px]">
                                                <div className="truncate font-medium text-[var(--ink)]" title={o.items_summary}>
                                                    {o.items_summary || '-'}
                                                </div>
                                                {o.courier && (
                                                    <div className="text-[11px] text-[var(--mut)]">
                                                        {o.courier}{o.tracking ? ` · ${o.tracking}` : ''}
                                                    </div>
                                                )}
                                            </td>
                                            <td className="px-3 py-3 whitespace-nowrap">
                                                <span className={`inline-flex items-center rounded-full border px-2.5 py-0.5 text-[11.5px] font-semibold ${ORDER_STATUS_BADGE[o.status] || 'bg-zinc-100 text-zinc-700 border-zinc-200'}`}>
                                                    {t(o.status)}
                                                </span>
                                            </td>
                                            <td className="px-3 py-3 text-right font-mono font-semibold whitespace-nowrap">
                                                {tk(o.total)}
                                            </td>
                                            <td className="px-4 py-3 text-right font-mono text-[12px] whitespace-nowrap">
                                                <div className="text-emerald-700 font-medium">{tk(o.paid)}</div>
                                                {o.due > 0 && <div className="text-amber-700 font-semibold">{t('Due')}: {tk(o.due)}</div>}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                            {ordersTotal > orders.length && (
                                <div className="px-4 py-2.5 border-t border-[var(--line)] text-[12px] text-[var(--mut)]">
                                    {t('Showing latest :shown of :total total orders.', { shown: orders.length, total: ordersTotal })}
                                </div>
                            )}
                        </div>
                    )}

                    {/* Tab 2: Products & Services Purchased */}
                    {activeTab === 'products' && (
                        <div className="overflow-x-auto">
                            <table className="w-full border-collapse text-left text-[13px]">
                                <thead>
                                    <tr className="border-b border-[var(--line)] bg-[var(--track-bg)]/40 text-[11px] font-semibold uppercase tracking-wide text-[var(--mut)]">
                                        <th className="px-4 py-2.5">{t('Product / Service')}</th>
                                        <th className="px-3 py-2.5 text-right">{t('Orders')}</th>
                                        <th className="px-3 py-2.5 text-right">{t('Qty Ordered')}</th>
                                        <th className="px-3 py-2.5 text-right">{t('Delivered')}</th>
                                        <th className="px-3 py-2.5 text-right">{t('Returned')}</th>
                                        <th className="px-3 py-2.5 text-right">{t('Delivered Revenue')}</th>
                                        <th className="px-4 py-2.5 text-right">{t('Last Bought')}</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-[var(--line)]">
                                    {products.length === 0 ? (
                                        <tr>
                                            <td colSpan={7} className="px-4 py-8 text-center text-[var(--mut)]">
                                                {t('No product purchases recorded yet.')}
                                            </td>
                                        </tr>
                                    ) : products.map((p, idx) => (
                                        <tr key={p.product_id || idx} className="hover:bg-[var(--track-bg)]/30">
                                            <td className="px-4 py-3">
                                                <div className="font-semibold text-[var(--ink)]">{p.name}</div>
                                                {p.sku && <div className="text-[11px] font-mono text-[var(--mut)]">{p.sku}</div>}
                                            </td>
                                            <td className="px-3 py-3 text-right font-mono">{toLocaleDigits(p.orders)}</td>
                                            <td className="px-3 py-3 text-right font-mono">{toLocaleDigits(p.qty_ordered)}</td>
                                            <td className="px-3 py-3 text-right font-mono text-emerald-700 font-semibold">{toLocaleDigits(p.qty_delivered)}</td>
                                            <td className="px-3 py-3 text-right font-mono text-orange-700">{toLocaleDigits(p.qty_returned)}</td>
                                            <td className="px-3 py-3 text-right font-mono font-semibold">{tk(p.revenue)}</td>
                                            <td className="px-4 py-3 text-right text-[var(--mut)] whitespace-nowrap">{p.last_bought}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}

                    {/* Tab 3: Loyalty Points Ledger */}
                    {activeTab === 'loyalty' && (
                        <div className="overflow-x-auto">
                            <div className="px-4 py-3 flex items-center justify-between gap-3 border-b border-[var(--line)] bg-[#f4eef8]/25">
                                <div className="text-[13px] text-[var(--ink)]">
                                    {t('Current Balance')}: <strong className="font-mono text-[#411550]">{toLocaleDigits(customer.loyalty_points || 0)} {t('pts')}</strong>
                                    <span className="text-[var(--mut)] ml-2">
                                        ({t('Auto-earns 1 point per :amt delivered', { amt: tk(report.taka_per_point || 100) })})
                                    </span>
                                </div>
                                <button type="button" className="sn-btn sn-btn-primary sn-btn-xs" onClick={() => setLoyaltyOpen(true)}>
                                    <Plus size={13} aria-hidden="true" />
                                    <span>{t('Add / Redeem')}</span>
                                </button>
                            </div>
                            <table className="w-full border-collapse text-left text-[13px]">
                                <thead>
                                    <tr className="border-b border-[var(--line)] bg-[var(--track-bg)]/40 text-[11px] font-semibold uppercase tracking-wide text-[var(--mut)]">
                                        <th className="px-4 py-2.5">{t('Date')}</th>
                                        <th className="px-3 py-2.5">{t('Type')}</th>
                                        <th className="px-3 py-2.5">{t('Note')}</th>
                                        <th className="px-3 py-2.5">{t('By')}</th>
                                        <th className="px-3 py-2.5 text-right">{t('Points')}</th>
                                        <th className="px-4 py-2.5 text-right">{t('Balance After')}</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-[var(--line)]">
                                    {loyaltyLedger.length === 0 ? (
                                        <tr>
                                            <td colSpan={6} className="px-4 py-8 text-center text-[var(--mut)]">
                                                {t('No loyalty point transactions yet. Points are earned automatically when orders are delivered.')}
                                            </td>
                                        </tr>
                                    ) : loyaltyLedger.map((l) => (
                                        <tr key={l.id} className="hover:bg-[var(--track-bg)]/30">
                                            <td className="px-4 py-3 text-[var(--mut)] whitespace-nowrap">{l.date}</td>
                                            <td className="px-3 py-3 capitalize">
                                                <span className={`inline-flex rounded-full px-2 py-0.5 text-[11px] font-semibold ${
                                                    l.points > 0 ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-800'
                                                }`}>
                                                    {t(l.type)}
                                                </span>
                                            </td>
                                            <td className="px-3 py-3">{l.note || '-'}</td>
                                            <td className="px-3 py-3 text-[var(--mut)]">{l.actor}</td>
                                            <td className={`px-3 py-3 text-right font-mono font-bold ${l.points > 0 ? 'text-emerald-700' : 'text-red-600'}`}>
                                                {l.points > 0 ? `+${toLocaleDigits(l.points)}` : toLocaleDigits(l.points)}
                                            </td>
                                            <td className="px-4 py-3 text-right font-mono font-semibold">{toLocaleDigits(l.balance_after)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}

                    {/* Tab 4: Inbox Conversations & SMS History */}
                    {activeTab === 'comms' && (
                        <div className="grid grid-cols-1 lg:grid-cols-2 divide-y lg:divide-y-0 lg:divide-x divide-[var(--line)]">
                            <div className="p-4 space-y-3">
                                <div className="flex items-center justify-between">
                                    <h3 className="text-[13.5px] font-semibold m-0">{t('Inbox Conversations')}</h3>
                                    <Link href="/messages/inbox" className="text-[12px] font-semibold text-[#411550] hover:underline">
                                        {t('Open Inbox')}
                                    </Link>
                                </div>
                                {conversations.length === 0 ? (
                                    <p className="text-[13px] text-[var(--mut)] m-0">{t('No Messenger or WhatsApp conversations linked to this phone.')}</p>
                                ) : (
                                    <div className="space-y-2">
                                        {conversations.map((cv) => (
                                            <Link
                                                key={cv.id}
                                                href={`/messages/inbox?conversation=${cv.id}`}
                                                className="block rounded-lg border border-[var(--line)] p-3 hover:border-[#411550]/40 transition-colors"
                                            >
                                                <div className="flex items-center justify-between text-[12.5px]">
                                                    <span className="font-semibold capitalize text-[var(--ink)]">{cv.channel}</span>
                                                    <span className="text-[var(--mut)]">{cv.last_at}</span>
                                                </div>
                                                <div className="mt-1 flex items-center justify-between text-[12px] text-[var(--mut)]">
                                                    <span>{toLocaleDigits(cv.messages_count)} {t('messages')} · {cv.status}</span>
                                                    {cv.unread > 0 && (
                                                        <span className="rounded-full bg-[#411550] text-white px-2 py-0.5 text-[11px] font-semibold">
                                                            {toLocaleDigits(cv.unread)} {t('unread')}
                                                        </span>
                                                    )}
                                                </div>
                                            </Link>
                                        ))}
                                    </div>
                                )}
                            </div>

                            <div className="p-4 space-y-3">
                                <div className="flex items-center justify-between">
                                    <h3 className="text-[13.5px] font-semibold m-0">{t('SMS History')}</h3>
                                    <span className="text-[12px] text-[var(--mut)] sn-mono">
                                        {toLocaleDigits(smsSummary.sent || 0)} {t('sent')} · {tk(smsSummary.cost || 0)}
                                    </span>
                                </div>
                                {(smsSummary.recent || []).length === 0 ? (
                                    <p className="text-[13px] text-[var(--mut)] m-0">{t('No SMS sent to this customer yet.')}</p>
                                ) : (
                                    <div className="space-y-2 max-h-[340px] overflow-y-auto">
                                        {smsSummary.recent.map((s) => (
                                            <div key={s.id} className="rounded-lg border border-[var(--line)] p-3 text-[12.5px]">
                                                <div className="flex items-center justify-between gap-2">
                                                    <span className="font-semibold text-[var(--ink)]">{s.source}</span>
                                                    <span className="text-[11.5px] text-[var(--mut)]">{s.date}</span>
                                                </div>
                                                <p className="mt-1 mb-1.5 text-[var(--mut)] leading-snug">{s.body}</p>
                                                <div className="flex items-center justify-between text-[11.5px] text-[var(--mut)] sn-mono">
                                                    <span>{t('Status')}: {s.status}</span>
                                                    <span>{toLocaleDigits(s.parts)} part · {tk(s.cost)}</span>
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </div>
                        </div>
                    )}
                </section>
            </div>

            {/* Edit Customer Info Modal */}
            {editOpen && (
                <div className="hrm-modal-overlay" role="presentation" onClick={() => setEditOpen(false)}>
                    <div className="cust-modal" role="dialog" aria-modal="true" aria-label={t('Edit Customer Info')} onClick={(e) => e.stopPropagation()}>
                        <div className="cust-modal-head">
                            <h3>{t('Edit Customer Info')}</h3>
                            <button type="button" className="sn-btn sn-btn-sm" onClick={() => setEditOpen(false)} aria-label={t('Close')}>
                                <X size={15} />
                            </button>
                        </div>
                        <form onSubmit={submitEdit} className="cust-modal-form">
                            <div className="hrm-fld">
                                <label>{t('Name')}</label>
                                <input className="sn-input" value={editForm.data.name} onChange={(e) => editForm.setData('name', e.target.value)} required />
                            </div>
                            <div className="hrm-fld">
                                <label>{t('Phone (Read-only)')}</label>
                                <input className="sn-input sn-mono" value={displayPhone} readOnly disabled />
                            </div>
                            <div className="hrm-fld">
                                <label>{t('Email')}</label>
                                <input className="sn-input" type="email" value={editForm.data.email} onChange={(e) => editForm.setData('email', e.target.value)} />
                            </div>
                            <div className="hrm-fld">
                                <label>{t('Address')}</label>
                                <input className="sn-input" value={editForm.data.address} onChange={(e) => editForm.setData('address', e.target.value)} />
                            </div>
                            <div className="grid grid-cols-2 gap-2.5">
                                <div className="hrm-fld">
                                    <label>{t('Area')}</label>
                                    <input className="sn-input" value={editForm.data.area} onChange={(e) => editForm.setData('area', e.target.value)} />
                                </div>
                                <div className="hrm-fld">
                                    <label>{t('District')}</label>
                                    <input className="sn-input" value={editForm.data.district} onChange={(e) => editForm.setData('district', e.target.value)} />
                                </div>
                            </div>
                            <div className="hrm-form-actions">
                                <button type="button" className="sn-btn" onClick={() => setEditOpen(false)}>{t('Cancel')}</button>
                                <button type="submit" className="sn-btn sn-btn-primary" disabled={editForm.processing}>
                                    <CheckCircle2 size={15} /> {t('Save Changes')}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}

            {/* Adjust / Redeem Loyalty Points Modal */}
            {loyaltyOpen && (
                <div className="hrm-modal-overlay" role="presentation" onClick={() => setLoyaltyOpen(false)}>
                    <div className="cust-modal" role="dialog" aria-modal="true" aria-label={t('Adjust Loyalty Points')} onClick={(e) => e.stopPropagation()}>
                        <div className="cust-modal-head">
                            <h3>{t('Adjust Loyalty Points')}</h3>
                            <button type="button" className="sn-btn sn-btn-sm" onClick={() => setLoyaltyOpen(false)} aria-label={t('Close')}>
                                <X size={15} />
                            </button>
                        </div>
                        <form onSubmit={submitLoyalty} className="cust-modal-form">
                            <div className="rounded-lg bg-[#f4eef8]/60 border border-[#411550]/20 px-3 py-2 text-[13px] flex items-center justify-between">
                                <span>{t('Current Balance')}</span>
                                <strong className="font-mono text-[#411550]">{toLocaleDigits(customer.loyalty_points || 0)} {t('pts')}</strong>
                            </div>
                            <div className="grid grid-cols-2 gap-2">
                                <button
                                    type="button"
                                    onClick={() => loyaltyForm.setData('type', 'earn')}
                                    className={`rounded-lg border px-3 py-2 text-[13px] font-semibold flex items-center justify-center gap-1.5 cursor-pointer ${
                                        loyaltyForm.data.type === 'earn'
                                            ? 'border-[#411550] bg-[#411550] text-white'
                                            : 'border-[var(--line)] bg-[var(--card)] text-[var(--ink)]'
                                    }`}
                                >
                                    <Plus size={14} /> {t('Award Points')}
                                </button>
                                <button
                                    type="button"
                                    onClick={() => loyaltyForm.setData('type', 'redeem')}
                                    className={`rounded-lg border px-3 py-2 text-[13px] font-semibold flex items-center justify-center gap-1.5 cursor-pointer ${
                                        loyaltyForm.data.type === 'redeem'
                                            ? 'border-[#411550] bg-[#411550] text-white'
                                            : 'border-[var(--line)] bg-[var(--card)] text-[var(--ink)]'
                                    }`}
                                >
                                    <Minus size={14} /> {t('Redeem Points')}
                                </button>
                            </div>
                            <div className="hrm-fld">
                                <label>{t('Points')}</label>
                                <input
                                    className="sn-input sn-mono"
                                    type="number"
                                    min={1}
                                    max={100000}
                                    value={loyaltyForm.data.points}
                                    onChange={(e) => loyaltyForm.setData('points', e.target.value)}
                                    placeholder="e.g. 50"
                                    required
                                />
                            </div>
                            <div className="hrm-fld">
                                <label>{t('Note / Reason')}</label>
                                <input
                                    className="sn-input"
                                    value={loyaltyForm.data.note}
                                    onChange={(e) => loyaltyForm.setData('note', e.target.value)}
                                    placeholder={loyaltyForm.data.type === 'redeem' ? t('e.g. Discount on order') : t('e.g. Repeat buyer bonus')}
                                />
                            </div>
                            <div className="hrm-form-actions">
                                <button type="button" className="sn-btn" onClick={() => setLoyaltyOpen(false)}>{t('Cancel')}</button>
                                <button type="submit" className="sn-btn sn-btn-primary" disabled={loyaltyForm.processing || !loyaltyForm.data.points}>
                                    <Award size={15} /> {loyaltyForm.data.type === 'redeem' ? t('Redeem') : t('Add Points')}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}

            {/* Delete Confirm Modal */}
            {deleteOpen && (
                <div className="hrm-modal-overlay" role="presentation" onClick={() => setDeleteOpen(false)}>
                    <div className="cust-modal" role="dialog" aria-modal="true" aria-label={t('Delete customer')} onClick={(e) => e.stopPropagation()}>
                        <div className="cust-modal-head">
                            <h3>{t('Delete this customer?')}</h3>
                            <button type="button" className="sn-btn sn-btn-sm" onClick={() => setDeleteOpen(false)} aria-label={t('Close')}>
                                <X size={15} />
                            </button>
                        </div>
                        <p className="text-[13px] text-[var(--mut)] mt-0">
                            {t('This customer has no orders and will be permanently removed from your list.')}
                        </p>
                        <div className="hrm-form-actions">
                            <button type="button" className="sn-btn" onClick={() => setDeleteOpen(false)}>{t('Cancel')}</button>
                            <button type="button" className="sn-btn sn-btn-primary !bg-red-600" onClick={confirmDelete}>
                                <Trash2 size={14} /> {t('Delete')}
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </AppLayout>
    );
}
