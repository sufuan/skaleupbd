import { useMemo, useState } from 'react';
import { Head, Link, useForm } from '@inertiajs/react';
import {
    CheckCircle2,
    FilePlus2,
    Heart,
    Paperclip,
    Plus,
    Search,
    ShoppingBag,
    SlidersHorizontal,
    Tag,
    Trash2,
    UserCheck,
    X,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { PageHeader } from '@/Components/UI/DesignSystem';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { fmt, fmtInt } from './ui';
import { calcOrderTotals, mergeOrderItem } from './orderHelpers';

const OPTIONAL_FIELDS = [
    { key: 'customer_email', label: 'Customer Email' },
    { key: 'district', label: 'District' },
    { key: 'area', label: 'Delivery Area / Thana' },
    { key: 'delivery_method', label: 'Courier / Delivery Method' },
    { key: 'payment_method', label: 'Payment Method' },
    { key: 'shipping_note', label: 'Courier / Shipping Note' },
    { key: 'delivery_note', label: 'Internal Order Note' },
    { key: 'reference_link', label: 'Reference Link' },
    { key: 'invoice_prefix', label: 'Invoice Prefix' },
    { key: 'tags', label: 'Order Tags' },
    { key: 'attachment', label: 'Attachment' },
];

function sanitizeNumericDraft(raw) {
    const str = String(raw ?? '').replace(/[^\d.]/g, '');
    if (str === '') return '';
    if (str.startsWith('0') && str.length > 1 && str[1] !== '.') {
        return str.replace(/^0+/, '') || '0';
    }
    return str;
}

function isValidBdPhone(raw) {
    const digits = String(raw || '').replace(/[\s\-()]/g, '');
    if (!digits) return true;
    const norm = digits.replace(/^\+?880/, '0');
    return /^01[3-9]\d{8}$/.test(norm);
}

const FALLBACK_COURIER_LABELS = new Set(['manual / other', 'manual/other', 'manual', 'other', 'assign later']);

export default function Create({
    prefill = {},
    sources = [],
    products = [],
    couriers = [],
    allTags = [],
    paymentMethods = [],
    defaults = {},
    toggles = {},
}) {
    const safeSources = useMemo(() => {
        const list = Array.isArray(sources) ? sources : [];
        const seen = new Set();
        const deduped = list
            .map((s) => (typeof s === 'string' ? { code: s, label: s } : { code: s?.code || s?.label, label: s?.label || s?.code }))
            .filter((s) => {
                if (!s.label || seen.has(s.label)) return false;
                seen.add(s.label);
                return true;
            });
        return deduped.length
            ? deduped
            : [
                  { code: 'FB', label: 'Facebook' },
                  { code: 'WEB', label: 'Website' },
                  { code: 'WHATSAPP', label: 'WhatsApp' },
                  { code: 'INSTAGRAM', label: 'Instagram' },
                  { code: 'TIKTOK', label: 'TikTok' },
                  { code: 'MANUAL', label: 'Manual' },
              ];
    }, [sources]);

    const safeCouriers = useMemo(() => {
        const list = Array.isArray(couriers) ? couriers : [];
        return list
            .map((c) => (typeof c === 'string' ? c : c?.label || c?.name || ''))
            .map((c) => c.trim())
            .filter((c) => c && !FALLBACK_COURIER_LABELS.has(c.toLowerCase()));
    }, [couriers]);

    const safePaymentMethods = useMemo(() => {
        const list = Array.isArray(paymentMethods) ? paymentMethods : [];
        return list.length ? list : ['Cash on Delivery', 'bKash', 'Nagad', 'Rocket', 'Bank'];
    }, [paymentMethods]);

    const normalizedTags = useMemo(() => {
        const list = Array.isArray(allTags) ? allTags : [];
        return list.map((item) => (typeof item === 'string' ? item : item?.name || '')).filter(Boolean);
    }, [allTags]);

    const prefillItems = useMemo(() => {
        const p = prefill?.product_id;
        if (!p) return [];
        const agreed = prefill?.agreed_price !== null && prefill?.agreed_price !== undefined && Number.isFinite(Number(prefill.agreed_price))
            ? Number(prefill.agreed_price)
            : null;
        if (typeof p === 'object' && p.name) {
            return [{ product_id: p.id, variant_id: null, name: p.name, sku: p.sku || '', qty: 1, price: agreed ?? Number(p.price || 0) }];
        }
        const match = (products || []).find((x) => String(x.id) === String(p));
        if (!match) return [];
        return [{ product_id: match.id, variant_id: null, name: match.name, sku: match.sku || '', qty: 1, price: agreed ?? Number(match.price || 0) }];
    }, [prefill, products]);

    const resolvedPrefillSource = useMemo(() => {
        const raw = String(prefill?.source || '').trim();
        if (!raw) return defaults?.source || safeSources[0]?.label || 'Facebook';
        const low = raw.toLowerCase();
        const hit = safeSources.find((s) => String(s.label).toLowerCase() === low || String(s.code).toLowerCase() === low);
        return hit ? hit.label : raw;
    }, [prefill?.source, defaults?.source, safeSources]);

    const resolvedPrefillDistrict = prefill?.has_prefill
        ? String(prefill?.district || '')
        : (prefill?.district || 'Dhaka');

    const resolvedPrefillDelivery = prefill?.delivery_charge !== null && prefill?.delivery_charge !== undefined && Number.isFinite(Number(prefill.delivery_charge))
        ? Math.max(0, Number(prefill.delivery_charge))
        : Number(defaults?.delivery_charge ?? 60);

    const [mode, setMode] = useState('manual'); // manual | approved | preorder
    const [layout, setLayout] = useState('v2'); // v2 | v1
    const [hidden, setHidden] = useState(() => (toggles?.show_email === false ? ['customer_email'] : []));

    // Exact 22 contract useForm fields from docs/frontend-contract.md
    // Keep numeric charge inputs as clean string drafts ('' = empty) so typing
    // "120" never produces a sticky leading zero ("0120") — Note 22.
    const form = useForm({
        customer_name: prefill?.customer_name || '',
        customer_phone: prefill?.customer_phone || '',
        customer_email: '',
        customer_address: prefill?.customer_address || '',
        district: resolvedPrefillDistrict,
        area: prefill?.area || '',
        source: resolvedPrefillSource,
        delivery_method: '',
        shipping_note: '',
        delivery_note: '',
        preorder_reason: '',
        notify_date: '',
        discount: '',
        delivery_charge: resolvedPrefillDelivery > 0 ? String(resolvedPrefillDelivery) : '',
        advance: '',
        txn_id: '',
        tags: [],
        payment_method: safePaymentMethods[0] || 'Cash on Delivery',
        reference_link: '',
        invoice_prefix: defaults?.invoice_slug || '',
        items: prefillItems,
        attachment: null,
    });

    const [prefsOpen, setPrefsOpen] = useState(false);
    const [prodQuery, setProdQuery] = useState('');
    const [favOnly, setFavOnly] = useState(false);
    const [favs, setFavs] = useState(() => new Set());
    const [variantProduct, setVariantProduct] = useState(null);
    const [customOpen, setCustomOpen] = useState(false);
    const [customName, setCustomName] = useState('');
    const [customPrice, setCustomPrice] = useState('');
    const [customQty, setCustomQty] = useState(1);
    const [tagInput, setTagInput] = useState('');
    const [lookupInfo, setLookupInfo] = useState(null);
    const [lookupBusy, setLookupBusy] = useState(false);

    const isShown = (key) => !hidden.includes(key);
    const toggleField = (key) => {
        setHidden((prev) => (prev.includes(key) ? prev.filter((x) => x !== key) : [...prev, key]));
    };

    const toggleFav = (id) => {
        setFavs((prev) => {
            const s = new Set(prev);
            if (s.has(id)) s.delete(id);
            else s.add(id);
            return s;
        });
    };

    const filteredProducts = useMemo(() => {
        const list = Array.isArray(products) ? products : [];
        const q = prodQuery.trim().toLowerCase();
        return list.filter((p) => {
            if (favOnly && !favs.has(p.id)) return false;
            if (!q) return true;
            return (
                String(p.name || '').toLowerCase().includes(q) ||
                String(p.sku || '').toLowerCase().includes(q)
            );
        });
    }, [products, prodQuery, favOnly, favs]);

    const totals = useMemo(
        () =>
            calcOrderTotals({
                items: form.data.items,
                shipping: Number(form.data.delivery_charge) || 0,
                discount: Number(form.data.discount) || 0,
                advance: Number(form.data.advance) || 0,
            }),
        [form.data.items, form.data.delivery_charge, form.data.discount, form.data.advance],
    );

    const isCodPayment = useMemo(() => {
        const pm = String(form.data.payment_method || '').trim().toLowerCase();
        return pm === '' || pm === 'cod' || pm.includes('cash on delivery');
    }, [form.data.payment_method]);

    const requiresTxnId = !isCodPayment && Boolean(toggles?.mandatory_advance_txn) && (Number(form.data.advance) || 0) > 0;
    const showTxnIdField = !isCodPayment || (Number(form.data.advance) || 0) > 0;

    // Real-time inline validation (Notes 21 & 22)
    const phoneInvalid = form.data.customer_phone.trim().length >= 5 && !isValidBdPhone(form.data.customer_phone);
    const discountTooHigh = totals.sub > 0 && (Number(form.data.discount) || 0) > totals.sub;
    const advanceTooHigh = totals.overpaid > 0;
    const missingTxnId = requiresTxnId && !String(form.data.txn_id || '').trim();
    const hasInlineErrors = phoneInvalid || discountTooHigh || advanceTooHigh || missingTxnId;

    const handleProductClick = (p) => {
        const variants = Array.isArray(p.variants) ? p.variants : [];
        if (variants.length > 0) {
            setVariantProduct(p);
            return;
        }
        form.setData(
            'items',
            mergeOrderItem(form.data.items, {
                product_id: p.id,
                variant_id: null,
                name: p.name,
                sku: p.sku || '',
                qty: 1,
                price: Number(p.price || 0),
            }),
        );
    };

    const pickVariant = (p, v) => {
        form.setData(
            'items',
            mergeOrderItem(form.data.items, {
                product_id: p.id,
                variant_id: v.id ?? v.name,
                name: `${p.name} (${v.name || v.label})`,
                sku: v.sku || p.sku || '',
                qty: 1,
                price: Number(v.price ?? p.price ?? 0),
            }),
        );
        setVariantProduct(null);
    };

    const addCustomProduct = (e) => {
        e.preventDefault();
        const nm = customName.trim();
        const pr = Number(customPrice);
        if (!nm || !Number.isFinite(pr) || pr < 0) return;
        form.setData(
            'items',
            mergeOrderItem(form.data.items, {
                product_id: null,
                variant_id: null,
                name: nm,
                sku: 'CUSTOM',
                qty: Math.max(1, Number(customQty) || 1),
                price: pr,
            }),
        );
        setCustomName('');
        setCustomPrice('');
        setCustomQty(1);
        setCustomOpen(false);
    };

    const updateItem = (idx, patch) => {
        form.setData(
            'items',
            form.data.items.map((it, i) => (i === idx ? { ...it, ...patch } : it)),
        );
    };

    const removeItem = (idx) => {
        form.setData(
            'items',
            form.data.items.filter((_, i) => i !== idx),
        );
    };

    const toggleTag = (tag) => {
        const cur = Array.isArray(form.data.tags) ? form.data.tags : [];
        form.setData('tags', cur.includes(tag) ? cur.filter((x) => x !== tag) : [...cur, tag]);
    };

    const addCustomTag = (e) => {
        if (e.key !== 'Enter') return;
        e.preventDefault();
        const val = tagInput.trim();
        if (!val) return;
        if (!form.data.tags.includes(val)) {
            form.setData('tags', [...form.data.tags, val]);
        }
        setTagInput('');
    };

    const runPhoneLookup = async () => {
        const ph = form.data.customer_phone.trim();
        if (ph.length < 10 || lookupBusy) return;
        setLookupBusy(true);
        try {
            const res = await fetch(`/pos/customer?phone=${encodeURIComponent(ph)}`, {
                headers: { Accept: 'application/json' },
            });
            if (res.ok) {
                const raw = await res.json();
                const json = raw?.customer && typeof raw.customer === 'object' ? { found: true, ...raw.customer } : raw;
                const found = json?.found ?? Boolean(json?.name || json?.phone || json?.address);
                setLookupInfo({ ...(json || {}), found });
                if (json?.name && !form.data.customer_name) form.setData('customer_name', json.name);
                if (json?.address && !form.data.customer_address) form.setData('customer_address', json.address);
            } else {
                setLookupInfo({ found: false });
            }
        } catch {
            setLookupInfo({ found: false });
        } finally {
            setLookupBusy(false);
        }
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        if (hasInlineErrors) return;
        form.transform((d) => ({
            ...d,
            discount: Math.max(0, Number(d.discount) || 0),
            delivery_charge: Math.max(0, Number(d.delivery_charge) || 0),
            advance: Math.max(0, Number(d.advance) || 0),
            mode,
            approve_now: mode === 'approved',
        }));
        form.post('/orders', { forceFormData: true });
    };

    return (
        <AppLayout title={t('New Order')}>
            <Head title={t('New Order')} />
            <div className="ord-pg">
                <PageHeader
                    title={t('New Order')}
                    subtitle={t('Fast order entry with phone lookup, live totals, and customizable field layout')}
                    action={
                        <>
                            <button type="button" className="sn-btn" onClick={() => setPrefsOpen(true)}>
                                <SlidersHorizontal size={14} strokeWidth={2} aria-hidden="true" />
                                <span>{t('Layouts & Fields')}</span>
                            </button>
                            <Link href="/orders" className="sn-btn">
                                {t('Order List')}
                            </Link>
                        </>
                    }
                />

                {/* Mode Switcher */}
                <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', flexWrap: 'wrap', gap: 10 }}>
                    <div className="ord-mode-seg" role="tablist" aria-label={t('Order entry mode')}>
                        {[
                            { key: 'manual', label: 'Manual Order' },
                            { key: 'approved', label: 'Approved Order' },
                            { key: 'preorder', label: 'Pre-Order' },
                        ].map((m) => (
                            <button
                                key={m.key}
                                type="button"
                                role="tab"
                                aria-selected={mode === m.key}
                                className={`ord-mode-btn ${mode === m.key ? 'is-on' : ''}`}
                                onClick={() => setMode(m.key)}
                            >
                                {t(m.label)}
                            </button>
                        ))}
                    </div>
                    <span className="ord-sub">
                        {mode === 'approved'
                            ? t('Saves directly as Processing and ready for courier booking')
                            : mode === 'preorder'
                              ? t('Saves as a Pre-Order queue item with restock notification')
                              : t('Saves as Pending for confirmation call')}
                    </span>
                </div>

                <form onSubmit={handleSubmit} className={`ord-create-grid ${layout === 'v1' ? 'is-v1' : ''}`}>
                    {/* Left Column: Customer + Products + Notes */}
                    <div style={{ display: 'flex', flexDirection: 'column', gap: 16 }}>
                        {/* Customer & Shipping Card */}
                        <section className="ord-card">
                            <div className="ord-card-head">
                                <div>
                                    <h2 className="ord-card-title">{t('Customer & Delivery')}</h2>
                                    <p className="ord-card-sub">{t('Enter phone to auto-fill returning buyer history and delivery rate')}</p>
                                </div>
                                {lookupInfo?.found && (
                                    <span className="ord-chip is-ok">
                                        <UserCheck size={12} aria-hidden="true" />
                                        <span>
                                            {t('Returning')} · {fmtInt(lookupInfo.delivered || 0)}/{fmtInt(lookupInfo.orders || 0)}
                                        </span>
                                    </span>
                                )}
                            </div>

                            <div className="ord-form-grid">
                                <div className="ord-field">
                                    <label htmlFor="ord-phone">{t('Customer Phone')} *</label>
                                    <div style={{ display: 'flex', gap: 6 }}>
                                        <input
                                            id="ord-phone"
                                            type="tel"
                                            className="sn-input sn-mono"
                                            style={phoneInvalid ? { borderColor: '#dc2626' } : undefined}
                                            required
                                            value={form.data.customer_phone}
                                            onChange={(e) => form.setData('customer_phone', e.target.value)}
                                            onBlur={runPhoneLookup}
                                            placeholder="017XXXXXXXX"
                                        />
                                        <button
                                            type="button"
                                            className="sn-btn sn-btn-sm"
                                            onClick={runPhoneLookup}
                                            disabled={lookupBusy || form.data.customer_phone.trim().length < 10}
                                        >
                                            {lookupBusy ? t('Checking...') : t('Check')}
                                        </button>
                                    </div>
                                    {phoneInvalid && (
                                        <span className="ord-sub" role="alert" style={{ color: '#dc2626', fontWeight: 600 }}>
                                            {t('Enter a valid 11-digit Bangladesh mobile number (e.g. 017XXXXXXXX).')}
                                        </span>
                                    )}
                                    {form.errors.customer_phone && <span className="ord-sub" style={{ color: 'var(--bad)' }}>{form.errors.customer_phone}</span>}
                                </div>

                                <div className="ord-field">
                                    <label htmlFor="ord-name">{t('Customer Name')} *</label>
                                    <input
                                        id="ord-name"
                                        className="sn-input"
                                        required
                                        value={form.data.customer_name}
                                        onChange={(e) => form.setData('customer_name', e.target.value)}
                                        placeholder={t('Full name')}
                                    />
                                    {form.errors.customer_name && <span className="ord-sub" style={{ color: 'var(--bad)' }}>{form.errors.customer_name}</span>}
                                </div>

                                <div className="ord-field is-full">
                                    <label htmlFor="ord-addr">{t('Full Delivery Address')} *</label>
                                    <textarea
                                        id="ord-addr"
                                        className="sn-input"
                                        rows={2}
                                        required
                                        value={form.data.customer_address}
                                        onChange={(e) => form.setData('customer_address', e.target.value)}
                                        placeholder={t('House, Road, Block, Landmark, Thana, District')}
                                    />
                                    {form.errors.customer_address && <span className="ord-sub" style={{ color: 'var(--bad)' }}>{form.errors.customer_address}</span>}
                                </div>

                                {isShown('district') && (
                                    <div className="ord-field">
                                        <label htmlFor="ord-district">{t('District')}</label>
                                        <input
                                            id="ord-district"
                                            className="sn-input"
                                            value={form.data.district}
                                            onChange={(e) => form.setData('district', e.target.value)}
                                            placeholder="Dhaka, Chattogram..."
                                        />
                                    </div>
                                )}

                                {isShown('area') && (
                                    <div className="ord-field">
                                        <label htmlFor="ord-area">{t('Area / Thana')}</label>
                                        <input
                                            id="ord-area"
                                            className="sn-input"
                                            value={form.data.area}
                                            onChange={(e) => form.setData('area', e.target.value)}
                                            placeholder={t('Mirpur 10, Dhanmondi, Uttara...')}
                                        />
                                    </div>
                                )}

                                <div className="ord-field">
                                    <label htmlFor="ord-source">
                                        {t('Order Source')}{toggles?.mandatory_source ? ' *' : ''}
                                    </label>
                                    <select
                                        id="ord-source"
                                        className="sn-select"
                                        required={Boolean(toggles?.mandatory_source)}
                                        value={form.data.source}
                                        onChange={(e) => form.setData('source', e.target.value)}
                                    >
                                        {safeSources.map((s) => (
                                            <option key={s.code} value={s.label}>
                                                {s.label}
                                            </option>
                                        ))}
                                    </select>
                                </div>

                                {isShown('delivery_method') && (
                                    <div className="ord-field">
                                        <label htmlFor="ord-courier">{t('Delivery Method')}</label>
                                        <select
                                            id="ord-courier"
                                            className="sn-select"
                                            value={form.data.delivery_method}
                                            onChange={(e) => form.setData('delivery_method', e.target.value)}
                                        >
                                            <option value="">{t('Assign Later')}</option>
                                            {safeCouriers.map((c) => (
                                                <option key={c} value={c}>
                                                    {c}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                )}

                                {isShown('customer_email') && (
                                    <div className="ord-field">
                                        <label htmlFor="ord-email">{t('Customer Email')}</label>
                                        <input
                                            id="ord-email"
                                            type="email"
                                            className="sn-input"
                                            value={form.data.customer_email}
                                            onChange={(e) => form.setData('customer_email', e.target.value)}
                                            placeholder="buyer@example.com"
                                        />
                                    </div>
                                )}

                                {mode === 'preorder' && (
                                    <>
                                        <div className="ord-field">
                                            <label htmlFor="ord-pre-reason">{t('Pre-Order Reason')}</label>
                                            <input
                                                id="ord-pre-reason"
                                                className="sn-input"
                                                value={form.data.preorder_reason}
                                                onChange={(e) => form.setData('preorder_reason', e.target.value)}
                                                placeholder={t('Stock coming, Size not available...')}
                                            />
                                        </div>
                                        <div className="ord-field">
                                            <label htmlFor="ord-notify-date">{t('Notify Date')}</label>
                                            <input
                                                id="ord-notify-date"
                                                type="date"
                                                className="sn-input"
                                                value={form.data.notify_date}
                                                onChange={(e) => form.setData('notify_date', e.target.value)}
                                            />
                                        </div>
                                    </>
                                )}

                                {isShown('reference_link') && (
                                    <div className="ord-field">
                                        <label htmlFor="ord-ref">{t('Reference Link')}</label>
                                        <input
                                            id="ord-ref"
                                            type="url"
                                            className="sn-input"
                                            value={form.data.reference_link}
                                            onChange={(e) => form.setData('reference_link', e.target.value)}
                                            placeholder="https://..."
                                        />
                                    </div>
                                )}

                                {isShown('invoice_prefix') && (
                                    <div className="ord-field">
                                        <label htmlFor="ord-prefix">{t('Invoice Prefix')}</label>
                                        <input
                                            id="ord-prefix"
                                            className="sn-input sn-mono"
                                            value={form.data.invoice_prefix}
                                            onChange={(e) => form.setData('invoice_prefix', e.target.value)}
                                            placeholder="INV-"
                                        />
                                    </div>
                                )}
                            </div>
                        </section>

                        {/* Product Selector Card */}
                        <section className="ord-card">
                            <div className="ord-card-head">
                                <div>
                                    <h2 className="ord-card-title">{t('Products & Items')}</h2>
                                    <p className="ord-card-sub">{t('Click any product to add — click again to increase quantity')}</p>
                                </div>
                                <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap' }}>
                                    <button
                                        type="button"
                                        className={`sn-btn sn-btn-sm ${favOnly ? 'sn-btn-pri' : ''}`}
                                        onClick={() => setFavOnly((v) => !v)}
                                    >
                                        <Heart size={13} aria-hidden="true" />
                                        <span>{t('Favorites')}</span>
                                    </button>
                                    <button type="button" className="sn-btn sn-btn-sm" onClick={() => setCustomOpen(true)}>
                                        <Plus size={13} aria-hidden="true" />
                                        <span>{t('Custom Item')}</span>
                                    </button>
                                </div>
                            </div>

                            <div className="ord-search-wrap" style={{ marginBottom: 12 }}>
                                <Search size={15} className="ord-search-ic" aria-hidden="true" />
                                <input
                                    type="search"
                                    className="sn-input ord-search-inp"
                                    value={prodQuery}
                                    onChange={(e) => setProdQuery(e.target.value)}
                                    placeholder={t('Search products by name or SKU...')}
                                    aria-label={t('Search products')}
                                />
                            </div>

                            {filteredProducts.length === 0 ? (
                                <p className="ord-sub" style={{ textAlign: 'center', padding: '18px 0' }}>
                                    {t('No matching products found.')}
                                </p>
                            ) : (
                                <div className="ord-prod-grid">
                                    {filteredProducts.slice(0, 12).map((p) => {
                                        const isFav = favs.has(p.id);
                                        const variants = Array.isArray(p.variants) ? p.variants : [];
                                        const inCart = form.data.items.find((i) => i.product_id === p.id);
                                        return (
                                            <div key={p.id} className="ord-prod-tile" onClick={() => handleProductClick(p)}>
                                                <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start', gap: 6 }}>
                                                    <span className="ord-prod-name">{p.name}</span>
                                                    <button
                                                        type="button"
                                                        className="ord-copy-btn"
                                                        aria-label={t('Toggle favorite')}
                                                        onClick={(e) => {
                                                            e.stopPropagation();
                                                            toggleFav(p.id);
                                                        }}
                                                    >
                                                        <Heart size={12} fill={isFav ? 'currentColor' : 'none'} style={{ color: isFav ? 'var(--bad)' : undefined }} />
                                                    </button>
                                                </div>
                                                <span className="ord-prod-sku sn-mono">
                                                    {p.sku || `#${p.id}`}
                                                    {variants.length > 0 ? ` · ${fmtInt(variants.length)} ${t('variants')}` : ''}
                                                </span>
                                                <div className="ord-prod-foot">
                                                    <span className="ord-prod-price sn-num">{fmt(p.price)}</span>
                                                    <span className="ord-prod-stock sn-num">
                                                        {inCart
                                                            ? `${fmtInt(inCart.qty)} ${t('in order')}`
                                                            : `${t('Stock')}: ${fmtInt(p.stock ?? 0)}`}
                                                    </span>
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>
                            )}
                        </section>

                        {/* Notes, Tags & Attachment Card */}
                        {(isShown('delivery_note') || isShown('shipping_note') || isShown('tags') || isShown('attachment')) && (
                            <section className="ord-card">
                                <div className="ord-card-head">
                                    <h2 className="ord-card-title">{t('Notes & Tags')}</h2>
                                </div>
                                <div className="ord-form-grid">
                                    {isShown('delivery_note') && (
                                        <div className="ord-field">
                                            <label htmlFor="ord-note">{t('Internal Order Note')}</label>
                                            <textarea
                                                id="ord-note"
                                                className="sn-input"
                                                rows={2}
                                                value={form.data.delivery_note}
                                                onChange={(e) => form.setData('delivery_note', e.target.value)}
                                                placeholder={t('Visible to your staff only...')}
                                            />
                                        </div>
                                    )}
                                    {isShown('shipping_note') && (
                                        <div className="ord-field">
                                            <label htmlFor="ord-ship-note">
                                                {t('Shipping / Courier Note')}{toggles?.mandatory_shipping_note ? ' *' : ''}
                                            </label>
                                            <textarea
                                                id="ord-ship-note"
                                                className="sn-input"
                                                rows={2}
                                                required={Boolean(toggles?.mandatory_shipping_note)}
                                                value={form.data.shipping_note}
                                                onChange={(e) => form.setData('shipping_note', e.target.value)}
                                                placeholder={t('Printed on packing slip for delivery rider...')}
                                            />
                                        </div>
                                    )}
                                    {isShown('tags') && (
                                        <div className="ord-field is-full">
                                            <label htmlFor="ord-tag-inp">{t('Order Tags')}</label>
                                            <div style={{ display: 'flex', flexWrap: 'wrap', gap: 6, marginBottom: 8 }}>
                                                {Array.from(new Set([...normalizedTags, ...form.data.tags])).map((tg) => {
                                                    const on = form.data.tags.includes(tg);
                                                    return (
                                                        <button
                                                            key={tg}
                                                            type="button"
                                                            className={`ord-pbx-chip ${on ? 'is-on' : ''}`}
                                                            onClick={() => toggleTag(tg)}
                                                        >
                                                            <Tag size={11} aria-hidden="true" />
                                                            <span>{tg}</span>
                                                        </button>
                                                    );
                                                })}
                                            </div>
                                            <input
                                                id="ord-tag-inp"
                                                className="sn-input"
                                                value={tagInput}
                                                onChange={(e) => setTagInput(e.target.value)}
                                                onKeyDown={addCustomTag}
                                                placeholder={t('Type a custom tag and press Enter...')}
                                            />
                                        </div>
                                    )}
                                    {isShown('attachment') && (
                                        <div className="ord-field is-full">
                                            <label htmlFor="ord-attach">{t('Attachment (screenshot / receipt)')}</label>
                                            <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                                                <Paperclip size={14} style={{ color: 'var(--mut)' }} aria-hidden="true" />
                                                <input
                                                    id="ord-attach"
                                                    type="file"
                                                    className="sn-input"
                                                    onChange={(e) => form.setData('attachment', e.target.files?.[0] || null)}
                                                />
                                            </div>
                                        </div>
                                    )}
                                </div>
                            </section>
                        )}
                    </div>

                    {/* Right Sticky Order Summary & Line Items */}
                    <aside className="ord-summary-sticky">
                        <div className="ord-card">
                            <div className="ord-card-head">
                                <div>
                                    <h2 className="ord-card-title">{t('Order Summary')}</h2>
                                    <p className="ord-card-sub sn-num">
                                        {fmtInt(form.data.items.reduce((s, i) => s + (Number(i.qty) || 0), 0))} {t('units')}
                                    </p>
                                </div>
                                <ShoppingBag size={17} style={{ color: 'var(--acc)' }} aria-hidden="true" />
                            </div>

                            {form.data.items.length === 0 ? (
                                <div className="ord-empty-inline" style={{ marginBottom: 14 }}>
                                    <p>{t('No products added yet. Pick items from the catalog on the left.')}</p>
                                </div>
                            ) : (
                                <div className="ord-cart-list">
                                    {form.data.items.map((it, idx) => (
                                        <div key={`${it.product_id || it.name}-${idx}`} className="ord-cart-row">
                                            <div>
                                                <div className="ord-cart-name">{it.name}</div>
                                                {it.sku && <span className="ord-sub sn-mono">{it.sku}</span>}
                                            </div>
                                            <input
                                                type="number"
                                                min={1}
                                                className="sn-input sn-num"
                                                style={{ padding: '4px 6px', fontSize: 12.5, textAlign: 'center' }}
                                                aria-label={`${t('Quantity')} ${it.name}`}
                                                value={it.qty}
                                                onChange={(e) => updateItem(idx, { qty: Math.max(1, Number(e.target.value) || 1) })}
                                            />
                                            <input
                                                type="number"
                                                min={0}
                                                className="sn-input sn-num"
                                                style={{ padding: '4px 6px', fontSize: 12.5, textAlign: 'right' }}
                                                aria-label={`${t('Price')} ${it.name}`}
                                                value={it.price}
                                                onChange={(e) => updateItem(idx, { price: Math.max(0, Number(e.target.value) || 0) })}
                                            />
                                            <button
                                                type="button"
                                                className="ord-act-btn is-del"
                                                aria-label={`${t('Remove')} ${it.name}`}
                                                onClick={() => removeItem(idx)}
                                            >
                                                <Trash2 size={13} aria-hidden="true" />
                                            </button>
                                        </div>
                                    ))}
                                </div>
                            )}

                            {/* Payment & Charges — cleanly grouped inside Order Summary (Note 22) */}
                            <div
                                style={{
                                    border: '1px solid var(--line)',
                                    borderRadius: 10,
                                    padding: 12,
                                    marginBottom: 14,
                                    background: 'var(--track-bg)',
                                }}
                            >
                                <div style={{ fontSize: 11.5, fontWeight: 700, textTransform: 'uppercase', letterSpacing: '0.04em', color: 'var(--mut)', marginBottom: 10 }}>
                                    {t('Payment & Charges')}
                                </div>
                                {isShown('payment_method') && (
                                    <div className="ord-field" style={{ marginBottom: 10 }}>
                                        <label htmlFor="ord-pay">{t('Payment Method')}</label>
                                        <select
                                            id="ord-pay"
                                            className="sn-select"
                                            style={{ background: 'var(--card)' }}
                                            value={form.data.payment_method}
                                            onChange={(e) => form.setData('payment_method', e.target.value)}
                                        >
                                            {safePaymentMethods.map((pm) => (
                                                <option key={pm} value={pm}>
                                                    {pm}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                )}
                                <div className="ord-form-grid">
                                    <div className="ord-field">
                                        <label htmlFor="ord-ship">{t('Delivery Charge')}</label>
                                        <input
                                            id="ord-ship"
                                            type="text"
                                            inputMode="decimal"
                                            placeholder="0"
                                            className="sn-input sn-num"
                                            style={{ background: 'var(--card)' }}
                                            value={form.data.delivery_charge}
                                            onChange={(e) => form.setData('delivery_charge', sanitizeNumericDraft(e.target.value))}
                                        />
                                    </div>
                                    <div className="ord-field">
                                        <label htmlFor="ord-disc">{t('Discount')}</label>
                                        <input
                                            id="ord-disc"
                                            type="text"
                                            inputMode="decimal"
                                            placeholder="0"
                                            className="sn-input sn-num"
                                            style={{ background: 'var(--card)', ...(discountTooHigh ? { borderColor: '#dc2626' } : {}) }}
                                            value={form.data.discount}
                                            onChange={(e) => form.setData('discount', sanitizeNumericDraft(e.target.value))}
                                        />
                                        {discountTooHigh && (
                                            <span className="ord-sub" role="alert" style={{ color: '#dc2626', fontWeight: 600 }}>
                                                {t('Discount cannot exceed subtotal.')}
                                            </span>
                                        )}
                                    </div>
                                    <div className="ord-field" style={!showTxnIdField ? { gridColumn: '1 / -1' } : undefined}>
                                        <label htmlFor="ord-adv">{t('Advance Paid')}</label>
                                        <input
                                            id="ord-adv"
                                            type="text"
                                            inputMode="decimal"
                                            placeholder="0"
                                            className="sn-input sn-num"
                                            style={{ background: 'var(--card)', ...(advanceTooHigh ? { borderColor: '#dc2626' } : {}) }}
                                            value={form.data.advance}
                                            onChange={(e) => form.setData('advance', sanitizeNumericDraft(e.target.value))}
                                        />
                                        {advanceTooHigh && (
                                            <span className="ord-sub" role="alert" style={{ color: '#dc2626', fontWeight: 600 }}>
                                                {t('Advance cannot exceed grand total.')}
                                            </span>
                                        )}
                                    </div>
                                    {showTxnIdField && (
                                        <div className="ord-field">
                                            <label htmlFor="ord-txn">
                                                {t('Transaction ID')}{requiresTxnId ? ' *' : ` (${t('Optional')})`}
                                            </label>
                                            <input
                                                id="ord-txn"
                                                className="sn-input sn-mono"
                                                style={{ background: 'var(--card)', ...(missingTxnId ? { borderColor: '#dc2626' } : {}) }}
                                                required={requiresTxnId}
                                                value={form.data.txn_id}
                                                onChange={(e) => form.setData('txn_id', e.target.value)}
                                                placeholder="TXN8A29..."
                                            />
                                            {missingTxnId && (
                                                <span className="ord-sub" role="alert" style={{ color: '#dc2626', fontWeight: 600 }}>
                                                    {t('Transaction ID is required for digital advance payment.')}
                                                </span>
                                            )}
                                        </div>
                                    )}
                                </div>
                            </div>

                            {/* Live Breakdown */}
                            <div className="ord-totals-box">
                                <div className="ord-tot-line">
                                    <span>{t('Subtotal')}</span>
                                    <strong className="sn-num">{fmt(totals.sub)}</strong>
                                </div>
                                <div className="ord-tot-line">
                                    <span>{t('Delivery Charge')}</span>
                                    <span className="sn-num">+{fmt(totals.shipping)}</span>
                                </div>
                                {totals.discount > 0 && (
                                    <div className="ord-tot-line">
                                        <span>{t('Discount')}</span>
                                        <span className="sn-num" style={{ color: 'var(--ok)' }}>-{fmt(totals.discount)}</span>
                                    </div>
                                )}
                                <div className="ord-tot-line is-grand">
                                    <span>{t('Grand Total')}</span>
                                    <span className="sn-num">{fmt(totals.grand)}</span>
                                </div>
                                {totals.advance > 0 && (
                                    <div className="ord-tot-line">
                                        <span>{t('Advance')}</span>
                                        <span className="sn-num" style={{ color: 'var(--ok)' }}>-{fmt(totals.advance)}</span>
                                    </div>
                                )}
                                <div className="ord-tot-line is-due">
                                    <span>{t('COD Due')}</span>
                                    <span className="sn-num">{fmt(totals.due)}</span>
                                </div>
                            </div>

                            {totals.overpaid > 0 && (
                                <div className="ord-err-box" style={{ marginTop: 10 }}>
                                    <span>
                                        {t('Advance exceeds grand total by')} {fmt(totals.overpaid)}.
                                    </span>
                                </div>
                            )}

                            <button
                                type="submit"
                                className="sn-btn sn-btn-pri"
                                style={{ width: '100%', justifyContent: 'center', marginTop: 14, padding: '10px 14px' }}
                                disabled={form.processing || form.data.items.length === 0 || hasInlineErrors}
                            >
                                <CheckCircle2 size={16} strokeWidth={2} aria-hidden="true" />
                                <span>
                                    {form.processing
                                        ? t('Saving Order...')
                                        : mode === 'approved'
                                          ? t('Create Approved Order')
                                          : mode === 'preorder'
                                            ? t('Save Pre-Order')
                                            : t('Create Order')}
                                </span>
                            </button>
                        </div>
                    </aside>
                </form>
            </div>

            {/* Variant Picker Modal */}
            {variantProduct && (
                <div className="overlay" onClick={() => setVariantProduct(null)} role="presentation">
                    <div className="modal" style={{ maxWidth: 420, width: '100%' }} role="dialog" aria-modal="true" onClick={(e) => e.stopPropagation()}>
                        <div className="ord-modal-head">
                            <div>
                                <h3 className="ord-modal-title">{t('Choose Variant')}</h3>
                                <p className="ord-modal-sub">{variantProduct.name}</p>
                            </div>
                            <button type="button" className="ord-icon-x" onClick={() => setVariantProduct(null)} aria-label={t('Close')}>
                                <X size={16} />
                            </button>
                        </div>
                        <div style={{ display: 'flex', flexDirection: 'column', gap: 8 }}>
                            {(variantProduct.variants || []).map((v, i) => (
                                <button
                                    key={v.id || i}
                                    type="button"
                                    className="ord-courier-opt"
                                    onClick={() => pickVariant(variantProduct, v)}
                                >
                                    <span className="ord-courier-body">
                                        <span className="ord-courier-name">{v.name || v.label}</span>
                                        <span className="ord-courier-meta sn-num">
                                            {t('Stock')}: {fmtInt(v.stock ?? variantProduct.stock ?? 0)}
                                        </span>
                                    </span>
                                    <strong className="sn-num" style={{ color: 'var(--acc-ink)' }}>
                                        {fmt(v.price ?? variantProduct.price)}
                                    </strong>
                                </button>
                            ))}
                        </div>
                    </div>
                </div>
            )}

            {/* Custom Product Modal */}
            {customOpen && (
                <div className="overlay" onClick={() => setCustomOpen(false)} role="presentation">
                    <div className="modal" style={{ maxWidth: 420, width: '100%' }} role="dialog" aria-modal="true" onClick={(e) => e.stopPropagation()}>
                        <div className="ord-modal-head">
                            <div>
                                <h3 className="ord-modal-title">{t('Add Custom Item')}</h3>
                                <p className="ord-modal-sub">{t('Add an off-catalog product directly to this order')}</p>
                            </div>
                            <button type="button" className="ord-icon-x" onClick={() => setCustomOpen(false)} aria-label={t('Close')}>
                                <X size={16} />
                            </button>
                        </div>
                        <form onSubmit={addCustomProduct}>
                            <div className="ord-form-grid">
                                <div className="ord-field is-full">
                                    <label htmlFor="cust-p-name">{t('Item Name')} *</label>
                                    <input
                                        id="cust-p-name"
                                        className="sn-input"
                                        required
                                        value={customName}
                                        onChange={(e) => setCustomName(e.target.value)}
                                        placeholder={t('e.g. Gift Wrapping / Custom Embroidery')}
                                    />
                                </div>
                                <div className="ord-field">
                                    <label htmlFor="cust-p-price">{t('Unit Price')} *</label>
                                    <input
                                        id="cust-p-price"
                                        type="number"
                                        min={0}
                                        required
                                        className="sn-input sn-num"
                                        value={customPrice}
                                        onChange={(e) => setCustomPrice(e.target.value)}
                                    />
                                </div>
                                <div className="ord-field">
                                    <label htmlFor="cust-p-qty">{t('Quantity')}</label>
                                    <input
                                        id="cust-p-qty"
                                        type="number"
                                        min={1}
                                        className="sn-input sn-num"
                                        value={customQty}
                                        onChange={(e) => setCustomQty(e.target.value)}
                                    />
                                </div>
                            </div>
                            <div className="ord-modal-foot">
                                <button type="button" className="sn-btn" onClick={() => setCustomOpen(false)}>
                                    {t('Cancel')}
                                </button>
                                <button type="submit" className="sn-btn sn-btn-pri">
                                    <FilePlus2 size={14} aria-hidden="true" />
                                    <span>{t('Add Item')}</span>
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}

            {/* Layouts & Fields Preferences Modal */}
            {prefsOpen && (
                <div className="overlay" onClick={() => setPrefsOpen(false)} role="presentation">
                    <div className="modal" style={{ maxWidth: 480, width: '100%' }} role="dialog" aria-modal="true" onClick={(e) => e.stopPropagation()}>
                        <div className="ord-modal-head">
                            <div>
                                <h3 className="ord-modal-title">{t('Layouts & Fields')}</h3>
                                <p className="ord-modal-sub">{t('Choose how New Order is arranged and hide optional fields you rarely use')}</p>
                            </div>
                            <button type="button" className="ord-icon-x" onClick={() => setPrefsOpen(false)} aria-label={t('Close')}>
                                <X size={16} />
                            </button>
                        </div>

                        <div className="ord-field" style={{ marginBottom: 14 }}>
                            <label>{t('Form Layout')}</label>
                            <div className="ord-mode-seg">
                                <button type="button" className={`ord-mode-btn ${layout === 'v2' ? 'is-on' : ''}`} onClick={() => setLayout('v2')}>
                                    {t('Two-Column Fast (v2)')}
                                </button>
                                <button type="button" className={`ord-mode-btn ${layout === 'v1' ? 'is-on' : ''}`} onClick={() => setLayout('v1')}>
                                    {t('Single-Column (v1)')}
                                </button>
                            </div>
                        </div>

                        <div className="ord-field">
                            <label>{t('Visible Optional Fields')}</label>
                            <div style={{ display: 'grid', gridTemplateColumns: 'repeat(2, minmax(0, 1fr))', gap: 8, marginTop: 4 }}>
                                {OPTIONAL_FIELDS.map((f) => (
                                    <label
                                        key={f.key}
                                        style={{
                                            display: 'flex',
                                            alignItems: 'center',
                                            gap: 7,
                                            fontSize: 12.5,
                                            fontWeight: 500,
                                            color: 'var(--ink)',
                                            cursor: 'pointer',
                                        }}
                                    >
                                        <input
                                            type="checkbox"
                                            checked={isShown(f.key)}
                                            onChange={() => toggleField(f.key)}
                                        />
                                        <span>{t(f.label)}</span>
                                    </label>
                                ))}
                            </div>
                        </div>

                        <div className="ord-modal-foot">
                            <button type="button" className="sn-btn sn-btn-pri" onClick={() => setPrefsOpen(false)}>
                                {t('Done')}
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </AppLayout>
    );
}
