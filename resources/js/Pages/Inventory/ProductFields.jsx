import { useEffect, useRef, useState } from 'react';
import { Building2, Calculator, Plus, QrCode, Sparkles, Trash2 } from 'lucide-react';
import { Card } from '@/Components/UI/DesignSystem';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/Components/shadcn/dialog';
import Barcode128 from '@/Components/Barcode128';
import PhotoUploadField from '@/Components/Inventory/PhotoUploadField';
import { calcMarginSummary, generateEan13Candidate, normalizeBarcodeValue } from './inventoryHelpers';
import { t } from '@/lib/i18n';
import { tk, toLocaleDigits } from '@/lib/money';

// Shared class constants preserved for sibling Inventory pages & contract compatibility
export const CARD = 'sn-card';
export const CARD_HEAD = 'flex flex-col space-y-1 border-b pb-3 mb-4';
export const CARD_TITLE = 'text-base font-bold tracking-tight';
export const CARD_DESC = 'text-xs';
export const CARD_BODY = 'space-y-4';
export const LABEL = 'sn-label';
export const INPUT = 'sn-input';
export const TEXTAREA = 'sn-input';
export const BTN_PRIMARY = 'sn-btn sn-btn-pri';
export const BTN_OUTLINE = 'sn-btn';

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

function cleanDecimal(raw) {
    const str = String(raw ?? '').replace(/[^\d.]/g, '');
    if (str === '') return '';
    if (str.startsWith('0') && str.length > 1 && str[1] !== '.') {
        return str.replace(/^0+/, '') || '0';
    }
    return str;
}

function cleanInt(raw) {
    const str = String(raw ?? '').replace(/\D/g, '');
    if (str === '') return '';
    return str.replace(/^0+/, '') || '0';
}

function isValidBdPhone(raw) {
    const trimmed = String(raw || '').trim();
    if (!trimmed) return true;
    const norm = trimmed.replace(/[\s\-()]/g, '').replace(/^\+?880/, '0');
    return /^01[3-9]\d{8}$/.test(norm);
}

function Section({ title, desc, action = null, children }) {
    return (
        <Card className="p-4 sm:p-5">
            <div className="flex items-start justify-between gap-3 border-b pb-3 mb-4" style={{ borderColor: 'var(--line)' }}>
                <div>
                    <h3 style={{ margin: 0, fontSize: 15, fontWeight: 800, color: 'var(--ink)' }}>{title}</h3>
                    {desc && <p style={{ margin: '2px 0 0', fontSize: 12, color: 'var(--mut)' }}>{desc}</p>}
                </div>
                {action}
            </div>
            <div className="space-y-4">{children}</div>
        </Card>
    );
}

function Field({ label, hint = '', error = '', children }) {
    return (
        <div className="inv-field">
            <label className="inv-label">{label}</label>
            {children}
            {error && <p role="alert" style={{ margin: '3px 0 0', fontSize: 11.5, fontWeight: 600, color: '#dc2626' }}>{error}</p>}
            {hint && !error && <p style={{ margin: '2px 0 0', fontSize: 11.5, color: 'var(--mut)', lineHeight: 1.4 }}>{hint}</p>}
        </div>
    );
}

function SwitchRow({ checked, onChange, label, hint }) {
    return (
        <div className="flex items-center justify-between gap-4 py-1.5">
            <div className="min-w-0">
                <div style={{ fontSize: 13.5, fontWeight: 700, color: 'var(--ink)' }}>{label}</div>
                {hint && <div style={{ fontSize: 12, color: 'var(--mut)' }}>{hint}</div>}
            </div>
            <button
                type="button"
                role="switch"
                aria-checked={checked}
                aria-label={label}
                onClick={() => onChange(!checked)}
                className={`inv-switch ${checked ? 'is-on' : ''}`}
            >
                <span className="inv-switch-knob" />
            </button>
        </div>
    );
}

