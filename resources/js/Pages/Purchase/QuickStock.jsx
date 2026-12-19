import { Head, Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { ItemsTable, PageHead, ProductPicker } from './shared';
import { t } from '@/lib/i18n';

export default function QuickStock({ products = [], today = '2026-12-18' }) {
    const [lines, setLines] = useState([]);
    const form = useForm({ date: today, note: '' });

    const pick = (p) => setLines([
        ...lines,
        {
            product_id: p.id,
            name: p.name,
            sku: p.sku,
            qty: 1,
            unit_cost: p.cost || 0,
            current_stock: p.stock ?? p.stock_qty ?? 0,
            current_cost: p.cost > 0 ? p.cost : null,
        },
    ]);

    const submit = (e) => {
        e.preventDefault();
        form.transform((d) => ({
            ...d,
            items: lines.map((l) => ({
                product_id: l.product_id,
                qty: Number(l.qty) || 0,
                unit_cost: Number(l.unit_cost) || 0,
            })),
        }));
        form.post('/purchases/quick');
    };

    return (
        <AppLayout>
            <Head title={t('Quick Stock')} />
            <div className="dlv-page pur-page">
                <PageHead title={t('Quick Stock')} subtitle={t('Add stock immediately into inventory without creating a supplier due bill')}>
                    <Link href="/purchases" className="sn-btn">{t('Purchase List')}</Link>
                </PageHead>

                <form onSubmit={submit}>
                    <div className="grid gap-4 lg:grid-cols-2 items-start">
                        <ProductPicker products={products} onPick={pick} pickedIds={lines.map((l) => l.product_id)} />

                        <div className="sn-card p-4 space-y-3.5">
                            <div className="inv-field">
                                <label className="inv-label">{t('Date')}</label>
                                <input className="sn-input" type="date" value={form.data.date} onChange={(e) => form.setData('date', e.target.value)} required />
                            </div>
                            <div className="inv-field">
                                <label className="inv-label">{t('Note')}</label>
                                <textarea
                                    className="sn-input"
                                    style={{ minHeight: 80, paddingTop: 9 }}
                                    value={form.data.note}
                                    onChange={(e) => form.setData('note', e.target.value)}
                                />
                            </div>
                            <div className="dlv-alert is-warn">
                                {t('Quick Stock has no supplier bill - the goods go into stock at once and nothing is owed.')}
                            </div>
                            <button
                                type="submit"
                                className="sn-btn sn-btn-pri w-full justify-center"
                                disabled={form.processing || lines.length === 0}
                            >
                                {t('Add Stock')}
                            </button>
                            {lines.length === 0 && (
                                <div className="text-xs text-center" style={{ color: 'var(--mut)' }}>{t('Add at least one product')}</div>
                            )}
                        </div>
                    </div>
                    <ItemsTable lines={lines} setLines={setLines} />
                </form>
            </div>
        </AppLayout>
    );
}
