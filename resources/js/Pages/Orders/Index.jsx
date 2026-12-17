import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { STATUS_PILL, SuccessCell, fmt } from './ui';
import CallPanel from '@/Components/CallPanel';
import SendCourierModal from '@/Components/SendCourierModal';

const TABS = ['All', 'Pending', 'Processing', 'Shipped', 'Delivered', 'Returned', 'Cancelled', 'Incomplete', 'Pending Return', 'Pending Cancel', 'Lost', 'Archived'];

// The Call Center chips from the prototype's Web Order List: they
// filter the list by this order's own PBX call history.
const CALL_CHIPS = [
    { k: 'not_called', label: 'Not Called' },
    { k: 'tried1', label: 'Tried 1x' },
    { k: 'tried2', label: 'Tried 2x' },
    { k: 'tried3', label: 'Tried 3+' },
    { k: 'talked', label: 'Talked' },
];

const I = {
    search: <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round"><circle cx="11" cy="11" r="7" /><path d="M21 21l-4.3-4.3" /></svg>,
    call: <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.127.96.361 1.903.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0 1 22 16.92z" /></svg>,
    wa: <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z" /></svg>,
    copy: <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><rect x="9" y="9" width="13" height="13" rx="2" /><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1" /></svg>,
    dl: <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4" /><polyline points="7 10 12 15 17 10" /><line x1="12" y1="15" x2="12" y2="3" /></svg>,
    open: <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6" /><path d="M15 3h6v6" /><path d="M10 14L21 3" /></svg>,
    trash: <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M3 6h18" /><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2" /><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6" /></svg>,
    phoneBtn: <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.127.96.361 1.903.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0 1 22 16.92z" /></svg>,
};

const OUTCOME_SHORT = { wrong_number: 'Wrong number', failed: 'Call failed' };

/** orders.auto_call_status -> [label, pill colour]. 'off' renders as
 * plain "Off" text, not a hyphen (owner 2026-12-02: a hyphen reads as
 * "no call option"). */
const AUTO_CALL_STATES = {
    queued: ['Queued', 'amber'],
    calling: ['Calling', 'amber'],
    verified: ['Confirmed', 'green'],
    tagged: ['Tagged', 'blue'],
    no_answer: ['No Answer', 'amber'],
    failed: ['Failed', 'red'],
};

/**
 * The PBX Calls cell - the states from the prototype, driven by the
 * shop's real PBX configuration and this order's real call logs:
 * not configured -> a "PBX Call" text + a popover that
 * says PBX Call is not configured yet and links to the setup page;
 * configured -> Not called yet / N missed + Call back / Talked.
 */
/** The current state of the order, as an action (owner order
 * 2026-12-10): the status is a dropdown, so the order moves Pending
 * -> Confirm (Processing) -> Shipped -> Delivered right from the
 * list. Only pipeline-legal moves are offered, through the same
 * guarded endpoint as the bulk bar. Processing IS the confirmed
 * state sitting in the Ready to Ship queue, so both words ride under
 * the dropdown; a failed courier booking or a working sub-status
 * (On Hold, No Response...) takes that line instead. */
const STATUS_MOVES = {
    Pending: ['Processing', 'Cancelled'],
    Incomplete: ['Processing', 'Cancelled'],
    Processing: ['Shipped', 'Delivered', 'Cancelled'],
    Shipped: ['Delivered', 'Returned', 'Cancelled'],
    Delivered: ['Returned'],
};

