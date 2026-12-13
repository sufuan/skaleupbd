import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import { fmt } from './ui';
import { t } from '@/lib/i18n';
import Barcode128 from '@/Components/Barcode128';

// Paper sizes (print fix, owner 2026-12-10): the slip follows the
// shop's printer - A4/A5, the common 100x150mm courier label, or an
// 80mm thermal roll - via named @page rules (see skaleup.css). The
// Settings default arrives as `template` and can be changed here
// right before printing.
const SIZES = [
    ['a4', 'A4'],
    ['a5', 'A5'],
    ['label', 'Label 100×150'],
    ['t80', 'Thermal 80mm'],
];

/** Print pattern of the invoice page (§5.3): courier, CN with a real
 *  Code 128 barcode, COD amount, customer block and the parcel's items. */
export default function PackingSlip({ order, shop, template, doc = 'sticker' }) {
    const code = String(order.consignment_id || order.tracking_id || order.invoice);
    const [size, setSize] = useState(SIZES.some(([k]) => k === template) ? template : 'a4');

    return (
        <div className="slip-page">
            <Head title={`${t('Packing Slip')} - ${order.invoice}`} />
            <div className="no-print flex" style={{ marginBottom: 16, alignItems: 'center', flexWrap: 'wrap', gap: 8 }}>
                <Link href="/delivery/ready" className="btn">← {t('Back')}</Link>
                <span className="spacer" />
                <span className="sm mut">{t('Paper size')}</span>
                {SIZES.map(([k, label]) => (
                    <button key={k} type="button" className={`btn ${size === k ? 'pri' : ''}`} onClick={() => setSize(k)}>{label}</button>
                ))}
                <button className="btn pri" onClick={() => window.print()}>{t('Print / Save as PDF')}</button>
            </div>
            <div className={`slip-sheet sz-${size}`}>
                <div className="inv-head">
                    <div>
                        <div style={{ fontSize: 20, fontWeight: 800, color: 'var(--acc)' }}>{shop.name}</div>
                        <div className="sm mut">{shop.address}</div>
                        <div className="sm mut">{shop.mobile}</div>
                    </div>
                    <div style={{ textAlign: 'right' }}>
                        <div style={{ fontSize: 17, fontWeight: 800, letterSpacing: '.12em' }}>{t(doc === 'shipping-label' ? 'SHIPPING LABEL' : 'PACKING SLIP')}</div>
                        <div className="sm">{order.invoice}</div>
                    </div>
                </div>

                <div className="sm mut">{t('Courier')}</div>
                <div className="b" style={{ fontSize: 18 }}>{order.courier || '-'}</div>
                <div style={{ marginTop: 8 }}>
                    <Barcode128 value={code} />
                </div>
                <div className="slip-cn">{code}</div>

                <div className="grid2" style={{ marginTop: 18 }}>
                    <div>
                        <div className="sm mut">{t('Deliver To')}</div>
                        <div className="b" style={{ fontSize: 16 }}>{order.customer_name}</div>
                        <div>{order.customer_phone}</div>
                        {/* Woo addresses often already carry thana/jela in
                            the text - appending area/district again printed
                            the address twice on the sticker. */}
                        <div className="sm">{[order.address, order.area, order.district].filter((part, i, all) => part && !all.slice(0, i).some((prev) => prev && prev.toLowerCase().includes(String(part).toLowerCase()))).join(', ')}</div>
                        {order.delivery_note && <div className="sm mut" style={{ marginTop: 6 }}>{order.delivery_note}</div>}
                    </div>
                    <div style={{ textAlign: 'right' }}>
                        <div className="sm mut">{t('Cash on Delivery')}</div>
                        <div className="slip-cod">{fmt(order.cod)}</div>
                    </div>
                </div>

                <table className="tbl" style={{ marginTop: 18 }}>
                    <thead><tr><th>{t('Item')}</th><th style={{ textAlign: 'right' }}>{t('Qty')}</th></tr></thead>
                    <tbody>
                        {order.items.map((i, idx) => <tr key={idx}><td>{i.name}</td><td style={{ textAlign: 'right' }}>{i.qty}</td></tr>)}
                    </tbody>
                </table>
            </div>
        </div>
    );
}
