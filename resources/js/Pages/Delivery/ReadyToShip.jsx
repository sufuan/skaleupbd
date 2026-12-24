import { useMemo, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import ModuleSettingsShortcut from '@/Components/ModuleSettingsShortcut';
import SendCourierModal from '@/Components/SendCourierModal';
import { Button, Card, EmptyState, PageHeader, StatCard } from '@/Components/UI/DesignSystem';
import { CopyButton, StatusPill, fmt, fmtInt } from '@/Pages/Orders/ui';
import { CourierChip } from '@/Components/Delivery/CourierBadge';
import { dedupeConnectedCouriers } from './deliveryHelpers';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { AlertTriangle, Clock, Download, MapPin, Package, RefreshCw, Search, Send, Truck } from 'lucide-react';

export default function ReadyToShip({
    orders = [],
    methods = [],
    unconnectedCouriers = [],
    search = '',
}) {
    const [q, setQ] = useState(search || '');
    const [zoneFilter, setZoneFilter] = useState('all'); // 'all' | 'Inside Dhaka' | 'Outside Dhaka' | 'failed'
    const [picked, setPicked] = useState([]);
    const [sendOrder, setSendOrder] = useState(null);
    const [bulkOpen, setBulkOpen] = useState(false);
    const [bulkMethod, setBulkMethod] = useState('');

    const connectedMethods = useMemo(() => dedupeConnectedCouriers(methods), [methods]);

    const filteredOrders = useMemo(() => {
        const needle = q.trim().toLowerCase();
        return (orders || []).filter((o) => {
            if (zoneFilter === 'failed' && o.booking_status !== 'failed') return false;
            if ((zoneFilter === 'Inside Dhaka' || zoneFilter === 'Outside Dhaka') && o.zone !== zoneFilter) return false;
            if (needle) {
                const hay = [
                    o.invoice,
                    o.customer_name,
                    o.customer_phone,
                    o.district,
                    o.address,
                    o.items_label,
                ].join(' ').toLowerCase();
                if (!hay.includes(needle)) return false;
            }
            return true;
        });
    }, [orders, q, zoneFilter]);

    const kpis = useMemo(() => {
        const list = orders || [];
        const totalCod = list.reduce((s, o) => s + Number(o.cod || 0), 0);
        const inside = list.filter((o) => o.zone === 'Inside Dhaka').length;
        const failed = list.filter((o) => o.booking_status === 'failed').length;
        return { total: list.length, totalCod, inside, failed };
    }, [orders]);

    const toggle = (id) => setPicked((p) => (p.includes(id) ? p.filter((x) => x !== id) : [...p, id]));
    const allPicked = filteredOrders.length > 0 && picked.length === filteredOrders.length;

    const doSearch = (e) => {
        e.preventDefault();
        router.get('/delivery/ready', { search: q }, { preserveState: true, preserveScroll: true });
    };

    const bulkSend = () => {
        const method = connectedMethods.find((m) => String(m.id) === String(bulkMethod));
        if (method && method.booking_mode === 'manual') return;
        router.post('/delivery/send-bulk', {
            order_ids: picked,
            method_id: bulkMethod ? Number(bulkMethod) : null,
        }, {
            onSuccess: () => {
                setBulkOpen(false);
                setPicked([]);
            },
        });
    };

    const bulkMethodObj = connectedMethods.find((m) => String(m.id) === String(bulkMethod));

    const suggestedMethodFor = (o) => connectedMethods.find((m) => String(m.id) === String(o.suggested_method_id));

    return (
        <AppLayout title={t('Ready to Ship')}>
            <Head title={t('Ready to Ship')} />
            <div className="dlv-pg">
                <PageHeader
                    title={t('Ready to Ship')}
                    subtitle={t('Approved orders being packed - print the invoice, pack the parcel, then send it to a connected courier')}
                    action={(
                        <div className="flex items-center gap-2 flex-wrap">
                            <ModuleSettingsShortcut href="/settings?group=api&tab=courier" label="Courier Settings" className="sn-btn" />
                            <Button
                                variant="primary"
                                disabled={picked.length === 0}
                                onClick={() => setBulkOpen(true)}
                            >
                                <Send size={14} aria-hidden="true" />
                                <span>{t('Send Selected')} ({toLocaleDigits(picked.length)})</span>
                            </Button>
                        </div>
                    )}
                />

                {/* KPI Strip */}
                <div className="dlv-kpi-grid">
                    <StatCard
                        label={t('Waiting Parcels')}
                        value={<span className="sn-num">{fmtInt(kpis.total)}</span>}
                        sub={t('Approved & ready for courier pickup')}
                        icon={Package}
                    />
                    <StatCard
                        label={t('Total COD to Collect')}
                        value={<span className="sn-num">{fmt(kpis.totalCod)}</span>}
                        sub={t('Total cash on delivery across queue')}
                        icon={Truck}
                    />
                    <StatCard
                        label={t('Inside Dhaka')}
                        value={<span className="sn-num">{fmtInt(kpis.inside)}</span>}
                        sub={`${fmtInt(Math.max(0, kpis.total - kpis.inside))} ${t('Outside Dhaka')}`}
                        icon={MapPin}
                    />
                    <StatCard
                        label={t('Booking Failed')}
                        value={<span className={`sn-num ${kpis.failed > 0 ? 'text-[var(--bad)]' : ''}`}>{fmtInt(kpis.failed)}</span>}
                        sub={t('Need pickup store fix or retry')}
                        icon={AlertTriangle}
                    />
                </div>

                {/* Working Search & Zone Filters */}
                <form className="ord-toolbar" onSubmit={doSearch}>
                    <div className="ord-toolbar-row">
                        <div className="ord-search-wrap">
                            <Search size={15} className="ord-search-ic" aria-hidden="true" />
                            <input
                                className="sn-input ord-search-inp"
                                placeholder={t('Search invoice, customer, phone, district...')}
                                value={q}
                                onChange={(e) => setQ(e.target.value)}
                            />
                        </div>
                        <Button type="submit" variant="primary">{t('Search')}</Button>
                        {(q || zoneFilter !== 'all') && (
                            <Button
                                type="button"
                                variant="secondary"
                                onClick={() => {
                                    setQ('');
                                    setZoneFilter('all');
                                    router.get('/delivery/ready', {}, { preserveState: true });
                                }}
                            >
                                {t('Reset')}
                            </Button>
                        )}
                    </div>
                    <div className="ord-pbx-row">
                        <span className="ord-pbx-lbl">{t('Queue filter')}:</span>
                        {[
                            ['all', t('All')],
                            ['Inside Dhaka', t('Inside Dhaka')],
                            ['Outside Dhaka', t('Outside Dhaka')],
                            ['failed', t('Booking Failed')],
                        ].map(([key, label]) => (
                            <button
                                key={key}
                                type="button"
                                className={`ord-pbx-chip ${zoneFilter === key ? 'is-on' : ''}`}
                                onClick={() => setZoneFilter(key)}
                            >
                                {label}
                            </button>
                        ))}
                    </div>
                </form>

                {/* Table (Desktop) + Mobile Cards (<= 1024px) */}
                <div className="ord-table-card">
                    {filteredOrders.length === 0 ? (
                        <Card>
                            <EmptyState
                                icon={Package}
                                title={t('No orders waiting')}
                                description={t('Approved orders appear here when ready to print invoices and book with your connected couriers.')}
                                action={(
                                    <Link href="/orders" className="sn-btn sn-btn-pri sn-btn-sm">
                                        {t('Open Order List')}
                                    </Link>
                                )}
                            />
                        </Card>
                    ) : (
                        <>
                            <div className="ord-table-wrap">
                                <table className="ord-tbl">
                                    <thead>
                                        <tr>
                                            <th className="col-chk">
                                                <input
                                                    type="checkbox"
                                                    checked={allPicked}
                                                    onChange={() => setPicked(allPicked ? [] : filteredOrders.map((o) => o.id))}
                                                    aria-label={t('Select all')}
                                                />
                                            </th>
                                            <th>{t('Invoice')}</th>
                                            <th>{t('Customer')}</th>
                                            <th>{t('Area')}</th>
                                            <th>{t('Items')}</th>
                                            <th>{t('COD')}</th>
                                            <th>{t('Suggested Courier')}</th>
                                            <th>{t('Status')}</th>
                                            <th>{t('Waiting')}</th>
                                            <th>{t('Actions')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {filteredOrders.map((o) => {
                                            const sug = suggestedMethodFor(o);
                                            const isSelected = picked.includes(o.id);
                                            return (
                                                <tr key={o.id} className={isSelected ? 'is-sel' : ''}>
                                                    <td className="col-chk">
                                                        <input
                                                            type="checkbox"
                                                            checked={isSelected}
                                                            onChange={() => toggle(o.id)}
                                                            aria-label={o.invoice}
                                                        />
                                                    </td>
                                                    <td>
                                                        <div className="ord-inv-cell">
                                                            <div className="ord-inv-row">
                                                                <Link href={`/orders/${o.id}`} className="ord-inv-link sn-mono">
                                                                    {o.invoice}
                                                                </Link>
                                                                <CopyButton value={o.invoice} label={t('Copy invoice')} compact />
                                                            </div>
                                                            <span className="ord-date-line sn-num">{toLocaleDigits(o.date)}</span>
                                                        </div>
                                                    </td>
                                                    <td>
                                                        <div className="font-semibold text-[var(--ink)]">{o.customer_name}</div>
                                                        <div className="ord-phone-row mt-0.5">
                                                            <span className="sn-mono text-[12px] text-[var(--mut)]">{toLocaleDigits(o.customer_phone)}</span>
                                                            <CopyButton value={o.customer_phone} label={t('Copy phone')} compact />
                                                        </div>
                                                    </td>
                                                    <td>
                                                        <div className="font-medium text-[var(--ink)]">{t(o.zone)}</div>
                                                        <div className="text-[11.5px] text-[var(--mut)]">{o.district || '—'}</div>
                                                    </td>
                                                    <td>
                                                        <Link href={`/orders/${o.id}`} className="text-inherit no-underline hover:underline">
                                                            <span className="font-bold sn-num">{toLocaleDigits(o.items_count)}</span>{' '}
                                                            <span className="text-[12px] text-[var(--mut)]">{o.items_label}</span>
                                                        </Link>
                                                    </td>
                                                    <td><span className="ord-amt-main sn-num">{fmt(o.cod)}</span></td>
                                                    <td>
                                                        {sug ? <CourierChip name={sug.label} compact /> : <span className="mut sm">—</span>}
                                                    </td>
                                                    <td>
                                                        {o.booking_status === 'failed' ? (
                                                            <div>
                                                                <span className="ord-chip is-bad">{t('Booking Failed')}</span>
                                                                {o.last_error && (
                                                                    <div className="text-[11.5px] text-[var(--bad)] mt-1 max-w-[220px]">
                                                                        {o.last_error}
                                                                    </div>
                                                                )}
                                                            </div>
                                                        ) : (
                                                            <StatusPill status={o.status} />
                                                        )}
                                                    </td>
                                                    <td>
                                                        <span className="inline-flex items-center gap-1 text-[12px] text-[var(--mut)] sn-num">
                                                            <Clock size={12} aria-hidden="true" />
                                                            {toLocaleDigits(o.waiting)}
                                                        </span>
                                                    </td>
                                                    <td>
                                                        <div className="flex items-center justify-end gap-1.5">
                                                            <a
                                                                href={`/orders/${o.id}/invoice`}
                                                                className="sn-btn sn-btn-sm"
                                                                title={t('Print Invoice')}
                                                            >
                                                                <Download size={13} aria-hidden="true" />
                                                            </a>
                                                            {o.booking_status === 'failed' ? (
                                                                <Button
                                                                    variant="danger"
                                                                    size="sm"
                                                                    onClick={() => router.post(`/delivery/${o.id}/retry`, {}, { preserveScroll: true })}
                                                                >
                                                                    <RefreshCw size={13} aria-hidden="true" />
                                                                    <span>{t('Retry')}</span>
                                                                </Button>
                                                            ) : (
                                                                <Button
                                                                    variant="primary"
                                                                    size="sm"
                                                                    onClick={() => setSendOrder(o)}
                                                                >
                                                                    <Send size={13} aria-hidden="true" />
                                                                    <span>{t('Send to Courier')}</span>
                                                                </Button>
                                                            )}
                                                        </div>
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>

                            {/* Mobile & Tablet Cards (<= 1024px) */}
                            <div className="ord-mobile-list">
                                {filteredOrders.map((o, idx) => {
                                    const sug = suggestedMethodFor(o);
                                    const isSelected = picked.includes(o.id);
                                    const stripeClass = o.booking_status === 'failed' ? 'is-st-cancelled' : 'is-st-processing';
                                    return (
                                        <article key={o.id} className={`ord-mcard ${stripeClass} ${isSelected ? 'is-sel' : ''}`}>
                                            <div className="ord-mcard-head">
                                                <div className="ord-mcard-id">
                                                    <input
                                                        type="checkbox"
                                                        className="ord-chk ord-mcard-chk"
                                                        checked={isSelected}
                                                        onChange={() => toggle(o.id)}
                                                        aria-label={o.invoice}
                                                    />
                                                    <div className="min-w-0">
                                                        <div className="flex items-center gap-1.5 flex-wrap">
                                                            <span className="ord-mcard-seq sn-num">#{toLocaleDigits(idx + 1)}</span>
                                                            <Link href={`/orders/${o.id}`} className="ord-inv-link sn-mono">
                                                                {o.invoice}
                                                            </Link>
                                                            <CopyButton value={o.invoice} compact />
                                                        </div>
                                                        <div className="text-[11px] text-[var(--mut)] mt-0.5 sn-num">
                                                            {toLocaleDigits(o.date)} · {toLocaleDigits(o.waiting)}
                                                        </div>
                                                    </div>
                                                </div>
                                                <div className="ord-mcard-amt">
                                                    <span className="ord-amt-main sn-num">{fmt(o.cod)}</span>
                                                    <span className="ord-mcard-cod">{t('COD')}</span>
                                                </div>
                                            </div>

                                            <div className="ord-mcard-body">
                                                <div className="ord-mcard-cust-row">
                                                    <div className="min-w-0 flex-1">
                                                        <div className="font-bold text-[13.5px] text-[var(--ink)]">{o.customer_name}</div>
                                                        <div className="ord-phone-row mt-0.5">
                                                            <span className="sn-mono text-[12px] text-[var(--mut)]">{toLocaleDigits(o.customer_phone)}</span>
                                                            <CopyButton value={o.customer_phone} compact />
                                                        </div>
                                                        <div className="text-[11.5px] text-[var(--mut)] mt-0.5">
                                                            {t(o.zone)} · {o.district || '—'}
                                                        </div>
                                                    </div>
                                                    {sug && <CourierChip name={sug.label} compact />}
                                                </div>

                                                <div className="ord-mcard-status-row">
                                                    {o.booking_status === 'failed'
                                                        ? <span className="ord-chip is-bad">{t('Booking Failed')}</span>
                                                        : <StatusPill status={o.status} />}
                                                    <span className="text-[12px] font-semibold text-[var(--ink)]">
                                                        {o.items_label}
                                                    </span>
                                                </div>

                                                {o.booking_status === 'failed' && o.last_error && (
                                                    <div className="dlv-alert is-bad text-[12px]">
                                                        {o.last_error}
                                                    </div>
                                                )}
                                            </div>

                                            <div className="ord-mcard-foot">
                                                <a href={`/orders/${o.id}/invoice`} className="sn-btn sn-btn-sm">
                                                    <Download size={13} aria-hidden="true" />
                                                    <span>{t('Invoice')}</span>
                                                </a>
                                                {o.booking_status === 'failed' ? (
                                                    <Button
                                                        variant="danger"
                                                        size="sm"
                                                        onClick={() => router.post(`/delivery/${o.id}/retry`, {}, { preserveScroll: true })}
                                                    >
                                                        <RefreshCw size={13} aria-hidden="true" />
                                                        <span>{t('Retry')}</span>
                                                    </Button>
                                                ) : (
                                                    <Button
                                                        variant="primary"
                                                        size="sm"
                                                        onClick={() => setSendOrder(o)}
                                                    >
                                                        <Send size={13} aria-hidden="true" />
                                                        <span>{t('Send to Courier')}</span>
                                                    </Button>
                                                )}
                                            </div>
                                        </article>
                                    );
                                })}
                            </div>
                        </>
                    )}
                </div>

                {sendOrder && (
                    <SendCourierModal
                        order={sendOrder}
                        unconnected={unconnectedCouriers}
                        methods={connectedMethods.map((m) => ({
                            ...m,
                            charge: sendOrder.zone === 'Inside Dhaka' ? m.charge_inside : m.charge_outside,
                        }))}
                        suggestedId={sendOrder.suggested_method_id}
                        suggestedReason={sendOrder.suggested_reason}
                        onClose={() => setSendOrder(null)}
                    />
                )}

                {bulkOpen && (
                    <div className="overlay" onClick={() => setBulkOpen(false)}>
                        <div className="modal" onClick={(e) => e.stopPropagation()}>
                            <h3 style={{ marginTop: 0 }}>{t('Send Selected')} ({toLocaleDigits(picked.length)})</h3>
                            <p className="sm mut">
                                {t("Leave the courier empty to use each order's own Suggested courier, or pick one courier for the whole batch.")}
                            </p>
                            <div className="frow mt16">
                                <label className="fl">{t('Courier')}</label>
                                <select className="sn-select" value={bulkMethod} onChange={(e) => setBulkMethod(e.target.value)}>
                                    <option value="">{t("Each order's Suggested courier")}</option>
                                    {connectedMethods.map((m) => (
                                        <option key={m.id} value={m.id}>
                                            {m.label} — {m.booking_mode === 'manual' ? t('Manual') : t('Automatic')}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            {bulkMethodObj?.booking_mode === 'manual' && (
                                <p className="sm text-[var(--bad)] mt-2.5">
                                    {t('A manual courier needs a CN number for every parcel — send those one by one from the row.')}
                                </p>
                            )}
                            <div className="frow" style={{ gap: 8, marginTop: 18, justifyContent: 'flex-end' }}>
                                <Button variant="secondary" onClick={() => setBulkOpen(false)}>{t('Cancel')}</Button>
                                <Button variant="primary" disabled={bulkMethodObj?.booking_mode === 'manual'} onClick={bulkSend}>
                                    {t('Send')}
                                </Button>
                            </div>
                        </div>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
