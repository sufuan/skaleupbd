import { useEffect, useMemo, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowUpDown,
    CheckCircle2,
    Download,
    MoreHorizontal,
    Package,
    Plus,
    QrCode,
    RefreshCw,
    Search,
    Star,
    Tag,
    Upload,
    X,
    XOctagon,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import ModuleSettingsShortcut from '@/Components/ModuleSettingsShortcut';
import { confirmDialog } from '@/lib/confirm';
import { EmptyState, PageHeader, StatCard, Tabs } from '@/Components/UI/DesignSystem';
import { CopyButton, fmt, fmtInt } from '@/Pages/Orders/ui';
import ProductThumb from '@/Components/Inventory/ProductThumb';
import StockBadge from '@/Components/Inventory/StockBadge';
import BarcodeModal from '@/Components/Inventory/BarcodeModal';
import { calcMarginSummary, getStockHealth, normalizeBarcodeValue } from './inventoryHelpers';
import ProductFields from './ProductFields';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';

const TABS = ['Products', 'Inactive Products', 'Combo Products', 'Wraps', 'Variations', 'Categories & Brands'];

function Switch({ checked, onClick, label }) {
    return (
        <button
            type="button"
            role="switch"
            aria-checked={checked}
            aria-label={label}
            onClick={onClick}
            className={`inv-switch ${checked ? 'is-on' : ''}`}
        >
            <span className="inv-switch-knob" />
        </button>
    );
}

export default function Products({
    products = { data: [], from: 0, to: 0, total: 0, links: [] },
    summary = {},
    inactive = [],
    combos = [],
    wraps = [],
    variants = {},
    categories = [],
    brands = [],
    suppliers = [],
    filters = {},
    allProducts = [],
}) {
    const [tab, setTab] = useState('Products');
    const [search, setSearch] = useState(filters.search || '');
    const [stockFilter, setStockFilter] = useState('all'); // all | out | low
    const [catFilter, setCatFilter] = useState('');
    const [picked, setPicked] = useState([]);
    const [menu, setMenu] = useState(null);
    const [editFor, setEditFor] = useState(null);
    const [adjustFor, setAdjustFor] = useState(null);
    const [barcodeFor, setBarcodeFor] = useState(null);
    const [ioOpen, setIoOpen] = useState(false);

    const allRows = products?.data || [];
    const pageProps = usePage().props;
    const ticks = pageProps.auth?.permission_ticks || {};
    const canEdit = ticks.inventory ? !!ticks.inventory.edit : true;
    const canDelete = ticks.inventory ? !!ticks.inventory.delete : true;
    const canExport = ticks.inventory ? !!ticks.inventory.export : true;

    const outCount = useMemo(
        () => allRows.filter((p) => { const s = getStockHealth(p).state; return s === 'out' || s === 'negative'; }).length,
        [allRows],
    );
    const lowCount = useMemo(
        () => allRows.filter((p) => { const s = getStockHealth(p).state; return s === 'low' || s === 'critical'; }).length,
        [allRows],
    );

    const shownRows = useMemo(() => {
        return allRows.filter((p) => {
            if (stockFilter !== 'all') {
                const st = getStockHealth(p).state;
                if (stockFilter === 'out' && st !== 'out' && st !== 'negative') return false;
                if (stockFilter === 'low' && st !== 'low' && st !== 'critical') return false;
            }
            if (catFilter && String(p.category_id) !== String(catFilter)) return false;
            if (search.trim()) {
                const q = search.trim().toLowerCase();
                const hit = [p.name, p.sku, p.barcode].some((v) => String(v || '').toLowerCase().includes(q));
                if (!hit) return false;
            }
            return true;
        });
    }, [allRows, stockFilter, catFilter, search]);

    const openMenu = (e, p) => {
        if (menu && menu.p.id === p.id) {
            setMenu(null);
            return;
        }
        const r = e.currentTarget.getBoundingClientRect();
        const MENU_H = 195;
        const right = Math.max(8, window.innerWidth - r.right);
        if (r.bottom + MENU_H + 8 > window.innerHeight) {
            setMenu({ p, right, bottom: window.innerHeight - r.top + 4 });
        } else {
            setMenu({ p, right, top: r.bottom + 4 });
        }
    };

    useEffect(() => {
        if (!menu) return undefined;
        const openedAt = Date.now();
        const close = () => { if (Date.now() - openedAt > 250) setMenu(null); };
        const onKey = (e) => { if (e.key === 'Escape') close(); };
        const onDown = (e) => { if (!e.target.closest('[data-row-menu]') && !e.target.closest('[data-row-menu-btn]')) close(); };
        window.addEventListener('scroll', close, true);
        window.addEventListener('resize', close);
        window.addEventListener('keydown', onKey);
        document.addEventListener('pointerdown', onDown);
        return () => {
            window.removeEventListener('scroll', close, true);
            window.removeEventListener('resize', close);
            window.removeEventListener('keydown', onKey);
            document.removeEventListener('pointerdown', onDown);
        };
    }, [menu]);

    const doSearch = (e) => {
        e.preventDefault();
        router.get('/inventory/products', { search }, { preserveState: true });
    };
    const toggle = (p, field) => router.post(`/inventory/products/${p.id}/toggle`, { field }, { preserveScroll: true });

    const [pending, setPending] = useState({});
    const pendingRef = useRef({});
    const flushTimers = useRef({});
    const flushAdjust = (p) => {
        const d = pendingRef.current[p.id] || 0;
        if (!d) return;
        pendingRef.current[p.id] = 0;
        setPending((s) => ({ ...s, [p.id]: 0 }));
        router.post(`/inventory/products/${p.id}/adjust`, { delta: d, reason: 'Quick Adjust' }, { preserveScroll: true });
    };
    const adjust = (p, delta) => {
        pendingRef.current[p.id] = (pendingRef.current[p.id] || 0) + delta;
        setPending((s) => ({ ...s, [p.id]: pendingRef.current[p.id] }));
        clearTimeout(flushTimers.current[p.id]);
        flushTimers.current[p.id] = setTimeout(() => flushAdjust(p), 500);
    };

    const [editStockId, setEditStockId] = useState(null);
    const [editStockVal, setEditStockVal] = useState('');
    const editCancelRef = useRef(false);
    const beginEditStock = (p) => {
        editCancelRef.current = false;
        setEditStockId(p.id);
        setEditStockVal(String((p.stock_qty || 0) + (pendingRef.current[p.id] || 0)));
    };
    const commitEditStock = (p) => {
        if (editCancelRef.current) { editCancelRef.current = false; return; }
        if (editStockId !== p.id) return;
        setEditStockId(null);
        const target = Math.floor(Number(editStockVal));
        if (editStockVal === '' || Number.isNaN(target)) return;
        const want = Math.max(0, target) - (p.stock_qty || 0);
        if (want === (pendingRef.current[p.id] || 0)) return;
        pendingRef.current[p.id] = want;
        setPending((s) => ({ ...s, [p.id]: want }));
        clearTimeout(flushTimers.current[p.id]);
        flushTimers.current[p.id] = setTimeout(() => flushAdjust(p), 400);
    };

    const nameOf = (id) => (
        allRows.find((r) => r.id === id)?.name
        || combos.find((r) => r.id === id)?.name
        || wraps.find((r) => r.id === id)?.name
        || ('#' + id)
    );
    const catName = (cid) => categories.find((c) => String(c.id) === String(cid))?.name || '';
    const togglePick = (id) => setPicked((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]));
    const toggleAll = (rows) => {
        const ids = rows.map((r) => r.id);
        const allPicked = ids.length > 0 && ids.every((id) => picked.includes(id));
        setPicked(allPicked ? [] : ids);
    };

    const renderStockCell = (p, mobile = false) => {
        const h = getStockHealth(p);
        const displayQty = (p.stock_qty || 0) + (pending[p.id] || 0);
        const derivedOnly = p.type === 'combo' || p.has_variants;

        return (
            <div className="space-y-1.5">
                <div className="flex flex-wrap items-center gap-2">
                    <StockBadge item={{ ...p, stock_qty: displayQty, available: derivedOnly ? p.available : Math.max(0, displayQty - (p.reserved_qty || 0)) }} compact={mobile} />
                    {!derivedOnly && canEdit && (
                        <div className="inv-stepper">
                            <button type="button" aria-label={t('Decrease Stock')} className="inv-step-btn" onClick={() => adjust(p, -1)}>−</button>
                            {editStockId === p.id ? (
                                <input
                                    type="number"
                                    min="0"
                                    autoFocus
                                    aria-label={t('Stock Qty')}
                                    className="inv-step-inp sn-num"
                                    value={editStockVal}
                                    onChange={(e) => setEditStockVal(e.target.value)}
                                    onFocus={(e) => e.target.select()}
                                    onBlur={() => commitEditStock(p)}
                                    onKeyDown={(e) => {
                                        if (e.key === 'Enter') { e.preventDefault(); commitEditStock(p); }
                                        if (e.key === 'Escape') { editCancelRef.current = true; setEditStockId(null); }
                                    }}
                                />
                            ) : (
                                <button
                                    type="button"
                                    title={t('Click to type the stock quantity')}
                                    className="inv-step-val sn-num"
                                    onClick={() => beginEditStock(p)}
                                >
                                    {toLocaleDigits(displayQty)}
                                </button>
                            )}
                            <button type="button" aria-label={t('Increase Stock')} className="inv-step-btn" onClick={() => adjust(p, 1)}>+</button>
                        </div>
                    )}
                    {!derivedOnly && canEdit && (
                        <button
                            type="button"
                            className="text-xs font-bold cursor-pointer"
                            style={{ color: 'var(--sn-acc)', background: 'none', border: 'none', padding: 0 }}
                            onClick={() => setAdjustFor(p)}
                        >
                            {t('Adjust')}
                        </button>
                    )}
                </div>
                <div className="sn-num" style={{ fontSize: 11, color: 'var(--mut)' }}>
                    {t('Reserved')}: {toLocaleDigits(p.reserved_qty || 0)} · {t('Available')}: <b style={{ color: h.tone === 'bad' ? 'var(--bad)' : 'var(--ink)' }}>{toLocaleDigits(p.available ?? 0)}</b>
                </div>
            </div>
        );
    };

    const renderCatalogTable = (rows, emptyTitle, emptyDesc) => {
        if (rows.length === 0) {
            return (
                <div className="sn-card p-6">
                    <EmptyState
                        icon={Package}
                        title={emptyTitle}
                        description={emptyDesc}
                        action={canEdit ? (
                            <Link href="/inventory/products/create" className="sn-btn sn-btn-pri">
                                <Plus size={14} aria-hidden="true" />
                                <span>{t('Add Product')}</span>
                            </Link>
                        ) : null}
                    />
                </div>
            );
        }

        const allSelected = rows.length > 0 && rows.every((r) => picked.includes(r.id));

        return (
            <>
                {/* Desktop dense catalog table */}
                <div className="ord-desk-wrap sn-card p-0 overflow-hidden">
                    <div className="sn-table-wrap">
                        <table className="sn-table">
                            <thead>
                                <tr>
                                    <th style={{ width: 38 }}>
                                        <input
                                            type="checkbox"
                                            checked={allSelected}
                                            onChange={() => toggleAll(rows)}
                                            aria-label={t('Select all')}
                                        />
                                    </th>
                                    <th>{t('Code')}</th>
                                    <th>{t('Product')}</th>
                                    <th>{t('Stock Qty')}</th>
                                    <th>{t('Cost Price')}</th>
                                    <th>{t('Selling Price')}</th>
                                    <th>{t('Manage Stock')}</th>
                                    <th>{t('Active')}</th>
                                    <th style={{ textAlign: 'right' }}>{t('Actions')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((p) => {
                                    const health = getStockHealth(p);
                                    const pVars = variants[p.id] || [];
                                    const margin = calcMarginSummary(p.price, p.cost);
                                    const rowCls = (health.state === 'out' || health.state === 'negative')
                                        ? 'inv-row-out'
                                        : (health.state === 'low' || health.state === 'critical')
                                            ? 'inv-row-low'
                                            : '';
                                    const barcodeVal = normalizeBarcodeValue(p.barcode, p.sku);

                                    return (
                                        <tr key={p.id} className={rowCls}>
                                            <td>
                                                <input
                                                    type="checkbox"
                                                    checked={picked.includes(p.id)}
                                                    onChange={() => togglePick(p.id)}
                                                    aria-label={p.name}
                                                />
                                            </td>
                                            <td>
                                                <div className="flex items-center gap-1.5">
                                                    <span className="inv-mono sn-num font-bold text-xs" style={{ color: 'var(--ink)' }}>{p.sku || '—'}</span>
                                                    <CopyButton value={p.sku} label={t('Copy SKU')} compact />
                                                </div>
                                                <button
                                                    type="button"
                                                    className="mt-1 inline-flex items-center gap-1 text-[11px] font-semibold cursor-pointer"
                                                    style={{ color: 'var(--sn-acc)', background: 'none', border: 'none', padding: 0 }}
                                                    onClick={() => setBarcodeFor(p)}
                                                    title={barcodeVal}
                                                >
                                                    <QrCode size={11} aria-hidden="true" />
                                                    <span className="inv-mono">{p.barcode || t('Barcode')}</span>
                                                </button>
                                            </td>
                                            <td>
                                                <div className="flex items-start gap-2.5">
                                                    <ProductThumb
                                                        src={p.image}
                                                        alt={p.name}
                                                        size={42}
                                                        statusTone={health.tone === 'bad' ? 'bad' : health.tone === 'warn' ? 'warn' : null}
                                                    />
                                                    <div className="min-w-0">
                                                        <div className="flex items-center gap-1.5 flex-wrap">
                                                            <span className="font-bold text-sm" style={{ color: 'var(--ink)' }}>{p.name}</span>
                                                            {p.featured && (
                                                                <span className="inline-flex items-center gap-0.5 rounded px-1.5 py-0.5 text-[10px] font-bold" style={{ background: 'var(--warn-bg)', color: 'var(--warn)' }}>
                                                                    <Star size={9} fill="currentColor" aria-hidden="true" />
                                                                    {t('Featured')}
                                                                </span>
                                                            )}
                                                        </div>
                                                        {catName(p.category_id) && (
                                                            <div className="text-[11px]" style={{ color: 'var(--mut)' }}>{catName(p.category_id)}</div>
                                                        )}
                                                        {pVars.length > 0 && (
                                                            <div className="inv-var-chip-row">
                                                                {pVars.map((v) => {
                                                                    const vAvail = (Number(v.stock_qty) || 0) - (Number(v.reserved_qty) || 0);
                                                                    return (
                                                                        <span key={v.id} className={`inv-var-chip ${vAvail <= 0 ? 'is-out' : ''}`}>
                                                                            <span>{v.name}</span>
                                                                            <b className="sn-num">{toLocaleDigits(vAvail)}</b>
                                                                        </span>
                                                                    );
                                                                })}
                                                            </div>
                                                        )}
                                                    </div>
                                                </div>
                                            </td>
                                            <td>{renderStockCell(p, false)}</td>
                                            <td>
                                                {p.cost !== null && p.cost !== undefined && Number(p.cost) > 0 ? (
                                                    <div>
                                                        <div className="sn-num font-bold">{fmt(p.cost)}</div>
                                                        <div style={{ fontSize: 10.5, color: 'var(--mut)' }}>{t('Weighted Avg')}</div>
                                                    </div>
                                                ) : (
                                                    <span className="sn-num" style={{ color: 'var(--mut)' }}>—</span>
                                                )}
                                            </td>
                                            <td>
                                                <div className="sn-num font-extrabold" style={{ color: 'var(--ink)' }}>{fmt(p.price)}</div>
                                                {margin.marginPct !== null && (
                                                    <div className="sn-num" style={{ fontSize: 11, fontWeight: 700, color: margin.marginPct >= 15 ? 'var(--ok)' : 'var(--warn)' }}>
                                                        {toLocaleDigits(margin.marginPct)}% {t('margin')}
                                                    </div>
                                                )}
                                            </td>
                                            <td>
                                                {canEdit ? (
                                                    <Switch
                                                        checked={!!p.manage_stock}
                                                        label={t('Manage Stock')}
                                                        onClick={() => toggle(p, 'manage_stock')}
                                                    />
                                                ) : (
                                                    <span className={`sn-badge ${p.manage_stock ? 'ok' : 'neutral'}`}>{p.manage_stock ? t('ON') : t('OFF')}</span>
                                                )}
                                            </td>
                                            <td>
                                                {canEdit ? (
                                                    <Switch
                                                        checked={!!p.is_active}
                                                        label={t('Active')}
                                                        onClick={() => toggle(p, 'is_active')}
                                                    />
                                                ) : (
                                                    <span className={`sn-badge ${p.is_active ? 'ok' : 'bad'}`}>{p.is_active ? t('ON') : t('OFF')}</span>
                                                )}
                                            </td>
                                            <td style={{ textAlign: 'right' }}>
                                                <div className="inline-flex items-center gap-1">
                                                    <button
                                                        type="button"
                                                        className="sn-icon-btn"
                                                        aria-label={t('Print Barcode Labels')}
                                                        onClick={() => setBarcodeFor(p)}
                                                    >
                                                        <QrCode size={14} aria-hidden="true" />
                                                    </button>
                                                    {(canEdit || canDelete) && (
                                                        <button
                                                            type="button"
                                                            data-row-menu-btn
                                                            className="sn-icon-btn"
                                                            aria-label={t('Actions')}
                                                            onClick={(e) => openMenu(e, p)}
                                                        >
                                                            <MoreHorizontal size={15} aria-hidden="true" />
                                                        </button>
                                                    )}
                                                </div>
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                </div>

                {/* Phone & Tablet cards (<= 1024px) */}
                <div className="ord-mobile-list">
                    {rows.map((p) => {
                        const health = getStockHealth(p);
                        const pVars = variants[p.id] || [];
                        const margin = calcMarginSummary(p.price, p.cost);
                        const isSel = picked.includes(p.id);

                        return (
                            <div key={p.id} className={`ord-mcard ${health.stripeClass} ${isSel ? 'is-sel' : ''}`}>
                                <div className="ord-mcard-head">
                                    <div className="ord-mcard-id">
                                        <input
                                            type="checkbox"
                                            className="ord-mcard-chk"
                                            checked={isSel}
                                            onChange={() => togglePick(p.id)}
                                            aria-label={p.name}
                                        />
                                        <ProductThumb
                                            src={p.image}
                                            alt={p.name}
                                            size={44}
                                            statusTone={health.tone === 'bad' ? 'bad' : health.tone === 'warn' ? 'warn' : null}
                                        />
                                        <div className="min-w-0">
                                            <div className="font-bold text-sm" style={{ color: 'var(--ink)' }}>{p.name}</div>
                                            <div className="flex items-center gap-1.5 flex-wrap mt-0.5">
                                                <span className="inv-mono sn-num text-xs font-bold" style={{ color: 'var(--mut)' }}>{p.sku}</span>
                                                <CopyButton value={p.sku} label={t('Copy SKU')} compact />
                                            </div>
                                        </div>
                                    </div>
                                    <div className="ord-mcard-amt">
                                        <div className="sn-num font-extrabold text-sm" style={{ color: 'var(--ink)' }}>{fmt(p.price)}</div>
                                        {p.cost > 0 && (
                                            <div className="sn-num text-[11px]" style={{ color: 'var(--mut)' }}>
                                                {t('Cost')}: {fmt(p.cost)}
                                            </div>
                                        )}
                                    </div>
                                </div>

                                <div className="ord-mcard-body">
                                    {renderStockCell(p, true)}

                                    {pVars.length > 0 && (
                                        <div className="inv-var-chip-row">
                                            {pVars.map((v) => {
                                                const vAvail = (Number(v.stock_qty) || 0) - (Number(v.reserved_qty) || 0);
                                                return (
                                                    <span key={v.id} className={`inv-var-chip ${vAvail <= 0 ? 'is-out' : ''}`}>
                                                        <span>{v.name}</span>
                                                        <b className="sn-num">{toLocaleDigits(vAvail)}</b>
                                                    </span>
                                                );
                                            })}
                                        </div>
                                    )}

                                    {margin.marginPct !== null && (
                                        <div className="flex items-center justify-between text-xs pt-2 border-t" style={{ borderColor: 'var(--line)' }}>
                                            <span style={{ color: 'var(--mut)' }}>{t('Gross Margin')}</span>
                                            <b className="sn-num" style={{ color: margin.marginPct >= 15 ? 'var(--ok)' : 'var(--warn)' }}>
                                                {fmt(margin.profit)} ({toLocaleDigits(margin.marginPct)}%)
                                            </b>
                                        </div>
                                    )}
                                </div>

                                <div className="ord-mcard-foot">
                                    <div className="flex items-center gap-2">
                                        <span className="text-xs font-semibold" style={{ color: 'var(--mut)' }}>{t('Active')}</span>
                                        {canEdit ? (
                                            <Switch checked={!!p.is_active} label={t('Active')} onClick={() => toggle(p, 'is_active')} />
                                        ) : (
                                            <span className={`sn-badge ${p.is_active ? 'ok' : 'bad'}`}>{p.is_active ? t('ON') : t('OFF')}</span>
                                        )}
                                    </div>
                                    <div className="flex items-center gap-1.5">
                                        <button type="button" className="sn-btn sm" onClick={() => setBarcodeFor(p)}>
                                            <QrCode size={12} aria-hidden="true" />
                                            <span>{t('Barcode')}</span>
                                        </button>
                                        {canEdit && (
                                            <button type="button" className="sn-btn sm" onClick={() => setEditFor(p)}>
                                                {t('Edit')}
                                            </button>
                                        )}
                                    </div>
                                </div>
                            </div>
                        );
                    })}
                </div>
            </>
        );
    };

    return (
        <AppLayout title={t('Products')}>
            <Head title={t('Products')} />
            <div className="dlv-page inv-page">
                <PageHeader
                    title={t('Products')}
                    subtitle={t('Manage your product catalog, combos, variations, and real weighted cost inventory')}
                    action={(
                        <>
                            {canEdit && (
                                <button type="button" className="sn-btn" onClick={() => router.reload({ preserveScroll: true })}>
                                    <RefreshCw size={14} aria-hidden="true" />
                                    <span>{t('Sync Products')}</span>
                                </button>
                            )}
                            {(canEdit || canExport) && (
                                <button type="button" className="sn-btn" onClick={() => setIoOpen(true)}>
                                    <Upload size={14} aria-hidden="true" />
                                    <span>{t('Import / Export')}</span>
                                </button>
                            )}
                            <ModuleSettingsShortcut href="/settings?group=business" label="Inventory Settings" className="sn-btn" />
                            {canEdit && (
                                <Link href="/purchases/create" className="sn-btn">
                                    <span>{t('Buy from Supplier')}</span>
                                </Link>
                            )}
                            {canEdit && (
                                <Link href="/inventory/products/create" className="sn-btn sn-btn-pri">
                                    <Plus size={14} aria-hidden="true" />
                                    <span>{t('Add Product')}</span>
                                </Link>
                            )}
                        </>
                    )}
                />

                {/* Unmistakable Out-of-Stock / Low-Stock Alert Strip */}
                {(outCount > 0 || lowCount > 0) && (
                    <div className={`dlv-alert ${outCount > 0 ? 'is-bad' : 'is-warn'}`}>
                        <div className="flex items-center gap-2.5 flex-wrap">
                            {outCount > 0 ? <XOctagon size={17} aria-hidden="true" /> : <AlertTriangle size={17} aria-hidden="true" />}
                            <span>
                                {outCount > 0 && (
                                    <>
                                        <b>{toLocaleDigits(outCount)}</b> {t('products are at 0 stock (Out of Stock)')}
                                        {lowCount > 0 ? ' · ' : ''}
                                    </>
                                )}
                                {lowCount > 0 && (
                                    <>
                                        <b>{toLocaleDigits(lowCount)}</b> {t('products are Low Stock')}
                                    </>
                                )}
                            </span>
                        </div>
                        <div className="flex items-center gap-2">
                            {outCount > 0 && (
                                <button
                                    type="button"
                                    className="sn-btn sm"
                                    onClick={() => { setTab('Products'); setStockFilter(stockFilter === 'out' ? 'all' : 'out'); }}
                                >
                                    {stockFilter === 'out' ? t('Show All') : t('Show Stock 0')}
                                </button>
                            )}
                            <Link href="/purchases/create" className="sn-btn sm pri">
                                {t('Restock Purchase')}
                            </Link>
                        </div>
                    </div>
                )}

                <Tabs
                    items={TABS.map((name) => ({
                        key: name,
                        label: t(name),
                        count: name === 'Products'
                            ? allRows.length
                            : name === 'Inactive Products'
                                ? inactive.length
                                : name === 'Combo Products'
                                    ? combos.length
                                    : name === 'Wraps'
                                        ? wraps.length
                                        : name === 'Categories & Brands'
                                            ? categories.length + brands.length
                                            : undefined,
                    }))}
                    active={tab}
                    onChange={setTab}
                />

                {tab === 'Products' && (
                    <div className="space-y-4">
                        <div className="dlv-kpi-grid">
                            <StatCard label={t('Products')} value={fmtInt(summary.products || 0)} tone="plum" />
                            <StatCard
                                label={t('Total Stock')}
                                value={fmtInt(summary.total_stock || 0)}
                                sub={outCount > 0 ? `${toLocaleDigits(outCount)} ${t('out of stock')}` : t('Units on hand')}
                                tone={outCount > 0 ? 'bad' : 'ok'}
                            />
                            <StatCard label={t('Sell Value')} value={fmt(summary.sell_value || 0)} tone="ok" />
                            <StatCard label={t('Cost Value')} value={fmt(summary.cost_value || 0)} sub={t('Weighted Avg Basis')} tone="warn" />
                        </div>

                        <div className="ord-toolbar">
                            <form className="flex flex-wrap items-center gap-2 flex-1" onSubmit={doSearch}>
                                <div className="ord-search-wrap">
                                    <Search size={15} className="ord-search-ic" aria-hidden="true" />
                                    <input
                                        aria-label={t('Search products')}
                                        className="sn-input ord-search-inp"
                                        placeholder={t('Search by product name, SKU or barcode...')}
                                        value={search}
                                        onChange={(e) => setSearch(e.target.value)}
                                    />
                                </div>
                                <select
                                    className="sn-select"
                                    style={{ maxWidth: 200 }}
                                    value={catFilter}
                                    onChange={(e) => setCatFilter(e.target.value)}
                                    aria-label={t('Category')}
                                >
                                    <option value="">{t('All categories')}</option>
                                    {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                                </select>
                                <div className="flex items-center gap-1.5 flex-wrap">
                                    {[
                                        ['all', t('All')],
                                        ['out', `${t('Out of Stock')} (${toLocaleDigits(outCount)})`],
                                        ['low', `${t('Low Stock')} (${toLocaleDigits(lowCount)})`],
                                    ].map(([k, lbl]) => (
                                        <button
                                            key={k}
                                            type="button"
                                            className={`sn-btn sm ${stockFilter === k ? 'pri' : ''}`}
                                            onClick={() => setStockFilter(k)}
                                        >
                                            {lbl}
                                        </button>
                                    ))}
                                </div>
                                <button type="submit" className="sn-btn">{t('Filter')}</button>
                                {(search || stockFilter !== 'all' || catFilter) && (
                                    <button
                                        type="button"
                                        className="sn-btn"
                                        onClick={() => {
                                            setSearch('');
                                            setStockFilter('all');
                                            setCatFilter('');
                                            router.get('/inventory/products', {}, { preserveState: true });
                                        }}
                                    >
                                        {t('Clear')}
                                    </button>
                                )}
                            </form>
                        </div>

                        {renderCatalogTable(shownRows, t('No products found'), t('Try clearing your search or add a new product to start tracking stock.'))}

                        <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
                            <span className="sn-num" style={{ color: 'var(--mut)' }}>
                                {toLocaleDigits(products.from || 0)} – {toLocaleDigits(products.to || 0)} / {toLocaleDigits(products.total || 0)}
                            </span>
                            <div className="flex gap-1">
                                {(products.links || []).map((l, i) => (
                                    <button
                                        key={i}
                                        type="button"
                                        disabled={!l.url}
                                        onClick={() => l.url && router.get(l.url, {}, { preserveState: true })}
                                        className={`sn-page-btn ${l.active ? 'act' : ''}`}
                                    >
                                        {String(l.label || '').replace(/&laquo;/g, '«').replace(/&raquo;/g, '»').replace(/<[^>]*>/g, '')}
                                    </button>
                                ))}
                            </div>
                        </div>
                    </div>
                )}

                {tab === 'Inactive Products' && renderCatalogTable(inactive, t('No inactive products'), t('Deactivated products will appear here if you pause storefront listings.'))}

                {tab === 'Combo Products' && (
                    combos.length === 0 ? (
                        <div className="sn-card p-6">
                            <EmptyState
                                icon={Package}
                                title={t('No combo products yet')}
                                description={t('Set a product type to Combo when creating or editing.')}
                            />
                        </div>
                    ) : (
                        <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                            {combos.map((c) => (
                                <div key={c.id} className="sn-card p-4 space-y-3">
                                    <div className="flex items-start justify-between gap-2">
                                        <div>
                                            <div className="font-bold text-sm" style={{ color: 'var(--ink)' }}>{c.name}</div>
                                            <div className="inv-mono text-xs" style={{ color: 'var(--mut)' }}>{c.sku} · {fmt(c.price)}</div>
                                        </div>
                                        <StockBadge item={{ stock_qty: c.available, available: c.available, alert_qty: 5 }} compact />
                                    </div>
                                    <div className="text-xs" style={{ color: 'var(--mut)' }}>
                                        {t('Available')}: <b style={{ color: 'var(--ink)' }}>{toLocaleDigits(c.available)}</b> {t('combos can be made from the parts in stock')}
                                    </div>
                                    <div className="rounded-lg border p-2.5 space-y-1.5 text-xs" style={{ borderColor: 'var(--line)', background: 'var(--track-bg)' }}>
                                        {c.components.map((comp, i) => (
                                            <div key={i} className="flex justify-between gap-2">
                                                <span className="font-semibold">{nameOf(comp.product_id)}</span>
                                                <span className="sn-num font-bold">× {toLocaleDigits(comp.qty)}</span>
                                            </div>
                                        ))}
                                        {c.components.length === 0 && <div style={{ color: 'var(--mut)' }}>{t('No components yet')}</div>}
                                    </div>
                                </div>
                            ))}
                        </div>
                    )
                )}

                {tab === 'Wraps' && renderCatalogTable(wraps, t('No wraps yet'), t('Add gift wrap or packaging items with type Wrap to track wrapping stock.'))}

                {tab === 'Variations' && <Variations allRows={allRows} variants={variants} canEdit={canEdit} canDelete={canDelete} onBarcode={(p) => setBarcodeFor(p)} />}

                {tab === 'Categories & Brands' && <Taxonomy categories={categories} brands={brands} canEdit={canEdit} canDelete={canDelete} />}
            </div>

            {menu && createPortal((
                <div
                    data-row-menu
                    className="fixed z-50 w-48 rounded-xl border p-1.5 shadow-lg text-sm"
                    style={{ right: menu.right, top: menu.top, bottom: menu.bottom, background: 'var(--card)', borderColor: 'var(--line)', color: 'var(--ink)' }}
                >
                    {canEdit && (
                        <button type="button" className="block w-full rounded-lg px-2.5 py-2 text-left font-medium hover:bg-black/5 cursor-pointer" onClick={() => { setEditFor(menu.p); setMenu(null); }}>
                            {t('Edit')}
                        </button>
                    )}
                    {canEdit && (
                        <button type="button" className="block w-full rounded-lg px-2.5 py-2 text-left font-medium hover:bg-black/5 cursor-pointer" onClick={() => { router.post(`/inventory/products/${menu.p.id}/copy`, {}, { preserveScroll: true }); setMenu(null); }}>
                            {t('Copy')}
                        </button>
                    )}
                    {canEdit && (
                        <button type="button" className="block w-full rounded-lg px-2.5 py-2 text-left font-medium hover:bg-black/5 cursor-pointer" onClick={() => { setTab('Variations'); setMenu(null); }}>
                            {t('Variant')}
                        </button>
                    )}
                    <button type="button" className="block w-full rounded-lg px-2.5 py-2 text-left font-medium hover:bg-black/5 cursor-pointer" onClick={() => { const id = menu.p.id; setMenu(null); router.visit(`/inventory/products/${id}/purchase-history`); }}>
                        {t('Purchase History')}
                    </button>
                    <button type="button" className="block w-full rounded-lg px-2.5 py-2 text-left font-medium hover:bg-black/5 cursor-pointer" onClick={() => { setBarcodeFor(menu.p); setMenu(null); }}>
                        {t('Print Barcode Labels')}
                    </button>
                    {canDelete && (
                        <button
                            type="button"
                            className="block w-full rounded-lg px-2.5 py-2 text-left font-semibold cursor-pointer"
                            style={{ color: 'var(--bad)' }}
                            onClick={async () => {
                                const p = menu.p;
                                setMenu(null);
                                if (await confirmDialog(t('Delete this product?'))) {
                                    router.delete(`/inventory/products/${p.id}`, { preserveScroll: true });
                                }
                            }}
                        >
                            {t('Delete')}
                        </button>
                    )}
                </div>
            ), document.body)}

            {editFor && (
                <EditModal
                    product={editFor}
                    categories={categories}
                    brands={brands}
                    suppliers={suppliers}
                    allProducts={allProducts}
                    productVariants={variants[editFor.id] || []}
                    initialComponents={(combos.find((c) => c.id === editFor.id) || {}).components || []}
                    close={() => setEditFor(null)}
                />
            )}
            {adjustFor && <AdjustModal product={adjustFor} close={() => setAdjustFor(null)} />}
            {barcodeFor && (
                <BarcodeModal
                    product={barcodeFor}
                    variants={variants[barcodeFor.id] || []}
                    close={() => setBarcodeFor(null)}
                />
            )}
            {ioOpen && <ImportExportModal close={() => setIoOpen(false)} canEdit={canEdit} canExport={canExport} />}
        </AppLayout>
    );
}

function VariantRow({ v, canEdit = true, canDelete = true }) {
    const [editing, setEditing] = useState(false);
    const [name, setName] = useState(v.name);
    const [price, setPrice] = useState(v.price ?? '');
    const [delta, setDelta] = useState('');
    const open = () => { setName(v.name); setPrice(v.price ?? ''); setDelta(''); setEditing(true); };
    const save = () => {
        const d = parseInt(delta, 10);
        router.patch(`/inventory/variants/${v.id}`, {
            name: name.trim() || v.name,
            sku: v.sku || null,
            price: price === '' ? null : price,
            cost: v.cost ?? null,
            stock_delta: Number.isNaN(d) ? 0 : d,
            reason: 'Manual Adjustment',
        }, { preserveScroll: true, onSuccess: () => setEditing(false) });
    };
    const avail = (Number(v.stock_qty) || 0) - (Number(v.reserved_qty) || 0);

    return (
        <div className="border-t pt-2.5" style={{ borderColor: 'var(--line)' }}>
            <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
                <div className="flex items-center gap-2 flex-wrap">
                    <span className="font-semibold" style={{ color: 'var(--ink)' }}>{v.name}</span>
                    {v.sku && <span className="inv-mono text-xs" style={{ color: 'var(--mut)' }}>{v.sku}</span>}
                </div>
                <div className="flex items-center gap-3 flex-wrap">
                    <StockBadge item={{ stock_qty: v.stock_qty, reserved_qty: v.reserved_qty, available: avail, alert_qty: 5 }} compact />
                    {v.price && <b className="sn-num">{fmt(v.price)}</b>}
                    <span className="flex items-center gap-2">
                        {canEdit && (
                            <button type="button" className="text-xs font-bold cursor-pointer" style={{ color: 'var(--sn-acc)', background: 'none', border: 'none', padding: 0 }} onClick={open}>
                                {t('Edit')}
                            </button>
                        )}
                        {canDelete && (
                            <button type="button" className="text-xs font-semibold cursor-pointer" style={{ color: 'var(--bad)', background: 'none', border: 'none', padding: 0 }} onClick={() => router.delete(`/inventory/variants/${v.id}`, { preserveScroll: true })}>
                                {t('Delete')}
                            </button>
                        )}
                    </span>
                </div>
            </div>
            {editing && canEdit && (
                <div className="mt-2.5 space-y-2 rounded-lg border p-3" style={{ borderColor: 'var(--line)', background: 'var(--track-bg)' }}>
                    <div className="flex flex-wrap gap-2">
                        <input className="sn-input flex-1 min-w-[160px]" placeholder={t('e.g. Size: L / Color: Red')} value={name} onChange={(e) => setName(e.target.value)} />
                        <input className="sn-input w-28 sn-num" type="number" placeholder={t('Price')} value={price} onChange={(e) => setPrice(e.target.value)} />
                        <input className="sn-input w-28 sn-num" type="number" placeholder="+5 / -3" value={delta} onChange={(e) => setDelta(e.target.value)} />
                        <button type="button" className="sn-btn sn-btn-pri" onClick={save}>{t('Save')}</button>
                        <button type="button" className="sn-btn" onClick={() => setEditing(false)}>{t('Cancel')}</button>
                    </div>
                    <div className="text-xs" style={{ color: 'var(--mut)' }}>{t('Use + for stock in, − for stock out. Every adjustment is written to the Stock Ledger.')}</div>
                </div>
            )}
        </div>
    );
}

function Variations({ allRows, variants, canEdit = true, canDelete = true, onBarcode }) {
    const [formFor, setFormFor] = useState(null);
    const [vname, setVname] = useState('');
    const [vprice, setVprice] = useState('');
    const [vstock, setVstock] = useState(0);

    if (allRows.length === 0) {
        return (
            <div className="sn-card p-6">
                <EmptyState icon={Tag} title={t('No products yet')} description={t('Add a product first to manage size and color variants.')} />
            </div>
        );
    }

    return (
        <div className="space-y-3">
            {allRows.map((p) => (
                <div key={p.id} className="sn-card p-4 space-y-2.5">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div className="flex items-center gap-2.5">
                            <ProductThumb src={p.image} alt={p.name} size={34} />
                            <div>
                                <div className="font-bold text-sm" style={{ color: 'var(--ink)' }}>{p.name}</div>
                                <div className="inv-mono text-xs" style={{ color: 'var(--mut)' }}>{p.sku}</div>
                            </div>
                        </div>
                        <div className="flex items-center gap-2">
                            <button type="button" className="sn-btn sm" onClick={() => onBarcode(p)}>
                                <QrCode size={12} aria-hidden="true" />
                                <span>{t('Barcode')}</span>
                            </button>
                            {canEdit && (
                                <button type="button" className="sn-btn sm pri" onClick={() => setFormFor(formFor === p.id ? null : p.id)}>
                                    <Plus size={12} aria-hidden="true" />
                                    <span>{t('Add Variant')}</span>
                                </button>
                            )}
                        </div>
                    </div>
                    {(variants[p.id] || []).map((v) => (
                        <VariantRow key={v.id} v={v} canEdit={canEdit} canDelete={canDelete} />
                    ))}
                    {(variants[p.id] || []).length === 0 && (
                        <div className="text-xs pt-1" style={{ color: 'var(--mut)' }}>{t('No variants')}</div>
                    )}
                    {formFor === p.id && canEdit && (
                        <div className="flex flex-wrap gap-2 border-t pt-3" style={{ borderColor: 'var(--line)' }}>
                            <input className="sn-input flex-1 min-w-[160px]" placeholder={t('e.g. Size: L / Color: Red')} value={vname} onChange={(e) => setVname(e.target.value)} />
                            <input className="sn-input w-28 sn-num" type="number" placeholder={t('Price')} value={vprice} onChange={(e) => setVprice(e.target.value)} />
                            <input className="sn-input w-24 sn-num" type="number" placeholder={t('Stock')} value={vstock} onChange={(e) => setVstock(e.target.value)} />
                            <button
                                type="button"
                                className="sn-btn sn-btn-pri"
                                onClick={() => {
                                    if (vname.trim()) {
                                        router.post(`/inventory/products/${p.id}/variants`, { name: vname.trim(), price: vprice || null, stock_qty: vstock }, { preserveScroll: true });
                                        setVname('');
                                        setVprice('');
                                        setVstock(0);
                                    }
                                }}
                            >
                                {t('Add')}
                            </button>
                        </div>
                    )}
                </div>
            ))}
        </div>
    );
}

function Taxonomy({ categories, brands, canEdit = true, canDelete = true }) {
    const [cat, setCat] = useState('');
    const [brand, setBrand] = useState('');

    return (
        <div className="grid gap-4 sm:grid-cols-2">
            <div className="sn-card p-4 space-y-3">
                <div className="font-bold text-sm" style={{ color: 'var(--ink)' }}>
                    {t('Categories')} ({toLocaleDigits(categories.length)})
                </div>
                {categories.length === 0 && <div className="text-xs" style={{ color: 'var(--mut)' }}>{t('No categories yet')}</div>}
                {categories.map((c) => (
                    <div key={c.id} className="flex items-center justify-between text-sm border-t pt-2.5" style={{ borderColor: 'var(--line)' }}>
                        <span className="font-medium">{c.name}</span>
                        {canDelete && (
                            <button
                                type="button"
                                className="text-xs font-semibold cursor-pointer"
                                style={{ color: 'var(--bad)', background: 'none', border: 'none', padding: 0 }}
                                onClick={async () => {
                                    if (await confirmDialog(t('Delete this category?'))) {
                                        router.delete(`/inventory/categories/${c.id}`, { preserveScroll: true });
                                    }
                                }}
                            >
                                {t('Delete')}
                            </button>
                        )}
                    </div>
                ))}
                {canEdit && (
                    <div className="flex gap-2 pt-2 border-t" style={{ borderColor: 'var(--line)' }}>
                        <input className="sn-input flex-1" placeholder={t('New category')} value={cat} onChange={(e) => setCat(e.target.value)} />
                        <button
                            type="button"
                            className="sn-btn sn-btn-pri"
                            onClick={() => {
                                if (cat.trim()) {
                                    router.post('/inventory/categories', { name: cat.trim() }, { preserveScroll: true });
                                    setCat('');
                                }
                            }}
                        >
                            {t('Add')}
                        </button>
                    </div>
                )}
            </div>

            <div className="sn-card p-4 space-y-3">
                <div className="font-bold text-sm" style={{ color: 'var(--ink)' }}>
                    {t('Brands')} ({toLocaleDigits(brands.length)})
                </div>
                {brands.length === 0 && <div className="text-xs" style={{ color: 'var(--mut)' }}>{t('No brands yet')}</div>}
                {brands.map((b) => (
                    <div key={b.id} className="flex items-center justify-between text-sm border-t pt-2.5" style={{ borderColor: 'var(--line)' }}>
                        <span className="font-medium">{b.name}</span>
                        {canDelete && (
                            <button
                                type="button"
                                className="text-xs font-semibold cursor-pointer"
                                style={{ color: 'var(--bad)', background: 'none', border: 'none', padding: 0 }}
                                onClick={async () => {
                                    if (await confirmDialog(t('Delete this brand?'))) {
                                        router.delete(`/inventory/brands/${b.id}`, { preserveScroll: true });
                                    }
                                }}
                            >
                                {t('Delete')}
                            </button>
                        )}
                    </div>
                ))}
                {canEdit && (
                    <div className="flex gap-2 pt-2 border-t" style={{ borderColor: 'var(--line)' }}>
                        <input className="sn-input flex-1" placeholder={t('New brand')} value={brand} onChange={(e) => setBrand(e.target.value)} />
                        <button
                            type="button"
                            className="sn-btn sn-btn-pri"
                            onClick={() => {
                                if (brand.trim()) {
                                    router.post('/inventory/brands', { name: brand.trim() }, { preserveScroll: true });
                                    setBrand('');
                                }
                            }}
                        >
                            {t('Add')}
                        </button>
                    </div>
                )}
            </div>
        </div>
    );
}

function VariantPriceRow({ v }) {
    const [price, setPrice] = useState(v.price ?? '');
    const dirty = String(price) !== String(v.price ?? '');
    const save = () => router.patch(`/inventory/variants/${v.id}`, {
        name: v.name, sku: v.sku || null, price: price === '' ? null : price, cost: v.cost ?? null,
    }, { preserveScroll: true });

    return (
        <div className="flex items-center gap-2 text-sm">
            <span className="flex-1">
                {v.name} <span style={{ color: 'var(--mut)' }}>· {t('Stock')}: {toLocaleDigits(v.stock_qty)}</span>
            </span>
            <input className="sn-input w-28 sn-num" type="number" placeholder={t('Price')} value={price} onChange={(e) => setPrice(e.target.value)} />
            <button type="button" className="sn-btn sm" disabled={!dirty} onClick={save}>{t('Save')}</button>
        </div>
    );
}

function EditModal({ product, categories, brands, suppliers = [], close, allProducts = [], initialComponents = [], productVariants = [] }) {
    const { data, setData, post, processing, errors } = useForm({
        _method: 'PATCH',
        name: product.name, sku: product.sku, barcode: product.barcode || '', price: product.price, cost: product.cost || '',
        original_price: product.original_price || '', offer_price: product.offer_price || '', offer_starts_at: product.offer_starts_at || '', offer_ends_at: product.offer_ends_at || '', aliases: product.aliases || '', max_discount_pct: product.max_discount_pct ?? '', stock_qty: product.stock_qty, alert_qty: product.alert_qty,
        manage_stock: product.manage_stock, featured: product.featured, is_active: product.is_active,
        type: product.type, category_id: product.category_id || '', brand_id: product.brand_id || '', supplier_id: product.supplier_id || '',
        weight: product.weight || '', weight_unit: product.weight_unit || 'kg',
        short_description: product.short_description || '', long_description: product.long_description || '',
        ai_specs: product.ai_specs || { fabric: '', width: '', yards: '', color_fastness: '', colors: '', designs: '' },
        sale_type: product.sale_type || 'single', unit_label: product.unit_label || 'পিস',
        units_per_pack: product.units_per_pack ?? 1, min_order_qty: product.min_order_qty ?? 1,
        qty_step: product.qty_step ?? 1, stock_unit_mode: product.stock_unit_mode || 'pack',
        allow_mix_variants: Boolean(product.allow_mix_variants), ai_pack_meta: product.ai_pack_meta || null, confirm_ai_pack: false,
        shipping_note: product.shipping_note || '', admin_note: product.admin_note || '',
        warranty_policy: product.warranty_policy || '', warranty_coverage: product.warranty_coverage || '',
        gallery: product.gallery || [], gallery_files: [], image: null, remove_image: false,
        components: initialComponents.map((c) => ({ product_id: c.product_id, qty: c.qty })), components_present: 1,
    });
    const submit = (e) => {
        e.preventDefault();
        post(`/inventory/products/${product.id}`, { forceFormData: true, onSuccess: close });
    };

    return (
        <div className="overlay" onClick={close}>
            <div className="modal sn-modal" style={{ maxWidth: 980, width: '94vw', maxHeight: '92vh', padding: 0 }} onClick={(e) => e.stopPropagation()}>
                <div className="sn-modal-head">
                    <div>
                        <h3 className="sn-modal-title">{t('Edit Product')}</h3>
                        <div className="sn-modal-sub">{product.name} ({product.sku})</div>
                    </div>
                    <button type="button" className="sn-icon-btn" onClick={close} aria-label={t('Close')}>
                        <X size={16} aria-hidden="true" />
                    </button>
                </div>
                <form onSubmit={submit} className="sn-modal-body space-y-4">
                    {Object.keys(errors).length > 0 && (
                        <div className="dlv-alert is-bad">{Object.values(errors)[0]}</div>
                    )}
                    <ProductFields
                        data={data}
                        setData={setData}
                        categories={categories}
                        brands={brands}
                        suppliers={suppliers}
                        forEdit
                        readiness={{ score: product.ai_score, missing: product.ai_missing }}
                        allProducts={allProducts}
                        components={data.components}
                        setComponents={(v) => setData('components', v)}
                        selfId={product.id}
                        currentImage={product.image}
                    />
                    {productVariants.length > 0 && (
                        <div className="sn-card p-4 space-y-2.5">
                            <div className="font-bold text-sm">{t('Variants')}</div>
                            {productVariants.map((v) => <VariantPriceRow key={v.id} v={v} />)}
                            <div className="text-xs" style={{ color: 'var(--mut)' }}>{t('To correct a variant stock, use the Variations tab - stock changes are written to the Stock Ledger.')}</div>
                        </div>
                    )}
                    <div className="flex items-center justify-end gap-2 pt-2">
                        <button type="button" className="sn-btn" onClick={close}>{t('Cancel')}</button>
                        <button type="submit" className="sn-btn sn-btn-pri" disabled={processing}>
                            <CheckCircle2 size={14} aria-hidden="true" />
                            <span>{t('Save Changes')}</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    );
}

function ImportExportModal({ close, canEdit = true, canExport = true }) {
    const { data, setData, post, processing, errors } = useForm({ file: null });
    const submit = (e) => {
        e.preventDefault();
        post('/inventory/products/import', { forceFormData: true, onSuccess: close });
    };

    return (
        <div className="overlay" onClick={close}>
            <div className="modal sn-modal" style={{ maxWidth: 560, width: '94vw', padding: 0 }} onClick={(e) => e.stopPropagation()}>
                <div className="sn-modal-head">
                    <h3 className="sn-modal-title">{t('Import / Export')}</h3>
                    <button type="button" className="sn-icon-btn" onClick={close} aria-label={t('Close')}>
                        <X size={16} aria-hidden="true" />
                    </button>
                </div>
                <div className="sn-modal-body space-y-5">
                    {canEdit && (
                        <form onSubmit={submit} className="space-y-3">
                            <div className="font-bold text-sm">{t('Import products')}</div>
                            <input type="file" accept=".xlsx,.xls,.csv" className="sn-input" onChange={(e) => setData('file', e.target.files[0] || null)} />
                            {errors.file && <div className="text-sm" style={{ color: 'var(--bad)' }}>{errors.file}</div>}
                            <div className="text-xs leading-relaxed" style={{ color: 'var(--mut)' }}>
                                {t('Name your product photos by SKU (like SP-001.jpg) and upload them all at once to the import-images folder on your server. Then either paste the photo link in the sheet, or leave it blank - the photo is matched by SKU on its own. Extra photos: SP-001_1.jpg, SP-001_2.jpg.')}
                            </div>
                            <button type="submit" className="sn-btn sn-btn-pri" disabled={processing || !data.file}>
                                <Upload size={14} aria-hidden="true" />
                                <span>{t('Import')}</span>
                            </button>
                        </form>
                    )}
                    {canExport && (
                        <div className="border-t pt-4 space-y-2.5" style={{ borderColor: 'var(--line)' }}>
                            <div className="font-bold text-sm">{t('Export & template')}</div>
                            <div className="flex flex-wrap gap-2">
                                <a className="sn-btn" href="/inventory/products/export?format=xlsx">
                                    <Download size={13} aria-hidden="true" />
                                    <span>{t('Export Excel')}</span>
                                </a>
                                <a className="sn-btn" href="/inventory/products/export?format=csv">
                                    <Download size={13} aria-hidden="true" />
                                    <span>{t('Export CSV')}</span>
                                </a>
                                <a className="sn-btn" href="/inventory/products/template">
                                    <Download size={13} aria-hidden="true" />
                                    <span>{t('Download template')}</span>
                                </a>
                            </div>
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}

function AdjustModal({ product, close }) {
    const [delta, setDelta] = useState('');
    const [reason, setReason] = useState('Manual Adjustment');
    const [note, setNote] = useState('');
    const dNum = parseInt(delta, 10);
    const afterStock = Number.isNaN(dNum) ? (product.stock_qty || 0) : Math.max(0, (product.stock_qty || 0) + dNum);

    const submit = () => {
        if (!dNum) return;
        router.post(`/inventory/products/${product.id}/adjust`, { delta: dNum, reason, note }, { preserveScroll: true, onSuccess: close });
    };

    return (
        <div className="overlay" onClick={close}>
            <div className="modal sn-modal" style={{ maxWidth: 460, width: '92vw', padding: 0 }} onClick={(e) => e.stopPropagation()}>
                <div className="sn-modal-head">
                    <div className="flex items-center gap-2">
                        <span className="inv-modal-ic"><ArrowUpDown size={16} aria-hidden="true" /></span>
                        <div>
                            <h3 className="sn-modal-title">{t('Adjust Stock')}</h3>
                            <div className="sn-modal-sub">{product.name}</div>
                        </div>
                    </div>
                    <button type="button" className="sn-icon-btn" onClick={close} aria-label={t('Close')}>
                        <X size={16} aria-hidden="true" />
                    </button>
                </div>
                <div className="sn-modal-body space-y-3">
                    <div className="rounded-lg border p-3 flex items-center justify-between text-xs" style={{ borderColor: 'var(--line)', background: 'var(--track-bg)' }}>
                        <span>{t('Current stock')}: <b className="sn-num text-sm">{toLocaleDigits(product.stock_qty)}</b></span>
                        <span>{t('After adjustment')}: <b className="sn-num text-sm" style={{ color: afterStock === 0 ? 'var(--bad)' : 'var(--ok)' }}>{toLocaleDigits(afterStock)}</b></span>
                    </div>
                    <div className="text-xs" style={{ color: 'var(--mut)' }}>{t('Use + for stock in, − for stock out. Every adjustment is written to the Stock Ledger.')}</div>
                    <div className="inv-field">
                        <label className="inv-label">{t('Quantity Change')}</label>
                        <input className="sn-input sn-num" type="number" placeholder="+10 / -5" value={delta} onChange={(e) => setDelta(e.target.value)} />
                    </div>
                    <div className="inv-field">
                        <label className="inv-label">{t('Reason')}</label>
                        <input className="sn-input" placeholder={t('Reason')} value={reason} onChange={(e) => setReason(e.target.value)} />
                    </div>
                    <div className="inv-field">
                        <label className="inv-label">{t('Note')}</label>
                        <input className="sn-input" placeholder={t('Note')} value={note} onChange={(e) => setNote(e.target.value)} />
                    </div>
                </div>
                <div className="sn-modal-foot">
                    <button type="button" className="sn-btn" onClick={close}>{t('Cancel')}</button>
                    <button type="button" className="sn-btn sn-btn-pri" disabled={!dNum} onClick={submit}>{t('Save Adjustment')}</button>
                </div>
            </div>
        </div>
    );
}
