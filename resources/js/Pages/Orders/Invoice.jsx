import { useState } from 'react';
import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, Printer } from 'lucide-react';
import Barcode128 from '@/Components/Barcode128';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { fmt, fmtInt } from './ui';
import { calcOrderTotals } from './orderHelpers';

const PAPER_SIZES = [
    { key: 'a4', label: 'A4', pageCss: 'A4 portrait; margin: 12mm;' },
    { key: 'a5', label: 'A5', pageCss: 'A5 portrait; margin: 8mm;' },
    { key: 'label', label: 'Label 4.5×3.5"', pageCss: '115mm 89mm; margin: 4mm;' },
    { key: '80mm', label: 'Thermal 80mm', pageCss: '80mm auto; margin: 3mm;' },
    { key: '58mm', label: 'Thermal 58mm', pageCss: '58mm auto; margin: 2mm;' },
];

export default function Invoice({ order = {}, business = {}, template = 'a4', showSku = true, templateOptions = {} }) {
    const showLogo = templateOptions?.showLogo !== false;
    const showPhone = templateOptions?.showPhone !== false;
    const showBarcode = templateOptions?.showBarcode !== false;
    const headerNote = String(templateOptions?.headerNote || '').trim();
    const footerNote = String(templateOptions?.footerNote || '').trim();
    const querySize = typeof window !== 'undefined'
        ? new URLSearchParams((window.__PREVIEW_URL__ || window.location.search || '').split('?')[1] || '').get('size')
        : null;
    const requestedSize = querySize || template;
    const initialSize = PAPER_SIZES.some((p) => p.key === requestedSize) ? requestedSize : 'a4';
    const [size, setSize] = useState(initialSize);
    const activePaper = PAPER_SIZES.find((p) => p.key === size) || PAPER_SIZES[0];
    const isThermal = size === '80mm' || size === '58mm';

    const items = Array.isArray(order.items) ? order.items : [];
    const shipCharge = order.delivery_charge ?? order.shipping ?? 0;
    const calc = calcOrderTotals({
        items,
        shipping: shipCharge,
        discount: order.discount,
        advance: order.advance,
    });

    const subtotal = Number.isFinite(Number(order.subtotal)) ? Number(order.subtotal) : calc.sub;
    const deliveryCharge = Number.isFinite(Number(shipCharge)) ? Number(shipCharge) : calc.shipping;
    const discount = Number.isFinite(Number(order.discount)) ? Number(order.discount) : calc.discount;
    const total = Number.isFinite(Number(order.total)) ? Number(order.total) : calc.grand;
    const advance = Number.isFinite(Number(order.advance)) ? Number(order.advance) : calc.advance;
    const parsedDue = Number(order.due);
    const due = order.due !== null && order.due !== undefined && order.due !== '' && Number.isFinite(parsedDue)
        ? parsedDue
        : Math.max(0, total - advance);

    return (
        <div className="ordp-desk">
            <Head title={`${t('Invoice')} ${order.invoice || ''}`} />
            <style>{`@media print { @page { size: ${activePaper.pageCss} } }`}</style>

            {/* Non-printable Toolbar */}
            <div className="ordp-toolbar no-print">
                <div className="ordp-toolbar-left">
                    <Link href={order.id ? `/orders/${order.id}` : '/orders'} className="sn-btn sn-btn-sm">
                        <ArrowLeft size={14} aria-hidden="true" />
                        <span>{t('Back to Order')}</span>
                    </Link>
                    <strong className="sn-mono" style={{ fontSize: 13.5, color: 'var(--ink)' }}>
                        {t('Invoice')} · {order.invoice}
                    </strong>
                </div>

                <div className="ordp-toolbar-right">
                    <div className="ordp-sizes" role="group" aria-label={t('Paper size')}>
                        {PAPER_SIZES.map((p) => (
                            <button
                                key={p.key}
                                type="button"
                                className={`ordp-size-btn ${size === p.key ? 'is-on' : ''}`}
                                onClick={() => setSize(p.key)}
                            >
                                {p.label}
                            </button>
                        ))}
                    </div>
                    <button type="button" className="sn-btn sn-btn-pri sn-btn-sm" onClick={() => window.print()}>
                        <Printer size={14} aria-hidden="true" />
                        <span>{t('Print')}</span>
                    </button>
                </div>
            </div>

            {/* Real Printable Paper Sheet */}
            <article className={`ordp-sheet sz-${size}`} data-testid="invoice-sheet">
                <header
                    style={{
                        display: 'flex',
                        justifyContent: 'space-between',
                        alignItems: 'flex-start',
                        gap: 12,
                        flexDirection: isThermal ? 'column' : 'row',
                        borderBottom: '2px solid #181020',
                        paddingBottom: 12,
                        marginBottom: 14,
                    }}
                >
                    <div>
                        {showLogo && business.logo && (
                            <img
                                src={business.logo}
                                alt={business.name || 'Shop Logo'}
                                style={{ maxHeight: isThermal ? 28 : 40, maxWidth: 140, objectFit: 'contain', marginBottom: 6, display: 'block' }}
                            />
                        )}
                        <div style={{ fontSize: isThermal ? 15 : 20, fontWeight: 800, color: '#411550', letterSpacing: '-0.02em' }}>
                            {business.name || 'Scalenow Bd'}
                        </div>
                        {business.address && (
                            <div style={{ fontSize: isThermal ? 10.5 : 12, color: '#4B4453', marginTop: 2 }}>
                                {business.address}
                            </div>
                        )}
                        {showPhone && business.mobile && (
                            <div className="sn-mono" style={{ fontSize: isThermal ? 10.5 : 12, color: '#4B4453', marginTop: 2 }}>
                                {t('Phone')}: {toLocaleDigits(business.mobile)}
                            </div>
                        )}
                        {headerNote && (
                            <div style={{ fontSize: isThermal ? 10 : 11, fontWeight: 600, color: '#411550', marginTop: 4 }}>
                                {headerNote}
                            </div>
                        )}
                    </div>

                    <div style={{ textAlign: isThermal ? 'left' : 'right' }}>
                        <div style={{ fontSize: isThermal ? 11 : 12, fontWeight: 800, textTransform: 'uppercase', letterSpacing: '0.08em', color: '#411550' }}>
                            {t('INVOICE')}
                        </div>
                        <div className="sn-mono" style={{ fontSize: isThermal ? 13 : 16, fontWeight: 800, color: '#181020', marginTop: 2 }}>
                            {order.invoice}
                        </div>
                        <div className="sn-num" style={{ fontSize: 11.5, color: '#5A5263', marginTop: 2 }}>
                            {toLocaleDigits(order.created || '')}
                            {order.created_time ? ` · ${toLocaleDigits(order.created_time)}` : ''}
                        </div>
                        {order.payment_method && (
                            <div style={{ fontSize: 11, color: '#5A5263', marginTop: 2 }}>
                                {t('Payment')}: <strong>{order.payment_method}</strong>
                            </div>
                        )}
                    </div>
                </header>

                {/* Bill To / Shipping Strip */}
                <section
                    style={{
                        display: 'grid',
                        gridTemplateColumns: isThermal ? '1fr' : '1fr auto',
                        gap: 10,
                        padding: '10px 12px',
                        background: '#F8F7FA',
                        border: '1px solid #E5E1EA',
                        borderRadius: 6,
                        marginBottom: 14,
                    }}
                >
                    <div>
                        <div style={{ fontSize: 10, fontWeight: 700, textTransform: 'uppercase', letterSpacing: '0.06em', color: '#6F6878' }}>
                            {t('Bill & Ship To')}
                        </div>
                        <div style={{ fontSize: 14, fontWeight: 700, color: '#181020', marginTop: 2 }}>
                            {order.name}
                        </div>
                        {order.phone && (
                            <div className="sn-mono" style={{ fontSize: 12.5, fontWeight: 600, color: '#181020', marginTop: 1 }}>
                                {toLocaleDigits(order.phone)}
                            </div>
                        )}
                        {order.address && (
                            <div style={{ fontSize: 12, color: '#4B4453', marginTop: 2, lineHeight: 1.4 }}>
                                {order.address}
                            </div>
                        )}
                    </div>
                    {(order.courier_name || order.tracking_id) && (
                        <div style={{ textAlign: isThermal ? 'left' : 'right' }}>
                            <div style={{ fontSize: 10, fontWeight: 700, textTransform: 'uppercase', letterSpacing: '0.06em', color: '#6F6878' }}>
                                {t('Courier')}
                            </div>
                            <div style={{ fontSize: 12.5, fontWeight: 700, color: '#181020', marginTop: 2 }}>
                                {order.courier_name || '—'}
                            </div>
                            {order.tracking_id && (
                                <div className="sn-mono" style={{ fontSize: 11.5, color: '#411550', marginTop: 2 }}>
                                    {order.tracking_id}
                                </div>
                            )}
                        </div>
                    )}
                </section>

                {/* Line Items Table */}
                <table className="ordp-tbl">
                    <thead>
                        <tr>
                            <th>{t('Item')}</th>
                            <th style={{ textAlign: 'center', width: 46 }}>{t('Qty')}</th>
                            {!isThermal && <th style={{ textAlign: 'right', width: 78 }}>{t('Unit')}</th>}
                            <th style={{ textAlign: 'right', width: 82 }}>{t('Total')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {items.map((it, idx) => {
                            const qty = Number(it.qty || 1);
                            const price = Number(it.price || 0);
                            return (
                                <tr key={it.id || idx}>
                                    <td>
                                        <div style={{ fontWeight: 600, color: '#181020' }}>
                                            {it.name}
                                            {it.variant_name ? ` (${it.variant_name})` : ''}
                                        </div>
                                        {showSku && it.sku && (
                                            <div className="sn-mono" style={{ fontSize: 10, color: '#6F6878' }}>
                                                {it.sku}
                                            </div>
                                        )}
                                    </td>
                                    <td style={{ textAlign: 'center' }} className="sn-num">{fmtInt(qty)}</td>
                                    {!isThermal && (
                                        <td style={{ textAlign: 'right' }} className="sn-num">{fmt(price)}</td>
                                    )}
                                    <td style={{ textAlign: 'right', fontWeight: 700 }} className="sn-num">
                                        {fmt(qty * price)}
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>

                {/* Totals Block */}
                <div style={{ display: 'flex', justifyContent: 'flex-end', marginTop: 14 }}>
                    <div style={{ width: isThermal ? '100%' : 240, display: 'flex', flexDirection: 'column', gap: 5, fontSize: 12.5 }}>
                        <div style={{ display: 'flex', justifyContent: 'space-between' }}>
                            <span style={{ color: '#5A5263' }}>{t('Subtotal')}</span>
                            <span className="sn-num">{fmt(subtotal)}</span>
                        </div>
                        <div style={{ display: 'flex', justifyContent: 'space-between' }}>
                            <span style={{ color: '#5A5263' }}>{t('Delivery Charge')}</span>
                            <span className="sn-num">{fmt(deliveryCharge)}</span>
                        </div>
                        {discount > 0 && (
                            <div style={{ display: 'flex', justifyContent: 'space-between' }}>
                                <span style={{ color: '#5A5263' }}>{t('Discount')}</span>
                                <span className="sn-num">-{fmt(discount)}</span>
                            </div>
                        )}
                        <div style={{ display: 'flex', justifyContent: 'space-between', borderTop: '1.5px solid #181020', paddingTop: 6, marginTop: 2, fontWeight: 800, fontSize: 14 }}>
                            <span>{t('Grand Total')}</span>
                            <span className="sn-num">{fmt(total)}</span>
                        </div>
                        {Array.isArray(order.payments) && order.payments.length > 0 && (
                            <div style={{ borderTop: '1px dashed #D0C7D9', paddingTop: 5, marginTop: 2, display: 'flex', flexDirection: 'column', gap: 3 }}>
                                {order.payments.map((p, idx) => (
                                    <div key={`${p.method}-${idx}`} style={{ display: 'flex', justifyContent: 'space-between', fontSize: 11.5, color: '#059669' }}>
                                        <span>
                                            {t(p.method)}
                                            {p.reference ? ` (${p.reference})` : ''}
                                        </span>
                                        <span className="sn-num">{fmt(p.amount)}</span>
                                    </div>
                                ))}
                            </div>
                        )}
                        {(!Array.isArray(order.payments) || order.payments.length === 0) && advance > 0 && (
                            <div style={{ display: 'flex', justifyContent: 'space-between', color: '#059669', fontWeight: 600 }}>
                                <span>{t('Advance Paid')}</span>
                                <span className="sn-num">-{fmt(advance)}</span>
                            </div>
                        )}
                        {Number(order.paid) > 0 && (!Array.isArray(order.payments) || order.payments.length === 0) && advance === 0 && (
                            <div style={{ display: 'flex', justifyContent: 'space-between', color: '#059669', fontWeight: 600 }}>
                                <span>{t('Paid')}</span>
                                <span className="sn-num">{fmt(order.paid)}</span>
                            </div>
                        )}
                        <div
                            style={{
                                display: 'flex',
                                justifyContent: 'space-between',
                                background: due > 0 ? '#FEF3C7' : '#F3EDF7',
                                color: due > 0 ? '#92400E' : '#411550',
                                padding: '7px 10px',
                                borderRadius: 6,
                                fontWeight: 800,
                                fontSize: 14,
                                marginTop: 2,
                            }}
                        >
                            <span>{due > 0 ? (String(order.invoice || '').startsWith('POS-') ? t('Due Balance') : t('COD Due')) : t('Paid in Full')}</span>
                            <span className="sn-num">{fmt(due)}</span>
                        </div>
                    </div>
                </div>

                {order.note && (
                    <div style={{ marginTop: 14, padding: '8px 10px', border: '1px dashed #D0C7D9', borderRadius: 6, fontSize: 11.5, color: '#4B4453' }}>
                        <strong>{t('Note')}:</strong> {order.note}
                    </div>
                )}

                {showBarcode && order.invoice && (
                    <div
                        style={{
                            marginTop: 16,
                            display: 'flex',
                            flexDirection: 'column',
                            alignItems: 'center',
                            gap: 4,
                        }}
                    >
                        <Barcode128 value={order.invoice} height={isThermal ? 28 : 34} />
                        <span className="sn-mono" style={{ fontSize: 10, color: '#6F6878' }}>
                            {order.invoice}
                        </span>
                    </div>
                )}

                <footer
                    style={{
                        marginTop: 12,
                        paddingTop: 10,
                        borderTop: '1px solid #E5E1EA',
                        textAlign: 'center',
                        fontSize: 11,
                        color: '#6F6878',
                    }}
                >
                    {footerNote || (
                        <>
                            {t('Thank you for shopping with')} <strong>{business.name || 'Scalenow Bd'}</strong>.
                        </>
                    )}
                </footer>
            </article>
        </div>
    );
}
