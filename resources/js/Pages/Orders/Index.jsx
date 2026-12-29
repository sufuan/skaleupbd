import { useEffect, useMemo, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import {
    Archive,
    ArchiveRestore,
    ArrowRight,
    ChevronLeft,
    ChevronRight,
    Download,
    Filter,
    MessageCircle,
    Package,
    Phone,
    Plus,
    RefreshCw,
    RotateCcw,
    Search,
    Send,
    Settings,
    ShoppingBag,
    Trash2,
    Truck,
    X,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { EmptyState, PageHeader } from '@/Components/UI/DesignSystem';
import CallPanel from '@/Components/CallPanel';
import ModuleSettingsShortcut from '@/Components/ModuleSettingsShortcut';
import SendCourierModal from '@/Components/SendCourierModal';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { CopyButton, StatusPill, SuccessCell, fmt, fmtInt } from './ui';
import {
    CLEAN_ORDER_STATUSES,
    ORDER_STATUS_TABS,
    formatWaUrl,
    getOrderActionRules,
    getSendCourierState,
} from './orderHelpers';

const PBX_CHIPS = [
    { key: 'not_called', label: 'Not Called' },
    { key: 'tried_1', label: 'Tried 1x' },
    { key: 'tried_2', label: 'Tried 2x' },
    { key: 'tried_3p', label: 'Tried 3+' },
    { key: 'talked', label: 'Talked' },
];

const ALL_STATUS_OPTIONS = CLEAN_ORDER_STATUSES;

const BULK_STATUS_OPTIONS = CLEAN_ORDER_STATUSES;

function autoCallInfo(val) {
    const raw = String(val || '').trim();
    const s = raw.toLowerCase();
    if (!s || s === 'off' || s === 'none' || s === '-') {
        return { label: '—', tone: '' };
    }
    if (s === 'verified' || s.includes('confirm') || s.includes('answer')) {
        return { label: 'Verified', tone: 'is-ok' };
    }
    if (s === 'calling') return { label: 'Calling', tone: 'is-warn' };
    if (s === 'queued') return { label: 'Queued', tone: 'is-warn' };
    if (s === 'tagged') return { label: 'Tagged', tone: 'is-warn' };
    if (s === 'no_answer' || s === 'no answer') return { label: 'No Answer', tone: 'is-bad' };
    if (s.includes('fail') || s.includes('wrong') || s.includes('cancel')) return { label: raw, tone: 'is-bad' };
    return { label: raw, tone: 'is-warn' };
}

function pbxSummary(row) {
    const count = Number(row?.call_state?.calls ?? row?.pbx_calls ?? 0);
    const outcome = String(row?.call_state?.last_outcome || '').toLowerCase();
    const talked = outcome === 'answered' || outcome === 'talked' || outcome === 'verified';
    const pendingCb = Boolean(row?.call_state?.pending_callback);
    let tone = '';
    if (talked) tone = 'is-ok';
    else if (count >= 3) tone = 'is-bad';
    else if (count > 0) tone = 'is-warn';
    const lastLabel = outcome
        ? outcome.replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase())
        : '';
    return { count, talked, pendingCb, tone, lastLabel };
}

export default function Index({
    orders = [],
    rows = [],
    courierMethods = [],
    unconnectedCouriers = [],
    pbx = {},
    counts = {},
    filters = {},
    filterOptions = {},
    pagination = {},
    pendingCount = 0,
}) {
    const [search, setSearch] = useState(filters.search || '');
    const [tab, setTab] = useState(filters.status || 'All');
    const [callFilter, setCallFilter] = useState(filters.call || '');
    const [perPage, setPerPage] = useState(Number(filters.per_page || 20));
    const [selected, setSelected] = useState([]);
    const [bulkStatus, setBulkStatus] = useState('');
    const [filterOpen, setFilterOpen] = useState(false);
    const [adv, setAdv] = useState({
        from: filters.from || '',
        to: filters.to || '',
        source: filters.source || '',
        processed_by: filters.processed_by || '',
        product_code: filters.product_code || '',
        tag: filters.tag || '',
    });

    const [delTarget, setDelTarget] = useState(null);
    const [delReason, setDelReason] = useState('');
    const [delBusy, setDelBusy] = useState(false);
    const [sendTarget, setSendTarget] = useState(null);
    const [callTarget, setCallTarget] = useState(null);

    useEffect(() => {
        setTab(filters.status || 'All');
        setSearch(filters.search || '');
        setCallFilter(filters.call || '');
    }, [filters.status, filters.search, filters.call]);

    const sourceList = useMemo(() => {
        const list = Array.isArray(filterOptions?.sources) ? filterOptions.sources : [];
        const seen = new Set();
        return list.filter((s) => {
            const key = String(s?.code || s?.label || s || '');
            if (!key || seen.has(key)) return false;
            seen.add(key);
            return true;
        });
    }, [filterOptions]);

    const staffList = useMemo(
        () => (Array.isArray(filterOptions?.staff) ? filterOptions.staff : []),
        [filterOptions],
    );

    // Client-side instant preview filter so preview works seamlessly alongside server filtering
    const displayedRows = useMemo(() => {
        const list = Array.isArray(rows) ? rows : [];
        return list.filter((r) => {
            if (tab === 'Archived') return Boolean(r.archived);
            if (tab !== 'All') {
                if (r.archived) return false;
                if (r.status !== tab) return false;
            } else if (r.archived) {
                return false;
            }
            const term = search.trim().toLowerCase();
            if (term) {
                const hay = [r.invoice, r.name, r.phone, r.address, r.tracking_id, r.items_text]
                    .filter(Boolean)
                    .join(' ')
                    .toLowerCase();
                if (!hay.includes(term)) return false;
            }
            if (callFilter) {
                const info = pbxSummary(r);
                if (callFilter === 'not_called' && info.count > 0) return false;
                if (callFilter === 'tried_1' && info.count !== 1) return false;
                if (callFilter === 'tried_2' && info.count !== 2) return false;
                if (callFilter === 'tried_3p' && info.count < 3) return false;
                if (callFilter === 'talked' && !info.talked) return false;
            }
            if (adv.source) {
                const sMatch = String(r.source || '').toLowerCase() === adv.source.toLowerCase() ||
                    String(r.source_label || '').toLowerCase().includes(adv.source.toLowerCase());
                if (!sMatch) return false;
            }
            if (adv.processed_by) {
                if (String(r.processed_by || '').toLowerCase() !== adv.processed_by.toLowerCase()) return false;
            }
            if (adv.product_code) {
                const qCode = adv.product_code.trim().toLowerCase();
                const inItems = Array.isArray(r.items) && r.items.some((i) =>
                    String(i.sku || '').toLowerCase().includes(qCode) || String(i.name || '').toLowerCase().includes(qCode),
                );
                if (!inItems && !String(r.items_text || '').toLowerCase().includes(qCode)) return false;
            }
            if (adv.tag) {
                const qTag = adv.tag.trim().toLowerCase();
                const hasTag = Array.isArray(r.tags) && r.tags.some((tg) => String(tg).toLowerCase().includes(qTag));
                if (!hasTag) return false;
            }
            return true;
        });
    }, [rows, tab, search, callFilter, adv]);

    const activeFilterCount = useMemo(
        () => Object.values(adv).filter((v) => String(v || '').trim() !== '').length,
        [adv],
    );

    const navigate = (patch = {}) => {
        const base = {
            status: tab,
            search,
            per_page: perPage,
            call: callFilter,
            ...adv,
        };
        const merged = { ...base, ...patch };
        const clean = {};
        for (const [k, v] of Object.entries(merged)) {
            if (v !== '' && v !== null && v !== undefined && !(k === 'status' && v === 'All') && !(k === 'page' && v === 1)) {
                clean[k] = v;
            }
        }
        router.get('/orders', clean, { preserveState: true, preserveScroll: true });
    };

    const handleTabClick = (nextTab) => {
        setTab(nextTab);
        setSelected([]);
        navigate({ status: nextTab, page: 1 });
    };

    const handleSearch = (e) => {
        e.preventDefault();
        navigate({ search, page: 1 });
    };

    const handleCallChip = (key) => {
        const next = callFilter === key ? '' : key;
        setCallFilter(next);
        navigate({ call: next, page: 1 });
    };

    const applyAdvancedFilters = (e) => {
        e.preventDefault();
        setFilterOpen(false);
        navigate({ ...adv, page: 1 });
    };

    const resetAllFilters = () => {
        const cleared = { from: '', to: '', source: '', processed_by: '', product_code: '', tag: '' };
        setAdv(cleared);
        setSearch('');
        setCallFilter('');
        setTab('All');
        setFilterOpen(false);
        router.get('/orders', {}, { preserveState: true });
    };

    const allSelected = displayedRows.length > 0 && displayedRows.every((r) => selected.includes(r.id));
    const toggleAll = () => {
        if (allSelected) setSelected([]);
        else setSelected(displayedRows.map((r) => r.id));
    };
    const toggleRow = (id) => {
        setSelected((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]));
    };

    const handleRowStatusChange = (o, nextStatus) => {
        if (!nextStatus || nextStatus === o.status) return;
        router.post('/orders/bulk-status', { ids: [o.id], status: nextStatus }, { preserveScroll: true });
    };

    const handleBulkStatus = () => {
        if (!selected.length || !bulkStatus) return;
        router.post(
            '/orders/bulk-status',
            { ids: selected, status: bulkStatus },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setSelected([]);
                    setBulkStatus('');
                },
            },
        );
    };

    const handleRetry = (o) => {
        router.post(`/delivery/${o.id}/retry`, {}, { preserveScroll: true });
    };

    const handleArchiveToggle = (o) => {
        const endpoint = o.archived ? `/orders/${o.id}/unarchive` : `/orders/${o.id}/archive`;
        router.post(endpoint, {}, { preserveScroll: true });
    };

    const confirmDelete = () => {
        if (!delTarget || delBusy) return;
        setDelBusy(true);
        router.delete(`/orders/${delTarget.id}`, {
            data: { reason: delReason.trim() || undefined },
            preserveScroll: true,
            onSuccess: () => {
                setDelTarget(null);
                setDelReason('');
            },
            onFinish: () => setDelBusy(false),
        });
    };

    const exportHref = useMemo(() => {
        const qs = new URLSearchParams();
        if (selected.length) qs.set('ids', selected.join(','));
        if (tab !== 'All') qs.set('status', tab);
        if (search.trim()) qs.set('search', search.trim());
        const str = qs.toString();
        return str ? `/orders/export?${str}` : '/orders/export';
    }, [selected, tab, search]);

    const curPage = Number(pagination.current || 1);
    const lastPage = Number(pagination.last || 1);
    const totalCount = Number(pagination.total ?? displayedRows.length);
    const nextFromStatus = tab === 'All' || tab === 'Archived' ? 'Pending' : tab;

    const sendMethodsForTarget = useMemo(() => {
        if (!sendTarget) return [];
        return (courierMethods || []).map((m) => ({
            ...m,
            charge: sendTarget.zone === 'Inside Dhaka'
                ? (m.charge_inside ?? m.charge)
                : (m.charge_outside ?? m.charge),
        }));
    }, [courierMethods, sendTarget]);

    const renderStatusCell = (o) => {
        const courierState = getSendCourierState(o);
        const isWoo = Boolean(o.is_woo || o.woo_order_id || o.source === 'WooCommerce' || o.woo_status_label);
        return (
            <div className="ord-status-stack">
                <div className="ord-status-top">
                    <StatusPill status={o.status} />
                </div>
                {!o.archived && (
                    <select
                        className="ord-status-sel"
                        aria-label={`${t('Change status')} ${o.invoice}`}
                        value={o.status}
                        onChange={(e) => handleRowStatusChange(o, e.target.value)}
                    >
                        {ALL_STATUS_OPTIONS.map((st) => (
                            <option key={st} value={st}>
                                {t(st)}
                            </option>
                        ))}
                    </select>
                )}

                {isWoo && (
                    <div className="ord-woo-badge" title={t('Imported from WooCommerce')}>
                        <ShoppingBag size={10} strokeWidth={2.2} aria-hidden="true" />
                        <span>
                            WooCommerce{o.woo_status_label ? ` · ${o.woo_status_label}` : ''}
                        </span>
                    </div>
                )}

                {courierState.visible && !courierState.isRetry && (
                    <button
                        type="button"
                        className="ord-send-btn"
                        onClick={() => setSendTarget(o)}
                        data-testid={`send-courier-${o.id}`}
                    >
                        <Send size={11} strokeWidth={2.2} aria-hidden="true" />
                        <span>{t('Send to Courier')}</span>
                    </button>
                )}
                {courierState.visible && courierState.isRetry && (
                    <button
                        type="button"
                        className="ord-send-btn is-retry"
                        onClick={() => handleRetry(o)}
                        title={o.booking_error || t('Booking failed — click to retry')}
                        data-testid={`retry-courier-${o.id}`}
                    >
                        <RefreshCw size={11} strokeWidth={2.2} aria-hidden="true" />
                        <span>{t('Retry')}</span>
                    </button>
                )}
                {courierState.queued && (
                    <span className="ord-chip is-warn">
                        <Truck size={11} aria-hidden="true" />
                        <span>{t('Queued')}</span>
                    </span>
                )}
                {o.tracking_id && (
                    <div className="ord-cn-line">
                        <span className="sn-mono" title={o.courier_name ? `${o.courier_name} · ${o.tracking_id}` : o.tracking_id}>
                            {o.tracking_id}
                        </span>
                        <CopyButton value={o.tracking_id} label={t('Copy tracking ID')} />
                    </div>
                )}
            </div>
        );
    };

    const renderAutoCallCell = (o) => {
        const ac = autoCallInfo(o.auto_call);
        if (ac.label === '—') {
            return <span className="ord-sub">—</span>;
        }
        return (
            <span className={`ord-chip ${ac.tone}`}>
                {t(ac.label)}
            </span>
        );
    };

    const renderPbxCell = (o) => {
        const info = pbxSummary(o);
        return (
            <div className="ord-pbx-cell">
                <span className={`ord-chip ${info.tone}`}>
                    <Phone size={11} strokeWidth={2} aria-hidden="true" />
                    <span className="sn-num">
                        {info.count > 0 ? `${fmtInt(info.count)}x` : t('Not Called')}
                    </span>
                </span>
                {info.lastLabel && (
                    <span className="ord-sub">
                        {t(info.lastLabel)}
                        {info.pendingCb ? ` · ${t('Callback')}` : ''}
                    </span>
                )}
            </div>
        );
    };

    const renderItemsCell = (o) => {
        const items = Array.isArray(o.items) ? o.items : [];
        if (items.length === 0) {
            return <span className="ord-sub">{o.items_text || '—'}</span>;
        }
        const visible = items.slice(0, 2);
        const extra = items.length - visible.length;
        return (
            <div className="ord-items-cell">
                {visible.map((it, idx) => (
                    <div key={`${it.id || it.name}-${idx}`} className="ord-item-line">
                        <span className="ord-item-qty sn-num">{fmtInt(it.qty || 1)}×</span>
                        <span className="ord-item-name" title={it.name}>
                            {it.name}
                            {it.variant_name ? ` (${it.variant_name})` : ''}
                        </span>
                    </div>
                ))}
                {extra > 0 && (
                    <span className="ord-item-more">
                        +{fmtInt(extra)} {t('more items')}
                    </span>
                )}
            </div>
        );
    };

    const renderAmountCell = (o) => {
        const total = Number(o.total || 0);
        const advAmt = Number(o.advance || 0);
        const cod = o.cod !== undefined && o.cod !== null ? Number(o.cod) : Math.max(0, total - advAmt);
        return (
            <div className="ord-amt">
                <span className="ord-amt-total sn-num">{fmt(total)}</span>
                {advAmt > 0 && (
                    <span className="ord-amt-meta is-paid sn-num">
                        {t('Adv')} {fmt(advAmt)}
                    </span>
                )}
                <span className="ord-amt-meta sn-num">
                    {t('COD')} {fmt(cod)}
                </span>
            </div>
        );
    };

    const renderActionsCell = (o) => {
        const rules = getOrderActionRules(o);
        const waUrl = formatWaUrl(o.phone);
        return (
            <div className="ord-acts">
                <Link
                    href={`/orders/${o.id}`}
                    className="ord-act-btn is-pri"
                    title={t('Open order details')}
                >
                    <span>{t('Open')}</span>
                </Link>
                {o.phone && (
                    <button
                        type="button"
                        className="ord-act-btn"
                        title={t('Call customer')}
                        aria-label={`${t('Call')} ${o.name}`}
                        onClick={() => setCallTarget({ id: o.id, phone: o.phone, name: o.name })}
                    >
                        <Phone size={13} strokeWidth={2} aria-hidden="true" />
                    </button>
                )}
                {waUrl && (
                    <a
                        href={waUrl}
                        target="_blank"
                        rel="noreferrer"
                        className="ord-act-btn"
                        title={t('WhatsApp customer')}
                        aria-label={`WhatsApp ${o.name}`}
                    >
                        <MessageCircle size={13} strokeWidth={2} aria-hidden="true" />
                    </a>
                )}
                {(rules.canArchive || rules.canUnarchive) && (
                    <button
                        type="button"
                        className="ord-act-btn"
                        title={o.archived ? t('Restore from archive') : t('Archive order')}
                        aria-label={o.archived ? t('Unarchive') : t('Archive')}
                        onClick={() => handleArchiveToggle(o)}
                    >
                        {o.archived ? (
                            <ArchiveRestore size={13} strokeWidth={2} aria-hidden="true" />
                        ) : (
                            <Archive size={13} strokeWidth={2} aria-hidden="true" />
                        )}
                    </button>
                )}
                {rules.canDelete && (
                    <button
                        type="button"
                        className="ord-act-btn is-del"
                        title={t('Delete order')}
                        aria-label={`${t('Delete')} ${o.invoice}`}
                        onClick={() => {
                            setDelTarget(o);
                            setDelReason('');
                        }}
                    >
                        <Trash2 size={13} strokeWidth={2} aria-hidden="true" />
                    </button>
                )}
            </div>
        );
    };

    const activePending = Number(pendingCount || counts.Pending || 0);

    return (
        <AppLayout title={t('Order List')}>
            <Head title={t('Order List')} />
            <div className="ord-pg">
                <PageHeader
                    title={t('Order List')}
                    subtitle={t('Confirm, pack, and dispatch orders fast — copy invoices and phones with one click')}
                    action={
                        <>
                            {activePending > 0 && (
                                <button
                                    type="button"
                                    className="sn-btn"
                                    onClick={() => router.get(`/orders/next?from=${encodeURIComponent(nextFromStatus)}`)}
                                >
                                    <span>
                                        {t('Next Pending')} ({fmtInt(activePending)})
                                    </span>
                                    <ArrowRight size={14} strokeWidth={2} aria-hidden="true" />
                                </button>
                            )}
                            <a href={exportHref} className="sn-btn">
                                <Download size={14} strokeWidth={2} aria-hidden="true" />
                                <span>{t('Export')}</span>
                            </a>
                            <ModuleSettingsShortcut href="/settings?group=business" label="Order Settings" className="sn-btn" />
                            <Link href="/orders/create" className="sn-btn sn-btn-pri">
                                <Plus size={15} strokeWidth={2.2} aria-hidden="true" />
                                <span>{t('New Order')}</span>
                            </Link>
                        </>
                    }
                />

                {/* Status Tabs Strip */}
                <div className="ord-tabs" role="tablist" aria-label={t('Order status tabs')}>
                    {ORDER_STATUS_TABS.map((statusKey) => {
                        const isActive = tab === statusKey;
                        const cnt = counts?.[statusKey];
                        return (
                            <button
                                key={statusKey}
                                type="button"
                                role="tab"
                                aria-selected={isActive}
                                className={`ord-tab ${isActive ? 'is-act' : ''}`}
                                onClick={() => handleTabClick(statusKey)}
                            >
                                <span>{t(statusKey)}</span>
                                {cnt !== undefined && cnt !== null && (
                                    <span className="ord-tab-cnt sn-num">{fmtInt(cnt)}</span>
                                )}
                            </button>
                        );
                    })}
                </div>

                {/* Search + Filter + PBX Chips Toolbar */}
                <div className="ord-toolbar">
                    <form className="ord-toolbar-row" onSubmit={handleSearch}>
                        <div className="ord-search-wrap">
                            <Search size={15} className="ord-search-ic" aria-hidden="true" />
                            <input
                                type="search"
                                className="sn-input ord-search-inp"
                                value={search}
                                onChange={(e) => {
                                    const next = e.target.value;
                                    setSearch(next);
                                    if (next === '' && String(filters.search || '').trim() !== '') {
                                        navigate({ search: '', page: 1 });
                                    }
                                }}
                                placeholder={t('Search invoice, phone, customer, address, tracking ID...')}
                                aria-label={t('Search orders')}
                            />
                        </div>
                        <button type="submit" className="sn-btn sn-btn-pri">
                            {t('Search')}
                        </button>
                        <button
                            type="button"
                            className="sn-btn"
                            onClick={() => setFilterOpen(true)}
                            aria-expanded={filterOpen}
                        >
                            <Filter size={14} strokeWidth={2} aria-hidden="true" />
                            <span>{t('Filter')}</span>
                            {activeFilterCount > 0 && (
                                <span className="ord-tab-cnt sn-num">{fmtInt(activeFilterCount)}</span>
                            )}
                        </button>
                        <select
                            className="sn-select"
                            style={{ width: 'auto', minWidth: 88 }}
                            aria-label={t('Rows per page')}
                            value={perPage}
                            onChange={(e) => {
                                const val = Number(e.target.value);
                                setPerPage(val);
                                navigate({ per_page: val, page: 1 });
                            }}
                        >
                            {[20, 50, 100].map((n) => (
                                <option key={n} value={n}>
                                    {fmtInt(n)} / {t('page')}
                                </option>
                            ))}
                        </select>
                        {(search || callFilter || activeFilterCount > 0 || tab !== 'All') && (
                            <button type="button" className="sn-btn sn-btn-ghost" onClick={resetAllFilters}>
                                <RotateCcw size={13} strokeWidth={2} aria-hidden="true" />
                                <span>{t('Reset')}</span>
                            </button>
                        )}
                    </form>

                    {/* PBX Call Attempt Filter Chips */}
                    <div className="ord-pbx-row" role="group" aria-label={t('PBX call filters')}>
                        <span className="ord-pbx-lbl">{t('PBX Calls')}:</span>
                        {PBX_CHIPS.map((c) => {
                            const on = callFilter === c.key;
                            return (
                                <button
                                    key={c.key}
                                    type="button"
                                    aria-pressed={on}
                                    className={`ord-pbx-chip ${on ? 'is-on' : ''}`}
                                    onClick={() => handleCallChip(c.key)}
                                >
                                    <span>{t(c.label)}</span>
                                </button>
                            );
                        })}
                        {pbx && pbx.has_pack !== false && pbx.configured === false && (
                            <Link
                                href="/call-center/setup"
                                className="ord-pbx-chip"
                                style={{ textDecoration: 'none' }}
                            >
                                <Settings size={11} aria-hidden="true" />
                                <span>{t('Connect PBX')}</span>
                            </Link>
                        )}
                    </div>
                </div>

                {/* Bulk Selection Action Bar */}
                {selected.length > 0 && (
                    <div className="ord-bulk-bar" role="region" aria-label={t('Bulk actions')}>
                        <span className="ord-bulk-cnt sn-num">
                            {fmtInt(selected.length)} {t('selected')}
                        </span>
                        <select
                            className="sn-select"
                            style={{ width: 'auto', minWidth: 160 }}
                            aria-label={t('Choose bulk status')}
                            value={bulkStatus}
                            onChange={(e) => setBulkStatus(e.target.value)}
                        >
                            <option value="">{t('Change status to...')}</option>
                            {BULK_STATUS_OPTIONS.map((st) => (
                                <option key={st} value={st}>
                                    {t(st)}
                                </option>
                            ))}
                        </select>
                        <button
                            type="button"
                            className="sn-btn sn-btn-pri sn-btn-sm"
                            disabled={!bulkStatus}
                            onClick={handleBulkStatus}
                        >
                            {t('Apply Status')}
                        </button>
                        <a href={exportHref} className="sn-btn sn-btn-sm">
                            <Download size={13} aria-hidden="true" />
                            <span>{t('Export Selected')}</span>
                        </a>
                        <button
                            type="button"
                            className="sn-btn sn-btn-ghost sn-btn-sm"
                            onClick={() => setSelected([])}
                        >
                            <X size={13} aria-hidden="true" />
                            <span>{t('Clear')}</span>
                        </button>
                    </div>
                )}

                {/* Desktop Table + Mobile Card List */}
                <div className="ord-table-card">
                    {displayedRows.length === 0 ? (
                        <EmptyState
                            icon={Package}
                            title={t('No orders match this view')}
                            description={t('Try clearing your search or status filter, or create a new order to get started.')}
                            action={
                                <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', justifyContent: 'center' }}>
                                    {(search || callFilter || activeFilterCount > 0 || tab !== 'All') && (
                                        <button type="button" className="sn-btn" onClick={resetAllFilters}>
                                            {t('Reset Filters')}
                                        </button>
                                    )}
                                    <Link href="/orders/create" className="sn-btn sn-btn-pri">
                                        {t('New Order')}
                                    </Link>
                                </div>
                            }
                        />
                    ) : (
                        <>
                            {/* Exact 10-column Desktop Scanning Table — NEVER add Note, Site, or Courier columns */}
                            <div className="ord-table-wrap">
                                <table className="ord-tbl" data-testid="orders-table">
                                    <thead>
                                        <tr>
                                            <th className="col-chk">
                                                <input
                                                    type="checkbox"
                                                    checked={allSelected}
                                                    onChange={toggleAll}
                                                    aria-label={t('Select all orders')}
                                                />
                                            </th>
                                            <th>{t('Created At')}</th>
                                            <th>{t('Status')}</th>
                                            <th>{t('Auto Call')}</th>
                                            <th>{t('Customer')}</th>
                                            <th>{t('PBX Calls')}</th>
                                            <th>{t('Order Items')}</th>
                                            <th style={{ textAlign: 'right' }}>{t('Amount')}</th>
                                            <th>{t('Success Rate')}</th>
                                            <th style={{ textAlign: 'right' }}>{t('Actions')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {displayedRows.map((o) => {
                                            const checked = selected.includes(o.id);
                                            return (
                                                <tr key={o.id} className={checked ? 'is-sel' : ''}>
                                                    <td className="col-chk">
                                                        <input
                                                            type="checkbox"
                                                            checked={checked}
                                                            onChange={() => toggleRow(o.id)}
                                                            aria-label={`${t('Select')} ${o.invoice}`}
                                                        />
                                                    </td>

                                                    {/* 2. Created At (Invoice + copy + Woo #ID + timestamp) */}
                                                    <td>
                                                        <div className="ord-inv-cell">
                                                            <div className="ord-inv-row">
                                                                <Link href={`/orders/${o.id}`} className="ord-inv-link sn-mono">
                                                                    {o.invoice}
                                                                </Link>
                                                                <CopyButton value={o.invoice} label={t('Copy invoice')} />
                                                            </div>
                                                            {o.woo_order_id && (
                                                                <span className="ord-date-line sn-mono" style={{ color: 'var(--sn-acc, #6d28d9)', fontWeight: 600 }} data-testid={`woo-order-id-${o.id}`}>
                                                                    Woo #{o.woo_order_id}
                                                                </span>
                                                            )}
                                                            <span className="ord-date-line sn-num">
                                                                {toLocaleDigits(o.created || '')}
                                                                {o.created_time ? ` · ${toLocaleDigits(o.created_time)}` : ''}
                                                            </span>
                                                        </div>
                                                    </td>

                                                    {/* 3. Status + WooCommerce origin badge + Send to Courier / Retry */}
                                                    <td>{renderStatusCell(o)}</td>

                                                    {/* 4. Auto Call */}
                                                    <td>{renderAutoCallCell(o)}</td>

                                                    {/* 5. Customer (Name, Phone + copy, Address) */}
                                                    <td>
                                                        <div className="ord-cust">
                                                            <span className="ord-cust-name">{o.name || '—'}</span>
                                                            {o.phone && (
                                                                <div className="ord-cust-phone">
                                                                    <a href={`tel:${o.phone}`} className="sn-mono">
                                                                        {toLocaleDigits(o.phone)}
                                                                    </a>
                                                                    <CopyButton value={o.phone} label={t('Copy phone')} />
                                                                </div>
                                                            )}
                                                            {o.address && (
                                                                <span className="ord-cust-addr" title={o.address}>
                                                                    {o.address}
                                                                </span>
                                                            )}
                                                        </div>
                                                    </td>

                                                    {/* 6. PBX Calls */}
                                                    <td>{renderPbxCell(o)}</td>

                                                    {/* 7. Order Items */}
                                                    <td>{renderItemsCell(o)}</td>

                                                    {/* 8. Amount */}
                                                    <td>{renderAmountCell(o)}</td>

                                                    {/* 9. Success Rate */}
                                                    <td>
                                                        <SuccessCell fraud={o.fraud} />
                                                    </td>

                                                    {/* 10. Actions */}
                                                    <td>{renderActionsCell(o)}</td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>

                            {/* Phone & Tablet Card Layout — Unmistakable visual separation per order (zero horizontal overflow) */}
                            <div className="ord-mobile-list" data-testid="orders-mobile-cards">
                                {displayedRows.map((o, idx) => {
                                    const checked = selected.includes(o.id);
                                    const stKey = String(o.status || 'pending').toLowerCase().replace(/\s+/g, '-');
                                    const codAmt = o.cod ?? Math.max(0, Number(o.total || 0) - Number(o.advance || 0));
                                    const rowNumber = (curPage - 1) * perPage + idx + 1;
                                    return (
                                        <article
                                            key={o.id}
                                            className={`ord-mcard is-st-${stKey} ${checked ? 'is-sel' : ''}`}
                                            data-testid={`order-mobile-card-${o.id}`}
                                        >
                                            {/* Distinct Shaded Top Header Band */}
                                            <div className="ord-mcard-head">
                                                <div className="ord-mcard-id">
                                                    <input
                                                        type="checkbox"
                                                        checked={checked}
                                                        onChange={() => toggleRow(o.id)}
                                                        aria-label={`${t('Select')} ${o.invoice}`}
                                                        className="ord-mcard-chk"
                                                    />
                                                    <div style={{ minWidth: 0 }}>
                                                        <div className="ord-inv-row">
                                                            <span className="ord-mcard-seq sn-num">
                                                                #{fmtInt(rowNumber)}
                                                            </span>
                                                            <Link href={`/orders/${o.id}`} className="ord-inv-link sn-mono">
                                                                {o.invoice}
                                                            </Link>
                                                            <CopyButton value={o.invoice} label={t('Copy invoice')} />
                                                        </div>
                                                        {o.woo_order_id && (
                                                            <span className="ord-date-line sn-mono" style={{ color: 'var(--sn-acc, #6d28d9)', fontWeight: 600 }}>
                                                                Woo #{o.woo_order_id}
                                                            </span>
                                                        )}
                                                        <span className="ord-date-line sn-num">
                                                            {toLocaleDigits(o.created || '')}
                                                            {o.created_time ? ` · ${toLocaleDigits(o.created_time)}` : ''}
                                                        </span>
                                                    </div>
                                                </div>
                                                <div className="ord-mcard-amt">
                                                    <span className="ord-amt-total sn-num">{fmt(o.total)}</span>
                                                    <span className="ord-mcard-cod sn-num">
                                                        {t('COD')} {fmt(codAmt)}
                                                    </span>
                                                </div>
                                            </div>

                                            {/* Card Body: Customer + Status/Calls + Ordered Items */}
                                            <div className="ord-mcard-body">
                                                <div className="ord-mcard-cust-row">
                                                    <div className="ord-cust" style={{ minWidth: 0, flex: 1 }}>
                                                        <span className="ord-cust-name">{o.name || '—'}</span>
                                                        {o.phone && (
                                                            <div className="ord-cust-phone">
                                                                <a href={`tel:${o.phone}`} className="sn-mono">
                                                                    {toLocaleDigits(o.phone)}
                                                                </a>
                                                                <CopyButton value={o.phone} label={t('Copy phone')} />
                                                            </div>
                                                        )}
                                                        {o.address && <span className="ord-cust-addr">{o.address}</span>}
                                                    </div>
                                                    <div className="ord-mcard-risk">
                                                        <SuccessCell fraud={o.fraud} />
                                                    </div>
                                                </div>

                                                <div className="ord-mcard-status-row">
                                                    <div style={{ minWidth: 0 }}>{renderStatusCell(o)}</div>
                                                    <div className="ord-mcard-calls">
                                                        {renderAutoCallCell(o)}
                                                        {renderPbxCell(o)}
                                                    </div>
                                                </div>

                                                <div className="ord-mcard-items-box">
                                                    <Package size={14} className="ord-mcard-items-ic" aria-hidden="true" />
                                                    <div style={{ minWidth: 0, flex: 1 }}>{renderItemsCell(o)}</div>
                                                </div>
                                            </div>

                                            {/* Tinted Action Footer */}
                                            <div className="ord-mcard-foot">
                                                <span className="ord-mcard-pay">
                                                    {Number(o.advance || 0) > 0
                                                        ? `${t('Adv')} ${fmt(o.advance)}`
                                                        : t('Cash on Delivery')}
                                                </span>
                                                {renderActionsCell(o)}
                                            </div>
                                        </article>
                                    );
                                })}
                            </div>

                            {/* Pagination Footer */}
                            <div className="ord-pager">
                                <span className="sn-num">
                                    {t('Showing')} <strong>{fmtInt(displayedRows.length)}</strong> {t('of')}{' '}
                                    <strong>{fmtInt(totalCount)}</strong> {t('orders')}
                                </span>
                                <div className="ord-pager-btns">
                                    <button
                                        type="button"
                                        className="sn-btn sn-btn-sm"
                                        disabled={curPage <= 1}
                                        onClick={() => navigate({ page: curPage - 1 })}
                                    >
                                        <ChevronLeft size={14} aria-hidden="true" />
                                        <span>{t('Previous')}</span>
                                    </button>
                                    <span className="sn-num" style={{ padding: '0 6px', fontSize: 12.5, fontWeight: 600 }}>
                                        {fmtInt(curPage)} / {fmtInt(lastPage)}
                                    </span>
                                    <button
                                        type="button"
                                        className="sn-btn sn-btn-sm"
                                        disabled={curPage >= lastPage}
                                        onClick={() => navigate({ page: curPage + 1 })}
                                    >
                                        <span>{t('Next')}</span>
                                        <ChevronRight size={14} aria-hidden="true" />
                                    </button>
                                </div>
                            </div>
                        </>
                    )}
                </div>
            </div>

            {/* Advanced Filter Modal */}
            {filterOpen && (
                <div className="overlay" onClick={() => setFilterOpen(false)} role="presentation">
                    <div
                        className="modal"
                        style={{ maxWidth: 560, width: '100%' }}
                        role="dialog"
                        aria-modal="true"
                        aria-labelledby="ord-filter-title"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="ord-modal-head">
                            <div>
                                <h3 id="ord-filter-title" className="ord-modal-title">
                                    {t('Filter Orders')}
                                </h3>
                                <p className="ord-modal-sub">{t('Narrow orders by date range, source, staff, product code, or tag')}</p>
                            </div>
                            <button
                                type="button"
                                className="ord-icon-x"
                                onClick={() => setFilterOpen(false)}
                                aria-label={t('Close')}
                            >
                                <X size={16} />
                            </button>
                        </div>

                        <form onSubmit={applyAdvancedFilters}>
                            <div className="ord-form-grid">
                                <div className="ord-field">
                                    <label htmlFor="flt-from">{t('Date From')}</label>
                                    <input
                                        id="flt-from"
                                        type="date"
                                        className="sn-input"
                                        value={adv.from}
                                        onChange={(e) => setAdv((a) => ({ ...a, from: e.target.value }))}
                                    />
                                </div>
                                <div className="ord-field">
                                    <label htmlFor="flt-to">{t('Date To')}</label>
                                    <input
                                        id="flt-to"
                                        type="date"
                                        className="sn-input"
                                        value={adv.to}
                                        onChange={(e) => setAdv((a) => ({ ...a, to: e.target.value }))}
                                    />
                                </div>
                                <div className="ord-field">
                                    <label htmlFor="flt-src">{t('Order Source')}</label>
                                    <select
                                        id="flt-src"
                                        className="sn-select"
                                        value={adv.source}
                                        onChange={(e) => setAdv((a) => ({ ...a, source: e.target.value }))}
                                    >
                                        <option value="">{t('All sources')}</option>
                                        {sourceList.map((s) => {
                                            const val = s.label || s.code || s;
                                            return (
                                                <option key={s.code || val} value={val}>
                                                    {s.label || s.code || s}
                                                </option>
                                            );
                                        })}
                                    </select>
                                </div>
                                <div className="ord-field">
                                    <label htmlFor="flt-staff">{t('Processed By')}</label>
                                    <select
                                        id="flt-staff"
                                        className="sn-select"
                                        value={adv.processed_by}
                                        onChange={(e) => setAdv((a) => ({ ...a, processed_by: e.target.value }))}
                                    >
                                        <option value="">{t('Any staff')}</option>
                                        {staffList.map((st) => (
                                            <option key={st.id} value={st.name}>
                                                {st.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div className="ord-field">
                                    <label htmlFor="flt-prod">{t('Product Code / SKU')}</label>
                                    <input
                                        id="flt-prod"
                                        className="sn-input"
                                        value={adv.product_code}
                                        onChange={(e) => setAdv((a) => ({ ...a, product_code: e.target.value }))}
                                        placeholder="SKU-2400"
                                    />
                                </div>
                                <div className="ord-field">
                                    <label htmlFor="flt-tag">{t('Tag')}</label>
                                    <input
                                        id="flt-tag"
                                        className="sn-input"
                                        value={adv.tag}
                                        onChange={(e) => setAdv((a) => ({ ...a, tag: e.target.value }))}
                                        placeholder="VIP, repeat..."
                                    />
                                </div>
                            </div>

                            <div className="ord-modal-foot">
                                <button type="button" className="sn-btn" onClick={resetAllFilters}>
                                    {t('Clear All')}
                                </button>
                                <button type="submit" className="sn-btn sn-btn-pri">
                                    {t('Apply Filters')}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}

            {/* Delete Confirmation Modal */}
            {delTarget && (
                <div className="overlay" onClick={() => !delBusy && setDelTarget(null)} role="presentation">
                    <div
                        className="modal"
                        style={{ maxWidth: 440, width: '100%' }}
                        role="dialog"
                        aria-modal="true"
                        aria-labelledby="ord-del-title"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="ord-modal-head">
                            <div>
                                <h3 id="ord-del-title" className="ord-modal-title">
                                    {t('Delete Order')}
                                </h3>
                                <p className="ord-modal-sub sn-mono">
                                    {delTarget.invoice} · {delTarget.name}
                                </p>
                            </div>
                            <button
                                type="button"
                                className="ord-icon-x"
                                onClick={() => !delBusy && setDelTarget(null)}
                                aria-label={t('Close')}
                            >
                                <X size={16} />
                            </button>
                        </div>
                        <p style={{ margin: '0 0 12px', fontSize: 13.5, color: 'var(--mut)', lineHeight: 1.5 }}>
                            {t('This permanently deletes the unbooked order and releases reserved stock. Booked orders must be archived instead.')}
                        </p>
                        <div className="ord-field">
                            <label htmlFor="ord-del-reason">{t('Reason (optional)')}</label>
                            <input
                                id="ord-del-reason"
                                className="sn-input"
                                value={delReason}
                                onChange={(e) => setDelReason(e.target.value)}
                                placeholder={t('Duplicate test order, wrong entry...')}
                            />
                        </div>
                        <div className="ord-modal-foot">
                            <button type="button" className="sn-btn" disabled={delBusy} onClick={() => setDelTarget(null)}>
                                {t('Cancel')}
                            </button>
                            <button
                                type="button"
                                className="sn-btn"
                                style={{ background: 'var(--bad)', borderColor: 'var(--bad)', color: '#fff' }}
                                disabled={delBusy}
                                onClick={confirmDelete}
                            >
                                <Trash2 size={14} aria-hidden="true" />
                                <span>{delBusy ? t('Deleting...') : t('Delete Order')}</span>
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {/* Shared Send to Courier Modal */}
            {sendTarget && (
                <SendCourierModal
                    order={sendTarget}
                    methods={sendMethodsForTarget}
                    unconnected={unconnectedCouriers}
                    suggestedId={sendTarget.suggested_method_id}
                    suggestedReason={sendTarget.suggested_reason}
                    onClose={() => setSendTarget(null)}
                />
            )}

            {/* Quick Call Panel */}
            {callTarget && (
                <CallPanel target={callTarget} onClose={() => setCallTarget(null)} />
            )}
        </AppLayout>
    );
}
