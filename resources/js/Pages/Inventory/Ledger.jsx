import { useState } from 'react';
import { Head, router } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowDownRight,
    ArrowUpDown,
    ArrowUpRight,
    BookOpen,
    CheckCircle2,
    Download,
    Plus,
    RefreshCw,
    Search,
    X,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { EmptyState, PageHeader, StatCard, Tabs } from '@/Components/UI/DesignSystem';
import ProductThumb from '@/Components/Inventory/ProductThumb';
import { CopyButton, fmt, fmtInt } from '@/Pages/Orders/ui';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';

const TYPES = ['reserve', 'release_reserve', 'ship_out', 'return_in', 'adjust_in', 'adjust_out', 'transfer_in', 'transfer_out', 'damage'];
const TYPE_LABEL = {
    reserve: 'Reserve',
    release_reserve: 'Release Reserve',
    ship_out: 'Shipped Out',
    return_in: 'Return In',
    adjust_in: 'Adjustment In',
    adjust_out: 'Adjustment Out',
    transfer_in: 'Transfer In',
    transfer_out: 'Transfer Out',
    damage: 'Damage / Lost',
};

export default function Ledger({
    rows = { data: [], from: 0, to: 0, total: 0, prev_page_url: null, next_page_url: null },
    cards = {},
    rail = {},
    findings = [],
    insights = {},
    filters = {},
    products = [],
    suppliers = [],
}) {
    const [tab, setTab] = useState('Stock Ledger');
    const [search, setSearch] = useState(filters.search || '');
    const [type, setType] = useState(filters.type || '');
    const [direction, setDirection] = useState(filters.direction || '');
    const [supplier, setSupplier] = useState(filters.supplier || '');
    const [adjustOpen, setAdjustOpen] = useState(false);

    const apply = (extra = {}) => router.get('/inventory/ledger', { search, type, direction, supplier, ...extra }, { preserveState: true });
    const exportCsv = () => {
        const csv = ['Date,Product,SKU,Type,Direction,Qty,Previous,New,Unit Cost,Value Impact,Reference', ...(rows.data || []).map((r) => [r.created_at, '"' + (r.product?.name || '') + '"', r.product?.sku || '', r.type, r.direction, r.qty, r.prev_stock, r.new_stock, r.unit_cost, r.value_impact, r.reference].join(','))].join('\n');
        const a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob([csv], { type: 'text/csv' }));
        a.download = 'stock-ledger.csv';
        a.click();
        URL.revokeObjectURL(a.href);
    };

    const list = rows?.data || [];

    return (
        <AppLayout title={t('Stock Ledger')}>
            <Head title={t('Stock Ledger')} />
            <div className="dlv-page inv-page">
                <PageHeader
                    title={t('Stock Ledger')}
                    subtitle={t('Every stock movement, written by the system - the ledger is the source of truth')}
                    action={(
                        <>
                            <button type="button" className="sn-btn" onClick={exportCsv}>
                                <Download size={14} aria-hidden="true" />
                                <span>{t('Export')}</span>
                            </button>
                            <button type="button" className="sn-btn sn-btn-pri" onClick={() => setAdjustOpen(true)}>
                                <Plus size={14} aria-hidden="true" />
                                <span>{t('Add Adjustment')}</span>
                            </button>
                        </>
                    )}
                />

                <Tabs
                    items={[
                        { key: 'Stock Ledger', label: t('Stock Ledger'), count: rows.total || 0 },
                        { key: 'Stock Integrity', label: t('Stock Integrity'), count: findings.length },
                    ]}
                    active={tab}
                    onChange={setTab}
                />

                {tab === 'Stock Ledger' && (
                    <div className="space-y-4">
                        <div className="dlv-kpi-grid">
                            <button type="button" className="sn-card p-3.5 text-left cursor-pointer hover:border-[var(--sn-acc)] transition-colors" onClick={() => router.visit('/inventory/dashboard')}>
                                <div className="text-xs font-bold" style={{ color: 'var(--warn)' }}>{t('Low Stock Products')}</div>
                                <div className="sn-num text-xl font-extrabold mt-0.5">{fmtInt(insights.low_stock || 0)}</div>
                                <div className="text-[11px]" style={{ color: 'var(--mut)' }}>{t('At or below alert quantity')}</div>
                            </button>
                            <div className="sn-card p-3.5">
                                <div className="text-xs font-bold" style={{ color: 'var(--bad)' }}>{t('Stockout Risk')}</div>
                                <div className="sn-num text-xl font-extrabold mt-0.5">{fmtInt(insights.stockout_risk || 0)}</div>
                                <div className="text-[11px]" style={{ color: 'var(--mut)' }}>{t('Out of stock or selling fast')}</div>
                            </div>
                            <div className="sn-card p-3.5">
                                <div className="text-xs font-bold" style={{ color: 'var(--ok)' }}>{t('Fast Moving SKUs')}</div>
                                <div className="sn-num text-xl font-extrabold mt-0.5">{fmtInt(insights.fast_moving || 0)}</div>
                                <div className="text-[11px]" style={{ color: 'var(--mut)' }}>{t('10+ units sold in range')}</div>
                            </div>
                            <div className="sn-card p-3.5">
                                <div className="text-xs font-bold" style={{ color: 'var(--sn-acc)' }}>{t('High Adjustment Alerts')}</div>
                                <div className="sn-num text-xl font-extrabold mt-0.5">{fmtInt(insights.high_adjustments || 0)}</div>
                                <div className="text-[11px]" style={{ color: 'var(--mut)' }}>{t('3+ manual adjustments in range')}</div>
                            </div>
                        </div>

                        <div className="dlv-kpi-grid" style={{ gridTemplateColumns: 'repeat(auto-fit, minmax(145px, 1fr))' }}>
                            <StatCard label={t('Opening')} value={fmtInt(cards.opening || 0)} tone="plum" />
                            <StatCard label={t('Stock In')} value={fmtInt(cards.stock_in || 0)} tone="ok" />
                            <StatCard label={t('Stock Out')} value={fmtInt(cards.stock_out || 0)} tone="warn" />
                            <StatCard label={t('Closing')} value={fmtInt(cards.closing || 0)} tone="plum" />
                            <StatCard label={t('Adjustment')} value={fmtInt(cards.adjustment || 0)} />
                            <StatCard label={t('Damage-Lost')} value={fmtInt(cards.damage || 0)} tone={cards.damage > 0 ? 'bad' : 'ok'} />
                        </div>

                        <div className="ord-toolbar">
                            <div className="ord-search-wrap">
                                <Search size={15} className="ord-search-ic" aria-hidden="true" />
                                <input
                                    className="sn-input ord-search-inp"
                                    placeholder={t('SKU / Variant / Product')}
                                    value={search}
                                    onChange={(e) => setSearch(e.target.value)}
                                    onKeyDown={(e) => e.key === 'Enter' && apply()}
                                />
                            </div>
                            <select
                                className="sn-select sm:w-48"
                                value={type}
                                onChange={(e) => { setType(e.target.value); apply({ type: e.target.value }); }}
                            >
                                <option value="">{t('All movement types')}</option>
                                {TYPES.map((x) => <option key={x} value={x}>{t(TYPE_LABEL[x])}</option>)}
                            </select>
                            <select
                                className="sn-select sm:w-40"
                                value={direction}
                                onChange={(e) => { setDirection(e.target.value); apply({ direction: e.target.value }); }}
                            >
                                <option value="">{t('All directions')}</option>
                                <option value="in">{t('In')}</option>
                                <option value="out">{t('Out')}</option>
                            </select>
                            <select className="sn-select sm:w-48" value={supplier} onChange={(e) => { setSupplier(e.target.value); apply({ supplier: e.target.value }); }}>
                                <option value="">{t('All suppliers')}</option>
                                {(suppliers || []).map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
                            </select>
                            <button type="button" className="sn-btn" onClick={() => apply()}>{t('Filter')}</button>
                        </div>

                        <div className="grid gap-4 xl:grid-cols-[1fr_240px] items-start">
                            <div>
                                {list.length === 0 ? (
                                    <div className="sn-card p-6">
                                        <EmptyState icon={BookOpen} title={t('No movements found')} description={t('Ledger movements are recorded automatically whenever orders ship or stock is adjusted.')} />
                                    </div>
                                ) : (
                                    <>
                                        <div className="ord-desk-wrap sn-card p-0 overflow-hidden">
                                            <div className="sn-table-wrap">
                                                <table className="sn-table whitespace-nowrap">
                                                    <thead>
                                                        <tr>
                                                            {[t('Date & Time'), t('Image'), t('Product'), t('SKU'), t('Movement Type'), t('Direction'), t('Qty'), t('Previous Stock'), t('New Stock'), t('Unit Cost'), t('Value Impact'), t('Reference'), t('Supplier'), t('Warehouse'), t('Updated By'), t('Reason'), t('Note'), t('Status')].map((h) => (
                                                                <th key={h}>{h}</th>
                                                            ))}
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        {list.map((r) => {
                                                            const isIn = r.direction === 'In'; const isOut = r.direction === 'Out';
                                                            return (
                                                                <tr key={r.id}>
                                                                    <td className="text-xs">{r.created_at}</td>
                                                                    <td><ProductThumb src={r.product?.image} alt={r.product?.name || ''} size={34} /></td>
                                                                    <td className="font-bold">{r.product?.name || '—'}</td>
                                                                    <td className="inv-mono text-xs">{r.product?.sku || '—'}</td>
                                                                    <td><span className="sn-badge neutral">{t(TYPE_LABEL[r.type] || r.type)}</span></td>
                                                                    <td>
                                                                        <span className={`sn-badge ${isIn ? 'ok' : 'bad'}`}>
                                                                            {isIn ? <ArrowUpRight size={11} aria-hidden="true" /> : <ArrowDownRight size={11} aria-hidden="true" />}
                                                                            {t(r.direction || 'Out')}
                                                                        </span>
                                                                    </td>
                                                                    <td className="sn-num font-extrabold" style={{ color: isIn ? 'var(--ok)' : 'var(--bad)' }}>
                                                                        {isIn ? '+' : isOut ? '−' : ''}{toLocaleDigits(r.qty)}
                                                                    </td>
                                                                    <td className="sn-num">{r.prev_stock ?? '—'}</td>
                                                                    <td className="sn-num font-bold">{r.new_stock ?? '—'}</td>
                                                                    <td className="sn-num">{r.unit_cost !== null && r.unit_cost !== undefined ? fmt(r.unit_cost) : '—'}</td>
                                                                    <td className="sn-num font-semibold" style={{ color: Number(r.value_impact) >= 0 ? 'var(--ok)' : 'var(--bad)' }}>
                                                                        {r.value_impact !== null && r.value_impact !== undefined ? fmt(r.value_impact) : '—'}
                                                                    </td>
                                                                    <td>
                                                                        <div className="flex items-center gap-1">
                                                                            <span className="inv-mono text-xs">{r.reference || '—'}</span>
                                                                            {r.reference && <CopyButton value={r.reference} compact />}
                                                                        </div>
                                                                    </td>
                                                                    <td className="text-xs">{r.supplier ? r.supplier.name : '—'}</td>
                                                                    <td className="text-xs">{r.branch || '—'}</td>
                                                                    <td className="text-xs">{r.updated_by || '—'}</td>
                                                                    <td className="text-xs">{r.reason || '—'}</td>
                                                                    <td className="text-xs" style={{ color: 'var(--mut)' }}>{r.note || '—'}</td>
                                                                    <td><span className="sn-badge ok">{t(r.status || 'Posted')}</span></td>
                                                                </tr>
                                                            );
                                                        })}
                                                    </tbody>
                                                </table>
                                            </div>
                                        </div>

                                        <div className="ord-mobile-list">
                                            {list.map((r) => {
                                                const isIn = r.direction === 'In'; const isOut = r.direction === 'Out';
                                                return (
                                                    <div key={r.id} className={`ord-mcard ${isIn ? 'is-st-delivered' : 'is-st-returned'}`}>
                                                        <div className="ord-mcard-head">
                                                            <div className="flex items-center gap-2.5 min-w-0">
                                                                <ProductThumb src={r.product?.image} alt={r.product?.name || ''} size={38} />
                                                                <div className="min-w-0">
                                                                    <div className="font-bold text-sm truncate">{r.product?.name || '—'}</div>
                                                                    <div className="inv-mono text-[11px]" style={{ color: 'var(--mut)' }}>{r.created_at}</div>
                                                                </div>
                                                            </div>
                                                            <span className={`sn-badge ${isIn ? 'ok' : 'bad'}`}>
                                                                {isIn ? '+' : isOut ? '−' : ''}{toLocaleDigits(r.qty)}
                                                            </span>
                                                        </div>
                                                        <div className="ord-mcard-body">
                                                            <div className="ord-mcard-grid">
                                                                <div>
                                                                    <div className="text-[11px]" style={{ color: 'var(--mut)' }}>{t('Type')}</div>
                                                                    <b className="text-xs">{t(TYPE_LABEL[r.type] || r.type)}</b>
                                                                </div>
                                                                <div>
                                                                    <div className="text-[11px]" style={{ color: 'var(--mut)' }}>{t('Balance')}</div>
                                                                    <b className="sn-num text-xs">{toLocaleDigits(r.prev_stock ?? 0)} → {toLocaleDigits(r.new_stock ?? 0)}</b>
                                                                </div>
                                                            </div>
                                                            <div className="text-xs" style={{ color: 'var(--mut)' }}>
                                                                {r.reason || r.note || r.branch} · {r.updated_by}
                                                            </div>
                                                        </div>
                                                    </div>
                                                );
                                            })}
                                        </div>
                                    </>
                                )}
                            </div>

                            <div className="space-y-3">
                                <StatCard label={t('Total Movements')} value={fmtInt(rail.total_movements || 0)} tone="plum" />
                                <StatCard label={t('Manual Adjustments Today')} value={fmtInt(rail.manual_today || 0)} tone="warn" />
                                <StatCard label={t('Stock Accuracy')} value={`${toLocaleDigits(rail.accuracy ?? 100)}%`} tone="ok" />
                            </div>
                        </div>

                        <div className="flex items-center justify-between text-sm">
                            <span className="sn-num" style={{ color: 'var(--mut)' }}>
                                {toLocaleDigits(rows.from || 0)} – {toLocaleDigits(rows.to || 0)} / {toLocaleDigits(rows.total || 0)}
                            </span>
                            <div className="flex gap-2">
                                <button type="button" className="sn-btn sm" disabled={!rows.prev_page_url} onClick={() => rows.prev_page_url && router.get(rows.prev_page_url, {}, { preserveState: true })}>{t('Previous')}</button>
                                <button type="button" className="sn-btn sm" disabled={!rows.next_page_url} onClick={() => rows.next_page_url && router.get(rows.next_page_url, {}, { preserveState: true })}>{t('Next')}</button>
                            </div>
                        </div>
                    </div>
                )}

                {tab === 'Stock Integrity' && (
                    <div className="space-y-4">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <h2 style={{ margin: 0, fontSize: 17, fontWeight: 800 }}>{t('Stock Integrity')}</h2>
                                <div className="text-xs" style={{ color: 'var(--mut)' }}>
                                    {t('Stock Accuracy')}: <b className="sn-num" style={{ color: 'var(--ink)' }}>{toLocaleDigits(rail.accuracy ?? 100)}%</b>
                                </div>
                            </div>
                            <button type="button" className="sn-btn" onClick={() => router.reload({ preserveScroll: true })}>
                                <RefreshCw size={14} aria-hidden="true" />
                                <span>{t('Run scan now')}</span>
                            </button>
                        </div>

                        {findings.length === 0 ? (
                            <div className="sn-card p-6">
                                <EmptyState icon={CheckCircle2} title={t('Ledger and stock agree')} description={t('No integrity problems found across your active catalog.')} />
                            </div>
                        ) : (
                            <div className="sn-card p-0 overflow-hidden">
                                <div className="sn-table-wrap">
                                    <table className="sn-table">
                                        <thead>
                                            <tr>
                                                <th>{t('Check')}</th>
                                                <th>{t('Severity')}</th>
                                                <th>{t('Finding')}</th>
                                                <th>{t('Status')}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {findings.map((f, i) => (
                                                <tr key={i}>
                                                    <td className="font-bold">{f.kind}</td>
                                                    <td>
                                                        <span className="sn-badge warn">
                                                            <AlertTriangle size={11} aria-hidden="true" />
                                                            {t('Warning')}
                                                        </span>
                                                    </td>
                                                    <td><b>{f.product}</b> ({f.sku}) — {f.text}</td>
                                                    <td><span className="sn-badge neutral">{t('Open')}</span></td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        )}
                    </div>
                )}
            </div>

            {adjustOpen && <AddAdjustment products={products} close={() => setAdjustOpen(false)} />}
        </AppLayout>
    );
}

function AddAdjustment({ products, close }) {
    const [productId, setProductId] = useState('');
    const [delta, setDelta] = useState('');
    const [reason, setReason] = useState('Manual Adjustment');
    const [note, setNote] = useState('');

    const chosen = (products || []).find((p) => String(p.id) === String(productId));
    const d = parseInt(delta, 10);
    const projected = chosen ? Math.max(0, (Number(chosen.stock_qty) || 0) + (Number.isNaN(d) ? 0 : d)) : null;

    const submit = () => {
        if (!productId || !d) return;
        router.post(`/inventory/products/${productId}/adjust`, { delta: d, reason, note }, { preserveScroll: true, onSuccess: close });
    };

    return (
        <div className="overlay" onClick={close}>
            <div className="modal sn-modal" style={{ maxWidth: 480, width: '92vw', padding: 0 }} onClick={(e) => e.stopPropagation()}>
                <div className="sn-modal-head">
                    <div className="flex items-center gap-2">
                        <span className="inv-modal-ic"><ArrowUpDown size={16} aria-hidden="true" /></span>
                        <h3 className="sn-modal-title">{t('Add Adjustment')}</h3>
                    </div>
                    <button type="button" className="sn-icon-btn" onClick={close} aria-label={t('Close')}>
                        <X size={16} aria-hidden="true" />
                    </button>
                </div>
                <div className="sn-modal-body space-y-3">
                    <p className="text-xs" style={{ color: 'var(--mut)', margin: 0 }}>
                        {t('Every adjustment is written to the ledger with the balance before and after.')}
                    </p>
                    <div className="inv-field">
                        <label className="inv-label">{t('Product')}</label>
                        <select className="sn-select" value={productId} onChange={(e) => setProductId(e.target.value)}>
                            <option value="">{t('Select product')}</option>
                            {(products || []).map((p) => (
                                <option key={p.id} value={p.id}>
                                    {p.name} ({p.sku}) - {t('Stock')}: {p.stock_qty}
                                </option>
                            ))}
                        </select>
                    </div>
                    {chosen && (
                        <div className="rounded-lg border p-2.5 flex items-center justify-between text-xs" style={{ borderColor: 'var(--line)', background: 'var(--track-bg)' }}>
                            <span>{t('Current')}: <b className="sn-num">{toLocaleDigits(chosen.stock_qty)}</b></span>
                            <span>{t('After adjustment')}: <b className="sn-num" style={{ color: projected === 0 ? 'var(--bad)' : 'var(--ok)' }}>{toLocaleDigits(projected)}</b></span>
                        </div>
                    )}
                    <div className="inv-field">
                        <label className="inv-label">{t('Quantity Change (+ / -)')}</label>
                        <input className="sn-input sn-num" type="number" placeholder="+10 / -5" value={delta} onChange={(e) => setDelta(e.target.value)} />
                    </div>
                    <div className="inv-field">
                        <label className="inv-label">{t('Reason')}</label>
                        <input className="sn-input" placeholder={t('Reason')} value={reason} onChange={(e) => setReason(e.target.value)} />
                    </div>
                    <div className="inv-field">
                        <label className="inv-label">{t('Note')}</label>
                        <input className="sn-input" placeholder={t('Note')} value={note} onChange={(e) => setNote(e.target.value)} />
                    </div>
                </div>
                <div className="sn-modal-foot">
                    <button type="button" className="sn-btn" onClick={close}>{t('Cancel')}</button>
                    <button type="button" className="sn-btn sn-btn-pri" disabled={!productId || !d} onClick={submit}>{t('Save Adjustment')}</button>
                </div>
            </div>
        </div>
    );
}