function OrderStatusCell({ o, onSend }) {
    const moves = STATUS_MOVES[o.status] || [];
    let sub = null;
    let subStyle = { display: 'block', fontSize: 11.5, marginTop: 3, color: '#64748B' };
    if (o.status === 'Processing') {
        if (o.booking_status === 'failed') {
            sub = t('Booking Failed');
            subStyle = { ...subStyle, color: '#DC2626', fontWeight: 700 };
        } else if (o.processing_status && o.processing_status !== 'Processing') {
            sub = t(o.processing_status);
        } else {
            sub = `${t('Confirmed')} · ${t('Ready to Ship')}`;
        }
    } else if (['Shipped', 'Delivered', 'Returned'].includes(o.status) && o.courier_name) {
        sub = o.courier_name;
    }
    const change = (e) => {
        const status = e.target.value;
        if (status === o.status) return;
        if (status === 'Cancelled' && !window.confirm(t('Cancel this order?'))) {
            e.target.value = o.status;
            return;
        }
        router.post('/orders/bulk-status', { ids: [o.id], status }, { preserveScroll: true });
    };
    return (
        <span>
            <select
                className={`status-select ${STATUS_PILL[o.status] || ''}`}
                value={o.status}
                onChange={change}
                disabled={moves.length === 0}
                aria-label={t('Change order status')}
                title={moves.length ? t('Change order status') : undefined}
            >
                <option value={o.status}>{t(o.status)}</option>
                {moves.map((m) => (
                    <option key={m} value={m}>{m === 'Processing' ? t('Confirm (Processing)') : t(m)}</option>
                ))}
            </select>
            {sub && <span style={subStyle}>{sub}</span>}
            {o.woo_status_label && (
                <span className="woo-origin-badge" title={`${t('WooCommerce')} · ${o.woo_status_label}`}>
                    {t('WooCommerce')} · {o.woo_status_label}
                </span>
            )}
            {o.status === 'Processing' && (o.booking_status === 'failed'
                ? <button className="btn" style={{ background: '#DC2626', color: '#fff', borderColor: '#DC2626', padding: '5px 8px', fontSize: 12, marginTop: 6, whiteSpace: 'nowrap' }}
                    onClick={() => router.post(`/delivery/${o.id}/retry`, {}, { preserveScroll: true })}>{t('Retry')}</button>
                : <button className="btn" style={{ padding: '5px 8px', fontSize: 12, marginTop: 6, whiteSpace: 'nowrap' }}
                    onClick={() => onSend(o)}>{t('Send to Courier')}</button>)}
        </span>
    );
}

function PbxCell({ o, configured, onCall }) {
    const [pop, setPop] = useState(false);
    const cs = o.call_state || { calls: 0, missed: 0, last_outcome: null, pending_callback: false };

    if (!configured) {
        return (
            <span style={{ position: 'relative', display: 'inline-block' }}>
                <button type="button" className="pbx-setup-link" onClick={() => setPop(!pop)}>
                    {t('PBX Call')}
                </button>
                {pop && (
                    <span className="pbx-pop">
                        <b>{t('PBX Call')}</b>
                        <span>{t('PBX Call is not configured yet.')}</span>
                        <Link href="/call-center/setup" className="pbx-pop-link">{t('Configure from Settings')} →</Link>
                    </span>
                )}
            </span>
        );
    }
    if (cs.calls === 0) {
        return (
            <span className="pbx-cell">
                <span className="pbx-none">{t('Not called yet')}</span>
                <button type="button" className="pbx-call light" onClick={() => onCall(o)}>{I.phoneBtn} {t('Call')}</button>
            </span>
        );
    }
    if (cs.pending_callback) {
        return (
            <span className="pbx-cell">
                <span className="pbx-missed">{cs.missed} {t('missed')}</span>
                <span className="pbx-pend">{t('Pending call back')}</span>
                <button type="button" className="pbx-call dark" onClick={() => onCall(o)}>{I.phoneBtn} {t('Call back')}</button>
            </span>
        );
    }
    if (cs.last_outcome === 'verified') {
        return (
            <span className="pbx-cell">
                <span className="pbx-talked">{t('Talked')}</span>
                <button type="button" className="pbx-call light" onClick={() => onCall(o)}>{I.phoneBtn} {t('Call')}</button>
            </span>
        );
    }
    return (
        <span className="pbx-cell">
            <span className="pbx-none">{t(OUTCOME_SHORT[cs.last_outcome] || 'Called')}</span>
            <button type="button" className="pbx-call light" onClick={() => onCall(o)}>{I.phoneBtn} {t('Call')}</button>
        </span>
    );
}

