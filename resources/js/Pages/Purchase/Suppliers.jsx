import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { AlertTriangle, Building2, Plus, Search, X } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { confirmDialog } from '@/lib/confirm';
import { EmptyState, Tabs } from '@/Components/UI/DesignSystem';
import StockBadge from '@/Components/Inventory/StockBadge';
import { CopyButton } from '@/Pages/Orders/ui';
import { calcSupplierLedgerSummary } from '@/Pages/Inventory/inventoryHelpers';
import { Link } from '@inertiajs/react';
import { PageHead, PayModal, fmt, fmtDate } from './shared';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';

function isValidBdPhone(raw) {
    const trimmed = String(raw || '').trim();
    if (!trimmed) return true;
    const norm = trimmed.replace(/[\s\-()]/g, '').replace(/^\+?880/, '0');
    return /^01[3-9]\d{8}$/.test(norm);
}

function SupplierFormModal({ supplier, onClose }) {
    const form = useForm({
        name: supplier?.name || '',
        phone: supplier?.phone || '',
        email: supplier?.email || '',
        address: supplier?.address || '',
        terms_days: supplier?.terms_days ?? 30,
        note: supplier?.note || '',
    });
    const phoneInvalid = form.data.phone.trim() !== '' && !isValidBdPhone(form.data.phone);
    const submit = (e) => {
        e.preventDefault();
        if (phoneInvalid) return;
        if (supplier) form.patch(`/suppliers/${supplier.id}`, { onSuccess: onClose });
        else form.post('/suppliers', { onSuccess: onClose });
    };

    return (
        <div className="overlay" onClick={onClose}>
            <div className="modal sn-modal" style={{ maxWidth: 480, width: '92vw', padding: 0 }} onClick={(e) => e.stopPropagation()}>
                <div className="sn-modal-head">
                    <h3 className="sn-modal-title">{supplier ? t('Edit Supplier') : t('Add Supplier')}</h3>
                    <button type="button" className="sn-icon-btn" onClick={onClose} aria-label={t('Close')}>
                        <X size={16} aria-hidden="true" />
                    </button>
                </div>
                <form onSubmit={submit}>
                    <div className="sn-modal-body space-y-3">
                        <div className="inv-field">
                            <label className="inv-label">{t('Name')} *</label>
                            <input className="sn-input" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} required />
                            {form.errors.name && <div className="text-xs font-semibold" style={{ color: '#dc2626' }}>{form.errors.name}</div>}
                        </div>
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div className="inv-field">
                                <label className="inv-label">{t('Phone')}</label>
                                <input
                                    className="sn-input sn-mono"
                                    placeholder="017XXXXXXXX"
                                    style={phoneInvalid ? { borderColor: '#dc2626', background: '#fef2f2' } : undefined}
                                    value={form.data.phone}
                                    onChange={(e) => form.setData('phone', e.target.value)}
                                />
                                {phoneInvalid && (
                                    <div className="text-xs font-semibold" role="alert" style={{ color: '#dc2626' }}>
                                        {t('Enter a valid 11-digit Bangladesh mobile number (e.g. 017XXXXXXXX).')}
                                    </div>
                                )}
                                {form.errors.phone && <div className="text-xs font-semibold" style={{ color: '#dc2626' }}>{form.errors.phone}</div>}
                            </div>
                            <div className="inv-field">
                                <label className="inv-label">{t('Terms (days)')}</label>
                                <input className="sn-input sn-num" type="number" min="0" max="365" value={form.data.terms_days} onChange={(e) => form.setData('terms_days', e.target.value)} />
                            </div>
                        </div>
                        <div className="inv-field">
                            <label className="inv-label">{t('Email')}</label>
                            <input className="sn-input" type="email" value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} />
                            {form.errors.email && <div className="text-xs font-semibold" style={{ color: '#dc2626' }}>{form.errors.email}</div>}
                        </div>
                        <div className="inv-field">
                            <label className="inv-label">{t('Address')}</label>
                            <textarea className="sn-input" style={{ minHeight: 64, paddingTop: 9 }} value={form.data.address} onChange={(e) => form.setData('address', e.target.value)} />
                        </div>
                        <div className="inv-field">
                            <label className="inv-label">{t('Note')}</label>
                            <textarea className="sn-input" style={{ minHeight: 64, paddingTop: 9 }} value={form.data.note} onChange={(e) => form.setData('note', e.target.value)} />
                        </div>
                    </div>
                    <div className="sn-modal-foot">
                        <button type="button" className="sn-btn" onClick={onClose}>{t('Cancel')}</button>
                        <button type="submit" className="sn-btn sn-btn-pri" disabled={form.processing || phoneInvalid || !form.data.name.trim()}>{t('Save')}</button>
                    </div>
                </form>
            </div>
        </div>
    );
}

