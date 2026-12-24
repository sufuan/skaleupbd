import { useState } from 'react';
import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, Printer } from 'lucide-react';
import Barcode128 from '@/Components/Barcode128';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { fmt, fmtInt } from './ui';
import { formatDeliveryAddress } from './orderHelpers';

const SLIP_SIZES = [
    { key: 'label100', label: 'Label 100×150mm', pageCss: '100mm 150mm; margin: 3mm;' },
    { key: '80mm', label: 'Thermal 80mm', pageCss: '80mm auto; margin: 3mm;' },
    { key: 'a5', label: 'A5', pageCss: 'A5 portrait; margin: 8mm;' },
    { key: 'a4', label: 'A4', pageCss: 'A4 portrait; margin: 12mm;' },
];

export default function PackingSlip({ order = {}, shop = {}, template = 'label', doc = 'sticker', templateOptions = {} }) {
    const showItems = templateOptions?.showItems !== false;
    const showCod = templateOptions?.showCod !== false;
    const showPhone = templateOptions?.showPhone !== false;
    const footerNote = String(templateOptions?.footerNote || '').trim();
    const initialSize = template === 'a4' ? 'a4' : template === 'a5' ? 'a5' : template === '80mm' ? '80mm' : 'label100';
    const [size, setSize] = useState(initialSize);
    const activePaper = SLIP_SIZES.find((p) => p.key === size) || SLIP_SIZES[0];
    const items = Array.isArray(order.items) ? order.items : [];
    const barcodeValue = order.tracking_id || order.invoice || 'INV-0000';
    const customerName = order.customer_name || order.name || '';
    const customerPhone = order.customer_phone || order.phone || '';
    const fullAddress = formatDeliveryAddress(order.address, order.district, order.area);
    const codAmount = Number.isFinite(Number(order.cod)) ? Number(order.cod) : 0;
    const docTitle = doc === 'shipping-label' ? t('Shipping Label') : t('Packing Slip');

    return (
        <div className="ordp-desk">
            <Head title={`${docTitle} ${order.invoice || ''}`} />
            <style>{`@media print { @page { size: ${activePaper.pageCss} } }`}</style>

            {/* Non-printable Toolbar */}
            <div className="ordp-toolbar no-print">
                <div className="ordp-toolbar-left">
                    <Link href="/delivery/ready" className="sn-btn sn-btn-sm">
                        <ArrowLeft size={14} aria-hidden="true" />
                        <span>{t('Ready to Ship')}</span>
                    </Link>
                    <strong className="sn-mono" style={{ fontSize: 13.5, color: 'var(--ink)' }}>
                        {docTitle} · {order.invoice}
                    </strong>
                </div>

                <div className="ordp-toolbar-right">
                    <div className="ordp-sizes" role="group" aria-label={t('Paper size')}>
                        {SLIP_SIZES.map((p) => (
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

            {/* Real Printable Shipping Label / Packing Slip */}
            <article className={`ordp-sheet sz-${size}`} data-testid="packing-slip-sheet">
                {/* Top Header: Shop + Courier */}
                <header
                    style={{
                        display: 'flex',
                        justifyContent: 'space-between',
                        alignItems: 'center',
                        gap: 10,
                        borderBottom: '2px solid #181020',
                        paddingBottom: 8,
                        marginBottom: 10,
                    }}
                >
                    <div>
                        <div style={{ fontSize: 15, fontWeight: 800, color: '#411550' }}>
                            {shop.name || 'Scalenow Bd'}
                        </div>
                        {showPhone && shop.mobile && (
                            <div className="sn-mono" style={{ fontSize: 11, color: '#4B4453' }}>
                                {toLocaleDigits(shop.mobile)}
                            </div>
                        )}
                    </div>
                    <div style={{ textAlign: 'right' }}>
                        <div
                            style={{
                                display: 'inline-block',
                                padding: '3px 9px',
                                background: '#181020',
                                color: '#fff',
                                borderRadius: 4,
                                fontSize: 11,
                                fontWeight: 800,
                                letterSpacing: '0.06em',
                                textTransform: 'uppercase',
                            }}
                        >
                            {order.courier || t('Standard')}
                        </div>
                        <div className="sn-mono" style={{ fontSize: 11, color: '#5A5263', marginTop: 3 }}>
                            {order.invoice}
                        </div>
                    </div>
                </header>

                {/* Scannable Code 128 Barcode */}
                <div
                    style={{
                        display: 'flex',
                        flexDirection: 'column',
                        alignItems: 'center',
                        padding: '8px 6px',
                        border: '1px solid #E5E1EA',
                        borderRadius: 6,
                        marginBottom: 10,
                        background: '#fff',
                    }}
                >
                    <Barcode128 value={barcodeValue} height={44} />
                    <div className="sn-mono" style={{ fontSize: 12, fontWeight: 800, letterSpacing: '0.08em', marginTop: 4, color: '#181020' }}>
                        {barcodeValue}
                    </div>
                    {order.consignment_id && (
                        <div className="sn-mono" style={{ fontSize: 10.5, color: '#5A5263', marginTop: 2 }}>
                            CN #{order.consignment_id}
                        </div>
                    )}
                </div>

                {/* Recipient Block */}
                <section
                    style={{
                        padding: '10px 12px',
                        border: '1.5px solid #181020',
                        borderRadius: 6,
                        marginBottom: 10,
                    }}
                >
                    <div style={{ fontSize: 10, fontWeight: 800, textTransform: 'uppercase', letterSpacing: '0.08em', color: '#6F6878' }}>
                        {t('Deliver To')}
                    </div>
                    <div style={{ fontSize: 15, fontWeight: 800, color: '#181020', marginTop: 2 }}>
                        {customerName}
                    </div>
                    {customerPhone && (
                        <div className="sn-mono" style={{ fontSize: 14, fontWeight: 800, color: '#411550', marginTop: 2 }}>
                            {toLocaleDigits(customerPhone)}
                        </div>
                    )}
                    <div style={{ fontSize: 12.5, color: '#181020', marginTop: 4, lineHeight: 1.4 }}>
                        {fullAddress || '—'}
                    </div>
                </section>

                {/* COD Amount Highlight */}
                {showCod && (
                    <div
                        style={{
                            display: 'flex',
                            justifyContent: 'space-between',
                            alignItems: 'center',
                            padding: '9px 12px',
                            background: codAmount > 0 ? '#181020' : '#ECFDF5',
                            color: codAmount > 0 ? '#fff' : '#065F46',
                            borderRadius: 6,
                            marginBottom: 10,
                        }}
                    >
                        <span style={{ fontSize: 11.5, fontWeight: 700, textTransform: 'uppercase', letterSpacing: '0.06em' }}>
                            {codAmount > 0 ? t('Cash on Delivery (COD)') : t('Prepaid: Do Not Collect')}
                        </span>
                        <strong className="sn-num" style={{ fontSize: 17, fontWeight: 800 }}>
                            {fmt(codAmount)}
                        </strong>
                    </div>
                )}

                {/* Packing Items Checklist */}
                {showItems && (
                    <>
                        <div style={{ fontSize: 10, fontWeight: 800, textTransform: 'uppercase', letterSpacing: '0.08em', color: '#6F6878', marginBottom: 4 }}>
                            {t('Items to Pack')} ({fmtInt(items.reduce((s, i) => s + (Number(i.qty) || 1), 0))})
                        </div>
                        <table className="ordp-tbl">
                            <thead>
                                <tr>
                                    <th>{t('Item')}</th>
                                    <th style={{ textAlign: 'right', width: 44 }}>{t('Qty')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {items.map((it, idx) => (
                                    <tr key={idx}>
                                        <td style={{ fontWeight: 600 }}>{it.name}</td>
                                        <td style={{ textAlign: 'right', fontWeight: 800 }} className="sn-num">
                                            ×{fmtInt(it.qty || 1)}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </>
                )}

                {order.delivery_note && (
                    <div style={{ marginTop: 10, padding: '7px 9px', border: '1px dashed #6F6878', borderRadius: 5, fontSize: 11.5, color: '#181020' }}>
                        <strong>{t('Rider Note')}:</strong> {order.delivery_note}
                    </div>
                )}

                {(shop.address || footerNote) && (
                    <footer style={{ marginTop: 10, paddingTop: 8, borderTop: '1px solid #E5E1EA', fontSize: 10, color: '#6F6878' }}>
                        {shop.address && (
                            <div><strong>{t('Return Address')}:</strong> {shop.name}, {shop.address}</div>
                        )}
                        {footerNote && <div style={{ marginTop: 3 }}>{footerNote}</div>}
                    </footer>
                )}
            </article>
        </div>
    );
}
