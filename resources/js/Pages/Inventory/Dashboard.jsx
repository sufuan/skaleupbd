import { useMemo, useRef, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowRight,
    CheckCircle2,
    Download,
    Package,
    QrCode,
    RefreshCw,
    Search,
    SlidersHorizontal,
    Upload,
    Warehouse,
    X,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { EmptyState, PageHeader, StatCard, Tabs } from '@/Components/UI/DesignSystem';
import ProductThumb from '@/Components/Inventory/ProductThumb';
import StockBadge from '@/Components/Inventory/StockBadge';
import BarcodeModal from '@/Components/Inventory/BarcodeModal';
import { CopyButton, fmt, fmtInt } from '@/Pages/Orders/ui';
import { getStockHealth, normalizeBarcodeValue } from './inventoryHelpers';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';

const TABS = ['Overview', 'Warehouse Lookup', 'Smart Restock', 'Low Stock'];

export default function Dashboard({
    health = {},
    movement = {},
    attention = [],
    lowStock = [],
    outStock = [],
    allProducts = [],
    restock = [],
    branches = [],
    branchStock = {},
    categories = [],
}) {
    const [tab, setTab] = useState('Overview');
    const [lookup, setLookup] = useState('');
    const [lookupResult, setLookupResult] = useState(null);
    const [lowFilter, setLowFilter] = useState('all');
    const [lowSearch, setLowSearch] = useState('');
    const [lowCat, setLowCat] = useState('');
    const [editFor, setEditFor] = useState(null);
    const [barcodeFor, setBarcodeFor] = useState(null);
    const fileRef = useRef(null);

    const reorder = restock.filter((r) => r.suggested > 0);
    const fast = restock.filter((r) => r.speed === 'Fast Moving');
    const slow = restock.filter((r) => r.speed !== 'Fast Moving');

    const doLookup = () => {
        const q = lookup.trim().toLowerCase();
        if (!q) { setLookupResult(null); return; }
        const p = allProducts.find((x) =>
            String(x.sku || '').toLowerCase() === q
            || String(x.barcode || '').toLowerCase() === q
            || String(x.name || '').toLowerCase().includes(q),
        );
        if (!p) { setLookupResult({ missing: true }); return; }
        const perBranch = branches.map((b) => ({
            name: b.name,
            qty: (branchStock?.[b.id] || []).find((s) => s.product_id === p.id)?.qty ?? 0,
        }));
        setLookupResult({ product: p, perBranch });
    };

    const lowRows = useMemo(() => {
        let rows = lowFilter === 'out'
            ? outStock
            : lowFilter === 'critical'
                ? lowStock.filter((p) => p.available <= Math.max(2, Math.floor((p.alert_qty || 0) / 2)))
                : [...outStock, ...lowStock];
        if (lowSearch) {
            const q = lowSearch.toLowerCase();
            rows = rows.filter((p) => p.name.toLowerCase().includes(q) || String(p.sku || '').toLowerCase().includes(q));
        }
        if (lowCat) rows = rows.filter((p) => String(p.category_id) === String(lowCat));
        return rows;
    }, [lowFilter, lowSearch, lowCat, lowStock, outStock]);

    const exportCsv = () => {
        const csv = ['name,sku,barcode,price,cost,stock_qty', ...allProducts.map((p) => ['"' + p.name.replace(/"/g, '""') + '"', p.sku, p.barcode || '', p.price, p.cost ?? '', p.stock_qty].join(','))].join('\n');
        const a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob([csv], { type: 'text/csv' }));
        a.download = 'products.csv';
        a.click();
        URL.revokeObjectURL(a.href);
    };
    const templateCsv = () => {
        const a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob(['name,sku,barcode,price,cost,stock_qty\n'], { type: 'text/csv' }));
        a.download = 'product-import-template.csv';
        a.click();
        URL.revokeObjectURL(a.href);
    };

    return (
        <AppLayout title={t('Inventory Dashboard')}>
            <Head title={t('Inventory Dashboard')} />
            <div className="dlv-page inv-page">
                <PageHeader
                    title={t('Inventory Dashboard')}
                    subtitle={t('Monitor stock health, warehouse balances, and smart restock queues')}
                    action={(
                        <>
                            <button type="button" className="sn-btn" onClick={() => setTab('Reconcile')}>
                                <SlidersHorizontal size={14} aria-hidden="true" />
                                <span>{t('Stock Reconciliation')}</span>
                            </button>
                            <Link href="/purchases/create" className="sn-btn">
                                {t('Buy from Supplier')}
                            </Link>
                            <Link href="/inventory/products/create" className="sn-btn sn-btn-pri">
                                {t('Add Product')}
                            </Link>
                        </>
                    )}
                />

                <Tabs
                    items={TABS.map((name) => ({
                        key: name,
                        label: t(name),
                        count: name === 'Low Stock' ? lowStock.length + outStock.length : undefined,
                    }))}
                    active={tab}
                    onChange={setTab}
                />

                {tab === 'Overview' && (
                    <div className="space-y-6">
                        <div>
                            <div className="inv-label mb-2">{t('Stock Health Overview')}</div>
                            <div className="dlv-kpi-grid" style={{ gridTemplateColumns: 'repeat(auto-fit, minmax(175px, 1fr))' }}>
                                <StatCard label={t('Total Products')} value={fmtInt(health.total || 0)} tone="plum" />
                                <StatCard label={t('Healthy Stock')} value={fmtInt(health.healthy || 0)} tone="ok" />
                                <StatCard label={t('Low Stock')} value={fmtInt(health.low || 0)} tone={health.low > 0 ? 'warn' : 'ok'} />
                                <StatCard
                                    label={t('Out of Stock')}
                                    value={fmtInt(health.out || 0)}
                                    sub={health.out > 0 ? t('Needs urgent restock') : t('All items stocked')}
                                    tone={health.out > 0 ? 'bad' : 'ok'}
                                />
                                <StatCard label={t('Negative Stock')} value={fmtInt(health.negative || 0)} tone={health.negative > 0 ? 'bad' : 'ok'} />
                            </div>
                        </div>

                        <div>
                            <div className="flex items-center justify-between mb-2">
                                <div className="inv-label" style={{ margin: 0 }}>{t('Stock Movement Summary')}</div>
                                <span className="text-xs font-semibold" style={{ color: 'var(--mut)' }}>{t('Last 7 days')}</span>
                            </div>
                            <div className="dlv-kpi-grid">
                                <StatCard label={t('Units shipped out')} value={fmtInt(movement.sold || 0)} tone="plum" />
                                <StatCard label={t('Units Purchased')} value={fmtInt(movement.purchased || 0)} tone="ok" />
                                <StatCard label={t('Returns')} value={fmtInt(movement.returns || 0)} tone="warn" />
                                <StatCard label={t('Net Change')} value={toLocaleDigits(movement.net ?? 0)} tone={Number(movement.net) < 0 ? 'bad' : 'ok'} />
                            </div>
                        </div>

                        <div className="sn-card p-4 space-y-2.5">
                            <div className="flex items-center justify-between gap-2">
                                <h3 style={{ margin: 0, fontSize: 15, fontWeight: 800 }}>{t('Attention Required')}</h3>
                                {attention.length > 0 && (
                                    <button type="button" className="sn-btn sm" onClick={() => setTab('Low Stock')}>
                                        <span>{t('Open Low Stock')}</span>
                                        <ArrowRight size={12} aria-hidden="true" />
                                    </button>
                                )}
                            </div>
                            {attention.length === 0 ? (
                                <div className="text-sm py-2" style={{ color: 'var(--mut)' }}>{t('Everything looks healthy')}</div>
                            ) : (
                                attention.map((a, i) => (
                                    <div key={i} className="flex flex-wrap items-center justify-between gap-2 border-t pt-2.5 text-sm" style={{ borderColor: 'var(--line)' }}>
                                        <div className="flex items-center gap-2 min-w-0">
                                            <AlertTriangle size={15} style={{ color: 'var(--bad)', flexShrink: 0 }} aria-hidden="true" />
                                            <span>{a.text}</span>
                                        </div>
                                        {a.product_id && (
                                            <button type="button" className="sn-btn sm" onClick={() => setTab('Low Stock')}>
                                                {t('View Details →')}
                                            </button>
                                        )}
                                    </div>
                                ))
                            )}
                        </div>

                        <div className="sn-card p-4">
                            <div className="inv-label mb-3">{t('Quick Actions')}</div>
                            <div className="flex flex-wrap gap-2">
                                <button type="button" className="sn-btn" onClick={templateCsv}>
                                    <Download size={14} aria-hidden="true" />
                                    <span>{t('Template')}</span>
                                </button>
                                <button type="button" className="sn-btn" onClick={() => fileRef.current?.click()}>
                                    <Upload size={14} aria-hidden="true" />
                                    <span>{t('Import')}</span>
                                </button>
                                <input
                                    ref={fileRef}
                                    type="file"
                                    accept=".csv"
                                    className="hidden"
                                    onChange={(e) => {
                                        const f = e.target.files[0];
                                        if (f) router.post('/inventory/products/import', { file: f }, { forceFormData: true });
                                        e.target.value = '';
                                    }}
                                />
                                <button type="button" className="sn-btn" onClick={exportCsv}>
                                    <Download size={14} aria-hidden="true" />
                                    <span>{t('Export')}</span>
                                </button>
                                <button type="button" className="sn-btn" onClick={() => router.reload({ preserveScroll: true })}>
                                    <RefreshCw size={14} aria-hidden="true" />
                                    <span>{t('Recalculate Analytics')}</span>
                                </button>
                                <Link href="/inventory/products" className="sn-btn sn-btn-pri">
                                    <span>{t('View All →')}</span>
                                </Link>
                            </div>
                        </div>

                        <div className="space-y-3">
                            <h3 style={{ margin: 0, fontSize: 15.5, fontWeight: 800 }}>{t('Products Needing Reorder')}</h3>
                            {reorder.length === 0 ? (
                                <div className="sn-card p-6">
                                    <EmptyState icon={Package} title={t('Nothing needs reorder right now')} description={t('Your stock levels are above minimum thresholds.')} />
                                </div>
                            ) : (
                                <>
                                    <div className="ord-desk-wrap sn-card p-0 overflow-hidden">
                                        <div className="sn-table-wrap">
                                            <table className="sn-table">
                                                <thead>
                                                    <tr>
                                                        <th>{t('Product')}</th>
                                                        <th>{t('Stock')}</th>
                                                        <th>{t('Reorder Point')}</th>
                                                        <th>{t('30d Sold')}</th>
                                                        <th>{t('Suggested Order')}</th>
                                                        <th>{t('Status')}</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    {reorder.map((r) => (
                                                        <tr key={r.id} className={r.available <= 0 ? 'inv-row-out' : 'inv-row-low'}>
                                                            <td>
                                                                <div className="font-bold">{r.name}</div>
                                                                <div className="inv-mono text-xs" style={{ color: 'var(--mut)' }}>{r.sku}</div>
                                                            </td>
                                                            <td className="sn-num font-bold">{toLocaleDigits(r.available)}</td>
                                                            <td className="sn-num">{toLocaleDigits(r.alert_qty)}</td>
                                                            <td className="sn-num">{toLocaleDigits(r.sold_30d)}</td>
                                                            <td className="sn-num font-extrabold" style={{ color: 'var(--sn-acc)' }}>+{toLocaleDigits(r.suggested)}</td>
                                                            <td><StockBadge item={{ stock_qty: r.available, available: r.available, alert_qty: r.alert_qty }} compact /></td>
                                                        </tr>
                                                    ))}
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>

                                    <div className="ord-mobile-list">
                                        {reorder.map((r) => (
                                            <div key={r.id} className={`ord-mcard ${r.available <= 0 ? 'is-st-returned' : 'is-st-pending'}`}>
                                                <div className="ord-mcard-head">
                                                    <div className="min-w-0">
                                                        <div className="font-bold text-sm">{r.name}</div>
                                                        <div className="inv-mono text-xs" style={{ color: 'var(--mut)' }}>{r.sku}</div>
                                                    </div>
                                                    <StockBadge item={{ stock_qty: r.available, available: r.available, alert_qty: r.alert_qty }} compact />
                                                </div>
                                                <div className="ord-mcard-body">
                                                    <div className="ord-mcard-grid">
                                                        <div>
                                                            <div className="text-[11px]" style={{ color: 'var(--mut)' }}>{t('Reorder Point')}</div>
                                                            <b className="sn-num">{toLocaleDigits(r.alert_qty)}</b>
                                                        </div>
                                                        <div>
                                                            <div className="text-[11px]" style={{ color: 'var(--mut)' }}>{t('Suggested Order')}</div>
                                                            <b className="sn-num" style={{ color: 'var(--sn-acc)' }}>+{toLocaleDigits(r.suggested)}</b>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                </>
                            )}
                        </div>
                    </div>
                )}

                {tab === 'Warehouse Lookup' && (
                    <div className="space-y-4">
                        <div className="sn-card p-4">
                            <div className="flex flex-wrap gap-2">
                                <div className="ord-search-wrap flex-1">
                                    <Search size={15} className="ord-search-ic" aria-hidden="true" />
                                    <input
                                        className="sn-input ord-search-inp"
                                        placeholder={t('Scan barcode, type SKU, or search product name')}
                                        value={lookup}
                                        onChange={(e) => setLookup(e.target.value)}
                                        onKeyDown={(e) => e.key === 'Enter' && doLookup()}
                                    />
                                </div>
                                <button type="button" className="sn-btn sn-btn-pri" onClick={doLookup}>{t('Search')}</button>
                            </div>
                        </div>

                        {lookupResult?.missing && (
                            <div className="dlv-alert is-bad">{t('No product found')}</div>
                        )}

                        {lookupResult?.product && (
                            <div className="sn-card p-4 space-y-4">
                                <div className="flex flex-wrap items-start justify-between gap-3">
                                    <div className="flex items-center gap-3">
                                        <ProductThumb src={lookupResult.product.image} alt={lookupResult.product.name} size={48} />
                                        <div>
                                            <div className="font-bold text-base">{lookupResult.product.name}</div>
                                            <div className="flex items-center gap-2 text-xs inv-mono" style={{ color: 'var(--mut)' }}>
                                                <span>{lookupResult.product.sku}</span>
                                                <CopyButton value={lookupResult.product.sku} compact />
                                                {lookupResult.product.barcode && <span>· {lookupResult.product.barcode}</span>}
                                            </div>
                                        </div>
                                    </div>
                                    <div className="flex items-center gap-2">
                                        <StockBadge item={lookupResult.product} />
                                        <button type="button" className="sn-btn sm" onClick={() => setBarcodeFor(lookupResult.product)}>
                                            <QrCode size={12} aria-hidden="true" />
                                            <span>{t('Print Barcode Labels')}</span>
                                        </button>
                                    </div>
                                </div>

                                <div className="dlv-kpi-grid cols-3">
                                    <StatCard label={t('Total stock')} value={fmtInt(lookupResult.product.stock_qty)} tone="plum" />
                                    <StatCard label={t('Reserved')} value={fmtInt(lookupResult.product.reserved_qty)} tone="warn" />
                                    <StatCard label={t('Available')} value={fmtInt(lookupResult.product.available)} tone={lookupResult.product.available <= 0 ? 'bad' : 'ok'} />
                                </div>

                                <div className="space-y-2 border-t pt-3" style={{ borderColor: 'var(--line)' }}>
                                    <div className="inv-label" style={{ margin: 0 }}>{t('Branch Breakdown')}</div>
                                    {lookupResult.perBranch.map((b) => (
                                        <div key={b.name} className="flex items-center justify-between rounded-lg border px-3 py-2 text-sm" style={{ borderColor: 'var(--line)', background: 'var(--track-bg)' }}>
                                            <span className="flex items-center gap-2 font-medium">
                                                <Warehouse size={14} style={{ color: 'var(--sn-acc)' }} aria-hidden="true" />
                                                <span>{b.name}</span>
                                            </span>
                                            <b className="sn-num">{toLocaleDigits(b.qty)}</b>
                                        </div>
                                    ))}
                                </div>
                            </div>
                        )}
                    </div>
                )}

                {tab === 'Smart Restock' && (
                    <div className="grid gap-4 lg:grid-cols-2">
                        <div className="sn-card p-4 space-y-3">
                            <div className="flex items-center justify-between">
                                <h3 style={{ margin: 0, fontSize: 15, fontWeight: 800 }}>{t('Fast Moving')}</h3>
                                <span className="sn-badge ok">{toLocaleDigits(fast.length)}</span>
                            </div>
                            {fast.map((r) => (
                                <div key={r.id} className="flex flex-wrap items-center justify-between gap-2 border-t pt-2.5 text-sm" style={{ borderColor: 'var(--line)' }}>
                                    <div>
                                        <div className="font-semibold">{r.name}</div>
                                        <div className="inv-mono text-xs" style={{ color: 'var(--mut)' }}>{r.sku}</div>
                                    </div>
                                    <div className="text-right">
                                        <div className="sn-num text-xs">{t('Shipped (30d)')}: <b>{toLocaleDigits(r.sold_30d)}</b></div>
                                        <StockBadge item={{ stock_qty: r.available, available: r.available, alert_qty: r.alert_qty }} compact />
                                    </div>
                                </div>
                            ))}
                            {fast.length === 0 && <div className="text-sm" style={{ color: 'var(--mut)' }}>{t('No fast moving products yet')}</div>}
                        </div>

                        <div className="sn-card p-4 space-y-3">
                            <div className="flex items-center justify-between">
                                <h3 style={{ margin: 0, fontSize: 15, fontWeight: 800 }}>{t('Slow Moving')}</h3>
                                <span className="sn-badge neutral">{toLocaleDigits(slow.length)}</span>
                            </div>
                            {slow.map((r) => (
                                <div key={r.id} className="flex flex-wrap items-center justify-between gap-2 border-t pt-2.5 text-sm" style={{ borderColor: 'var(--line)' }}>
                                    <div>
                                        <div className="font-semibold">{r.name}</div>
                                        <div className="inv-mono text-xs" style={{ color: 'var(--mut)' }}>{r.sku}</div>
                                    </div>
                                    <div className="text-right">
                                        <div className="sn-num text-xs">{t('Shipped (30d)')}: <b>{toLocaleDigits(r.sold_30d)}</b></div>
                                        <StockBadge item={{ stock_qty: r.available, available: r.available, alert_qty: r.alert_qty }} compact />
                                    </div>
                                </div>
                            ))}
                            {slow.length === 0 && <div className="text-sm" style={{ color: 'var(--mut)' }}>{t('No slow moving products')}</div>}
                        </div>
                    </div>
                )}

                {tab === 'Low Stock' && (
                    <div className="space-y-4">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h2 style={{ margin: 0, fontSize: 17, fontWeight: 800 }}>{t('Low Stock Alerts')}</h2>
                            <button type="button" className="sn-btn" onClick={() => router.reload({ preserveScroll: true })}>
                                <RefreshCw size={14} aria-hidden="true" />
                                <span>{t('Recalculate')}</span>
                            </button>
                        </div>

                        <div className="flex flex-wrap gap-2">
                            <button type="button" className={`sn-btn sm ${lowFilter === 'all' ? 'pri' : ''}`} onClick={() => setLowFilter('all')}>
                                {t('All Alerts')} ({toLocaleDigits(lowStock.length + outStock.length)})
                            </button>
                            <button type="button" className={`sn-btn sm ${lowFilter === 'out' ? 'pri' : ''}`} onClick={() => setLowFilter('out')}>
                                {t('Out of Stock')} ({toLocaleDigits(outStock.length)})
                            </button>
                            <button type="button" className={`sn-btn sm ${lowFilter === 'critical' ? 'pri' : ''}`} onClick={() => setLowFilter('critical')}>
                                {t('Critical Stock')} ({toLocaleDigits(lowStock.filter((p) => p.available <= Math.max(2, Math.floor((p.alert_qty || 0) / 2))).length)})
                            </button>
                        </div>

                        <div className="ord-toolbar">
                            <div className="ord-search-wrap">
                                <Search size={15} className="ord-search-ic" aria-hidden="true" />
                                <input
                                    className="sn-input ord-search-inp"
                                    placeholder={t('Search by product name or SKU...')}
                                    value={lowSearch}
                                    onChange={(e) => setLowSearch(e.target.value)}
                                />
                            </div>
                            <select className="sn-select sm:w-52" value={lowCat} onChange={(e) => setLowCat(e.target.value)}>
                                <option value="">{t('All categories')}</option>
                                {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                            </select>
                        </div>

                        {lowRows.length === 0 ? (
                            <div className="sn-card p-6">
                                <EmptyState icon={CheckCircle2} title={t('No low stock products')} description={t('Every tracked SKU is above its alert threshold.')} />
                            </div>
                        ) : (
                            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                                {lowRows.map((p) => {
                                    const h = getStockHealth(p);
                                    return (
                                        <div key={p.id} className={`ord-mcard ${h.stripeClass}`}>
                                            <div className="ord-mcard-head">
                                                <div className="flex items-center gap-2.5 min-w-0">
                                                    <ProductThumb src={p.image} alt={p.name} size={40} statusTone={h.tone === 'bad' ? 'bad' : 'warn'} />
                                                    <div className="min-w-0">
                                                        <div className="font-bold text-sm truncate">{p.name}</div>
                                                        <div className="inv-mono text-xs" style={{ color: 'var(--mut)' }}>{p.sku}</div>
                                                    </div>
                                                </div>
                                                <StockBadge item={p} compact />
                                            </div>
                                            <div className="ord-mcard-body">
                                                <div className="flex items-center justify-between text-xs">
                                                    <span style={{ color: 'var(--mut)' }}>{t('Min Limit')}: <b className="sn-num">{toLocaleDigits(p.alert_qty)}</b></span>
                                                    <span style={{ color: 'var(--mut)' }}>{t('Selling Price')}: <b className="sn-num">{fmt(p.price)}</b></span>
                                                </div>
                                            </div>
                                            <div className="ord-mcard-foot">
                                                <button type="button" className="sn-btn sm" onClick={() => setEditFor(p)}>{t('Edit Product')}</button>
                                                <Link href="/inventory/branches" className="sn-btn sm">{t('Stock Transfer')}</Link>
                                                <Link href="/purchases/create" className="sn-btn sm pri">{t('Restock')}</Link>
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        )}
                    </div>
                )}

                {tab === 'Reconcile' && <Reconcile allProducts={allProducts} back={() => setTab('Overview')} />}
            </div>

            {editFor && <QuickEdit product={editFor} categories={categories} close={() => setEditFor(null)} />}
            {barcodeFor && <BarcodeModal product={barcodeFor} close={() => setBarcodeFor(null)} />}
        </AppLayout>
    );
}

function Reconcile({ allProducts, back }) {
    const [counts, setCounts] = useState({});
    const save = () => router.post('/inventory/reconcile', { counts }, { preserveScroll: true, onSuccess: back });

    return (
        <div className="space-y-4">
            <div className="flex items-center justify-between">
                <h2 style={{ margin: 0, fontSize: 17, fontWeight: 800 }}>{t('Stock Reconciliation')}</h2>
                <button type="button" className="sn-btn" onClick={back}>{t('Back')}</button>
            </div>
            <p className="text-sm" style={{ color: 'var(--mut)', margin: 0 }}>
                {t('Type the physical count for each product. Only the differences are booked as adjustments in the Stock Ledger.')}
            </p>
            <div className="sn-card p-0 overflow-hidden">
                <div className="sn-table-wrap">
                    <table className="sn-table">
                        <thead>
                            <tr>
                                <th>{t('Product')}</th>
                                <th>{t('System Stock')}</th>
                                <th>{t('Counted')}</th>
                                <th>{t('Difference')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {allProducts.map((p) => {
                                const counted = counts[p.id] ?? '';
                                const diff = counted === '' ? '' : Number(counted) - p.stock_qty;
                                return (
                                    <tr key={p.id}>
                                        <td>
                                            <div className="font-bold">{p.name}</div>
                                            <div className="inv-mono text-xs" style={{ color: 'var(--mut)' }}>{p.sku}</div>
                                        </td>
                                        <td className="sn-num font-semibold">{toLocaleDigits(p.stock_qty)}</td>
                                        <td>
                                            <input
                                                className="sn-input w-28 sn-num"
                                                type="number"
                                                min="0"
                                                value={counted}
                                                onChange={(e) => setCounts({ ...counts, [p.id]: e.target.value })}
                                            />
                                        </td>
                                        <td>
                                            {diff === '' ? '—' : (
                                                <span className="sn-num font-bold" style={{ color: diff === 0 ? 'var(--ok)' : 'var(--bad)' }}>
                                                    {diff > 0 ? '+' + toLocaleDigits(diff) : toLocaleDigits(diff)}
                                                </span>
                                            )}
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            </div>
            <div className="flex justify-end">
                <button type="button" className="sn-btn sn-btn-pri" onClick={save}>{t('Save Reconciliation')}</button>
            </div>
        </div>
    );
}

function QuickEdit({ product, categories, close }) {
    const [form, setForm] = useState({
        name: product.name,
        sku: product.sku,
        category_id: product.category_id || '',
        cost: product.cost || '',
        price: product.price,
        stock_qty: product.stock_qty,
        alert_qty: product.alert_qty,
    });
    const set = (k, v) => setForm({ ...form, [k]: v });
    const save = () => router.patch(`/inventory/products/${product.id}`, {
        ...form,
        manage_stock: product.manage_stock,
        featured: product.featured,
        is_active: product.is_active,
        type: product.type,
    }, { preserveScroll: true, onSuccess: close });

    return (
        <div className="overlay" onClick={close}>
            <div className="modal sn-modal" style={{ maxWidth: 520, width: '92vw', padding: 0 }} onClick={(e) => e.stopPropagation()}>
                <div className="sn-modal-head">
                    <h3 className="sn-modal-title">{t('Edit Product')}</h3>
                    <button type="button" className="sn-icon-btn" onClick={close} aria-label={t('Close')}>
                        <X size={16} aria-hidden="true" />
                    </button>
                </div>
                <div className="sn-modal-body space-y-3">
                    <div className="inv-field">
                        <label className="inv-label">{t('Product Name')}</label>
                        <input className="sn-input" value={form.name} onChange={(e) => set('name', e.target.value)} />
                    </div>
                    <div className="inv-field">
                        <label className="inv-label">{t('SKU')}</label>
                        <input className="sn-input inv-mono" value={form.sku} onChange={(e) => set('sku', e.target.value)} />
                    </div>
                    <div className="inv-field">
                        <label className="inv-label">{t('Category')}</label>
                        <select className="sn-select" value={form.category_id} onChange={(e) => set('category_id', e.target.value)}>
                            <option value="">—</option>
                            {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                        </select>
                    </div>
                    <div className="grid grid-cols-2 gap-3">
                        <div className="inv-field">
                            <label className="inv-label">{t('Cost Price (৳)')}</label>
                            <input className="sn-input sn-num" type="number" value={form.cost} onChange={(e) => set('cost', e.target.value)} />
                        </div>
                        <div className="inv-field">
                            <label className="inv-label">{t('Sell Price (৳)')}</label>
                            <input className="sn-input sn-num" type="number" value={form.price} onChange={(e) => set('price', e.target.value)} />
                        </div>
                        <div className="inv-field">
                            <label className="inv-label">{t('Stock')}</label>
                            <input className="sn-input sn-num" type="number" value={form.stock_qty} disabled />
                        </div>
                        <div className="inv-field">
                            <label className="inv-label">{t('Stock Alert Qty')}</label>
                            <input className="sn-input sn-num" type="number" value={form.alert_qty} onChange={(e) => set('alert_qty', e.target.value)} />
                        </div>
                    </div>
                </div>
                <div className="sn-modal-foot">
                    <button type="button" className="sn-btn" onClick={close}>{t('Cancel')}</button>
                    <button type="button" className="sn-btn sn-btn-pri" onClick={save}>{t('Save Changes')}</button>
                </div>
            </div>
        </div>
    );
}
