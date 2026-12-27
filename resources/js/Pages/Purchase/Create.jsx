import { Head, Link, useForm } from '@inertiajs/react';
import { useEffect, useMemo, useRef, useState } from 'react';
import {
    Building2,
    Calendar,
    CheckCircle2,
    FileText,
    Layers,
    PackagePlus,
    Paperclip,
    Plus,
    Receipt,
    UploadCloud,
    Wallet,
    Zap,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/Components/shadcn/dialog';
import { ItemsTable, PageHead, ProductPicker } from './shared';
import Spinner from '@/Components/Spinner';
import { t } from '@/lib/i18n';
import { tk, toLocaleDigits } from '@/lib/money';

function getCsrfHeaders() {
    const headers = {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
    };
    const meta = typeof document !== 'undefined' ? document.querySelector('meta[name="csrf-token"]')?.content : '';
    if (meta) headers['X-CSRF-TOKEN'] = meta;
    if (typeof document !== 'undefined' && document.cookie) {
        const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
        if (match) headers['X-XSRF-TOKEN'] = decodeURIComponent(match[1]);
    }
    return headers;
}

function isValidBdPhone(raw) {
    const trimmed = String(raw || '').trim();
    if (!trimmed) return true;
    const norm = trimmed.replace(/[\s\-()]/g, '').replace(/^\+?880/, '0');
    return /^01[3-9]\d{8}$/.test(norm);
}

function cleanDecimal(raw) {
    const str = String(raw ?? '').replace(/[^\d.]/g, '');
    if (str === '') return '';
    if (str.startsWith('0') && str.length > 1 && str[1] !== '.') {
        return str.replace(/^0+/, '') || '0';
    }
    return str;
}

export default function Create({
    products = [],
    suppliers = [],
    categories = [],
    brands = [],
    accounts = [],
    today = '2026-12-18',
}) {
    const [productList, setProductList] = useState(products);
    const [supplierList, setSupplierList] = useState(suppliers);
    useEffect(() => { setProductList(products); }, [products]);
    useEffect(() => { setSupplierList(suppliers); }, [suppliers]);

    const [lines, setLines] = useState([]);
    const [files, setFiles] = useState([]);
    const [paymentMode, setPaymentMode] = useState('full_paid'); // 'full_paid' | 'partially_paid' | 'unpaid'
    const [autoSelectedFrom, setAutoSelectedFrom] = useState('');
    const fileRef = useRef(null);

    // Inline Add Supplier dialog (Note 20)
    const [supModalOpen, setSupModalOpen] = useState(false);
    const [supForm, setSupForm] = useState({ name: '', phone: '', address: '', note: '' });
    const [supBusy, setSupBusy] = useState(false);
    const [supError, setSupError] = useState('');

    // Inline Add New Product dialog (Note 19)
    const [prodModalOpen, setProdModalOpen] = useState(false);
    const [prodForm, setProdForm] = useState({
        name: '',
        sku: '',
        price: '',
        cost: '',
        category_id: '',
        brand_id: '',
        supplier_id: '',
    });
    const [prodBusy, setProdBusy] = useState(false);
    const [prodError, setProdError] = useState('');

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
        () => supplierList.find((s) => String(s.id) === String(form.data.supplier_id)) || null,
        [supplierList, form.data.supplier_id],
    );

    const totalUnits = useMemo(
        () => lines.reduce((sum, l) => sum + (Number(l.qty) || 0), 0),
        [lines],
    );

    const grandTotal = useMemo(
        () => lines.reduce((sum, l) => sum + (Number(l.qty) || 0) * (Number(l.unit_cost) || 0), 0),
        [lines],
    );

    const rawPartialPaid = form.data.paid_amount === '' ? 0 : Number(form.data.paid_amount);
    const partialOverpaid = paymentMode === 'partially_paid' && grandTotal > 0 && Number.isFinite(rawPartialPaid) && rawPartialPaid > grandTotal + 0.005;
    const partialEmptyOrZero = paymentMode === 'partially_paid' && grandTotal > 0 && (form.data.paid_amount === '' || !Number.isFinite(rawPartialPaid) || rawPartialPaid <= 0);
    const hasPaymentInlineError = partialOverpaid || partialEmptyOrZero;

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
        } else if (mode === 'partially_paid') {
            // Note 21: Partially Paid must start empty — never auto-fill half!
            form.setData('paid_amount', '');
        } else if (mode === 'unpaid') {
            form.setData('paid_amount', '0');
        }
    };

    const pick = (p) => {
        setLines((prev) => [
            ...prev,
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
        // Note 20: auto-select product's default supplier when no supplier is chosen yet
        if (!form.data.supplier_id && p.supplier_id) {
            const match = supplierList.find((s) => String(s.id) === String(p.supplier_id));
            if (match) {
                form.setData('supplier_id', String(match.id));
                setAutoSelectedFrom(p.name);
            }
        }
    };

    const supPhoneInvalid = supForm.phone.trim() !== '' && !isValidBdPhone(supForm.phone);

    const handleSaveSupplier = async (e) => {
        e.preventDefault();
        if (!supForm.name.trim() || supPhoneInvalid) return;
        setSupBusy(true);
        setSupError('');
        try {
            const res = await fetch('/suppliers', {
                method: 'POST',
                credentials: 'same-origin',
                headers: getCsrfHeaders(),
                body: JSON.stringify({
                    name: supForm.name.trim(),
                    phone: supForm.phone.trim() || null,
                    address: supForm.address.trim() || null,
                    note: supForm.note.trim() || null,
                }),
            });
            const json = await res.json().catch(() => ({}));
            if (!res.ok) {
                const firstErr = json?.errors ? Object.values(json.errors).flat()[0] : null;
                setSupError(firstErr || json?.message || t('Could not save supplier.'));
                return;
            }
            const created = json?.supplier;
            if (created) {
                setSupplierList((prev) => [...prev, created].sort((a, b) => a.name.localeCompare(b.name)));
                form.setData('supplier_id', String(created.id));
                setAutoSelectedFrom('');
            }
            setSupForm({ name: '', phone: '', address: '', note: '' });
            setSupModalOpen(false);
        } finally {
            setSupBusy(false);
        }
    };

    const prodPriceInvalid = prodForm.price !== '' && (Number(prodForm.price) < 0 || !Number.isFinite(Number(prodForm.price)));
    const prodCostInvalid = prodForm.cost !== '' && (Number(prodForm.cost) < 0 || !Number.isFinite(Number(prodForm.cost)));

    const openNewProductModal = () => {
        setProdError('');
        setProdForm({
            name: '',
            sku: '',
            price: '',
            cost: '',
            category_id: '',
            brand_id: '',
            supplier_id: form.data.supplier_id || '',
        });
        setProdModalOpen(true);
    };

    const handleSaveNewProduct = async (e) => {
        e.preventDefault();
        if (!prodForm.name.trim() || prodForm.price === '' || prodPriceInvalid || prodCostInvalid) return;
        setProdBusy(true);
        setProdError('');
        try {
            const res = await fetch('/inventory/products', {
                method: 'POST',
                credentials: 'same-origin',
                headers: getCsrfHeaders(),
                body: JSON.stringify({
                    name: prodForm.name.trim(),
                    sku: prodForm.sku.trim() || null,
                    price: Number(prodForm.price) || 0,
                    cost: prodForm.cost === '' ? 0 : (Number(prodForm.cost) || 0),
                    category_id: prodForm.category_id ? Number(prodForm.category_id) : null,
                    brand_id: prodForm.brand_id ? Number(prodForm.brand_id) : null,
                    supplier_id: prodForm.supplier_id ? Number(prodForm.supplier_id) : null,
                    stock_qty: 0,
                    manage_stock: true,
                    is_active: true,
                    type: 'single',
                }),
            });
            const json = await res.json().catch(() => ({}));
            if (!res.ok) {
                const firstErr = json?.errors ? Object.values(json.errors).flat()[0] : null;
                setProdError(firstErr || json?.message || t('Could not create product.'));
                return;
            }
            const created = json?.product;
            if (created) {
                setProductList((prev) => [created, ...prev]);
                pick(created);
            }
            setProdModalOpen(false);
        } finally {
            setProdBusy(false);
        }
    };

    const submit = (e) => {
        e.preventDefault();
        if (hasPaymentInlineError || lines.length === 0 || !form.data.supplier_id) return;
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
            <div className="pur-sh-page fin-ui">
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
                        {/* Left Main Column: Product Picker (+ Add New Product) + Inline Line Items + Notes/Attachments */}
                        <div className="space-y-4 min-w-0">
                            <ProductPicker
                                products={productList}
                                onPick={pick}
                                pickedIds={lines.map((l) => l.product_id)}
                                headerAction={(
                                    <button
                                        type="button"
                                        className="sn-btn sn-btn-pri sm"
                                        onClick={openNewProductModal}
                                        data-testid="purchase-add-new-product-btn"
                                    >
                                        <PackagePlus size={13} aria-hidden="true" />
                                        <span>{t('Add New Product')}</span>
                                    </button>
                                )}
                            />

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
                                    {/* Supplier Select + Inline + Add Supplier Button (Note 20) */}
                                    <div className="space-y-2">
                                        <div className="inv-field">
                                            <div className="flex items-center justify-between gap-2 mb-1">
                                                <label className="inv-label" style={{ margin: 0 }}>{t('Supplier')} *</label>
                                                <button
                                                    type="button"
                                                    onClick={() => { setSupError(''); setSupModalOpen(true); }}
                                                    className="inline-flex items-center gap-1 text-xs font-bold cursor-pointer"
                                                    style={{ color: '#411550', background: 'none', border: 'none', padding: 0 }}
                                                    data-testid="purchase-add-supplier-btn"
                                                >
                                                    <Plus size={12} aria-hidden="true" />
                                                    <span>{t('Add Supplier')}</span>
                                                </button>
                                            </div>
                                            <select
                                                className="sn-select"
                                                value={form.data.supplier_id}
                                                onChange={(e) => {
                                                    form.setData('supplier_id', e.target.value);
                                                    setAutoSelectedFrom('');
                                                }}
                                                required
                                                data-testid="purchase-supplier-select"
                                            >
                                                <option value="">{t('Choose supplier')}</option>
                                                {supplierList.map((s) => (
                                                    <option key={s.id} value={s.id}>
                                                        {s.name}{s.phone ? ` (${s.phone})` : ''}
                                                    </option>
                                                ))}
                                            </select>
                                            {autoSelectedFrom && (
                                                <div className="text-[11px] font-semibold" style={{ color: '#15803d' }} data-testid="supplier-auto-selected-hint">
                                                    {t('Auto-selected default supplier from')} {autoSelectedFrom}
                                                </div>
                                            )}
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
                                                    type="text"
                                                    inputMode="decimal"
                                                    className="sn-input sn-num"
                                                    style={partialOverpaid ? { borderColor: '#dc2626', background: '#fef2f2', color: '#991b1b' } : undefined}
                                                    placeholder="0"
                                                    value={form.data.paid_amount}
                                                    onChange={(e) => form.setData('paid_amount', cleanDecimal(e.target.value))}
                                                    data-testid="purchase-partial-paid-input"
                                                />
                                                {partialOverpaid && (
                                                    <div className="text-xs font-semibold" role="alert" style={{ color: '#dc2626' }}>
                                                        {t('Paid amount cannot exceed the bill total')} ({tk(grandTotal)}).
                                                    </div>
                                                )}
                                                {partialEmptyOrZero && (
                                                    <div className="text-xs font-medium" style={{ color: '#b45309' }}>
                                                        {t('Enter an amount greater than 0 (up to')} {tk(grandTotal)}).
                                                    </div>
                                                )}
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
                                        disabled={form.processing || lines.length === 0 || !form.data.supplier_id || hasPaymentInlineError}
                                        data-testid="purchase-save-btn"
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

                {/* Inline Add Supplier Dialog (Note 20) */}
                <Dialog open={supModalOpen} onOpenChange={setSupModalOpen}>
                    <DialogContent className="max-w-md">
                        <DialogHeader>
                            <DialogTitle className="flex items-center gap-2">
                                <Building2 className="h-4 w-4 text-[#411550]" aria-hidden="true" />
                                <span>{t('Add Supplier')}</span>
                            </DialogTitle>
                            <DialogDescription>
                                {t('Add a new supplier without leaving your purchase bill.')}
                            </DialogDescription>
                        </DialogHeader>
                        <form onSubmit={handleSaveSupplier} className="space-y-3">
                            {supError && (
                                <div className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs font-semibold text-red-700" role="alert">
                                    {supError}
                                </div>
                            )}
                            <div className="inv-field">
                                <label className="inv-label">{t('Supplier Name')} *</label>
                                <input
                                    className="sn-input"
                                    placeholder={t('e.g. Dhaka Textile Mill')}
                                    value={supForm.name}
                                    onChange={(e) => setSupForm((p) => ({ ...p, name: e.target.value }))}
                                    required
                                    data-testid="inline-supplier-name"
                                />
                            </div>
                            <div className="inv-field">
                                <label className="inv-label">{t('Phone')}</label>
                                <input
                                    className="sn-input sn-mono"
                                    placeholder="017XXXXXXXX"
                                    style={supPhoneInvalid ? { borderColor: '#dc2626', background: '#fef2f2' } : undefined}
                                    value={supForm.phone}
                                    onChange={(e) => setSupForm((p) => ({ ...p, phone: e.target.value }))}
                                    data-testid="inline-supplier-phone"
                                />
                                {supPhoneInvalid && (
                                    <div className="text-xs font-semibold" role="alert" style={{ color: '#dc2626' }} data-testid="inline-supplier-phone-error">
                                        {t('Enter a valid 11-digit Bangladesh mobile number (e.g. 017XXXXXXXX).')}
                                    </div>
                                )}
                            </div>
                            <div className="inv-field">
                                <label className="inv-label">{t('Address')}</label>
                                <input
                                    className="sn-input"
                                    placeholder={t('Market, road, city...')}
                                    value={supForm.address}
                                    onChange={(e) => setSupForm((p) => ({ ...p, address: e.target.value }))}
                                />
                            </div>
                            <div className="inv-field">
                                <label className="inv-label">{t('Note')}</label>
                                <input
                                    className="sn-input"
                                    placeholder={t('Optional terms or delivery note...')}
                                    value={supForm.note}
                                    onChange={(e) => setSupForm((p) => ({ ...p, note: e.target.value }))}
                                />
                            </div>
                            <DialogFooter>
                                <button type="button" className="sn-btn" onClick={() => setSupModalOpen(false)}>{t('Cancel')}</button>
                                <button
                                    type="submit"
                                    className="sn-btn sn-btn-pri"
                                    disabled={supBusy || !supForm.name.trim() || supPhoneInvalid}
                                    data-testid="inline-supplier-save-btn"
                                >
                                    {supBusy ? t('Saving...') : t('Save & Select')}
                                </button>
                            </DialogFooter>
                        </form>
                    </DialogContent>
                </Dialog>

                {/* Inline Add New Product Dialog (Note 19) */}
                <Dialog open={prodModalOpen} onOpenChange={setProdModalOpen}>
                    <DialogContent className="max-w-lg">
                        <DialogHeader>
                            <DialogTitle className="flex items-center gap-2">
                                <PackagePlus className="h-4 w-4 text-[#411550]" aria-hidden="true" />
                                <span>{t('Add New Product')}</span>
                            </DialogTitle>
                            <DialogDescription>
                                {t('Create a new catalog product and add it directly to this purchase bill.')}
                            </DialogDescription>
                        </DialogHeader>
                        <form onSubmit={handleSaveNewProduct} className="space-y-3">
                            {prodError && (
                                <div className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs font-semibold text-red-700" role="alert">
                                    {prodError}
                                </div>
                            )}
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div className="inv-field sm:col-span-2">
                                    <label className="inv-label">{t('Product Name')} *</label>
                                    <input
                                        className="sn-input"
                                        placeholder={t('e.g. Premium Linen Shirt')}
                                        value={prodForm.name}
                                        onChange={(e) => setProdForm((p) => ({ ...p, name: e.target.value }))}
                                        required
                                        data-testid="inline-product-name"
                                    />
                                </div>
                                <div className="inv-field">
                                    <label className="inv-label">{t('Product Code / SKU')}</label>
                                    <input
                                        className="sn-input inv-mono"
                                        placeholder={t('Auto if blank')}
                                        value={prodForm.sku}
                                        onChange={(e) => setProdForm((p) => ({ ...p, sku: e.target.value }))}
                                    />
                                </div>
                                <div className="inv-field">
                                    <label className="inv-label">{t('Selling Price')} *</label>
                                    <input
                                        className="sn-input sn-num"
                                        type="text"
                                        inputMode="decimal"
                                        placeholder="0.00"
                                        style={prodPriceInvalid ? { borderColor: '#dc2626', background: '#fef2f2' } : undefined}
                                        value={prodForm.price}
                                        onChange={(e) => setProdForm((p) => ({ ...p, price: cleanDecimal(e.target.value) }))}
                                        required
                                        data-testid="inline-product-price"
                                    />
                                </div>
                                <div className="inv-field">
                                    <label className="inv-label">{t('Purchase Unit Cost')}</label>
                                    <input
                                        className="sn-input sn-num"
                                        type="text"
                                        inputMode="decimal"
                                        placeholder="0.00"
                                        style={prodCostInvalid ? { borderColor: '#dc2626', background: '#fef2f2' } : undefined}
                                        value={prodForm.cost}
                                        onChange={(e) => setProdForm((p) => ({ ...p, cost: cleanDecimal(e.target.value) }))}
                                        data-testid="inline-product-cost"
                                    />
                                </div>
                                <div className="inv-field">
                                    <label className="inv-label">{t('Category')}</label>
                                    <select
                                        className="sn-select"
                                        value={prodForm.category_id}
                                        onChange={(e) => setProdForm((p) => ({ ...p, category_id: e.target.value }))}
                                    >
                                        <option value="">{t('Optional')}</option>
                                        {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                                    </select>
                                </div>
                                <div className="inv-field">
                                    <label className="inv-label">{t('Brand')}</label>
                                    <select
                                        className="sn-select"
                                        value={prodForm.brand_id}
                                        onChange={(e) => setProdForm((p) => ({ ...p, brand_id: e.target.value }))}
                                    >
                                        <option value="">{t('Optional')}</option>
                                        {brands.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
                                    </select>
                                </div>
                                <div className="inv-field">
                                    <label className="inv-label">{t('Default Supplier')}</label>
                                    <select
                                        className="sn-select"
                                        value={prodForm.supplier_id}
                                        onChange={(e) => setProdForm((p) => ({ ...p, supplier_id: e.target.value }))}
                                    >
                                        <option value="">{t('Optional')}</option>
                                        {supplierList.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
                                    </select>
                                </div>
                            </div>
                            <DialogFooter>
                                <button type="button" className="sn-btn" onClick={() => setProdModalOpen(false)}>{t('Cancel')}</button>
                                <button
                                    type="submit"
                                    className="sn-btn sn-btn-pri"
                                    disabled={prodBusy || !prodForm.name.trim() || prodForm.price === '' || prodPriceInvalid || prodCostInvalid}
                                    data-testid="inline-product-save-btn"
                                >
                                    {prodBusy ? t('Creating...') : t('Create & Add to Bill')}
                                </button>
                            </DialogFooter>
                        </form>
                    </DialogContent>
                </Dialog>
            </div>
        </AppLayout>
    );
}
