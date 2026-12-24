import { Head, Link, useForm } from '@inertiajs/react';
import { useMemo, useRef, useState } from 'react';
import { UploadCloud } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { ItemsTable, PageHead, ProductPicker } from './shared';
import Spinner from '@/Components/Spinner';
import { t } from '@/lib/i18n';
import { tk, toLocaleDigits } from '@/lib/money';

export default function Create({ products = [], suppliers = [], accounts = [], today = '2026-12-18' }) {
    const [lines, setLines] = useState([]);
    const [files, setFiles] = useState([]);
    const [paymentMode, setPaymentMode] = useState('full_paid'); // 'full_paid' | 'partially_paid' | 'unpaid'
    const fileRef = useRef(null);

    const form = useForm({
        supplier_id: '',
        date: today,
        note: '',
        tags: '',
        paid_amount: '',
        account_id: accounts[0]?.id ? String(accounts[0].id) : '',
        payment_note: '',
    });

    const grandTotal = useMemo(
        () => lines.reduce((sum, l) => sum + (Number(l.qty) || 0) * (Number(l.unit_cost) || 0), 0),
        [lines],
    );

    const paidNow = useMemo(() => {
        if (paymentMode === 'full_paid') return grandTotal;
        if (paymentMode === 'unpaid') return 0;
        return Math.min(grandTotal, Math.max(0, Number(form.data.paid_amount) || 0));
    }, [paymentMode, grandTotal, form.data.paid_amount]);

    const remainingDue = Math.max(0, grandTotal - paidNow);

    const selectMode = (mode) => {
        setPaymentMode(mode);
        if (mode === 'full_paid') {
            form.setData('paid_amount', '');
        } else if (mode === 'partially_paid' && !form.data.paid_amount && grandTotal > 0) {
            form.setData('paid_amount', String(Math.floor(grandTotal / 2)));
        } else if (mode === 'unpaid') {
            form.setData('paid_amount', '0');
        }
    };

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
            payment_mode: paymentMode,
            paid_amount: paymentMode === 'full_paid' ? grandTotal : paymentMode === 'unpaid' ? 0 : paidNow,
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
                <PageHead title={t('New Purchase')} subtitle={t('Create a supplier bill, record payment status, and preview updated weighted average cost')}>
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

                            {/* 3 Explicit Payment Modes (Full Paid / Partially Paid / Unpaid) */}
                            <div className="inv-field">
                                <div className="flex items-center justify-between gap-2">
                                    <label className="inv-label" style={{ marginBottom: 0 }}>{t('Payment Status')}</label>
                                    <span className="text-xs font-bold sn-num" style={{ color: 'var(--ink)' }}>
                                        {t('Bill Total')}: {tk(grandTotal)}
                                    </span>
                                </div>

                                <div className="pos-pay-modes" role="radiogroup" aria-label={t('Payment Status')} data-testid="purchase-payment-modes">
                                    {[
                                        { key: 'full_paid', label: t('Full Paid'), cls: 'is-full' },
                                        { key: 'partially_paid', label: t('Partially Paid'), cls: 'is-partial' },
                                        { key: 'unpaid', label: t('Unpaid'), cls: 'is-unpaid' },
                                    ].map((opt) => (
                                        <button
                                            key={opt.key}
                                            type="button"
                                            role="radio"
                                            aria-checked={paymentMode === opt.key}
                                            className={`pos-pay-mode-btn ${opt.cls} ${paymentMode === opt.key ? 'is-act' : ''}`}
                                            onClick={() => selectMode(opt.key)}
                                        >
                                            {opt.label}
                                        </button>
                                    ))}
                                </div>

                                {paymentMode === 'partially_paid' && (
                                    <div className="pos-partial-box">
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="text-xs font-semibold" style={{ color: 'var(--mut)' }}>{t('Paid Now')}</span>
                                            <div className="flex gap-1">
                                                {[25, 50, 75].map((pct) => (
                                                    <button
                                                        key={pct}
                                                        type="button"
                                                        className="sn-btn sm"
                                                        onClick={() => form.setData('paid_amount', String(Math.round((grandTotal * pct) / 100)))}
                                                    >
                                                        {toLocaleDigits(pct)}%
                                                    </button>
                                                ))}
                                            </div>
                                        </div>
                                        <input
                                            type="number"
                                            min="0"
                                            max={grandTotal || undefined}
                                            step="0.01"
                                            className="sn-input sn-num"
                                            placeholder={t('Amount paid now')}
                                            value={form.data.paid_amount}
                                            onChange={(e) => form.setData('paid_amount', e.target.value)}
                                        />
                                        <div className="flex items-center justify-between text-xs font-bold sn-num" style={{ color: '#b45309' }}>
                                            <span>{t('Remaining Due')}</span>
                                            <span>{tk(remainingDue)}</span>
                                        </div>
                                    </div>
                                )}

                                {paymentMode === 'unpaid' && (
                                    <div className="pos-unpaid-box">
                                        <div className="pos-unpaid-row">
                                            <span>{t('Paid Now')}</span>
                                            <strong className="sn-num">{tk(0)}</strong>
                                        </div>
                                        <div className="pos-unpaid-row">
                                            <span>{t('Supplier Due')}</span>
                                            <strong className="sn-num" style={{ color: '#be123c' }}>{tk(grandTotal)}</strong>
                                        </div>
                                        <div className="pos-unpaid-hint">
                                            {t('Full bill will be recorded as supplier due. You can pay later from Purchase Detail or Suppliers.')}
                                        </div>
                                    </div>
                                )}

                                {paymentMode !== 'unpaid' && accounts.length > 0 && (
                                    <div className="mt-2">
                                        <label className="inv-label">{t('Pay From Account')}</label>
                                        <select
                                            className="sn-select"
                                            value={form.data.account_id}
                                            onChange={(e) => form.setData('account_id', e.target.value)}
                                        >
                                            {accounts.map((a) => (
                                                <option key={a.id} value={a.id}>{a.name} ({a.type})</option>
                                            ))}
                                        </select>
                                    </div>
                                )}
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
