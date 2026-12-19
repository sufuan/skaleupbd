import { Head, Link, useForm } from '@inertiajs/react';
import { Calculator } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { EmptyState } from '@/Components/UI/DesignSystem';
import ProductThumb from '@/Components/Inventory/ProductThumb';
import { calcReceivePreview } from '@/Pages/Inventory/inventoryHelpers';
import { PageHead, fmt, fmtDate } from './shared';
import Spinner from '@/Components/Spinner';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';

export default function Receive({ purchase = { id: '', date: '', supplier: '', items: [] } }) {
    const items = purchase?.items || [];
    const initial = {};
    items.forEach((i) => { initial[i.id] = { received: '', damaged: '' }; });
    const form = useForm({ lines: initial });

    const set = (id, field, v) => form.setData('lines', {
        ...form.data.lines,
        [id]: { ...(form.data.lines[id] || {}), [field]: v },
    });

    return (
        <AppLayout>
            <Head title={t('Receive Purchase')} />
            <div className="dlv-page pur-page">
                <PageHead
                    title={t('Receive Purchase')}
                    subtitle={`${purchase.supplier || t('Quick Stock Increase')} · ${fmtDate(purchase.date)}`}
                >
                    <Link href="/purchases?tab=receive" className="sn-btn">{t('Purchase List')}</Link>
                </PageHead>

                {items.length === 0 ? (
                    <div className="sn-card p-6">
                        <EmptyState title={t('Nothing waiting to be received.')} description={t('All ordered units for this purchase have already been received.')} />
                    </div>
                ) : (
                    <form onSubmit={(e) => { e.preventDefault(); form.post(`/purchases/${purchase.id}/receive`); }} className="space-y-4">
                        <div className="ord-desk-wrap sn-card p-0 overflow-hidden">
                            <div className="sn-table-wrap">
                                <table className="sn-table">
                                    <thead>
                                        <tr>
                                            <th>{t('Items')}</th>
                                            <th>{t('Ordered')}</th>
                                            <th>{t('Already received')}</th>
                                            <th>{t('Now receiving')}</th>
                                            <th>{t('Damaged / missing')}</th>
                                            <th>{t('Left')}</th>
                                            <th>{t('New Stock & Weighted Avg Cost')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {items.map((i) => {
                                            const line = form.data.lines[i.id] || {};
                                            const preview = calcReceivePreview({
                                                currentStock: i.current_stock ?? 0,
                                                currentCost: i.current_cost,
                                                ordered: i.ordered,
                                                alreadyReceived: i.received,
                                                alreadyDamaged: i.damaged,
                                                receiveNow: line.received,
                                                damageNow: line.damaged,
                                                unitCost: i.unit_cost,
                                            });

                                            return (
                                                <tr key={i.id}>
                                                    <td>
                                                        <div className="flex items-center gap-2.5">
                                                            <ProductThumb src={i.image} alt={i.product} size={36} />
                                                            <div>
                                                                <div className="font-bold text-sm">{i.product}</div>
                                                                <div className="inv-mono text-xs" style={{ color: 'var(--mut)' }}>
                                                                    {i.sku ? `${i.sku} · ` : ''}{t('Unit cost')}: {i.unit_cost > 0 ? fmt(i.unit_cost) : '—'}
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </td>
                                                    <td className="sn-num">{toLocaleDigits(i.ordered)}</td>
                                                    <td className="sn-num">
                                                        {toLocaleDigits(i.received)}
                                                        {i.damaged > 0 && (
                                                            <span className="text-xs ml-1" style={{ color: 'var(--bad)' }}>
                                                                (+{toLocaleDigits(i.damaged)} {t('damaged')})
                                                            </span>
                                                        )}
                                                    </td>
                                                    <td>
                                                        <input
                                                            className="sn-input sn-num"
                                                            type="number"
                                                            min="0"
                                                            max={i.left}
                                                            style={{ width: 96 }}
                                                            value={line.received ?? ''}
                                                            onChange={(e) => set(i.id, 'received', e.target.value)}
                                                            placeholder="0"
                                                        />
                                                    </td>
                                                    <td>
                                                        <input
                                                            className="sn-input sn-num"
                                                            type="number"
                                                            min="0"
                                                            max={i.left}
                                                            style={{ width: 96 }}
                                                            value={line.damaged ?? ''}
                                                            onChange={(e) => set(i.id, 'damaged', e.target.value)}
                                                            placeholder="0"
                                                        />
                                                    </td>
                                                    <td className="sn-num font-extrabold" style={{ color: preview.leftAfter > 0 ? 'var(--warn)' : 'var(--ok)' }}>
                                                        {toLocaleDigits(preview.leftAfter)}
                                                    </td>
                                                    <td>
                                                        <div className="space-y-1">
                                                            <div className="sn-num text-xs">
                                                                {t('Stock')}: <b>{toLocaleDigits(i.current_stock ?? 0)}</b> → <b style={{ color: 'var(--ok)' }}>{toLocaleDigits(preview.projectedStock)}</b>
                                                            </div>
                                                            {preview.projectedAvgCost !== null ? (
                                                                <span className="pur-wac-pill sn-num">
                                                                    <Calculator size={11} aria-hidden="true" />
                                                                    <span>{t('Avg Cost')}: {fmt(preview.projectedAvgCost)}</span>
                                                                </span>
                                                            ) : (
                                                                <span className="text-xs" style={{ color: 'var(--mut)' }}>—</span>
                                                            )}
                                                        </div>
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <div className="ord-mobile-list">
                            {items.map((i) => {
                                const line = form.data.lines[i.id] || {};
                                const preview = calcReceivePreview({
                                    currentStock: i.current_stock ?? 0,
                                    currentCost: i.current_cost,
                                    ordered: i.ordered,
                                    alreadyReceived: i.received,
                                    alreadyDamaged: i.damaged,
                                    receiveNow: line.received,
                                    damageNow: line.damaged,
                                    unitCost: i.unit_cost,
                                });
                                return (
                                    <div key={i.id} className="ord-mcard is-st-processing">
                                        <div className="ord-mcard-head">
                                            <div className="flex items-center gap-2.5 min-w-0">
                                                <ProductThumb src={i.image} alt={i.product} size={38} />
                                                <div className="min-w-0">
                                                    <div className="font-bold text-sm truncate">{i.product}</div>
                                                    <div className="text-xs" style={{ color: 'var(--mut)' }}>
                                                        {t('Ordered')}: {toLocaleDigits(i.ordered)} · {t('Left')}: <b>{toLocaleDigits(preview.leftAfter)}</b>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        <div className="ord-mcard-body">
                                            <div className="grid grid-cols-2 gap-2.5">
                                                <div className="inv-field">
                                                    <label className="inv-label">{t('Now receiving')}</label>
                                                    <input
                                                        className="sn-input sn-num"
                                                        type="number"
                                                        min="0"
                                                        max={i.left}
                                                        value={line.received ?? ''}
                                                        onChange={(e) => set(i.id, 'received', e.target.value)}
                                                        placeholder="0"
                                                    />
                                                </div>
                                                <div className="inv-field">
                                                    <label className="inv-label">{t('Damaged / missing')}</label>
                                                    <input
                                                        className="sn-input sn-num"
                                                        type="number"
                                                        min="0"
                                                        max={i.left}
                                                        value={line.damaged ?? ''}
                                                        onChange={(e) => set(i.id, 'damaged', e.target.value)}
                                                        placeholder="0"
                                                    />
                                                </div>
                                            </div>
                                            <div className="flex items-center justify-between text-xs pt-2 border-t" style={{ borderColor: 'var(--line)' }}>
                                                <span>{t('New Stock')}: <b className="sn-num">{toLocaleDigits(preview.projectedStock)}</b></span>
                                                {preview.projectedAvgCost !== null && (
                                                    <span className="pur-wac-pill sn-num">{t('Avg Cost')}: {fmt(preview.projectedAvgCost)}</span>
                                                )}
                                            </div>
                                        </div>
                                    </div>
                                );
                            })}
                        </div>

                        <div className="dlv-alert is-warn">
                            {t('Damaged / missing goods never enter stock. Anything left stays in To receive.')}
                        </div>

                        <div className="flex justify-end">
                            <button type="submit" className="sn-btn sn-btn-pri" disabled={form.processing}>
                                {form.processing && <Spinner color="#fff" />}
                                <span>{form.processing ? t('Saving...') : t('Save Receive')}</span>
                            </button>
                        </div>
                    </form>
                )}
            </div>
        </AppLayout>
    );
}
