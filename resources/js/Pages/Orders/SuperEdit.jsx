import { useMemo, useState } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { AlertTriangle, Clock, Search, ShieldAlert, Wrench } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { EmptyState, PageHeader } from '@/Components/UI/DesignSystem';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { CopyButton, StatusPill, fmt } from './ui';

export default function SuperEdit({
    order = null,
    searched = '',
    statuses = [],
    recent = [],
}) {
    const [invoiceQ, setInvoiceQ] = useState(typeof searched === 'string' ? searched : (order?.invoice || ''));
    const form = useForm({
        status: order?.status || 'Pending',
    });

    const uniqueStatuses = useMemo(() => {
        const list = Array.isArray(statuses) && statuses.length
            ? statuses
            : ['Pending', 'Processing', 'Shipped', 'Delivered', 'Returned', 'Cancelled', 'Incomplete', 'Pending Return', 'Pending Cancel', 'Lost'];
        return Array.from(new Set(list));
    }, [statuses]);

    const searchInvoice = (e) => {
        e.preventDefault();
        const trimmed = invoiceQ.trim();
        if (!trimmed) {
            router.get('/orders/super-edit');
            return;
        }
        router.get('/orders/super-edit', { invoice: trimmed });
    };

    const submitOverride = (e) => {
        e.preventDefault();
        if (!order?.id) return;
        form.post(`/orders/super-edit/${order.id}`, { preserveScroll: true });
    };

    const safeRecent = Array.isArray(recent) ? recent : [];

    return (
        <AppLayout title={t('Super Edit')}>
            <Head title={t('Super Edit')} />
            <div className="ord-pg">
                <PageHeader
                    title={t('Super Edit')}
                    subtitle={t('Owner-only status override tool for locked or courier-synced orders')}
                    action={
                        <Link href="/orders" className="sn-btn">
                            {t('Order List')}
                        </Link>
                    }
                />

                {/* Admin Override Warning Banner */}
                <div
                    style={{
                        display: 'flex',
                        alignItems: 'flex-start',
                        gap: 11,
                        padding: '12px 15px',
                        borderRadius: 12,
                        background: 'var(--warn-bg)',
                        border: '1px solid var(--warn-line)',
                        color: 'var(--ink)',
                        fontSize: 13,
                        lineHeight: 1.5,
                    }}
                    role="alert"
                >
                    <AlertTriangle size={18} style={{ color: 'var(--warn)', flexShrink: 0, marginTop: 1 }} aria-hidden="true" />
                    <div>
                        <strong style={{ color: 'var(--warn)' }}>{t('Owner Override Notice')}:</strong>{' '}
                        {t('Super Edit bypasses normal status transition locks. Every override is recorded permanently in the audit log below.')}
                    </div>
                </div>

                {/* Invoice Search */}
                <section className="ord-section-card">
                    <form onSubmit={searchInvoice} style={{ display: 'flex', gap: 10, flexWrap: 'wrap', alignItems: 'center' }}>
                        <div className="ord-search-box" style={{ flex: '1 1 280px', maxWidth: 420 }}>
                            <Search size={15} aria-hidden="true" />
                            <input
                                type="search"
                                value={invoiceQ}
                                onChange={(e) => setInvoiceQ(e.target.value)}
                                placeholder={t('Enter exact invoice number (e.g. INV-26000)...')}
                                aria-label={t('Invoice number')}
                            />
                        </div>
                        <button type="submit" className="sn-btn sn-btn-pri">
                            <Search size={14} aria-hidden="true" />
                            <span>{t('Find Order')}</span>
                        </button>
                        {(searched || order) && (
                            <button
                                type="button"
                                className="sn-btn"
                                onClick={() => {
                                    setInvoiceQ('');
                                    router.get('/orders/super-edit');
                                }}
                            >
                                {t('Clear')}
                            </button>
                        )}
                    </form>
                </section>

                <div className="ord-work-grid">
                    {/* Order Snapshot & Status Override */}
                    <div className="ord-work-main">
                        {order ? (
                            <section className="ord-section-card">
                                <div className="ord-sec-head">
                                    <h2 className="ord-sec-title">
                                        <Wrench size={16} strokeWidth={2} aria-hidden="true" />
                                        <span>{t('ORDER SNAPSHOT')}</span>
                                    </h2>
                                    <StatusPill status={order.status} />
                                </div>

                                <div
                                    style={{
                                        display: 'grid',
                                        gridTemplateColumns: 'repeat(auto-fit, minmax(180px, 1fr))',
                                        gap: 12,
                                        padding: 14,
                                        borderRadius: 10,
                                        background: 'var(--track-bg)',
                                        border: '1px solid var(--line)',
                                        marginBottom: 16,
                                    }}
                                >
                                    <div>
                                        <div style={{ fontSize: 11, fontWeight: 700, color: 'var(--mut)', textTransform: 'uppercase' }}>
                                            {t('Invoice')}
                                        </div>
                                        <div className="ord-inv-row" style={{ marginTop: 3 }}>
                                            <Link href={`/orders/${order.id}`} className="ord-inv-link sn-mono">
                                                {order.invoice}
                                            </Link>
                                            <CopyButton value={order.invoice} label={t('Copy invoice')} compact />
                                        </div>
                                    </div>
                                    <div>
                                        <div style={{ fontSize: 11, fontWeight: 700, color: 'var(--mut)', textTransform: 'uppercase' }}>
                                            {t('Customer')}
                                        </div>
                                        <div style={{ fontWeight: 700, fontSize: 13.5, marginTop: 3 }}>{order.name}</div>
                                        <div className="sn-mono" style={{ fontSize: 12, color: 'var(--mut)' }}>{order.phone}</div>
                                    </div>
                                    <div>
                                        <div style={{ fontSize: 11, fontWeight: 700, color: 'var(--mut)', textTransform: 'uppercase' }}>
                                            {t('Items')}
                                        </div>
                                        <div style={{ fontSize: 13, fontWeight: 600, marginTop: 3 }}>{order.items_text || '—'}</div>
                                    </div>
                                    <div>
                                        <div style={{ fontSize: 11, fontWeight: 700, color: 'var(--mut)', textTransform: 'uppercase' }}>
                                            {t('Total')}
                                        </div>
                                        <div className="sn-num" style={{ fontSize: 17, fontWeight: 800, color: 'var(--sn-acc)', marginTop: 3 }}>
                                            {fmt(order.total)}
                                        </div>
                                    </div>
                                </div>

                                <form onSubmit={submitOverride} style={{ display: 'flex', alignItems: 'flex-end', gap: 10, flexWrap: 'wrap' }}>
                                    <div className="ord-field" style={{ flex: '1 1 220px', maxWidth: 320 }}>
                                        <label htmlFor="se-status">{t('Force New Status')}</label>
                                        <select
                                            id="se-status"
                                            className="sn-select"
                                            value={form.data.status}
                                            onChange={(e) => form.setData('status', e.target.value)}
                                        >
                                            {uniqueStatuses.map((s) => (
                                                <option key={s} value={s}>{t(s)}</option>
                                            ))}
                                        </select>
                                    </div>
                                    <button type="submit" className="sn-btn sn-btn-pri" disabled={form.processing}>
                                        <ShieldAlert size={14} aria-hidden="true" />
                                        <span>{form.processing ? t('Applying…') : t('Override Status')}</span>
                                    </button>
                                </form>
                            </section>
                        ) : (
                            <section className="ord-section-card">
                                <EmptyState
                                    icon={Wrench}
                                    title={searched ? t('No order matched that invoice') : t('Search an invoice to begin')}
                                    description={t('Enter an invoice number above to load its snapshot and override its status safely.')}
                                />
                            </section>
                        )}
                    </div>

                    {/* Recent Override Activity */}
                    <aside className="ord-work-side">
                        <section className="ord-section-card">
                            <div className="ord-sec-head">
                                <h2 className="ord-sec-title">
                                    <Clock size={15} aria-hidden="true" />
                                    <span>{t('Recent Override Activity')}</span>
                                </h2>
                            </div>
                            {safeRecent.length === 0 ? (
                                <p style={{ margin: 0, fontSize: 13, color: 'var(--mut)' }}>{t('No overrides recorded yet.')}</p>
                            ) : (
                                <div className="ord-timeline">
                                    {safeRecent.slice(0, 8).map((r, idx) => (
                                        <div key={idx} className="ord-tl-item">
                                            <span className="ord-tl-dot" aria-hidden="true" />
                                            <div style={{ minWidth: 0, flex: 1 }}>
                                                <div style={{ fontSize: 12.5, fontWeight: 600, color: 'var(--ink)' }}>{r.text}</div>
                                                <div style={{ fontSize: 11.5, color: 'var(--mut)', marginTop: 2 }}>
                                                    {r.by} · {toLocaleDigits(t(r.time))}
                                                </div>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </section>
                    </aside>
                </div>
            </div>
        </AppLayout>
    );
}
