import { Head, Link, useForm } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { Calendar, Receipt, Zap } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { ItemsTable, PageHead, ProductPicker } from './shared';
import Spinner from '@/Components/Spinner';
import { t } from '@/lib/i18n';
import { tk } from '@/lib/money';

export default function QuickStock({ products = [], today = '2026-12-18' }) {
    const [lines, setLines] = useState([]);
    const form = useForm({ date: today, note: '' });

    const total = useMemo(
        () => lines.reduce((sum, l) => sum + (Number(l.qty) || 0) * (Number(l.unit_cost) || 0), 0),
        [lines],
    );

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
        <AppLayout title={t('Quick Stock')}>
            <Head title={t('Quick Stock')} />
            <div className="pur-sh-page">
                <PageHead
                    title={t('Quick Stock Entry')}
                    subtitle={t('Add stock immediately into inventory without creating a supplier due bill')}
                    crumb={{ label: 'Purchases', href: '/purchases' }}
                >
                    <Link href="/purchases/create" className="sn-btn">
                        <Receipt size={14} aria-hidden="true" />
                        <span>{t('New Supplier Bill')}</span>
                    </Link>
                    <Link href="/purchases" className="sn-btn">{t('Purchase List')}</Link>
                </PageHead>

                <form onSubmit={submit}>
                    <div className="pur-sh-composer">
                        <div className="space-y-4 min-w-0">
                            <ProductPicker products={products} onPick={pick} pickedIds={lines.map((l) => l.product_id)} />
                            <ItemsTable lines={lines} setLines={setLines} />
                        </div>

                        <aside className="pur-sh-sticky">
                            <div className="pur-sh-card">
                                <div className="pur-sh-card-head">
                                    <div className="flex items-center gap-2">
                                        <Zap size={15} style={{ color: '#411550' }} aria-hidden="true" />
                                        <span className="pur-sh-card-title">{t('Stock Entry Summary')}</span>
                                    </div>
                                </div>
                                <div className="pur-sh-card-body space-y-3.5">
                                    <div className="inv-field">
                                        <label className="inv-label flex items-center gap-1.5">
                                            <Calendar size={12} aria-hidden="true" />
                                            <span>{t('Date')}</span>
                                        </label>
                                        <input className="sn-input" type="date" value={form.data.date} onChange={(e) => form.setData('date', e.target.value)} required />
                                    </div>
                                    <div className="inv-field">
                                        <label className="inv-label">{t('Note')}</label>
                                        <textarea
                                            className="sn-input"
                                            style={{ minHeight: 80, paddingTop: 9 }}
                                            placeholder={t('Reason or stock source note...')}
                                            value={form.data.note}
                                            onChange={(e) => form.setData('note', e.target.value)}
                                        />
                                    </div>
                                    <div className="pur-sh-ledger">
                                        <div className="pur-sh-ledger-row is-total" style={{ borderTop: 'none', paddingTop: 0, marginTop: 0 }}>
                                            <span>{t('Stock Value')}</span>
                                            <span className="sn-num">{tk(total)}</span>
                                        </div>
                                        <div className="text-[11.5px]" style={{ color: 'var(--mut)' }}>
                                            {t('Goods go straight into stock immediately with zero supplier due.')}
                                        </div>
                                    </div>
                                    <button
                                        type="submit"
                                        className="sn-btn sn-btn-pri w-full justify-center"
                                        style={{ height: 42, fontWeight: 700 }}
                                        disabled={form.processing || lines.length === 0}
                                    >
                                        {form.processing && <Spinner color="#fff" />}
                                        <span>{t('Add Stock Now')}</span>
                                    </button>
                                </div>
                            </div>
                        </aside>
                    </div>
                </form>
            </div>
        </AppLayout>
    );
}
