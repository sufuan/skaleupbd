import { Link, useForm } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { Calculator, CreditCard, Search, Trash2, X } from 'lucide-react';
import { PageHeader } from '@/Components/UI/DesignSystem';
import ProductThumb from '@/Components/Inventory/ProductThumb';
import StockBadge from '@/Components/Inventory/StockBadge';
import Spinner from '@/Components/Spinner';
import { calcPurchaseSummary, calcWeightedAverageCost, getStockHealth } from '@/Pages/Inventory/inventoryHelpers';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';

export const fmt = (n) => toLocaleDigits('৳' + Number(Math.round(Number(n) || 0)).toLocaleString('en-IN'));

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
export const fmtDate = (iso) => {
    if (!iso) return '—';
    const [y, m, d] = String(iso).slice(0, 10).split('-').map(Number);
    if (!y || !m || !d) return toLocaleDigits(iso);
    return toLocaleDigits(`${d} ${MONTHS[m - 1]} ${y}`);
};

export const dhakaToday = () => new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Dhaka' });

export function PageHead({ title, subtitle = '', children }) {
    return (
        <PageHeader
            title={title}
            subtitle={subtitle}
            action={children}
        />
    );
}

export function GuideBtn() {
    return null;
}

export function ProductPicker({ products = [], onPick, pickedIds = [] }) {
    const [skuQ, setSkuQ] = useState('');
    const [nameQ, setNameQ] = useState('');

    const rows = useMemo(() => products.filter((p) => (
        (!skuQ || String(p.sku || '').toLowerCase().includes(skuQ.toLowerCase()))
        && (!nameQ || p.name.toLowerCase().includes(nameQ.toLowerCase()))
    )), [products, skuQ, nameQ]);

    return (
        <div className="sn-card p-4 space-y-3">
            <div>
                <div className="font-bold text-sm" style={{ color: 'var(--ink)' }}>{t('Click To Add Products')}</div>
                <div className="text-xs" style={{ color: 'var(--mut)' }}>{t('Out of stock and low stock items are sorted to the top for faster restocking.')}</div>
            </div>

            <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                <div className="inv-field">
                    <label className="inv-label">{t('Code/sku')}</label>
                    <div className="relative flex items-center">
                        <Search
                            size={14}
                            aria-hidden="true"
                            className="pointer-events-none absolute left-3"
                            style={{ color: 'var(--mut2)' }}
                        />
                        <input
                            className="sn-input w-full"
                            style={{ paddingLeft: 32 }}
                            placeholder={t('Type to Search..')}
                            value={skuQ}
                            onChange={(e) => setSkuQ(e.target.value)}
                        />
                    </div>
                </div>
                <div className="inv-field">
                    <label className="inv-label">{t('Name')}</label>
                    <input
                        className="sn-input w-full"
                        placeholder={t('Type to Search..')}
                        value={nameQ}
                        onChange={(e) => setNameQ(e.target.value)}
                    />
                </div>
            </div>

            <div className="pur-pick-scroll">
                {rows.map((p) => {
                    const picked = pickedIds.includes(p.id);
                    const health = getStockHealth({ stock_qty: p.stock ?? p.stock_qty ?? 0, alert_qty: p.alert_qty ?? 10 });
                    const rowTone = health.state === 'out' || health.state === 'negative'
                        ? 'is-out'
                        : (health.state === 'low' || health.state === 'critical')
                            ? 'is-low'
                            : '';

                    return (
                        <button
                            key={p.id}
                            type="button"
                            className={`pur-pick-item ${rowTone}`}
                            disabled={picked}
                            onClick={() => onPick(p)}
                        >
                            <ProductThumb
                                src={p.image}
                                alt={p.name}
                                size={40}
                                statusTone={health.tone === 'bad' ? 'bad' : health.tone === 'warn' ? 'warn' : null}
                            />
                            <div className="flex-1 min-w-0">
                                <div className="font-bold text-sm truncate" style={{ color: 'var(--ink)' }}>{p.name}</div>
                                <div className="flex flex-wrap items-center gap-2 text-xs mt-0.5" style={{ color: 'var(--mut)' }}>
                                    <span className="inv-mono font-semibold">{p.sku}</span>
                                    <span>·</span>
                                    <span className="sn-num">
                                        {t('Last Cost')}: <b style={{ color: 'var(--ink)' }}>{p.cost > 0 ? fmt(p.cost) : '—'}</b>
                                    </span>
                                </div>
                            </div>
                            <StockBadge item={{ stock_qty: p.stock ?? p.stock_qty ?? 0, alert_qty: p.alert_qty ?? 10 }} compact />
                        </button>
                    );
                })}
                {rows.length === 0 && (
                    <div className="text-sm py-6 text-center" style={{ color: 'var(--mut)' }}>{t('No products found')}</div>
                )}
            </div>
        </div>
    );
}

