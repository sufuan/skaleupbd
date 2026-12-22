import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import { CreditCard } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { PageHead, PayModal, dhakaToday, fmt, fmtDate } from './shared';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';

export default function SupplierShow({ supplier = {}, stats = {}, products = [], purchases = [], payments = [], accounts = [], today }) {
    const [paying, setPaying] = useState(false);
    return (
        <AppLayout>
            <Head title={supplier.name || t('Supplier')} />
            <div className="dlv-page pur-page">
                <PageHead title={supplier.name || ''} subtitle={[supplier.phone, supplier.address].filter(Boolean).join(' · ')}>
                    <Link href="/suppliers" className="sn-btn">{t('Suppliers')}</Link>
                    {stats.due > 0 && (
                        <button type="button" className="sn-btn sn-btn-pri" onClick={() => setPaying(true)}>
                            <CreditCard size={14} aria-hidden="true" /><span>{t('Pay')}</span>
                        </button>
                    )}
                </PageHead>

                <div className="dlv-money-strip">
                    <div className="dlv-money-box is-cod">
                        <span className="dlv-money-lbl">{t('Total purchased')}</span>
                        <span className="dlv-money-val sn-num">{fmt(stats.total_purchased)}</span>
                        <span className="dlv-money-sub">{toLocaleDigits(stats.purchases || 0)} {t('Purchases')}{stats.last_purchase ? ` · ${t('Last purchase')}: ${fmtDate(stats.last_purchase)}` : ''}</span>
                    </div>
                    <div className="dlv-money-box is-paid">
                        <span className="dlv-money-lbl">{t('Paid')}</span>
                        <span className="dlv-money-val sn-num" style={{ color: 'var(--ok)' }}>{fmt(stats.paid)}</span>
                        <span className="dlv-money-sub">{stats.credit > 0 ? `${t('Credit')}: ${fmt(stats.credit)}` : t('Settled in full')}</span>
                    </div>
                    <div className="dlv-money-box is-charge">
                        <span className="dlv-money-lbl">{t('Due Balance')}</span>
                        <span className="dlv-money-val sn-num" style={{ color: stats.due > 0 ? 'var(--bad)' : 'var(--ok)' }}>{fmt(stats.due)}</span>
                        <span className="dlv-money-sub">{stats.overdue > 0 ? `${t('Overdue')} ${fmt(stats.overdue)}` : t('No overdue balance')}</span>
                    </div>
                    <div className="dlv-money-box is-payable">
                        <span className="dlv-money-lbl">{t('Terms')}</span>
                        <span className="dlv-money-val sn-num">{toLocaleDigits(supplier.terms_days || 0)}d</span>
                        <span className="dlv-money-sub">{supplier.email || supplier.phone || ''}</span>
                    </div>
                </div>

                <div className="space-y-2.5">
                    <div className="inv-label" style={{ margin: 0 }}>{t('Products bought from this supplier')}</div>
                    <div className="ord-desk-wrap sn-card p-0 overflow-hidden">
                        <div className="sn-table-wrap">
                            <table className="sn-table">
                                <thead><tr>
                                    <th>{t('Product')}</th><th>{t('Ordered')}</th><th>{t('Received')}</th>
                                    <th>{t('Last unit cost')}</th><th>{t('Lowest')} – {t('Highest')}</th>
                                    <th>{t('Last purchase')}</th><th>{t('Total cost')}</th>
                                </tr></thead>
                                <tbody>
                                    {products.map((p) => (
                                        <tr key={p.id}>
                                            <td><Link href={`/inventory/products/${p.id}/purchase-history`} className="font-bold" style={{ color: 'var(--sn-acc)' }}>{p.name}</Link>
                                                <div className="inv-mono text-xs" style={{ color: 'var(--mut)' }}>{t('SKU:')} {p.sku}</div></td>
                                            <td className="sn-num">{toLocaleDigits(p.qty_ordered)}</td>
                                            <td className="sn-num">{toLocaleDigits(p.qty_received)}</td>
                                            <td className="sn-num">{fmt(p.last_unit_cost)}</td>
                                            <td className="sn-num">{fmt(p.min_unit_cost)} – {fmt(p.max_unit_cost)}</td>
                                            <td className="text-xs">{fmtDate(p.last_date)}</td>
                                            <td className="sn-num font-extrabold">{fmt(p.total_cost)}</td>
                                        </tr>
                                    ))}
                                    {products.length === 0 && <tr><td colSpan={7} style={{ color: 'var(--mut)' }}>{t('No purchases from this supplier yet.')}</td></tr>}
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div className="space-y-2.5">
                    <div className="inv-label" style={{ margin: 0 }}>{t('Purchases')}</div>
                    <div className="ord-desk-wrap sn-card p-0 overflow-hidden">
                        <div className="sn-table-wrap">
                            <table className="sn-table">
                                <thead><tr>
                                    <th>{t('Purchase')}</th><th>{t('Date')}</th><th>{t('Items')}</th>
                                    <th>{t('Bill Total')}</th><th>{t('Paid')}</th><th>{t('Due Balance')}</th><th>{t('Status')}</th>
                                </tr></thead>
                                <tbody>
                                    {purchases.map((pur) => (
                                        <tr key={pur.id}>
                                            <td><Link href={`/purchases/${pur.id}`} className="font-bold" style={{ color: 'var(--sn-acc)' }}>#{toLocaleDigits(pur.id)}</Link></td>
                                            <td className="text-xs">{fmtDate(pur.date)}</td>
                                            <td className="text-xs">{pur.items}</td>
                                            <td className="sn-num font-semibold">{fmt(pur.total)}</td>
                                            <td className="sn-num" style={{ color: 'var(--ok)' }}>{fmt(pur.paid)}</td>
                                            <td className="sn-num font-extrabold" style={{ color: pur.due > 0 ? 'var(--bad)' : 'var(--ok)' }}>{fmt(pur.due)}</td>
                                            <td><span className={`sn-badge ${pur.status === 'Received' ? 'ok' : 'warn'}`}>{t(pur.status)}</span></td>
                                        </tr>
                                    ))}
                                    {purchases.length === 0 && <tr><td colSpan={7} style={{ color: 'var(--mut)' }}>{t('No purchases from this supplier yet.')}</td></tr>}
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                {payments.length > 0 && (
                    <div className="sn-card p-4 space-y-2.5">
                        <div className="inv-label" style={{ margin: 0 }}>{t('Payments')}</div>
                        {payments.map((p) => (
                            <div key={p.id} className="flex items-center justify-between border-t pt-2 text-sm" style={{ borderColor: 'var(--line)' }}>
                                <span>{fmtDate(p.date)}{p.purchase_id ? ` · ${t('Purchase')} #${toLocaleDigits(p.purchase_id)}` : ` · ${t('Credit')}`}</span>
                                <b className="sn-num" style={{ color: 'var(--ok)' }}>{fmt(p.amount)}</b>
                            </div>
                        ))}
                    </div>
                )}

                {paying && (
                    <PayModal title={`${t('Pay')} - ${supplier.name}`} due={stats.due} accounts={accounts}
                        today={today || dhakaToday()} action={`/suppliers/${supplier.id}/pay`} onClose={() => setPaying(false)} />
                )}
            </div>
        </AppLayout>
    );
}
