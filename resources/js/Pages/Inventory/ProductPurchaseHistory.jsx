import { Head, Link } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { PageHead, fmt, fmtDate } from '@/Pages/Purchase/shared';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';

export default function ProductPurchaseHistory({ product = {}, stats = {}, rows = [] }) {
    return (
        <AppLayout>
            <Head title={`${t('Purchase History')} - ${product.name || ''}`} />
            <div className="dlv-page pur-page">
                <PageHead title={product.name || ''} subtitle={`${t('Purchase History')} · ${t('SKU:')} ${product.sku || ''}`}>
                    <Link href="/inventory/products" className="sn-btn">{t('Products')}</Link>
                    <Link href="/suppliers" className="sn-btn">{t('Suppliers')}</Link>
                </PageHead>

                <div className="dlv-money-strip">
                    <div className="dlv-money-box is-cod">
                        <span className="dlv-money-lbl">{t('Total cost')}</span>
                        <span className="dlv-money-val sn-num">{fmt(stats.total_cost)}</span>
                        <span className="dlv-money-sub">{toLocaleDigits(stats.purchases || 0)} {t('Purchases')} · {toLocaleDigits(stats.suppliers || 0)} {t('Suppliers')}</span>
                    </div>
                    <div className="dlv-money-box is-paid">
                        <span className="dlv-money-lbl">{t('Received')}</span>
                        <span className="dlv-money-val sn-num">{toLocaleDigits(stats.qty_received || 0)} / {toLocaleDigits(stats.qty_ordered || 0)}</span>
                        <span className="dlv-money-sub">{t('Stock')}: {toLocaleDigits(product.stock || 0)}</span>
                    </div>
                    <div className="dlv-money-box is-charge">
                        <span className="dlv-money-lbl">{t('Last unit cost')}</span>
                        <span className="dlv-money-val sn-num">{stats.last_unit_cost != null ? fmt(stats.last_unit_cost) : '—'}</span>
                        <span className="dlv-money-sub">{stats.last_supplier || ''}{stats.last_date ? ` · ${fmtDate(stats.last_date)}` : ''}</span>
                    </div>
                    <div className="dlv-money-box is-payable">
                        <span className="dlv-money-lbl">{t('Lowest')} – {t('Highest')}</span>
                        <span className="dlv-money-val sn-num">{stats.min_unit_cost != null ? `${fmt(stats.min_unit_cost)} – ${fmt(stats.max_unit_cost)}` : '—'}</span>
                        <span className="dlv-money-sub">{t('Weighted Avg Cost')}: {fmt(product.cost)}</span>
                    </div>
                </div>

                <div className="ord-desk-wrap sn-card p-0 overflow-hidden">
                    <div className="sn-table-wrap">
                        <table className="sn-table">
                            <thead><tr>
                                <th>{t('Date')}</th><th>{t('Supplier')}</th><th>{t('Purchase')}</th>
                                <th>{t('Ordered')}</th><th>{t('Received')}</th><th>{t('Unit cost')}</th>
                                <th>{t('Line total')}</th><th>{t('Status')}</th>
                            </tr></thead>
                            <tbody>
                                {rows.map((r) => (
                                    <tr key={r.id}>
                                        <td className="text-xs">{fmtDate(r.date)}</td>
                                        <td>{r.supplier
                                            ? <Link href={`/suppliers/${r.supplier.id}`} className="font-bold" style={{ color: 'var(--sn-acc)' }}>{r.supplier.name}</Link>
                                            : <span style={{ color: 'var(--mut)' }}>{t('Quick Stock Increase')}</span>}
                                            {r.supplier?.phone && <div className="text-xs sn-num" style={{ color: 'var(--mut)' }}>{r.supplier.phone}</div>}</td>
                                        <td><Link href={`/purchases/${r.purchase_id}`} className="font-bold" style={{ color: 'var(--sn-acc)' }}>#{toLocaleDigits(r.purchase_id)}</Link></td>
                                        <td className="sn-num">{toLocaleDigits(r.qty_ordered)}</td>
                                        <td className="sn-num">{toLocaleDigits(r.qty_received)}</td>
                                        <td className="sn-num">{fmt(r.unit_cost)}</td>
                                        <td className="sn-num font-extrabold">{fmt(r.line_total)}</td>
                                        <td><span className={`sn-badge ${r.status === 'Received' ? 'ok' : 'warn'}`}>{t(r.status)}</span></td>
                                    </tr>
                                ))}
                                {rows.length === 0 && <tr><td colSpan={8} style={{ color: 'var(--mut)' }}>{t('This product has not been purchased yet.')}</td></tr>}
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