export default function Index({ rows, counts, filters, pagination, pendingCount, filterOptions, pbx, courierMethods = [], unconnectedCouriers = [] }) {
    const [search, setSearch] = useState(filters.search || '');
    const [showFilter, setShowFilter] = useState(false);
    const [adv, setAdv] = useState({ from: filters.from || '', to: filters.to || '', source: filters.source || '', product_code: filters.product_code || '' });
    const [selected, setSelected] = useState([]);
    const [bulkStatus, setBulkStatus] = useState('Processing');
    const [callTarget, setCallTarget] = useState(null);
    const [sendOrder, setSendOrder] = useState(null);
    const [deleteTarget, setDeleteTarget] = useState(null);
    const canDelete = !!usePage().props.auth?.permission_ticks?.orders?.delete;
    const canEditOrders = !!usePage().props.auth?.permission_ticks?.orders?.edit;
    const applyBulk = () => {
        if (bulkStatus === 'Cancelled' && !window.confirm(t('Cancel all selected orders?'))) return;
        router.post('/orders/bulk-status', { ids: selected, status: bulkStatus }, { preserveScroll: true, onSuccess: () => setSelected([]) });
    };
    const advCount = Object.values(adv).filter((v) => v !== '').length;
    const base = { status: filters.status, search: filters.search, per_page: filters.per_page, call: filters.call || '', from: filters.from || '', to: filters.to || '', source: filters.source || '', product_code: filters.product_code || '' };
    const go = (patch) => router.get('/orders', { ...base, ...patch }, { preserveState: true, replace: true });
    const exportHref = '/orders/export?' + new URLSearchParams(Object.fromEntries(Object.entries({ ...base, search }).filter(([, v]) => v !== '' && v !== undefined))).toString();
    const timer = useRef(null);
    const onSearch = (v) => {
        setSearch(v);
        clearTimeout(timer.current);
        timer.current = setTimeout(() => go({ search: v, page: 1 }), 500);
    };
    const toggleSel = (id) => setSelected((s) => (s.includes(id) ? s.filter((x) => x !== id) : [...s, id]));
    const allChecked = rows.length > 0 && rows.every((o) => selected.includes(o.id));

    return (
        <AppLayout>
            <Head title={t('Orders')} />
            <div className="ord-list">
                <div className="view-tabs" style={{ marginBottom: 14 }}>
                    {TABS.map((s) => (
                        <button key={s} className={filters.status === s ? 'active' : ''} onClick={() => go({ status: s, page: 1 })}>
                            {t(s)} <span className="cnt">{counts[s] ?? 0}</span>
                        </button>
                    ))}
                    <span style={{ marginLeft: 'auto' }}>
                        <button className="open-next" disabled={!pendingCount} onClick={() => pendingCount && router.get(`/orders/next?from=${filters.status}`)}>
                            {t('Open Next Order')} ({pendingCount})
                        </button>
                    </span>
                </div>

                <div className="ord-toolbar">
                    <span className="wol-search">{I.search}
                        <input value={search} placeholder={t('Filter orders...')} onChange={(e) => onSearch(e.target.value)}
                            onKeyDown={(e) => { if (e.key === 'Enter') { clearTimeout(timer.current); go({ search: e.target.value, page: 1 }); } }} />
                    </span>
                    <button className="btn" onClick={() => setShowFilter(true)}>{t('Filter')}{advCount > 0 ? ` (${advCount})` : ''}</button>
                    <span className="call-chips">
                        {CALL_CHIPS.map((c) => (
                            <button key={c.k} className={`chip-btn ${c.k} ${filters.call === c.k ? 'on' : ''}`}
                                onClick={() => go({ call: filters.call === c.k ? '' : c.k, page: 1 })}>{t(c.label)}</button>
                        ))}
                    </span>
                    <span style={{ marginLeft: 'auto', display: 'inline-flex', gap: 8, alignItems: 'center' }}>
                        {selected.length > 0 && <span style={{ fontSize: 13, color: '#64748B', display: 'inline-flex', gap: 8, alignItems: 'center' }}>{selected.length} {t('selected')} <button className="mini-link" onClick={() => setSelected([])}>{t('Clear')}</button>
                            <select value={bulkStatus} onChange={(e) => setBulkStatus(e.target.value)} aria-label={t('Move selected orders to')} style={{ padding: '7px 10px', border: '1px solid var(--field-line)', borderRadius: 8, fontSize: 13, background: 'var(--hatch-widget-surface, #fff)', color: 'inherit' }}>
                                <option value="Processing">{t('Confirm (Processing)')}</option>
                                <option value="Shipped">{t('Shipped')}</option>
                                <option value="Delivered">{t('Delivered')}</option>
                                <option value="Returned">{t('Returned')}</option>
                                <option value="Cancelled">{t('Cancelled')}</option>
                            </select>
                            <button className="btn pri" onClick={applyBulk}>{t('Apply')}</button></span>}
                        <a className="btn" href={exportHref}>{t('Export CSV')}</a>
                        <Link className="btn pri" href="/orders/create">{t('New')}</Link>
                    </span>
                </div>

                <div className="list-card">
                    <div className="tbl-wrap">
                        <table className="tbl ord-tbl">
                            <colgroup>
                                <col style={{ width: '2.5%' }} /><col style={{ width: '9%' }} /><col style={{ width: '11%' }} /><col style={{ width: '5%' }} />
                                <col style={{ width: '17%' }} /><col style={{ width: '8%' }} /><col style={{ width: '18.5%' }} /><col style={{ width: '7.5%' }} />
                                <col style={{ width: '13%' }} /><col style={{ width: '8.5%' }} />
                            </colgroup>
                            <thead><tr>
                                <th><input type="checkbox" checked={allChecked} onChange={() => setSelected(allChecked ? [] : rows.map((o) => o.id))} aria-label={t('Select all')} /></th>
                                <th>{t('Created At')}</th><th>{t('Status')}</th><th>{t('Auto Call')}</th><th>{t('Customer')}</th>
                                <th>{t('PBX Calls')}</th><th>{t('Order Items')}</th><th>{t('Amount')}</th><th>{t('Success Rate')}</th><th>{t('Actions')}</th>
                            </tr></thead>
                            <tbody>
                                {rows.map((o) => (
                                    <tr key={o.id}>
                                        <td><input type="checkbox" checked={selected.includes(o.id)} onChange={() => toggleSel(o.id)} aria-label={t('Select order')} /></td>
                                        <td><span style={{ fontSize: 12.5 }}>{o.created.replace(/ \d{4}$/, '')}</span><br />
                                            <span style={{ fontSize: 12.5 }}>{o.created_time.replace(/^0/, '').toLowerCase()}</span><br />
                                            <Link className="mini-link" href={`/orders/${o.id}`}>ID: {o.invoice}</Link>
                                            <span className="ord-m-total">{fmt(o.total)}</span></td>
                                        <td><OrderStatusCell o={o} onSend={(ord) => setSendOrder({ ...ord, customer_name: ord.name })} /></td>
                                        <td>{o.auto_call && o.auto_call !== 'off'
                                            ? <span className={`pill ${(AUTO_CALL_STATES[o.auto_call] || ['Called', 'amber'])[1]}`}>{t((AUTO_CALL_STATES[o.auto_call] || ['Called'])[0])}</span>
                                            : <span style={{ color: '#64748B' }}>{t('Off')}</span>}</td>
                                        <td>
                                            <b>{o.phone}</b>
                                            <span className="icon-btns">
                                                <a className="mini-btn" title={t('Call customer')} href={`tel:${o.phone}`}>{I.call}</a>
                                                <a className="mini-btn" title={t('Message customer on WhatsApp')} href={`https://wa.me/${o.phone.replace(/\D/g, '')}`} target="_blank" rel="noreferrer">{I.wa}</a>
                                                <button className="mini-btn" title={t('Copy customer details')} onClick={() => navigator.clipboard?.writeText(`${o.name} · ${o.phone} · ${o.address}`)}>{I.copy}</button>
                                            </span><br />
                                            {o.name}<br />
                                            <span className="addr" style={{ fontSize: 12, color: '#64748B' }}>{o.address}</span>
                                        </td>
                                        <td><PbxCell o={o} configured={!!pbx?.configured} onCall={(ord) => setCallTarget({ id: ord.id, invoice: ord.invoice, name: ord.name, phone: ord.phone })} /></td>
                                        <td>{(o.items || []).slice(0, 3).map((it, i) => (
                                            <span key={i} style={{ display: 'flex', gap: 6, alignItems: 'flex-start', marginBottom: 4 }}>
                                                {it.image
                                                    ? <img src={it.image} alt="" className="thumb" style={{ objectFit: 'cover', flexShrink: 0 }} />
                                                    : <span className="thumb" style={{ flexShrink: 0 }} />}
                                                <span style={{ minWidth: 0 }}>
                                                    <span className="iname" style={{ display: 'block' }}>{it.name}</span>
                                                    <span style={{ fontSize: 12, color: '#64748B' }}>{it.qty}x {fmt(it.price)}</span>
                                                </span>
                                            </span>
                                        ))}{(o.items || []).length > 3 && <span style={{ fontSize: 12, color: '#64748B' }}>+{o.items.length - 3} {t('more')}</span>}</td>
                                        <td><b>{fmt(o.total)}</b>
                                            <span style={{ display: 'block', fontSize: 11.5, marginTop: 3, color: '#64748B' }}>
                                                {o.advance > 0 ? `${t('Advance')} ${fmt(o.advance)}` : t('Full COD')}
                                            </span></td>
                                        <td><span style={{ display: 'block', overflow: 'hidden' }}><SuccessCell fraud={o.fraud} /></span></td>
                                        <td><span style={{ display: 'inline-flex', flexDirection: 'column', gap: 6, alignItems: 'flex-start' }}>
                                            <Link className="open-btn" href={`/orders/${o.id}`}>{t('Open')} {I.open}</Link>
                                            {canEditOrders && o.status === 'Delivered' && !o.archived && (
                                                <button type="button" className="mini-btn" style={{ width: 'auto', fontSize: 12 }}
                                                    onClick={() => router.post(`/orders/${o.id}/archive`, {}, { preserveScroll: true })}>{t('Archive')}</button>
                                            )}
                                            {canEditOrders && o.archived && (
                                                <button type="button" className="mini-btn" style={{ width: 'auto', fontSize: 12 }}
                                                    onClick={() => router.post(`/orders/${o.id}/unarchive`, {}, { preserveScroll: true })}>{t('Unarchive')}</button>
                                            )}
                                            {canDelete && ['Pending', 'Incomplete', 'Processing', 'Cancelled'].includes(o.status)
                                                && !['booked', 'sending', 'queued'].includes(o.booking_status) && (
                                                <button type="button" className="mini-btn" title={t('Delete Order')} aria-label={t('Delete Order')}
                                                    style={{ color: '#DC2626' }} onClick={() => setDeleteTarget(o)}>{I.trash}</button>
                                            )}
                                        </span></td>
                                    </tr>
                                ))}
                                {rows.length === 0 && <tr><td colSpan={10} className="mut" style={{ textAlign: 'center', padding: 26 }}>{t('No orders here')} - {t('try another tab or search.')}</td></tr>}
                            </tbody>
                        </table>
                    </div>
                    <div style={{ display: 'flex', alignItems: 'center', gap: 16, padding: '12px 6px 4px', flexWrap: 'wrap' }}>
                        <span style={{ fontSize: 13.5 }}>{t('Page')} {pagination.current}</span>
                        <span style={{ fontSize: 13.5, color: 'var(--tgl-ink)' }}>{t('Rows per page')}
                            <select value={filters.per_page} onChange={(e) => go({ per_page: e.target.value, page: 1 })}
                                style={{ marginLeft: 8, height: 30, border: '1px solid var(--track-line)', borderRadius: 6, background: 'var(--field-bg)', color: 'var(--ink)', fontFamily: 'inherit' }}>
                                {[20, 50, 100].map((n) => <option key={n} value={n}>{n}</option>)}
                            </select>
                        </span>
                        <span style={{ marginLeft: 'auto', display: 'inline-flex', gap: 14, alignItems: 'center', fontSize: 13.5 }}>
                            <b>{t('Page')} {pagination.current} {t('of')} {pagination.last}</b>
                            <button className="mini-btn" style={{ width: 'auto', height: 'auto', border: 'none', background: 'transparent', fontSize: 13.5, color: pagination.current <= 1 ? 'var(--faint-ink)' : 'var(--pg-ink)', fontWeight: 500 }}
                                disabled={pagination.current <= 1} onClick={() => go({ page: pagination.current - 1 })}><span aria-hidden="true">‹ </span>{t('Previous')}</button>
                            <button className="mini-btn" style={{ width: 'auto', height: 'auto', border: 'none', background: 'transparent', fontSize: 13.5, color: pagination.current >= pagination.last ? 'var(--faint-ink)' : 'var(--pg-ink)', fontWeight: 500 }}
                                disabled={pagination.current >= pagination.last} onClick={() => go({ page: pagination.current + 1 })}>{t('Next')}<span aria-hidden="true"> ›</span></button>
                        </span>
                    </div>
                </div>
            </div>

            {deleteTarget && (
                <div className="overlay" onClick={() => setDeleteTarget(null)}>
                    <div className="modal" onClick={(e) => e.stopPropagation()}>
                        <h3>{t('Delete this order?')}</h3>
                        <p className="sm" style={{ marginTop: 8 }}>{deleteTarget.invoice} {t('will be removed from the order list. The deletion is recorded in Settings → Deletion Logs, where it can be restored. Points are never refunded. If this order came from WooCommerce, it will NOT be deleted on your WooCommerce site — only here in Scalenow Bd.')}</p>
                        <div className="flex mt16" style={{ justifyContent: 'flex-end' }}>
                            <button className="btn" onClick={() => setDeleteTarget(null)}>{t('Cancel')}</button>
                            <button className="btn" style={{ background: 'var(--bad)', color: '#fff', borderColor: 'var(--bad)' }}
                                onClick={() => router.delete(`/orders/${deleteTarget.id}`, { data: { reason: 'Deleted from order list' }, preserveScroll: true, onSuccess: () => setDeleteTarget(null) })}>{t('Delete Order')}</button>
                        </div>
                    </div>
                </div>
            )}

            {callTarget && <CallPanel target={callTarget} onClose={() => setCallTarget(null)} />}

            {sendOrder && (
                <SendCourierModal order={sendOrder} unconnected={unconnectedCouriers} methods={courierMethods.map((m) => ({ ...m, charge: sendOrder.zone === 'Inside Dhaka' ? m.charge_inside : m.charge_outside }))}
                    suggestedId={sendOrder.suggested_method_id} suggestedReason={sendOrder.suggested_reason}
                    onClose={() => setSendOrder(null)} />
            )}

            {showFilter && (
                <div className="overlay" onClick={() => setShowFilter(false)}>
                    <div className="modal" onClick={(e) => e.stopPropagation()}>
                        <h3>{t('Filter Orders')}</h3>
                        <div className="frow mt16"><label className="fl">{t('Date From')}</label>
                            <input className="inp" type="date" value={adv.from} onChange={(e) => setAdv({ ...adv, from: e.target.value })} /></div>
                        <div className="frow"><label className="fl">{t('Date To')}</label>
                            <input className="inp" type="date" value={adv.to} onChange={(e) => setAdv({ ...adv, to: e.target.value })} /></div>
                        <div className="frow"><label className="fl">{t('Source')}</label>
                            <select className="inp" value={adv.source} onChange={(e) => setAdv({ ...adv, source: e.target.value })}>
                                <option value="">-</option>
                                {(filterOptions?.sources || []).map((s) => <option key={s.code} value={s.code}>{s.label}</option>)}
                            </select></div>
                        <div className="frow"><label className="fl">{t('Product Code')}</label>
                            <input className="inp" value={adv.product_code} onChange={(e) => setAdv({ ...adv, product_code: e.target.value })} placeholder="SKU…" /></div>
                        <div className="flex mt16" style={{ justifyContent: 'flex-end' }}>
                            <button className="btn" onClick={() => { const cleared = { from: '', to: '', source: '', product_code: '' }; setAdv(cleared); setShowFilter(false); go({ ...cleared, page: 1 }); }}>{t('Clear Filters')}</button>
                            <button className="btn" onClick={() => setShowFilter(false)}>{t('Cancel')}</button>
                            <button className="btn pri" onClick={() => { setShowFilter(false); go({ ...adv, page: 1 }); }}>{t('Apply Filter')}</button>
                        </div>
                    </div>
                </div>
            )}
        </AppLayout>
    );
}
