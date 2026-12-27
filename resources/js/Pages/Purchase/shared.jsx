import { Link, useForm } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import {
    Calculator,
    Check,
    ChevronRight,
    CreditCard,
    Minus,
    Package,
    Plus,
    Search,
    Trash2,
    X,
} from 'lucide-react';
import Spinner from '@/Components/Spinner';
import ProductThumb from '@/Components/Inventory/ProductThumb';
import StockBadge from '@/Components/Inventory/StockBadge';
import {
    calcPurchaseSummary,
    calcWeightedAverageCost,
    getStockHealth,
} from '@/Pages/Inventory/inventoryHelpers';
import { t } from '@/lib/i18n';
import { tk, toLocaleDigits } from '@/lib/money';

export const fmt = (n) => tk(n);

export const fmtDate = (iso) => {
    if (!iso) return '-';
    const d = new Date(`${iso}T00:00:00`);
    return Number.isNaN(d.getTime())
        ? iso
        : d.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' });
};

export const dhakaToday = () => new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Dhaka' });

export function PaymentStatusPill({ total = 0, paid = 0, due = null }) {
    const cleanTotal = Math.max(0, Number(total) || 0);
    const cleanPaid = Math.max(0, Number(paid) || 0);
    const cleanDue = due !== null ? Math.max(0, Number(due) || 0) : Math.max(0, cleanTotal - cleanPaid);

    if (cleanTotal <= 0 || cleanDue <= 0.005) {
        return (
            <span className="pur-sh-pill is-full">
                <span className="pur-sh-dot is-full" aria-hidden="true" />
                <span>{t('Full Paid')}</span>
            </span>
        );
    }
    if (cleanPaid > 0.005) {
        return (
            <span className="pur-sh-pill is-partial">
                <span className="pur-sh-dot is-partial" aria-hidden="true" />
                <span>{t('Partially Paid')}</span>
            </span>
        );
    }
    return (
        <span className="pur-sh-pill is-unpaid">
            <span className="pur-sh-dot is-unpaid" aria-hidden="true" />
            <span>{t('Unpaid')}</span>
        </span>
    );
}

/** Crisp shadcn page header with optional breadcrumb */
export function PageHead({ title, subtitle = '', crumb = null, children }) {
    return (
        <header className="pur-sh-head">
            <div className="min-w-0">
                {crumb && (
                    <div className="pur-sh-crumb">
                        <Link href={crumb.href}>{t(crumb.label)}</Link>
                        <ChevronRight size={12} aria-hidden="true" />
                        <span>{title}</span>
                    </div>
                )}
                <h1 className="pur-sh-title">{title}</h1>
                {subtitle && <p className="pur-sh-sub">{subtitle}</p>}
            </div>
            {children && <div className="pur-sh-actions">{children}</div>}
        </header>
    );
}

/**
 * Unified shadcn command-style product picker:
 * ONE clean search input (Name, SKU, or code) + stock filter pills + 2-column compact tile grid.
 */
