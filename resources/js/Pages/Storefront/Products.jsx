import { Head, Link, router } from '@inertiajs/react';
import {
    Check,
    CheckCircle2,
    ExternalLink,
    FolderOpen,
    Layers,
    Package,
    Plus,
    Search,
    Sparkles,
    Star,
    Tag,
} from 'lucide-react';
import { useMemo, useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';

export default function StorefrontProducts({
    sf = {},
    catalogMode = 'all',
    products = [],
    categories = [],
    stats = {},
}) {
    const list = Array.isArray(products) ? products : [];
    const catList = Array.isArray(categories) ? categories : [];

    const [activeCat, setActiveCat] = useState('all');
    const [search, setSearch] = useState('');
    const [stockFilter, setStockFilter] = useState('all');
    const [selectedIds, setSelectedIds] = useState([]);
    const [editingCatId, setEditingCatId] = useState(null);
    const [catDraft, setCatDraft] = useState('');
    const [busyId, setBusyId] = useState(null);

    const groupedCounts = useMemo(() => {
        const map = { all: list.length };
        list.forEach((p) => {
            const c = p.category || 'Uncategorized';
            map[c] = (map[c] || 0) + 1;
        });
        return map;
    }, [list]);

    const allCategoryTabs = useMemo(() => {
        const set = new Set(catList);
        if (list.some((p) => !p.category || p.category === 'Uncategorized')) {
            set.add('Uncategorized');
        }
        return ['all', ...Array.from(set)];
    }, [catList, list]);

    const filtered = useMemo(() => {
        const q = search.trim().toLowerCase();
        return list.filter((p) => {
            if (activeCat !== 'all' && (p.category || 'Uncategorized') !== activeCat) return false;
            if (stockFilter === 'in' && p.stock <= 0) return false;
            if (stockFilter === 'out' && p.stock > 0) return false;
            if (q) {
                const hay = `${p.name} ${p.sku} ${p.category}`.toLowerCase();
                if (!hay.includes(q)) return false;
            }
            return true;
        });
    }, [list, activeCat, search, stockFilter]);

    const setMode = (mode) => {
        if (mode === catalogMode) return;
        router.post('/storefront/products/mode', { mode }, { preserveScroll: true });
    };

    const toggleVisibility = (p) => {
        setBusyId(p.id);
        router.post('/storefront/products/toggle', { product_id: p.id, show: !p.show_on_storefront }, {
            preserveScroll: true,
            onFinish: () => setBusyId(null),
        });
    };

    const toggleFeatured = (p) => {
        setBusyId(p.id);
        router.post('/storefront/products/featured', { product_id: p.id, featured: !p.featured }, {
            preserveScroll: true,
            onFinish: () => setBusyId(null),
        });
    };

    const runBulk = (show) => {
        if (selectedIds.length === 0) return;
        router.post('/storefront/products/bulk', { product_ids: selectedIds, show }, {
            preserveScroll: true,
            onSuccess: () => setSelectedIds([]),
        });
    };

    const saveCategory = (p) => {
        router.post('/storefront/products/category', { product_id: p.id, category: catDraft.trim() }, {
            preserveScroll: true,
            onSuccess: () => {
                setEditingCatId(null);
                setCatDraft('');
            },
        });
    };

    const toggleSelect = (id) => {
        setSelectedIds((cur) => (cur.includes(id) ? cur.filter((x) => x !== id) : [...cur, id]));
    };

    const allFilteredSelected = filtered.length > 0 && filtered.every((p) => selectedIds.includes(p.id));
    const toggleSelectAll = () => {
        if (allFilteredSelected) {
            setSelectedIds([]);
        } else {
            setSelectedIds(filtered.map((p) => p.id));
        }
    };

    return (
        <AppLayout>
            <Head title={t('Storefront Products')} />

            <div className="sf-page">
                {/* Header */}
                <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                    <div className="min-w-0 flex-1 max-w-2xl">
                        <h1 className="sf-title">{t('Storefront Products')}</h1>
                        <p className="sf-sub !mt-1">
                            {t('Products from your Inventory sync automatically. Organize categories, feature bestsellers, and control storefront visibility.')}
                        </p>
                    </div>
                    <div className="flex items-center gap-2 shrink-0 flex-wrap">
                        <Link href="/inventory/products" className="sn-btn sn-btn-primary">
                            <Plus size={15} strokeWidth={2} aria-hidden="true" />
                            <span>{t('Add Product in Inventory')}</span>
                        </Link>
                        {sf?.subdomainUrl && (
                            <a href={sf.subdomainUrl} target="_blank" rel="noreferrer" className="sn-btn sn-btn-secondary">
                                <ExternalLink size={14} strokeWidth={1.9} aria-hidden="true" />
                                <span>{t('View Live Shop')}</span>
                            </a>
                        )}
                    </div>
                </div>

                {/* KPI Summary Row */}
                <div className="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-4">
                    <div className="sn-card !p-4 flex items-center gap-3">
                        <div className="w-9 h-9 rounded-lg flex items-center justify-center bg-[#f4eef8] text-[#411550]">
                            <Package size={18} aria-hidden="true" />
                        </div>
                        <div>
                            <div className="text-[12px] text-[var(--mut)] font-medium">{t('Inventory Products')}</div>
                            <div className="text-[20px] font-bold sn-num">{toLocaleDigits(stats.total ?? list.length)}</div>
                        </div>
                    </div>
                    <div className="sn-card !p-4 flex items-center gap-3">
                        <div className="w-9 h-9 rounded-lg flex items-center justify-center bg-emerald-50 text-emerald-700">
                            <CheckCircle2 size={18} aria-hidden="true" />
                        </div>
                        <div>
                            <div className="text-[12px] text-[var(--mut)] font-medium">{t('Live on Storefront')}</div>
                            <div className="text-[20px] font-bold sn-num">{toLocaleDigits(stats.visible ?? 0)}</div>
                        </div>
                    </div>
                    <div className="sn-card !p-4 flex items-center gap-3">
                        <div className="w-9 h-9 rounded-lg flex items-center justify-center bg-amber-50 text-amber-600">
                            <Star size={18} aria-hidden="true" />
                        </div>
                        <div>
                            <div className="text-[12px] text-[var(--mut)] font-medium">{t('Featured')}</div>
                            <div className="text-[20px] font-bold sn-num">{toLocaleDigits(stats.featured ?? 0)}</div>
                        </div>
                    </div>
                    <div className="sn-card !p-4 flex items-center gap-3">
                        <div className="w-9 h-9 rounded-lg flex items-center justify-center bg-zinc-100 text-zinc-700">
                            <Layers size={18} aria-hidden="true" />
                        </div>
                        <div>
                            <div className="text-[12px] text-[var(--mut)] font-medium">{t('Categories')}</div>
                            <div className="text-[20px] font-bold sn-num">{toLocaleDigits(catList.length)}</div>
                        </div>
                    </div>
                </div>

                {/* Empty Inventory State */}
                {list.length === 0 ? (
                    <section className="sn-card sf-empty-hero">
                        <div className="sf-empty-ic" aria-hidden="true">
                            <Package size={28} strokeWidth={1.8} />
                        </div>
                        <h2>{t('No products in Inventory yet')}</h2>
                        <p className="sf-muted" style={{ maxWidth: 480, margin: '6px auto 16px' }}>
                            {t('Add your products in Inventory first. Every active Inventory product automatically appears here and syncs live price and stock to your Storefront.')}
                        </p>
                        <div className="sf-btn-row" style={{ justifyContent: 'center' }}>
                            <Link href="/inventory/products" className="sn-btn sn-btn-primary">
                                <Plus size={15} strokeWidth={2} aria-hidden="true" />
                                <span>{t('Add Products in Inventory')}</span>
                            </Link>
                        </div>
                    </section>
                ) : (
                    <>
                        {/* Catalog Visibility Mode Selector (All vs Selected) */}
                        <section className="sn-card !p-4 mb-4">
                            <div className="flex flex-col md:flex-row md:items-center justify-between gap-3 mb-3">
                                <div>
                                    <h2 className="text-[14.5px] font-semibold m-0">{t('Storefront Product Display Mode')}</h2>
                                    <p className="text-[12.5px] text-[var(--mut)] m-0 mt-0.5">
                                        {t('Choose whether your storefront automatically displays every active Inventory product or only the ones you turn on below.')}
                                    </p>
                                </div>
                            </div>
                            <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                                <button
                                    type="button"
                                    onClick={() => setMode('all')}
                                    className={`text-left rounded-xl border p-3.5 transition-all cursor-pointer ${
                                        catalogMode === 'all'
                                            ? 'border-[#411550] bg-[#f4eef8]/60 ring-1 ring-[#411550]/20'
                                            : 'border-[var(--line)] bg-[var(--card)] hover:border-zinc-300'
                                    }`}
                                >
                                    <div className="flex items-center justify-between gap-2">
                                        <span className="font-semibold text-[13.5px] text-[var(--ink)]">
                                            {t('Auto-Sync All Inventory Products')}
                                        </span>
                                        {catalogMode === 'all' && (
                                            <span className="inline-flex items-center gap-1 rounded-full bg-[#411550] text-white px-2.5 py-0.5 text-[11px] font-semibold">
                                                <Check size={11} aria-hidden="true" /> {t('Active')}
                                            </span>
                                        )}
                                    </div>
                                    <p className="text-[12px] text-[var(--mut)] mt-1 mb-0">
                                        {t('Every active product you add in Inventory shows on your storefront automatically with live price & stock.')}
                                    </p>
                                </button>

                                <button
                                    type="button"
                                    onClick={() => setMode('selected')}
                                    className={`text-left rounded-xl border p-3.5 transition-all cursor-pointer ${
                                        catalogMode === 'selected'
                                            ? 'border-[#411550] bg-[#f4eef8]/60 ring-1 ring-[#411550]/20'
                                            : 'border-[var(--line)] bg-[var(--card)] hover:border-zinc-300'
                                    }`}
                                >
                                    <div className="flex items-center justify-between gap-2">
                                        <span className="font-semibold text-[13.5px] text-[var(--ink)]">
                                            {t('Show Only Selected Products')}
                                        </span>
                                        {catalogMode === 'selected' && (
                                            <span className="inline-flex items-center gap-1 rounded-full bg-[#411550] text-white px-2.5 py-0.5 text-[11px] font-semibold">
                                                <Check size={11} aria-hidden="true" /> {t('Active')}
                                            </span>
                                        )}
                                    </div>
                                    <p className="text-[12px] text-[var(--mut)] mt-1 mb-0">
                                        {t('Use the switches below to pick exactly which products appear online (hide wholesale or counter-only items).')}
                                    </p>
                                </button>
                            </div>
                        </section>

                        {/* Category Tabs + Search + Bulk Toolbar */}
                        <section className="sn-card !p-4">
                            {/* Category Filter Bar */}
                            <div className="flex items-center gap-1.5 overflow-x-auto pb-3 mb-3 border-b border-[var(--line)]" role="tablist" aria-label={t('Filter by category')}>
                                {allCategoryTabs.map((cat) => {
                                    const active = activeCat === cat;
                                    const label = cat === 'all' ? t('All Categories') : cat;
                                    return (
                                        <button
                                            key={cat}
                                            type="button"
                                            role="tab"
                                            aria-selected={active}
                                            onClick={() => setActiveCat(cat)}
                                            className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-[12.5px] font-medium whitespace-nowrap border transition-colors cursor-pointer ${
                                                active
                                                    ? 'bg-[#411550] text-white border-[#411550]'
                                                    : 'bg-[var(--track-bg)] text-[var(--ink)] border-[var(--line)] hover:border-zinc-400'
                                            }`}
                                        >
                                            <FolderOpen size={13} aria-hidden="true" />
                                            <span>{label}</span>
                                            <span className={`text-[11px] px-1.5 py-0.2 rounded-full ${active ? 'bg-white/20 text-white' : 'bg-[var(--card)] text-[var(--mut)]'}`}>
                                                {toLocaleDigits(groupedCounts[cat] || 0)}
                                            </span>
                                        </button>
                                    );
                                })}
                            </div>

                            {/* Search + Stock Filter + Bulk Buttons */}
                            <div className="flex flex-wrap items-center gap-2.5 mb-4">
                                <div className="relative flex-1 min-w-[220px]">
                                    <Search size={14} className="absolute left-3 top-1/2 -translate-y-1/2 text-[var(--mut)] pointer-events-none" aria-hidden="true" />
                                    <input
                                        type="search"
                                        className="sn-input !pl-9 w-full"
                                        placeholder={t('Search by product name, SKU, or category...')}
                                        value={search}
                                        onChange={(e) => setSearch(e.target.value)}
                                    />
                                </div>
                                <select
                                    className="sn-input !w-auto min-w-[140px]"
                                    value={stockFilter}
                                    onChange={(e) => setStockFilter(e.target.value)}
                                    aria-label={t('Stock filter')}
                                >
                                    <option value="all">{t('All stock')}</option>
                                    <option value="in">{t('In stock only')}</option>
                                    <option value="out">{t('Out of stock')}</option>
                                </select>
                                {selectedIds.length > 0 && (
                                    <div className="flex items-center gap-2">
                                        <span className="text-[12px] font-semibold text-[#411550]">
                                            {toLocaleDigits(selectedIds.length)} {t('selected')}
                                        </span>
                                        <button type="button" className="sn-btn sn-btn-primary sn-btn-sm" onClick={() => runBulk(true)}>
                                            {t('Show on Storefront')}
                                        </button>
                                        <button type="button" className="sn-btn sn-btn-secondary sn-btn-sm" onClick={() => runBulk(false)}>
                                            {t('Hide')}
                                        </button>
                                    </div>
                                )}
                            </div>

                            {/* Products Table */}
                            <div className="sf-table-wrap">
                                <table className="sf-table">
                                    <thead>
                                        <tr>
                                            <th style={{ width: 38 }}>
                                                <input
                                                    type="checkbox"
                                                    checked={allFilteredSelected}
                                                    onChange={toggleSelectAll}
                                                    aria-label={t('Select all')}
                                                />
                                            </th>
                                            <th>{t('Product')}</th>
                                            <th>{t('Category')}</th>
                                            <th className="num">{t('Price')}</th>
                                            <th className="num">{t('Stock')}</th>
                                            <th style={{ textAlign: 'center' }}>{t('Featured')}</th>
                                            <th style={{ textAlign: 'right' }}>{t('Storefront Visibility')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {filtered.length === 0 ? (
                                            <tr>
                                                <td colSpan={7} className="text-center py-8 text-[var(--mut)]">
                                                    {t('No products match your filter.')}
                                                </td>
                                            </tr>
                                        ) : filtered.map((p) => {
                                            const shownLive = p.is_active && (catalogMode === 'all' || p.show_on_storefront);
                                            return (
                                                <tr key={p.id}>
                                                    <td>
                                                        <input
                                                            type="checkbox"
                                                            checked={selectedIds.includes(p.id)}
                                                            onChange={() => toggleSelect(p.id)}
                                                            aria-label={p.name}
                                                        />
                                                    </td>
                                                    <td>
                                                        <div className="flex items-center gap-3">
                                                            {p.image ? (
                                                                <img
                                                                    src={p.image}
                                                                    alt=""
                                                                    className="w-10 h-10 rounded-lg object-cover border border-[var(--line)] flex-shrink-0"
                                                                />
                                                            ) : (
                                                                <div className="w-10 h-10 rounded-lg bg-[var(--track-bg)] border border-[var(--line)] flex items-center justify-center text-[var(--mut)] flex-shrink-0">
                                                                    <Package size={16} aria-hidden="true" />
                                                                </div>
                                                            )}
                                                            <div className="min-w-0">
                                                                <div className="font-semibold text-[13.5px] text-[var(--ink)] truncate">{p.name}</div>
                                                                <div className="text-[11.5px] text-[var(--mut)]">
                                                                    {p.sku || `#${p.id}`}
                                                                    {!p.is_active && (
                                                                        <span className="ml-2 text-amber-600 font-semibold">({t('Inactive in Inventory')})</span>
                                                                    )}
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </td>
                                                    <td>
                                                        {editingCatId === p.id ? (
                                                            <form
                                                                onSubmit={(e) => { e.preventDefault(); saveCategory(p); }}
                                                                className="flex items-center gap-1"
                                                            >
                                                                <input
                                                                    className="sn-input !min-h-[30px] !py-1 !text-[12px] !w-[130px]"
                                                                    value={catDraft}
                                                                    onChange={(e) => setCatDraft(e.target.value)}
                                                                    list="sf-cat-suggestions"
                                                                    placeholder={t('Category...')}
                                                                    autoFocus
                                                                />
                                                                <button type="submit" className="sn-btn sn-btn-primary sn-btn-xs">{t('Save')}</button>
                                                                <button type="button" className="sn-btn sn-btn-ghost sn-btn-xs" onClick={() => setEditingCatId(null)}>×</button>
                                                            </form>
                                                        ) : (
                                                            <button
                                                                type="button"
                                                                onClick={() => { setEditingCatId(p.id); setCatDraft(p.category === 'Uncategorized' ? '' : p.category); }}
                                                                className="inline-flex items-center gap-1 px-2.5 py-1 rounded-md text-[12px] bg-[var(--track-bg)] border border-[var(--line)] hover:border-[#411550] text-[var(--ink)] cursor-pointer"
                                                                title={t('Click to organize category')}
                                                            >
                                                                <Tag size={11} aria-hidden="true" />
                                                                <span>{p.category}</span>
                                                            </button>
                                                        )}
                                                    </td>
                                                    <td className="num font-semibold sn-num">৳{toLocaleDigits(Number(p.price).toLocaleString('en-IN'))}</td>
                                                    <td className="num sn-num">
                                                        <span className={`sf-badge ${p.stock > 5 ? 'sf-badge-ok' : p.stock > 0 ? 'sf-badge-warn' : 'sf-badge-neutral'}`}>
                                                            {p.stock > 0 ? `${toLocaleDigits(p.stock)} ${t('left')}` : t('Out of stock')}
                                                        </span>
                                                    </td>
                                                    <td style={{ textAlign: 'center' }}>
                                                        <button
                                                            type="button"
                                                            disabled={busyId === p.id}
                                                            onClick={() => toggleFeatured(p)}
                                                            className={`inline-flex items-center justify-center w-8 h-8 rounded-lg border transition-colors cursor-pointer ${
                                                                p.featured
                                                                    ? 'bg-amber-50 border-amber-300 text-amber-600'
                                                                    : 'bg-transparent border-[var(--line)] text-[var(--mut)] hover:text-amber-600'
                                                            }`}
                                                            title={p.featured ? t('Featured on top of storefront') : t('Pin as featured product')}
                                                            aria-label={t('Toggle featured')}
                                                        >
                                                            <Star size={14} fill={p.featured ? 'currentColor' : 'none'} aria-hidden="true" />
                                                        </button>
                                                    </td>
                                                    <td style={{ textAlign: 'right' }}>
                                                        <div className="inline-flex items-center gap-2.5 justify-end">
                                                            <span className={`sf-badge ${shownLive ? 'sf-badge-ok' : 'sf-badge-neutral'}`}>
                                                                {shownLive ? t('Visible') : t('Hidden')}
                                                            </span>
                                                            {catalogMode === 'selected' ? (
                                                                <button
                                                                    type="button"
                                                                    role="switch"
                                                                    aria-checked={p.show_on_storefront}
                                                                    disabled={busyId === p.id || !p.is_active}
                                                                    className={`switch ${p.show_on_storefront ? 'on' : ''}`}
                                                                    onClick={() => toggleVisibility(p)}
                                                                    aria-label={`${t('Show on Storefront')} ${p.name}`}
                                                                />
                                                            ) : (
                                                                <span className="text-[11px] text-[var(--mut)]">{t('Auto')}</span>
                                                            )}
                                                        </div>
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>
                            <datalist id="sf-cat-suggestions">
                                {catList.map((c) => <option key={c} value={c} />)}
                            </datalist>
                        </section>
                    </>
                )}
            </div>
        </AppLayout>
    );
}
