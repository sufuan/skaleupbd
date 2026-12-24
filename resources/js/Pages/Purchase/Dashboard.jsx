import { Head, Link, router } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowUpRight,
    Building2,
    CheckCircle2,
    Clock,
    Package,
    Plus,
    Receipt,
    TrendingUp,
    Wallet,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { EmptyState } from '@/Components/UI/DesignSystem';
import { PageHead, fmt, fmtDate } from './shared';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';

const PERIODS = [['today', 'Today'], ['yesterday', 'Yesterday'], ['30d', '30 Days'], ['month', 'This Month']];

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
        <AppLayout title={t('Purchase Dashboard')}>
            <Head title={t('Purchase Dashboard')} />
            <div className="pur-sh-page">
                <PageHead
                    title={t('Purchase Dashboard')}
                    subtitle={t('Monitor supplier dues, incoming stock value, and monthly purchase spend')}
                >
                    <Link href="/suppliers" className="sn-btn">
                        <Building2 size={14} aria-hidden="true" />
                        <span>{t('Suppliers')}</span>
                    </Link>
                    <Link href="/purchases" className="sn-btn">
                        <Receipt size={14} aria-hidden="true" />
                        <span>{t('All Purchases')}</span>
                    </Link>
                    <Link href="/purchases/create" className="sn-btn sn-btn-pri">
                        <Plus size={14} aria-hidden="true" />
                        <span>{t('New Purchase')}</span>
                    </Link>
                </PageHead>

                {rightNow.overdue > 0 && (
                    <div className="dlv-alert is-bad">
                        <div className="flex items-center gap-2 flex-wrap">
                            <AlertTriangle size={15} aria-hidden="true" />
                            <span>
                                <b>{fmt(rightNow.overdue)}</b> {t('overdue across')}{' '}
                                <b>{toLocaleDigits(rightNow.overdueSuppliers)}</b> {t('suppliers')}
                            </span>
                        </div>
                        <Link href="/suppliers" className="sn-btn sm">{t('Open Supplier Ledger')}</Link>
                    </div>
                )}

                {/* Live Snapshot KPI Grid */}
                <div className="pur-sh-kpi-grid">
                    <Link href="/suppliers" className="pur-sh-kpi">
                        <div className="pur-sh-kpi-top">
                            <span className="pur-sh-kpi-lbl">{t('Owed to Suppliers')}</span>
                            <span className="pur-sh-kpi-ic"><Wallet size={14} aria-hidden="true" /></span>
                        </div>
                        <div className="pur-sh-kpi-val sn-num" style={{ color: rightNow.owed > 0 ? '#b45309' : 'var(--ink)' }}>
                            {fmt(rightNow.owed || 0)}
                        </div>
                        <div className="pur-sh-kpi-sub flex items-center gap-1">
                            <span>{t('View supplier ledger')}</span>
                            <ArrowUpRight size={11} />
                        </div>
                    </Link>

                    <Link href="/suppliers" className="pur-sh-kpi">
                        <div className="pur-sh-kpi-top">
                            <span className="pur-sh-kpi-lbl">{t('Overdue Balance')}</span>
                            <span className="pur-sh-kpi-ic"><Clock size={14} aria-hidden="true" /></span>
                        </div>
                        <div className="pur-sh-kpi-val sn-num" style={{ color: rightNow.overdue > 0 ? '#be123c' : '#15803d' }}>
                            {fmt(rightNow.overdue || 0)}
                        </div>
                        <div className="pur-sh-kpi-sub sn-num">
                            {toLocaleDigits(rightNow.overdueSuppliers || 0)} {t('suppliers overdue')}
                        </div>
                    </Link>

                    <Link href="/purchases?tab=receive" className="pur-sh-kpi">
                        <div className="pur-sh-kpi-top">
                            <span className="pur-sh-kpi-lbl">{t('Awaiting Receipt')}</span>
                            <span className="pur-sh-kpi-ic"><Package size={14} aria-hidden="true" /></span>
                        </div>
                        <div className="pur-sh-kpi-val sn-num">{toLocaleDigits(rightNow.goodsNotReceived || 0)}</div>
                        <div className="pur-sh-kpi-sub sn-num">
                            {fmt(rightNow.goodsNotReceivedValue || 0)} {t('in pending stock')}
                        </div>
                    </Link>

                    <Link href="/suppliers?tab=reorder" className="pur-sh-kpi">
                        <div className="pur-sh-kpi-top">
                            <span className="pur-sh-kpi-lbl">{t('Low Stock Reorder')}</span>
                            <span className="pur-sh-kpi-ic"><TrendingUp size={14} aria-hidden="true" /></span>
                        </div>
                        <div className="pur-sh-kpi-val sn-num">{toLocaleDigits(rightNow.lowStock || 0)}</div>
                        <div className="pur-sh-kpi-sub">{t('Items below alert level')}</div>
                    </Link>
                </div>

                {/* Period Filter + Spend Summary */}
                <div className="pur-sh-card">
                    <div className="pur-sh-card-head">
                        <div className="pur-sh-filter-pills" role="tablist" aria-label={t('Date range')}>
                            {PERIODS.map(([k, l]) => (
                                <button
                                    key={k}
                                    type="button"
                                    className={`pur-sh-filter-pill ${periodKey === k ? 'is-act' : ''}`}
                                    onClick={() => go({ period: k })}
                                >
                                    {t(l)}
                                </button>
                            ))}
                        </div>
                        <select
                            className="sn-select"
                            style={{ width: 220, height: 34, fontSize: 12.5 }}
                            value={supplierFilter || ''}
                            onChange={(e) => go({ supplier: e.target.value || undefined })}
                        >
                            <option value="">{t('All suppliers')}</option>
                            {suppliers.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
                        </select>
                    </div>

                    <div className="pur-sh-card-body grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <div className="pur-sh-ledger">
                            <span className="pur-sh-kpi-lbl">{t('Total Purchased')}</span>
                            <div className="text-xl font-bold sn-num" style={{ color: 'var(--ink)' }}>{fmt(period.purchased || 0)}</div>
                            <span className="text-xs sn-num" style={{ color: 'var(--mut)' }}>{toLocaleDigits(period.purchasesCount || 0)} {t('bills')}</span>
                        </div>
                        <div className="pur-sh-ledger">
                            <span className="pur-sh-kpi-lbl flex items-center gap-1">
                                <CheckCircle2 size={12} style={{ color: '#15803d' }} />
                                <span>{t('Paid to Suppliers')}</span>
                            </span>
                            <div className="text-xl font-bold sn-num" style={{ color: '#15803d' }}>{fmt(period.paid || 0)}</div>
                            <span className="text-xs" style={{ color: 'var(--mut)' }}>{t('Settled in period')}</span>
                        </div>
                        <div className="pur-sh-ledger">
                            <span className="pur-sh-kpi-lbl">{t('Stock Received Value')}</span>
                            <div className="text-xl font-bold sn-num" style={{ color: '#411550' }}>{fmt(period.receivedValue || 0)}</div>
                            <span className="text-xs" style={{ color: 'var(--mut)' }}>{t('Added to inventory')}</span>
                        </div>
                    </div>
                </div>

                {/* Top Suppliers & Most Bought */}
                <div className="grid gap-4 lg:grid-cols-2">
                    <div className="pur-sh-card">
                        <div className="pur-sh-card-head">
                            <span className="pur-sh-card-title">{t('Top Suppliers')}</span>
                            <Link href="/suppliers" className="text-xs font-semibold" style={{ color: '#411550' }}>{t('View all')}</Link>
                        </div>
                        <div className="pur-sh-card-body space-y-2.5">
                            {topSuppliers.length === 0 ? (
                                <div className="text-sm" style={{ color: 'var(--mut)' }}>{t('No supplier purchases in this period.')}</div>
                            ) : (
                                topSuppliers.map((s, i) => (
                                    <div key={s.id} className="flex items-center justify-between border-b last:border-b-0 pb-2.5 last:pb-0 text-sm" style={{ borderColor: 'var(--line)' }}>
                                        <span className="font-semibold">{toLocaleDigits(i + 1)}. {s.name}</span>
                                        <b className="sn-num">{fmt(s.amount)}</b>
                                    </div>
                                ))
                            )}
                        </div>
                    </div>

                    <div className="pur-sh-card">
                        <div className="pur-sh-card-head">
                            <span className="pur-sh-card-title">{t('Most Bought Products')}</span>
                        </div>
                        <div className="pur-sh-card-body space-y-2.5">
                            {mostBought.length === 0 ? (
                                <div className="text-sm" style={{ color: 'var(--mut)' }}>{t('No purchases in this period.')}</div>
                            ) : (
                                mostBought.map((p) => (
                                    <div key={p.sku + p.name} className="flex items-center justify-between gap-2 border-b last:border-b-0 pb-2.5 last:pb-0 text-sm" style={{ borderColor: 'var(--line)' }}>
                                        <div className="min-w-0">
                                            <div className="font-semibold truncate">{p.name}</div>
                                            <div className="inv-mono text-[11px]" style={{ color: 'var(--mut)' }}>
                                                {p.sku} · {toLocaleDigits(p.qty)} {t('pcs')}
                                            </div>
                                        </div>
                                        <b className="sn-num">{fmt(p.amount)}</b>
                                    </div>
                                ))
                            )}
                        </div>
                    </div>
                </div>

                {/* 6-Month Bar Chart & Recent Purchases */}
                <div className="grid gap-4 lg:grid-cols-2">
                    <div className="pur-sh-card">
                        <div className="pur-sh-card-head">
                            <span className="pur-sh-card-title">{t('Purchases (Last 6 Months)')}</span>
                        </div>
                        <div className="pur-sh-card-body">
                            <div className="grid grid-cols-3 sm:grid-cols-6 gap-3 items-end" style={{ height: 155 }}>
                                {months.map((m) => (
                                    <div key={m.label} className="flex flex-col items-center gap-1.5 h-full justify-end">
                                        <span className="sn-num text-[11px] font-bold">{fmt(m.amount)}</span>
                                        <div
                                            className="w-full max-w-[38px] rounded-t-md"
                                            style={{
                                                height: `${Math.max(6, ((Number(m.amount) || 0) / maxMonth) * 86)}%`,
                                                background: '#411550',
                                            }}
                                        />
                                        <span className="text-[11px] font-semibold" style={{ color: 'var(--mut)' }}>{m.label}</span>
                                    </div>
                                ))}
                            </div>
                        </div>
                    </div>

                    <div className="pur-sh-card">
                        <div className="pur-sh-card-head">
                            <span className="pur-sh-card-title">{t('Recent Purchases')}</span>
                            <Link href="/purchases" className="text-xs font-semibold" style={{ color: '#411550' }}>{t('View all')}</Link>
                        </div>
                        <div className="pur-sh-card-body space-y-2.5">
                            {recent.length === 0 ? (
                                <div className="text-sm" style={{ color: 'var(--mut)' }}>{t('No purchases yet.')}</div>
                            ) : (
                                recent.map((r) => (
                                    <Link
                                        key={r.id}
                                        href={`/purchases/${r.id}`}
                                        className="flex flex-wrap items-center justify-between gap-2 border-b last:border-b-0 pb-2.5 last:pb-0 text-sm no-underline"
                                        style={{ borderColor: 'var(--line)', color: 'inherit' }}
                                    >
                                        <div className="min-w-0 flex-1">
                                            <div className="font-semibold truncate">{r.title}</div>
                                            <div className="text-[11px]" style={{ color: 'var(--mut)' }}>{fmtDate(r.date)}</div>
                                        </div>
                                        <b className="sn-num">{fmt(r.amount)}</b>
                                        <span className={`pur-sh-pill ${r.status === 'Received' ? 'is-full' : 'is-partial'}`}>{t(r.status)}</span>
                                    </Link>
                                ))
                            )}
                        </div>
                    </div>
                </div>

                {/* Overdue Supplier Payments */}
                <div className="pur-sh-card">
                    <div className="pur-sh-card-head">
                        <span className="pur-sh-card-title">{t('Overdue Supplier Payments')}</span>
                    </div>
                    {overdueRows.length === 0 ? (
                        <div className="p-6">
                            <EmptyState title={t('No overdue supplier payments.')} description={t('All supplier bills are within payment terms.')} />
                        </div>
                    ) : (
                        <div className="sn-table-wrap">
                            <table className="sn-table">
                                <thead>
                                    <tr>
                                        <th>{t('Supplier')}</th>
                                        <th>{t('Overdue')}</th>
                                        <th>{t('Bills')}</th>
                                        <th>{t('Oldest Due Date')}</th>
                                        <th>{t('Action')}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {overdueRows.map((r) => (
                                        <tr key={r.supplier_id}>
                                            <td className="font-semibold">{r.name}</td>
                                            <td className="sn-num font-bold" style={{ color: '#be123c' }}>{fmt(r.overdue)}</td>
                                            <td className="sn-num">{toLocaleDigits(r.bills)}</td>
                                            <td className="text-xs">{fmtDate(r.oldest_due_date)}</td>
                                            <td><Link href="/suppliers" className="sn-btn sm pri">{t('Open Ledger')}</Link></td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
