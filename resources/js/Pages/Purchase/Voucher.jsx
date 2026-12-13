import { t } from '@/lib/i18n';
import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';

// Purchase Voucher print page (Settings -> Templates -> Purchase
// Voucher picks the default paper size; it can still be switched here
// right before printing, same pattern as the invoice page).
const SIZES = [
    ['a4', 'A4'],
    ['a5', 'A5'],
    ['t80', 'Thermal 80mm'],
];
const fmt = (n) => `৳${Number(n || 0).toLocaleString('en-IN')}`;

export default function Voucher({ purchase, shop, template }) {
    const [size, setSize] = useState(SIZES.some(([k]) => k === template) ? template : 'a4');
    return (
        <div className="invoice-page">
            <Head title={`${t('Purchase Voucher')} #${purchase.id}`} />
            <div className="no-print flex" style={{ marginBottom: 16, alignItems: 'center', flexWrap: 'wrap', gap: 8 }}>
                <Link href={`/purchases/${purchase.id}`} className="btn">← {t('Back to Purchase')}</Link>
                <span className="spacer" />
                <span className="sm mut">{t('Paper size')}</span>
                {SIZES.map(([k, label]) => (
                    <button key={k} type="button" className={`btn ${size === k ? 'pri' : ''}`} onClick={() => setSize(k)}>{label}</button>
                ))}
                <button className="btn pri" onClick={() => window.print()}>{t('Print / Download')}</button>
            </div>
            <div className={`invoice-sheet sz-${size}`}>
                <div className="inv-head">
                    <div>
                        <div style={{ fontSize: 22, fontWeight: 800, color: 'var(--acc)' }}>{shop.name}</div>
                        <div className="sm mut">{shop.address}</div>
                        <div className="sm mut">{shop.mobile}</div>
                    </div>
                    <div style={{ textAlign: 'right' }}>
                        <div style={{ fontSize: 20, fontWeight: 800, letterSpacing: '.12em' }}>{t('PURCHASE VOUCHER')}</div>
                        <div className="sm">#{purchase.id}</div>
                        <div className="sm mut">{purchase.date}</div>
                    </div>
                </div>
                <div className="inv-sec">
                    <div className="b sm">{t('Supplier')}</div>
                    <div>{purchase.supplier?.name || '-'}</div>
                    <div className="sm">{purchase.supplier?.phone || ''}</div>
                </div>
                <table className="tbl">
                    <thead><tr><th>{t('Product')}</th><th>{t('Qty')}</th><th>{t('Unit Cost')}</th><th>{t('Total')}</th></tr></thead>
                    <tbody>
                        {purchase.items.map((i, ix) => (
                            <tr key={ix}><td>{i.product}{i.sku ? ` (${i.sku})` : ''}</td><td>{i.received}</td><td>{fmt(i.unit_cost)}</td><td>{fmt(i.line_total)}</td></tr>
                        ))}
                    </tbody>
                </table>
                <div className="totals" style={{ maxWidth: 300, marginLeft: 'auto' }}>
                    <div className="kv big"><span>{t('Total')}</span><b>{fmt(purchase.total)}</b></div>
                    <div className="kv"><span>{t('Paid')}</span><b>{fmt(purchase.paid)}</b></div>
                    <div className="kv"><span>{t('Due')}</span><b>{fmt(purchase.due)}</b></div>
                </div>
            </div>
        </div>
    );
}