export function ProductPicker({ products = [], onPick, pickedIds = [], headerAction = null }) {
    const [q, setQ] = useState('');
    const [filter, setFilter] = useState('all'); // 'all' | 'low' | 'out'

    const rows = useMemo(() => {
        const needle = q.trim().toLowerCase();
        const tokens = needle ? needle.split(/\s+/).filter(Boolean) : [];
        return products.filter((p) => {
            const stock = Number(p.stock ?? p.stock_qty ?? 0);
            const alertAt = Number(p.alert_qty ?? 10);
            if (filter === 'out' && stock > 0) return false;
            if (filter === 'low' && (stock <= 0 || stock > alertAt)) return false;
            if (tokens.length === 0) return true;
            const hay = `${p.name || ''} ${p.sku || ''} ${p.barcode || ''}`.toLowerCase();
            return tokens.every((tok) => hay.includes(tok));
        });
    }, [products, q, filter]);

    const lowCount = useMemo(
        () => products.filter((p) => {
            const s = Number(p.stock ?? p.stock_qty ?? 0);
            return s > 0 && s <= Number(p.alert_qty ?? 10);
        }).length,
        [products],
    );
    const outCount = useMemo(
        () => products.filter((p) => Number(p.stock ?? p.stock_qty ?? 0) <= 0).length,
        [products],
    );

    return (
        <div className="pur-sh-card">
            <div className="pur-sh-card-head">
                <div>
                    <div className="pur-sh-card-title">{t('Add Products to Bill')}</div>
                    <div className="pur-sh-card-desc">
                        {t('Search by product name or SKU, then click any item to add it to the bill below.')}
                    </div>
                </div>
                <div className="flex items-center gap-2.5 flex-wrap">
                    <span className="text-xs font-semibold sn-num" style={{ color: 'var(--mut)' }}>
                        {toLocaleDigits(rows.length)} / {toLocaleDigits(products.length)} {t('products')}
                    </span>
                    {headerAction}
                </div>
            </div>

            <div className="pur-sh-card-body space-y-3">
                <div className="pur-sh-search-row">
                    <div className="pur-sh-search-box">
                        <Search size={14} className="pur-sh-search-ic" aria-hidden="true" />
                        <input
                            type="text"
                            className="pur-sh-search-inp"
                            placeholder={t('Search product by name, SKU, or code...')}
                            aria-label={t('Search product by name, SKU, or code...')}
                            value={q}
                            onChange={(e) => setQ(e.target.value)}
                        />
                        {q && (
                            <button
                                type="button"
                                onClick={() => setQ('')}
                                aria-label={t('Clear')}
                                style={{
                                    position: 'absolute',
                                    right: 8,
                                    top: '50%',
                                    transform: 'translateY(-50%)',
                                    border: 'none',
                                    background: 'transparent',
                                    color: 'var(--mut)',
                                    cursor: 'pointer',
                                    padding: 2,
                                }}
                            >
                                <X size={14} />
                            </button>
                        )}
                    </div>

                    <div className="pur-sh-filter-pills" role="tablist" aria-label={t('Stock filter')}>
                        {[
                            { key: 'all', label: t('All'), count: products.length },
                            { key: 'low', label: t('Low Stock'), count: lowCount },
                            { key: 'out', label: t('Out of Stock'), count: outCount },
                        ].map((tab) => (
                            <button
                                key={tab.key}
                                type="button"
                                role="tab"
                                aria-selected={filter === tab.key}
                                className={`pur-sh-filter-pill ${filter === tab.key ? 'is-act' : ''}`}
                                onClick={() => setFilter(tab.key)}
                            >
                                {tab.label} ({toLocaleDigits(tab.count)})
                            </button>
                        ))}
                    </div>
                </div>

                <div className="pur-sh-catalog">
                    {rows.map((p) => {
                        const picked = pickedIds.includes(p.id);
                        const health = getStockHealth({ stock_qty: p.stock ?? p.stock_qty ?? 0, alert_qty: p.alert_qty ?? 10 });

                        return (
                            <button
                                key={p.id}
                                type="button"
                                className={`pur-sh-prod-tile ${picked ? 'is-picked' : ''}`}
                                disabled={picked}
                                onClick={() => onPick(p)}
                            >
                                <ProductThumb
                                    src={p.image}
                                    alt={p.name}
                                    size={36}
                                    statusTone={health.tone === 'bad' ? 'bad' : health.tone === 'warn' ? 'warn' : null}
                                />
                                <div className="flex-1 min-w-0">
                                    <div className="text-[13px] font-semibold truncate" style={{ color: 'var(--ink)' }}>
                                        {p.name}
                                    </div>
                                    <div className="flex flex-wrap items-center gap-1.5 text-[11px] mt-0.5" style={{ color: 'var(--mut)' }}>
                                        <span className="inv-mono font-semibold">{p.sku || '-'}</span>
                                        <span>·</span>
                                        <span className="sn-num">
                                            {t('Cost')}: <b style={{ color: 'var(--ink)' }}>{p.cost > 0 ? fmt(p.cost) : '-'}</b>
                                        </span>
                                    </div>
                                </div>
                                <StockBadge item={{ stock_qty: p.stock ?? p.stock_qty ?? 0, alert_qty: p.alert_qty ?? 10 }} compact />
                                <span className="pur-sh-prod-add" aria-hidden="true">
                                    {picked ? <Check size={13} strokeWidth={2.4} /> : <Plus size={14} strokeWidth={2.2} />}
                                </span>
                            </button>
                        );
                    })}
                    {rows.length === 0 && (
                        <div className="col-span-full py-8 text-center text-sm" style={{ color: 'var(--mut)' }}>
                            {t('No matching products found.')}
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}

/** Inline live bill line-items table with stepper qty, unit cost, WAC delta pill & remove action */
export function ItemsTable({ lines, setLines }) {
    const summary = calcPurchaseSummary(lines);
    const set = (id, field, v) => setLines(lines.map((l) => (l.product_id === id ? { ...l, [field]: v } : l)));
    const bumpQty = (id, delta) => setLines(
        lines.map((l) => (l.product_id === id ? { ...l, qty: Math.max(1, (Number(l.qty) || 1) + delta) } : l)),
    );
    const remove = (id) => setLines(lines.filter((l) => l.product_id !== id));

    return (
        <div className="pur-sh-card">
            <div className="pur-sh-card-head">
                <div>
                    <div className="pur-sh-card-title">{t('Bill Line Items')}</div>
                    <div className="pur-sh-card-desc">
                        {t('Adjust quantities and unit costs to preview updated weighted average cost.')}
                    </div>
                </div>
                <span className="text-xs font-bold sn-num" style={{ color: '#411550' }}>
                    {toLocaleDigits(summary.lineCount)} {t('items')} · {toLocaleDigits(summary.totalQty)} {t('pcs')}
                </span>
            </div>

            {lines.length === 0 ? (
                <div className="py-10 px-6 text-center space-y-2">
                    <div
                        className="mx-auto w-10 h-10 rounded-xl flex items-center justify-center"
                        style={{ background: 'rgba(65, 21, 80, 0.07)', color: '#411550' }}
                    >
                        <Package size={18} aria-hidden="true" />
                    </div>
                    <div className="text-sm font-semibold" style={{ color: 'var(--ink)' }}>
                        {t('No products added to this bill yet')}
                    </div>
                    <div className="text-xs" style={{ color: 'var(--mut)' }}>
                        {t('Click any product from the catalog above to start building this purchase bill.')}
                    </div>
                </div>
            ) : (
                <>
                    <div className="sn-table-wrap">
                        <table className="sn-table">
                            <thead>
                                <tr>
                                    <th>{t('Product')}</th>
                                    <th>{t('Qty')}</th>
                                    <th>{t('Unit Cost')}</th>
                                    <th>{t('New Avg Cost')}</th>
                                    <th style={{ textAlign: 'right' }}>{t('Line Total')}</th>
                                    <th style={{ width: 42 }}></th>
                                </tr>
                            </thead>
                            <tbody>
                                {lines.map((l) => {
                                    const nextWac = calcWeightedAverageCost(l.current_stock ?? 0, l.current_cost, l.qty, l.unit_cost);
                                    const lineTotal = (Number(l.qty) || 0) * (Number(l.unit_cost) || 0);
                                    return (
                                        <tr key={l.product_id}>
                                            <td>
                                                <div className="font-semibold text-[13px]" style={{ color: 'var(--ink)' }}>{l.name}</div>
                                                <div className="inv-mono text-[11px]" style={{ color: 'var(--mut)' }}>
                                                    {l.sku} · {t('On hand')}: {toLocaleDigits(l.current_stock ?? 0)}
                                                </div>
                                            </td>
                                            <td>
                                                <div className="pur-sh-stepper">
                                                    <button type="button" aria-label={t('Decrease')} onClick={() => bumpQty(l.product_id, -1)}>
                                                        <Minus size={12} />
                                                    </button>
                                                    <input
                                                        type="number"
                                                        min="1"
                                                        className="sn-num"
                                                        value={l.qty}
                                                        onChange={(e) => set(l.product_id, 'qty', e.target.value)}
                                                    />
                                                    <button type="button" aria-label={t('Increase')} onClick={() => bumpQty(l.product_id, 1)}>
                                                        <Plus size={12} />
                                                    </button>
                                                </div>
                                            </td>
                                            <td>
                                                <input
                                                    className="sn-input sn-num"
                                                    type="number"
                                                    min="0"
                                                    step="any"
                                                    style={{ width: 108, height: 34, padding: '0 10px', fontSize: 13 }}
                                                    value={l.unit_cost}
                                                    onChange={(e) => set(l.product_id, 'unit_cost', e.target.value)}
                                                />
                                            </td>
                                            <td>
                                                {nextWac !== null ? (
                                                    <span className="pur-wac-pill sn-num">
                                                        <Calculator size={12} aria-hidden="true" />
                                                        <span>{fmt(nextWac)}</span>
                                                    </span>
                                                ) : (
                                                    <span className="sn-num text-xs" style={{ color: 'var(--mut)' }}>-</span>
                                                )}
                                            </td>
                                            <td className="sn-num font-bold" style={{ textAlign: 'right', color: 'var(--ink)' }}>
                                                {fmt(lineTotal)}
                                            </td>
                                            <td>
                                                <button
                                                    type="button"
                                                    className="sn-icon-btn"
                                                    aria-label={t('Remove')}
                                                    onClick={() => remove(l.product_id)}
                                                >
                                                    <Trash2 size={14} aria-hidden="true" />
                                                </button>
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                    <div
                        className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 border-t"
                        style={{ borderColor: 'var(--line)', background: 'var(--track-bg)' }}
                    >
                        <div className="text-xs font-medium" style={{ color: 'var(--mut)' }}>
                            {toLocaleDigits(summary.lineCount)} {t('line items')} · {toLocaleDigits(summary.totalQty)} {t('units')}
                        </div>
                        <div className="text-sm font-bold sn-num" style={{ color: 'var(--ink)' }}>
                            {t('Subtotal')}: {fmt(summary.totalAmount)}
                        </div>
                    </div>
                </>
            )}
        </div>
    );
}

/** Pay form modal styled with shadcn/ui #411550 tokens */
export function PayModal({ title, due, accounts = [], today, action, onClose }) {
    const form = useForm({ amount: due || '', account_id: accounts[0]?.id || '', date: today, note: '' });

    return (
        <div className="overlay" onClick={onClose}>
            <div className="modal sn-modal" style={{ maxWidth: 460, width: '92vw', padding: 0 }} onClick={(e) => e.stopPropagation()}>
                <div className="sn-modal-head">
                    <div className="flex items-center gap-2.5">
                        <span className="pur-sh-kpi-ic"><CreditCard size={15} aria-hidden="true" /></span>
                        <div>
                            <h3 className="sn-modal-title">{title}</h3>
                            <div className="sn-modal-sub sn-num">
                                {t('Remaining Due')}: <b style={{ color: '#be123c' }}>{fmt(due)}</b>
                            </div>
                        </div>
                    </div>
                    <button type="button" className="sn-icon-btn" onClick={onClose} aria-label={t('Close')}>
                        <X size={16} aria-hidden="true" />
                    </button>
                </div>

                <form onSubmit={(e) => { e.preventDefault(); form.post(action, { onSuccess: onClose }); }}>
                    <div className="sn-modal-body space-y-3">
                        <div className="inv-field">
                            <label className="inv-label">{t('Payment Amount')}</label>
                            <input
                                className="sn-input sn-num"
                                type="number"
                                min="0.01"
                                step="any"
                                value={form.data.amount}
                                onChange={(e) => form.setData('amount', e.target.value)}
                                required
                            />
                        </div>
                        <div className="inv-field">
                            <label className="inv-label">{t('Pay From Account')}</label>
                            <select
                                className="sn-select"
                                value={form.data.account_id}
                                onChange={(e) => form.setData('account_id', e.target.value)}
                                required
                            >
                                {accounts.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
                            </select>
                            {accounts.length === 0 && (
                                <div className="text-xs font-semibold" style={{ color: 'var(--bad)' }}>{t('Add a Finance account first')}</div>
                            )}
                        </div>
                        <div className="inv-field">
                            <label className="inv-label">{t('Payment Date')}</label>
                            <input
                                className="sn-input"
                                type="date"
                                value={form.data.date}
                                onChange={(e) => form.setData('date', e.target.value)}
                                required
                            />
                        </div>
                        <div className="inv-field">
                            <label className="inv-label">{t('Note')}</label>
                            <input
                                className="sn-input"
                                placeholder={t('Reference or receipt note...')}
                                value={form.data.note}
                                onChange={(e) => form.setData('note', e.target.value)}
                            />
                        </div>
                    </div>

                    <div className="sn-modal-foot">
                        <button type="button" className="sn-btn" onClick={onClose}>{t('Cancel')}</button>
                        <button
                            type="submit"
                            className="sn-btn sn-btn-pri"
                            style={{ background: '#411550', borderColor: '#411550' }}
                            disabled={form.processing || accounts.length === 0}
                        >
                            {form.processing && <Spinner color="#fff" />}
                            <span>{form.processing ? t('Saving...') : t('Confirm Payment')}</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    );
}