export default function ProductFields({
    data,
    setData,
    categories = [],
    brands = [],
    suppliers = [],
    businessName = '',
    forEdit = false,
    mode,
    setMode,
    variants,
    setVariants,
    readiness = null,
    allProducts = [],
    components,
    setComponents,
    selfId = null,
    currentImage = null,
    inlineErrors = {},
}) {
    const [categoryList, setCategoryList] = useState(categories);
    const [brandList, setBrandList] = useState(brands);
    const [supplierList, setSupplierList] = useState(suppliers);

    useEffect(() => { setCategoryList(categories); }, [categories]);
    useEffect(() => { setBrandList(brands); }, [brands]);
    useEffect(() => { setSupplierList(suppliers); }, [suppliers]);

    const [newCategory, setNewCategory] = useState('');
    const [catBusy, setCatBusy] = useState(false);
    const catInputRef = useRef(null);

    const [newBrand, setNewBrand] = useState('');
    const [brandBusy, setBrandBusy] = useState(false);
    const brandInputRef = useRef(null);

    // Inline Add Supplier dialog state
    const [supModalOpen, setSupModalOpen] = useState(false);
    const [supForm, setSupForm] = useState({ name: '', phone: '', address: '', note: '' });
    const [supBusy, setSupBusy] = useState(false);
    const [supError, setSupError] = useState('');

    // Opening Stock Total Purchase Cost helper (Note 16: auto-calculates Average Cost)
    const [totalPurchaseCost, setTotalPurchaseCost] = useState('');

    const openingQtyNum = Math.max(0, Number(data.stock_qty) || 0);
    const unitCostNum = Math.max(0, Number(data.cost) || 0);
    const openingValue = openingQtyNum > 0 && unitCostNum > 0
        ? Math.round(openingQtyNum * unitCostNum * 100) / 100
        : (Number(totalPurchaseCost) || 0);

    const handleOpeningQtyChange = (raw) => {
        const clean = cleanInt(raw);
        setData('stock_qty', clean);
        const qty = Number(clean) || 0;
        const tot = Number(totalPurchaseCost) || 0;
        if (qty > 0 && tot > 0) {
            setData('cost', String(Math.round((tot / qty) * 100) / 100));
        }
    };

    const handleTotalPurchaseCostChange = (raw) => {
        const clean = cleanDecimal(raw);
        setTotalPurchaseCost(clean);
        const tot = Number(clean) || 0;
        const qty = Number(data.stock_qty) || 0;
        if (qty > 0 && clean !== '') {
            setData('cost', String(Math.round((tot / qty) * 100) / 100));
        } else if (clean === '') {
            setData('cost', '');
        }
    };

    const handleUnitCostChange = (raw) => {
        const clean = cleanDecimal(raw);
        setData('cost', clean);
        const qty = Number(data.stock_qty) || 0;
        const unit = Number(clean) || 0;
        if (qty > 0 && clean !== '') {
            setTotalPurchaseCost(String(Math.round(qty * unit * 100) / 100));
        } else {
            setTotalPurchaseCost('');
        }
    };

    const addCategory = async () => {
        const name = newCategory.trim();
        if (!name) {
            catInputRef.current?.focus();
            return;
        }
        setCatBusy(true);
        try {
            const res = await fetch('/inventory/categories', {
                method: 'POST',
                credentials: 'same-origin',
                headers: getCsrfHeaders(),
                body: JSON.stringify({ name }),
            });
            if (res.ok) {
                const json = await res.json();
                const created = json?.category;
                if (created) {
                    setCategoryList((prev) => (prev.some((c) => c.id === created.id) ? prev : [...prev, created].sort((a, b) => a.name.localeCompare(b.name))));
                    setData('category_id', created.id);
                }
                setNewCategory('');
            }
        } finally {
            setCatBusy(false);
        }
    };

    const addBrand = async () => {
        const name = newBrand.trim();
        if (!name) {
            brandInputRef.current?.focus();
            return;
        }
        setBrandBusy(true);
        try {
            const res = await fetch('/inventory/brands', {
                method: 'POST',
                credentials: 'same-origin',
                headers: getCsrfHeaders(),
                body: JSON.stringify({ name }),
            });
            if (res.ok) {
                const json = await res.json();
                const created = json?.brand;
                if (created) {
                    setBrandList((prev) => (prev.some((b) => b.id === created.id) ? prev : [...prev, created].sort((a, b) => a.name.localeCompare(b.name))));
                    setData('brand_id', created.id);
                }
                setNewBrand('');
            }
        } finally {
            setBrandBusy(false);
        }
    };

    const supPhoneInvalid = supForm.phone.trim() !== '' && !isValidBdPhone(supForm.phone);

    const saveInlineSupplier = async (e) => {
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
                setData('supplier_id', created.id);
            }
            setSupForm({ name: '', phone: '', address: '', note: '' });
            setSupModalOpen(false);
        } finally {
            setSupBusy(false);
        }
    };

    const marginInfo = calcMarginSummary(data.price, data.cost);
    const scannableCode = normalizeBarcodeValue(data.barcode, data.sku);

    const genSku = () => setData('sku', 'SN-' + Math.floor(1000 + Math.random() * 9000));
    const genBarcode = () => setData('barcode', generateEan13Candidate(selfId || Math.floor(1000 + Math.random() * 8999)));

    return (
        <div className="grid grid-cols-1 lg:grid-cols-3 gap-4 lg:gap-5 items-start">
            <div className="lg:col-span-2 space-y-4 lg:space-y-5">
                <Section title={t('Product Basics')} desc={t('Provide essential details for this item.')}>
                    <Field label={`${t('Product Name')} *`}>
                        <input
                            className="sn-input"
                            name="name"
                            placeholder={t('e.g. Premium Cotton Polo T-Shirt')}
                            value={data.name}
                            onChange={(e) => setData('name', e.target.value)}
                            required
                        />
                    </Field>

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div className="inv-field">
                            <div className="flex items-center justify-between gap-2 mb-1">
                                <label className="inv-label" style={{ margin: 0 }}>{t('Product Code')}</label>
                                <button
                                    type="button"
                                    onClick={genSku}
                                    className="inline-flex items-center gap-1 text-xs font-bold cursor-pointer"
                                    style={{ color: 'var(--sn-acc)', background: 'none', border: 'none', padding: 0 }}
                                >
                                    <Sparkles size={12} aria-hidden="true" />
                                    <span>{t('Generate SKU')}</span>
                                </button>
                            </div>
                            <input
                                className="sn-input inv-mono"
                                name="sku"
                                placeholder={t('e.g. SKU-1002')}
                                value={data.sku}
                                onChange={(e) => setData('sku', e.target.value)}
                            />
                        </div>

                        <div className="inv-field">
                            <div className="flex items-center justify-between gap-2 mb-1">
                                <label className="inv-label" style={{ margin: 0 }}>{t('Barcode')}</label>
                                <button
                                    type="button"
                                    onClick={genBarcode}
                                    className="inline-flex items-center gap-1 text-xs font-bold cursor-pointer"
                                    style={{ color: 'var(--sn-acc)', background: 'none', border: 'none', padding: 0 }}
                                >
                                    <QrCode size={12} aria-hidden="true" />
                                    <span>{t('Generate Barcode')}</span>
                                </button>
                            </div>
                            <input
                                className="sn-input inv-mono"
                                name="barcode"
                                placeholder={t('e.g. 8940001234567')}
                                value={data.barcode || ''}
                                onChange={(e) => setData('barcode', e.target.value)}
                            />
                        </div>
                    </div>

                    {scannableCode && (
                        <div className="rounded-lg border p-3 flex flex-wrap items-center justify-between gap-3" style={{ borderColor: 'var(--line)', background: 'var(--track-bg)' }}>
                            <div className="min-w-0">
                                <div style={{ fontSize: 11, fontWeight: 700, textTransform: 'uppercase', color: 'var(--mut)' }}>
                                    {t('Live Code 128 Barcode Preview')}
                                </div>
                                <div className="inv-mono sn-num" style={{ fontSize: 12.5, fontWeight: 700, color: 'var(--ink)' }}>
                                    {scannableCode}
                                </div>
                            </div>
                            <div className="rounded-md px-2.5 py-1.5" style={{ background: '#ffffff', border: '1px solid var(--line)' }}>
                                <Barcode128 value={scannableCode} height={30} />
                            </div>
                        </div>
                    )}
                </Section>

                {/* Pricing & Opening Stock Costing (Note 16: clean layout + auto-calculated Average Cost) */}
                <Section
                    title={t('Pricing & Opening Stock Costing')}
                    desc={forEdit ? t('Manage selling rates and review weighted average cost.') : t('Set your selling price and opening purchase batch so Average Cost is calculated automatically.')}
                >
                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <Field
                            label={`${t('Sell Price')} *`}
                            error={inlineErrors.priceInvalid ? t('Enter a valid non-negative selling price.') : ''}
                        >
                            <input
                                className="sn-input sn-num"
                                type="text"
                                inputMode="decimal"
                                name="price"
                                placeholder="0.00"
                                style={inlineErrors.priceInvalid ? { borderColor: '#dc2626', background: '#fef2f2' } : undefined}
                                value={data.price}
                                onChange={(e) => setData('price', cleanDecimal(e.target.value))}
                                required
                            />
                        </Field>
                        <Field label={t('Website Regular Price')}>
                            <input
                                className="sn-input sn-num"
                                type="text"
                                inputMode="decimal"
                                name="originalPrice"
                                placeholder="0.00"
                                value={data.original_price}
                                onChange={(e) => setData('original_price', cleanDecimal(e.target.value))}
                            />
                        </Field>
                        <Field label={t('Low Stock Alert Qty')} hint={t('Amber badge when available <= this count.')}>
                            <input
                                className="sn-input sn-num"
                                type="text"
                                inputMode="numeric"
                                name="stockOutAlertQty"
                                placeholder="5"
                                value={data.alert_qty}
                                onChange={(e) => setData('alert_qty', cleanInt(e.target.value))}
                            />
                        </Field>
                    </div>

                    {!forEdit ? (
                        <div
                            className="rounded-xl border p-4 space-y-3"
                            style={{ borderColor: 'var(--line)', background: 'var(--track-bg)' }}
                            data-testid="opening-stock-costing-box"
                        >
                            <div className="flex items-center justify-between gap-2 flex-wrap">
                                <div className="flex items-center gap-2">
                                    <Calculator size={15} style={{ color: '#411550' }} aria-hidden="true" />
                                    <span className="text-xs font-extrabold uppercase tracking-wider" style={{ color: 'var(--ink)' }}>
                                        {t('Opening Stock & Auto Average Cost')}
                                    </span>
                                </div>
                                <span className="text-[11.5px]" style={{ color: 'var(--mut)' }}>
                                    {t('Enter Opening Qty + Total Cost (or Unit Cost)')}
                                </span>
                            </div>

                            <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                                <Field label={t('Opening Quantity')}>
                                    <input
                                        className="sn-input sn-num"
                                        style={{ background: 'var(--card)' }}
                                        type="text"
                                        inputMode="numeric"
                                        name="stockQty"
                                        placeholder="0"
                                        value={data.stock_qty}
                                        onChange={(e) => handleOpeningQtyChange(e.target.value)}
                                        data-testid="add-product-opening-qty"
                                    />
                                </Field>
                                <Field label={t('Total Purchase Cost')}>
                                    <input
                                        className="sn-input sn-num"
                                        style={{ background: 'var(--card)' }}
                                        type="text"
                                        inputMode="decimal"
                                        name="totalPurchaseCost"
                                        placeholder="e.g. 25000"
                                        value={totalPurchaseCost}
                                        onChange={(e) => handleTotalPurchaseCostChange(e.target.value)}
                                        data-testid="add-product-total-cost"
                                    />
                                </Field>
                                <Field label={t('Unit Cost (Auto Avg)')}>
                                    <input
                                        className="sn-input sn-num"
                                        style={{ background: 'var(--card)' }}
                                        type="text"
                                        inputMode="decimal"
                                        name="costPrice"
                                        placeholder="0.00"
                                        value={data.cost}
                                        onChange={(e) => handleUnitCostChange(e.target.value)}
                                        data-testid="add-product-avg-cost"
                                    />
                                </Field>
                            </div>

                            <div
                                className="rounded-lg border px-3.5 py-2.5 flex flex-wrap items-center justify-between gap-3 text-xs"
                                style={{ borderColor: 'var(--line)', background: 'var(--card)' }}
                            >
                                <span>
                                    {t('Auto Average Cost / Unit')}:{' '}
                                    <strong className="sn-num text-sm" style={{ color: '#411550' }} data-testid="auto-avg-cost-preview">
                                        {unitCostNum > 0 ? tk(unitCostNum) : '—'}
                                    </strong>
                                </span>
                                {openingQtyNum > 0 && openingValue > 0 && (
                                    <span>
                                        {t('Opening Value')}:{' '}
                                        <strong className="sn-num" style={{ color: 'var(--ink)' }}>{tk(openingValue)}</strong>
                                    </span>
                                )}
                                {marginInfo.profit !== null && (
                                    <span>
                                        {t('Profit / Unit')}:{' '}
                                        <strong className="sn-num" style={{ color: marginInfo.profit >= 0 ? 'var(--ok)' : 'var(--bad)' }}>
                                            {tk(marginInfo.profit)} ({toLocaleDigits(marginInfo.marginPct)}%)
                                        </strong>
                                    </span>
                                )}
                            </div>
                        </div>
                    ) : (
                        <>
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <Field label={t('Weighted Avg Cost')}>
                                    <input
                                        className="sn-input sn-num"
                                        type="text"
                                        inputMode="decimal"
                                        name="costPrice"
                                        placeholder="0.00"
                                        value={data.cost}
                                        onChange={(e) => setData('cost', cleanDecimal(e.target.value))}
                                    />
                                </Field>
                                <Field label={t('Current Stock Qty')} hint={t('Edit stock via quick stepper or Stock Ledger adjustment.')}>
                                    <input
                                        className="sn-input sn-num"
                                        type="number"
                                        name="stockQty"
                                        value={data.stock_qty}
                                        disabled
                                    />
                                </Field>
                            </div>
                            <div className="rounded-lg border p-3 flex flex-wrap items-center justify-between gap-3 text-sm" style={{ borderColor: 'var(--line)', background: 'var(--track-bg)' }}>
                                {marginInfo.profit !== null ? (
                                    <>
                                        <span>
                                            {t('Real Profit / Unit')}:{' '}
                                            <b className="sn-num" style={{ color: marginInfo.profit >= 0 ? 'var(--ok)' : 'var(--bad)' }}>
                                                {tk(marginInfo.profit)}
                                            </b>
                                        </span>
                                        <span>
                                            {t('Gross Margin')}:{' '}
                                            <b className="sn-num" style={{ color: marginInfo.marginPct >= 15 ? 'var(--ok)' : 'var(--warn)' }}>
                                                {toLocaleDigits(marginInfo.marginPct)}%
                                            </b>
                                        </span>
                                    </>
                                ) : (
                                    <span style={{ fontSize: 12, color: 'var(--mut)' }}>
                                        {t('Enter both Cost Price and Sell Price to calculate true margin.')}
                                    </span>
                                )}
                            </div>
                        </>
                    )}

                    <div className="border-t pt-3 space-y-2" style={{ borderColor: 'var(--line)' }}>
                        <SwitchRow
                            checked={!!data.manage_stock}
                            onChange={(v) => setData('manage_stock', v)}
                            label={t('Manage Stock')}
                            hint={t('Track current inventory count and block oversell.')}
                        />
                        <SwitchRow
                            checked={!!data.featured}
                            onChange={(v) => setData('featured', v)}
                            label={t('Featured Product')}
                            hint={t('Display this product prominently on your website store.')}
                        />
                    </div>
                </Section>

                {setMode && (
                    <Section title={t('Product Mode')} desc={t('Choose whether this item has size/color variants.')}>
                        <div className="flex flex-wrap gap-2">
                            <button
                                type="button"
                                onClick={() => setMode('single')}
                                className={`sn-btn ${mode === 'single' ? 'sn-btn-pri' : ''}`}
                            >
                                {t('Single SKU')}
                            </button>
                            <button
                                type="button"
                                onClick={() => setMode('variants')}
                                className={`sn-btn ${mode === 'variants' ? 'sn-btn-pri' : ''}`}
                            >
                                {t('With Variants')}
                            </button>
                        </div>

                        {mode === 'variants' && (
                            <div className="space-y-2.5 pt-2">
                                {variants.map((v, i) => (
                                    <div key={i} className="grid grid-cols-1 sm:grid-cols-[1fr_110px_100px_38px] gap-2 items-center rounded-lg border p-2.5" style={{ borderColor: 'var(--line)', background: 'var(--track-bg)' }}>
                                        <input
                                            className="sn-input"
                                            placeholder={t('e.g. Size: L / Color: Red')}
                                            value={v.name}
                                            onChange={(e) => {
                                                const n = [...variants];
                                                n[i] = { ...n[i], name: e.target.value };
                                                setVariants(n);
                                            }}
                                        />
                                        <input
                                            className="sn-input"
                                            type="number"
                                            placeholder={t('Price')}
                                            value={v.price}
                                            onChange={(e) => {
                                                const n = [...variants];
                                                n[i] = { ...n[i], price: e.target.value };
                                                setVariants(n);
                                            }}
                                        />
                                        <input
                                            className="sn-input"
                                            type="number"
                                            placeholder={t('Stock')}
                                            value={v.stock_qty}
                                            onChange={(e) => {
                                                const n = [...variants];
                                                n[i] = { ...n[i], stock_qty: e.target.value };
                                                setVariants(n);
                                            }}
                                        />
                                        <button
                                            type="button"
                                            className="sn-icon-btn"
                                            aria-label={t('Remove')}
                                            onClick={() => setVariants(variants.filter((_, j) => j !== i))}
                                        >
                                            <Trash2 size={14} aria-hidden="true" />
                                        </button>
                                    </div>
                                ))}
                                <button
                                    type="button"
                                    className="sn-btn sn-btn-sm"
                                    onClick={() => setVariants([...variants, { name: '', price: data.price || '', stock_qty: 0 }])}
                                >
                                    <Plus size={13} aria-hidden="true" />
                                    <span>{t('Add Variant')}</span>
                                </button>
                            </div>
                        )}
                    </Section>
                )}

                {data.type === 'combo' && setComponents && (
                    <Section title={t('Combo Components')} desc={t('The products this combo is made of. Selling the combo takes stock from these components.')}>
                        <div className="space-y-2.5">
                            {(components || []).map((c, i) => (
                                <div key={i} className="flex flex-wrap gap-2 items-center">
                                    <select
                                        className="sn-select flex-1 min-w-[180px]"
                                        value={c.product_id || ''}
                                        onChange={(e) => {
                                            const n = [...components];
                                            n[i] = { ...n[i], product_id: e.target.value };
                                            setComponents(n);
                                        }}
                                    >
                                        <option value="">{t('Select product')}</option>
                                        {allProducts
                                            .filter((p) => p.id !== selfId && (!p.has_variants || String(p.id) === String(c.product_id)))
                                            .map((p) => (
                                                <option key={p.id} value={p.id}>{p.name}{p.sku ? ` (${p.sku})` : ''}</option>
                                            ))}
                                    </select>
                                    <input
                                        className="sn-input w-24"
                                        type="number"
                                        min="1"
                                        placeholder={t('Qty')}
                                        value={c.qty}
                                        onChange={(e) => {
                                            const n = [...components];
                                            n[i] = { ...n[i], qty: e.target.value };
                                            setComponents(n);
                                        }}
                                    />
                                    <button
                                        type="button"
                                        className="sn-icon-btn"
                                        aria-label={t('Remove')}
                                        onClick={() => setComponents(components.filter((_, j) => j !== i))}
                                    >
                                        <Trash2 size={14} aria-hidden="true" />
                                    </button>
                                </div>
                            ))}
                            <button
                                type="button"
                                className="sn-btn sn-btn-sm"
                                onClick={() => setComponents([...(components || []), { product_id: '', qty: 1 }])}
                            >
                                <Plus size={13} aria-hidden="true" />
                                <span>{t('Add Component')}</span>
                            </button>
                            <div style={{ fontSize: 11.5, color: 'var(--mut)' }}>{t('Products with variants cannot be used as combo components.')}</div>
                        </div>
                    </Section>
                )}

                <Section title={t('Media & Images')} desc={t('Drag and drop product photo with instant preview or add extra gallery links.')}>
                    <PhotoUploadField
                        imageFile={data.image}
                        onImageChange={(file) => setData('image', file)}
                        currentImage={currentImage}
                        removeImage={!!data.remove_image}
                        onToggleRemove={(val) => setData('remove_image', val)}
                        gallery={data.gallery || []}
                        onGalleryChange={(next) => setData('gallery', next)}
                        galleryFiles={data.gallery_files || []}
                        onGalleryFilesChange={(next) => setData('gallery_files', next)}
                        forEdit={forEdit}
                    />
                </Section>

                <Section title={t('Offer & Catalog Info')} desc={t('Optional campaign pricing, search aliases, and storefront descriptions.')}>
                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <Field
                            label={t('Offer Price')}
                            error={inlineErrors.offerPriceInvalid ? t('Offer price cannot be higher than selling price.') : ''}
                        >
                            <input
                                className="sn-input sn-num"
                                type="text"
                                inputMode="decimal"
                                placeholder="0.00"
                                style={inlineErrors.offerPriceInvalid ? { borderColor: '#dc2626', background: '#fef2f2' } : undefined}
                                value={data.offer_price}
                                onChange={(e) => setData('offer_price', cleanDecimal(e.target.value))}
                            />
                        </Field>
                        <Field label={t('Offer Starts')}>
                            <input className="sn-input" type="date" value={data.offer_starts_at} onChange={(e) => setData('offer_starts_at', e.target.value)} />
                        </Field>
                        <Field
                            label={t('Offer Ends')}
                            error={inlineErrors.offerDateInvalid ? t('Offer end date cannot be before start date.') : ''}
                        >
                            <input
                                className="sn-input"
                                type="date"
                                style={inlineErrors.offerDateInvalid ? { borderColor: '#dc2626', background: '#fef2f2' } : undefined}
                                value={data.offer_ends_at}
                                onChange={(e) => setData('offer_ends_at', e.target.value)}
                            />
                        </Field>
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <Field label={t('Other Names (comma separated)')}>
                            <input className="sn-input" type="text" placeholder={t('e.g. sada panjabi, eid panjabi')} value={data.aliases} onChange={(e) => setData('aliases', e.target.value)} />
                        </Field>
                        <Field label={t('Max Discount % for this product')} hint={t('Leave blank to use shop default, or set 0 for Fixed Price (no bargaining).')}>
                            <input className="sn-input sn-num" type="number" min="0" max="90" placeholder={t('Shop default')} value={data.max_discount_pct} onChange={(e) => setData('max_discount_pct', e.target.value)} />
                        </Field>
                    </div>
                    <div className="rounded-lg border p-3.5 space-y-3" style={{ borderColor: 'var(--line)', background: 'var(--bg-soft, #faf9fc)' }}>
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <div className="text-xs font-bold" style={{ color: 'var(--ink)' }}>{t('Selling Unit & Pack / Combo Setup (Dynamic AI Pricing)')}</div>
                                <div className="text-[11px]" style={{ color: 'var(--mut)' }}>{t('Configure whether this item sells per piece, pack/combo (e.g. 3 pieces = 1 combo), set, weight, length, or volume.')}</div>
                            </div>
                        </div>
                        {data.ai_pack_meta && !data.ai_pack_meta.confirmed && Number(data.ai_pack_meta.suggested_units_per_pack || 1) > 1 && (
                            <div className="rounded-md border px-3 py-2 text-xs flex flex-wrap items-center justify-between gap-2" style={{ borderColor: '#f59e0b', background: '#fffbeb', color: '#92400e' }}>
                                <span>{data.ai_pack_meta.reason || t('AI detected a pack/combo — confirm before AI uses it for quantity math.')}</span>
                                <button
                                    type="button"
                                    className="sn-btn sn-btn-sm"
                                    onClick={() => {
                                        setData('sale_type', data.ai_pack_meta.suggested_sale_type || 'combo');
                                        setData('unit_label', data.ai_pack_meta.suggested_unit_label || 'পিস');
                                        setData('units_per_pack', String(data.ai_pack_meta.suggested_units_per_pack || 1));
                                        setData('confirm_ai_pack', true);
                                        setData('ai_pack_meta', { ...data.ai_pack_meta, confirmed: true });
                                    }}
                                >
                                    {t('Confirm Proposal')}
                                </button>
                            </div>
                        )}
                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                            <Field label={t('Selling Type')}>
                                <select className="sn-input" value={data.sale_type || 'single'} onChange={(e) => setData('sale_type', e.target.value)}>
                                    <option value="single">{t('Single Unit')}</option>
                                    <option value="combo">{t('Combo')}</option>
                                    <option value="pack">{t('Pack')}</option>
                                    <option value="set">{t('Set')}</option>
                                    <option value="weight">{t('Weight (kg / g)')}</option>
                                    <option value="length">{t('Length (yard / m)')}</option>
                                    <option value="volume">{t('Volume (L / ml)')}</option>
                                </select>
                            </Field>
                            <Field label={t('Unit Label (একক)')}>
                                <input className="sn-input" type="text" placeholder={t('পিস / সেট / প্যাক / কেজি / গজ')} value={data.unit_label ?? 'পিস'} onChange={(e) => setData('unit_label', e.target.value)} />
                            </Field>
                            <Field label={t('Units per Pack / Combo')}>
                                <input className="sn-input sn-num" type="number" min="0.01" step="any" placeholder="1" value={data.units_per_pack ?? 1} onChange={(e) => setData('units_per_pack', e.target.value)} />
                            </Field>
                            <Field label={t('Stock Unit Mode')}>
                                <select className="sn-input" value={data.stock_unit_mode || 'pack'} onChange={(e) => setData('stock_unit_mode', e.target.value)}>
                                    <option value="pack">{t('Per Pack / SKU (1 stock = 1 sold unit)')}</option>
                                    <option value="piece">{t('Per Piece (deducts Units per Pack)')}</option>
                                </select>
                            </Field>
                            <Field label={t('Min Order Qty')}>
                                <input className="sn-input sn-num" type="number" min="0.01" step="any" placeholder="1" value={data.min_order_qty ?? 1} onChange={(e) => setData('min_order_qty', e.target.value)} />
                            </Field>
                            <Field label={t('Qty Step')}>
                                <input className="sn-input sn-num" type="number" min="0.01" step="any" placeholder="1" value={data.qty_step ?? 1} onChange={(e) => setData('qty_step', e.target.value)} />
                            </Field>
                        </div>
                        <label className="inline-flex items-center gap-2 text-xs" style={{ color: 'var(--ink)' }}>
                            <input
                                type="checkbox"
                                checked={Boolean(data.allow_mix_variants)}
                                onChange={(e) => setData('allow_mix_variants', e.target.checked)}
                            />
                            <span>{t('Allow customers to mix colors/designs inside a pack or combo')}</span>
                        </label>
                    </div>
                    <div className="rounded-lg border p-3.5 space-y-3" style={{ borderColor: 'var(--line)', background: 'var(--bg-soft, #faf9fc)' }}>
                        <div>
                            <div className="text-xs font-bold" style={{ color: 'var(--ink)' }}>{t('AI Product Details (Fabric, Width, Yards, Color, Design)')}</div>
                            <div className="text-[11px]" style={{ color: 'var(--mut)' }}>{t('AI uses these exact facts to answer customer questions about cloth, color fastness, yards, and designs without guessing.')}</div>
                        </div>
                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                            <Field label={t('Fabric (কাপড়)')}>
                                <input className="sn-input" type="text" placeholder={t('e.g. ১০০% সুতি / লোন কটন')} value={data.ai_specs?.fabric || ''} onChange={(e) => setData('ai_specs', { ...(data.ai_specs || {}), fabric: e.target.value })} />
                            </Field>
                            <Field label={t('Width (বহর)')}>
                                <input className="sn-input" type="text" placeholder={t('e.g. ৮০ ইঞ্চি')} value={data.ai_specs?.width || ''} onChange={(e) => setData('ai_specs', { ...(data.ai_specs || {}), width: e.target.value })} />
                            </Field>
                            <Field label={t('Length / Yards (গজ/মাপ)')}>
                                <input className="sn-input" type="text" placeholder={t('e.g. ২ গজ / জামা ৩ গজ, ওড়না ২.৫ গজ')} value={data.ai_specs?.yards || ''} onChange={(e) => setData('ai_specs', { ...(data.ai_specs || {}), yards: e.target.value })} />
                            </Field>
                            <Field label={t('Color Fastness (রং গ্যারান্টি)')}>
                                <input className="sn-input" type="text" placeholder={t('e.g. রং উঠবে না, কালার গাঢ় হবে')} value={data.ai_specs?.color_fastness || ''} onChange={(e) => setData('ai_specs', { ...(data.ai_specs || {}), color_fastness: e.target.value })} />
                            </Field>
                            <Field label={t('Available Colors (কালার)')}>
                                <input className="sn-input" type="text" placeholder={t('e.g. মেরুন, নেভি ব্লু, বটল গ্রিন')} value={data.ai_specs?.colors || ''} onChange={(e) => setData('ai_specs', { ...(data.ai_specs || {}), colors: e.target.value })} />
                            </Field>
                            <Field label={t('Designs (ডিজাইন)')}>
                                <input className="sn-input" type="text" placeholder={t('e.g. ফ্লোরাল প্রিন্ট, জয়পুরী')} value={data.ai_specs?.designs || ''} onChange={(e) => setData('ai_specs', { ...(data.ai_specs || {}), designs: e.target.value })} />
                            </Field>
                        </div>
                    </div>
                    <Field label={t('Short Description')}>
                        <textarea
                            className="sn-input"
                            style={{ minHeight: 74, height: 'auto', paddingTop: 9, paddingBottom: 9 }}
                            placeholder={t('Summarize product features...')}
                            value={data.short_description || ''}
                            onChange={(e) => setData('short_description', e.target.value)}
                        />
                    </Field>
                    <Field label={t('Long Description')}>
                        <textarea
                            className="sn-input"
                            style={{ minHeight: 96, height: 'auto', paddingTop: 9, paddingBottom: 9 }}
                            placeholder={t('Detailed description showing in storefront...')}
                            value={data.long_description || ''}
                            onChange={(e) => setData('long_description', e.target.value)}
                        />
                    </Field>
                    {readiness?.missing?.length > 0 && (
                        <div className="text-xs" style={{ color: 'var(--mut)' }}>
                            {t('Catalog completeness missing')}: {readiness.missing.map((x) => t(x)).join(', ')}
                        </div>
                    )}
                </Section>
            </div>

            <div className="space-y-4 lg:space-y-5">
                <Section title={t('Organization')} desc={t('Category, brand, and default supplier for purchases.')}>
                    <Field label={t('Primary Category')}>
                        <select className="sn-select" value={data.category_id || ''} onChange={(e) => setData('category_id', e.target.value)}>
                            <option value="">{t('Select')}</option>
                            {categoryList.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                        </select>
                    </Field>
                    <div className="flex gap-2">
                        <input
                            ref={catInputRef}
                            className="sn-input flex-1"
                            placeholder={t('Create Category')}
                            value={newCategory}
                            onChange={(e) => setNewCategory(e.target.value)}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter') {
                                    e.preventDefault();
                                    addCategory();
                                }
                            }}
                        />
                        <button type="button" className="sn-btn" disabled={catBusy} onClick={addCategory} aria-label={t('Add category')}>
                            <Plus size={14} aria-hidden="true" />
                        </button>
                    </div>

                    <Field label={t('Product Brand')}>
                        <select className="sn-select" value={data.brand_id || ''} onChange={(e) => setData('brand_id', e.target.value)} data-testid="product-brand-select">
                            <option value="">{t('Select')}</option>
                            {brandList.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
                        </select>
                    </Field>
                    <div className="flex gap-2">
                        <input
                            ref={brandInputRef}
                            className="sn-input flex-1"
                            placeholder={t('Create Brand')}
                            value={newBrand}
                            onChange={(e) => setNewBrand(e.target.value)}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter') {
                                    e.preventDefault();
                                    addBrand();
                                }
                            }}
                            data-testid="inline-brand-input"
                        />
                        <button type="button" className="sn-btn" disabled={brandBusy} onClick={addBrand} aria-label={t('Add brand')} data-testid="inline-brand-add-btn">
                            <Plus size={14} aria-hidden="true" />
                        </button>
                    </div>

                    <div className="inv-field">
                        <div className="flex items-center justify-between gap-2 mb-1">
                            <label className="inv-label" style={{ margin: 0 }}>{t('Default Supplier')}</label>
                            <button
                                type="button"
                                onClick={() => { setSupError(''); setSupModalOpen(true); }}
                                className="inline-flex items-center gap-1 text-xs font-bold cursor-pointer"
                                style={{ color: '#411550', background: 'none', border: 'none', padding: 0 }}
                                data-testid="product-add-supplier-btn"
                            >
                                <Plus size={12} aria-hidden="true" />
                                <span>{t('Add Supplier')}</span>
                            </button>
                        </div>
                        <select
                            className="sn-select"
                            value={data.supplier_id || ''}
                            onChange={(e) => setData('supplier_id', e.target.value)}
                            data-testid="product-supplier-select"
                        >
                            <option value="">{t('Optional - select supplier')}</option>
                            {supplierList.map((s) => (
                                <option key={s.id} value={s.id}>
                                    {s.name}{s.phone ? ` (${s.phone})` : ''}
                                </option>
                            ))}
                        </select>
                        <p style={{ margin: '2px 0 0', fontSize: 11.5, color: 'var(--mut)', lineHeight: 1.4 }}>
                            {t('Auto-selected when creating a New Purchase Bill for this product.')}
                        </p>
                    </div>

                    <Field label={t('Product Type')}>
                        <select className="sn-select" value={data.type || 'single'} onChange={(e) => setData('type', e.target.value)}>
                            <option value="single">{t('Single')}</option>
                            <option value="combo">{t('Combo')}</option>
                            <option value="wrap">{t('Wrap')}</option>
                        </select>
                    </Field>
                </Section>

                <Section title={t('Shipping Specs')} desc="">
                    <Field label={t('Product Weight')}>
                        <div className="flex gap-2">
                            <input className="sn-input sn-num flex-1" type="number" step="0.001" value={data.weight || ''} onChange={(e) => setData('weight', e.target.value)} />
                            <select className="sn-select w-24" value={data.weight_unit || 'kg'} onChange={(e) => setData('weight_unit', e.target.value)}>
                                <option value="kg">kg</option>
                                <option value="g">g</option>
                            </select>
                        </div>
                    </Field>
                </Section>

                <Section title={t('Store Access')} desc={t('Mark businesses this product is listed inside.')}>
                    <Field label={t('Assign to Business')}>
                        <div className="rounded-lg border px-3 py-2 text-sm font-semibold" style={{ borderColor: 'var(--line)', background: 'var(--track-bg)', color: 'var(--ink)' }}>
                            {businessName || t('Your Business')}
                        </div>
                    </Field>
                </Section>

                <Section title={t('Extra Details')} desc="">
                    <Field label={t('Default Shipping Note')}>
                        <textarea
                            className="sn-input"
                            style={{ minHeight: 70, height: 'auto', paddingTop: 9, paddingBottom: 9 }}
                            placeholder={t('Add special packaging/delivery notes...')}
                            value={data.shipping_note || ''}
                            onChange={(e) => setData('shipping_note', e.target.value)}
                        />
                    </Field>
                    <Field label={t('Internal Admin Note')}>
                        <textarea
                            className="sn-input"
                            style={{ minHeight: 70, height: 'auto', paddingTop: 9, paddingBottom: 9 }}
                            placeholder={t('Supplier, batch info, etc...')}
                            value={data.admin_note || ''}
                            onChange={(e) => setData('admin_note', e.target.value)}
                        />
                    </Field>
                    <Field label={t('Warranty Policy')}>
                        <input className="sn-input" placeholder={t('e.g. 6 Months brand warranty')} value={data.warranty_policy || ''} onChange={(e) => setData('warranty_policy', e.target.value)} />
                    </Field>
                    <Field label={t('Warranty Coverage')}>
                        <input className="sn-input" value={data.warranty_coverage || ''} onChange={(e) => setData('warranty_coverage', e.target.value)} />
                    </Field>
                </Section>
            </div>

            {/* Inline Add Supplier Dialog */}
            <Dialog open={supModalOpen} onOpenChange={setSupModalOpen}>
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <Building2 className="h-4 w-4 text-[#411550]" aria-hidden="true" />
                            <span>{t('Add Supplier')}</span>
                        </DialogTitle>
                        <DialogDescription>
                            {t('Create a supplier right here and set them as default for this product.')}
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={saveInlineSupplier} className="space-y-3">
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
                            />
                            {supPhoneInvalid && (
                                <div className="text-xs font-semibold" role="alert" style={{ color: '#dc2626' }}>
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
                                placeholder={t('Optional payment or delivery note...')}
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
                            >
                                {supBusy ? t('Saving...') : t('Save Supplier')}
                            </button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </div>
    );
}