/** Selected-items table (qty + unit cost + real Weighted Avg Cost preview + line total). */
export function ItemsTable({ lines, setLines }) {
    const summary = calcPurchaseSummary(lines);
    const set = (id, field, v) => setLines(lines.map((l) => (l.product_id === id ? { ...l, [field]: v } : l)));
    const remove = (id) => setLines(lines.filter((l) => l.product_id !== id));

    if (lines.length === 0) return null;

    return (
        <div className="sn-card p-0 overflow-hidden mt-4">
            <div className="sn-table-wrap">
                <table className="sn-table">
                    <thead>
                        <tr>
                            <th>{t('Product')}</th>
                            <th>{t('Qty')}</th>
                            <th>{t('Unit cost')}</th>
                            <th>{t('New Weighted Avg Cost')}</th>
                            <th>{t('Line total')}</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        {lines.map((l) => {
                            const nextWac = calcWeightedAverageCost(l.current_stock ?? 0, l.current_cost, l.qty, l.unit_cost);
                            return (
                                <tr key={l.product_id}>
                                    <td>
                                        <div className="font-bold text-sm">{l.name}</div>
                                        <div className="inv-mono text-xs" style={{ color: 'var(--mut)' }}>
                                            {l.sku} · {t('On hand')}: {toLocaleDigits(l.current_stock ?? 0)}
                                        </div>
                                    </td>
                                    <td>
                                        <input
                                            className="sn-input sn-num"
                                            type="number"
                                            min="1"
                                            style={{ width: 88 }}
                                            value={l.qty}
                                            onChange={(e) => set(l.product_id, 'qty', e.target.value)}
                                        />
                                    </td>
                                    <td>
                                        <input
                                            className="sn-input sn-num"
                                            type="number"
                                            min="0"
                                            step="any"
                                            style={{ width: 118 }}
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
                                            <span className="sn-num text-xs" style={{ color: 'var(--mut)' }}>—</span>
                                        )}
                                    </td>
                                    <td className="sn-num font-extrabold">
                                        {fmt((Number(l.qty) || 0) * (Number(l.unit_cost) || 0))}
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
            <div className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 border-t" style={{ borderColor: 'var(--line)', background: 'var(--track-bg)' }}>
                <div className="text-xs" style={{ color: 'var(--mut)' }}>
                    {toLocaleDigits(summary.lineCount)} {t('items')} · {toLocaleDigits(summary.totalQty)} {t('pcs')}
                </div>
                <div className="text-base font-extrabold sn-num" style={{ color: 'var(--ink)' }}>
                    {t('Total')} {fmt(summary.totalAmount)}
                </div>
            </div>
        </div>
    );
}

/** Pay form modal upgraded to Scalenow Bd design system */
export function PayModal({ title, due, accounts = [], today, action, onClose }) {
    const form = useForm({ amount: due || '', account_id: accounts[0]?.id || '', date: today, note: '' });

    return (
        <div className="overlay" onClick={onClose}>
            <div className="modal sn-modal" style={{ maxWidth: 460, width: '92vw', padding: 0 }} onClick={(e) => e.stopPropagation()}>
                <div className="sn-modal-head">
                    <div className="flex items-center gap-2">
                        <span className="inv-modal-ic"><CreditCard size={16} aria-hidden="true" /></span>
                        <div>
                            <h3 className="sn-modal-title">{title}</h3>
                            <div className="sn-modal-sub sn-num">{t('Due')}: <b style={{ color: 'var(--bad)' }}>{fmt(due)}</b></div>
                        </div>
                    </div>
                    <button type="button" className="sn-icon-btn" onClick={onClose} aria-label={t('Close')}>
                        <X size={16} aria-hidden="true" />
                    </button>
                </div>

                <form onSubmit={(e) => { e.preventDefault(); form.post(action, { onSuccess: onClose }); }}>
                    <div className="sn-modal-body space-y-3">
                        <div className="inv-field">
                            <label className="inv-label">{t('Amount')}</label>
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
                            <label className="inv-label">{t('Account')}</label>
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
                            <label className="inv-label">{t('Date')}</label>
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
                                value={form.data.note}
                                onChange={(e) => form.setData('note', e.target.value)}
                            />
                        </div>
                    </div>

                    <div className="sn-modal-foot">
                        <button type="button" className="sn-btn" onClick={onClose}>{t('Cancel')}</button>
                        <button type="submit" className="sn-btn sn-btn-pri" disabled={form.processing || accounts.length === 0}>
                            {form.processing && <Spinner color="#fff" />}
                            <span>{form.processing ? t('Saving...') : t('Pay')}</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    );
}

export { Link };
