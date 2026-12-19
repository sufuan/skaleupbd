import { useMemo, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import {
    BarChart3,
    Download,
    Filter,
    ListOrdered,
    RotateCcw,
    Search,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { EmptyState, PageHeader } from '@/Components/UI/DesignSystem';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { STATUS_COLORS, StatusPill, fmt, fmtInt } from './ui';

const EMPTY_FILTERS = {
    from: '',
    to: '',
    search: '',
    status: '',
    source: '',
    courier: '',
    district: '',
    taken_by: '',
    product: '',
    payment_status: '',
    processing_status: '',
    tag: '',
};

export default function Dashboard({
    filters = {},
    hasFilter = false,
    result = null,
    sources = [],
    statuses = [],
    couriers = [],
    processingStatuses = [],
}) {
    const [f, setF] = useState({ ...EMPTY_FILTERS, ...filters });
    const setField = (k, v) => setF((prev) => ({ ...prev, [k]: v }));

    const cleanParams = useMemo(() => {
        const out = {};
        for (const [k, v] of Object.entries(f)) {
            if (v !== '' && v !== null && v !== undefined) out[k] = v;
        }
        return out;
    }, [f]);

    const submit = (e) => {
        e.preventDefault();
        router.get('/orders/dashboard', cleanParams, { preserveState: true });
    };

    const reset = () => {
        setF(EMPTY_FILTERS);
        router.get('/orders/dashboard', {}, { preserveState: true });
    };

    const exportHref = useMemo(() => {
        const qs = new URLSearchParams(cleanParams).toString();
        return qs ? `/orders/dashboard/export?${qs}` : '/orders/dashboard/export';
    }, [cleanParams]);

    const listHref = useMemo(() => {
        const qs = new URLSearchParams(cleanParams).toString();
        return qs ? `/orders?${qs}` : '/orders';
    }, [cleanParams]);

    const breakdownEntries = useMemo(() => {
        const raw = result?.breakdown;
        if (!raw || typeof raw !== 'object') return [];
        return Object.entries(raw).map(([status, count]) => ({
            status,
            count: Number(count || 0),
        }));
    }, [result]);

    const maxCount = Math.max(1, ...breakdownEntries.map((b) => b.count));
    const totalOrders = Number(result?.total ?? breakdownEntries.reduce((s, b) => s + b.count, 0));
    const deliveredCount = Number(result?.breakdown?.Delivered ?? 0);
    const deliveryRate = totalOrders > 0 ? Math.round((deliveredCount / totalOrders) * 100) : 0;
    const avgValue = totalOrders > 0 ? Math.round(Number(result?.revenue || 0) / totalOrders) : 0;

    return (
        <AppLayout title={t('Orders Dashboard')}>
            <Head title={t('Orders Dashboard')} />
            <div className="ord-pg">
                <PageHeader
                    title={t('Orders Dashboard')}
                    subtitle={t('Cross-filter orders across 12 dimensions, inspect status breakdown, and export matched data')}
                    action={
                        <>
                            <Link href={listHref} className="sn-btn">
                                <ListOrdered size={14} aria-hidden="true" />
                                <span>{t('Open in Order List')}</span>
                            </Link>
                            <a href={exportHref} className="sn-btn sn-btn-pri">
                                <Download size={14} aria-hidden="true" />
                                <span>{t('Export CSV')}</span>
                            </a>
                        </>
                    }
                />

                {/* 12-Field Filter Form */}
                <form className="ord-card" onSubmit={submit}>
                    <div className="ord-card-head">
                        <div>
                            <h2 className="ord-card-title">{t('Order Analytics Filters')}</h2>
                            <p className="ord-card-sub">{t('Combine any filters to slice volume, delivered revenue, and status distribution')}</p>
                        </div>
                        <Filter size={16} style={{ color: 'var(--acc)' }} aria-hidden="true" />
                    </div>

                    <div className="ord-form-grid is-3">
                        <div className="ord-field">
                            <label htmlFor="dash-from">{t('Date From')}</label>
                            <input id="dash-from" type="date" className="sn-input" value={f.from} onChange={(e) => setField('from', e.target.value)} />
                        </div>
                        <div className="ord-field">
                            <label htmlFor="dash-to">{t('Date To')}</label>
                            <input id="dash-to" type="date" className="sn-input" value={f.to} onChange={(e) => setField('to', e.target.value)} />
                        </div>
                        <div className="ord-field">
                            <label htmlFor="dash-q">{t('Search')}</label>
                            <input id="dash-q" className="sn-input" value={f.search} onChange={(e) => setField('search', e.target.value)} placeholder={t('Invoice, phone, customer...')} />
                        </div>
                        <div className="ord-field">
                            <label htmlFor="dash-status">{t('Status')}</label>
                            <select id="dash-status" className="sn-select" value={f.status} onChange={(e) => setField('status', e.target.value)}>
                                <option value="">{t('All statuses')}</option>
                                {(statuses || []).map((s) => (
                                    <option key={s} value={s}>{t(s)}</option>
                                ))}
                            </select>
                        </div>
                        <div className="ord-field">
                            <label htmlFor="dash-src">{t('Order Source')}</label>
                            <select id="dash-src" className="sn-select" value={f.source} onChange={(e) => setField('source', e.target.value)}>
                                <option value="">{t('All sources')}</option>
                                {(sources || []).map((s) => (
                                    <option key={s.code || s.label} value={s.label || s.code}>{s.label || s.code}</option>
                                ))}
                            </select>
                        </div>
                        <div className="ord-field">
                            <label htmlFor="dash-courier">{t('Courier')}</label>
                            <select id="dash-courier" className="sn-select" value={f.courier} onChange={(e) => setField('courier', e.target.value)}>
                                <option value="">{t('All couriers')}</option>
                                {(couriers || []).map((c) => (
                                    <option key={c} value={c}>{c}</option>
                                ))}
                            </select>
                        </div>
                        <div className="ord-field">
                            <label htmlFor="dash-pstatus">{t('Processing Status')}</label>
                            <select id="dash-pstatus" className="sn-select" value={f.processing_status} onChange={(e) => setField('processing_status', e.target.value)}>
                                <option value="">{t('Any processing status')}</option>
                                {(processingStatuses || []).map((ps) => (
                                    <option key={ps} value={ps}>{t(ps)}</option>
                                ))}
                            </select>
                        </div>
                        <div className="ord-field">
                            <label htmlFor="dash-dist">{t('District')}</label>
                            <input id="dash-dist" className="sn-input" value={f.district} onChange={(e) => setField('district', e.target.value)} placeholder="Dhaka, Chattogram..." />
                        </div>
                        <div className="ord-field">
                            <label htmlFor="dash-staff">{t('Taken By (Staff)')}</label>
                            <input id="dash-staff" className="sn-input" value={f.taken_by} onChange={(e) => setField('taken_by', e.target.value)} placeholder={t('Staff name...')} />
                        </div>
                        <div className="ord-field">
                            <label htmlFor="dash-prod">{t('Product / SKU')}</label>
                            <input id="dash-prod" className="sn-input" value={f.product} onChange={(e) => setField('product', e.target.value)} placeholder="SKU-2400..." />
                        </div>
                        <div className="ord-field">
                            <label htmlFor="dash-pay">{t('Payment Status')}</label>
                            <select id="dash-pay" className="sn-select" value={f.payment_status} onChange={(e) => setField('payment_status', e.target.value)}>
                                <option value="">{t('Any payment status')}</option>
                                <option value="cod">{t('Cash on Delivery')}</option>
                                <option value="advance">{t('Advance Paid')}</option>
                                <option value="paid">{t('Fully Paid')}</option>
                            </select>
                        </div>
                        <div className="ord-field">
                            <label htmlFor="dash-tag">{t('Tag')}</label>
                            <input id="dash-tag" className="sn-input" value={f.tag} onChange={(e) => setField('tag', e.target.value)} placeholder="VIP, repeat..." />
                        </div>
                    </div>

                    <div style={{ display: 'flex', justifyContent: 'flex-end', gap: 8, marginTop: 14 }}>
                        <button type="button" className="sn-btn" onClick={reset}>
                            <RotateCcw size={13} aria-hidden="true" />
                            <span>{t('Reset')}</span>
                        </button>
                        <button type="submit" className="sn-btn sn-btn-pri">
                            <Search size={14} aria-hidden="true" />
                            <span>{t('Run Report')}</span>
                        </button>
                    </div>
                </form>

                {/* Results */}
                {!hasFilter || !result ? (
                    <div className="ord-card">
                        <EmptyState
                            icon={BarChart3}
                            title={t('Choose filters and run report')}
                            description={t('Select a date range, status, source, or courier above to inspect matched order volume and status breakdown.')}
                        />
                    </div>
                ) : (
                    <>
                        <div className="ord-kpi-grid">
                            <div className="ord-kpi">
                                <div className="ord-kpi-lbl">{t('Matched Orders')}</div>
                                <div className="ord-kpi-val sn-num">{fmtInt(totalOrders)}</div>
                                <div className="ord-kpi-sub">{t('Orders matching active filters')}</div>
                            </div>
                            <div className="ord-kpi">
                                <div className="ord-kpi-lbl">{t('Delivered Revenue')}</div>
                                <div className="ord-kpi-val sn-num" style={{ color: 'var(--ok)' }}>
                                    {fmt(result.revenue ?? 0)}
                                </div>
                                <div className="ord-kpi-sub">{t('Counted from Delivered orders only')}</div>
                            </div>
                            <div className="ord-kpi">
                                <div className="ord-kpi-lbl">{t('Average Order Value')}</div>
                                <div className="ord-kpi-val sn-num">{fmt(avgValue)}</div>
                                <div className="ord-kpi-sub">{t('Revenue per matched order')}</div>
                            </div>
                            <div className="ord-kpi">
                                <div className="ord-kpi-lbl">{t('Delivery Share')}</div>
                                <div className="ord-kpi-val sn-num" style={{ color: 'var(--acc-ink)' }}>
                                    {toLocaleDigits(`${deliveryRate}%`)}
                                </div>
                                <div className="ord-kpi-sub sn-num">
                                    {fmtInt(deliveredCount)} / {fmtInt(totalOrders)} {t('delivered')}
                                </div>
                            </div>
                        </div>

                        <section className="ord-card">
                            <div className="ord-card-head">
                                <div>
                                    <h2 className="ord-card-title">{t('Breakdown by Status')}</h2>
                                    <p className="ord-card-sub">{t('Order distribution across workflow stages')}</p>
                                </div>
                                <Link href={listHref} className="sn-btn sn-btn-sm">
                                    {t('View Matched Orders')}
                                </Link>
                            </div>
                            <div className="ord-bar-list">
                                {breakdownEntries.map((row) => {
                                    const pct = Math.round((row.count / maxCount) * 100);
                                    const share = totalOrders > 0 ? Math.round((row.count / totalOrders) * 100) : 0;
                                    const col = STATUS_COLORS[row.status]?.dot || 'var(--acc)';
                                    return (
                                        <div key={row.status} className="ord-bar-row">
                                            <StatusPill status={row.status} />
                                            <div className="ord-bar-track">
                                                <div className="ord-bar-fill" style={{ width: `${pct}%`, background: col }} />
                                            </div>
                                            <div className="ord-bar-meta sn-num">
                                                <strong>{fmtInt(row.count)}</strong> ({toLocaleDigits(`${share}%`)})
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        </section>
                    </>
                )}
            </div>
        </AppLayout>
    );
}
