import { Head, Link, useForm } from '@inertiajs/react';
import { useMemo, useRef, useState } from 'react';
import {
    Building2,
    Calendar,
    CheckCircle2,
    FileText,
    Layers,
    Paperclip,
    Receipt,
    UploadCloud,
    Wallet,
    Zap,
} from 'lucide-react';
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

    const selectedSupplier = useMemo(
        () => suppliers.find((s) => String(s.id) === String(form.data.supplier_id)) || null,
        [suppliers, form.data.supplier_id],
    );

    const totalUnits = useMemo(
        () => lines.reduce((sum, l) => sum + (Number(l.qty) || 0), 0),
        [lines],
    );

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
        <AppLayout title={t('New Purchase')}>
            <Head title={t('New Purchase')} />
            <div className="pur-sh-page">
                <PageHead
                    title={t('New Purchase Bill')}
                    subtitle={t('Select supplier items, preview weighted cost impact, and settle Full, Partial, or Unpaid')}
                    crumb={{ label: 'Purchases', href: '/purchases' }}
                >
                    <Link href="/purchases/quick" className="sn-btn">
                        <Zap size={14} aria-hidden="true" />
                        <span>{t('Quick Stock')}</span>
                    </Link>
                    <Link href="/purchases" className="sn-btn">
                        <Receipt size={14} aria-hidden="true" />
                        <span>{t('Purchase List')}</span>
                    </Link>
                </PageHead>

                {/* Live 4-Up KPI Bar */}
                <div className="pur-sh-kpi-grid">
                    <div className="pur-sh-kpi">
                        <div className="pur-sh-kpi-top">
                            <span className="pur-sh-kpi-lbl">{t('Bill Items')}</span>
                            <span className="pur-sh-kpi-ic"><Layers size={14} aria-hidden="true" /></span>
                        </div>
                        <div className="pur-sh-kpi-val sn-num">{toLocaleDigits(lines.length)}</div>
                        <div className="pur-sh-kpi-sub sn-num">{toLocaleDigits(totalUnits)} {t('total units')}</div>
                    </div>
                    <div className="pur-sh-kpi">
                        <div className="pur-sh-kpi-top">
                            <span className="pur-sh-kpi-lbl">{t('Bill Total')}</span>
                            <span className="pur-sh-kpi-ic"><Receipt size={14} aria-hidden="true" /></span>
                        </div>
                        <div className="pur-sh-kpi-val sn-num">{tk(grandTotal)}</div>
                        <div className="pur-sh-kpi-sub">{t('Calculated from line items')}</div>
                    </div>
                    <div className="pur-sh-kpi">
                        <div className="pur-sh-kpi-top">
                            <span className="pur-sh-kpi-lbl">{t('Paying Now')}</span>
                            <span className="pur-sh-kpi-ic"><CheckCircle2 size={14} aria-hidden="true" /></span>
                        </div>
                        <div className="pur-sh-kpi-val sn-num" style={{ color: '#15803d' }}>{tk(paidNow)}</div>
                        <div className="pur-sh-kpi-sub">
                            {paymentMode === 'full_paid'
                                ? t('Full Paid')
                                : paymentMode === 'partially_paid'
                                    ? t('Partially Paid')
                                    : t('Unpaid')}
                        </div>
                    </div>
                    <div className="pur-sh-kpi">
                        <div className="pur-sh-kpi-top">
                            <span className="pur-sh-kpi-lbl">{t('Supplier Due')}</span>
                            <span className="pur-sh-kpi-ic"><Wallet size={14} aria-hidden="true" /></span>
                        </div>
                        <div className="pur-sh-kpi-val sn-num" style={{ color: remainingDue > 0 ? '#be123c' : 'var(--ink)' }}>
                            {tk(remainingDue)}
                        </div>
                        <div className="pur-sh-kpi-sub">{remainingDue > 0 ? t('Payable later') : t('Settled in full')}</div>
                    </div>
                </div>

                {/* Split 2-Pane Workspace */}
                <form onSubmit={submit}>
                    <div className="pur-sh-composer">
                        {/* Left Main Column: Product Picker + Inline Line Items + Notes/Attachments */}
                        <div className="space-y-4 min-w-0">
                            <ProductPicker products={products} onPick={pick} pickedIds={lines.map((l) => l.product_id)} />

                            <ItemsTable lines={lines} setLines={setLines} />

                            <div className="pur-sh-card">
                                <div className="pur-sh-card-head">
                                    <div className="flex items-center gap-2">
                                        <FileText size={15} style={{ color: '#411550' }} aria-hidden="true" />
                                        <span className="pur-sh-card-title">{t('Bill Reference & Attachments')}</span>
                                    </div>
                                    <span className="text-xs" style={{ color: 'var(--mut)' }}>{t('Optional')}</span>
                                </div>
                                <div className="pur-sh-card-body space-y-3">
                                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                        <div className="inv-field">
                                            <label className="inv-label">{t('Supplier Note / Ref')}</label>
                                            <input
                                                className="sn-input"
                                                placeholder={t('Challan no, invoice ref, delivery details...')}
                                                value={form.data.note}
                                                onChange={(e) => form.setData('note', e.target.value)}
                                            />
                                        </div>
                                        <div className="inv-field">
                                            <label className="inv-label">{t('Tags')}</label>
                                            <input
                                                className="sn-input"
                                                placeholder={t('e.g. eid-stock, wholesale')}
                                                value={form.data.tags}
                                                onChange={(e) => form.setData('tags', e.target.value)}
                                            />
                                        </div>
                                    </div>

                                    <div
                                        className="pur-sh-attach-bar"
                                        onClick={() => fileRef.current?.click()}
                                        role="button"
                                        tabIndex={0}
                                        onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') fileRef.current?.click(); }}
                                    >
                                        <div className="flex items-center gap-2.5 min-w-0">
                                            <UploadCloud size={16} style={{ color: '#411550', flexShrink: 0 }} aria-hidden="true" />
                                            <div className="min-w-0">
                                                <div className="text-xs font-semibold" style={{ color: 'var(--ink)' }}>
                                                    {files.length > 0
                                                        ? `${toLocaleDigits(files.length)} ${t('file(s) selected')}`
                                                        : t('Attach supplier bill photo or PDF')}
                                                </div>
                                                <div className="text-[11px]" style={{ color: 'var(--mut)' }}>
                                                    {t('JPG, PNG, WEBP or PDF up to 5MB (max 10 files)')}
                                                </div>
                                            </div>
                                        </div>
                                        <span className="sn-btn sm">
                                            <Paperclip size={12} aria-hidden="true" />
                                            <span>{t('Browse')}</span>
                                        </span>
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
                                        <div className="flex flex-wrap gap-1.5">
                                            {files.map((f, i) => (
                                                <span key={i} className="pur-sh-pill is-full" style={{ background: 'var(--track-bg)', color: 'var(--ink)', borderColor: 'var(--line)' }}>
                                                    {f.name}
                                                </span>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            </div>
                        </div>

                        {/* Right Sticky Settlement Sidebar */}
                        <aside className="pur-sh-sticky space-y-4">
                            <div className="pur-sh-card">
                                <div className="pur-sh-card-head">
                                    <div className="flex items-center gap-2">
                                        <Building2 size={15} style={{ color: '#411550' }} aria-hidden="true" />
                                        <span className="pur-sh-card-title">{t('Supplier & Settlement')}</span>
                                    </div>
                                    <Link href="/suppliers" className="text-xs font-semibold" style={{ color: '#411550' }}>
                                        {t('Manage Suppliers')}
                                    </Link>
                                </div>

                                <div className="pur-sh-card-body space-y-4">
                                    {/* Supplier Select + Live Info Preview */}
                                    <div className="space-y-2">
                                        <div className="inv-field">
                                            <label className="inv-label">{t('Supplier')} *</label>
                                            <select
                                                className="sn-select"
                                                value={form.data.supplier_id}
                                                onChange={(e) => form.setData('supplier_id', e.target.value)}
                                                required
                                            >
                                                <option value="">{t('Choose supplier')}</option>
                                                {suppliers.map((s) => (
                                                    <option key={s.id} value={s.id}>
                                                        {s.name}{s.phone ? ` (${s.phone})` : ''}
                                                    </option>
                                                ))}
                                            </select>
                                            {form.errors.supplier_id && (
                                                <div className="text-xs font-semibold" style={{ color: 'var(--bad)' }}>{form.errors.supplier_id}</div>
                                            )}
                                        </div>

                                        {selectedSupplier && (
                                            <div className="pur-sh-supplier-card">
                                                <span className="pur-sh-supplier-av">
                                                    {(selectedSupplier.name || 'S').slice(0, 2).toUpperCase()}
                                                </span>
                                                <div className="min-w-0 flex-1">
                                                    <div className="text-xs font-bold truncate" style={{ color: 'var(--ink)' }}>
                                                        {selectedSupplier.name}
                                                    </div>
                                                    <div className="text-[11px] sn-num truncate" style={{ color: 'var(--mut)' }}>
                                                        {[selectedSupplier.phone, selectedSupplier.address].filter(Boolean).join(' · ') || t('Saved supplier')}
                                                    </div>
                                                </div>
                                            </div>
                                        )}
                                    </div>

                                    {/* Purchase Date */}
                                    <div className="inv-field">
                                        <label className="inv-label flex items-center gap-1.5">
                                            <Calendar size={12} aria-hidden="true" />
                                            <span>{t('Purchase Date')}</span>
                                        </label>
                                        <input
                                            className="sn-input"
                                            type="date"
                                            value={form.data.date}
                                            onChange={(e) => form.setData('date', e.target.value)}
                                            required
                                        />
                                    </div>

                                    {/* Payment Status Segmented Control (Consistent #411550) */}
                                    <div className="space-y-2.5">
                                        <label className="inv-label">{t('Payment Status')}</label>
                                        <div className="pur-sh-seg" role="radiogroup" aria-label={t('Payment Status')} data-testid="purchase-payment-modes">
                                            {[
                                                { key: 'full_paid', label: t('Full Paid'), dot: 'is-full' },
                                                { key: 'partially_paid', label: t('Partially Paid'), dot: 'is-partial' },
                                                { key: 'unpaid', label: t('Unpaid'), dot: 'is-unpaid' },
                                            ].map((opt) => (
                                                <button
                                                    key={opt.key}
                                                    type="button"
                                                    role="radio"
                                                    aria-checked={paymentMode === opt.key}
                                                    className={`pur-sh-seg-btn ${paymentMode === opt.key ? 'is-act' : ''}`}
                                                    onClick={() => selectMode(opt.key)}
                                                >
                                                    <span className={`pur-sh-dot ${opt.dot}`} aria-hidden="true" />
                                                    <span>{opt.label}</span>
                                                </button>
                                            ))}
                                        </div>

                                        {paymentMode === 'partially_paid' && (
                                            <div className="space-y-2 pt-1">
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
                                                    placeholder={t('Enter amount paid now')}
                                                    value={form.data.paid_amount}
                                                    onChange={(e) => form.setData('paid_amount', e.target.value)}
                                                />
                                            </div>
                                        )}

                                        {paymentMode !== 'unpaid' && accounts.length > 0 && (
                                            <div className="inv-field pt-1">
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

                                    {/* Live Financial Ledger Breakdown */}
                                    <div className="pur-sh-ledger">
                                        <div className="pur-sh-ledger-row">
                                            <span>{t('Bill Subtotal')}</span>
                                            <strong className="sn-num" style={{ color: 'var(--ink)' }}>{tk(grandTotal)}</strong>
                                        </div>
                                        <div className="pur-sh-ledger-row">
                                            <span>{t('Paying Now')}</span>
                                            <strong className="sn-num" style={{ color: '#15803d' }}>{tk(paidNow)}</strong>
                                        </div>
                                        <div className="pur-sh-ledger-row is-total">
                                            <span>{t('Remaining Due')}</span>
                                            <span className="sn-num" style={{ color: remainingDue > 0 ? '#be123c' : '#15803d' }}>
                                                {tk(remainingDue)}
                                            </span>
                                        </div>
                                    </div>

                                    <button
                                        type="submit"
                                        className="sn-btn sn-btn-pri w-full justify-center"
                                        style={{ height: 42, fontWeight: 700 }}
                                        disabled={form.processing || lines.length === 0}
                                    >
                                        {form.processing && <Spinner color="#fff" />}
                                        <span>
                                            {form.processing
                                                ? t('Saving Purchase...')
                                                : grandTotal > 0
                                                    ? `${t('Save Purchase Bill')} · ${tk(grandTotal)}`
                                                    : t('Save Purchase Bill')}
                                        </span>
                                    </button>
                                    {lines.length === 0 && (
                                        <div className="text-[11.5px] text-center" style={{ color: 'var(--mut)' }}>
                                            {t('Add at least one product from the catalog to save this bill.')}
                                        </div>
                                    )}
                                </div>
                            </div>
                        </aside>
                    </div>
                </form>
            </div>
        </AppLayout>
    );
}
