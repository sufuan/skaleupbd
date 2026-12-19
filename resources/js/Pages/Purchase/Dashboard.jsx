import { Head, Link, router } from '@inertiajs/react';
import { AlertTriangle, Plus } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { EmptyState, StatCard } from '@/Components/UI/DesignSystem';
import { PageHead, fmt, fmtDate } from './shared';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';

const PERIODS = [['today', 'Today'], ['yesterday', 'Yest.'], ['30d', '30D'], ['month', 'Month']];

export default function Dashboard({
    rightNow = {},
    periodKey = '30d',
    supplierFilter = '',
    suppliers = [],
    period = {},
    topSuppliers = [],
    mostBought = [],
    months = [],
    recent = [],
    overdueRows = [],
}) {
    const go = (patch) => router.get('/purchase', { period: periodKey, supplier: supplierFilter || undefined, ...patch }, { preserveState: true, replace: true });
    const maxMonth = Math.max(1, ...months.map((m) => Number(m.amount) || 0));

    return (
        <AppLayout>
            <Head title={t('Purchase Dashboard')} />
            <div className="dlv-page pur-page">
                <PageHead
                    title={t('Purchase Dashboard')}
                    subtitle={t('Track purchase costs, supplier dues, overdue bills, and incoming stock')}
                >
                    <Link href="/suppliers" className="sn-btn">{t('Suppliers')}</Link>
                    <Link href="/purchases/create" className="sn-btn sn-btn-pri">
                        <Plus size={14} aria-hidden="true" />
                        <span>{t('New Purchase')}</span>
                    </Link>
                </PageHead>

                {rightNow.overdue > 0 && (
                    <div className="dlv-alert is-bad">
                        <div className="flex items-center gap-2 flex-wrap">
                            <AlertTriangle size={16} aria-hidden="true" />
                            <span>
                                <b>{fmt(rightNow.overdue)}</b> {t('overdue across')}{' '}
                                <b>{toLocaleDigits(rightNow.overdueSuppliers)}</b> {t('suppliers')}
                            </span>
                        </div>
                        <Link href="/suppliers" className="sn-btn sm">{t('Open Supplier Ledger')}</Link>
                    </div>
                )}

                <div>
                    <div className="inv-label mb-2">{t('Right now')}</div>
                    <div className="dlv-kpi-grid">
                        <Link href="/suppliers" className="no-underline" style={{ color: 'inherit' }}>
                            <StatCard label={t('Owed to suppliers')} value={fmt(rightNow.owed || 0)} tone={rightNow.owed > 0 ? 'warn' : 'ok'} />
                        </Link>
                        <Link href="/suppliers" className="no-underline" style={{ color: 'inherit' }}>
                            <StatCard
                                label={t('Overdue')}
                                value={fmt(rightNow.overdue || 0)}
                                sub={`${toLocaleDigits(rightNow.overdueSuppliers || 0)} ${t('suppliers')}`}
                                tone={rightNow.overdue > 0 ? 'bad' : 'ok'}
                            />
                        </Link>
                        <Link href="/purchases?tab=receive" className="no-underline" style={{ color: 'inherit' }}>
                            <StatCard
                                label={t('Goods not received')}
                                value={toLocaleDigits(rightNow.goodsNotReceived || 0)}
                                sub={`${fmt(rightNow.goodsNotReceivedValue || 0)} ${t('of purchases')}`}
                                tone={rightNow.goodsNotReceived > 0 ? 'plum' : 'ok'}
                            />
                        </Link>
                        <Link href="/suppliers?tab=reorder" className="no-underline" style={{ color: 'inherit' }}>
                            <StatCard label={t('Low stock on items you buy')} value={toLocaleDigits(rightNow.lowStock || 0)} tone={rightNow.lowStock > 0 ? 'warn' : 'ok'} />
                        </Link>
                    </div>
                </div>

                <div>
                    <div className="flex flex-wrap items-center justify-between gap-2 mb-3">
                        <div className="flex flex-wrap items-center gap-1.5">
                            {PERIODS.map(([k, l]) => (
                                <button
                                    key={k}
                                    type="button"
                                    className={`sn-btn sm ${periodKey === k ? 'pri' : ''}`}
                                    onClick={() => go({ period: k })}
                                >
                                    {t(l)}
                                </button>
                            ))}
                        </div>
                        <select className="sn-select sm:w-56" value={supplierFilter || ''} onChange={(e) => go({ supplier: e.target.value || undefined })}>
                            <option value="">{t('All suppliers')}</option>
                            {suppliers.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
                        </select>
                    </div>

                    <div className="dlv-kpi-grid cols-3">
                        <StatCard
                            label={t('Purchased')}
                            value={fmt(period.purchased || 0)}
                            sub={`${toLocaleDigits(period.purchasesCount || 0)} ${t('purchases')}`}
                            tone="plum"
                        />
                        <StatCard label={t('Paid')} value={fmt(period.paid || 0)} tone="ok" />
                        <StatCard label={t('Received value')} value={fmt(period.receivedValue || 0)} tone="plum" />
                    </div>
                </div>

                <div className="grid gap-4 lg:grid-cols-2">
                    <div className="sn-card p-4 space-y-2.5">
                        <h3 style={{ margin: 0, fontSize: 15, fontWeight: 800 }}>{t('Top suppliers')}</h3>
                        {topSuppliers.length === 0 ? (
                            <div className="text-sm" style={{ color: 'var(--mut)' }}>{t('No supplier purchases in this period.')}</div>
                        ) : (
                            topSuppliers.map((s, i) => (
                                <div key={s.id} className="flex items-center justify-between border-t pt-2.5 text-sm" style={{ borderColor: 'var(--line)' }}>
                                    <span className="font-semibold">{toLocaleDigits(i + 1)}. {s.name}</span>
                                    <b className="sn-num">{fmt(s.amount)}</b>
                                </div>
                            ))
                        )}
                    </div>

                    <div className="sn-card p-4 space-y-2.5">
                        <h3 style={{ margin: 0, fontSize: 15, fontWeight: 800 }}>{t('Most bought products')}</h3>
                        {mostBought.length === 0 ? (
                            <div className="text-sm" style={{ color: 'var(--mut)' }}>{t('No purchases in this period.')}</div>
                        ) : (
                            mostBought.map((p) => (
                                <div key={p.sku + p.name} className="flex items-center justify-between gap-2 border-t pt-2.5 text-sm" style={{ borderColor: 'var(--line)' }}>
                                    <div className="min-w-0">
                                        <div className="font-semibold truncate">{p.name}</div>
                                        <div className="inv-mono text-xs" style={{ color: 'var(--mut)' }}>
                                            {t('SKU')} {p.sku} · {toLocaleDigits(p.qty)} {t('pcs')}
                                        </div>
                                    </div>
                                    <b className="sn-num">{fmt(p.amount)}</b>
                                </div>
                            ))
                        )}
                    </div>
                </div>

                <div className="sn-card p-4">
                    <div className="font-bold text-sm mb-4">{t('Purchases, last 6 months')}</div>
                    <div className="grid grid-cols-3 sm:grid-cols-6 gap-3 items-end" style={{ height: 150 }}>
                        {months.map((m) => (
                            <div key={m.label} className="flex flex-col items-center gap-1.5 h-full justify-end">
                                <span className="sn-num text-[11px] font-bold">{fmt(m.amount)}</span>
                                <div
                                    className="w-full max-w-[44px] rounded-t-md"
                                    style={{
                                        height: `${Math.max(4, ((Number(m.amount) || 0) / maxMonth) * 90)}%`,
                                        background: 'var(--sn-acc)',
                                    }}
                                />
                                <span className="text-xs font-semibold" style={{ color: 'var(--mut)' }}>{m.label}</span>
                            </div>
                        ))}
                    </div>
                </div>

                <div className="sn-card p-4 space-y-2.5">
                    <div className="flex items-center justify-between">
                        <h3 style={{ margin: 0, fontSize: 15, fontWeight: 800 }}>{t('Recent purchases')}</h3>
                        <Link href="/purchases" className="text-xs font-bold" style={{ color: 'var(--sn-acc)' }}>{t('View all')}</Link>
                    </div>
                    {recent.length === 0 ? (
                        <div className="text-sm" style={{ color: 'var(--mut)' }}>{t('No purchases yet.')}</div>
                    ) : (
                        recent.map((r) => (
                            <div key={r.id} className="flex flex-wrap items-center justify-between gap-2 border-t pt-2.5 text-sm" style={{ borderColor: 'var(--line)' }}>
                                <div className="min-w-0 flex-1">
                                    <div className="font-semibold truncate">{r.title}</div>
                                    <div className="text-xs" style={{ color: 'var(--mut)' }}>{fmtDate(r.date)}</div>
                                </div>
                                <b className="sn-num">{fmt(r.amount)}</b>
                                <span className={`sn-badge ${r.status === 'Received' ? 'ok' : 'warn'}`}>{t(r.status)}</span>
                            </div>
                        ))
                    )}
                </div>

                <div className="space-y-3">
                    <h3 style={{ margin: 0, fontSize: 15.5, fontWeight: 800 }}>{t('Overdue supplier payments')}</h3>
                    {overdueRows.length === 0 ? (
                        <div className="sn-card p-6">
                            <EmptyState title={t('No overdue supplier payments.')} description={t('All supplier bills are current.')} />
                        </div>
                    ) : (
                        <>
                            <div className="ord-desk-wrap sn-card p-0 overflow-hidden">
                                <div className="sn-table-wrap">
                                    <table className="sn-table">
                                        <thead>
                                            <tr>
                                                <th>{t('Supplier')}</th>
                                                <th>{t('Overdue')}</th>
                                                <th>{t('Bills')}</th>
                                                <th>{t('Oldest due date')}</th>
                                                <th>{t('Action')}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {overdueRows.map((r) => (
                                                <tr key={r.supplier_id} className="inv-row-out">
                                                    <td className="font-bold">{r.name}</td>
                                                    <td className="sn-num font-extrabold" style={{ color: 'var(--bad)' }}>{fmt(r.overdue)}</td>
                                                    <td className="sn-num">{toLocaleDigits(r.bills)}</td>
                                                    <td className="text-xs">{fmtDate(r.oldest_due_date)}</td>
                                                    <td><Link href="/suppliers" className="sn-btn sm pri">{t('Open Supplier Ledger')}</Link></td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </div>

                            <div className="ord-mobile-list">
                                {overdueRows.map((r) => (
                                    <div key={r.supplier_id} className="ord-mcard is-st-returned">
                                        <div className="ord-mcard-head">
                                            <div className="font-bold text-sm">{r.name}</div>
                                            <b className="sn-num text-sm" style={{ color: 'var(--bad)' }}>{fmt(r.overdue)}</b>
                                        </div>
                                        <div className="ord-mcard-foot">
                                            <span className="text-xs" style={{ color: 'var(--mut)' }}>
                                                {toLocaleDigits(r.bills)} {t('bills')} · {fmtDate(r.oldest_due_date)}
                                            </span>
                                            <Link href="/suppliers" className="sn-btn sm pri">{t('Pay')}</Link>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </>
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
