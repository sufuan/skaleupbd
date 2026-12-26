import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import { ArrowLeft, Printer, Sliders } from 'lucide-react';
import { t } from '@/lib/i18n';
import { tk, toLocaleDigits } from '@/lib/money';
import { fmtDate } from './shared';

const SIZES = [
    ['a4', 'A4'],
    ['a5', 'A5'],
    ['t80', '80mm'],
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
        ? { label: t('FULL PAID'), bg: '#f0fdf4', color: '#15803d', border: '#bbf7d0', dot: '#16a34a' }
        : payStatus === 'partially_paid'
            ? { label: t('PARTIALLY PAID'), bg: '#fffbeb', color: '#b45309', border: '#fde68a', dot: '#f59e0b' }
            : { label: t('UNPAID'), bg: '#fff1f2', color: '#be123c', border: '#fecdd3', dot: '#e11d48' };

    return (
        <div className="invoice-page" style={{ background: '#fafafa', minHeight: '100vh', padding: '24px 16px' }}>
            <Head title={`${t('Purchase Voucher')} #${purchase.id}`} />

            {/* Crisp Floating shadcn Action Toolbar */}
            <div
                className="no-print"
                style={{
                    maxWidth: 820,
                    margin: '0 auto 18px',
                    padding: '10px 14px',
                    background: '#ffffff',
                    border: '1px solid #e4e4e7',
                    borderRadius: 12,
                    boxShadow: '0 1px 3px rgba(9,9,11,0.05)',
                    display: 'flex',
                    flexWrap: 'wrap',
                    alignItems: 'center',
                    justifyContent: 'space-between',
                    gap: 10,
                }}
            >
                <Link href={`/purchases/${purchase.id}`} className="sn-btn sm">
                    <ArrowLeft size={14} aria-hidden="true" />
                    <span>{t('Back to Purchase')}</span>
                </Link>

                <div className="flex flex-wrap items-center gap-2">
                    <div className="pur-sh-filter-pills" role="tablist" aria-label={t('Paper size')}>
                        {SIZES.map(([k, label]) => (
                            <button
                                key={k}
                                type="button"
                                className={`pur-sh-filter-pill ${size === k ? 'is-act' : ''}`}
                                onClick={() => setSize(k)}
                            >
                                {t(label)}
                            </button>
                        ))}
                    </div>

                    <Link href="/settings?group=calls&tab=templates" className="sn-btn sm">
                        <Sliders size={13} aria-hidden="true" />
                        <span>{t('Customize Template')}</span>
                    </Link>

                    <button
                        type="button"
                        className="sn-btn sn-btn-pri sm"
                        style={{ background: '#411550', borderColor: '#411550', color: '#ffffff' }}
                        onClick={() => window.print()}
                    >
                        <Printer size={14} aria-hidden="true" />
                        <span>{t('Print / Save PDF')}</span>
                    </button>
                </div>
            </div>

            {/* Publication-Grade Invoice Sheet */}
            <div
                className={`invoice-sheet sz-${size}`}
                style={{
                    background: '#ffffff',
                    color: '#09090b',
                    border: '1px solid #e4e4e7',
                    borderTop: '4px solid #411550',
                    borderRadius: 12,
                    boxShadow: '0 8px 28px rgba(9, 9, 11, 0.06)',
                }}
            >
                <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start', gap: 16, paddingBottom: 16, borderBottom: '1px solid #e4e4e7' }}>
                    <div>
                        <div style={{ fontSize: 21, fontWeight: 800, letterSpacing: '-0.025em', color: '#411550' }}>{shop.name}</div>
                        {shop.address && <div style={{ fontSize: 12, color: '#71717a', marginTop: 2 }}>{shop.address}</div>}
                        {showPhone && shop.mobile && <div className="sn-num" style={{ fontSize: 12, color: '#52525b', marginTop: 1 }}>{shop.mobile}</div>}
                    </div>
                    <div style={{ textAlign: 'right' }}>
                        <div style={{ fontSize: 11, fontWeight: 700, letterSpacing: '.1em', textTransform: 'uppercase', color: '#71717a' }}>
                            {t('PURCHASE INVOICE')}
                        </div>
                        <div className="sn-num" style={{ fontSize: 19, fontWeight: 800, color: '#09090b', letterSpacing: '-0.02em', marginTop: 1 }}>
                            #{toLocaleDigits(purchase.id)}
                        </div>
                        <div style={{ fontSize: 12, color: '#71717a', marginTop: 1 }}>{fmtDate(purchase.date)}</div>
                        <div style={{ marginTop: 8 }}>
                            <span
                                style={{
                                    display: 'inline-flex',
                                    alignItems: 'center',
                                    gap: 5,
                                    padding: '3px 10px',
                                    borderRadius: 999,
                                    fontSize: 10.5,
                                    fontWeight: 700,
                                    letterSpacing: '.04em',
                                    background: statusBadge.bg,
                                    color: statusBadge.color,
                                    border: `1px solid ${statusBadge.border}`,
                                }}
                            >
                                <span style={{ width: 6, height: 6, borderRadius: 999, background: statusBadge.dot }} />
                                <span>{statusBadge.label}</span>
                            </span>
                        </div>
                    </div>
                </div>

                {/* Supplier & Bill Meta Grid */}
                <div style={{ display: 'grid', gridTemplateColumns: size === 't80' ? '1fr' : '1.2fr 1fr', gap: 12, margin: '16px 0' }}>
                    <div style={{ background: '#fafafa', border: '1px solid #e4e4e7', borderRadius: 9, padding: '11px 13px' }}>
                        <div style={{ fontSize: 10, fontWeight: 700, textTransform: 'uppercase', letterSpacing: '.07em', color: '#71717a' }}>
                            {t('Supplier Information')}
                        </div>
                        <div style={{ fontWeight: 700, fontSize: 14, color: '#09090b', marginTop: 3 }}>
                            {purchase.supplier?.name || '-'}
                        </div>
                        {purchase.supplier?.phone && (
                            <div className="sn-num" style={{ fontSize: 12, color: '#3f3f46', marginTop: 2 }}>{purchase.supplier.phone}</div>
                        )}
                        {purchase.supplier?.address && (
                            <div style={{ fontSize: 12, color: '#71717a', marginTop: 2 }}>{purchase.supplier.address}</div>
                        )}
                    </div>

                    <div style={{ background: '#fafafa', border: '1px solid #e4e4e7', borderRadius: 9, padding: '11px 13px', display: 'flex', flexDirection: 'column', justifyContent: 'space-between', gap: 4 }}>
                        <div style={{ fontSize: 10, fontWeight: 700, textTransform: 'uppercase', letterSpacing: '.07em', color: '#71717a' }}>
                            {t('Bill Summary')}
                        </div>
                        <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: 12, color: '#52525b' }}>
                            <span>{t('Line Items')}</span>
                            <strong className="sn-num" style={{ color: '#09090b' }}>{toLocaleDigits((purchase.items || []).length)}</strong>
                        </div>
                        <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: 12, color: '#52525b' }}>
                            <span>{t('Payments Recorded')}</span>
                            <strong className="sn-num" style={{ color: '#09090b' }}>{toLocaleDigits((purchase.payments || []).length)}</strong>
                        </div>
                        {purchase.note && (
                            <div style={{ fontSize: 11.5, color: '#71717a', borderTop: '1px solid #e4e4e7', paddingTop: 4, marginTop: 2 }}>
                                {purchase.note}
                            </div>
                        )}
                    </div>
                </div>

                {/* Itemized Table */}
                <div style={{ border: '1px solid #e4e4e7', borderRadius: 9, overflow: 'hidden' }}>
                    <table className="tbl" style={{ margin: 0 }}>
                        <thead>
                            <tr style={{ background: '#f4f4f5' }}>
                                <th style={{ fontSize: 11, textTransform: 'uppercase', letterSpacing: '.05em', color: '#52525b' }}>{t('Product')}</th>
                                <th style={{ fontSize: 11, textTransform: 'uppercase', letterSpacing: '.05em', color: '#52525b' }}>{t('Qty')}</th>
                                <th style={{ fontSize: 11, textTransform: 'uppercase', letterSpacing: '.05em', color: '#52525b' }}>{t('Unit Cost')}</th>
                                <th style={{ fontSize: 11, textTransform: 'uppercase', letterSpacing: '.05em', color: '#52525b', textAlign: 'right' }}>{t('Total')}</th>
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
                                            <div style={{ fontWeight: 600, color: '#09090b' }}>{i.product}</div>
                                            {showSku && i.sku ? <div style={{ fontSize: 11, color: '#71717a', fontFamily: 'monospace' }}>{i.sku}</div> : null}
                                        </td>
                                        <td className="sn-num">
                                            {toLocaleDigits(qty)}
                                            {isPartial && (
                                                <span style={{ fontSize: 11, color: '#71717a' }}> ({t('rcvd')}: {toLocaleDigits(i.received)})</span>
                                            )}
                                        </td>
                                        <td className="sn-num">{tk(i.unit_cost)}</td>
                                        <td className="sn-num" style={{ textAlign: 'right', fontWeight: 700, color: '#09090b' }}>{tk(i.line_total)}</td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>

                {/* Right-Aligned Totals Card */}
                <div style={{ display: 'flex', justifyContent: 'flex-end', marginTop: 14 }}>
                    <div style={{ minWidth: 250, border: '1px solid #e4e4e7', borderRadius: 9, padding: '11px 14px', background: '#fafafa' }}>
                        <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: 12.5, padding: '3px 0', color: '#52525b' }}>
                            <span>{t('Total Bill')}</span>
                            <strong className="sn-num" style={{ color: '#09090b' }}>{tk(purchase.total)}</strong>
                        </div>
                        <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: 12.5, padding: '3px 0', color: '#15803d' }}>
                            <span>{t('Total Paid')}</span>
                            <strong className="sn-num">{tk(purchase.paid)}</strong>
                        </div>
                        <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: 14.5, padding: '7px 0 2px', marginTop: 5, borderTop: '1px solid #e4e4e7', color: Number(purchase.due) > 0.005 ? '#be123c' : '#09090b' }}>
                            <span style={{ fontWeight: 700 }}>{t('Remaining Due')}</span>
                            <strong className="sn-num">{tk(purchase.due)}</strong>
                        </div>
                    </div>
                </div>

                {/* Payment History */}
                {Array.isArray(purchase.payments) && purchase.payments.length > 0 && (
                    <div style={{ marginTop: 18 }}>
                        <div style={{ fontSize: 10.5, fontWeight: 700, textTransform: 'uppercase', letterSpacing: '.07em', color: '#71717a', marginBottom: 6 }}>
                            {t('Payment History')}
                        </div>
                        <div style={{ border: '1px solid #e4e4e7', borderRadius: 9, overflow: 'hidden' }}>
                            <table className="tbl" style={{ margin: 0 }}>
                                <thead>
                                    <tr style={{ background: '#f4f4f5' }}>
                                        <th style={{ fontSize: 10.5, textTransform: 'uppercase', color: '#52525b' }}>{t('Date')}</th>
                                        <th style={{ fontSize: 10.5, textTransform: 'uppercase', color: '#52525b' }}>{t('Account')}</th>
                                        <th style={{ fontSize: 10.5, textTransform: 'uppercase', color: '#52525b' }}>{t('Note')}</th>
                                        <th style={{ fontSize: 10.5, textTransform: 'uppercase', color: '#52525b', textAlign: 'right' }}>{t('Amount')}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {purchase.payments.map((p, idx) => (
                                        <tr key={p.id || idx}>
                                            <td className="sn-num">{fmtDate(p.date)}</td>
                                            <td>{p.account}</td>
                                            <td style={{ fontSize: 12, color: '#71717a' }}>{p.note || '-'}</td>
                                            <td className="sn-num" style={{ textAlign: 'right', fontWeight: 700, color: '#15803d' }}>{tk(p.amount)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}

                {/* Signature Footer */}
                <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: 28, marginTop: 34, paddingTop: 10 }}>
                    <div style={{ borderTop: '1px solid #d4d4d8', paddingTop: 7, fontSize: 11, fontWeight: 600, color: '#71717a', textAlign: 'center' }}>
                        {t('Prepared By')}
                    </div>
                    <div style={{ borderTop: '1px solid #d4d4d8', paddingTop: 7, fontSize: 11, fontWeight: 600, color: '#71717a', textAlign: 'center' }}>
                        {t('Supplier / Authorized Signature')}
                    </div>
                </div>

                {footerNote && (
                    <div style={{ marginTop: 14, textAlign: 'center', borderTop: '1px solid #f4f4f5', paddingTop: 9, fontSize: 11.5, color: '#71717a' }}>
                        {footerNote}
                    </div>
                )}
            </div>
        </div>
    );
}
