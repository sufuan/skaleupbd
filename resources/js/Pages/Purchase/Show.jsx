import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import { AlertTriangle, CreditCard, PackageCheck, Printer } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { calcPurchaseMoneyStrip } from '@/Pages/Inventory/inventoryHelpers';
import { PageHead, PayModal, PaymentStatusPill, dhakaToday, fmt, fmtDate } from './shared';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';

export default function Show({ purchase = { items: [], payments: [], attachments: [] }, accounts = [] }) {
    const [paying, setPaying] = useState(false);
    const items = purchase.items || [];
    const payments = purchase.payments || [];
    const attachments = purchase.attachments || [];
    const toReceive = items.some((i) => i.left > 0);
    const strip = calcPurchaseMoneyStrip(purchase);

    return (
        <AppLayout title={`${t('Purchase')} #${purchase.id}`}>
            <Head title={`${t('Purchase')} #${purchase.id}`} />
            <div className="pur-sh-page">
                <PageHead
                    title={`${t('Purchase')} #${toLocaleDigits(purchase.id)}`}
                    subtitle={purchase.kind === 'quick' ? t('Quick Stock Increase') : purchase.supplier?.name || ''}
                    crumb={{ label: 'Purchases', href: '/purchases' }}
                >
                    <PaymentStatusPill total={strip.purchased} paid={strip.paid} due={strip.due} />
                    <Link href={`/purchases/${purchase.id}/voucher`} className="sn-btn">
                        <Printer size={14} aria-hidden="true" />
                        <span>{t('Purchase Invoice / PDF')}</span>
                    </Link>
                    {purchase.due > 0 && (
                        <button type="button" className="sn-btn sn-btn-pri" onClick={() => setPaying(true)}>
                            <CreditCard size={14} aria-hidden="true" />
                            <span>{t('Pay Due')}</span>
                        </button>
                    )}
                </PageHead>

                {toReceive && (
                    <div className="dlv-alert is-warn">
                        <div className="flex items-center gap-2">
                            <PackageCheck size={17} aria-hidden="true" />
                            <span>
                                <b>{t('Next step: receive the items.')}</b>{' '}
                                {t('This purchase is not in your stock yet. Receive the items when they arrive and the stock will be added.')}
                            </span>
                        </div>
                        <Link href={`/purchases/${purchase.id}/receive`} className="sn-btn sm pri">{t('Receive items')}</Link>
                    </div>
                )}

                <div className="dlv-money-strip">
                    <div className="dlv-money-box is-cod">
                        <span className="dlv-money-lbl">{t('Bill Total')}</span>
                        <span className="dlv-money-val sn-num">{fmt(strip.purchased)}</span>
                        <span className="dlv-money-sub">{toLocaleDigits(items.length)} {t('line items')}</span>
                    </div>
                    <div className="dlv-money-box is-paid">
                        <span className="dlv-money-lbl">{t('Paid')}</span>
                        <span className="dlv-money-val sn-num" style={{ color: 'var(--ok)' }}>{fmt(strip.paid)}</span>
                        <span className="dlv-money-sub">{toLocaleDigits(payments.length)} {t('payments')}</span>
                    </div>
                    <div className="dlv-money-box is-charge">
                        <span className="dlv-money-lbl">{t('Due Balance')}</span>
                        <span className="dlv-money-val sn-num" style={{ color: strip.due > 0 ? 'var(--bad)' : 'var(--ok)' }}>{fmt(strip.due)}</span>
                        <span className="dlv-money-sub">{strip.due > 0 ? t('Payable to supplier') : t('Settled in full')}</span>
                    </div>
                    <div className="dlv-money-box is-payable">
                        <span className="dlv-money-lbl">{t('Overdue')}</span>
                        <span className="dlv-money-val sn-num" style={{ color: strip.overdue > 0 ? 'var(--bad)' : 'var(--ink)' }}>{fmt(strip.overdue)}</span>
                        <span className="dlv-money-sub">
                            {strip.overdue > 0 ? (
                                <span className="inline-flex items-center gap-1" style={{ color: 'var(--bad)' }}>
                                    <AlertTriangle size={11} aria-hidden="true" />
                                    {t('Past payment terms')}
                                </span>
                            ) : t('No overdue balance')}
                        </span>
                    </div>
                </div>

                <div className="sn-card p-4 space-y-2.5 text-sm">
                    <div className="flex justify-between gap-2 border-b pb-2" style={{ borderColor: 'var(--line)' }}>
                        <span style={{ color: 'var(--mut)' }}>{t('Supplier')}</span>
                        <b className="text-right">
                            {purchase.kind === 'quick'
                                ? t('Quick Stock Increase')
                                : purchase.supplier?.id
                                    ? <Link href={`/suppliers/${purchase.supplier.id}`} style={{ color: 'var(--sn-acc)' }}>{`${purchase.supplier.name}${purchase.supplier.phone ? ' · ' + purchase.supplier.phone : ''}`}</Link>
                                    : `${purchase.supplier?.name || ''}${purchase.supplier?.phone ? ' · ' + purchase.supplier.phone : ''}`}
                        </b>
                    </div>
                    <div className="flex justify-between gap-2 border-b pb-2" style={{ borderColor: 'var(--line)' }}>
                        <span style={{ color: 'var(--mut)' }}>{t('Date')}</span>
                        <b className="sn-num">{fmtDate(purchase.date)}</b>
                    </div>
                    <div className="flex justify-between gap-2 border-b pb-2" style={{ borderColor: 'var(--line)' }}>
                        <span style={{ color: 'var(--mut)' }}>{t('Status')}</span>
                        <span className={`sn-badge ${purchase.status === 'Received' ? 'ok' : 'warn'}`}>{t(purchase.status)}</span>
                    </div>
                    {purchase.note && (
                        <div className="flex justify-between gap-2 border-b pb-2" style={{ borderColor: 'var(--line)' }}>
                            <span style={{ color: 'var(--mut)' }}>{t('Note')}</span>
                            <span className="text-right">{purchase.note}</span>
                        </div>
                    )}
                    {purchase.tags && (
                        <div className="flex justify-between gap-2">
                            <span style={{ color: 'var(--mut)' }}>{t('Tags')}</span>
                            <span>{Array.isArray(purchase.tags) ? purchase.tags.join(', ') : purchase.tags}</span>
                        </div>
                    )}
                </div>

                <div className="space-y-2.5">
                    <div className="inv-label" style={{ margin: 0 }}>{t('Items')}</div>
                    <div className="ord-desk-wrap sn-card p-0 overflow-hidden">
                        <div className="sn-table-wrap">
                            <table className="sn-table">
                                <thead>
                                    <tr>
                                        <th>{t('Product')}</th>
                                        <th>{t('Ordered')}</th>
                                        <th>{t('Received')}</th>
                                        <th>{t('Damaged / missing')}</th>
                                        <th>{t('Left')}</th>
                                        <th>{t('Unit cost')}</th>
                                        <th>{t('Line total')}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {items.map((i) => (
                                        <tr key={i.id}>
                                            <td>
                                                <div className="font-bold">{i.product}</div>
                                                <div className="inv-mono text-xs" style={{ color: 'var(--mut)' }}>{t('SKU:')} {i.sku}</div>
                                            </td>
                                            <td className="sn-num">{toLocaleDigits(i.ordered)}</td>
                                            <td className="sn-num">{toLocaleDigits(i.received)}</td>
                                            <td className="sn-num" style={{ color: i.damaged > 0 ? 'var(--bad)' : 'var(--mut)' }}>{toLocaleDigits(i.damaged)}</td>
                                            <td className="sn-num font-bold" style={{ color: i.left > 0 ? 'var(--warn)' : 'var(--ok)' }}>{toLocaleDigits(i.left)}</td>
                                            <td className="sn-num">{fmt(i.unit_cost)}</td>
                                            <td className="sn-num font-extrabold">{fmt(i.line_total)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div className="ord-mobile-list">
                        {items.map((i) => (
                            <div key={i.id} className={`ord-mcard ${i.left > 0 ? 'is-st-pending' : 'is-st-delivered'}`}>
                                <div className="ord-mcard-head">
                                    <div>
                                        <div className="font-bold text-sm">{i.product}</div>
                                        <div className="inv-mono text-xs" style={{ color: 'var(--mut)' }}>{i.sku}</div>
                                    </div>
                                    <b className="sn-num text-sm">{fmt(i.line_total)}</b>
                                </div>
                                <div className="ord-mcard-body">
                                    <div className="ord-mcard-grid">
                                        <div><div className="text-[11px]" style={{ color: 'var(--mut)' }}>{t('Ordered')} / {t('Left')}</div><b className="sn-num">{toLocaleDigits(i.ordered)} / {toLocaleDigits(i.left)}</b></div>
                                        <div><div className="text-[11px]" style={{ color: 'var(--mut)' }}>{t('Unit cost')}</div><b className="sn-num">{fmt(i.unit_cost)}</b></div>
                                    </div>
                                </div>
                            </div>
                        ))}
                    </div>
                </div>

                <div className="sn-card p-4 space-y-2.5 text-sm">
                    <div className="flex justify-between gap-2 border-b pb-2" style={{ borderColor: 'var(--line)' }}>
                        <span style={{ color: 'var(--mut)' }}>{t('Subtotal')}</span><b className="sn-num">{fmt(purchase.subtotal ?? purchase.total)}</b>
                    </div>
                    <div className="flex justify-between gap-2 border-b pb-2" style={{ borderColor: 'var(--line)' }}>
                        <span style={{ color: 'var(--mut)' }}>{t('Discount')}</span><b className="sn-num">{fmt(purchase.discount || 0)}</b>
                    </div>
                    <div className="flex justify-between gap-2 border-b pb-2" style={{ borderColor: 'var(--line)' }}>
                        <span style={{ color: 'var(--mut)' }}>{t('Bill Total')}</span><b className="sn-num">{fmt(purchase.total)}</b>
                    </div>
                    <div className="flex justify-between gap-2 border-b pb-2" style={{ borderColor: 'var(--line)' }}>
                        <span style={{ color: 'var(--mut)' }}>{t('Paid')}</span><b className="sn-num" style={{ color: 'var(--ok)' }}>{fmt(purchase.paid)}</b>
                    </div>
                    <div className="flex justify-between gap-2">
                        <span style={{ color: 'var(--mut)' }}>{t('Due Balance')}</span><b className="sn-num" style={{ color: purchase.due > 0 ? 'var(--bad)' : 'var(--ok)' }}>{fmt(purchase.due)}</b>
                    </div>
                </div>

                {payments.length > 0 && (
                    <div className="sn-card p-4 space-y-2.5">
                        <div className="inv-label" style={{ margin: 0 }}>{t('Payments')}</div>
                        {payments.map((p) => (
                            <div key={p.id} className="flex items-center justify-between border-t pt-2 text-sm" style={{ borderColor: 'var(--line)' }}>
                                <span>{fmtDate(p.date)}{p.account ? ` · ${p.account}` : ''}</span>
                                <b className="sn-num" style={{ color: 'var(--ok)' }}>{fmt(p.amount)}</b>
                            </div>
                        ))}
                    </div>
                )}

                {attachments.length > 0 && (
                    <div className="sn-card p-4 space-y-2">
                        <div className="inv-label" style={{ margin: 0 }}>{t('Attachments (Optional)')}</div>
                        {attachments.map((a) => (
                            <div key={a.id} className="border-t pt-2 text-sm" style={{ borderColor: 'var(--line)' }}>
                                <a href={a.url} target="_blank" rel="noreferrer" className="font-semibold" style={{ color: 'var(--sn-acc)' }}>{a.name}</a>
                            </div>
                        ))}
                    </div>
                )}

                {paying && (
                    <PayModal
                        title={`${t('Pay')} - ${purchase.supplier?.name || ''}`}
                        due={purchase.due}
                        accounts={accounts}
                        today={dhakaToday()}
                        action={`/purchases/${purchase.id}/pay`}
                        onClose={() => setPaying(false)}
                    />
                )}
            </div>
        </AppLayout>
    );
}
