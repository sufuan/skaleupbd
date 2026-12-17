import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { StatusPill, fmt } from './ui';
import SendCourierModal from '@/Components/SendCourierModal';
import Spinner from '@/Components/Spinner';

const I = {
    back: <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round"><path d="M15 18l-6-6 6-6" /></svg>,
    gear: <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><circle cx="12" cy="12" r="3" /><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z" /></svg>,
    call: <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#16A34A" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.127.96.361 1.903.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0 1 22 16.92z" /></svg>,
    wa: <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#16A34A" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z" /></svg>,
    pin: <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#7C3AED" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z" /><circle cx="12" cy="10" r="3" /></svg>,
    trash: <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M3 6h18" /><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6" /><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2" /></svg>,
    ban: <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round"><circle cx="12" cy="12" r="9" /><path d="M5.5 5.5l13 13" /></svg>,
};

const COURIER_COLORS = { Pathao: '#D9232E', Steadfast: '#0E9F6E', RedX: '#E2571E', Carrybee: '#7C3AED' };

/** One fraud-check card (Our Record / Overall / a courier), mhtml design. */
function FraudCard({ title, color, rate, total, success, cancelled, children, action }) {
    const has = rate !== null && rate !== undefined;
    return (
        <div className="odx-fcard">
            <div className="odx-fcard-head" style={{ background: color }}><span>{title}</span>{action}</div>
            <div className="odx-fcard-body">
                {children || (
                    <>
                        <div className="odx-frow"><span>{t('Success Rate')}</span><b style={{ color: '#16A34A' }}>{has ? `${Math.round(rate)}%` : '-'}</b></div>
                        <div className="odx-frow"><span>{t('Total')}</span><b>{total}</b></div>
                        <div className="odx-frow"><span>{t('Success')}</span><b>{success}</b></div>
                        <div className="odx-frow"><span>{t('Cancelled')}</span><b>{cancelled}</b></div>
                        <div className="odx-fbar"><span style={{ width: `${has ? Math.round(rate) : 0}%` }} /></div>
                    </>
                )}
            </div>
        </div>
    );
}

