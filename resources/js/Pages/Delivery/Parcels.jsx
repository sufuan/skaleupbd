import { useMemo, useRef, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import {
    Button,
    Card,
    EmptyState,
    Money,
    PageHeader,
    StatCard,
    Tabs,
} from '@/Components/UI/DesignSystem';
import { CopyButton, StatusPill, SuccessRing, fmt, fmtInt } from '@/Pages/Orders/ui';
import { CourierChip } from '@/Components/Delivery/CourierBadge';
import TrackingDrawer from '@/Components/Delivery/TrackingDrawer';
import {
    computeConnectedCourierPerformance,
    dedupeConnectedCouriers,
    getParcelBorderStatusSlug,
    normalizeCourierKey,
    resolveEffectiveParcelStatus,
} from './deliveryHelpers';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import {
    Award,
    CheckCircle2,
    Download,
    History,
    Package,
    Phone,
    RefreshCw,
    RotateCcw,
    ScanBarcode,
    Search,
    Settings,
    Tag,
    Truck,
    Upload,
    UserCheck,
} from 'lucide-react';

const TABS = [
    ['parcels', 'All Parcels'],
    ['returns', 'Return Management'],
    ['analysis', 'Return Analysis'],
    ['entry', 'Courier Entry'],
    ['settings', 'Courier Settings'],
];

const STATUS_PILLS = [
    'In Transit',
    'Assigned for Delivery',
    'Delivered',
    'Cancelled',
    'Pending Entry',
    'Return Pending',
    'Returned',
    'Damage & Lost',
];

const CALL_SLOTS = ['10AM', '1PM', '4PM', '7PM'];
const CALL_STATUSES = ['Not called', 'CONNECTED', 'NO ANSWER', 'BUSY', 'SWITCHED OFF', 'WRONG NUMBER'];
const RETURN_TAGS = [
    'Returned with Delivery Charge',
    'Customer Fraud',
    'Courier Fraud',
    'Parcel Check & Return Without Delivery Charge',
];
const CLAIM_STATUSES = ['Pending', 'Paid', 'Rejected'];

export default function Parcels({
    parcels = [],
    counts = {},
    status = 'all',
    analysis = [],
    entries = [],
    filters = {},
    couriers = [],
    incharges = [],
}) {
    const [tab, setTab] = useState('parcels');
    const [picked, setPicked] = useState([]);
    const [editor, setEditor] = useState(null); // { parcel, mode: 'call' | 'charge' }
    const [trackingParcel, setTrackingParcel] = useState(null);
    const [activeStatus, setActiveStatus] = useState(status || 'all');
    const [f, setF] = useState({
        search: filters?.search || '',
        courier: filters?.courier || '',
        age_from: filters?.age_from ?? '',
        age_to: filters?.age_to ?? '',
        tag: filters?.tag || '',
        in_charge: filters?.in_charge || '',
    });
    const tagInputRef = useRef(null);

    const connectedCouriers = useMemo(() => dedupeConnectedCouriers(couriers), [couriers]);

    const normalizedParcels = useMemo(
        () => (parcels || []).map((p) => ({
            ...p,
            _resolved: resolveEffectiveParcelStatus(p),
        })),
        [parcels],
    );

    const liveCounts = useMemo(() => {
        const map = { 'All Parcels': normalizedParcels.length };
        STATUS_PILLS.forEach((s) => { map[s] = 0; });
        normalizedParcels.forEach((p) => {
            const st = p._resolved.effectiveStatus;
            map[st] = (map[st] || 0) + 1;
        });
        return map;
    }, [normalizedParcels]);

    const shownParcels = useMemo(() => {
        return normalizedParcels.filter((p) => {
            if (activeStatus && activeStatus !== 'all') {
                if (p._resolved.effectiveStatus.toLowerCase() !== activeStatus.toLowerCase()) return false;
            }
            if (f.courier) {
                if (normalizeCourierKey(p.courier_label || p.courier) !== normalizeCourierKey(f.courier)) return false;
            }
            if (f.in_charge && p.in_charge !== f.in_charge) return false;
            if (f.tag.trim()) {
                const needle = f.tag.trim().toLowerCase();
                const tags = (p.tags || []).join(' ').toLowerCase();
                if (!tags.includes(needle)) return false;
            }
            if (f.age_from !== '' && Number(p.age_days || 0) < Number(f.age_from)) return false;
            if (f.age_to !== '' && Number(p.age_days || 0) > Number(f.age_to)) return false;
            if (f.search.trim()) {
                const q = f.search.trim().toLowerCase();
                const hay = [
                    p.invoice,
                    p.customer_name,
                    p.customer_phone,
                    p.tracking_id,
                    p.consignment_id,
                    p.district,
                    p.product_name,
                ].join(' ').toLowerCase();
                if (!hay.includes(q)) return false;
            }
            return true;
        });
    }, [normalizedParcels, activeStatus, f]);

    const returnParcels = useMemo(
        () => normalizedParcels.filter((p) => {
            const eff = p._resolved.effectiveStatus;
            return eff === 'Returned' || eff === 'Return Pending' || p.return_tag || p.claim_status;
        }),
        [normalizedParcels],
    );

    const perfSummary = useMemo(
        () => computeConnectedCourierPerformance({
            analysis,
            parcels: normalizedParcels,
            connectedCouriers,
        }),
        [analysis, normalizedParcels, connectedCouriers],
    );

    const patch = (id, field, value) => router.patch(`/delivery/parcels/${id}`, { [field]: value }, { preserveScroll: true });

    const go = (over = {}) => {
        const nextStatus = over.status ?? activeStatus;
        router.get('/delivery/parcels', { status: nextStatus, ...f, ...over }, { preserveState: true, preserveScroll: true });
    };

    const pickStatus = (s) => {
        const next = activeStatus === s ? 'all' : s;
        setActiveStatus(next);
        router.get('/delivery/parcels', { ...f, status: next }, { preserveState: true, preserveScroll: true });
    };

    const applyFilters = (e) => {
        e?.preventDefault();
        go({});
    };

    const resetFilters = () => {
        const cleared = { search: '', courier: '', age_from: '', age_to: '', tag: '', in_charge: '' };
        setF(cleared);
        setActiveStatus('all');
        router.get('/delivery/parcels', { status: 'all' }, { preserveState: true, preserveScroll: true });
    };

    const togglePick = (id) => setPicked((x) => (x.includes(id) ? x.filter((i) => i !== id) : [...x, id]));
    const allPicked = shownParcels.length > 0 && picked.length === shownParcels.length;

    const tabItems = TABS.map(([key, label]) => ({
        key,
        label: t(label),
        count: key === 'parcels'
            ? toLocaleDigits(normalizedParcels.length)
            : key === 'returns'
                ? toLocaleDigits(returnParcels.length)
                : key === 'analysis'
                    ? toLocaleDigits(perfSummary.rows.length)
                    : key === 'entry'
                        ? toLocaleDigits((entries || []).length)
                        : toLocaleDigits(connectedCouriers.length),
    }));

    const callCell = (p) => {
        const recorded = p.call_status && p.call_status !== 'Not called';
        if (!recorded) return <span className="mut sm">{t('Not called')}</span>;
        return (
            <span className={`ord-call-pill ${p.call_status === 'CONNECTED' ? 'is-ok' : 'is-warn'}`}>
                {p.call_slot ? `${p.call_slot} · ` : ''}{t(p.call_status)}
            </span>
        );
    };

    const inTransitCount = (liveCounts['In Transit'] || 0) + (liveCounts['Assigned for Delivery'] || 0);
    const deliveredCount = liveCounts['Delivered'] || 0;
    const returnCount = (liveCounts['Returned'] || 0) + (liveCounts['Return Pending'] || 0);

    return (
        <AppLayout title={t('Courier Management')}>
            <Head title={t('Courier Management')} />
            <div className="dlv-pg">
                <PageHeader
                    title={t('Courier Management')}
                    subtitle={t('Track and manage parcels in transit, automatic status syncs, returns, and courier bookings')}
                    action={(
                        <>
                            <Link href="/delivery/scan" className="sn-btn sn-btn-sm">
                                <ScanBarcode size={14} aria-hidden="true" />
                                <span>{t('Scan To Update')}</span>
                            </Link>
                            <Link href="/delivery/invoice" className="sn-btn sn-btn-sm">
                                <Upload size={14} aria-hidden="true" />
                                <span>{t('Courier Invoice Upload')}</span>
                            </Link>
                            <Button
                                variant="secondary"
                                size="sm"
                                onClick={() => {
                                    setTab('parcels');
                                    setTimeout(() => tagInputRef.current?.focus(), 80);
                                }}
                            >
                                <Tag size={14} aria-hidden="true" />
                                <span>{t('Manage Tags')}</span>
                            </Button>
                            <Link href="/delivery/ready" className="sn-btn sn-btn-pri sn-btn-sm">
                                <Truck size={14} aria-hidden="true" />
                                <span>{t('Ready to Ship')}</span>
                            </Link>
                        </>
                    )}
                />

                <Tabs
                    items={tabItems}
                    active={tab}
                    onChange={(key) => {
                        setTab(key);
                        if ((key === 'parcels' || key === 'returns') && activeStatus !== 'all') {
                            setActiveStatus('all');
                            router.get('/delivery/parcels', { status: 'all' }, { preserveState: true, preserveScroll: true });
                        }
                    }}
                />

                {tab === 'parcels' && (
                    <>
                        {/* KPI Strip */}
                        <div className="dlv-kpi-grid">
                            <StatCard
                                label={t('Total Parcels')}
                                value={<span className="sn-num">{fmtInt(counts['All Parcels'] ?? normalizedParcels.length)}</span>}
                                sub={t('Tracked across connected couriers')}
                                icon={Package}
                            />
                            <StatCard
                                label={t('In Transit / Out')}
                                value={<span className="sn-num">{fmtInt(inTransitCount)}</span>}
                                sub={t('Active with delivery hubs & riders')}
                                icon={Truck}
                            />
                            <StatCard
                                label={t('Delivered')}
                                value={<span className="sn-num text-[var(--ok)]">{fmtInt(deliveredCount)}</span>}
                                sub={t('Auto-confirmed on courier webhook/sync')}
                                icon={CheckCircle2}
                            />
                            <StatCard
                                label={t('Returned & Pending')}
                                value={<span className="sn-num text-[var(--bad)]">{fmtInt(returnCount)}</span>}
                                sub={t('Review return tags & compensation')}
                                icon={RotateCcw}
                            />
                        </div>

                        {/* Status Tabs */}
                        <div className="ord-tabs-bar" role="tablist" aria-label={t('Parcel statuses')}>
                            <button
                                type="button"
                                className={`ord-tab-btn ${activeStatus === 'all' ? 'is-active' : ''}`}
                                onClick={() => {
                                    setActiveStatus('all');
                                    router.get('/delivery/parcels', { ...f, status: 'all' }, { preserveState: true, preserveScroll: true });
                                }}
                            >
                                <span>{t('All Parcels')}</span>
                                <span className="ord-tab-cnt sn-num">{fmtInt(liveCounts['All Parcels'])}</span>
                            </button>
                            {STATUS_PILLS.map((s) => (
                                <button
                                    key={s}
                                    type="button"
                                    className={`ord-tab-btn ${activeStatus === s ? 'is-active' : ''}`}
                                    onClick={() => pickStatus(s)}
                                >
                                    <span>{t(s)}</span>
                                    <span className="ord-tab-cnt sn-num">{fmtInt(counts[s] ?? liveCounts[s] ?? 0)}</span>
                                </button>
                            ))}
                        </div>

                        {/* Filter Card */}
                        <form className="dlv-filter-card" onSubmit={applyFilters}>
                            <div className="dlv-filter-top">
                                <div className="dlv-field">
                                    <label>{t('Courier Age (Days)')}</label>
                                    <div className="dlv-range-pair">
                                        <input
                                            className="sn-input"
                                            placeholder={t('From')}
                                            type="number"
                                            min="0"
                                            value={f.age_from}
                                            onChange={(e) => setF({ ...f, age_from: e.target.value })}
                                        />
                                        <span className="mut sm">–</span>
                                        <input
                                            className="sn-input"
                                            placeholder={t('To')}
                                            type="number"
                                            min="0"
                                            value={f.age_to}
                                            onChange={(e) => setF({ ...f, age_to: e.target.value })}
                                        />
                                    </div>
                                    <span className="sm mut">{t('Days since sent to courier. Blank To means plus.')}</span>
                                </div>

                                <div className="dlv-field">
                                    <label>{t('Connected Couriers')}</label>
                                    <div className="flex flex-wrap items-center gap-2 pt-1">
                                        {connectedCouriers.length > 0 ? connectedCouriers.map((c) => (
                                            <button
                                                key={c.key}
                                                type="button"
                                                onClick={() => {
                                                    const next = normalizeCourierKey(f.courier) === c.key ? '' : c.key;
                                                    setF({ ...f, courier: next });
                                                    go({ courier: next });
                                                }}
                                                className={`ord-pbx-chip ${normalizeCourierKey(f.courier) === c.key ? 'is-on' : ''}`}
                                            >
                                                <CourierChip name={c.label} compact />
                                            </button>
                                        )) : (
                                            <span className="sm mut">{t('No couriers connected')}</span>
                                        )}
                                    </div>
                                </div>
                            </div>

                            <div className="dlv-filter-row">
                                <div className="dlv-field">
                                    <label>{t('Search')}</label>
                                    <div className="ord-search-box">
                                        <Search size={14} aria-hidden="true" />
                                        <input
                                            placeholder={t('Search invoice, name, phone, tracking ID...')}
                                            value={f.search}
                                            onChange={(e) => setF({ ...f, search: e.target.value })}
                                        />
                                    </div>
                                </div>

                                <div className="dlv-field">
                                    <label>{t('Courier')}</label>
                                    <select
                                        className="sn-select"
                                        value={f.courier}
                                        onChange={(e) => {
                                            const v = e.target.value;
                                            setF({ ...f, courier: v });
                                            go({ courier: v });
                                        }}
                                    >
                                        <option value="">{t('All Couriers')}</option>
                                        {connectedCouriers.map((c) => (
                                            <option key={c.value || c.key} value={c.value || c.key}>{c.label}</option>
                                        ))}
                                    </select>
                                </div>

                                <div className="dlv-field">
                                    <label>{t('Custom Tags')}</label>
                                    <input
                                        ref={tagInputRef}
                                        className="sn-input"
                                        placeholder={t('Filter custom tags')}
                                        value={f.tag}
                                        onChange={(e) => setF({ ...f, tag: e.target.value })}
                                    />
                                </div>

                                <div className="dlv-field">
                                    <label>{t('In Charge Of')}</label>
                                    <select
                                        className="sn-select"
                                        value={f.in_charge}
                                        onChange={(e) => {
                                            const v = e.target.value;
                                            setF({ ...f, in_charge: v });
                                            go({ in_charge: v });
                                        }}
                                    >
                                        <option value="">{t('Everyone')}</option>
                                        {(incharges || []).map((n) => <option key={n} value={n}>{n}</option>)}
                                    </select>
                                </div>

                                <div className="flex items-center gap-2">
                                    <Button type="submit" variant="primary">{t('Search')}</Button>
                                    <Button type="button" variant="secondary" onClick={resetFilters}>{t('Reset')}</Button>
                                </div>
                            </div>
                        </form>

                        {/* Showing Count Banner */}
                        <div className="flex flex-wrap items-center justify-between gap-2 px-0.5 text-[13px]">
                            <div className="font-semibold text-[var(--ink)]">
                                {t('Showing')}{' '}
                                <span className="sn-num">{fmtInt(shownParcels.length)}</span>{' '}
                                {t('of')}{' '}
                                <span className="sn-num">{fmtInt(normalizedParcels.length)}</span>{' '}
                                {t('parcels')}
                            </div>
                            {picked.length > 0 && (
                                <div className="text-[var(--sn-acc)] font-semibold sn-num">
                                    {toLocaleDigits(picked.length)} {t('selected')}
                                </div>
                            )}
                        </div>

                        {/* Parcel Table (Desktop) + Mobile/Tablet Cards */}
                        <div className="ord-table-card">
                            {shownParcels.length === 0 ? (
                                <Card>
                                    <EmptyState
                                        icon={Package}
                                        title={t('No parcels here yet')}
                                        description={t('Dispatched orders appear here with live courier tracking timelines and automatic delivery status syncing.')}
                                        action={(
                                            <Link href="/delivery/ready" className="sn-btn sn-btn-pri sn-btn-sm">
                                                {t('Go to Ready to Ship')}
                                            </Link>
                                        )}
                                    />
                                </Card>
                            ) : (
                                <>
                                    <div className="ord-table-wrap">
                                        <table className="ord-tbl">
                                            <thead>
                                                <tr>
                                                    <th className="col-chk">
                                                        <input
                                                            type="checkbox"
                                                            checked={allPicked}
                                                            onChange={(e) => setPicked(e.target.checked ? shownParcels.map((p) => p.id) : [])}
                                                            aria-label={t('Select all')}
                                                        />
                                                    </th>
                                                    <th>{t('Invoice')}</th>
                                                    <th>{t('Parcel Status')}</th>
                                                    <th>{t('Courier & Tracking')}</th>
                                                    <th>{t('Customer')}</th>
                                                    <th>{t('Products')}</th>
                                                    <th>{t('COD')}</th>
                                                    <th>{t('Calls & Tags')}</th>
                                                    <th>{t('In charge')}</th>
                                                    <th>{t('Actions')}</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {shownParcels.map((p) => {
                                                    const r = p._resolved;
                                                    const trackCode = p.tracking_id || p.consignment_id || '';
                                                    const isSelected = picked.includes(p.id);
                                                    return (
                                                        <tr key={p.id} className={isSelected ? 'is-sel' : ''}>
                                                            <td className="col-chk">
                                                                <input
                                                                    type="checkbox"
                                                                    checked={isSelected}
                                                                    onChange={() => togglePick(p.id)}
                                                                    aria-label={p.invoice}
                                                                />
                                                            </td>
                                                            <td>
                                                                <div className="ord-inv-cell">
                                                                    <div className="ord-inv-row">
                                                                        <Link href={`/orders/${p.id}`} className="ord-inv-link sn-mono">
                                                                            {p.invoice}
                                                                        </Link>
                                                                        <CopyButton value={p.invoice} label={t('Copy invoice')} compact />
                                                                    </div>
                                                                    <span className={`dlv-age-pill ${Number(p.age_days || 0) >= 5 && r.effectiveStatus !== 'Delivered' ? 'is-late' : ''}`}>
                                                                        {t('Age')} {toLocaleDigits(`${p.age_days ?? 0}d`)}
                                                                    </span>
                                                                </div>
                                                            </td>
                                                            <td>
                                                                <div className="flex flex-col items-start gap-1">
                                                                    <StatusPill status={r.effectiveStatus} />
                                                                    {r.autoResolved && (
                                                                        <span className="dlv-auto-tag">{t('Auto-synced')}</span>
                                                                    )}
                                                                </div>
                                                            </td>
                                                            <td>
                                                                <div className="flex flex-col items-start gap-1">
                                                                    <CourierChip name={p.courier_label || p.courier} compact />
                                                                    {trackCode && (
                                                                        <div className="flex items-center gap-1">
                                                                            <button
                                                                                type="button"
                                                                                className="sn-mono text-[11.5px] font-semibold text-[var(--sn-acc)] hover:underline bg-transparent border-0 p-0 cursor-pointer"
                                                                                onClick={() => setTrackingParcel(p)}
                                                                            >
                                                                                {trackCode}
                                                                            </button>
                                                                            <CopyButton value={trackCode} label={t('Copy Tracking ID')} compact />
                                                                        </div>
                                                                    )}
                                                                    {trackCode && (
                                                                        <a
                                                                            href={`/orders/${p.id}/packing-slip`}
                                                                            target="_blank"
                                                                            rel="noreferrer"
                                                                            className="text-[11px] font-semibold text-[var(--mut)] hover:text-[var(--sn-acc)] underline"
                                                                        >
                                                                            {t('Print Slip')}
                                                                        </a>
                                                                    )}
                                                                </div>
                                                            </td>
                                                            <td>
                                                                <div className="font-semibold text-[var(--ink)]">{p.customer_name}</div>
                                                                <div className="ord-phone-row mt-0.5">
                                                                    <span className="sn-mono text-[12px] text-[var(--mut)]">
                                                                        {toLocaleDigits(p.customer_phone)}
                                                                    </span>
                                                                    <CopyButton value={p.customer_phone} label={t('Copy phone')} compact />
                                                                </div>
                                                                <div className="text-[11px] text-[var(--mut)] truncate max-w-[200px]">
                                                                    {p.address || p.district || '—'}
                                                                </div>
                                                            </td>
                                                            <td>
                                                                <div className="font-medium text-[var(--ink)]">{p.product_name || '—'}</div>
                                                                {p.product_sku && (
                                                                    <div className="sn-mono text-[11px] text-[var(--mut)]">{p.product_sku}</div>
                                                                )}
                                                            </td>
                                                            <td>
                                                                <span className="ord-amt-main sn-num">{fmt(p.cod)}</span>
                                                            </td>
                                                            <td>
                                                                <div className="flex flex-col items-start gap-1">
                                                                    {callCell(p)}
                                                                    {(p.tags || []).length > 0 && (
                                                                        <div className="flex flex-wrap gap-1">
                                                                            {p.tags.map((tg) => (
                                                                                <span key={tg} className="dlv-tag-pill">{tg}</span>
                                                                            ))}
                                                                        </div>
                                                                    )}
                                                                </div>
                                                            </td>
                                                            <td>
                                                                <span className="text-[12px] font-medium text-[var(--ink)]">
                                                                    {p.in_charge || '—'}
                                                                </span>
                                                            </td>
                                                            <td>
                                                                <div className="flex items-center justify-end gap-1">
                                                                    <button
                                                                        type="button"
                                                                        className="mini-btn"
                                                                        title={t('Tracking Timeline')}
                                                                        onClick={() => setTrackingParcel(p)}
                                                                    >
                                                                        <Truck size={14} aria-hidden="true" />
                                                                    </button>
                                                                    <button
                                                                        type="button"
                                                                        className="mini-btn"
                                                                        title={t('Check courier status')}
                                                                        onClick={() => router.post(`/delivery/${p.id}/force-check`, {}, { preserveScroll: true })}
                                                                    >
                                                                        <History size={14} aria-hidden="true" />
                                                                    </button>
                                                                    <button
                                                                        type="button"
                                                                        className="mini-btn"
                                                                        title={t('Record call')}
                                                                        onClick={() => setEditor({ parcel: p, mode: 'call' })}
                                                                    >
                                                                        <Phone size={14} aria-hidden="true" />
                                                                    </button>
                                                                    <button
                                                                        type="button"
                                                                        className="mini-btn"
                                                                        title={t('Set who is in charge')}
                                                                        onClick={() => setEditor({ parcel: p, mode: 'charge' })}
                                                                    >
                                                                        <UserCheck size={14} aria-hidden="true" />
                                                                    </button>
                                                                    <Link className="mini-btn" title={t('Manage tags')} href={`/orders/${p.id}`}>
                                                                        <Tag size={14} aria-hidden="true" />
                                                                    </Link>
                                                                </div>
                                                            </td>
                                                        </tr>
                                                    );
                                                })}
                                            </tbody>
                                        </table>
                                    </div>

                                    {/* Mobile & Tablet Parcel Cards (<= 1024px) */}
                                    <div className="ord-mobile-list">
                                        {shownParcels.map((p, idx) => {
                                            const r = p._resolved;
                                            const trackCode = p.tracking_id || p.consignment_id || '';
                                            const isSelected = picked.includes(p.id);
                                            const slug = getParcelBorderStatusSlug(r.effectiveStatus);
                                            return (
                                                <article
                                                    key={p.id}
                                                    className={`ord-mcard is-st-${slug} ${isSelected ? 'is-sel' : ''}`}
                                                >
                                                    <div className="ord-mcard-head">
                                                        <div className="ord-mcard-id">
                                                            <input
                                                                type="checkbox"
                                                                className="ord-chk ord-mcard-chk"
                                                                checked={isSelected}
                                                                onChange={() => togglePick(p.id)}
                                                                aria-label={p.invoice}
                                                            />
                                                            <div className="min-w-0">
                                                                <div className="flex items-center gap-1.5 flex-wrap">
                                                                    <span className="ord-mcard-seq sn-num">#{toLocaleDigits(idx + 1)}</span>
                                                                    <Link href={`/orders/${p.id}`} className="ord-inv-link sn-mono">
                                                                        {p.invoice}
                                                                    </Link>
                                                                    <CopyButton value={p.invoice} label={t('Copy invoice')} compact />
                                                                </div>
                                                                <div className="mt-1 flex items-center gap-1.5 flex-wrap">
                                                                    <CourierChip name={p.courier_label || p.courier} compact />
                                                                    <span className="dlv-age-pill">{toLocaleDigits(`${p.age_days ?? 0}d`)}</span>
                                                                </div>
                                                            </div>
                                                        </div>
                                                        <div className="ord-mcard-amt">
                                                            <span className="ord-amt-main sn-num">{fmt(p.cod)}</span>
                                                            <span className="ord-mcard-cod">{t('COD')}</span>
                                                        </div>
                                                    </div>

                                                    <div className="ord-mcard-body">
                                                        <div className="ord-mcard-cust-row">
                                                            <div className="min-w-0 flex-1">
                                                                <div className="font-bold text-[13.5px] text-[var(--ink)]">{p.customer_name}</div>
                                                                <div className="ord-phone-row mt-0.5">
                                                                    <span className="sn-mono text-[12px] text-[var(--mut)]">
                                                                        {toLocaleDigits(p.customer_phone)}
                                                                    </span>
                                                                    <CopyButton value={p.customer_phone} label={t('Copy phone')} compact />
                                                                </div>
                                                                <div className="text-[11.5px] text-[var(--mut)] mt-0.5">
                                                                    {p.address || p.district || '—'}
                                                                </div>
                                                            </div>
                                                        </div>

                                                        <div className="ord-mcard-status-row">
                                                            <div className="flex flex-wrap items-center gap-1.5">
                                                                <StatusPill status={r.effectiveStatus} />
                                                                {r.autoResolved && <span className="dlv-auto-tag">{t('Auto-synced')}</span>}
                                                            </div>
                                                            {trackCode && (
                                                                <div className="flex items-center gap-1">
                                                                    <span className="sn-mono text-[11.5px] font-bold text-[var(--sn-acc)]">{trackCode}</span>
                                                                    <CopyButton value={trackCode} label={t('Copy Tracking ID')} compact />
                                                                </div>
                                                            )}
                                                        </div>

                                                        <div className="ord-mcard-items-box">
                                                            <Package size={14} className="ord-mcard-items-ic" aria-hidden="true" />
                                                            <div className="min-w-0 flex-1 text-[12px]">
                                                                <div className="font-semibold text-[var(--ink)]">{p.product_name || '—'}</div>
                                                                <div className="flex flex-wrap items-center gap-1.5 mt-1">
                                                                    {callCell(p)}
                                                                    {p.in_charge && (
                                                                        <span className="text-[11px] text-[var(--mut)]">· {p.in_charge}</span>
                                                                    )}
                                                                    {(p.tags || []).map((tg) => (
                                                                        <span key={tg} className="dlv-tag-pill">{tg}</span>
                                                                    ))}
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </div>

                                                    <div className="ord-mcard-foot">
                                                        <Button
                                                            size="sm"
                                                            variant="primary"
                                                            onClick={() => setTrackingParcel(p)}
                                                        >
                                                            <Truck size={13} aria-hidden="true" />
                                                            <span>{t('Track')}</span>
                                                        </Button>
                                                        <div className="flex items-center gap-1.5 flex-wrap">
                                                            <button
                                                                type="button"
                                                                className="mini-btn"
                                                                title={t('Check courier status')}
                                                                onClick={() => router.post(`/delivery/${p.id}/force-check`, {}, { preserveScroll: true })}
                                                            >
                                                                <RefreshCw size={13} aria-hidden="true" />
                                                            </button>
                                                            <button
                                                                type="button"
                                                                className="mini-btn"
                                                                title={t('Record call')}
                                                                onClick={() => setEditor({ parcel: p, mode: 'call' })}
                                                            >
                                                                <Phone size={13} aria-hidden="true" />
                                                            </button>
                                                            <a
                                                                href={`/orders/${p.id}/packing-slip`}
                                                                target="_blank"
                                                                rel="noreferrer"
                                                                className="sn-btn sn-btn-sm"
                                                            >
                                                                {t('Slip')}
                                                            </a>
                                                        </div>
                                                    </div>
                                                </article>
                                            );
                                        })}
                                    </div>
                                </>
                            )}
                        </div>
                    </>
                )}

                {tab === 'returns' && (
                    <div className="ord-table-card">
                        {returnParcels.length === 0 ? (
                            <Card>
                                <EmptyState
                                    icon={RotateCcw}
                                    title={t('No returns yet')}
                                    description={t('Returned and return-pending parcels appear here automatically for claim and compensation tracking.')}
                                />
                            </Card>
                        ) : (
                            <>
                                <div className="ord-table-wrap">
                                    <table className="ord-tbl">
                                        <thead>
                                            <tr>
                                                <th>{t('Invoice')}</th>
                                                <th>{t('Courier')}</th>
                                                <th>{t('Courier status')}</th>
                                                <th>{t('Return Tag')}</th>
                                                <th>{t('Claim')}</th>
                                                <th>{t('Compensation')}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {returnParcels.map((p) => (
                                                <tr key={p.id}>
                                                    <td>
                                                        <div className="ord-inv-row">
                                                            <Link href={`/orders/${p.id}`} className="ord-inv-link sn-mono">
                                                                {p.invoice}
                                                            </Link>
                                                            <CopyButton value={p.invoice} label={t('Copy invoice')} compact />
                                                        </div>
                                                    </td>
                                                    <td><CourierChip name={p.courier_label || p.courier} compact /></td>
                                                    <td>
                                                        <div className="flex flex-col items-start gap-1">
                                                            <StatusPill status={p._resolved.effectiveStatus} />
                                                            {p._resolved.autoResolved && <span className="dlv-auto-tag">{t('Auto-synced')}</span>}
                                                        </div>
                                                    </td>
                                                    <td>
                                                        <select
                                                            className="sn-select"
                                                            value={p.return_tag || ''}
                                                            onChange={(e) => patch(p.id, 'return_tag', e.target.value)}
                                                        >
                                                            <option value="">—</option>
                                                            {RETURN_TAGS.map((x) => <option key={x} value={x}>{t(x)}</option>)}
                                                        </select>
                                                    </td>
                                                    <td>
                                                        <select
                                                            className="sn-select"
                                                            value={p.claim_status || ''}
                                                            onChange={(e) => patch(p.id, 'claim_status', e.target.value)}
                                                        >
                                                            <option value="">—</option>
                                                            {CLAIM_STATUSES.map((x) => <option key={x} value={x}>{t(x)}</option>)}
                                                        </select>
                                                    </td>
                                                    <td>
                                                        <input
                                                            className="sn-input sn-num"
                                                            style={{ width: 110 }}
                                                            type="number"
                                                            defaultValue={p.claim_amount ?? ''}
                                                            placeholder="৳"
                                                            onBlur={(e) => patch(p.id, 'claim_amount', e.target.value === '' ? null : Number(e.target.value))}
                                                        />
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>

                                <div className="ord-mobile-list">
                                    {returnParcels.map((p) => (
                                        <article key={p.id} className="ord-mcard is-st-returned">
                                            <div className="ord-mcard-head">
                                                <div className="min-w-0">
                                                    <div className="flex items-center gap-1.5">
                                                        <Link href={`/orders/${p.id}`} className="ord-inv-link sn-mono">{p.invoice}</Link>
                                                        <CopyButton value={p.invoice} compact />
                                                    </div>
                                                    <div className="mt-1"><CourierChip name={p.courier_label || p.courier} compact /></div>
                                                </div>
                                                <StatusPill status={p._resolved.effectiveStatus} />
                                            </div>
                                            <div className="ord-mcard-body">
                                                <div className="dlv-field">
                                                    <label>{t('Return Tag')}</label>
                                                    <select
                                                        className="sn-select"
                                                        value={p.return_tag || ''}
                                                        onChange={(e) => patch(p.id, 'return_tag', e.target.value)}
                                                    >
                                                        <option value="">—</option>
                                                        {RETURN_TAGS.map((x) => <option key={x} value={x}>{t(x)}</option>)}
                                                    </select>
                                                </div>
                                                <div className="grid grid-cols-2 gap-2.5">
                                                    <div className="dlv-field">
                                                        <label>{t('Claim')}</label>
                                                        <select
                                                            className="sn-select"
                                                            value={p.claim_status || ''}
                                                            onChange={(e) => patch(p.id, 'claim_status', e.target.value)}
                                                        >
                                                            <option value="">—</option>
                                                            {CLAIM_STATUSES.map((x) => <option key={x} value={x}>{t(x)}</option>)}
                                                        </select>
                                                    </div>
                                                    <div className="dlv-field">
                                                        <label>{t('Compensation')}</label>
                                                        <input
                                                            className="sn-input sn-num"
                                                            type="number"
                                                            defaultValue={p.claim_amount ?? ''}
                                                            placeholder="৳"
                                                            onBlur={(e) => patch(p.id, 'claim_amount', e.target.value === '' ? null : Number(e.target.value))}
                                                        />
                                                    </div>
                                                </div>
                                            </div>
                                        </article>
                                    ))}
                                </div>
                            </>
                        )}
                    </div>
                )}

                {tab === 'analysis' && (
                    <Card
                        title={`${t('Courier Success & Return Analysis')} — ${t('last 30 days')}`}
                        subtitle={t('Delivery success rate per connected courier only (no disconnected or duplicate rows)')}
                    >
                        {perfSummary.rows.length === 0 ? (
                            <EmptyState
                                icon={Award}
                                title={t('No connected courier data yet')}
                                description={t('Connect a courier and ship parcels to compare success and return rates per courier.')}
                                action={(
                                    <Link href="/settings?group=api&tab=courier" className="sn-btn sn-btn-pri sn-btn-sm">
                                        {t('Connect Courier')}
                                    </Link>
                                )}
                            />
                        ) : (
                            <div className="space-y-4">
                                {perfSummary.bestCourier && (
                                    <div className="dlv-perf-best">
                                        <Award size={18} style={{ color: 'var(--sn-acc)', flexShrink: 0 }} aria-hidden="true" />
                                        <span>
                                            {t('Top performing connected courier')}: <strong>{perfSummary.bestCourier}</strong>
                                        </span>
                                    </div>
                                )}

                                <div className="ord-table-wrap">
                                    <table className="ord-tbl">
                                        <thead>
                                            <tr>
                                                <th>{t('Courier')}</th>
                                                <th>{t('Delivered')}</th>
                                                <th>{t('Returned')}</th>
                                                <th>{t('Success Rate')}</th>
                                                <th>{t('Return Rate')}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {perfSummary.rows.map((a) => (
                                                <tr key={a.key}>
                                                    <td><CourierChip name={a.courier} /></td>
                                                    <td className="sn-num font-bold">{fmtInt(a.delivered)}</td>
                                                    <td className="sn-num font-bold">{fmtInt(a.returned)}</td>
                                                    <td>
                                                        <div className="flex items-center gap-2">
                                                            <SuccessRing rate={a.successRate} size={36} />
                                                            <span className="sn-num text-[12px] font-semibold text-[var(--mut)]">
                                                                {toLocaleDigits(`${a.delivered}/${a.resolvedTotal}`)}
                                                            </span>
                                                        </div>
                                                    </td>
                                                    <td>
                                                        <span className={`ord-chip ${a.returnRate <= 6 ? 'is-ok' : a.returnRate <= 12 ? 'is-warn' : 'is-bad'} sn-num`}>
                                                            {toLocaleDigits(`${a.returnRate}%`)}
                                                        </span>
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>

                                <div className="ord-mobile-list">
                                    {perfSummary.rows.map((a) => (
                                        <div key={a.key} className="ord-mob-card">
                                            <div className="ord-mcard-top">
                                                <CourierChip name={a.courier} />
                                                <SuccessRing rate={a.successRate} size={38} />
                                            </div>
                                            <div className="ord-mcard-grid">
                                                <div>
                                                    <div className="text-[11px] font-bold text-[var(--mut)]">{t('Delivered')}</div>
                                                    <div className="text-[14px] font-extrabold sn-num">{fmtInt(a.delivered)}</div>
                                                </div>
                                                <div>
                                                    <div className="text-[11px] font-bold text-[var(--mut)]">{t('Returned')}</div>
                                                    <div className="text-[14px] font-extrabold sn-num">{fmtInt(a.returned)}</div>
                                                </div>
                                                <div>
                                                    <div className="text-[11px] font-bold text-[var(--mut)]">{t('Return Rate')}</div>
                                                    <div className="text-[14px] font-extrabold sn-num">{toLocaleDigits(`${a.returnRate}%`)}</div>
                                                </div>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            </div>
                        )}
                    </Card>
                )}

                {tab === 'entry' && (
                    <Card
                        title={t('Courier Entry')}
                        subtitle={t('Every booking attempt, kept as the audit record')}
                        action={(
                            <a className="sn-btn sn-btn-sm" href="/delivery/entries/export">
                                <Download size={14} aria-hidden="true" />
                                <span>{t('Export CSV')}</span>
                            </a>
                        )}
                    >
                        {(entries || []).length === 0 ? (
                            <EmptyState
                                icon={History}
                                title={t('No bookings yet')}
                                description={t('API and manual courier bookings appear here with timestamps and tracking IDs.')}
                            />
                        ) : (
                            <>
                                <div className="ord-table-wrap">
                                    <table className="ord-tbl">
                                        <thead>
                                            <tr>
                                                <th>{t('Invoice')}</th>
                                                <th>{t('Courier')}</th>
                                                <th>{t('Mode')}</th>
                                                <th>{t('Booking Status')}</th>
                                                <th>{t('Tracking')}</th>
                                                <th>{t('When')}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {entries.map((e) => (
                                                <tr key={e.id}>
                                                    <td className="sn-mono font-bold">{e.invoice || '—'}</td>
                                                    <td><CourierChip name={e.courier} compact /></td>
                                                    <td>{t(e.mode)}</td>
                                                    <td>
                                                        <span className={`ord-chip ${e.booking_status === 'Failed' ? 'is-bad' : e.booking_status === 'Pending Entry' ? 'is-warn' : 'is-ok'}`}>
                                                            {t(e.booking_status)}
                                                        </span>
                                                        {e.error && <div className="text-[11.5px] text-[var(--bad)] mt-1">{e.error}</div>}
                                                    </td>
                                                    <td className="sn-mono text-[12px]">
                                                        {e.tracking_id ? (
                                                            <span className="inline-flex items-center gap-1">
                                                                {e.tracking_id}
                                                                <CopyButton value={e.tracking_id} compact />
                                                            </span>
                                                        ) : '—'}
                                                    </td>
                                                    <td className="text-[12px] text-[var(--mut)]">{e.at}</td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>

                                <div className="ord-mobile-list">
                                    {entries.map((e) => (
                                        <div key={e.id} className="ord-mob-card">
                                            <div className="ord-mcard-top">
                                                <div>
                                                    <div className="sn-mono font-extrabold text-[13.5px]">{e.invoice || '—'}</div>
                                                    <div className="text-[11px] text-[var(--mut)]">{e.at}</div>
                                                </div>
                                                <span className={`ord-chip ${e.booking_status === 'Failed' ? 'is-bad' : 'is-ok'}`}>
                                                    {t(e.booking_status)}
                                                </span>
                                            </div>
                                            <div className="flex items-center justify-between gap-2">
                                                <CourierChip name={e.courier} compact />
                                                <span className="sn-mono text-[12px]">{e.tracking_id || '—'}</span>
                                            </div>
                                            {e.error && <div className="text-[12px] text-[var(--bad)]">{e.error}</div>}
                                        </div>
                                    ))}
                                </div>
                            </>
                        )}
                    </Card>
                )}

                {tab === 'settings' && (
                    <Card
                        title={t('Connected Couriers')}
                        subtitle={t('Courier API connections & permissions are managed centrally in Settings. Only active, verified connections appear below.')}
                        action={(
                            <Link href="/settings?group=api&tab=courier" className="sn-btn sn-btn-pri sn-btn-sm">
                                <Settings size={14} aria-hidden="true" />
                                <span>{t('Configure Couriers')}</span>
                            </Link>
                        )}
                    >
                        {connectedCouriers.length === 0 ? (
                            <EmptyState
                                icon={Truck}
                                title={t('No courier connected yet')}
                                description={t('Connect Pathao, Steadfast, Paperfly, or Carrybee in Settings → Courier.')}
                                action={(
                                    <Link href="/settings?group=api&tab=courier" className="sn-btn sn-btn-pri sn-btn-sm">
                                        {t('Open Courier Settings')}
                                    </Link>
                                )}
                            />
                        ) : (
                            <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                                {connectedCouriers.map((c) => (
                                    <div key={c.key} className="conn-row">
                                        <div className="flex-1 min-w-0">
                                            <div className="flex items-center gap-2 flex-wrap">
                                                <CourierChip name={c.label} />
                                                <span className="ord-chip is-ok">{t('Connected')}</span>
                                                {c.is_default && <span className="ord-chip is-on">{t('Default')}</span>}
                                                {c.is_preferred && <span className="ord-chip">{t('Fallback')}</span>}
                                            </div>
                                            <div className="text-[12px] text-[var(--mut)] mt-1.5 sn-num">
                                                {t('Inside Dhaka')}: {fmt(c.charge_inside_dhaka ?? 60)} · {t('Outside Dhaka')}: {fmt(c.charge_outside_dhaka ?? 120)}
                                                {(c.stores || []).length > 0 && ` · ${toLocaleDigits(c.stores.length)} ${t('pickup stores')}`}
                                            </div>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </Card>
                )}

                {editor && (
                    <div className="overlay" onClick={() => setEditor(null)}>
                        <div className="modal" onClick={(e) => e.stopPropagation()}>
                            <h3 style={{ marginTop: 0 }}>
                                {editor.mode === 'call' ? t('Record call') : t('Set who is in charge')} — {editor.parcel.invoice}
                            </h3>
                            {editor.mode === 'call' ? (
                                <>
                                    <div className="frow mt16">
                                        <label className="fl">{t('Call')}</label>
                                        <div className="flex" style={{ gap: 8 }}>
                                            <select id="cmCallSlot" className="sn-select" style={{ width: 110 }} defaultValue={editor.parcel.call_slot || ''}>
                                                <option value="">—</option>
                                                {CALL_SLOTS.map((s) => <option key={s} value={s}>{s}</option>)}
                                            </select>
                                            <select id="cmCallStatus" className="sn-select" style={{ flex: 1 }} defaultValue={editor.parcel.call_status || 'Not called'}>
                                                {CALL_STATUSES.map((s) => <option key={s} value={s}>{t(s)}</option>)}
                                            </select>
                                        </div>
                                    </div>
                                    <div className="frow" style={{ gap: 8, marginTop: 18, justifyContent: 'flex-end' }}>
                                        <Button variant="secondary" onClick={() => setEditor(null)}>{t('Cancel')}</Button>
                                        <Button
                                            variant="primary"
                                            onClick={() => {
                                                router.patch(`/delivery/parcels/${editor.parcel.id}`, {
                                                    call_slot: document.getElementById('cmCallSlot').value,
                                                    call_status: document.getElementById('cmCallStatus').value,
                                                }, { preserveScroll: true });
                                                setEditor(null);
                                            }}
                                        >
                                            {t('Save')}
                                        </Button>
                                    </div>
                                </>
                            ) : (
                                <>
                                    <div className="frow mt16">
                                        <label className="fl">{t('In charge')}</label>
                                        <input
                                            id="cmCharge"
                                            className="sn-input"
                                            defaultValue={editor.parcel.in_charge || ''}
                                            placeholder={t('Who is in charge')}
                                        />
                                    </div>
                                    <div className="frow" style={{ gap: 8, marginTop: 18, justifyContent: 'flex-end' }}>
                                        <Button variant="secondary" onClick={() => setEditor(null)}>{t('Cancel')}</Button>
                                        <Button
                                            variant="primary"
                                            onClick={() => {
                                                patch(editor.parcel.id, 'in_charge', document.getElementById('cmCharge').value);
                                                setEditor(null);
                                            }}
                                        >
                                            {t('Save')}
                                        </Button>
                                    </div>
                                </>
                            )}
                        </div>
                    </div>
                )}

                <TrackingDrawer parcel={trackingParcel} onClose={() => setTrackingParcel(null)} />
            </div>
        </AppLayout>
    );
}
