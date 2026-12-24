import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import { ArrowLeft, Printer } from 'lucide-react';
import { t } from '@/lib/i18n';
import { tk, toLocaleDigits } from '@/lib/money';
import { fmtDate } from './shared';

const SIZES = [
    ['a4', 'A4'],
    ['a5', 'A5'],
    ['t80', 'Thermal 80mm'],
];

export default function Voucher({
    purchase = { id: '', date: '', supplier: {}, items: [], total: 0, paid: 0, due: 0 },
    shop = {},
    template = 'a4',
    templateOptions = {},
}) {
    const [size, setSize] = useState(SIZES.some(([k]) => k === template) ? template : 'a4');
    const footerNote = String(templateOptions?.footerNote || '').trim();

    return (
        <div className="invoice-page">
            <Head title={`${t('Purchase Voucher')} #${purchase.id}`} />
            <div className="no-print flex flex-wrap items-center justify-between gap-2 mb-4">
                <Link href={`/purchases/${purchase.id}`} className="sn-btn">
                    <ArrowLeft size={14} aria-hidden="true" />
                    <span>{t('Back to Purchase')}</span>
                </Link>
                <div className="flex flex-wrap items-center gap-2">
                    <span className="text-xs font-semibold" style={{ color: 'var(--mut)' }}>{t('Paper size')}</span>
                    {SIZES.map(([k, label]) => (
                        <button
                            key={k}
                            type="button"
                            className={`sn-btn sm ${size === k ? 'pri' : ''}`}
                            onClick={() => setSize(k)}
                        >
                            {t(label)}
                        </button>
                    ))}
                    <button type="button" className="sn-btn sn-btn-pri" onClick={() => window.print()}>
                        <Printer size={14} aria-hidden="true" />
                        <span>{t('Print / Download')}</span>
                    </button>
                </div>
            </div>

            <div className={`invoice-sheet sz-${size}`} style={{ background: '#ffffff', color: '#111827' }}>
                <div className="inv-head">
                    <div>
                        <div style={{ fontSize: 22, fontWeight: 800, color: '#411550' }}>{shop.name}</div>
                        <div className="sm mut">{shop.address}</div>
                        <div className="sm mut sn-num">{shop.mobile}</div>
                    </div>
                    <div style={{ textAlign: 'right' }}>
                        <div style={{ fontSize: 18, fontWeight: 800, letterSpacing: '.1em', color: '#111827' }}>{t('PURCHASE VOUCHER')}</div>
                        <div className="sm sn-num">#{toLocaleDigits(purchase.id)}</div>
                        <div className="sm mut">{fmtDate(purchase.date)}</div>
                    </div>
                </div>

                <div className="inv-sec">
                    <div className="b sm">{t('Supplier')}</div>
                    <div style={{ fontWeight: 700 }}>{purchase.supplier?.name || '—'}</div>
                    <div className="sm sn-num">{purchase.supplier?.phone || ''}</div>
                    {purchase.supplier?.address && <div className="sm">{purchase.supplier.address}</div>}
                </div>

                <table className="tbl">
                    <thead>
                        <tr>
                            <th>{t('Product')}</th>
                            <th>{t('Qty')}</th>
                            <th>{t('Unit Cost')}</th>
                            <th>{t('Total')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {(purchase.items || []).map((i, ix) => {
                            const hasOrdered = typeof i.ordered === 'number';
                            const qty = hasOrdered ? i.ordered : i.received;
                            const isPartial = hasOrdered && typeof i.received === 'number' && i.received < i.ordered;
                            return (
                                <tr key={ix}>
                                    <td>{i.product}{i.sku ? ` (${i.sku})` : ''}</td>
                                    <td className="sn-num">
                                        {toLocaleDigits(qty)}
                                        {isPartial && (
                                            <div className="sm mut" style={{ fontSize: 11, color: '#6b7280' }}>
                                                {t('Received')}: {toLocaleDigits(i.received)}
                                            </div>
                                        )}
                                    </td>
                                    <td className="sn-num">{tk(i.unit_cost)}</td>
                                    <td className="sn-num font-bold">{tk(i.line_total)}</td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>

                <div className="totals" style={{ maxWidth: 300, marginLeft: 'auto' }}>
                    <div className="kv big"><span>{t('Total')}</span><b className="sn-num">{tk(purchase.total)}</b></div>
                    <div className="kv"><span>{t('Paid')}</span><b className="sn-num">{tk(purchase.paid)}</b></div>
                    <div className="kv"><span>{t('Due')}</span><b className="sn-num">{tk(purchase.due)}</b></div>
                </div>
                {footerNote && (
                    <div style={{ marginTop: 16, paddingTop: 10, borderTop: '1px solid #e5e7eb', fontSize: 11.5, color: '#4b5563', textAlign: 'center' }}>
                        {footerNote}
                    </div>
                )}
            </div>
        </div>
    );
}
