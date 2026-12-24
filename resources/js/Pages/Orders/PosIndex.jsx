import { useMemo, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import {
    ArrowLeftRight,
    Banknote,
    ChevronLeft,
    ChevronRight,
    MessageSquareText,
    Printer,
    Receipt,
    Search,
    Send,
    Settings,
    ShoppingCart,
    Store,
    X,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import PosReturnExchangeModal from '@/Components/Pos/PosReturnExchangeModal';
import { EmptyState, PageHeader } from '@/Components/UI/DesignSystem';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { CopyButton, StatusPill, fmt, fmtInt } from './ui';

const DEFAULT_METHODS = ['Cash', 'bKash', 'Nagad', 'Card', 'Bank'];

export default function PosIndex({
    rows = [],
    summary = {},
    filters = {},
    pagination = {},
    products = [],
    paymentMethods = DEFAULT_METHODS,
    dueSmsTemplate = '',
}) {
    const [search, setSearch] = useState(filters.search || '');
    const [from, setFrom] = useState(filters.from || '');
    const [to, setTo] = useState(filters.to || '');
    const [paymentFilter, setPaymentFilter] = useState(filters.payment_method || '');
    const [statusFilter, setStatusFilter] = useState(filters.status || '');
    const [perPage, setPerPage] = useState(Number(filters.per_page || 20));
    const [returnOf, setReturnOf] = useState(null);
    const [dueOf, setDueOf] = useState(null);
    const [dueMethod, setDueMethod] = useState(paymentMethods[0] || DEFAULT_METHODS[0]);
    const [dueAmount, setDueAmount] = useState('');
    const [dueRef, setDueRef] = useState('');
    const [dueBusy, setDueBusy] = useState(false);
    const [smsOf, setSmsOf] = useState(null);
    const [smsMessage, setSmsMessage] = useState('');
    const [smsBusy, setSmsBusy] = useState(false);
    const [bulkSmsOpen, setBulkSmsOpen] = useState(false);
    const [bulkSmsBusy, setBulkSmsBusy] = useState(false);
    const [invQuery, setInvQuery] = useState('');
    const [invBusy, setInvBusy] = useState(false);
    const [notice, setNotice] = useState('');

    const openSmsModal = (row) => {
        setSmsOf(row);
        setSmsMessage(dueSmsTemplate || '');
    };

    const submitSingleDueSms = (e) => {
        e.preventDefault();
        if (!smsOf?.id || smsBusy) return;
        setSmsBusy(true);
        router.post(
            `/pos/orders/${smsOf.id}/due-sms`,
            { ...(smsMessage.trim() ? { message: smsMessage.trim() } : {}) },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setNotice(`${t('Due reminder SMS processed')} (${smsOf.invoice})`);
                    setSmsOf(null);
                },
                onFinish: () => setSmsBusy(false),
            },
        );
    };

    const submitBulkDueSms = (e) => {
        e.preventDefault();
        if (bulkSmsBusy) return;
        setBulkSmsBusy(true);
        router.post(
            '/pos/orders/due-sms/bulk',
            {},
            {
                preserveScroll: true,
                onSuccess: () => {
                    setNotice(t('Bulk due reminder SMS processed'));
                    setBulkSmsOpen(false);
                },
                onFinish: () => setBulkSmsBusy(false),
            },
        );
    };

    const openDueModal = (row) => {
        setDueOf(row);
        setDueMethod(paymentMethods[0] || DEFAULT_METHODS[0]);
        setDueAmount(String(Number(row.due) || ''));
        setDueRef('');
    };

    const submitDuePayment = (e) => {
        e.preventDefault();
        if (!dueOf?.id || dueBusy) return;
        const amt = Math.max(0, Number(dueAmount) || 0);
        if (amt <= 0) return;
        setDueBusy(true);
        router.post(
            `/pos/orders/${dueOf.id}/payments`,
            {
                method: dueMethod,
                amount: amt,
                ...(dueRef.trim() ? { reference: dueRef.trim() } : {}),
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setNotice(`${t('Payment recorded')} (${dueOf.invoice})`);
                    setDueOf(null);
                },
                onFinish: () => setDueBusy(false),
            },
        );
    };

    const runInvoiceLookup = async (e) => {
        e.preventDefault();
        const code = invQuery.trim();
        if (!code || invBusy) return;
        setInvBusy(true);
        try {
            const res = await fetch(`/pos/lookup?invoice=${encodeURIComponent(code)}`, {
                headers: { Accept: 'application/json' },
            });
            if (res.ok) {
                const payload = await res.json();
                const found = payload?.order || (payload?.id ? payload : null);
                if (found) {
                    setReturnOf(found);
                } else {
                    setNotice(`${t('Receipt not found')}: ${code}`);
                }
            } else {
                setNotice(`${t('Receipt not found')}: ${code}`);
            }
        } catch {
            setNotice(t('Could not look up invoice right now.'));
        } finally {
            setInvBusy(false);
        }
    };

    const apply = (extra = {}) => {
        const params = {
            search,
            from,
            to,
            payment_method: paymentFilter,
            status: statusFilter,
            per_page: perPage,
            ...extra,
        };
        const clean = {};
        for (const [k, v] of Object.entries(params)) {
            if (v !== '' && v !== null && v !== undefined && !(k === 'page' && v === 1)) clean[k] = v;
        }
        router.get('/orders/pos', clean, { preserveState: true, preserveScroll: true });
    };

    const submit = (e) => {
        e.preventDefault();
        apply({ page: 1 });
    };

    const reset = () => {
        setSearch('');
        setFrom('');
        setTo('');
        setPaymentFilter('');
        setStatusFilter('');
        router.get('/orders/pos', {}, { preserveState: true });
    };

    const safeRows = Array.isArray(rows) ? rows : [];
    const visibleRows = useMemo(() => {
        const q = search.trim().toLowerCase();
        return safeRows.filter((r) => {
            if (paymentFilter) {
                const rowMethod = String(r.payment_method || '').toLowerCase();
                const hasSplitMethod = Array.isArray(r.payments)
                    && r.payments.some((p) => String(p.method || '').toLowerCase() === paymentFilter.toLowerCase());
                if (rowMethod !== paymentFilter.toLowerCase() && !hasSplitMethod) return false;
            }
            if (statusFilter) {
                const rowPayStatus = r.payment_status || (Number(r.due) <= 0.005 ? 'full_paid' : (Number(r.paid) > 0.005 ? 'partially_paid' : 'unpaid'));
                if (statusFilter === 'due') {
                    if (!(Number(r.due) > 0)) return false;
                } else if (['full_paid', 'partially_paid', 'unpaid'].includes(statusFilter)) {
                    if (rowPayStatus !== statusFilter) return false;
                } else if (String(r.status || 'Delivered').toLowerCase() !== statusFilter.toLowerCase()) {
                    return false;
                }
            }
            if (!q) return true;
            return (
                String(r.invoice || '').toLowerCase().includes(q) ||
                String(r.customer || '').toLowerCase().includes(q) ||
                String(r.phone || '').toLowerCase().includes(q) ||
                String(r.staff_name || '').toLowerCase().includes(q) ||
                String(r.items || '').toLowerCase().includes(q)
            );
        });
    }, [safeRows, search, paymentFilter, statusFilter]);

    const curPage = Number(pagination.current || 1);
    const lastPage = Number(pagination.last || 1);
    const totalCount = Number(pagination.total ?? safeRows.length);

    const hasBreakdown =
        summary.cash_in_hand !== undefined ||
        summary.bkash_sales !== undefined ||
        summary.total_due !== undefined;

    const renderPaymentBadge = (r) => {
        if (Array.isArray(r.payments) && r.payments.length > 1) {
            return (
                <div className="pos-ord-pay-col">
                    <span className="pos-ord-pay-pill is-split">{t('Split')}</span>
                    <span className="ord-sub sn-num">
                        {r.payments.map((p) => `${t(p.method)} ${fmt(p.amount)}`).join(' + ')}
                    </span>
                </div>
            );
        }
        return (
            <span className="pos-ord-pay-pill">
                {t(r.payment_method || 'Cash')}
            </span>
        );
    };

    const renderPayStatusPill = (r) => {
        const ps = r.payment_status || (Number(r.due) <= 0.005 ? 'full_paid' : (Number(r.paid) > 0.005 ? 'partially_paid' : 'unpaid'));
        if (ps === 'unpaid') {
            return <span className="pos-pay-status-pill is-unpaid">{t('Unpaid')}</span>;
        }
        if (ps === 'partially_paid') {
            return <span className="pos-pay-status-pill is-partial">{t('Partially Paid')}</span>;
        }
        return <span className="pos-pay-status-pill is-full">{t('Full Paid')}</span>;
    };

    const dueOrdersCount = Number(summary.due_orders_count ?? safeRows.filter((r) => Number(r.due) > 0).length);

    return (
        <AppLayout title={t('POS Orders')}>
            <Head title={t('POS Orders')} />
            <div className="ord-pg">
                <PageHeader
                    title={t('POS Orders')}
                    subtitle={t('Walk-in counter receipts, daily cash & bKash summary, dues, and instant return/exchange')}
                    action={
                        <>
                            {dueOrdersCount > 0 && (
                                <button
                                    type="button"
                                    className="sn-btn"
                                    onClick={() => setBulkSmsOpen(true)}
                                    data-testid="pos-bulk-due-sms-btn"
                                >
                                    <Send size={14} strokeWidth={2} aria-hidden="true" />
                                    <span>{t('Send Due SMS')} ({fmtInt(dueOrdersCount)})</span>
                                </button>
                            )}
                            <Link href="/orders" className="sn-btn">
                                {t('Order List')}
                            </Link>
                            <Link href="/pos" className="sn-btn sn-btn-pri">
                                <ShoppingCart size={15} strokeWidth={2} aria-hidden="true" />
                                <span>{t('Open POS')}</span>
                            </Link>
                        </>
                    }
                />

                {notice && (
                    <div className="pos-ord-notice" role="status" data-testid="pos-ord-notice">
                        <span>{notice}</span>
                        <button type="button" className="pos-mini-reset" onClick={() => setNotice('')}>
                            {t('Dismiss')}
                        </button>
                    </div>
                )}

                {/* Summary KPI Strip */}
                <div className="ord-kpi-grid">
                    <div className="ord-kpi">
                        <div className="ord-kpi-lbl">{t('Today POS Sales')}</div>
                        <div className="ord-kpi-val sn-num">{fmt(summary.today_sales ?? 0)}</div>
                        <div className="ord-kpi-sub sn-num">{fmtInt(summary.today_orders ?? 0)} {t('orders')}</div>
                    </div>
                    <div className="ord-kpi">
                        <div className="ord-kpi-lbl">{t('Cash in hand')}</div>
                        <div className="ord-kpi-val sn-num" style={{ color: 'var(--ok)' }}>
                            {fmt(summary.cash_in_hand ?? summary.range_sales ?? 0)}
                        </div>
                        <div className="ord-kpi-sub sn-num">
                            {hasBreakdown
                                ? `${t('bKash')}: ${fmt(summary.bkash_sales ?? 0)} · ${t('Nagad')}: ${fmt(summary.nagad_sales ?? 0)}`
                                : `${fmtInt(summary.range_orders ?? 0)} ${t('orders')}`}
                        </div>
                    </div>
                    <div className="ord-kpi">
                        <div className="ord-kpi-lbl">{t('Counter Dues')}</div>
                        <div className="ord-kpi-val sn-num" style={{ color: Number(summary.total_due) > 0 ? 'var(--warn)' : 'var(--ink)' }}>
                            {fmt(summary.total_due ?? 0)}
                        </div>
                        <div className="ord-kpi-sub sn-num">
                            {dueOrdersCount > 0
                                ? `${fmtInt(summary.partially_paid_count ?? 0)} ${t('Partial')} · ${fmtInt(summary.unpaid_count ?? 0)} ${t('Unpaid')}`
                                : `${t('Refunds')}: ${fmt(summary.refunds_today ?? 0)}`}
                        </div>
                    </div>
                    <div className="ord-kpi">
                        <div className="ord-kpi-lbl">{t('This Month POS Sales')}</div>
                        <div className="ord-kpi-val sn-num">{fmt(summary.month_sales ?? 0)}</div>
                        <div className="ord-kpi-sub sn-num">
                            {fmtInt(summary.month_orders ?? totalCount)} {t('orders')}
                        </div>
                    </div>
                </div>

                {/* Quick Invoice Lookup (GET /pos/lookup?invoice=) */}
                <form className="ord-toolbar" onSubmit={runInvoiceLookup}>
                    <div className="ord-toolbar-row">
                        <div className="ord-search-wrap">
                            <Receipt size={15} className="ord-search-ic" aria-hidden="true" />
                            <input
                                type="search"
                                className="sn-input ord-search-inp"
                                value={invQuery}
                                onChange={(e) => setInvQuery(e.target.value)}
                                placeholder={t('Invoice # (e.g. POS-26041)')}
                            />
                        </div>
                        <button type="submit" className="sn-btn" disabled={invBusy || !invQuery.trim()}>
                            {invBusy ? t('Looking up…') : t('Find Receipt')}
                        </button>
                    </div>
                </form>

                {/* Search, Payment, Status & Date Range Bar */}
                <form className="ord-toolbar" onSubmit={submit}>
                    <div className="ord-toolbar-row">
                        <div className="ord-search-wrap">
                            <Search size={15} className="ord-search-ic" aria-hidden="true" />
                            <input
                                type="search"
                                className="sn-input ord-search-inp"
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder={t('Search POS receipt, customer, phone, staff...')}
                            />
                        </div>
                        <select
                            className="sn-select"
                            style={{ width: 'auto' }}
                            aria-label={t('Payment method')}
                            value={paymentFilter}
                            onChange={(e) => {
                                setPaymentFilter(e.target.value);
                                apply({ payment_method: e.target.value, page: 1 });
                            }}
                        >
                            <option value="">{t('All Payments')}</option>
                            {(Array.isArray(paymentMethods) ? paymentMethods : DEFAULT_METHODS).map((m) => (
                                <option key={m} value={m}>{t(m)}</option>
                            ))}
                            <option value="Split">{t('Split')}</option>
                        </select>
                        <select
                            className="sn-select"
                            style={{ width: 'auto' }}
                            aria-label={t('Status')}
                            value={statusFilter}
                            onChange={(e) => {
                                setStatusFilter(e.target.value);
                                apply({ status: e.target.value, page: 1 });
                            }}
                        >
                            <option value="">{t('All Statuses')}</option>
                            <option value="full_paid">{t('Full Paid')}</option>
                            <option value="partially_paid">{t('Partially Paid')}</option>
                            <option value="unpaid">{t('Unpaid')}</option>
                            <option value="due">{t('Has Due (Partial + Unpaid)')}</option>
                            <option value="Delivered">{t('Delivered')}</option>
                            <option value="Returned">{t('Returned')}</option>
                            <option value="Exchanged">{t('Exchanged')}</option>
                        </select>
                        <input
                            type="date"
                            className="sn-input"
                            style={{ width: 'auto' }}
                            aria-label={t('Date From')}
                            value={from}
                            onChange={(e) => setFrom(e.target.value)}
                        />
                        <input
                            type="date"
                            className="sn-input"
                            style={{ width: 'auto' }}
                            aria-label={t('Date To')}
                            value={to}
                            onChange={(e) => setTo(e.target.value)}
                        />
                        <select
                            className="sn-select"
                            style={{ width: 'auto' }}
                            aria-label={t('Rows per page')}
                            value={perPage}
                            onChange={(e) => {
                                const val = Number(e.target.value);
                                setPerPage(val);
                                apply({ per_page: val, page: 1 });
                            }}
                        >
                            {[20, 50, 100].map((n) => (
                                <option key={n} value={n}>{fmtInt(n)} / {t('page')}</option>
                            ))}
                        </select>
                        <button type="submit" className="sn-btn sn-btn-pri">
                            {t('Filter')}
                        </button>
                        {(search || from || to || paymentFilter || statusFilter) && (
                            <button type="button" className="sn-btn" onClick={reset}>
                                {t('Reset')}
                            </button>
                        )}
                    </div>
                </form>

                {/* POS Receipts Table + Mobile Cards */}
                <div className="ord-table-card">
                    {visibleRows.length === 0 ? (
                        <EmptyState
                            icon={Store}
                            title={safeRows.length === 0 ? t('No POS orders yet') : t('No matching POS receipts')}
                            description={
                                safeRows.length === 0
                                    ? t('Walk-in sales created from the POS terminal will appear here with printable receipts.')
                                    : t('Try clearing the payment, status, or search filter.')
                            }
                            action={
                                safeRows.length === 0 ? (
                                    <Link href="/pos" className="sn-btn sn-btn-pri">
                                        {t('Open POS')}
                                    </Link>
                                ) : (
                                    <button type="button" className="sn-btn" onClick={reset}>
                                        {t('Reset')}
                                    </button>
                                )
                            }
                        />
                    ) : (
                        <>
                            <div className="ord-table-wrap">
                                <table className="ord-tbl">
                                    <thead>
                                        <tr>
                                            <th>{t('Receipt / Invoice')}</th>
                                            <th>{t('When')}</th>
                                            <th>{t('Customer')}</th>
                                            <th>{t('Items')}</th>
                                            <th>{t('Payment')}</th>
                                            <th>{t('Staff')}</th>
                                            <th>{t('Status')}</th>
                                            <th style={{ textAlign: 'right' }}>{t('Total / Due')}</th>
                                            <th style={{ textAlign: 'right' }}>{t('Actions')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {visibleRows.map((r) => {
                                            const rowDue = Number(r.due) || 0;
                                            return (
                                                <tr key={r.id}>
                                                    <td>
                                                        <div className="ord-inv-row">
                                                            <button
                                                                type="button"
                                                                className="ord-inv-link sn-mono"
                                                                style={{ background: 'none', border: 'none', padding: 0, cursor: 'pointer' }}
                                                                onClick={() => router.visit(`/orders/${r.id}`)}
                                                            >
                                                                {r.invoice}
                                                            </button>
                                                            <CopyButton value={r.invoice} label={t('Copy invoice')} />
                                                        </div>
                                                    </td>
                                                    <td>
                                                        <span className="ord-date-line sn-num">{toLocaleDigits(r.when || '')}</span>
                                                    </td>
                                                    <td>
                                                        <div className="ord-cust">
                                                            <span className="ord-cust-name">{r.customer || t('Walk-in Customer')}</span>
                                                            {r.phone && (
                                                                <div className="ord-cust-phone">
                                                                    <span className="sn-mono">{toLocaleDigits(r.phone)}</span>
                                                                    <CopyButton value={r.phone} label={t('Copy phone')} />
                                                                </div>
                                                            )}
                                                        </div>
                                                    </td>
                                                    <td>
                                                        <span className="ord-sub" style={{ color: 'var(--ink)' }}>
                                                            {typeof r.items === 'string' ? r.items : `${fmtInt(r.items || 0)} ${t('items')}`}
                                                        </span>
                                                    </td>
                                                    <td>{renderPaymentBadge(r)}</td>
                                                    <td>
                                                        <span className="ord-sub">{r.staff_name || t('Owner')}</span>
                                                    </td>
                                                    <td>
                                                        <StatusPill status={r.status || 'Delivered'} />
                                                    </td>
                                                    <td style={{ textAlign: 'right' }}>
                                                        <div className="pos-ord-amt-col">
                                                            <strong className="sn-num">{fmt(r.total)}</strong>
                                                            {renderPayStatusPill(r)}
                                                            {rowDue > 0 && (
                                                                <span className="pos-ord-due-lbl sn-num">
                                                                    {t('Due')}: {fmt(rowDue)}
                                                                </span>
                                                            )}
                                                        </div>
                                                    </td>
                                                    <td style={{ whiteSpace: 'nowrap' }}>
                                                        <div className="ord-acts" style={{ flexWrap: 'nowrap', justifyContent: 'flex-end' }}>
                                                            {rowDue > 0 && (
                                                                <>
                                                                    <button
                                                                        type="button"
                                                                        className="ord-act-btn"
                                                                        title={t('Collect Due')}
                                                                        onClick={() => openDueModal(r)}
                                                                        data-testid={`pos-ord-pay-${r.id}`}
                                                                    >
                                                                        <Banknote size={13} aria-hidden="true" />
                                                                    </button>
                                                                    <button
                                                                        type="button"
                                                                        className="ord-act-btn"
                                                                        title={t('Send Due Reminder SMS')}
                                                                        onClick={() => openSmsModal(r)}
                                                                        data-testid={`pos-ord-sms-${r.id}`}
                                                                    >
                                                                        <MessageSquareText size={13} aria-hidden="true" />
                                                                    </button>
                                                                </>
                                                            )}
                                                            <button
                                                                type="button"
                                                                className="ord-act-btn"
                                                                title={t('Return & Exchange')}
                                                                onClick={() => setReturnOf(r)}
                                                                data-testid={`pos-ord-return-${r.id}`}
                                                            >
                                                                <ArrowLeftRight size={13} aria-hidden="true" />
                                                            </button>
                                                            <Link href={`/orders/${r.id}`} className="ord-act-btn is-pri">
                                                                {t('Open')}
                                                            </Link>
                                                            <a
                                                                href={`/orders/${r.id}/invoice?size=80mm`}
                                                                target="_blank"
                                                                rel="noreferrer"
                                                                className="ord-act-btn"
                                                                title={t('Print Receipt')}
                                                            >
                                                                <Printer size={13} aria-hidden="true" />
                                                            </a>
                                                        </div>
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>

                            <div className="ord-mobile-list">
                                {visibleRows.map((r) => {
                                    const rowDue = Number(r.due) || 0;
                                    return (
                                        <article key={r.id} className="ord-mcard">
                                            <div className="ord-mcard-top">
                                                <div>
                                                    <div className="ord-inv-row">
                                                        <Link href={`/orders/${r.id}`} className="ord-inv-link sn-mono">
                                                            {r.invoice}
                                                        </Link>
                                                        <CopyButton value={r.invoice} label={t('Copy invoice')} />
                                                    </div>
                                                    <span className="ord-date-line sn-num">{toLocaleDigits(r.when || '')}</span>
                                                </div>
                                                <div className="ord-amt">
                                                    <span className="ord-amt-total sn-num">{fmt(r.total)}</span>
                                                    {renderPayStatusPill(r)}
                                                    {rowDue > 0 && (
                                                        <span className="pos-ord-due-lbl sn-num">
                                                            {t('Due')}: {fmt(rowDue)}
                                                        </span>
                                                    )}
                                                </div>
                                            </div>
                                            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 8 }}>
                                                <div>
                                                    <div className="ord-cust-name">{r.customer || t('Walk-in Customer')}</div>
                                                    {r.phone && <div className="ord-sub sn-mono">{toLocaleDigits(r.phone)}</div>}
                                                </div>
                                                <StatusPill status={r.status || 'Delivered'} />
                                            </div>
                                            <div className="ord-sub">
                                                {typeof r.items === 'string' ? r.items : `${fmtInt(r.items || 0)} ${t('items')}`}
                                            </div>
                                            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
                                                {renderPaymentBadge(r)}
                                                <span className="ord-sub">{t('Staff')}: {r.staff_name || t('Owner')}</span>
                                            </div>
                                            <div className="ord-mcard-foot">
                                                <span className="ord-sub">
                                                    <Receipt size={12} style={{ verticalAlign: -2, marginRight: 4 }} aria-hidden="true" />
                                                    POS
                                                </span>
                                                <div className="ord-acts">
                                                    {rowDue > 0 && (
                                                        <>
                                                            <button
                                                                type="button"
                                                                className="ord-act-btn"
                                                                onClick={() => openDueModal(r)}
                                                            >
                                                                <Banknote size={13} aria-hidden="true" />
                                                                <span>{t('Collect Due')}</span>
                                                            </button>
                                                            <button
                                                                type="button"
                                                                className="ord-act-btn"
                                                                onClick={() => openSmsModal(r)}
                                                            >
                                                                <MessageSquareText size={13} aria-hidden="true" />
                                                                <span>{t('SMS')}</span>
                                                            </button>
                                                        </>
                                                    )}
                                                    <button
                                                        type="button"
                                                        className="ord-act-btn"
                                                        onClick={() => setReturnOf(r)}
                                                    >
                                                        <ArrowLeftRight size={13} aria-hidden="true" />
                                                        <span>{t('Return')}</span>
                                                    </button>
                                                    <Link href={`/orders/${r.id}`} className="ord-act-btn is-pri">
                                                        {t('Open')}
                                                    </Link>
                                                    <a href={`/orders/${r.id}/invoice?size=80mm`} target="_blank" rel="noreferrer" className="ord-act-btn">
                                                        <Printer size={13} aria-hidden="true" />
                                                    </a>
                                                </div>
                                            </div>
                                        </article>
                                    );
                                })}
                            </div>

                            {lastPage > 1 && (
                                <div className="ord-pager">
                                    <span className="sn-num">
                                        {t('Page')} {fmtInt(curPage)} / {fmtInt(lastPage)} ({fmtInt(totalCount)} {t('orders')})
                                    </span>
                                    <div className="ord-pager-btns">
                                        <button
                                            type="button"
                                            className="sn-btn sn-btn-sm"
                                            disabled={curPage <= 1}
                                            onClick={() => apply({ page: curPage - 1 })}
                                        >
                                            <ChevronLeft size={14} aria-hidden="true" />
                                            <span>{t('Previous')}</span>
                                        </button>
                                        <button
                                            type="button"
                                            className="sn-btn sn-btn-sm"
                                            disabled={curPage >= lastPage}
                                            onClick={() => apply({ page: curPage + 1 })}
                                        >
                                            <span>{t('Next')}</span>
                                            <ChevronRight size={14} aria-hidden="true" />
                                        </button>
                                    </div>
                                </div>
                            )}
                        </>
                    )}
                </div>
            </div>

            {returnOf && (
                <PosReturnExchangeModal
                    receipt={returnOf}
                    products={products}
                    paymentMethods={paymentMethods}
                    onClose={() => setReturnOf(null)}
                    onCompleted={(res) => {
                        setNotice(
                            res.mode === 'exchange'
                                ? `${t('Exchange recorded')} (${res.invoice})`
                                : `${t('Return & refund recorded')} (${res.invoice})`,
                        );
                    }}
                />
            )}

            {dueOf && (
                <div className="overlay" onClick={() => setDueOf(null)}>
                    <form
                        className="modal sn-modal"
                        role="dialog"
                        aria-modal="true"
                        aria-label={`${t('Collect Due')} ${dueOf.invoice}`}
                        onSubmit={submitDuePayment}
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="sn-modal-head">
                            <div>
                                <h3 className="sn-modal-title">{t('Collect Due')}</h3>
                                <div className="ord-sub sn-mono">
                                    {dueOf.invoice} · {t('Due')}: {fmt(dueOf.due)}
                                </div>
                            </div>
                            <button type="button" className="sn-icon-btn" onClick={() => setDueOf(null)} aria-label={t('Close')}>
                                <X size={16} />
                            </button>
                        </div>
                        <div style={{ display: 'grid', gap: 12, padding: '12px 0' }}>
                            <label style={{ display: 'grid', gap: 4 }}>
                                <span className="ord-sub">{t('Payment method')}</span>
                                <select
                                    className="sn-select"
                                    value={dueMethod}
                                    onChange={(e) => setDueMethod(e.target.value)}
                                >
                                    {(Array.isArray(paymentMethods) ? paymentMethods : DEFAULT_METHODS).map((m) => (
                                        <option key={m} value={m}>{t(m)}</option>
                                    ))}
                                </select>
                            </label>
                            <label style={{ display: 'grid', gap: 4 }}>
                                <span className="ord-sub">{t('Amount')}</span>
                                <input
                                    type="number"
                                    min="1"
                                    step="any"
                                    max={Number(dueOf.due) || undefined}
                                    className="sn-input sn-num"
                                    value={dueAmount}
                                    onChange={(e) => setDueAmount(e.target.value)}
                                    required
                                />
                            </label>
                            <label style={{ display: 'grid', gap: 4 }}>
                                <span className="ord-sub">{t('Reference / TrxID (optional)')}</span>
                                <input
                                    type="text"
                                    className="sn-input sn-mono"
                                    value={dueRef}
                                    onChange={(e) => setDueRef(e.target.value)}
                                />
                            </label>
                        </div>
                        <div style={{ display: 'flex', justifyContent: 'flex-end', gap: 8 }}>
                            <button type="button" className="sn-btn" onClick={() => setDueOf(null)}>
                                {t('Cancel')}
                            </button>
                            <button type="submit" className="sn-btn sn-btn-pri" disabled={dueBusy || !(Number(dueAmount) > 0)}>
                                {dueBusy ? t('Saving…') : t('Record Payment')}
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {smsOf && (
                <div className="overlay" onClick={() => setSmsOf(null)}>
                    <form
                        className="modal sn-modal"
                        role="dialog"
                        aria-modal="true"
                        aria-label={`${t('Send Due Reminder SMS')} ${smsOf.invoice}`}
                        onSubmit={submitSingleDueSms}
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="sn-modal-head">
                            <div>
                                <h3 className="sn-modal-title">{t('Send Due Reminder SMS')}</h3>
                                <div className="ord-sub sn-mono">
                                    {smsOf.invoice} · {smsOf.customer} ({toLocaleDigits(smsOf.phone || t('No phone'))}) · {t('Due')}: {fmt(smsOf.due)}
                                </div>
                            </div>
                            <button type="button" className="sn-icon-btn" onClick={() => setSmsOf(null)} aria-label={t('Close')}>
                                <X size={16} />
                            </button>
                        </div>
                        <div style={{ display: 'grid', gap: 10, padding: '12px 0' }}>
                            <label style={{ display: 'grid', gap: 4 }}>
                                <span className="ord-sub">{t('SMS Message (placeholders: {name}, {invoice}, {due}, {shop}, {phone})')}</span>
                                <textarea
                                    rows="4"
                                    className="sn-input"
                                    style={{ height: 'auto', padding: '8px 10px' }}
                                    value={smsMessage}
                                    onChange={(e) => setSmsMessage(e.target.value)}
                                />
                            </label>
                            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', fontSize: 12 }}>
                                <span className="ord-sub">{t('Uses your saved POS Due Reminder template by default.')}</span>
                                <Link href="/settings?group=business" className="ord-inv-link" style={{ display: 'inline-flex', alignItems: 'center', gap: 4 }}>
                                    <Settings size={12} aria-hidden="true" />
                                    <span>{t('Edit Default Template')}</span>
                                </Link>
                            </div>
                        </div>
                        <div style={{ display: 'flex', justifyContent: 'flex-end', gap: 8 }}>
                            <button type="button" className="sn-btn" onClick={() => setSmsOf(null)}>
                                {t('Cancel')}
                            </button>
                            <button type="submit" className="sn-btn sn-btn-pri" disabled={smsBusy || !smsOf.phone}>
                                <Send size={13} aria-hidden="true" />
                                <span>{smsBusy ? t('Sending…') : t('Send SMS')}</span>
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {bulkSmsOpen && (
                <div className="overlay" onClick={() => setBulkSmsOpen(false)}>
                    <form
                        className="modal sn-modal"
                        role="dialog"
                        aria-modal="true"
                        aria-label={t('Send Due Reminder SMS to All Due Customers')}
                        onSubmit={submitBulkDueSms}
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="sn-modal-head">
                            <div>
                                <h3 className="sn-modal-title">{t('Send Due SMS to All Due Customers')}</h3>
                                <div className="ord-sub">
                                    {fmtInt(dueOrdersCount)} {t('due POS orders')} ({t('Total due')}: {fmt(summary.total_due ?? 0)})
                                </div>
                            </div>
                            <button type="button" className="sn-icon-btn" onClick={() => setBulkSmsOpen(false)} aria-label={t('Close')}>
                                <X size={16} />
                            </button>
                        </div>
                        <div style={{ display: 'grid', gap: 10, padding: '12px 0' }}>
                            <div className="ord-sub" style={{ lineHeight: 1.5 }}>
                                {t('Customers who already received a due reminder SMS within the last 24 hours or have no mobile number are automatically skipped.')}
                            </div>
                            <div style={{ padding: '10px 12px', borderRadius: 8, background: 'var(--track-bg)', border: '1px solid var(--line)', fontSize: 12.5, lineHeight: 1.5 }}>
                                <div className="ord-sub" style={{ fontWeight: 700, marginBottom: 4 }}>{t('Active Template')}</div>
                                <div>{dueSmsTemplate}</div>
                            </div>
                            <div style={{ textAlign: 'right', fontSize: 12 }}>
                                <Link href="/settings?group=business" className="ord-inv-link" style={{ display: 'inline-flex', alignItems: 'center', gap: 4 }}>
                                    <Settings size={12} aria-hidden="true" />
                                    <span>{t('Customize Template in Settings')}</span>
                                </Link>
                            </div>
                        </div>
                        <div style={{ display: 'flex', justifyContent: 'flex-end', gap: 8 }}>
                            <button type="button" className="sn-btn" onClick={() => setBulkSmsOpen(false)}>
                                {t('Cancel')}
                            </button>
                            <button type="submit" className="sn-btn sn-btn-pri" disabled={bulkSmsBusy}>
                                <Send size={13} aria-hidden="true" />
                                <span>{bulkSmsBusy ? t('Sending…') : `${t('Send Now')} (${fmtInt(dueOrdersCount)})`}</span>
                            </button>
                        </div>
                    </form>
                </div>
            )}
        </AppLayout>
    );
}