/** One ordered-product card with working qty / price steppers. */
function ItemCard({ item, orderId, editable }) {
    const [qty, setQty] = useState(item.qty);
    const [price, setPrice] = useState(item.price);
    // The last values actually sent to the server. The commit guard must
    // compare against these, not against the props: after a +1 click the
    // local qty runs ahead of the props until the PATCH lands, and a
    // quick -1 back to the old prop value would otherwise be swallowed
    // as "no change" and never sent.
    const sentRef = useRef({ qty: item.qty, price: Number(item.price) });
    useEffect(() => { setQty(item.qty); setPrice(item.price); sentRef.current = { qty: item.qty, price: Number(item.price) }; }, [item.qty, item.price]);
    const commit = (q, p) => {
        if (q === sentRef.current.qty && Number(p) === sentRef.current.price) return;
        sentRef.current = { qty: q, price: Number(p) };
        router.patch(`/orders/${orderId}/items/${item.id}`, { qty: q, price: p }, { preserveScroll: true });
    };
    const step = (d) => { const q = Math.min(999, Math.max(1, qty + d)); setQty(q); commit(q, price); };
    return (
        <div className="odx-item">
            <div className="odx-item-top">
                {item.image
                    ? <img src={item.image} alt="" className="odx-item-img" />
                    : <span className="odx-item-img odx-item-noimg">{I.pin}</span>}
                <div style={{ minWidth: 0, flex: 1 }}>
                    <b style={{ fontSize: 13.5 }}>{item.sku || ''}</b>
                    <div style={{ fontSize: 13, whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis' }}>{item.name}</div>
                    <div style={{ fontSize: 12.5, color: '#64748B' }}>{fmt(item.price)}{item.stock !== null && item.stock !== undefined ? ` · ${t('Stock')}: ${item.stock}` : ''}</div>
                </div>
                {editable && (
                    <button type="button" className="odx-item-del" title={t('Remove item')}
                        onClick={() => router.delete(`/orders/${orderId}/items/${item.id}`, { preserveScroll: true })}>{I.trash}</button>
                )}
            </div>
            <div className="odx-item-nums">
                <label>{t('Qty')}
                    <span className="odx-stepper">
                        <button type="button" disabled={!editable} onClick={() => step(-1)}>−</button>
                        <input value={qty} disabled={!editable} inputMode="numeric"
                            onChange={(e) => setQty(Math.max(1, Number(e.target.value) || 1))}
                            onKeyDown={(e) => { if (e.key === 'Enter') e.preventDefault(); }}
                            onBlur={() => commit(qty, price)} />
                        <button type="button" disabled={!editable} onClick={() => step(1)}>+</button>
                    </span>
                </label>
                <label>{t('Price')}
                    <span className="odx-stepper">
                        <button type="button" disabled={!editable} onClick={() => { const p = Math.max(0, Number(price) - 10); setPrice(p); commit(qty, p); }}>−</button>
                        <input value={price} disabled={!editable} inputMode="numeric"
                            onChange={(e) => setPrice(Number(e.target.value) || 0)}
                            onKeyDown={(e) => { if (e.key === 'Enter') e.preventDefault(); }}
                            onBlur={() => commit(qty, price)} />
                        <button type="button" disabled={!editable} onClick={() => { const p = Number(price) + 10; setPrice(p); commit(qty, p); }}>+</button>
                    </span>
                </label>
                <label>{t('Total')}
                    <span className="odx-item-total">{fmt(qty * price)}</span>
                </label>
            </div>
        </div>
    );
}

export default function Show({ order, customer, couriers, courierMethods = [], unconnectedCouriers = [], sources, products, processingStatuses, cancelReasons, pendingCount, changeStatusOptions = null, deliverableByHand = false }) {
    const [approveOpen, setApproveOpen] = useState(false);
    const [sendOpen, setSendOpen] = useState(false);
    const [changeMethodId, setChangeMethodId] = useState('');
    const [deleteOpen, setDeleteOpen] = useState(false);
    const [prodQuery, setProdQuery] = useState('');
    const [addQty, setAddQty] = useState(1);
    const [addingMethod, setAddingMethod] = useState(false);
    const [newMethod, setNewMethod] = useState('');
    let formOpts = {};
    try { formOpts = JSON.parse(localStorage.getItem('skaleup_order_form_options') || '{}'); } catch (e) { formOpts = {}; }
    const courierOrder = formOpts.courier_order || ['Pathao', 'Steadfast', 'RedX', 'CarryBee'];
    const perCourierSorted = Object.entries(customer.per_courier || {})
        // A courier this shop has never delivered with (total 0 - e.g.
        // every WooCommerce-imported order, which carries no delivery
        // method) would render as a dead "Not checked" card and make
        // the fraud section look broken; only couriers with this
        // customer's own history get a card.
        .filter(([, v]) => (v.total ?? 0) > 0)
        .sort((a, b) => {
            const ia = courierOrder.findIndex((c) => c.toLowerCase() === a[0].toLowerCase());
            const ib = courierOrder.findIndex((c) => c.toLowerCase() === b[0].toLowerCase());
            return (ia === -1 ? 99 : ia) - (ib === -1 ? 99 : ib);
        });
    // The courier-network fraud check can only answer when the shop
    // has an API courier connected with its own account; with none
    // connected the section below says so plainly instead of leaving
    // a silent gap where the network figures would sit.
    const hasNetworkCourier = (courierMethods || []).some((m) => ['STEADFAST', 'PATHAO', 'ECOURIER', 'PAPERFLY'].includes(m.type));
    // The page adapts to the viewer's staff ticks - a view-only staff
    // member is never offered a button the server would 403.
    const ticks = usePage().props.auth?.permission_ticks || {};
    const canEdit = !!ticks.orders?.edit;
    const canDelete = !!ticks.orders?.delete;
    const canEditItems = canEdit && ['Pending', 'Processing'].includes(order.status);
    const addProduct = (pid) => { if (pid) router.post(`/orders/${order.id}/items`, { product_id: pid, qty: addQty }, { preserveScroll: true, onSuccess: () => setProdQuery('') }); };
    const saveMethod = () => { if (newMethod.trim()) router.post('/settings/courier-methods', { name: newMethod.trim() }, { preserveScroll: true, preserveState: true, onSuccess: () => { form.setData('delivery_method', newMethod.trim()); setAddingMethod(false); setNewMethod(''); } }); };
    const risky = order.fraud.verdict === 'risky';
    const canApprove = canEdit && ['Pending', 'Incomplete'].includes(order.status);
    const [smsBusy, setSmsBusy] = useState(false);
    const [marking, setMarking] = useState(false);
    const [markNote, setMarkNote] = useState('');
    const markDelivered = async () => {
        setMarking(true);
        setMarkNote('');
        try {
            const res = await fetch('/delivery/scan', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '', 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ code: order.invoice, type: 'delivery' }),
            });
            const data = await res.json();
            if (data.ok) {
                router.reload({ preserveScroll: true });
            } else {
                setMarkNote(data.note || 'Could not mark as delivered.');
            }
        } catch {
            setMarkNote('Network error. Please try again.');
        } finally {
            setMarking(false);
        }
    };
    const districtName = (order.district || '').trim();
    const addressTail = (order.address || '').trim().replace(/[,\s.]+$/, '').toLowerCase();
    const showDistrict = districtName !== '' && !addressTail.endsWith(districtName.toLowerCase());

    const inFlow = ['Pending', 'Processing'].includes(order.status);
    const form = useForm({
        source: order.source || '',
        processing_status: inFlow ? (order.processing_status || 'Processing') : '',
        cancellation_reason: cancelReasons[0],
        delivery_method: order.delivery_method_select ?? order.delivery_method ?? '',
        delivery_note: order.delivery_note || '',
        shipping_note: order.shipping_note || '',
        tags: order.tags || [],
        note: '',
        advance_payment: '',
        discount: order.discount ?? 0,
        delivery_charge: order.delivery_charge ?? 0,
        cross_sale: !!order.cross_sale,
        is_preorder: !!order.is_preorder,
    });
    const [tagInput, setTagInput] = useState('');
    const [statusSel, setStatusSel] = useState(inFlow ? (order.processing_status || 'Processing') : order.status);
    const statusOptions = changeStatusOptions || (inFlow ? processingStatuses : [order.status, ...processingStatuses.filter((s) => s !== order.status && s !== 'Cancel')]);
    const onStatusSel = (v) => { setStatusSel(v); form.setData('processing_status', processingStatuses.includes(v) ? v : ''); };

    useEffect(() => {
        setStatusSel(inFlow ? (order.processing_status || 'Processing') : order.status);
        form.setData('delivery_method', order.delivery_method_select ?? order.delivery_method ?? '');
        form.setData('discount', order.discount ?? 0);
        form.setData('delivery_charge', order.delivery_charge ?? 0);
        if (inFlow) form.setData('processing_status', order.processing_status || 'Processing');
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [order.id, order.status, order.processing_status, order.delivery_method, order.delivery_method_select, order.discount, order.delivery_charge]);

    const save = (e) => { e.preventDefault(); form.patch(`/orders/${order.id}`, { preserveScroll: true, onSuccess: () => form.reset('note', 'advance_payment') }); };
    const approve = (next) => router.post(`/orders/${order.id}/approve`, { next }, { preserveScroll: false });
    const sms = (type) => router.post(`/orders/${order.id}/sms`, { type }, { preserveScroll: true, onFinish: () => setSmsBusy(false) });
    const block = (type) => router.post(`/orders/${order.id}/block`, { type }, { preserveScroll: true });
    const historyRows = [...order.history.map((h) => ({ text: h.text, date: h.date, time: h.time })), ...order.activities.map((a) => ({ text: a.text, date: a.date, time: a.time }))];
    const prodResults = prodQuery.trim() === '' ? [] : (products || []).filter((p) => (p.name + ' ' + (p.sku || '')).toLowerCase().includes(prodQuery.trim().toLowerCase())).slice(0, 8);
    const liveSubtotal = order.items.reduce((a, i) => a + i.price * i.qty, 0);

    return (
        <AppLayout>
            <Head title={`${order.source_label ? `${order.source_label} ${t('Order')}` : t('Order')} - ${order.invoice}`} />
            <div className="ord-detail">
                <div className="odx-topbar">
                    <Link href="/orders" className="odx-back" title={t('Back to List')}>{I.back}</Link>
                    <StatusPill status={order.status} />
                    <span className="odx-src">{order.source_label || order.source}</span>
                    {order.woo_status_label && <span className="odx-chip woo-origin-chip">{t('WooCommerce')} · <b>{order.woo_status_label}</b></span>}
                    <span className="odx-chip">{t('Created')} <b>{order.created_ago || ''}</b></span>
                    <span className="odx-chip">{t('Updated')} <b>{order.updated_ago || ''}</b></span>
                    <Link href="/settings" className="odx-gear">{I.gear} {t('Settings')}</Link>
                </div>

                <form onSubmit={save} className="odx-grid">
                    <div className="odx-main"><div className="odx-main-card">
                        <div className="odx-cards">
                            <FraudCard title={t('Our Record')} color="#411550" action={<a href="#odx-customer" className="odx-fill">{t('Fill Info')}</a>}>
                                <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                                    <span className="odx-cust-chip">{customer.is_returning ? t('Returning customer') : t('New customer')}</span>
                                    <span style={{ fontSize: 12, color: '#64748B' }}>{customer.orders === 0 ? t('No orders yet') : `${customer.orders} ${customer.orders === 1 ? t('order') : t('orders')}`}</span>
                                </div>
                                <div className="odx-frow" style={{ marginTop: 10 }}><span>{t('Delivered')}</span><b>{customer.delivered}</b></div>
                                <div className="odx-frow"><span>{t('Returned')}</span><b>{customer.returned}</b></div>
                                <div className="odx-frow"><span>{t('Cancelled')}</span><b>{customer.cancelled ?? 0}</b></div>
                            </FraudCard>
                            <FraudCard title={t('Overall')} color="#411550" rate={customer.rate} total={customer.orders} success={customer.delivered} cancelled={customer.cancelled ?? 0} />
                            {perCourierSorted.map(([name, v]) => (
                                <FraudCard key={name} title={name} color={COURIER_COLORS[name] || '#411550'}
                                    rate={v.rate} total={v.total} success={v.success} cancelled={v.cancelled} />
                            ))}
                        </div>

                        {risky && (
                            <div className="alert-red">
                                <b>{t('RED ALERT - Risky customer')}</b>
                                <div className="sm" style={{ marginTop: 3 }}>
                                    {order.fraud.note}. {t('Take advance payment before approving.')}
                                </div>
                            </div>
                        )}
                        <div className="odx-card" style={{ padding: '12px 18px' }}>
                            <div className="sm b" style={{ marginBottom: 6 }}>{t('Success Rate')}</div>
                            {(customer.network || []).map((n, i) => (
                                <div key={i} className="sm" style={{ padding: '3px 0' }}>{n.courier}: <b>{n.rate !== null && n.rate !== undefined ? `${Math.round(n.rate)}%` : t('No delivery history for this number')}</b></div>
                            ))}
                            {(courierMethods || []).filter((m) => ['STEADFAST', 'PATHAO', 'PAPERFLY', 'CARRYBEE'].includes(m.type) && !(customer.network || []).some((n) => n.courier === m.label)).map((m) => (
                                <div key={m.type} className="sm" style={{ padding: '3px 0' }}>{m.label}: <span className="mut">{t('No delivery history for this number')}</span></div>
                            ))}
                            {(unconnectedCouriers || []).map((c) => (
                                <div key={c.type} className="sm" style={{ padding: '3px 0' }}>{c.label} {t('is not connected')}. <Link className="mini-link" href="/settings">{t('Connect to see success rate')}</Link></div>
                            ))}
                        </div>

                        <div className="odx-sec" id="odx-customer">{t('Customer Details')}</div>
                        <div className="odx-card odx-cust-grid">
                            <label className="odx-lbl">{t('Mobile Number')}
                                <span className="odx-input-icons">
                                    <input className="odx-inp" value={order.phone} readOnly />
                                    <a href={`tel:${order.phone}`} title={t('Call customer')}>{I.call}</a>
                                    <a href={`https://wa.me/${order.phone.replace(/\D/g, '')}`} target="_blank" rel="noreferrer" title="WhatsApp">{I.wa}</a>
                                </span>
                            </label>
                            <label className="odx-lbl">{t('Name')}
                                <input className="odx-inp" value={order.name} readOnly />
                            </label>
                            <label className="odx-lbl">{t('Delivery Method')}
                                <span style={{ display: 'flex', gap: 8 }}>
                                    <select className="odx-inp" style={{ flex: 1 }} value={form.data.delivery_method} onChange={(e) => form.setData('delivery_method', e.target.value)}>
                                        <option value="">{t('Select delivery method')}</option>
                                        {couriers.map((c) => <option key={c} value={c}>{c}</option>)}
                                    </select>
                                    {canEdit && <button type="button" className="ctl-btn" onClick={() => setAddingMethod(!addingMethod)}>+</button>}
                                </span>
                                {form.data.delivery_method === '' && (order.booked_courier || order.delivery_method || order.courier_label) && (
                                    <span className="sm mut" style={{ display: 'block', marginTop: 4 }}>{t('Booked with')}: {order.booked_courier || order.delivery_method || order.courier_label}</span>
                                )}
                                {addingMethod && canEdit && (
                                    <span style={{ display: 'flex', gap: 8, marginTop: 8 }}>
                                        <input className="odx-inp" style={{ flex: 1 }} value={newMethod} onChange={(e) => setNewMethod(e.target.value)} placeholder={t('New delivery method name')} />
                                        <button type="button" className="ctl-btn" disabled={!newMethod.trim()} onClick={saveMethod}>{t('Save')}</button>
                                    </span>
                                )}
                            </label>
                        </div>

                        <div className="odx-sec">{t('Shipping & Address')}</div>
                        <div className="odx-card odx-ship-grid">
                            <label className="odx-lbl">{t('Address')}
                                <textarea className="odx-inp" rows="4" value={`${order.address || ''}${showDistrict ? `, ${order.district}` : ''}`} readOnly />
                            </label>
                            <label className="odx-lbl">{t('Shipping Note')}
                                <textarea className="odx-inp" rows="4" maxLength={350} value={form.data.shipping_note} onChange={(e) => form.setData('shipping_note', e.target.value)} placeholder={t('Enter shipping note')} />
                                <span className="sm mut" style={{ textAlign: 'right' }}>{(form.data.shipping_note || '').length}/350</span>
                            </label>
                            <div className="odx-lbl">{t('Extra Options')}
                                <div style={{ display: 'flex', flexDirection: 'column', gap: 10, marginTop: 6 }}>
                                    <span className="odx-src-icons">
                                        {(sources || []).map((s) => (
                                            <button type="button" key={s.code} title={s.label} aria-label={s.label}
                                                className={`odx-src-ic ${form.data.source === s.code ? 'on' : ''}`}
                                                onClick={() => form.setData('source', s.code)}>{(s.label || '?').trim().charAt(0).toUpperCase()}</button>
                                        ))}
                                    </span>
                                    <select className="odx-inp" value={form.data.source} onChange={(e) => form.setData('source', e.target.value)}>
                                        {(sources || []).map((s) => <option key={s.code} value={s.code}>{s.label}</option>)}
                                    </select>
                                    <span style={{ display: 'flex', gap: 14, alignItems: 'center' }}>
                                        <span className="odx-toggle-row">{t('Preorder')} <button type="button" aria-label={t('Preorder')} disabled={!canEdit} className={`odx-toggle ${form.data.is_preorder ? 'on' : ''}`} onClick={() => form.setData('is_preorder', !form.data.is_preorder)} /></span><span className="odx-toggle-row">{t('Cross Sale')} <button type="button" aria-label={t('Cross Sale')} disabled={!canEdit} className={`odx-toggle ${form.data.cross_sale ? 'on' : ''}`} onClick={() => form.setData('cross_sale', !form.data.cross_sale)} /></span>
                                        {canEdit && <button type="submit" className="ctl-btn" disabled={form.processing}>{form.processing ? t('Saving...') : t('Save')}</button>}
                                    </span>
                                </div>
                            </div>
                        </div>

                        {canEditItems && (
                            <>
                                <div className="odx-sec" style={{ textTransform: 'none', letterSpacing: 0 }}>
                                    <span style={{ fontSize: 15, fontWeight: 700, color: 'var(--ink)' }}>{t('Add products')}</span>
                                    <span className="sm mut" style={{ display: 'block', fontWeight: 400 }}>{t('Search by product name and SKU')}</span>
                                </div>
                                <div className="odx-card" style={{ position: 'relative', padding: '14px 18px' }}>
                                    <span style={{ display: 'flex', gap: 8 }}>
                                        <input className="odx-inp" style={{ flex: 1 }} value={prodQuery} onChange={(e) => setProdQuery(e.target.value)} placeholder={t('Search and add products')}
                                            onKeyDown={(e) => { if (e.key === 'Enter') e.preventDefault(); }} />
                                        <input className="odx-inp" style={{ width: 70 }} type="number" min="1" value={addQty} onChange={(e) => setAddQty(Math.max(1, Number(e.target.value) || 1))} title={t('Qty')} />
                                    </span>
                                    {prodResults.length > 0 && (
                                        <div className="odx-prod-results">
                                            {prodResults.map((p) => (
                                                <button type="button" key={p.id} onClick={() => addProduct(p.id)}>
                                                    <span style={{ minWidth: 0, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>{p.name} <span className="muted-sm">({p.sku})</span></span>
                                                    <b>{fmt(p.price)} · {t('Stock')}: {p.stock}</b>
                                                </button>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            </>
                        )}

                        <div className="odx-sec" style={{ textTransform: 'none', letterSpacing: 0 }}>
                            <span style={{ fontSize: 16, fontWeight: 700, color: 'var(--ink)' }}>{t('Ordered Products')}</span>
                            <span className="odx-count-badge">{order.items.length}</span>
                        </div>
                        <div className="odx-card" style={{ display: 'flex', flexDirection: 'column', gap: 12 }}>
                            {order.items.map((item) => (
                                <ItemCard key={item.id} item={item} orderId={order.id} editable={canEditItems} />
                            ))}
                        </div>

                        <div className="odx-sec">{t('Order Total')}</div>
                        <div className="odx-card odx-total-grid">
                            <label className="odx-lbl">{t('Discount')}
                                <input className="odx-inp" type="number" min="0" value={form.data.discount} disabled={!canEdit}
                                    onChange={(e) => form.setData('discount', Number(e.target.value) || 0)} />
                            </label>
                            <label className="odx-lbl">{t('Advance')} <span className="muted-sm">({t('already')} {fmt(order.advance)})</span>
                                <input className="odx-inp" type="number" min="0" value={form.data.advance_payment} disabled={!canEdit} placeholder={t('Record new advance')}
                                    onChange={(e) => form.setData('advance_payment', e.target.value)} />
                            </label>
                            <label className="odx-lbl">{t('Sub Total')}
                                <input className="odx-inp" value={Math.round(liveSubtotal)} readOnly tabIndex={-1} />
                            </label>
                            <label className="odx-lbl">{t('Delivery Charge')}
                                <input className="odx-inp" type="number" min="0" value={form.data.delivery_charge} disabled={!canEdit}
                                    onChange={(e) => form.setData('delivery_charge', Number(e.target.value) || 0)} />
                            </label>
                            <label className="odx-lbl" style={{ color: '#DC2626' }}>{t('Grand Total')}
                                <input className="odx-inp odx-grand" value={Math.round(liveSubtotal - (Number(form.data.discount) || 0) + (Number(form.data.delivery_charge) || 0))} readOnly tabIndex={-1} />
                            </label>
                        </div>

                        {['Cancelled', 'Returned'].includes(order.status) && order.advance > 0 && (
                            <div className="alert-red">
                                <b>{t('Advance collected on a cancelled order')}</b>
                                <div className="sm" style={{ marginTop: 3 }}>
                                    {t('The customer paid an advance of :amount by :method. It is still sitting in your accounts.', { amount: fmt(order.advance_amount ?? order.advance), method: order.advance_method || order.payment_method })}
                                </div>
                                {order.advance_refunded
                                    ? <div className="sm" style={{ marginTop: 6 }}><b>{t('Advance refunded')}</b></div>
                                    : canEdit && <button type="button" className="ctl-btn" style={{ marginTop: 8 }} onClick={() => router.post(`/orders/${order.id}/refund-advance`, {}, { preserveScroll: true })}>{t('Refund advance')}</button>}
                            </div>
                        )}

                        {canApprove && (
                            <button type="button" className="odx-approve" onClick={() => setApproveOpen(true)}>
                                {t('Approve Order')} ({fmt(order.total)})
                            </button>
                        )}

                        <div className="odx-sec">{t('Delivery')}</div>
                        <div className="odx-card">
                            {order.status === 'Processing' && (
                                <>
                                    {order.booking_status === 'failed' && <p className="sm" style={{ color: 'var(--bad)', marginBottom: 10 }}>{t('The last booking failed - see the reason in Ready to Ship, or try again.')}</p>}
                                    {canEdit && (
                                        <div style={{ display: 'flex', flexDirection: 'column', gap: 8 }}>
                                            <button type="button" className="btn-primary" style={{ width: '100%' }} onClick={() => setSendOpen(true)}>{t('Send to Courier')}</button>
                                            {order.booking_status === 'failed' && <button type="button" className="ctl-btn w100" onClick={() => router.post(`/delivery/${order.id}/retry`)}>{t('Retry')}</button>}
                                        </div>
                                    )}
                                    {canEdit && order.courier_method_id && (
                                        <label className="fld-l frow" style={{ marginTop: 12 }}>{t('Change courier to…')}
                                            <span style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
                                                <select className="fld" style={{ flex: '1 1 170px' }} value={changeMethodId} onChange={(e) => setChangeMethodId(e.target.value)}>
                                                    <option value="">{t('Change courier to…')}</option>
                                                    {courierMethods.filter((m) => m.id !== order.courier_method_id).map((m) => <option key={m.id} value={m.id}>{m.label}</option>)}
                                                </select>
                                                <button type="button" className="ctl-btn" style={{ marginTop: 6 }} disabled={!changeMethodId} onClick={() => router.post(`/delivery/${order.id}/change-courier`, { method_id: Number(changeMethodId) })}>{t('Change')}</button>
                                            </span>
                                        </label>
                                    )}
                                    <p className="sm mut" style={{ marginTop: 8 }}>{t('Changing the courier clears the pickup store and any tracking number.')}</p>
                                </>
                            )}
                            {(order.tracking_id || order.consignment_id) && (
                                <>
                                    <div className="sum-row"><span>{t('Courier')}</span><b style={{ textAlign: 'right', whiteSpace: 'normal', wordBreak: 'break-word' }}>{order.courier_label || order.delivery_method}</b></div>
                                    <div className="sum-row"><span>{t('CN / Tracking')}</span><b>{order.consignment_id || order.tracking_id}</b></div>
                                    {order.courier_status && <div className="sum-row"><span>{t('Courier Status')}</span><b>{order.courier_status}</b></div>}
                                    {order.pickup_store_name && <div className="sum-row"><span>{t('Pickup Store')}</span><b>{order.pickup_store_name}</b></div>}
                                    {order.shipped_at && <div className="sum-row"><span>{t('Shipped')}</span><b>{order.shipped_at}</b></div>}
                                    <div style={{ display: 'flex', flexDirection: 'column', gap: 8, marginTop: 12 }}>
                                        <Link href={`/orders/${order.id}/packing-slip`} className="ctl-btn w100">{t('Print Packing Slip')}</Link>
                                        {canEdit && <button type="button" className="ctl-btn w100" onClick={() => router.post(`/delivery/${order.id}/force-check`)}>{t('Check Status')}</button>}
                                    </div>
                                </>
                            )}
                            {order.status === 'Pending' && <p className="sm mut">{t('Approve the order first - then it waits in Ready to Ship for the courier. Stock is reserved at that approval step, not before.')}</p>}
                            {order.status === 'Shipped' && deliverableByHand && (
                                <div style={{ display: 'flex', flexDirection: 'column', gap: 8 }}>
                                    {(order.delivery_method || order.courier_label) && <div className="sum-row"><span>{t('Delivery Method')}</span><b style={{ textAlign: 'right', whiteSpace: 'normal', wordBreak: 'break-word' }}>{order.delivery_method || order.courier_label}</b></div>}
                                    {canEdit && <button type="button" className="btn-primary" style={{ width: '100%' }} disabled={marking} onClick={markDelivered}>{marking && <Spinner color="#fff" />}{t('Mark as Delivered')}</button>}
                                    {markNote && <p className="sm" style={{ color: 'var(--bad)' }}>{t(markNote)}</p>}
                                    <p className="sm mut">{t('Use this when the parcel was delivered by hand or by a courier that does not report delivery itself.')}</p>
                                </div>
                            )}
                            {['Shipped', 'Delivered', 'Returned'].includes(order.status) && !order.tracking_id && !order.consignment_id && !(order.status === 'Shipped' && deliverableByHand) && (
                                <p className="sm mut">{t('This order was shipped before courier booking was tracked here.')}</p>
                            )}
                            {['Incomplete'].includes(order.status) && <p className="sm mut">{t('Complete and approve this order to hand it to a courier.')}</p>}
                        </div>

                        {order.attachments?.length > 0 && (
                            <>
                                <div className="odx-sec">{t('Attachments')}</div>
                                <div className="odx-card">
                                    {order.attachments.map((a, i) => <div key={i} className="sum-row"><span>{a.name}</span><a href={a.url} target="_blank" rel="noreferrer">{t('Open')}</a></div>)}
                                </div>
                            </>
                        )}
                    </div></div>

                    <div className="odx-rail">
                        <div className="odx-card">
                            <div className="odx-rail-head"><span>{t('Order Summary')}</span><b>#{order.invoice}</b></div>
                            <div className="odx-sum-grid">
                                <span>{t('Date')}<b>{order.created}, {order.created_time}</b></span>
                                <span>{t('Status')}<b>{t(order.status)}</b></span>
                                <span>{t('Payment')}<b>{order.payment_method}</b></span>
                                <span>{t('Source')}<b>{order.source_label || order.source}</b></span>
                            </div>
                            <div style={{ borderTop: '1px solid #F3F4F6', marginTop: 10, paddingTop: 8 }}>
                                <div className="odx-frow"><span>{t('Subtotal')}</span><b>{fmt(order.subtotal)}</b></div>
                                <div className="odx-frow"><span>{t('Delivery')}</span><b>{fmt(order.delivery_charge)}</b></div>
                                {Number(order.discount) > 0 && <div className="odx-frow"><span>{t('Discount')}</span><b>-{fmt(order.discount)}</b></div>}
                                <div className="odx-frow" style={{ fontSize: 15 }}><span style={{ color: 'var(--ink)', fontWeight: 600 }}>{t('Total')}</span><b>{fmt(order.total)}</b></div>
                                {Number(order.advance) > 0 && <div className="odx-frow"><span>{t('Advance')}</span><b>{fmt(order.advance)}</b></div>}
                                <div className="odx-frow"><span>{t('Due Amount')}</span><b>{fmt(order.due)}</b></div>
                            </div>
                        </div>

                        <div className="odx-card">
                            <div className="odx-ip-head"><span className="odx-ip-ic">{I.pin}</span>
                                <span><span className="sm mut" style={{ display: 'block' }}>{t('IP location')}</span><b>{order.ip ? t('Available') : t('Not available')}</b></span>
                            </div>
                            <div className="odx-ip-row"><span>IP</span><b>{order.ip || t('Not available')}</b></div>
                            <div className="odx-ip-row"><span>{t('Mobile')}: <b>{order.phone}</b></span>
                                {canEdit && <button type="button" className="odx-block" onClick={() => block('phone')}>{I.ban} {t('Block')}</button>}</div>
                            <div className="odx-ip-row"><span>{t('Device')}: <b>{order.device || t('Not available')}</b></span>
                                {canEdit && <button type="button" className="odx-block" onClick={() => block('ip')}>{I.ban} {t('Block')}</button>}</div>
                        </div>

                        <div className="odx-card">
                            <div className="odx-rail-head"><span>{t('Order Items')}</span></div>
                            {order.items.map((item, ix) => (
                                <div className="odx-mini-item" key={ix}>
                                    {item.image ? <img src={item.image} alt="" /> : <span className="odx-mini-noimg" />}
                                    <span style={{ minWidth: 0, flex: 1 }}>
                                        <span style={{ display: 'block', fontSize: 12.5, whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis' }}>{item.sku ? `${item.sku} ` : ''}{item.name}</span>
                                        <span className="muted-sm">{fmt(item.price)}</span>
                                    </span>
                                    <b style={{ fontSize: 12.5 }}>{item.qty}x</b>
                                </div>
                            ))}
                        </div>

                        <div className="odx-card">
                            <div className="odx-rail-head"><span>{t('Order Tags')}</span></div>
                            <span style={{ display: 'flex', gap: 6, flexWrap: 'wrap' }}>
                                {(form.data.tags || []).map((tag) => (
                                    <span key={tag} style={{ display: 'inline-flex', alignItems: 'center', gap: 5, background: '#FCE7F3', color: '#BE185D', borderRadius: 999, padding: '3px 9px', fontSize: 12, fontWeight: 600 }}>{tag} <button type="button" style={{ background: 'none', border: 'none', cursor: 'pointer', color: '#BE185D', fontWeight: 700, padding: 0 }} onClick={() => form.setData('tags', form.data.tags.filter((x) => x !== tag))}>×</button></span>
                                ))}
                                <input className="odx-inp" style={{ width: 130, height: 30 }} placeholder="+ " value={tagInput}
                                    onChange={(e) => setTagInput(e.target.value)}
                                    onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); if (tagInput.trim()) { form.setData('tags', [...(form.data.tags || []), tagInput.trim()]); setTagInput(''); } } }} />
                            </span>
                        </div>

                        <div className="odx-card">
                            <div className="odx-rail-head"><span>{t('Order Actions')}</span></div>
                            <span style={{ display: 'flex', gap: 8 }}>
                                <select className="odx-inp" style={{ flex: 1 }} value={statusSel} onChange={(e) => onStatusSel(e.target.value)}>
                                    {statusOptions.map((s) => <option key={s} value={s}>{t(s)}</option>)}
                                </select>
                                {canEdit && <button type="submit" className="odx-update" disabled={form.processing}>{form.processing ? t('Saving...') : t('Update')}</button>}
                            </span>
                            {form.data.processing_status === 'Cancel' && (
                                <label className="fld-l frow" style={{ marginTop: 10 }}>{t('Cancellation Reason')}
                                    <select className="fld" value={form.data.cancellation_reason} onChange={(e) => form.setData('cancellation_reason', e.target.value)}>
                                        {cancelReasons.map((r) => <option key={r} value={r}>{t(r)}</option>)}
                                    </select>
                                </label>
                            )}
                            <Link href="/orders" className="ctl-btn w100" style={{ marginTop: 10 }}>← {t('Back to List')}</Link>
                            <label className="odx-lbl" style={{ marginTop: 14 }}>{t('Note')}
                                <textarea className="odx-inp" rows="3" value={form.data.note} onChange={(e) => form.setData('note', e.target.value)} placeholder={t('Write a note for your team…')} />
                            </label>
                            {canEdit && <button type="submit" className="ctl-btn" disabled={form.processing}>{t('Add Note')}</button>}
                            <div style={{ display: 'flex', flexDirection: 'column', gap: 8, marginTop: 14 }}>
                                {canEdit && <button type="button" className="ctl-btn w100" disabled={smsBusy} onClick={() => { setSmsBusy(true); sms('reminder'); }}>{smsBusy && <Spinner />}{t('Send Reminder SMS')}</button>}
                                {canEdit && <button type="button" className="ctl-btn w100" disabled={smsBusy} onClick={() => { setSmsBusy(true); sms('advance'); }}>{smsBusy && <Spinner />}{t('Send Advance SMS')}</button>}
                            </div>
                            <div style={{ display: 'flex', gap: 14, marginTop: 12 }}>
                                {canDelete && ['Pending', 'Incomplete', 'Processing', 'Cancelled'].includes(order.status) && !['booked', 'sending', 'queued'].includes(order.booking_status) && (
                                    <button type="button" style={{ background: 'none', border: 'none', cursor: 'pointer', fontSize: 12.5, color: '#DC2626', padding: 0, fontFamily: 'inherit' }} onClick={() => setDeleteOpen(true)}>{t('Delete Order')}</button>
                                )}
                                {canEdit && order.status === 'Delivered' && !order.archived && (
                                    <button type="button" style={{ background: 'none', border: 'none', cursor: 'pointer', fontSize: 12.5, padding: 0, fontFamily: 'inherit' }} onClick={() => router.post(`/orders/${order.id}/archive`, {}, { preserveScroll: true })}>{t('Archive Order')}</button>
                                )}
                                {canEdit && order.archived && (
                                    <button type="button" style={{ background: 'none', border: 'none', cursor: 'pointer', fontSize: 12.5, padding: 0, fontFamily: 'inherit' }} onClick={() => router.post(`/orders/${order.id}/unarchive`, {}, { preserveScroll: true })}>{t('Unarchive Order')}</button>
                                )}
                                <Link href={`/orders/${order.id}/invoice`} className="mini-link" style={{ fontSize: 12.5 }}>{t('Download Invoice')}</Link>
                            </div>
                        </div>

                        <div className="odx-card">
                            <div className="odx-rail-head"><span>{t('Activity Log')}</span></div>
                            {historyRows.map((e, i) => (
                                <div className="odx-act" key={i}>
                                    <span className="odx-act-av">{(e.text || '·').trim().charAt(0).toUpperCase()}</span>
                                    <span style={{ minWidth: 0 }}>
                                        <span className="sm mut" style={{ display: 'block' }}>{e.date} · {e.time}</span>
                                        <span style={{ fontSize: 13 }}>{e.text}</span>
                                    </span>
                                </div>
                            ))}
                            {historyRows.length === 0 && <div className="mut sm">{t('No activity yet')}</div>}
                        </div>

                        {(order.processed_by || order.approved_at) && (
                            <div className="odx-card">
                                <div className="odx-rail-head"><span>{t('Assignment History')}</span></div>
                                {order.processed_by && <div className="odx-frow"><span>{t('Assigned to')}</span><b>{order.processed_by}</b></div>}
                                {order.approved_at && <div className="odx-frow"><span>{t('Approved')}</span><b>{order.approved_at}</b></div>}
                            </div>
                        )}
                    </div>
                </form>
            </div>

            {sendOpen && (
                <SendCourierModal order={{ id: order.id, invoice: order.invoice, customer_name: order.customer_name, cod: order.due, delivery_method: order.delivery_method }}
                    methods={courierMethods} unconnected={unconnectedCouriers} onClose={() => setSendOpen(false)} />
            )}
            {approveOpen && (
                <div className="overlay" onClick={() => setApproveOpen(false)}>
                    <div className="modal" onClick={(e) => e.stopPropagation()}>
                        <h3>{t('Approve this order?')}</h3>
                        <p className="sm" style={{ marginTop: 8 }}>
                            {order.invoice} {t('will move to Processing, and stock for')} {order.items.length} {t('product(s)')} ({order.items.reduce((a, i) => a + i.qty, 0)} {t('pcs in total')}) {t('will be reserved for it.')}
                        </p>
                        {risky && <p className="sm" style={{ color: 'var(--bad)', fontWeight: 700, marginTop: 8 }}>{t('Red alert: the courier network flags this customer as risky. Consider taking advance payment first.')}</p>}
                        <div className="kv mt16"><span>{t('Customer')}</span><b>{order.name}</b></div>
                        <div className="kv"><span>{t('Total (COD)')}</span><b>{fmt(order.total)}</b></div>
                        <div className="flex mt16" style={{ justifyContent: 'flex-end' }}>
                            <button className="btn" onClick={() => setApproveOpen(false)}>{t('Cancel')}</button>
                            <button className="btn" onClick={() => { setApproveOpen(false); approve(true); }}>{t('Confirm Approve & Next')}</button>
                            <button className="btn pri" onClick={() => { setApproveOpen(false); approve(false); }}>{t('Confirm Approve')}</button>
                        </div>
                    </div>
                </div>
            )}

            {deleteOpen && (
                <div className="overlay" onClick={() => setDeleteOpen(false)}>
                    <div className="modal" onClick={(e) => e.stopPropagation()}>
                        <h3>{t('Delete this order?')}</h3>
                        <p className="sm" style={{ marginTop: 8 }}>{order.invoice} {t('will be removed from the order list. The deletion is recorded in Settings → Deletion Logs, where it can be restored. Points are never refunded. If this order came from WooCommerce, it will NOT be deleted on your WooCommerce site — only here in Scalenow Bd.')}</p>
                        <div className="flex mt16" style={{ justifyContent: 'flex-end' }}>
                            <button className="btn" onClick={() => setDeleteOpen(false)}>{t('Cancel')}</button>
                            <button className="btn" style={{ background: 'var(--bad)', color: '#fff', borderColor: 'var(--bad)' }}
                                onClick={() => router.delete(`/orders/${order.id}`, { data: { reason: 'Deleted from order detail' } })}>{t('Delete Order')}</button>
                        </div>
                    </div>
                </div>
            )}
        </AppLayout>
    );
}
