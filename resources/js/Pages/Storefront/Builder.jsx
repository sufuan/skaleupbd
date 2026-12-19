import { useRef, useState } from 'react';
import { Head, useForm } from '@inertiajs/react';
import {
    ArrowDown,
    ArrowUp,
    ExternalLink,
    Image as ImageIcon,
    Layers,
    Plus,
    Save,
    Trash2,
    Upload,
    X,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { EmptyState, PageHeader } from '@/Components/UI/DesignSystem';
import { t } from '@/lib/i18n';

const TYPES = [
    ['hero', 'Hero banner'],
    ['product_single', 'Single product'],
    ['product_grid', 'Product grid'],
    ['price_offer', 'Price / offer banner'],
    ['order_form', 'Order form'],
    ['testimonials', 'Testimonials'],
    ['faq', 'FAQ'],
    ['countdown', 'Countdown timer'],
    ['legal', 'Policy (Terms / Privacy / Return)'],
];
const typeLabel = (ty) => (TYPES.find(([k]) => k === ty) || [ty, ty])[1];
const rid = () => Math.random().toString(36).slice(2, 10);

const blankData = (ty) => ({
    hero: { title: '', subtitle: '', image: null, cta_text: 'Shop now', cta_product_id: null },
    product_single: { product_id: null },
    product_grid: { source: 'all', category_id: null, count: 8, title: 'Our products' },
    price_offer: { title: '', text: '', product_id: null },
    order_form: { product_id: null, title: 'Order now' },
    testimonials: { title: 'What customers say', items: [{ name: '', text: '' }] },
    faq: { title: 'Questions', items: [{ q: '', a: '' }] },
    countdown: { title: 'Offer ends in', ends_at: '' },
    legal: { kind: 'terms', title: 'Terms & Conditions', text: '' },
}[ty] || {});

function ProductSelect({ products = [], value, onChange, allowNone }) {
    return (
        <select
            className="sn-select"
            value={value ?? ''}
            onChange={(e) => onChange(e.target.value ? Number(e.target.value) : null)}
        >
            {allowNone && <option value="">{t('— None —')}</option>}
            {!allowNone && <option value="">{t('— Choose a product —')}</option>}
            {products.map((p) => (
                <option key={p.id} value={p.id}>
                    {p.name} (৳{Number(p.price).toLocaleString('en-IN')})
                </option>
            ))}
        </select>
    );
}

function HeroImage({ value, onChange }) {
    const ref = useRef(null);
    const [busy, setBusy] = useState(false);
    const upload = async (file) => {
        if (!file) return;
        setBusy(true);
        try {
            const fd = new FormData();
            fd.append('image', file);
            const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
            const res = await fetch('/storefront/images', {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': token, Accept: 'application/json' },
                body: fd,
                credentials: 'same-origin',
            });
            const json = await res.json();
            if (json.path) onChange(json.path);
        } finally {
            setBusy(false);
        }
    };
    return (
        <div className="flex flex-wrap items-center gap-3">
            {value ? (
                <img
                    src={`/storage/${value}`}
                    alt=""
                    className="h-14 w-20 rounded-lg border border-[var(--line)] object-cover"
                />
            ) : (
                <div className="flex h-14 w-20 items-center justify-center rounded-lg border border-dashed border-[var(--line)] bg-[var(--surf2)] text-[var(--mut)]">
                    <ImageIcon size={18} aria-hidden="true" />
                </div>
            )}
            <input
                ref={ref}
                type="file"
                accept="image/*"
                className="hidden"
                onChange={(e) => upload(e.target.files?.[0])}
            />
            <button type="button" className="sn-btn sn-btn-sm" disabled={busy} onClick={() => ref.current?.click()}>
                <Upload size={14} aria-hidden="true" />
                <span>{busy ? t('Uploading…') : t('Upload image')}</span>
            </button>
            {value && (
                <button type="button" className="sn-btn sn-btn-sm" onClick={() => onChange(null)}>
                    <X size={14} aria-hidden="true" />
                    <span>{t('Remove')}</span>
                </button>
            )}
        </div>
    );
}

function FieldRow({ label, children }) {
    return (
        <div className="grid gap-1.5">
            <label className="text-[13px] font-semibold text-[var(--ink)]">{t(label)}</label>
            {children}
        </div>
    );
}

function BlockEditor({ block, setData, products = [], categories = [] }) {
    const d = block.data || {};
    switch (block.type) {
        case 'hero':
            return (
                <div className="grid gap-3">
                    <FieldRow label="Title">
                        <input className="sn-input" value={d.title || ''} onChange={(e) => setData('title', e.target.value)} />
                    </FieldRow>
                    <FieldRow label="Subtitle">
                        <textarea className="sn-input min-h-[72px] py-2" rows={2} value={d.subtitle || ''} onChange={(e) => setData('subtitle', e.target.value)} />
                    </FieldRow>
                    <FieldRow label="Image">
                        <HeroImage value={d.image} onChange={(path) => setData('image', path)} />
                    </FieldRow>
                    <div className="grid gap-3 md:grid-cols-2">
                        <FieldRow label="Button text">
                            <input className="sn-input" value={d.cta_text || ''} onChange={(e) => setData('cta_text', e.target.value)} />
                        </FieldRow>
                        <FieldRow label="Button product (optional)">
                            <ProductSelect products={products} value={d.cta_product_id} onChange={(v) => setData('cta_product_id', v)} allowNone />
                        </FieldRow>
                    </div>
                </div>
            );
        case 'product_single':
            return (
                <FieldRow label="Product">
                    <ProductSelect products={products} value={d.product_id} onChange={(v) => setData('product_id', v)} />
                </FieldRow>
            );
        case 'product_grid':
            return (
                <div className="grid gap-3">
                    <FieldRow label="Section title">
                        <input className="sn-input" value={d.title || ''} onChange={(e) => setData('title', e.target.value)} />
                    </FieldRow>
                    <div className="grid gap-3 md:grid-cols-2">
                        <FieldRow label="Show">
                            <select className="sn-select" value={d.source || 'all'} onChange={(e) => setData('source', e.target.value)}>
                                <option value="all">{t('All products')}</option>
                                <option value="category">{t('One category')}</option>
                            </select>
                        </FieldRow>
                        <FieldRow label="How many products">
                            <input className="sn-input sn-num" type="number" min={1} max={24} value={d.count ?? 24} onChange={(e) => setData('count', Number(e.target.value))} />
                        </FieldRow>
                    </div>
                    {d.source === 'category' && (
                        <FieldRow label="Category">
                            <select className="sn-select" value={d.category_id ?? ''} onChange={(e) => setData('category_id', e.target.value ? Number(e.target.value) : null)}>
                                <option value="">{t('— Choose a category —')}</option>
                                {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                            </select>
                        </FieldRow>
                    )}
                </div>
            );
        case 'price_offer':
            return (
                <div className="grid gap-3">
                    <FieldRow label="Title">
                        <input className="sn-input" value={d.title || ''} onChange={(e) => setData('title', e.target.value)} />
                    </FieldRow>
                    <FieldRow label="Text">
                        <textarea className="sn-input min-h-[84px] py-2" rows={3} value={d.text || ''} onChange={(e) => setData('text', e.target.value)} placeholder={t('Simple HTML is allowed: <b>, <p>, <a href="https://…">')} />
                    </FieldRow>
                    <FieldRow label="Product (optional)">
                        <ProductSelect products={products} value={d.product_id} onChange={(v) => setData('product_id', v)} allowNone />
                    </FieldRow>
                </div>
            );
        case 'order_form':
            return (
                <div className="grid gap-3 md:grid-cols-2">
                    <FieldRow label="Title">
                        <input className="sn-input" value={d.title || ''} onChange={(e) => setData('title', e.target.value)} />
                    </FieldRow>
                    <FieldRow label="Product">
                        <ProductSelect products={products} value={d.product_id} onChange={(v) => setData('product_id', v)} />
                    </FieldRow>
                </div>
            );
        case 'testimonials':
            return (
                <div className="grid gap-3">
                    <FieldRow label="Section title">
                        <input className="sn-input" value={d.title || ''} onChange={(e) => setData('title', e.target.value)} />
                    </FieldRow>
                    <div className="grid gap-2">
                        {(d.items || []).map((it, i) => (
                            <div key={i} className="grid gap-2 md:grid-cols-[1fr_2fr_auto]">
                                <input className="sn-input" placeholder={t('Customer name')} value={it.name} onChange={(e) => { const items = [...d.items]; items[i] = { ...it, name: e.target.value }; setData('items', items); }} />
                                <input className="sn-input" placeholder={t('What they said')} value={it.text} onChange={(e) => { const items = [...d.items]; items[i] = { ...it, text: e.target.value }; setData('items', items); }} />
                                <button type="button" className="sn-btn sn-btn-sm" aria-label={t('Remove')} onClick={() => setData('items', d.items.filter((_, j) => j !== i))}>
                                    <X size={14} aria-hidden="true" />
                                </button>
                            </div>
                        ))}
                    </div>
                    <div>
                        <button type="button" className="sn-btn sn-btn-sm" onClick={() => setData('items', [...(d.items || []), { name: '', text: '' }])}>
                            <Plus size={14} aria-hidden="true" />
                            <span>{t('Add testimonial')}</span>
                        </button>
                    </div>
                </div>
            );
        case 'faq':
            return (
                <div className="grid gap-3">
                    <FieldRow label="Section title">
                        <input className="sn-input" value={d.title || ''} onChange={(e) => setData('title', e.target.value)} />
                    </FieldRow>
                    <div className="grid gap-2">
                        {(d.items || []).map((it, i) => (
                            <div key={i} className="grid gap-2 md:grid-cols-[1fr_2fr_auto]">
                                <input className="sn-input" placeholder={t('Question')} value={it.q} onChange={(e) => { const items = [...d.items]; items[i] = { ...it, q: e.target.value }; setData('items', items); }} />
                                <input className="sn-input" placeholder={t('Answer')} value={it.a} onChange={(e) => { const items = [...d.items]; items[i] = { ...it, a: e.target.value }; setData('items', items); }} />
                                <button type="button" className="sn-btn sn-btn-sm" aria-label={t('Remove')} onClick={() => setData('items', d.items.filter((_, j) => j !== i))}>
                                    <X size={14} aria-hidden="true" />
                                </button>
                            </div>
                        ))}
                    </div>
                    <div>
                        <button type="button" className="sn-btn sn-btn-sm" onClick={() => setData('items', [...(d.items || []), { q: '', a: '' }])}>
                            <Plus size={14} aria-hidden="true" />
                            <span>{t('Add question')}</span>
                        </button>
                    </div>
                </div>
            );
        case 'countdown':
            return (
                <div className="grid gap-3 md:grid-cols-2">
                    <FieldRow label="Title">
                        <input className="sn-input" value={d.title || ''} onChange={(e) => setData('title', e.target.value)} />
                    </FieldRow>
                    <FieldRow label="Ends at">
                        <input className="sn-input" type="datetime-local" value={(d.ends_at || '').slice(0, 16)} onChange={(e) => setData('ends_at', e.target.value)} />
                    </FieldRow>
                </div>
            );
        case 'legal':
            return (
                <div className="grid gap-3">
                    <div className="grid gap-3 md:grid-cols-2">
                        <FieldRow label="Policy">
                            <select className="sn-select" value={d.kind || 'terms'} onChange={(e) => setData('kind', e.target.value)}>
                                <option value="terms">{t('Terms & Conditions')}</option>
                                <option value="privacy">{t('Privacy Policy')}</option>
                                <option value="return">{t('Return Policy')}</option>
                            </select>
                        </FieldRow>
                        <FieldRow label="Title">
                            <input className="sn-input" value={d.title || ''} onChange={(e) => setData('title', e.target.value)} />
                        </FieldRow>
                    </div>
                    <FieldRow label="Text">
                        <textarea className="sn-input min-h-[120px] py-2" rows={5} value={d.text || ''} onChange={(e) => setData('text', e.target.value)} placeholder={t('Simple HTML is allowed: <b>, <p>, <a href="https://…">')} />
                    </FieldRow>
                </div>
            );
        default:
            return null;
    }
}

export default function Builder({ sf = {}, blocks: initial = [], products = [], categories = [] }) {
    const [blocks, setBlocks] = useState(initial || []);
    const [newType, setNewType] = useState('product_grid');
    const form = useForm({});

    const setBlockData = (idx, key, value) => {
        setBlocks((bs) => bs.map((b, i) => (i === idx ? { ...b, data: { ...b.data, [key]: value } } : b)));
    };
    const move = (idx, dir) => {
        setBlocks((bs) => {
            const next = [...bs];
            const j = idx + dir;
            if (j < 0 || j >= next.length) return bs;
            [next[idx], next[j]] = [next[j], next[idx]];
            return next;
        });
    };
    const remove = (idx) => setBlocks((bs) => bs.filter((_, i) => i !== idx));
    const add = () => setBlocks((bs) => [...bs, { id: rid(), type: newType, data: blankData(newType) }]);
    const save = () => {
        form.transform(() => ({ blocks }));
        form.post('/storefront/builder', { preserveScroll: true });
    };

    return (
        <AppLayout title={t('Page Builder')}>
            <Head title={t('Page Builder')} />
            <div className="sf-page max-w-4xl">
                <PageHeader
                    title={t('Page Builder')}
                    subtitle={t('Your page is a list of blocks. Prices and stock always come live from your products — they are never typed here.')}
                    action={(
                        <div className="flex flex-wrap items-center gap-2">
                            {sf.subdomainUrl && (
                                <a className="sn-btn" href={sf.subdomainUrl} target="_blank" rel="noreferrer">
                                    <ExternalLink size={15} aria-hidden="true" />
                                    <span>{t('Preview shop')}</span>
                                </a>
                            )}
                            <button type="button" className="sn-btn sn-btn-pri" onClick={save} disabled={form.processing}>
                                <Save size={15} aria-hidden="true" />
                                <span>{form.processing ? t('Saving…') : t('Save page')}</span>
                            </button>
                        </div>
                    )}
                />

                <div className="grid gap-3">
                    {blocks.map((b, i) => (
                        <section
                            key={b.id || i}
                            data-block-type={b.type}
                            className="rounded-xl border border-[var(--line)] bg-[var(--surf)] p-4 md:p-5"
                        >
                            <div className="mb-3 flex flex-wrap items-center gap-2 border-b border-[var(--line)] pb-3">
                                <span className="sf-badge sf-badge-pri sn-num">#{i + 1}</span>
                                <b className="flex-1 text-[15px] text-[var(--ink)]">{t(typeLabel(b.type))}</b>
                                <button
                                    type="button"
                                    className="sn-btn sn-btn-sm"
                                    onClick={() => move(i, -1)}
                                    disabled={i === 0}
                                    aria-label={t('Move up')}
                                >
                                    <ArrowUp size={14} aria-hidden="true" />
                                </button>
                                <button
                                    type="button"
                                    className="sn-btn sn-btn-sm"
                                    onClick={() => move(i, 1)}
                                    disabled={i === blocks.length - 1}
                                    aria-label={t('Move down')}
                                >
                                    <ArrowDown size={14} aria-hidden="true" />
                                </button>
                                <button type="button" className="sn-btn sn-btn-sm" onClick={() => remove(i)}>
                                    <Trash2 size={14} aria-hidden="true" />
                                    <span>{t('Delete')}</span>
                                </button>
                            </div>
                            <BlockEditor
                                block={b}
                                products={products}
                                categories={categories}
                                setData={(k, v) => setBlockData(i, k, v)}
                            />
                        </section>
                    ))}

                    {blocks.length === 0 && (
                        <div className="rounded-xl border border-[var(--line)] bg-[var(--surf)]">
                            <EmptyState
                                icon={Layers}
                                title={t('No blocks yet')}
                                description={t('Add your first block below to build your storefront page.')}
                            />
                        </div>
                    )}

                    <section className="flex flex-wrap items-center gap-2.5 rounded-xl border border-[var(--line)] bg-[var(--surf)] p-4">
                        <select
                            className="sn-select min-w-[200px] flex-1"
                            value={newType}
                            onChange={(e) => setNewType(e.target.value)}
                            aria-label={t('Block type')}
                        >
                            {TYPES.map(([k, label]) => (
                                <option key={k} value={k}>{t(label)}</option>
                            ))}
                        </select>
                        <button type="button" className="sn-btn" onClick={add}>
                            <Plus size={15} aria-hidden="true" />
                            <span>{t('Add block')}</span>
                        </button>
                        <button type="button" className="sn-btn sn-btn-pri" onClick={save} disabled={form.processing}>
                            <Save size={15} aria-hidden="true" />
                            <span>{form.processing ? t('Saving…') : t('Save page')}</span>
                        </button>
                    </section>
                </div>
            </div>
        </AppLayout>
    );
}
