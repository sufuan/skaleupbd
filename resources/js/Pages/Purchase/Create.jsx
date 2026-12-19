import { Head, Link, useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { UploadCloud } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { ItemsTable, PageHead, ProductPicker } from './shared';
import Spinner from '@/Components/Spinner';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';

export default function Create({ products = [], suppliers = [], today = '2026-12-18' }) {
    const [lines, setLines] = useState([]);
    const [files, setFiles] = useState([]);
    const fileRef = useRef(null);
    const form = useForm({ supplier_id: '', date: today, note: '', tags: '' });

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
            attachments: files,
        }));
        form.post('/purchases', { forceFormData: true });
    };

    return (
        <AppLayout>
            <Head title={t('New Purchase')} />
            <div className="dlv-page pur-page">
                <PageHead title={t('New Purchase')} subtitle={t('Create a supplier bill and preview updated weighted average product cost')}>
                    <Link href="/purchases" className="sn-btn">{t('Purchase List')}</Link>
                </PageHead>

                <form onSubmit={submit}>
                    <div className="grid gap-4 lg:grid-cols-2 items-start">
                        <ProductPicker products={products} onPick={pick} pickedIds={lines.map((l) => l.product_id)} />

                        <div className="sn-card p-4 space-y-3.5">
                            <div className="inv-field">
                                <label className="inv-label">{t('Supplier')} *</label>
                                <select
                                    className="sn-select"
                                    value={form.data.supplier_id}
                                    onChange={(e) => form.setData('supplier_id', e.target.value)}
                                    required
                                >
                                    <option value="">{t('Choose supplier')}</option>
                                    {suppliers.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
                                </select>
                                {form.errors.supplier_id && (
                                    <div className="text-xs font-semibold" style={{ color: 'var(--bad)' }}>{form.errors.supplier_id}</div>
                                )}
                            </div>

                            <div className="inv-field">
                                <label className="inv-label">{t('Purchase date')}</label>
                                <input className="sn-input" type="date" value={form.data.date} onChange={(e) => form.setData('date', e.target.value)} required />
                            </div>

                            <div className="inv-field">
                                <label className="inv-label">{t('Note')}</label>
                                <textarea
                                    className="sn-input"
                                    style={{ minHeight: 74, paddingTop: 9 }}
                                    placeholder={t('Invoice number, delivery details...')}
                                    value={form.data.note}
                                    onChange={(e) => form.setData('note', e.target.value)}
                                />
                            </div>

                            <div className="inv-field">
                                <label className="inv-label">{t('Tags')}</label>
                                <input className="sn-input" placeholder={t('Choose tags')} value={form.data.tags} onChange={(e) => form.setData('tags', e.target.value)} />
                            </div>

                            <div className="inv-field">
                                <label className="inv-label">{t('Attachments (Optional)')}</label>
                                <div className="inv-dropzone" onClick={() => fileRef.current?.click()} role="button" tabIndex={0}>
                                    <div className="inv-dz-empty" style={{ padding: '10px 4px' }}>
                                        <span className="inv-dz-ic"><UploadCloud size={18} aria-hidden="true" /></span>
                                        <div className="inv-dz-title">{t('Click to upload or drag and drop')}</div>
                                        <div className="inv-dz-sub">{t('Images or PDF, up to 5MB')} · {toLocaleDigits(files.length)}/10</div>
                                    </div>
                                </div>
                                <input
                                    ref={fileRef}
                                    type="file"
                                    multiple
                                    accept="image/*,.pdf"
                                    className="hidden"
                                    onChange={(e) => setFiles(Array.from(e.target.files || []).slice(0, 10))}
                                />
                                {files.length > 0 && (
                                    <div className="space-y-1 pt-1">
                                        {files.map((f, i) => <div key={i} className="text-xs font-medium" style={{ color: 'var(--ink)' }}>{f.name}</div>)}
                                    </div>
                                )}
                            </div>

                            <button
                                type="submit"
                                className="sn-btn sn-btn-pri w-full justify-center"
                                disabled={form.processing || lines.length === 0}
                            >
                                {form.processing && <Spinner color="#fff" />}
                                <span>{form.processing ? t('Saving...') : t('Save Purchase')}</span>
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
