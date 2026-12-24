import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import { ArrowLeft, Printer, Sliders } from 'lucide-react';
import { t } from '@/lib/i18n';
import { tk, toLocaleDigits } from '@/lib/money';
import { fmtDate } from './shared';

const SIZES = [
    ['a4', 'A4'],
    ['a5', 'A5'],
    ['t80', 'Thermal 80mm'],
];

export default function Voucher({
    purchase = { id: '', date: '', supplier: {}, items: [], payments: [], total: 0, paid: 0, due: 0, payment_status: 'unpaid' },
    shop = {},
    template = 'a4',
    templateOptions = {},
}) {
    const [size, setSize] = useState(SIZES.some(([k]) => k === template) ? template : 'a4');
    const footerNote = String(templateOptions?.footerNote || '').trim();
    const showSku = templateOptions?.showSku !== false;
    const showPhone = templateOptions?.showPhone !== false;

    const payStatus = purchase.payment_status
        || (Number(purchase.due) <= 0.005 ? 'full_paid' : Number(purchase.paid) > 0.005 ? 'partially_paid' : 'unpaid');

    const statusBadge = payStatus === 'full_paid'
        ? { label: t('FULL PAID'), bg: '#dcfce7', color: '#15803d', border: '#86efac' }
        : payStatus === 'partially_paid'
            ? { label: t('PARTIALLY PAID'), bg: '#fef3c7', color: '#b45309', border: '#fcd34d' }
            : { label: t('UNPAID'), bg: '#ffe4e6', color: '#be123c', border: '#fda4af' };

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
                    <Link href="/settings?group=templates" className="sn-btn sm">
                        <Sliders size={13} aria-hidden="true" />
                        <span>{t('Customize Template')}</span>
                    </Link>
                    <button type="button" className="sn-btn sn-btn-pri" onClick={() => window.print()}>
                        <Printer size={14} aria-hidden="true" />
                        <span>{t('Print / Save PDF')}</span>
                    </button>
                </div>
            </div>

            <div className={`invoice-sheet sz-${size}`} style={{ background: '#ffffff', color: '#111827', borderTop: '4px solid #411550' }}>
                <div className="inv-head">
                    <div>
                        <div style={{ fontSize: 22, fontWeight: 800, color: '#411550' }}>{shop.name}</div>
                        {shop.address && <div className="sm mut">{shop.address}</div>}
                        {showPhone && shop.mobile && <div className="sm mut sn-num">{shop.mobile}</div>}
                    </div>
                    <div style={{ textAlign: 'right' }}>
                        <div style={{ fontSize: 17, fontWeight: 800, letterSpacing: '.08em', color: '#111827' }}>{t('PURCHASE INVOICE')}</div>
                        <div className="sm sn-num" style={{ fontWeight: 700, marginTop: 2 }}>#{toLocaleDigits(purchase.id)}</div>
                        <div className="sm mut">{fmtDate(purchase.date)}</div>
                        <div style={{ marginTop: 6 }}>
                            <span
                                style={{
                                    display: 'inline-block',
                                    padding: '2px 9px',
                                    borderRadius: 999,
                                    fontSize: 10.5,
                                    fontWeight: 800,
                                    letterSpacing: '.04em',
                                    background: statusBadge.bg,
                                    color: statusBadge.color,
                                    border: `1px solid ${statusBadge.border}`,
                                }}
                            >
                                {statusBadge.label}
                            </span>
                        </div>
                    </div>
                </div>

                <div className="inv-sec" style={{ background: '#faf8fc', border: '1px solid #ede9f2', borderRadius: 8, padding: '10px 12px' }}>
                    <div style={{ fontSize: 10, fontWeight: 700, textTransform: 'uppercase', letterSpacing: '.06em', color: '#6b7280' }}>{t('Supplier Information')}</div>
                    <div style={{ fontWeight: 700, fontSize: 14, color: '#111827', marginTop: 2 }}>{purchase.supplier?.name || '-'}</div>
                    {purchase.supplier?.phone && <div className="sm sn-num" style={{ color: '#374151' }}>{purchase.supplier.phone}</div>}
                    {purchase.supplier?.address && <div className="sm" style={{ color: '#4b5563' }}>{purchase.supplier.address}</div>}
                </div>

                <table className="tbl">
                    <thead>
                        <tr>
                            <th>{t('Product')}</th>
                            <th>{t('Qty')}</th>
                            <th>{t('Unit Cost')}</th>
                            <th style={{ textAlign: 'right' }}>{t('Total')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {(purchase.items || []).map((i, ix) => {
                            const hasOrdered = typeof i.ordered === 'number';
                            const qty = hasOrdered ? i.ordered : i.received;
                            const isPartial = hasOrdered && typeof i.received === 'number' && i.received < i.ordered;
                            return (
                                <tr key={ix}>
                                    <td>
                                        <span style={{ fontWeight: 600 }}>{i.product}</span>
                                        {showSku && i.sku ? <span className="sm mut"> ({i.sku})</span> : null}
                                    </td>
                                    <td className="sn-num">
                                        {toLocaleDigits(qty)}
                                        {isPartial && (
                                            <span className="sm mut"> ({t('received')}: {toLocaleDigits(i.received)})</span>
                                        )}
                                    </td>
                                    <td className="sn-num">{tk(i.unit_cost)}</td>
                                    <td className="sn-num" style={{ textAlign: 'right', fontWeight: 600 }}>{tk(i.line_total)}</td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>

                <div style={{ display: 'flex', justifyContent: 'flex-end', marginTop: 14 }}>
                    <div style={{ minWidth: 230, border: '1px solid #e5e7eb', borderRadius: 8, padding: '10px 12px', background: '#ffffff' }}>
                        <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: 12.5, padding: '3px 0' }}>
                            <span style={{ color: '#4b5563' }}>{t('Total Bill')}</span>
                            <strong className="sn-num">{tk(purchase.total)}</strong>
                        </div>
                        <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: 12.5, padding: '3px 0', color: '#15803d' }}>
                            <span>{t('Total Paid')}</span>
                            <strong className="sn-num">{tk(purchase.paid)}</strong>
                        </div>
                        <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: 14, padding: '6px 0 2px', marginTop: 4, borderTop: '1px solid #e5e7eb', color: Number(purchase.due) > 0.005 ? '#be123c' : '#111827' }}>
                            <span style={{ fontWeight: 700 }}>{t('Remaining Due')}</span>
                            <strong className="sn-num">{tk(purchase.due)}</strong>
                        </div>
                    </div>
                </div>

                {Array.isArray(purchase.payments) && purchase.payments.length > 0 && (
                    <div style={{ marginTop: 16 }}>
                        <div style={{ fontSize: 11, fontWeight: 700, textTransform: 'uppercase', letterSpacing: '.05em', color: '#4b5563', marginBottom: 6 }}>
                            {t('Payment History')}
                        </div>
                        <table className="tbl">
                            <thead>
                                <tr>
                                    <th>{t('Date')}</th>
                                    <th>{t('Account')}</th>
                                    <th>{t('Note')}</th>
                                    <th style={{ textAlign: 'right' }}>{t('Amount')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {purchase.payments.map((p, idx) => (
                                    <tr key={p.id || idx}>
                                        <td className="sn-num">{fmtDate(p.date)}</td>
                                        <td>{p.account}</td>
                                        <td className="sm mut">{p.note || '-'}</td>
                                        <td className="sn-num" style={{ textAlign: 'right', fontWeight: 700, color: '#15803d' }}>{tk(p.amount)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: 24, marginTop: 32, paddingTop: 12 }}>
                    <div style={{ borderTop: '1px dashed #9ca3af', paddingTop: 6, fontSize: 11, color: '#6b7280', textAlign: 'center' }}>
                        {t('Prepared By')}
                    </div>
                    <div style={{ borderTop: '1px dashed #9ca3af', paddingTop: 6, fontSize: 11, color: '#6b7280', textAlign: 'center' }}>
                        {t('Supplier / Authorized Signature')}
                    </div>
                </div>

                {footerNote && (
                    <div className="sm mut" style={{ marginTop: 14, textAlign: 'center', borderTop: '1px solid #f3f4f6', paddingTop: 8 }}>
                        {footerNote}
                    </div>
                )}
            </div>
        </div>
    );
}
