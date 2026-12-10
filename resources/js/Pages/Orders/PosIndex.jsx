import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { StatusPill, fmt } from './ui';

// POS Orders (seller feedback via Tamim, 2026-12-10): counter sales
// live here, apart from the online Orders list, with their own
// accounts on the summary cards - POS money never mixes into the
// online order list or its counts.
export default function PosIndex({ rows, summary, filters, pagination }) {
    const [search, setSearch] = useState(filters.search || '');
    const [from, setFrom] = useState(filters.from || '');
    const [to, setTo] = useState(filters.to || '');

    const go = (extra = {}) => router.get('/orders/pos', {
        search: search || undefined,
        from: from || undefined,
        to: to || undefined,
        per_page: filters.per_page,
        ...extra,
    }, { preserveState: true, preserveScroll: true });

    const card = (label, sales, orders) => (
        <div className="stat-box" style={{ minWidth: 190, flex: 1 }}>
            <div className="sm mut">{label}</div>
            <div style={{ fontSize: 26, fontWeight: 800, color: '#5b2a86' }}>{fmt(sales)}</div>
            <div className="sm mut">{orders} {t('orders')}</div>
        </div>
    );

    return (
        <AppLayout>
            <Head title={t('POS Orders')} />
            <div style={{ padding: '18px 22px', maxWidth: 1200, margin: '0 auto' }}>
                <div style={{ display: 'flex', alignItems: 'center', gap: 12, flexWrap: 'wrap' }}>
                    <h1 style={{ fontSize: 22, fontWeight: 800, margin: 0 }}>{t('POS Orders')}</h1>
                    <span className="sm mut">{t('Counter sales only - these are not mixed into the online Orders list.')}</span>
                    <Link href="/pos" className="btn-primary" style={{ marginLeft: 'auto' }}>{t('Open POS')}</Link>
                </div>

                <div style={{ display: 'flex', gap: 12, flexWrap: 'wrap', margin: '16px 0' }}>
                    {card(t("Today's POS Sales"), summary.today_sales, summary.today_orders)}
                    {card(t("This Month's POS Sales"), summary.month_sales, summary.month_orders)}
                    {card(t('Total POS Sales (selected range)'), summary.range_sales, summary.range_orders)}
                </div>

                <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center', marginBottom: 12 }}>
                    <input type="date" value={from} onChange={(e) => setFrom(e.target.value)} aria-label={t('From')} />
                    <span className="mut">–</span>
                    <input type="date" value={to} onChange={(e) => setTo(e.target.value)} aria-label={t('To')} />
                    <input
                        type="search"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        onKeyDown={(e) => { if (e.key === 'Enter') go({ page: 1 }); }}
                        placeholder={t('Search invoice, customer or phone')}
                        style={{ minWidth: 300 }}
                    />
                    <button type="button" className="btn-primary" onClick={() => go({ page: 1 })}>{t('Apply')}</button>
                    {(filters.search || filters.from || filters.to) && (
                        <button type="button" className="btn-ghost" onClick={() => { setSearch(''); setFrom(''); setTo(''); router.get('/orders/pos'); }}>{t('Clear')}</button>
                    )}
                </div>

                <div className="card" style={{ overflowX: 'auto' }}>
                    <table className="tbl" style={{ width: '100%', minWidth: 760 }}>
                        <thead>
                            <tr>
                                <th>{t('Invoice')}</th>
                                <th>{t('Date & Time')}</th>
                                <th>{t('Customer')}</th>
                                <th>{t('Items')}</th>
                                <th>{t('Amount')}</th>
                                <th>{t('Status')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((r) => (
                                <tr key={r.id} onClick={() => router.visit(`/orders/${r.id}`)} style={{ cursor: 'pointer' }}>
                                    <td><b>{r.invoice}</b></td>
                                    <td>{r.when}</td>
                                    <td>{r.customer}{r.phone ? <div className="sm mut">{r.phone}</div> : null}</td>
                                    <td>{r.items}</td>
                                    <td><b>{fmt(r.total)}</b></td>
                                    <td><StatusPill status={r.status} /></td>
                                </tr>
                            ))}
                            {rows.length === 0 && (
                                <tr><td colSpan={6} style={{ textAlign: 'center', padding: 28 }} className="mut">{t('No POS sales found. Counter sales from the POS screen will appear here.')}</td></tr>
                            )}
                        </tbody>
                    </table>
                </div>

                {pagination.last > 1 && (
                    <div style={{ display: 'flex', gap: 8, alignItems: 'center', marginTop: 12 }}>
                        <button type="button" className="btn-ghost" disabled={pagination.current <= 1} onClick={() => go({ page: pagination.current - 1 })}>{t('Previous')}</button>
                        <span className="sm mut">{t('Page')} {pagination.current} {t('of')} {pagination.last} · {pagination.total} {t('orders')}</span>
                        <button type="button" className="btn-ghost" disabled={pagination.current >= pagination.last} onClick={() => go({ page: pagination.current + 1 })}>{t('Next')}</button>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