export default function Suppliers({
    tab = 'suppliers',
    q = '',
    stats = {},
    rows = [],
    reorderRows = [],
    reportRows = [],
    reportFrom = '',
    reportTo = '',
    accounts = [],
    today = '2026-12-18',
}) {
    const [search, setSearch] = useState(q || '');
    const [formFor, setFormFor] = useState(undefined);
    const [payFor, setPayFor] = useState(null);
    const [from, setFrom] = useState(reportFrom);
    const [to, setTo] = useState(reportTo);
    const go = (patch) => router.get('/suppliers', { tab, q: q || undefined, from: reportFrom, to: reportTo, ...patch }, { preserveState: true, replace: true });

    const ledgerTotals = calcSupplierLedgerSummary(rows);

    const del = async (row) => {
        if (await confirmDialog(t('Delete this supplier?'))) {
            router.delete(`/suppliers/${row.id}`, { preserveScroll: true });
        }
    };

    const TABS = [
        { key: 'suppliers', label: t('Suppliers'), count: rows.length },
        { key: 'reorder', label: t('Reorder'), count: reorderRows.length },
        { key: 'report', label: t('Purchase Report'), count: reportRows.length },
    ];

    return (
        <AppLayout title={t('Suppliers')}>
            <Head title={t('Suppliers')} />
            <div className="pur-sh-page">
                <PageHead title={t('Suppliers')} subtitle={t('Manage vendor ledgers, payment terms, overdue balances, and reorder triggers')}>
                    <Link href="/purchases/create" className="sn-btn">{t('New Purchase')}</Link>
                    <button type="button" className="sn-btn sn-btn-pri" onClick={() => setFormFor(null)}>
                        <Plus size={14} aria-hidden="true" />
                        <span>{t('Add Supplier')}</span>
                    </button>
                </PageHead>

                {stats.overdueSuppliers > 0 && (
                    <div className="dlv-alert is-bad">
                        <div className="flex items-center gap-2">
                            <AlertTriangle size={16} aria-hidden="true" />
                            <span>
                                <b>{toLocaleDigits(stats.overdueSuppliers)}</b> {t('suppliers have overdue bills totaling')}{' '}
                                <b>{fmt(stats.overdueAmount)}</b>
                            </span>
                        </div>
                    </div>
                )}

                <div className="dlv-money-strip">
                    <div className="dlv-money-box is-cod">
                        <span className="dlv-money-lbl">{t('Total purchased')}</span>
                        <span className="dlv-money-val sn-num">{fmt(ledgerTotals.totalPurchased)}</span>
                        <span className="dlv-money-sub">{toLocaleDigits(rows.length)} {t('suppliers')}</span>
                    </div>
                    <div className="dlv-money-box is-charge">
                        <span className="dlv-money-lbl">{t('Total due (bills)')}</span>
                        <span className="dlv-money-val sn-num" style={{ color: stats.totalDue > 0 ? 'var(--warn)' : 'var(--ok)' }}>{fmt(stats.totalDue || 0)}</span>
                        <span className="dlv-money-sub">{toLocaleDigits(stats.suppliersWithDue || 0)} {t('suppliers with due')}</span>
                    </div>
                    <div className="dlv-money-box is-payable">
                        <span className="dlv-money-lbl">{t('Overdue amount')}</span>
                        <span className="dlv-money-val sn-num" style={{ color: stats.overdueAmount > 0 ? 'var(--bad)' : 'var(--ok)' }}>{fmt(stats.overdueAmount || 0)}</span>
                        <span className="dlv-money-sub">{toLocaleDigits(stats.overdueSuppliers || 0)} {t('overdue suppliers')}</span>
                    </div>
                    <button type="button" className="dlv-money-box is-paid text-left cursor-pointer" onClick={() => go({ tab: 'reorder' })}>
                        <span className="dlv-money-lbl">{t('Products to reorder')}</span>
                        <span className="dlv-money-val sn-num">{toLocaleDigits(stats.reorderCount || 0)}</span>
                        <span className="dlv-money-sub">{t('At or below reorder point')}</span>
                    </button>
                </div>

                <Tabs items={TABS} active={tab} onChange={(k) => go({ tab: k })} />

                {tab === 'suppliers' && (
                    <div className="space-y-4">
                        <div className="ord-toolbar">
                            <form className="flex flex-wrap items-center gap-2 flex-1" onSubmit={(e) => { e.preventDefault(); go({ q: search || undefined }); }}>
                                <div className="ord-search-wrap">
                                    <Search size={15} className="ord-search-ic" aria-hidden="true" />
                                    <input
                                        className="sn-input ord-search-inp"
                                        placeholder={t('Search name or phone')}
                                        aria-label={t('Search suppliers')}
                                        value={search}
                                        onChange={(e) => setSearch(e.target.value)}
                                    />
                                </div>
                                <button type="submit" className="sn-btn">{t('Filter')}</button>
                            </form>
                        </div>

                        {rows.length === 0 ? (
                            <div className="sn-card p-6">
                                <EmptyState
                                    icon={Building2}
                                    title={t('No suppliers yet.')}
                                    description={t('Add your textile mills or wholesalers to track bills, terms, and payables.')}
                                    action={<button type="button" className="sn-btn sn-btn-pri" onClick={() => setFormFor(null)}>{t('Add Supplier')}</button>}
                                />
                            </div>
                        ) : (
                            <>
                                <div className="ord-desk-wrap sn-card p-0 overflow-hidden">
                                    <div className="sn-table-wrap">
                                        <table className="sn-table">
                                            <thead>
                                                <tr>
                                                    <th>{t('Supplier')}</th>
                                                    <th>{t('Phone')}</th>
                                                    <th>{t('Purchases')}</th>
                                                    <th>{t('Total purchased')}</th>
                                                    <th>{t('Due (bills)')}</th>
                                                    <th>{t('Credit')}</th>
                                                    <th>{t('Oldest due date')}</th>
                                                    <th>{t('Needs attention')}</th>
                                                    <th className="text-right">{t('Actions')}</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {rows.map((r) => (
                                                    <tr key={r.id} className={r.overdue > 0 ? 'inv-row-out' : r.due > 0 ? 'inv-row-low' : ''}>
                                                        <td>
                                                            <div className="flex items-center gap-2.5">
                                                                <span className="h-8 w-8 rounded-full flex items-center justify-center text-xs font-extrabold flex-shrink-0" style={{ background: 'var(--sn-acc-soft)', color: 'var(--sn-acc)' }}>
                                                                    {r.initials}
                                                                </span>
                                                                <div>
                                                                    <Link href={`/suppliers/${r.id}`} className="font-bold leading-snug" style={{ color: 'var(--sn-acc)' }}>{r.name}</Link>
                                                                    <div className="text-[11.5px] sn-num" style={{ color: 'var(--mut)' }}>
                                                                        {toLocaleDigits(r.terms_days)}d {t('Terms')}
                                                                        {r.last_purchase ? ` · ${t('Last purchase')}: ${fmtDate(r.last_purchase)}` : ''}
                                                                    </div>
                                                                </div>
                                                            </div>
                                                        </td>
                                                        <td>
                                                            <div className="flex items-center gap-1 whitespace-nowrap">
                                                                <span className="sn-num text-xs">{r.phone || '—'}</span>
                                                                {r.phone && <CopyButton value={r.phone} compact />}
                                                            </div>
                                                        </td>
                                                        <td className="sn-num">{toLocaleDigits(r.purchases)}</td>
                                                        <td className="sn-num font-semibold whitespace-nowrap">{fmt(r.total_purchased)}</td>
                                                        <td className="sn-num font-extrabold whitespace-nowrap" style={{ color: r.due > 0 ? 'var(--bad)' : 'var(--mut)' }}>{r.due > 0 ? fmt(r.due) : '—'}</td>
                                                        <td className="sn-num font-bold whitespace-nowrap" style={{ color: r.credit > 0 ? 'var(--ok)' : 'var(--mut)' }}>{r.credit > 0 ? fmt(r.credit) : '—'}</td>
                                                        <td className="text-xs whitespace-nowrap">{r.due > 0 ? fmtDate(r.oldest_due_date) : '—'}</td>
                                                        <td className="whitespace-nowrap">{r.overdue > 0 ? <span className="sn-badge bad">{t('Overdue')} {fmt(r.overdue)}</span> : '—'}</td>
                                                        <td>
                                                            <div className="flex items-center justify-end gap-1.5 whitespace-nowrap">
                                                                <Link href={`/suppliers/${r.id}`} className="sn-btn sm">{t('View')}</Link>
                                                                {r.due > 0 && <button type="button" className="sn-btn sm pri" onClick={() => setPayFor(r)}>{t('Pay')}</button>}
                                                                <button type="button" className="sn-btn sm" onClick={() => setFormFor(r)}>{t('Edit')}</button>
                                                                {!r.has_purchases && <button type="button" className="sn-btn sm is-danger" onClick={() => del(r)}>{t('Delete')}</button>}
                                                            </div>
                                                        </td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                    <div className="px-4 py-2.5 text-xs border-t" style={{ borderColor: 'var(--line)', color: 'var(--mut)' }}>
                                        {t('Showing')} {toLocaleDigits(rows.length)} {t('suppliers')}
                                    </div>
                                </div>

                                <div className="ord-mobile-list">
                                    {rows.map((r) => (
                                        <div key={r.id} className={`ord-mcard ${r.overdue > 0 ? 'is-st-returned' : r.due > 0 ? 'is-st-pending' : 'is-st-delivered'}`}>
                                            <div className="ord-mcard-head">
                                                <div>
                                                    <Link href={`/suppliers/${r.id}`} className="font-bold text-sm" style={{ color: 'var(--sn-acc)' }}>{r.name}</Link>
                                                    <div className="sn-num text-xs" style={{ color: 'var(--mut)' }}>{r.phone || '—'} · {toLocaleDigits(r.terms_days)}d</div>
                                                </div>
                                                {r.overdue > 0 && <span className="sn-badge bad">{t('Overdue')} {fmt(r.overdue)}</span>}
                                            </div>
                                            <div className="ord-mcard-body">
                                                <div className="ord-mcard-grid">
                                                    <div><div className="text-[11px]" style={{ color: 'var(--mut)' }}>{t('Total purchased')}</div><b className="sn-num">{fmt(r.total_purchased)}</b></div>
                                                    <div><div className="text-[11px]" style={{ color: 'var(--mut)' }}>{t('Due (bills)')}</div><b className="sn-num" style={{ color: r.due > 0 ? 'var(--bad)' : 'var(--ok)' }}>{r.due > 0 ? fmt(r.due) : '—'}</b></div>
                                                </div>
                                            </div>
                                            <div className="ord-mcard-foot">
                                                <Link href={`/suppliers/${r.id}`} className="sn-btn sm">{t('View')}</Link>
                                                <button type="button" className="sn-btn sm" onClick={() => setFormFor(r)}>{t('Edit')}</button>
                                                <div className="flex gap-1.5">
                                                    {r.due > 0 && <button type="button" className="sn-btn sm pri" onClick={() => setPayFor(r)}>{t('Pay')}</button>}
                                                    {!r.has_purchases && <button type="button" className="sn-btn sm is-danger" onClick={() => del(r)}>{t('Delete')}</button>}
                                                </div>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            </>
                        )}
                    </div>
                )}

                {tab === 'reorder' && (
                    reorderRows.length === 0 ? (
                        <div className="sn-card p-6">
                            <EmptyState title={t('Nothing to reorder right now.')} description={t('All supplier-sourced SKUs are stocked above alert levels.')} />
                        </div>
                    ) : (
                        <>
                            <div className="ord-desk-wrap sn-card p-0 overflow-hidden">
                                <div className="sn-table-wrap">
                                    <table className="sn-table">
                                        <thead>
                                            <tr>
                                                <th>{t('Product')}</th>
                                                <th>{t('Stock')}</th>
                                                <th>{t('Reorder point')}</th>
                                                <th>{t('Supplier')}</th>
                                                <th>{t('Last cost')}</th>
                                                <th>{t('Suggested qty')}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {reorderRows.map((r) => (
                                                <tr key={r.id} className={r.stock <= 0 ? 'inv-row-out' : 'inv-row-low'}>
                                                    <td>
                                                        <div className="font-bold">{r.name}</div>
                                                        <div className="inv-mono text-xs" style={{ color: 'var(--mut)' }}>{t('SKU:')} {r.sku}</div>
                                                    </td>
                                                    <td><StockBadge item={{ stock_qty: r.stock, available: r.stock, alert_qty: r.alert_qty }} compact /></td>
                                                    <td className="sn-num">{toLocaleDigits(r.alert_qty)}</td>
                                                    <td className="font-medium">{r.supplier || '—'}</td>
                                                    <td className="sn-num font-semibold">{r.last_cost > 0 ? fmt(r.last_cost) : '—'}</td>
                                                    <td className="sn-num font-extrabold" style={{ color: 'var(--sn-acc)' }}>+{toLocaleDigits(r.suggested)}</td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </div>

                            <div className="ord-mobile-list">
                                {reorderRows.map((r) => (
                                    <div key={r.id} className={`ord-mcard ${r.stock <= 0 ? 'is-st-returned' : 'is-st-pending'}`}>
                                        <div className="ord-mcard-head">
                                            <div>
                                                <Link href={`/suppliers/${r.id}`} className="font-bold text-sm" style={{ color: 'var(--sn-acc)' }}>{r.name}</Link>
                                                <div className="inv-mono text-xs" style={{ color: 'var(--mut)' }}>{r.sku}</div>
                                            </div>
                                            <StockBadge item={{ stock_qty: r.stock, available: r.stock, alert_qty: r.alert_qty }} compact />
                                        </div>
                                        <div className="ord-mcard-body">
                                            <div className="ord-mcard-grid">
                                                <div><div className="text-[11px]" style={{ color: 'var(--mut)' }}>{t('Supplier')}</div><b className="text-xs">{r.supplier || '—'}</b></div>
                                                <div><div className="text-[11px]" style={{ color: 'var(--mut)' }}>{t('Suggested qty')}</div><b className="sn-num" style={{ color: 'var(--sn-acc)' }}>+{toLocaleDigits(r.suggested)}</b></div>
                                            </div>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </>
                    )
                )}

                {tab === 'report' && (
                    <div className="space-y-4">
                        <form onSubmit={(e) => { e.preventDefault(); go({ from, to }); }} className="ord-toolbar">
                            <input className="sn-input sm:w-44" type="date" value={from} onChange={(e) => setFrom(e.target.value)} />
                            <input className="sn-input sm:w-44" type="date" value={to} onChange={(e) => setTo(e.target.value)} />
                            <button type="submit" className="sn-btn sn-btn-pri">{t('Show')}</button>
                        </form>

                        {reportRows.length === 0 ? (
                            <div className="sn-card p-6">
                                <EmptyState title={t('No purchases in this period.')} description={t('Try widening your report date filter.')} />
                            </div>
                        ) : (
                            <div className="sn-card p-0 overflow-hidden">
                                <div className="sn-table-wrap">
                                    <table className="sn-table">
                                        <thead>
                                            <tr>
                                                <th>{t('Supplier')}</th>
                                                <th>{t('Purchased')}</th>
                                                <th>{t('Paid')}</th>
                                                <th>{t('Credit')}</th>
                                                <th>{t('Due (bills)')}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {reportRows.map((r) => (
                                                <tr key={r.id}>
                                                    <td className="font-bold">{r.name}</td>
                                                    <td className="sn-num">{fmt(r.purchased)}</td>
                                                    <td className="sn-num" style={{ color: 'var(--ok)' }}>{fmt(r.paid)}</td>
                                                    <td className="sn-num">{fmt(r.credit)}</td>
                                                    <td className="sn-num font-bold" style={{ color: r.due > 0 ? 'var(--bad)' : 'var(--mut)' }}>{r.due > 0 ? fmt(r.due) : '—'}</td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        )}
                    </div>
                )}

                {formFor !== undefined && <SupplierFormModal supplier={formFor} onClose={() => setFormFor(undefined)} />}
                {payFor && (
                    <PayModal
                        title={`${t('Pay')} - ${payFor.name}`}
                        due={payFor.due}
                        accounts={accounts}
                        today={today}
                        action={`/suppliers/${payFor.id}/pay`}
                        onClose={() => setPayFor(null)}
                    />
                )}
            </div>
        </AppLayout>
    );
}
