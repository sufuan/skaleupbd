import { useEffect, useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { AlertTriangle, CheckCircle2, ExternalLink, Send, Sparkles, Truck, X } from 'lucide-react';
import { CourierChip } from '@/Components/Delivery/CourierBadge';
import { t } from '@/lib/i18n';
import { tk, toLocaleDigits } from '@/lib/money';

/**
 * Shared Send to Courier modal used by Order List, Order Details, and Delivery Ready to Ship.
 * Matches exact shared contract props:
 *   order, methods, unconnected, suggestedId, suggestedReason, onClose
 * Also tolerates open/couriers/unconnectedCouriers/onConfirm for flexibility.
 */
export default function SendCourierModal({
    open,
    order,
    methods,
    courierMethods,
    couriers,
    unconnected,
    unconnectedCouriers,
    suggestedId = null,
    suggestedReason = null,
    onClose,
    onConfirm,
    submitting: externalSubmitting = false,
}) {
    const methodList = useMemo(() => {
        const raw = Array.isArray(methods)
            ? methods
            : (Array.isArray(courierMethods) ? courierMethods : (Array.isArray(couriers) ? couriers : []));
        return raw;
    }, [methods, courierMethods, couriers]);

    const unconnectedList = useMemo(() => {
        const raw = Array.isArray(unconnected) ? unconnected : (Array.isArray(unconnectedCouriers) ? unconnectedCouriers : []);
        return raw.map((u, idx) =>
            typeof u === 'string'
                ? { type: u, label: u }
                : { type: u?.type || u?.id || String(idx), label: u?.label || u?.name || String(u?.type || '') },
        ).filter((u) => u.label);
    }, [unconnected, unconnectedCouriers]);

    const initialMethodId = useMemo(() => {
        if (!methodList.length) return '';
        if (suggestedId && methodList.some((m) => String(m.id) === String(suggestedId))) return String(suggestedId);
        const def = methodList.find((m) => m.is_default || m.is_preferred);
        return String(def?.id ?? methodList[0]?.id ?? '');
    }, [methodList, suggestedId]);

    const [selectedId, setSelectedId] = useState(initialMethodId);
    const [pickupStoreId, setPickupStoreId] = useState('');
    const [manualCn, setManualCn] = useState('');
    const [busy, setBusy] = useState(false);

    const isVisible = open === undefined ? Boolean(order) : Boolean(open && order);

    useEffect(() => {
        if (isVisible) {
            setSelectedId(initialMethodId);
            setManualCn('');
        }
    }, [isVisible, initialMethodId]);

    const activeMethod = useMemo(
        () => methodList.find((m) => String(m.id) === String(selectedId)) || methodList[0] || null,
        [methodList, selectedId],
    );

    useEffect(() => {
        if (!activeMethod) {
            setPickupStoreId('');
            return;
        }
        const stores = Array.isArray(activeMethod.stores) ? activeMethod.stores : [];
        const defStore = stores.find((s) => s.is_default) || stores[0];
        setPickupStoreId(defStore ? String(defStore.store_id ?? defStore.id ?? '') : '');
    }, [activeMethod]);

    if (!isVisible || !order) return null;

    const isBusy = busy || externalSubmitting;
    const isManual = activeMethod?.booking_mode === 'manual';
    const codDue = order.cod ?? order.due ?? order.total ?? 0;
    const customerName = order.name || order.customer_name || '';
    const customerPhone = order.phone || order.customer_phone || '';
    const stores = Array.isArray(activeMethod?.stores) ? activeMethod.stores : [];
    // Stale-page defence (the server refuses too): an order that is no
    // longer Ready to Ship / Processing, or already carries a booking/CN,
    // must never be bookable a second time from this modal.
    const alreadySent =
        (order.status && order.status !== 'Processing' && order.status !== 'Ready to Ship') ||
        order.booking_status === 'booked' ||
        Boolean(order.tracking_id || order.consignment_id);

    const handleSend = () => {
        if (!activeMethod || isBusy || alreadySent) return;
        if (isManual && !manualCn.trim()) return;
        if (typeof onConfirm === 'function') {
            onConfirm(activeMethod.id, {
                method_id: activeMethod.id,
                pickup_store_id: pickupStoreId || undefined,
                tracking_id: isManual ? manualCn.trim() : undefined,
            });
            return;
        }
        setBusy(true);
        router.post(
            `/delivery/${order.id}/send`,
            {
                method_id: activeMethod.id,
                pickup_store_id: pickupStoreId || null,
                tracking_id: isManual ? manualCn.trim() : null,
                method_label: activeMethod.label || activeMethod.name,
                invoice: order.invoice,
            },
            {
                preserveScroll: true,
                onFinish: () => {
                    setBusy(false);
                    onClose?.();
                },
            },
        );
    };

    return (
        <div className="overlay" onClick={onClose} role="presentation">
            <div
                className="modal ord-courier-modal"
                role="dialog"
                aria-modal="true"
                aria-labelledby="ord-courier-modal-title"
                onClick={(e) => e.stopPropagation()}
            >
                <div className="ord-modal-head">
                    <div className="ord-modal-title-wrap">
                        <span className="ord-modal-ic" aria-hidden="true">
                            <Truck size={18} strokeWidth={2} />
                        </span>
                        <div>
                            <h3 id="ord-courier-modal-title" className="ord-modal-title">
                                {t('Send to Courier')}
                            </h3>
                            <p className="ord-modal-sub sn-mono">
                                {order.invoice} · {customerName} · {toLocaleDigits(customerPhone)}
                            </p>
                        </div>
                    </div>
                    <button
                        type="button"
                        className="ord-icon-x"
                        onClick={onClose}
                        aria-label={t('Close')}
                    >
                        <X size={16} />
                    </button>
                </div>

                <div className="ord-courier-summary">
                    <div>
                        <span className="ord-cs-lbl">{t('Delivery address')}</span>
                        <span className="ord-cs-val">{order.address || '—'}</span>
                    </div>
                    <div className="ord-cs-cod">
                        <span className="ord-cs-lbl">{t('COD to collect')}</span>
                        <span className="ord-cs-amt sn-num">{tk(codDue)}</span>
                    </div>
                </div>

                {suggestedReason && (
                    <div className="ord-banner-info">
                        <Sparkles size={15} style={{ flexShrink: 0 }} aria-hidden="true" />
                        <span>{t(suggestedReason)}</span>
                    </div>
                )}

                {methodList.length > 0 ? (
                    <div className="ord-courier-list" role="radiogroup" aria-label={t('Choose courier')}>
                        {methodList.map((m) => {
                            const active = String(activeMethod?.id) === String(m.id);
                            const isSug = suggestedId && String(m.id) === String(suggestedId);
                            const charge = m.charge !== undefined && m.charge !== null ? Number(m.charge) : null;
                            return (
                                <button
                                    key={m.id}
                                    type="button"
                                    role="radio"
                                    aria-checked={active}
                                    className={`ord-courier-opt ${active ? 'is-sel' : ''}`}
                                    onClick={() => setSelectedId(String(m.id))}
                                >
                                    <span className="ord-courier-radio" aria-hidden="true">
                                        {active && <span className="ord-courier-dot" />}
                                    </span>
                                    {/* Type first: a seller may name a connection anything (shop name, Bangla), and Order Show used to send only `type` - the label alone fell back to a monogram, no logo. */}
                                    <CourierChip name={m.courier_type || m.type || m.label || m.name} compact showLabel={false} />
                                    <span className="ord-courier-body">
                                        <span className="ord-courier-name">
                                            {m.label || m.name}
                                            {isSug && (
                                                <span className="ord-mini-tag">{t('Suggested')}</span>
                                            )}
                                            {!isSug && m.is_default && (
                                                <span className="ord-mini-tag">{t('Default')}</span>
                                            )}
                                        </span>
                                        <span className="ord-courier-meta">
                                            {m.booking_mode === 'manual' ? t('Manual CN entry') : t('Automatic API booking')}
                                            {charge !== null && Number.isFinite(charge) ? ` · ${tk(charge)}` : ''}
                                        </span>
                                    </span>
                                    {active && (
                                        <CheckCircle2 size={17} className="ord-courier-chk" aria-hidden="true" />
                                    )}
                                </button>
                            );
                        })}
                    </div>
                ) : (
                    <div className="ord-empty-inline">
                        <p>{t('No courier is connected yet. Connect Pathao, Steadfast, Paperfly, or Carrybee in Delivery Settings to book parcels.')}</p>
                        <Link href="/settings?group=courier" className="sn-btn sn-btn-pri sn-btn-sm">
                            {t('Open Courier Settings')}
                        </Link>
                    </div>
                )}

                {stores.length > 1 && (
                    <div className="ord-field" style={{ marginTop: 12 }}>
                        <label htmlFor="ord-pickup-store">{t('Pickup Store')}</label>
                        <select
                            id="ord-pickup-store"
                            className="sn-select"
                            value={pickupStoreId}
                            onChange={(e) => setPickupStoreId(e.target.value)}
                        >
                            {stores.map((s) => (
                                <option key={s.id ?? s.store_id} value={String(s.store_id ?? s.id)}>
                                    {s.name}
                                </option>
                            ))}
                        </select>
                    </div>
                )}

                {isManual && (
                    <div className="ord-field" style={{ marginTop: 12 }}>
                        <label htmlFor="ord-manual-cn">{t('Consignment / Tracking ID')} *</label>
                        <input
                            id="ord-manual-cn"
                            className="sn-input sn-mono"
                            value={manualCn}
                            onChange={(e) => setManualCn(e.target.value)}
                            placeholder={t('Enter courier CN number...')}
                        />
                    </div>
                )}

                {unconnectedList.length > 0 && (
                    <div className="ord-unconnected">
                        <span className="ord-unconnected-lbl">{t('Not connected yet')}:</span>
                        <div className="ord-unconnected-list">
                            {unconnectedList.map((u) => (
                                <Link
                                    key={u.type}
                                    href="/settings?group=courier"
                                    className="ord-unconnected-link"
                                    onClick={onClose}
                                >
                                    <span>{u.label}</span>
                                    <ExternalLink size={11} aria-hidden="true" />
                                </Link>
                            ))}
                        </div>
                    </div>
                )}

                {order.booking_status === 'failed' && (order.booking_error || order.last_error) && (
                    <div className="ord-err-box" role="alert">
                        <AlertTriangle size={15} style={{ flexShrink: 0, marginTop: 1 }} aria-hidden="true" />
                        <span>
                            <strong>{t('Last error')}:</strong> {order.booking_error || order.last_error}
                        </span>
                    </div>
                )}

                {alreadySent && (
                    <div className="ord-err-box" role="alert">
                        <AlertTriangle size={15} style={{ flexShrink: 0, marginTop: 1 }} aria-hidden="true" />
                        <span>{t('This order has already been sent to a courier - it cannot be sent again.')}</span>
                    </div>
                )}

                <div className="ord-modal-foot">
                    <button type="button" className="sn-btn" onClick={onClose} disabled={isBusy}>
                        {t('Cancel')}
                    </button>
                    <button
                        type="button"
                        className="sn-btn sn-btn-pri"
                        disabled={!activeMethod || isBusy || alreadySent || (isManual && !manualCn.trim())}
                        onClick={handleSend}
                        data-testid="send-courier-submit"
                    >
                        <Send size={14} strokeWidth={2} aria-hidden="true" />
                        <span>{isBusy ? t('Sending...') : t('Send to Courier')}</span>
                    </button>
                </div>
            </div>
        </div>
    );
}
