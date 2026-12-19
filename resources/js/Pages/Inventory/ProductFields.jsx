import { useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { Plus, QrCode, Sparkles, Trash2 } from 'lucide-react';
import { Card } from '@/Components/UI/DesignSystem';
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

function Field({ label, hint = '', children }) {
    return (
        <div className="inv-field">
            <label className="inv-label">{label}</label>
            {children}
            {hint && <p style={{ margin: '2px 0 0', fontSize: 11.5, color: 'var(--mut)', lineHeight: 1.4 }}>{hint}</p>}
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
}) {
    const [newCategory, setNewCategory] = useState('');
    const catInputRef = useRef(null);

    const addCategory = () => {
        const name = newCategory.trim();
        if (!name) {
            catInputRef.current?.focus();
            return;
        }
        router.post('/inventory/categories', { name }, {
            preserveScroll: true,
            onSuccess: (page) => {
                const created = (page.props.categories || []).find((c) => c.name === name);
                if (created) setData('category_id', created.id);
                setNewCategory('');
            },
        });
    };

    const marginInfo = calcMarginSummary(data.price, data.cost);
    const scannableCode = normalizeBarcodeValue(data.barcode, data.sku);

    const genSku = () => setData('sku', 'SN-' + Math.floor(1000 + Math.random() * 9000));
    const genBarcode = () => setData('barcode', generateEan13Candidate(selfId || Math.floor(1000 + Math.random() * 8999)));

    return (
        <div className="grid grid-cols-1 lg:grid-cols-3 gap-4 lg:gap-5 items-start">
            <div className="lg:col-span-2 space-y-4 lg:space-y-5">
                <Section title={t('Product Basics')} desc={t('Provide essential details for this item.')}>
                    <Field label={t('Product Name')}>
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

                    <p style={{ margin: 0, fontSize: 11.5, color: 'var(--mut)', lineHeight: 1.4 }}>
                        {t('The barcode printed on the product packet. At the POS counter, scanning it adds the product to the bill. Leave blank if there is none - the Product Code above can also be scanned.')}
                    </p>
                </Section>

                {setMode && (
                    <Section title={t('Product Mode')} desc={t('Choose listing model')}>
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
                            {(components || []).some((c) => {
                                const p = allProducts.find((x) => String(x.id) === String(c.product_id));
                                return p && p.has_variants;
                            }) && (
                                <div className="dlv-alert is-warn">
                                    {t('This combo includes a product with variants, so it cannot be sold as a combo. Replace that component with a plain product.')}
                                </div>
                            )}
                            {(components || []).length === 0 && (
                                <div style={{ fontSize: 12, color: 'var(--mut)' }}>
                                    {t('No components yet - a combo needs at least one component before it can be saved.')}
                                </div>
                            )}
                        </div>
                    </Section>
                )}

                <Section title={t('Pricing')} desc={t('Manage catalog rates and real inventory cost margins.')}>
                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <Field label={t('Weighted Avg Cost')}>
                            <input
                                className="sn-input sn-num"
                                type="number"
                                step="0.01"
                                name="costPrice"
                                placeholder="0.00"
                                value={data.cost}
                                onChange={(e) => setData('cost', e.target.value)}
                            />
                        </Field>
                        <Field label={t('Sell Price')}>
                            <input
                                className="sn-input sn-num"
                                type="number"
                                step="0.01"
                                name="price"
                                placeholder="0.00"
                                value={data.price}
                                onChange={(e) => setData('price', e.target.value)}
                                required
                            />
                        </Field>
                        <Field label={t('Website Regular Price')}>
                            <input
                                className="sn-input sn-num"
                                type="number"
                                step="0.01"
                                name="originalPrice"
                                placeholder="0.00"
                                value={data.original_price}
                                onChange={(e) => setData('original_price', e.target.value)}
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
                                {t('Enter both Cost Price and Sell Price to calculate true margin (cost is never guessed).')}
                            </span>
                        )}
                    </div>
                </Section>

                <Section title={t('Offer & Catalog Aliases')} desc={t('Campaign pricing window, alternate search names, and product discount ceiling.')}>
                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <Field label={t('Offer Price')}>
                            <input className="sn-input sn-num" type="number" step="0.01" placeholder="0.00" value={data.offer_price} onChange={(e) => setData('offer_price', e.target.value)} />
                        </Field>
                        <Field label={t('Offer Starts')}>
                            <input className="sn-input" type="date" value={data.offer_starts_at} onChange={(e) => setData('offer_starts_at', e.target.value)} />
                        </Field>
                        <Field label={t('Offer Ends')}>
                            <input className="sn-input" type="date" value={data.offer_ends_at} onChange={(e) => setData('offer_ends_at', e.target.value)} />
                        </Field>
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <Field label={t('Other Names (comma separated)')}>
                            <input className="sn-input" type="text" placeholder={t('e.g. sada panjabi, eid panjabi')} value={data.aliases} onChange={(e) => setData('aliases', e.target.value)} />
                        </Field>
                        <Field label={t('Max Discount % for this product')}>
                            <input className="sn-input sn-num" type="number" min="0" max="90" placeholder={t('Shop default')} value={data.max_discount_pct} onChange={(e) => setData('max_discount_pct', e.target.value)} />
                        </Field>
                    </div>
                    {readiness?.missing?.length > 0 && (
                        <div className="text-xs" style={{ color: 'var(--mut)' }}>
                            {t('Catalog completeness missing')}: {readiness.missing.map((x) => t(x)).join(', ')}
                        </div>
                    )}
                </Section>

                <Section title={t('Inventory')} desc={t('Configure stock counts, low-stock threshold alerts, and tracking switches.')}>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <Field label={t('Stock Qty')} hint={forEdit ? t('Edit stock via quick stepper or Stock Ledger adjustment.') : ''}>
                            <input
                                className="sn-input sn-num"
                                type="number"
                                name="stockQty"
                                placeholder="0"
                                value={data.stock_qty}
                                onChange={(e) => setData('stock_qty', e.target.value)}
                                disabled={forEdit}
                            />
                        </Field>
                        <Field label={t('Alert Quantity')} hint={t('Stock badge turns Amber when available drops to or below this count.')}>
                            <input
                                className="sn-input sn-num"
                                type="number"
                                name="stockOutAlertQty"
                                placeholder="5"
                                value={data.alert_qty}
                                onChange={(e) => setData('alert_qty', e.target.value)}
                            />
                        </Field>
                    </div>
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

                <Section title={t('Media & Images')} desc={t('Drag and drop product photo with instant preview or add extra gallery links.')}>
                    <PhotoUploadField
                        imageFile={data.image}
                        onImageChange={(file) => setData('image', file)}
                        currentImage={currentImage}
                        removeImage={!!data.remove_image}
                        onToggleRemove={(val) => setData('remove_image', val)}
                        gallery={data.gallery || []}
                        onGalleryChange={(next) => setData('gallery', next)}
                        forEdit={forEdit}
                    />
                </Section>

                <Section title={t('Catalog Info')} desc={t('Manage product descriptions for order staff and storefront.')}>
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
                </Section>
            </div>

            <div className="space-y-4 lg:space-y-5">
                <Section title={t('Organization')} desc="">
                    <Field label={t('Primary Category')}>
                        <select className="sn-select" value={data.category_id || ''} onChange={(e) => setData('category_id', e.target.value)}>
                            <option value="">{t('Select')}</option>
                            {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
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
                        <button type="button" className="sn-btn" onClick={addCategory} aria-label={t('Add category')}>
                            <Plus size={14} aria-hidden="true" />
                        </button>
                    </div>
                    <Field label={t('Product Brand')}>
                        <select className="sn-select" value={data.brand_id || ''} onChange={(e) => setData('brand_id', e.target.value)}>
                            <option value="">{t('Select')}</option>
                            {brands.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
                        </select>
                    </Field>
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
        </div>
    );
}
