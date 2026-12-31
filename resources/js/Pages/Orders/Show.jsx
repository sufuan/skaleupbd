import { useEffect, useMemo, useRef, useState } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    AlertTriangle,
    Archive,
    ArchiveRestore,
    ArrowLeft,
    ArrowRight,
    Ban,
    Check,
    CheckCircle2,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    FileText,
    Globe,
    Hand,
    Mail,
    MapPin,
    MessageCircle,
    MessageSquare,
    Package,
    Phone,
    Plus,
    Printer,
    RefreshCw,
    Save,
    Search,
    Send,
    Settings,
    ShoppingBag,
    StickyNote,
    Tag,
    Trash2,
    Truck,
    Wrench,
    X,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import CallPanel from '@/Components/CallPanel';
import SendCourierModal from '@/Components/SendCourierModal';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { CopyButton, fmt, fmtInt } from './ui';
import {
    CLEAN_ORDER_STATUSES,
    calcOrderTotals,
    formatWaUrl,
    getOrderActionRules,
    getSendCourierState,
} from './orderHelpers';

const COURIER_CARDS = [
    { key: 'pathao', name: 'Pathao', logo: '/images/courier/pathao.webp', headClass: 'is-pathao' },
    { key: 'steadfast', name: 'Steadfast', logo: '/images/courier/steadfast.webp', headClass: 'is-steadfast' },
    { key: 'paperfly', name: 'Paperfly', logo: '/images/courier/paperfly.webp', headClass: 'is-paperfly' },
    { key: 'redx', name: 'RedX', logo: '/images/courier/redx.webp', headClass: 'is-redx' },
    { key: 'carrybee', name: 'CarryBee', logo: '/images/courier/carrybee.webp', headClass: 'is-carrybee' },
    { key: 'ecourier', name: 'eCourier', logo: '/images/courier/ecourier.webp', headClass: 'is-ecourier' },
];

const QUICK_SHIPPING_NOTES = [
    'Call 15 minutes before reaching gate.',
    'Deliver after 4 PM.',
    'Allow open-box inspection before payment.',
    'Fragile item — handle with care.',
];

function rateToneClass(rate, total, verdict = null) {
    const v = String(verdict || '').toLowerCase();
    if (v === 'risky') return 'is-bad';
    if (v === 'not_checked' || rate === null || rate === undefined || !Number.isFinite(Number(rate))) return 'is-none';
    if (v === 'low_sample') return 'is-warn';
    const n = Number(rate);
    if (n >= 75) return 'is-good';
    if (n >= 50) return 'is-warn';
    return 'is-bad';
}

function statusPillTone(status) {
    const s = String(status || '').toLowerCase();
    if (s === 'delivered') return 'is-status-green';
    if (s === 'shipped' || s === 'ready to ship') return 'is-status-purple';
    if (s === 'pending' || s === 'incomplete' || s === 'pending return' || s === 'pending cancel') return 'is-status-amber';
    if (s === 'cancelled' || s === 'returned' || s === 'lost') return 'is-status-red';
    return 'is-status-blue';
}

function dotToneForStatus(status) {
    const s = String(status || '').toLowerCase();
    if (s === 'delivered') return 'is-green';
    if (s === 'shipped' || s === 'ready to ship') return 'is-purple';
    if (s === 'pending' || s === 'incomplete') return 'is-amber';
    if (s === 'returned' || s === 'cancelled' || s === 'lost') return 'is-red';
    return 'is-blue';
}

function sanitizeNumericInput(raw) {
    const str = String(raw ?? '').replace(/[^\d.]/g, '');
    if (str === '') return '';
    if (str.startsWith('0') && str.length > 1 && str[1] !== '.') {
        return str.replace(/^0+/, '') || '0';
    }
    return str;
}

function sourceShortCode(source, sources) {
    const raw = String(source || '').trim();
    if (!raw) return 'WEB';
    const match = (sources || []).find(
        (s) =>
            String(s.label || '').toLowerCase() === raw.toLowerCase() ||
            String(s.code || '').toLowerCase() === raw.toLowerCase(),
    );
    if (match?.code) return String(match.code).toUpperCase();
    if (raw.toLowerCase().includes('facebook')) return 'FB';
    if (raw.toLowerCase().includes('web')) return 'WEB';
    if (raw.toLowerCase().includes('woo')) return 'WOO';
    if (raw.toLowerCase().includes('whats')) return 'WA';
    return raw.slice(0, 4).toUpperCase();
}

export default function Show({
    order = {},
    customer = {},
    couriers = [],
    courierMethods = [],
    unconnectedCouriers = [],
    sources = [],
    products = [],
    processingStatuses = [],
    changeStatusOptions = null,
    deliverableByHand = false,
    cancelReasons = [],
    pendingCount = 0,
}) {
    // Unified clean lifecycle status (Notes 23 & 24): Order Details always
    // shows and updates the order's actual status, matching Order List.
    const currentStatusValue = order.status || 'Pending';

    const safeSources = useMemo(() => {
        const list = Array.isArray(sources) ? sources : [];
        return list.map((s) => (typeof s === 'string' ? { code: s, label: s } : s));
    }, [sources]);

    const matchedInitialSource = (() => {
        const raw = String(order.source || '').trim();
        if (!raw) return '';
        const low = raw.toLowerCase();
        const found = safeSources.find(
            (s) => String(s.label || '').toLowerCase() === low || String(s.code || '').toLowerCase() === low,
        );
        return found ? found.label || found.code : raw;
    })();

    // Exact 13 contract useForm fields + unified `status`
    const form = useForm({
        source: matchedInitialSource,
        status: currentStatusValue,
        processing_status: currentStatusValue,
        cancellation_reason: order.cancellation_reason || '',
        delivery_method: order.delivery_method_select || order.delivery_method || '',
        delivery_note: order.delivery_note || '',
        shipping_note: order.shipping_note || '',
        tags: Array.isArray(order.tags) ? order.tags : [],
        note: order.note || '',
        advance_payment: Number(order.advance_amount ?? order.advance ?? 0) > 0 ? String(Number(order.advance_amount ?? order.advance ?? 0)) : '',
        discount: Number(order.discount ?? 0) > 0 ? String(Number(order.discount ?? 0)) : '',
        delivery_charge: Number(order.delivery_charge ?? 0) > 0 ? String(Number(order.delivery_charge ?? 0)) : '',
        cross_sale: Boolean(order.cross_sale),
        is_preorder: Boolean(order.is_preorder),
    });

    const [items, setItems] = useState(Array.isArray(order.items) ? order.items : []);

    // Keep local form status & items in sync when Inertia reloads the order (e.g. Mark Hand Delivered)
    useEffect(() => {
        setItems(Array.isArray(order.items) ? order.items : []);
        form.setData((prev) => ({
            ...prev,
            status: currentStatusValue,
            processing_status: currentStatusValue,
        }));
    }, [order.id, order.status, order.processing_status, order.updated_at]);
    const [prodQuery, setProdQuery] = useState('');
    const [prodDropOpen, setProdDropOpen] = useState(false);
    const [cancelOpen, setCancelOpen] = useState(false);
    const [approveOpen, setApproveOpen] = useState(false);
    const [sendOpen, setSendOpen] = useState(false);
    const [delOpen, setDelOpen] = useState(false);
    const [delReason, setDelReason] = useState('');
    const [callOpen, setCallOpen] = useState(false);
    const [settingsOpen, setSettingsOpen] = useState(false);
    const [tplOpen, setTplOpen] = useState(false);
    const [extraDrawer, setExtraDrawer] = useState(null); // 'delivery_note' | 'contact' | 'custom_courier' | null
    const [tagInputOpen, setTagInputOpen] = useState(false);
    const [tagDraft, setTagDraft] = useState('');
    const [newCourierName, setNewCourierName] = useState('');
    const [handBusy, setHandBusy] = useState(false);
    const [recheckBusy, setRecheckBusy] = useState(false);
    const [filledNotice, setFilledNotice] = useState(false);
    const [showSkuInItems, setShowSkuInItems] = useState(true);
    const [selectedMethodId, setSelectedMethodId] = useState(
        String(order.courier_method_id || courierMethods[0]?.id || ''),
    );

    const railRef = useRef(null);
    const [canScrollLeft, setCanScrollLeft] = useState(false);
    const [canScrollRight, setCanScrollRight] = useState(true);

    const syncRailScroll = () => {
        const el = railRef.current;
        if (!el) return;
        setCanScrollLeft(el.scrollLeft > 4);
        setCanScrollRight(el.scrollLeft + el.clientWidth < el.scrollWidth - 4);
    };

    useEffect(() => {
        syncRailScroll();
        window.addEventListener('resize', syncRailScroll);
        return () => window.removeEventListener('resize', syncRailScroll);
    }, []);

    const scrollRail = (dir) => {
        const el = railRef.current;
        if (!el) return;
        el.scrollBy({ left: dir * 220, behavior: 'smooth' });
        window.setTimeout(syncRailScroll, 280);
    };

    const safeCouriers = useMemo(() => {
        const list = Array.isArray(couriers) ? couriers : [];
        return list.map((c) => (typeof c === 'string' ? c : c?.label || c?.name || '')).filter(Boolean);
    }, [couriers]);

    const statusChoices = useMemo(() => {
        const list =
            Array.isArray(changeStatusOptions) && changeStatusOptions.length
                ? changeStatusOptions
                : CLEAN_ORDER_STATUSES;
        return Array.from(new Set([form.data.status || form.data.processing_status, ...(list || [])].filter(Boolean)));
    }, [changeStatusOptions, form.data.status, form.data.processing_status]);

    const totals = useMemo(
        () =>
            calcOrderTotals({
                items,
                shipping: form.data.delivery_charge,
                discount: form.data.discount,
                advance: form.data.advance_payment,
            }),
        [items, form.data.delivery_charge, form.data.discount, form.data.advance_payment],
    );

    const filteredProducts = useMemo(() => {
        const q = prodQuery.trim().toLowerCase();
        const list = Array.isArray(products) ? products : [];
        if (!q) return list.slice(0, 8);
        return list
            .filter(
                (p) =>
                    String(p.name || '').toLowerCase().includes(q) ||
                    String(p.sku || '').toLowerCase().includes(q),
            )
            .slice(0, 8);
    }, [products, prodQuery]);

    // Normalize per-courier stats for Pathao, Steadfast, RedX, CarryBee (exact reference order)
    const normalizedCourierCards = useMemo(() => {
        const raw = customer?.per_courier;
        const map = {};
        if (Array.isArray(raw)) {
            raw.forEach((entry) => {
                const k = String(entry?.courier || entry?.name || '').toLowerCase().replace(/\s+/g, '');
                if (k) map[k] = entry;
            });
        } else if (raw && typeof raw === 'object') {
            Object.entries(raw).forEach(([name, data]) => {
                const k = String(name || '').toLowerCase().replace(/\s+/g, '');
                if (k) map[k] = data;
            });
        }

        return COURIER_CARDS.map((cfg) => {
            const d = map[cfg.key] || {};
            const total = Number(d.total ?? 0);
            const success = Number(d.success ?? 0);
            const cancelled = Number(d.cancelled ?? 0);
            const hasRate = d.rate !== undefined && d.rate !== null && Number.isFinite(Number(d.rate));
            const completed = success + cancelled;
            const rate = hasRate
                ? Number(d.rate)
                : completed > 0
                ? Math.round((success / completed) * 100)
                : null;
            return { ...cfg, total, success, cancelled, rate };
        });
    }, [customer]);

    // Overall stats aggregated or taken from customer / order.fraud (never fabricate red 0% when Not checked!)
    const overallStats = useMemo(() => {
        const sumTotal = normalizedCourierCards.reduce((s, c) => s + c.total, 0);
        const sumSuccess = normalizedCourierCards.reduce((s, c) => s + c.success, 0);
        const sumCancelled = normalizedCourierCards.reduce((s, c) => s + c.cancelled, 0);
        const total = Number(customer?.orders ?? order.fraud?.orders ?? sumTotal);
        const success = Number(customer?.delivered ?? order.fraud?.delivered ?? sumSuccess);
        const cancelled = Number(
            customer?.cancelled !== undefined
                ? customer.cancelled
                : order.fraud?.returned !== undefined
                ? order.fraud.returned
                : sumCancelled,
        );
        const verdict = String(customer?.verdict || order.fraud?.verdict || '').toLowerCase();
        const rawRate =
            customer?.rate !== undefined && customer?.rate !== null
                ? Number(customer.rate)
                : order.fraud?.rate !== undefined && order.fraud?.rate !== null
                ? Number(order.fraud.rate)
                : null;
        const rate = verdict === 'not_checked' ? null : (rawRate !== null && Number.isFinite(rawRate) ? rawRate : null);
        return { total, success, cancelled, rate, verdict };
    }, [customer, order.fraud, normalizedCourierCards]);

    // Our Record status count pills
    const ourOrderStatusCounts = useMemo(() => {
        const sc = customer?.status_counts;
        if (sc && typeof sc === 'object' && Object.keys(sc).length > 0) {
            return Object.entries(sc).map(([label, count]) => ({
                label,
                count: Number(count || 0),
                dot: dotToneForStatus(label),
            }));
        }
        const rows = [];
        if (Number(customer?.delivered || 0) > 0) {
            rows.push({ label: 'Delivered', count: Number(customer.delivered), dot: 'is-green' });
        }
        rows.push({ label: order.status || 'Processing', count: 1, dot: dotToneForStatus(order.status) });
        if (Number(customer?.returned || 0) > 0) {
            rows.push({ label: 'Returned', count: Number(customer.returned), dot: 'is-red' });
        }
        return rows;
    }, [customer, order.status]);

    const courierState = getSendCourierState(order);
    // Send is offered for dispatchable orders (Ready to Ship or Processing),
    // not archived, no booking/CN yet.
    const canSendCourier =
        (order.status === 'Ready to Ship' || order.status === 'Processing') && !order.archived && !courierState.booked;
    const rules = getOrderActionRules(order);
    const isWoo = Boolean(order.is_woo || order.woo_order_id || order.source === 'WooCommerce' || order.woo_status_label);
    const waUrl = formatWaUrl(order.phone);
    const fullAddressText = [order.address, order.area && !String(order.address || '').includes(order.area) ? order.area : '', order.district && !String(order.address || '').includes(order.district) ? order.district : '']
        .filter(Boolean)
        .join(', ');

    const submitOrderUpdate = (e) => {
        if (e) e.preventDefault();
        const chosenStatus = form.data.status || form.data.processing_status;
        if ((chosenStatus === 'Cancelled' || chosenStatus === 'Cancel') && !form.data.cancellation_reason) {
            setCancelOpen(true);
            return;
        }
        form.transform((d) => ({
            ...d,
            status: d.status || d.processing_status,
            processing_status: d.status || d.processing_status,
            discount: Math.max(0, Number(d.discount) || 0),
            advance_payment: Math.max(0, Number(d.advance_payment) || 0),
            delivery_charge: Math.max(0, Number(d.delivery_charge) || 0),
        }));
        form.patch(`/orders/${order.id}`, { preserveScroll: true });
    };

    const handleFillInfo = () => {
        const bestCourier =
            normalizedCourierCards
                .filter((c) => c.total > 0)
                .sort((a, b) => b.rate - a.rate || b.total - a.total)[0]?.name ||
            safeCouriers[0] ||
            'Pathao';
        form.setData((prev) => ({
            ...prev,
            delivery_method: prev.delivery_method || bestCourier,
            shipping_note: prev.shipping_note || 'Call 15 minutes before reaching gate.',
        }));
        setFilledNotice(true);
        window.setTimeout(() => setFilledNotice(false), 1800);
    };

    const handleForceRecheck = () => {
        setRecheckBusy(true);
        router.post(
            `/delivery/${order.id}/force-check`,
            {},
            {
                preserveScroll: true,
                onFinish: () => setRecheckBusy(false),
            },
        );
    };

    const handleItemQtyPrice = (item, nextQty, nextPrice) => {
        const qty = Math.max(1, Number(nextQty) || 1);
        const price = Math.max(0, Number(nextPrice) || 0);
        setItems((prev) => prev.map((it) => (it.id === item.id ? { ...it, qty, price } : it)));
        router.patch(`/orders/${order.id}/items/${item.id}`, { qty, price }, { preserveScroll: true });
    };

    const handleRemoveItem = (item) => {
        setItems((prev) => prev.filter((it) => it.id !== item.id));
        router.delete(`/orders/${order.id}/items/${item.id}`, { preserveScroll: true });
    };

    const handleAddItem = (p) => {
        setItems((prev) => {
            const exists = prev.find((i) => i.id === p.id);
            if (exists) return prev.map((i) => (i.id === p.id ? { ...i, qty: Number(i.qty || 1) + 1 } : i));
            return [
                ...prev,
                {
                    id: p.id,
                    name: p.name,
                    sku: p.sku || `SKU-${p.id}`,
                    qty: 1,
                    price: Number(p.price || 0),
                    stock: p.stock ?? true,
                    image: p.image || null,
                },
            ];
        });
        router.post(`/orders/${order.id}/items`, { product_id: p.id, qty: 1 }, { preserveScroll: true });
        setProdQuery('');
        setProdDropOpen(false);
    };

    const confirmApprove = (openNext = false) => {
        router.post(
            `/orders/${order.id}/approve`,
            { next: openNext },
            {
                preserveScroll: true,
                onFinish: () => setApproveOpen(false),
            },
        );
    };

    const confirmCancel = () => {
        form.patch(`/orders/${order.id}`, {
            preserveScroll: true,
            onSuccess: () => setCancelOpen(false),
        });
    };

    const handleAddCourierMethod = () => {
        const name = newCourierName.trim();
        if (!name) return;
        router.post(
            '/settings/courier-methods',
            { name },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setNewCourierName('');
                    setExtraDrawer(null);
                },
            },
        );
    };

    const handleChangeCourier = () => {
        if (!selectedMethodId) return;
        router.post(
            `/delivery/${order.id}/change-courier`,
            { method_id: Number(selectedMethodId) },
            { preserveScroll: true },
        );
    };

    const handleHandDeliver = async () => {
        if (handBusy) return;
        setHandBusy(true);
        try {
            const res = await fetch('/delivery/scan', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
                body: JSON.stringify({ code: order.invoice, type: 'delivered' }),
            });
            const json = await res.json().catch(() => null);
            if (res.ok && (json?.ok || json?.status === 'Delivered')) {
                form.setData('processing_status', 'Delivered');
            }
            router.reload({ preserveScroll: true });
        } catch {
            // handled by flash / reload
        } finally {
            setHandBusy(false);
        }
    };

    const sendSms = (type) => {
        router.post(`/orders/${order.id}/sms`, { type }, { preserveScroll: true });
    };

    const blockCustomer = (type) => {
        router.post(`/orders/${order.id}/block`, { type }, { preserveScroll: true });
    };

    const refundAdvance = () => {
        router.post(`/orders/${order.id}/refund-advance`, {}, { preserveScroll: true });
    };

    const handleArchiveToggle = () => {
        router.post(
            order.archived ? `/orders/${order.id}/unarchive` : `/orders/${order.id}/archive`,
            {},
            { preserveScroll: true },
        );
    };

    const confirmDelete = () => {
        router.delete(`/orders/${order.id}`, {
            data: { reason: delReason.trim() || undefined },
            onFinish: () => setDelOpen(false),
        });
    };

    const commitTag = () => {
        const val = tagDraft.trim();
        if (!val) return;
        if (!form.data.tags.includes(val)) {
            form.setData('tags', [...form.data.tags, val]);
        }
        setTagDraft('');
        setTagInputOpen(false);
    };

    const removeTag = (tg) => {
        form.setData(
            'tags',
            form.data.tags.filter((x) => x !== tg),
        );
    };

    const activities = Array.isArray(order.activities) ? order.activities : [];
    const history = Array.isArray(order.history) ? order.history : [];
    const timeline = activities.length > 0 ? activities : history;
    const totalQty = items.reduce((s, i) => s + (Number(i.qty) || 0), 0);
    const srcBadge = sourceShortCode(form.data.source || order.source, safeSources);

    return (
        <AppLayout title={`${t('Order')} ${order.invoice || ''}`}>
            <Head title={`${t('Order')} ${order.invoice || ''}`} />

            <div className="osh-page" data-testid="order-details-page">
                {/* 1. Reference Top Bar Pill Strip */}
                <header className="osh-topbar">
                    <div className="osh-top-left">
                        <Link href="/orders" className="osh-back-circle" aria-label={t('Back to List')}>
                            <ChevronLeft size={17} aria-hidden="true" />
                        </Link>
                        <div className="osh-inv-badge">
                            <span className="sn-mono">#{order.invoice}</span>
                            <CopyButton value={order.invoice} label={t('Copy invoice')} />
                        </div>
                        {isWoo && (
                            <span className="ord-woo-badge" data-testid="order-woo-badge">
                                <ShoppingBag size={10} aria-hidden="true" />
                                <span>
                                    WooCommerce{order.woo_status_label ? ` · ${order.woo_status_label}` : ''}
                                </span>
                            </span>
                        )}
                        {order.woo_order_id && (
                            <span className="osh-pill is-meta sn-mono" data-testid="order-woo-id">
                                Woo #{order.woo_order_id}
                            </span>
                        )}
                        {order.archived && <span className="osh-pill is-status-amber">{t('Archived')}</span>}
                    </div>

                    <div className="osh-top-right">
                        <span className={`osh-pill ${statusPillTone(order.status)}`}>{t(order.status || 'Processing')}</span>
                        <span className="osh-pill is-source">{srcBadge}</span>
                        <span className="osh-pill is-meta">
                            <span className="osh-meta-k">{t('Created')}</span>{' '}
                            <strong className="sn-num">{order.created_ago || toLocaleDigits(order.created || '—')}</strong>
                        </span>
                        {order.updated_ago && (
                            <span className="osh-pill is-meta">
                                <span className="osh-meta-k">{t('Updated')}</span>{' '}
                                <strong className="sn-num">{order.updated_ago}</strong>
                            </span>
                        )}
                        <a
                            href={`/orders/${order.id}/invoice`}
                            target="_blank"
                            rel="noreferrer"
                            className="osh-pill is-btn"
                        >
                            <Printer size={13} aria-hidden="true" />
                            <span>{t('Invoice')}</span>
                        </a>
                        <a
                            href={`/orders/${order.id}/packing-slip`}
                            target="_blank"
                            rel="noreferrer"
                            className="osh-pill is-btn"
                        >
                            <FileText size={13} aria-hidden="true" />
                            <span>{t('Packing Slip')}</span>
                        </a>
                        {pendingCount > 0 && (
                            <Link href="/orders/next?from=Pending" className="osh-pill is-btn">
                                <span>
                                    {t('Next')} ({fmtInt(pendingCount)})
                                </span>
                                <ArrowRight size={12} aria-hidden="true" />
                            </Link>
                        )}
                        <button
                            type="button"
                            className="osh-pill is-btn"
                            onClick={() => setSettingsOpen(true)}
                            data-testid="osh-settings-btn"
                        >
                            <Settings size={13} aria-hidden="true" />
                            <span>{t('Settings')}</span>
                        </button>
                    </div>
                </header>

                {/* 2. Two-Column Main Workspace + Right Sidebar */}
                <div className="osh-grid">
                    {/* LEFT MAIN CARD */}
                    <form onSubmit={submitOrderUpdate} className="osh-main-card">
                        {order.is_preorder && (
                            <div
                                className="mb-3 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-[12.5px] text-amber-900 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-200"
                                data-testid="osh-preorder-schedule-banner"
                            >
                                <div>
                                    <strong>{order.notify_date ? t('Scheduled Dispatch / Pre-Order') : t('Pre-Order')}</strong>
                                    {order.notify_date ? (
                                        <span>
                                            {' · '}
                                            {t('Do not dispatch before')}: <strong>{String(order.notify_date).slice(0, 10)}</strong>
                                        </span>
                                    ) : null}
                                    {order.preorder_reason ? <span> ({order.preorder_reason})</span> : null}
                                </div>
                                {order.delivery_note ? (
                                    <div className="text-[11.5px] opacity-90 whitespace-pre-line">{order.delivery_note}</div>
                                ) : null}
                            </div>
                        )}
                        {/* Row 1: Our Record + Scrollable Courier Success Rate Strip (EXACT Reference) */}
                        <section className="osh-record-row" aria-label={t('Customer Success Rate & Fraud Check')}>
                            {/* Our Record Fixed Card */}
                            <div className="osh-our-record" data-testid="our-record-card">
                                <div className="osh-our-head">
                                    <span className="osh-our-brand">
                                        <span className="osh-our-mark" aria-hidden="true">S</span>
                                        <span>{t('Our Record')}</span>
                                    </span>
                                    <button
                                        type="button"
                                        className="osh-fill-btn"
                                        onClick={handleFillInfo}
                                        data-testid="fill-info-btn"
                                    >
                                        {filledNotice ? <Check size={11} aria-hidden="true" /> : null}
                                        <span>{filledNotice ? t('Copied') : t('Fill Info')}</span>
                                    </button>
                                </div>
                                <div className="osh-our-body">
                                    <div className="osh-our-tier">
                                        <span className="osh-tier-pill">
                                            {customer?.is_returning
                                                ? t(customer?.headline || 'Repeat customer')
                                                : t('New customer')}
                                        </span>
                                        <span className="osh-tier-sub">
                                            {customer?.note
                                                ? customer.note
                                                : overallStats.total > 0
                                                ? `${fmtInt(overallStats.success)}/${fmtInt(overallStats.total)} ${t('Delivered')}`
                                                : t('No orders yet')}
                                        </span>
                                    </div>
                                    <div>
                                        <div className="osh-our-sec-lbl">{t('OUR ORDERS')}</div>
                                        <div className="osh-our-counts">
                                            {ourOrderStatusCounts.map((row) => (
                                                <div key={row.label} className="osh-our-cnt-row">
                                                    <span className="osh-our-cnt-l">
                                                        <span className={`osh-dot ${row.dot}`} aria-hidden="true" />
                                                        <span>{t(row.label)}</span>
                                                    </span>
                                                    <strong className="sn-num">{fmtInt(row.count)}</strong>
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                </div>
                            </div>

                            {/* Horizontally Scrollable Courier Cards: Overall, Pathao, Steadfast, RedX, CarryBee */}
                            <div className="osh-courier-rail-wrap">
                                {canScrollLeft && (
                                    <>
                                        <div className="osh-rail-fade is-left" aria-hidden="true" />
                                        <button
                                            type="button"
                                            className="osh-scroll-btn is-left"
                                            onClick={() => scrollRail(-1)}
                                            aria-label={t('Previous')}
                                            data-testid="courier-scroll-left"
                                        >
                                            <ChevronLeft size={15} aria-hidden="true" />
                                        </button>
                                    </>
                                )}

                                <div
                                    ref={railRef}
                                    className="osh-courier-rail"
                                    onScroll={syncRailScroll}
                                    data-testid="courier-success-rail"
                                >
                                    {/* Card 1: Overall */}
                                    {(() => {
                                        const tone = rateToneClass(overallStats.rate, overallStats.total, overallStats.verdict);
                                        return (
                                            <div className="osh-c-card" data-testid="courier-card-overall">
                                                <div className="osh-c-head is-overall">
                                                    <span className="osh-c-title">{t('Overall')}</span>
                                                    <button
                                                        type="button"
                                                        className="osh-refresh-ic"
                                                        onClick={handleForceRecheck}
                                                        title={t('Recheck')}
                                                        aria-label={t('Recheck')}
                                                        data-testid="overall-recheck-btn"
                                                    >
                                                        <RefreshCw
                                                            size={12}
                                                            className={recheckBusy ? 'osh-spin' : ''}
                                                            aria-hidden="true"
                                                        />
                                                    </button>
                                                </div>
                                                <div className="osh-c-body">
                                                    <div className="osh-c-row">
                                                        <span className="osh-c-lbl">{t('Success Rate')}</span>
                                                        <span className={`osh-c-val sn-num ${tone}`}>
                                                            {overallStats.rate !== null ? `${fmtInt(overallStats.rate)}%` : t('Not checked')}
                                                        </span>
                                                    </div>
                                                    <div className="osh-c-row">
                                                        <span className="osh-c-lbl">{t('Total')}</span>
                                                        <span className="osh-c-val sn-num">{fmtInt(overallStats.total)}</span>
                                                    </div>
                                                    <div className="osh-c-row">
                                                        <span className="osh-c-lbl">{t('Success')}</span>
                                                        <span className="osh-c-val sn-num">{fmtInt(overallStats.success)}</span>
                                                    </div>
                                                    <div className="osh-c-row">
                                                        <span className="osh-c-lbl">{t('Cancelled')}</span>
                                                        <span className="osh-c-val sn-num">{fmtInt(overallStats.cancelled)}</span>
                                                    </div>
                                                    <div className="osh-c-bar" aria-hidden="true">
                                                        <div
                                                            className={`osh-c-bar-fill ${tone}`}
                                                            style={{ width: `${overallStats.rate !== null ? Math.min(100, Math.max(0, overallStats.rate)) : 0}%` }}
                                                        />
                                                    </div>
                                                </div>
                                            </div>
                                        );
                                    })()}

                                    {/* Cards 2–5: Pathao, Steadfast, RedX, CarryBee */}
                                    {normalizedCourierCards.map((c) => {
                                        const tone = rateToneClass(c.rate, c.total);
                                        return (
                                            <div
                                                key={c.key}
                                                className="osh-c-card"
                                                data-testid={`courier-card-${c.key}`}
                                            >
                                                <div className={`osh-c-head ${c.headClass}`}>
                                                    <img
                                                        src={c.logo}
                                                        alt=""
                                                        className="osh-c-wm"
                                                        aria-hidden="true"
                                                    />
                                                    <span className="osh-c-logo-box">
                                                        <img src={c.logo} alt={c.name} />
                                                    </span>
                                                    <span className="osh-c-title">{c.name}</span>
                                                </div>
                                                <div className="osh-c-body">
                                                    <div className="osh-c-row">
                                                        <span className="osh-c-lbl">{t('Success Rate')}</span>
                                                        <span className={`osh-c-val sn-num ${tone}`}>
                                                            {c.rate !== null ? `${fmtInt(c.rate)}%` : t('Not checked')}
                                                        </span>
                                                    </div>
                                                    <div className="osh-c-row">
                                                        <span className="osh-c-lbl">{t('Total')}</span>
                                                        <span className="osh-c-val sn-num">{fmtInt(c.total)}</span>
                                                    </div>
                                                    <div className="osh-c-row">
                                                        <span className="osh-c-lbl">{t('Success')}</span>
                                                        <span className="osh-c-val sn-num">{fmtInt(c.success)}</span>
                                                    </div>
                                                    <div className="osh-c-row">
                                                        <span className="osh-c-lbl">{t('Cancelled')}</span>
                                                        <span className="osh-c-val sn-num">{fmtInt(c.cancelled)}</span>
                                                    </div>
                                                    <div className="osh-c-bar" aria-hidden="true">
                                                        <div
                                                            className={`osh-c-bar-fill ${tone}`}
                                                            style={{ width: `${c.rate !== null ? Math.min(100, Math.max(0, c.rate)) : 0}%` }}
                                                        />
                                                    </div>
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>

                                {canScrollRight && (
                                    <>
                                        <div className="osh-rail-fade is-right" aria-hidden="true" />
                                        <button
                                            type="button"
                                            className="osh-scroll-btn is-right"
                                            onClick={() => scrollRail(1)}
                                            aria-label={t('Next')}
                                            data-testid="courier-scroll-right"
                                        >
                                            <ChevronRight size={15} aria-hidden="true" />
                                        </button>
                                    </>
                                )}
                            </div>
                        </section>

                        {/* Row 2: CUSTOMER DETAILS */}
                        <section className="osh-sec-wrap">
                            <h2 className="osh-sec-title">{t('CUSTOMER DETAILS')}</h2>
                            <div className="osh-box">
                                <div className="osh-grid-3">
                                    <div className="osh-field">
                                        <label htmlFor="osh-phone" className="osh-label">
                                            {t('Mobile Number')}
                                        </label>
                                        <div className="osh-input-wrap">
                                            <input
                                                id="osh-phone"
                                                type="text"
                                                readOnly
                                                className="sn-input sn-mono"
                                                value={toLocaleDigits(order.phone || '')}
                                            />
                                            <div className="osh-inline-acts">
                                                {order.phone && (
                                                    <button
                                                        type="button"
                                                        className="osh-ic-act is-green"
                                                        onClick={() => setCallOpen(true)}
                                                        title={t('Call')}
                                                        aria-label={t('Call')}
                                                    >
                                                        <Phone size={14} aria-hidden="true" />
                                                    </button>
                                                )}
                                                {waUrl && (
                                                    <a
                                                        href={waUrl}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className="osh-ic-act is-green"
                                                        title="WhatsApp"
                                                        aria-label="WhatsApp"
                                                    >
                                                        <MessageCircle size={14} aria-hidden="true" />
                                                    </a>
                                                )}
                                                {order.phone && <CopyButton value={order.phone} label={t('Copy phone')} />}
                                            </div>
                                        </div>
                                    </div>

                                    <div className="osh-field">
                                        <label htmlFor="osh-name" className="osh-label">
                                            {t('Name')}
                                        </label>
                                        <input
                                            id="osh-name"
                                            type="text"
                                            readOnly
                                            className="sn-input"
                                            value={order.name || order.customer_name || ''}
                                        />
                                    </div>

                                    <div className="osh-field">
                                        <label htmlFor="osh-dm" className="osh-label">
                                            {t('Delivery Method')}
                                        </label>
                                        <select
                                            id="osh-dm"
                                            className="sn-select"
                                            value={form.data.delivery_method}
                                            onChange={(e) => form.setData('delivery_method', e.target.value)}
                                        >
                                            <option value="">{t('Unassigned')}</option>
                                            {safeCouriers.map((c) => (
                                                <option key={c} value={c}>
                                                    {c}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                </div>
                            </div>
                        </section>

                        {/* Row 3: SHIPPING & ADDRESS */}
                        <section className="osh-sec-wrap">
                            <h2 className="osh-sec-title">{t('SHIPPING & ADDRESS')}</h2>
                            <div className="osh-box">
                                <div className="osh-grid-3">
                                    {/* Address */}
                                    <div className="osh-field">
                                        <label htmlFor="osh-addr" className="osh-label">
                                            {t('Address')}
                                        </label>
                                        <textarea
                                            id="osh-addr"
                                            readOnly
                                            rows={3}
                                            className="sn-input osh-textarea"
                                            value={fullAddressText || '—'}
                                        />
                                    </div>

                                    {/* Shipping Note + Quick Templates */}
                                    <div className="osh-field">
                                        <div className="osh-field-head">
                                            <label htmlFor="osh-snote" className="osh-label">
                                                {t('Shipping Note')}
                                            </label>
                                            <button
                                                type="button"
                                                className="osh-mini-plus"
                                                onClick={() => setTplOpen((v) => !v)}
                                                title={t('Quick note templates')}
                                                aria-label={t('Quick note templates')}
                                            >
                                                <Plus size={13} aria-hidden="true" />
                                            </button>
                                        </div>
                                        {tplOpen && (
                                            <div className="osh-tpl-bar">
                                                {QUICK_SHIPPING_NOTES.map((tpl) => (
                                                    <button
                                                        key={tpl}
                                                        type="button"
                                                        className="osh-tpl-chip"
                                                        onClick={() => {
                                                            form.setData('shipping_note', tpl);
                                                            setTplOpen(false);
                                                        }}
                                                    >
                                                        {tpl}
                                                    </button>
                                                ))}
                                            </div>
                                        )}
                                        <textarea
                                            id="osh-snote"
                                            rows={3}
                                            maxLength={350}
                                            className="sn-input osh-textarea"
                                            placeholder={t('Enter shipping note')}
                                            value={form.data.shipping_note}
                                            onChange={(e) => form.setData('shipping_note', e.target.value)}
                                        />
                                        <span className="osh-char-cnt sn-num">
                                            {fmtInt((form.data.shipping_note || '').length)}/{fmtInt(350)}
                                        </span>
                                    </div>

                                    {/* Extra Options */}
                                    <div className="osh-field">
                                        <span className="osh-label">{t('Extra Options')}</span>
                                        <div className="osh-extra-card">
                                            <div className="osh-extra-tools">
                                                <button
                                                    type="button"
                                                    className={`osh-tool-btn ${extraDrawer === 'delivery_note' ? 'is-active' : ''}`}
                                                    onClick={() =>
                                                        setExtraDrawer((d) => (d === 'delivery_note' ? null : 'delivery_note'))
                                                    }
                                                    title={t('Delivery Note')}
                                                    aria-label={t('Delivery Note')}
                                                >
                                                    <StickyNote size={13} aria-hidden="true" />
                                                </button>
                                                <button
                                                    type="button"
                                                    className={`osh-tool-btn ${extraDrawer === 'contact' ? 'is-active' : ''}`}
                                                    onClick={() => setExtraDrawer((d) => (d === 'contact' ? null : 'contact'))}
                                                    title={t('Customer Details')}
                                                    aria-label={t('Customer Details')}
                                                >
                                                    <Mail size={13} aria-hidden="true" />
                                                </button>
                                                <button
                                                    type="button"
                                                    className="osh-tool-btn sn-num"
                                                    onClick={() => setTagInputOpen(true)}
                                                    title={t('Tags')}
                                                    aria-label={t('Tags')}
                                                >
                                                    {fmtInt(form.data.tags.length)}
                                                </button>
                                                <button
                                                    type="button"
                                                    className={`osh-tool-btn ${extraDrawer === 'custom_courier' ? 'is-active' : ''}`}
                                                    onClick={() =>
                                                        setExtraDrawer((d) => (d === 'custom_courier' ? null : 'custom_courier'))
                                                    }
                                                    title={t('Quick add custom courier...')}
                                                    aria-label={t('Quick add custom courier...')}
                                                >
                                                    <Truck size={13} aria-hidden="true" />
                                                </button>
                                            </div>

                                            <div className="osh-extra-src-row">
                                                <select
                                                    id="osh-source"
                                                    className="sn-select"
                                                    aria-label={t('Order Source')}
                                                    value={form.data.source}
                                                    onChange={(e) => form.setData('source', e.target.value)}
                                                >
                                                    {safeSources.map((s) => (
                                                        <option key={s.code || s.label} value={s.label || s.code}>
                                                            {s.label || s.code}
                                                        </option>
                                                    ))}
                                                </select>
                                                <button
                                                    type="submit"
                                                    className="osh-save-purple"
                                                    disabled={form.processing}
                                                    data-testid="osh-save-btn"
                                                >
                                                    <Save size={13} aria-hidden="true" />
                                                    <span>{form.processing ? t('Saving...') : t('Save')}</span>
                                                </button>
                                            </div>

                                            <div className="osh-switches-row">
                                                <button
                                                    type="button"
                                                    role="switch"
                                                    aria-checked={form.data.is_preorder}
                                                    className="osh-switch-card"
                                                    onClick={() => form.setData('is_preorder', !form.data.is_preorder)}
                                                    data-testid="switch-preorder"
                                                >
                                                    <span>{t('Preorder')}</span>
                                                    <span className={`osh-switch-track ${form.data.is_preorder ? 'is-on' : ''}`}>
                                                        <span className="osh-switch-thumb" />
                                                    </span>
                                                </button>

                                                <button
                                                    type="button"
                                                    role="switch"
                                                    aria-checked={form.data.cross_sale}
                                                    className="osh-switch-card"
                                                    onClick={() => form.setData('cross_sale', !form.data.cross_sale)}
                                                    data-testid="switch-cross-sale"
                                                >
                                                    <span>{t('Cross Sale')}</span>
                                                    <span className={`osh-switch-track ${form.data.cross_sale ? 'is-on' : ''}`}>
                                                        <span className="osh-switch-thumb" />
                                                    </span>
                                                </button>
                                            </div>

                                            {extraDrawer === 'delivery_note' && (
                                                <div className="osh-extra-drawer">
                                                    <label htmlFor="osh-dnote" className="osh-ctrl-lbl">
                                                        {t('Delivery Note')}
                                                    </label>
                                                    <input
                                                        id="osh-dnote"
                                                        className="sn-input"
                                                        style={{ fontSize: 12, padding: '6px 9px' }}
                                                        value={form.data.delivery_note}
                                                        onChange={(e) => form.setData('delivery_note', e.target.value)}
                                                        placeholder={t('Delivery Note')}
                                                    />
                                                </div>
                                            )}

                                            {extraDrawer === 'contact' && (
                                                <div className="osh-extra-drawer" style={{ fontSize: 11.5, color: 'var(--mut)' }}>
                                                    {order.email && (
                                                        <div>
                                                            <strong>{t('Email')}:</strong> {order.email}
                                                        </div>
                                                    )}
                                                    {order.alt_phone && (
                                                        <div>
                                                            <strong>Alt:</strong>{' '}
                                                            <span className="sn-mono">{toLocaleDigits(order.alt_phone)}</span>
                                                        </div>
                                                    )}
                                                    <div>
                                                        <strong>Zone:</strong> {order.zone || 'Inside Dhaka'}
                                                    </div>
                                                </div>
                                            )}

                                            {extraDrawer === 'custom_courier' && (
                                                <div className="osh-extra-drawer">
                                                    <label htmlFor="osh-add-cm" className="osh-ctrl-lbl">
                                                        {t('Quick add custom courier...')}
                                                    </label>
                                                    <div style={{ display: 'flex', gap: 5 }}>
                                                        <input
                                                            id="osh-add-cm"
                                                            className="sn-input"
                                                            style={{ fontSize: 12, padding: '5px 8px' }}
                                                            value={newCourierName}
                                                            onChange={(e) => setNewCourierName(e.target.value)}
                                                            placeholder="e.g. Sundarban"
                                                        />
                                                        <button
                                                            type="button"
                                                            className="sn-btn sn-btn-sm"
                                                            onClick={handleAddCourierMethod}
                                                        >
                                                            <Plus size={12} aria-hidden="true" />
                                                        </button>
                                                    </div>
                                                </div>
                                            )}
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </section>

                        {/* Row 4: Add products */}
                        <section className="osh-panel">
                            <div>
                                <h2 className="osh-panel-title">{t('Add products')}</h2>
                                <p className="osh-panel-sub">{t('Search by product name and SKU')}</p>
                            </div>
                            <div className="osh-prod-search-box">
                                <Search size={15} className="osh-prod-search-ic" aria-hidden="true" />
                                <input
                                    type="search"
                                    className="osh-prod-search-inp"
                                    value={prodQuery}
                                    onFocus={() => setProdDropOpen(true)}
                                    onChange={(e) => {
                                        setProdQuery(e.target.value);
                                        setProdDropOpen(true);
                                    }}
                                    placeholder={t('Search and add products')}
                                    aria-label={t('Add products')}
                                />
                                <ChevronDown size={15} className="osh-prod-search-chev" aria-hidden="true" />
                            </div>

                            {prodDropOpen && filteredProducts.length > 0 && (
                                <div className="osh-prod-dropdown">
                                    {filteredProducts.map((p) => (
                                        <button
                                            key={p.id}
                                            type="button"
                                            className="osh-prod-opt"
                                            onClick={() => handleAddItem(p)}
                                        >
                                            <div style={{ minWidth: 0 }}>
                                                <div style={{ fontWeight: 700 }}>{p.name}</div>
                                                <div style={{ fontSize: 11.5, color: 'var(--mut)' }}>
                                                    {p.sku ? `${p.sku} · ` : ''}
                                                    {t('Stock')}: <span className="sn-num">{fmtInt(p.stock ?? 0)}</span>
                                                </div>
                                            </div>
                                            <span
                                                className="sn-num"
                                                style={{ fontWeight: 800, color: 'var(--sn-acc)', whiteSpace: 'nowrap' }}
                                            >
                                                + {fmt(p.price)}
                                            </span>
                                        </button>
                                    ))}
                                </div>
                            )}
                        </section>

                        {/* Row 5: Ordered Products */}
                        <section className="osh-panel">
                            <div className="osh-panel-head">
                                <h2 className="osh-panel-title">
                                    <span>{t('Ordered Products')}</span>
                                    <span className="osh-cnt-badge sn-num">{fmtInt(totalQty)}</span>
                                </h2>
                                <span className="osh-panel-sub sn-num">{fmt(totals.sub)}</span>
                            </div>

                            {items.length === 0 ? (
                                <div className="osh-alert-strip">
                                    <span>{t('No items on this order.')}</span>
                                </div>
                            ) : (
                                <div className="osh-items-grid">
                                    {items.map((it) => {
                                        const lineTotal = (Number(it.qty) || 0) * (Number(it.price) || 0);
                                        return (
                                            <div key={it.id} className="osh-item-card">
                                                <button
                                                    type="button"
                                                    className="osh-item-del"
                                                    onClick={() => handleRemoveItem(it)}
                                                    aria-label={`${t('Remove')} ${it.name}`}
                                                >
                                                    <Trash2 size={14} aria-hidden="true" />
                                                </button>

                                                <div className="osh-item-top">
                                                    <div className="osh-item-thumb">
                                                        {it.image ? (
                                                            <img src={it.image} alt={it.name} />
                                                        ) : (
                                                            <Package size={22} aria-hidden="true" />
                                                        )}
                                                    </div>
                                                    <div className="osh-item-meta">
                                                        <div className="osh-item-name">
                                                            {it.name}
                                                            {it.variant_name ? ` (${it.variant_name})` : ''}
                                                        </div>
                                                        <div className="osh-item-sub">
                                                            {showSkuInItems && it.sku && <span className="sn-mono">{it.sku}</span>}
                                                            <span className="sn-num">{fmt(it.price)}</span>
                                                            {typeof it.stock === 'number' && (
                                                                <span className="osh-stock-tag sn-num">
                                                                    {t('Stock')}: {fmtInt(it.stock)}
                                                                </span>
                                                            )}
                                                        </div>
                                                    </div>
                                                </div>

                                                <div className="osh-item-controls">
                                                    <div className="osh-ctrl-col">
                                                        <span className="osh-ctrl-lbl">{t('Qty')}</span>
                                                        <div className="osh-stepper">
                                                            <button
                                                                type="button"
                                                                aria-label={`Decrease quantity ${it.name}`}
                                                                onClick={() =>
                                                                    handleItemQtyPrice(it, Math.max(1, Number(it.qty || 1) - 1), it.price)
                                                                }
                                                            >
                                                                −
                                                            </button>
                                                            <input
                                                                type="number"
                                                                min={1}
                                                                aria-label={`${t('Quantity')} ${it.name}`}
                                                                className="sn-num"
                                                                value={it.qty}
                                                                onChange={(e) => handleItemQtyPrice(it, e.target.value, it.price)}
                                                            />
                                                            <button
                                                                type="button"
                                                                aria-label={`Increase quantity ${it.name}`}
                                                                onClick={() => handleItemQtyPrice(it, Number(it.qty || 1) + 1, it.price)}
                                                            >
                                                                +
                                                            </button>
                                                        </div>
                                                    </div>

                                                    <div className="osh-ctrl-col">
                                                        <span className="osh-ctrl-lbl">{t('Unit Price')}</span>
                                                        <div className="osh-stepper">
                                                            <button
                                                                type="button"
                                                                aria-label={`Decrease price ${it.name}`}
                                                                onClick={() =>
                                                                    handleItemQtyPrice(it, it.qty, Math.max(0, Number(it.price || 0) - 10))
                                                                }
                                                            >
                                                                −
                                                            </button>
                                                            <input
                                                                type="number"
                                                                min={0}
                                                                aria-label={`${t('Unit Price')} ${it.name}`}
                                                                className="sn-num"
                                                                value={it.price}
                                                                onChange={(e) => handleItemQtyPrice(it, it.qty, e.target.value)}
                                                            />
                                                            <button
                                                                type="button"
                                                                aria-label={`Increase price ${it.name}`}
                                                                onClick={() => handleItemQtyPrice(it, it.qty, Number(it.price || 0) + 10)}
                                                            >
                                                                +
                                                            </button>
                                                        </div>
                                                    </div>

                                                    <div className="osh-ctrl-col">
                                                        <span className="osh-ctrl-lbl">{t('Total')}</span>
                                                        <div className="osh-total-ro sn-num">{fmt(lineTotal)}</div>
                                                    </div>
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>
                            )}
                        </section>

                        {/* Row 6: ORDER TOTAL (5-Column Reference Strip) */}
                        <section className="osh-sec-wrap">
                            <h2 className="osh-sec-title">{t('ORDER TOTAL')}</h2>
                            <div className="osh-box">
                                <div className="osh-totals-5">
                                    <div className="osh-tot-field">
                                        <label htmlFor="osh-disc">{t('Discount')}</label>
                                        <input
                                            id="osh-disc"
                                            type="text"
                                            inputMode="decimal"
                                            placeholder="0"
                                            className="sn-input sn-num"
                                            style={{ background: 'var(--card)' }}
                                            value={form.data.discount}
                                            onChange={(e) => form.setData('discount', sanitizeNumericInput(e.target.value))}
                                        />
                                    </div>

                                    <div className="osh-tot-field">
                                        <label htmlFor="osh-adv">{t('Advance')}</label>
                                        <input
                                            id="osh-adv"
                                            type="text"
                                            inputMode="decimal"
                                            placeholder="0"
                                            className="sn-input sn-num"
                                            style={{ background: 'var(--card)' }}
                                            value={form.data.advance_payment}
                                            onChange={(e) =>
                                                form.setData('advance_payment', sanitizeNumericInput(e.target.value))
                                            }
                                        />
                                    </div>

                                    <div className="osh-tot-field">
                                        <label>{t('Sub Total')}</label>
                                        <div className="osh-tot-ro sn-num">{fmt(totals.sub)}</div>
                                    </div>

                                    <div className="osh-tot-field">
                                        <label htmlFor="osh-dc">{t('Delivery Charge')}</label>
                                        <input
                                            id="osh-dc"
                                            type="text"
                                            inputMode="decimal"
                                            placeholder="0"
                                            className="sn-input sn-num"
                                            style={{ background: 'var(--card)' }}
                                            value={form.data.delivery_charge}
                                            onChange={(e) =>
                                                form.setData('delivery_charge', sanitizeNumericInput(e.target.value))
                                            }
                                        />
                                    </div>

                                    <div className="osh-tot-field is-grand">
                                        <label>{t('Grand Total')}</label>
                                        <div className="osh-grand-box sn-num">
                                            <span>{fmt(totals.grand)}</span>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </section>

                        {/* Advance Overpayment Alert */}
                        {totals.overpaid > 0 && (
                            <div className="osh-alert-strip" role="alert">
                                <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                                    <AlertTriangle size={15} aria-hidden="true" />
                                    <span>
                                        <strong>{t('Advance overpayment detected')}:</strong>{' '}
                                        {t('Advance paid exceeds grand total by')}{' '}
                                        <strong className="sn-num">{fmt(totals.overpaid)}</strong>.
                                    </span>
                                </div>
                                <button type="button" className="sn-btn sn-btn-sm" onClick={refundAdvance}>
                                    {t('Refund Advance')}
                                </button>
                            </div>
                        )}

                        {/* Row 7: Full-Width Bottom Action Button */}
                        <div className="osh-bottom-bar">
                            {order.status === 'Pending' && !order.archived ? (
                                <button
                                    type="button"
                                    className="osh-approve-cta"
                                    onClick={() => setApproveOpen(true)}
                                    data-testid="osh-approve-cta"
                                >
                                    <Check size={17} strokeWidth={2.5} aria-hidden="true" />
                                    <span className="sn-num">
                                        {t('Approve Order')} ({fmt(totals.due)})
                                    </span>
                                </button>
                            ) : !order.archived && courierState.visible && courierState.isRetry ? (
                                <button
                                    type="button"
                                    className="osh-courier-cta is-retry"
                                    onClick={() => router.post(`/delivery/${order.id}/retry`, {}, { preserveScroll: true })}
                                >
                                    <RefreshCw size={16} aria-hidden="true" />
                                    <span>{t('Retry Booking')}</span>
                                </button>
                            ) : canSendCourier ? (
                                <button
                                    type="button"
                                    className="osh-courier-cta"
                                    onClick={() => setSendOpen(true)}
                                    data-testid="detail-send-courier"
                                >
                                    <Send size={15} aria-hidden="true" />
                                    <span className="sn-num">
                                        {t('Send to Courier')} ({t('COD')} {fmt(totals.due)})
                                    </span>
                                </button>
                            ) : null}

                            <div className="osh-bottom-sub-acts">
                                <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
                                    {deliverableByHand && (
                                        <button
                                            type="button"
                                            className="sn-btn sn-btn-sm"
                                            disabled={handBusy}
                                            onClick={handleHandDeliver}
                                        >
                                            <Hand size={13} aria-hidden="true" />
                                            <span>{handBusy ? t('Updating...') : t('Mark Hand Delivered')}</span>
                                        </button>
                                    )}
                                    {order.status !== 'Pending' && !order.archived && (
                                        <button
                                            type="button"
                                            className="sn-btn sn-btn-sm"
                                            onClick={() => setApproveOpen(true)}
                                        >
                                            <CheckCircle2 size={13} aria-hidden="true" />
                                            <span>{t('Approve & Next')}</span>
                                        </button>
                                    )}
                                </div>
                                <button type="submit" className="sn-btn sn-btn-sm" disabled={form.processing}>
                                    <Save size={13} aria-hidden="true" />
                                    <span>{form.processing ? t('Saving...') : t('Save Changes')}</span>
                                </button>
                            </div>
                        </div>
                    </form>

                    {/* RIGHT SIDEBAR — 4 Reference Stacked Cards */}
                    <aside className="osh-sidebar">
                        {/* Card 1: ORDER SUMMARY */}
                        <section className="osh-side-card">
                            <div className="osh-side-head">
                                <h2 className="osh-side-title">{t('ORDER SUMMARY')}</h2>
                                <span className="sn-mono" style={{ fontSize: 11.5, color: 'var(--mut)', fontWeight: 700 }}>
                                    #{order.invoice}
                                </span>
                            </div>

                            <div className="osh-sum-meta">
                                <div>
                                    <div className="osh-sum-k">{t('Date')}</div>
                                    <div className="osh-sum-v sn-num">
                                        {toLocaleDigits(order.created || '—')}
                                        {order.created_time ? `, ${toLocaleDigits(order.created_time)}` : ''}
                                    </div>
                                </div>
                                <div>
                                    <div className="osh-sum-k">{t('Status')}</div>
                                    <div className="osh-sum-v">{t(order.status || 'Processing')}</div>
                                </div>
                                <div>
                                    <div className="osh-sum-k">{t('Payment')}</div>
                                    <div className="osh-sum-v">
                                        {order.payment_method || (totals.advance > 0 ? 'Advance + COD' : 'COD')}
                                    </div>
                                </div>
                                <div>
                                    <div className="osh-sum-k">{t('Source')}</div>
                                    <div className="osh-sum-v" style={{ display: 'inline-flex', alignItems: 'center', gap: 4 }}>
                                        <Globe size={12} style={{ color: 'var(--mut)' }} aria-hidden="true" />
                                        <span>{form.data.source || order.source || 'WEB'}</span>
                                    </div>
                                </div>
                            </div>

                            {/* Totals Box */}
                            <div className="osh-sum-totals">
                                <div className="osh-sum-row">
                                    <span>{t('Subtotal')}</span>
                                    <strong className="sn-num">{fmt(totals.sub)}</strong>
                                </div>
                                <div className="osh-sum-row">
                                    <span>{t('Delivery')}</span>
                                    <strong className="sn-num">{fmt(totals.shipping)}</strong>
                                </div>
                                {totals.discount > 0 && (
                                    <div className="osh-sum-row">
                                        <span>{t('Discount')}</span>
                                        <strong className="sn-num" style={{ color: 'var(--ok)' }}>
                                            −{fmt(totals.discount)}
                                        </strong>
                                    </div>
                                )}
                                {totals.advance > 0 && (
                                    <div className="osh-sum-row">
                                        <span>{t('Advance')}</span>
                                        <strong className="sn-num">−{fmt(totals.advance)}</strong>
                                    </div>
                                )}
                                <div className="osh-sum-row is-total">
                                    <span>{t('Total')}</span>
                                    <span className="sn-num">{fmt(totals.grand)}</span>
                                </div>
                                <div className="osh-sum-row is-cod">
                                    <span>{t('COD Due')}</span>
                                    <span className="sn-num">{fmt(totals.due)}</span>
                                </div>
                            </div>

                            {/* IP Location + Mobile/Device Block Box */}
                            <div className="osh-sec-box">
                                <div className="osh-ip-card">
                                    <div className="osh-ip-top">
                                        <span className="osh-ip-pin">
                                            <MapPin size={15} aria-hidden="true" />
                                        </span>
                                        <div style={{ minWidth: 0 }}>
                                            <div style={{ fontSize: 11, color: 'var(--mut)' }}>{t('IP location')}</div>
                                            <div style={{ fontSize: 12.5, fontWeight: 700, color: 'var(--ink)' }}>
                                                {order.ip_location || order.area || t('Not available')}
                                            </div>
                                        </div>
                                    </div>
                                    <div className="osh-ip-foot">
                                        <span>
                                            IP <strong className="sn-mono">{order.ip || '—'}</strong>
                                        </span>
                                        {order.ip && (
                                            <button
                                                type="button"
                                                className="osh-block-pill"
                                                onClick={() => blockCustomer('ip')}
                                            >
                                                <Ban size={11} aria-hidden="true" />
                                                <span>{t('Block')}</span>
                                            </button>
                                        )}
                                    </div>
                                </div>

                                <div className="osh-block-row">
                                    <span>
                                        {t('Mobile')}: <strong className="sn-mono">{toLocaleDigits(order.phone || '—')}</strong>
                                    </span>
                                    {order.phone && (
                                        <button
                                            type="button"
                                            className="osh-block-pill"
                                            onClick={() => blockCustomer('phone')}
                                        >
                                            <Ban size={11} aria-hidden="true" />
                                            <span>{t('Block')}</span>
                                        </button>
                                    )}
                                </div>

                                <div className="osh-block-row">
                                    <span>
                                        {t('Device')}: <strong>{order.device || '—'}</strong>
                                    </span>
                                    {order.device && (
                                        <button
                                            type="button"
                                            className="osh-block-pill"
                                            onClick={() => blockCustomer('device')}
                                        >
                                            <Ban size={11} aria-hidden="true" />
                                            <span>{t('Block')}</span>
                                        </button>
                                    )}
                                </div>
                            </div>

                            {/* Compact Order Items Mini-List */}
                            <div className="osh-our-sec-lbl" style={{ marginBottom: 6 }}>
                                {t('ORDER ITEMS')}
                            </div>
                            <div className="osh-mini-items">
                                {items.length === 0 ? (
                                    <div style={{ fontSize: 12, color: 'var(--bad)' }}>{t('No items on this order.')}</div>
                                ) : (
                                    items.map((it) => (
                                        <div key={it.id} className="osh-mini-item">
                                            <div style={{ minWidth: 0 }}>
                                                <div style={{ fontWeight: 700, color: 'var(--ink)' }}>{it.name}</div>
                                                <div style={{ fontSize: 11.5, color: 'var(--mut)' }} className="sn-num">
                                                    {fmt(it.price)}
                                                </div>
                                            </div>
                                            <span
                                                className="sn-num"
                                                style={{ fontWeight: 800, color: 'var(--sn-acc)', whiteSpace: 'nowrap' }}
                                            >
                                                {fmtInt(it.qty)}×
                                            </span>
                                        </div>
                                    ))
                                )}
                            </div>

                            {/* Courier Dispatch Mini-Block */}
                            <div style={{ paddingTop: 10, borderTop: '1px solid var(--line)' }}>
                                {order.tracking_id ? (
                                    <div className="ord-booking-cn" style={{ margin: '0 0 8px' }}>
                                        <span className="ord-booking-cn-lbl">
                                            {order.courier_label || order.courier_name} · {t('Tracking ID')}
                                        </span>
                                        <div className="ord-booking-cn-row">
                                            <b className="sn-mono">{order.tracking_id}</b>
                                            <CopyButton value={order.tracking_id} label={t('Copy tracking ID')} />
                                        </div>
                                    </div>
                                ) : null}

                                {courierMethods.length > 0 && (
                                    <div style={{ display: 'flex', gap: 6, marginBottom: 8 }}>
                                        <select
                                            className="sn-select"
                                            style={{ fontSize: 12, height: 34, padding: '4px 8px' }}
                                            aria-label={t('Courier method')}
                                            value={selectedMethodId}
                                            onChange={(e) => setSelectedMethodId(e.target.value)}
                                        >
                                            {courierMethods.map((m) => (
                                                <option key={m.id} value={String(m.id)}>
                                                    {m.label || m.name}
                                                </option>
                                            ))}
                                        </select>
                                        <button type="button" className="sn-btn sn-btn-sm" onClick={handleChangeCourier}>
                                            {t('Change')}
                                        </button>
                                    </div>
                                )}

                                <Link
                                    href="/settings"
                                    style={{
                                        display: 'block',
                                        textAlign: 'center',
                                        fontSize: 11.5,
                                        color: 'var(--mut)',
                                        textDecoration: 'underline',
                                    }}
                                >
                                    {t('Manage courier settings')}
                                </Link>
                            </div>
                        </section>

                        {/* Card 2: ORDER TAGS */}
                        <section className="osh-side-card">
                            <div className="osh-side-head">
                                <h2 className="osh-side-title">{t('ORDER TAGS')}</h2>
                            </div>
                            <div className="osh-tags-wrap">
                                {form.data.tags.map((tg) => (
                                    <span key={tg} className="osh-tag-pill">
                                        <Tag size={11} aria-hidden="true" />
                                        <span>{tg}</span>
                                        <button
                                            type="button"
                                            onClick={() => removeTag(tg)}
                                            aria-label={`${t('Remove')} ${tg}`}
                                        >
                                            <X size={11} aria-hidden="true" />
                                        </button>
                                    </span>
                                ))}
                                <button
                                    type="button"
                                    className="osh-mini-plus"
                                    onClick={() => setTagInputOpen((v) => !v)}
                                    aria-label={t('Add tag')}
                                    data-testid="osh-add-tag-btn"
                                >
                                    <Plus size={13} aria-hidden="true" />
                                </button>
                            </div>
                            {tagInputOpen && (
                                <div style={{ display: 'flex', gap: 6, marginTop: 8 }}>
                                    <input
                                        type="text"
                                        className="sn-input"
                                        style={{ fontSize: 12, padding: '6px 9px' }}
                                        value={tagDraft}
                                        onChange={(e) => setTagDraft(e.target.value)}
                                        onKeyDown={(e) => {
                                            if (e.key === 'Enter') {
                                                e.preventDefault();
                                                commitTag();
                                            }
                                        }}
                                        placeholder={t('Type tag and press Enter...')}
                                        autoFocus
                                    />
                                    <button type="button" className="sn-btn sn-btn-pri sn-btn-sm" onClick={commitTag}>
                                        {t('Add')}
                                    </button>
                                </div>
                            )}
                        </section>

                        {/* Card 3: ORDER ACTIONS */}
                        <section className="osh-side-card">
                            <div className="osh-side-head">
                                <h2 className="osh-side-title">{t('ORDER ACTIONS')}</h2>
                            </div>

                            <div className="osh-status-row">
                                <select
                                    aria-label={t('Change status')}
                                    className="sn-select"
                                    value={form.data.status || form.data.processing_status}
                                    onChange={(e) => {
                                        const v = e.target.value;
                                        form.setData((prev) => ({ ...prev, status: v, processing_status: v }));
                                        if (v === 'Cancelled' || v === 'Cancel') setCancelOpen(true);
                                    }}
                                    data-testid="osh-status-select"
                                >
                                    {statusChoices.map((st) => (
                                        <option key={st} value={st}>
                                            {t(st)}
                                        </option>
                                    ))}
                                </select>
                                <button
                                    type="button"
                                    className="osh-update-btn"
                                    disabled={form.processing}
                                    onClick={() => submitOrderUpdate()}
                                    data-testid="osh-update-status-btn"
                                >
                                    {t('Update')}
                                </button>
                            </div>

                            <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap', alignItems: 'center' }}>
                                <Link href="/orders" className="osh-back-list-btn">
                                    <ArrowLeft size={13} aria-hidden="true" />
                                    <span>{t('Back to List')}</span>
                                </Link>
                                <Link
                                    href={`/orders/super-edit?invoice=${encodeURIComponent(order.invoice || '')}`}
                                    className="osh-back-list-btn"
                                >
                                    <Wrench size={12} aria-hidden="true" />
                                    <span>{t('Super Edit')}</span>
                                </Link>
                            </div>

                            {/* Internal Note Box */}
                            <div className="osh-note-box">
                                <label htmlFor="osh-note" className="osh-label">
                                    {t('Note')}
                                </label>
                                <textarea
                                    id="osh-note"
                                    rows={3}
                                    className="sn-input osh-textarea"
                                    style={{ minHeight: 72, background: 'var(--card)' }}
                                    value={form.data.note}
                                    onChange={(e) => form.setData('note', e.target.value)}
                                />
                                <div>
                                    <button
                                        type="button"
                                        className="sn-btn sn-btn-sm"
                                        disabled={form.processing}
                                        onClick={() => submitOrderUpdate()}
                                    >
                                        {t('Add Note')}
                                    </button>
                                </div>
                            </div>

                            {/* SMS Action Buttons */}
                            <div className="osh-sms-stack">
                                <button type="button" className="osh-sms-btn" onClick={() => sendSms('reminder')}>
                                    <MessageSquare size={14} style={{ color: 'var(--sn-acc)' }} aria-hidden="true" />
                                    <span>{t('Send Reminder SMS')}</span>
                                </button>
                                <button type="button" className="osh-sms-btn" onClick={() => sendSms('advance')}>
                                    <MessageSquare size={14} style={{ color: 'var(--sn-acc)' }} aria-hidden="true" />
                                    <span>{t('Send Advance SMS')}</span>
                                </button>
                                <button type="button" className="osh-sms-btn" onClick={() => sendSms('confirm')}>
                                    <MessageSquare size={14} style={{ color: 'var(--sn-acc)' }} aria-hidden="true" />
                                    <span>{t('Send Confirmation SMS')}</span>
                                </button>
                            </div>

                            {/* Archive / Delete Safe Rules Footer */}
                            <div
                                style={{
                                    display: 'flex',
                                    gap: 6,
                                    marginTop: 10,
                                    paddingTop: 10,
                                    borderTop: '1px solid var(--line)',
                                    flexWrap: 'wrap',
                                }}
                            >
                                <button type="button" className="sn-btn sn-btn-sm" onClick={handleArchiveToggle}>
                                    {order.archived ? (
                                        <ArchiveRestore size={13} aria-hidden="true" />
                                    ) : (
                                        <Archive size={13} aria-hidden="true" />
                                    )}
                                    <span>{order.archived ? t('Unarchive') : t('Archive')}</span>
                                </button>
                                {rules.canDelete && (
                                    <button
                                        type="button"
                                        className="sn-btn sn-btn-sm"
                                        style={{ color: 'var(--bad)', borderColor: 'rgba(220, 38, 38, 0.3)' }}
                                        onClick={() => setDelOpen(true)}
                                    >
                                        <Trash2 size={13} aria-hidden="true" />
                                        <span>{t('Delete')}</span>
                                    </button>
                                )}
                            </div>
                        </section>

                        {/* Card 4: Activity Log */}
                        <section className="osh-side-card">
                            <div className="osh-side-head">
                                <h2 className="osh-side-title">{t('Activity Log')}</h2>
                            </div>
                            {timeline.length === 0 ? (
                                <p className="osh-panel-sub">{t('No activity recorded yet.')}</p>
                            ) : (
                                <div className="osh-act-list">
                                    {timeline.map((ev, idx) => (
                                        <div key={idx} className="osh-act-item">
                                            <div className="osh-act-meta">
                                                <span className="sn-num">{ev.date || ''}</span>
                                                {ev.time && <span className="sn-num">· {ev.time}</span>}
                                                <span className="osh-act-avatar">
                                                    {ev.staff || (order.processed_by ? order.processed_by.slice(0, 2).toUpperCase() : 'SB')}
                                                </span>
                                            </div>
                                            <div className="osh-act-text">{ev.text}</div>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </section>
                    </aside>
                </div>
            </div>

            {/* Approve Confirmation Modal */}
            {approveOpen && (
                <div className="overlay" onClick={() => setApproveOpen(false)} role="presentation">
                    <div
                        className="modal"
                        style={{ maxWidth: 440, width: '100%' }}
                        role="dialog"
                        aria-modal="true"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="ord-modal-head">
                            <div>
                                <h3 className="ord-modal-title">{t('Approve Order')}</h3>
                                <p className="ord-modal-sub">
                                    {order.invoice} · {order.name} · <strong className="sn-num">{fmt(totals.due)}</strong>
                                </p>
                            </div>
                            <button
                                type="button"
                                className="ord-icon-x"
                                onClick={() => setApproveOpen(false)}
                                aria-label={t('Close')}
                            >
                                <X size={16} />
                            </button>
                        </div>
                        <p className="ord-sub" style={{ marginBottom: 14 }}>
                            {t('Approving moves this order to Processing so your team can pack and book it with a courier.')}
                        </p>
                        <div style={{ display: 'flex', justifyContent: 'flex-end', gap: 8, flexWrap: 'wrap' }}>
                            <button type="button" className="sn-btn" onClick={() => setApproveOpen(false)}>
                                {t('Cancel')}
                            </button>
                            <button type="button" className="sn-btn" onClick={() => confirmApprove(false)}>
                                {t('Approve')}
                            </button>
                            <button type="button" className="sn-btn sn-btn-pri" onClick={() => confirmApprove(true)}>
                                <CheckCircle2 size={14} aria-hidden="true" />
                                <span>{t('Approve & Next')}</span>
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {/* Cancel Reason Modal */}
            {cancelOpen && (
                <div className="overlay" onClick={() => setCancelOpen(false)} role="presentation">
                    <div
                        className="modal"
                        style={{ maxWidth: 440, width: '100%' }}
                        role="dialog"
                        aria-modal="true"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="ord-modal-head">
                            <div>
                                <h3 className="ord-modal-title">{t('Cancellation Reason')}</h3>
                                <p className="ord-modal-sub">{t('Choose why this order is being cancelled.')}</p>
                            </div>
                            <button
                                type="button"
                                className="ord-icon-x"
                                onClick={() => setCancelOpen(false)}
                                aria-label={t('Close')}
                            >
                                <X size={16} />
                            </button>
                        </div>
                        <div className="ord-field" style={{ marginBottom: 14 }}>
                            <label htmlFor="sh-cancel-r">{t('Reason')}</label>
                            <select
                                id="sh-cancel-r"
                                className="sn-select"
                                value={form.data.cancellation_reason}
                                onChange={(e) => form.setData('cancellation_reason', e.target.value)}
                            >
                                <option value="">{t('Select reason...')}</option>
                                {(cancelReasons || []).map((r) => (
                                    <option key={r} value={r}>
                                        {t(r)}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div style={{ display: 'flex', justifyContent: 'flex-end', gap: 8 }}>
                            <button type="button" className="sn-btn" onClick={() => setCancelOpen(false)}>
                                {t('Back')}
                            </button>
                            <button
                                type="button"
                                className="sn-btn sn-btn-pri"
                                disabled={!form.data.cancellation_reason}
                                onClick={confirmCancel}
                            >
                                {t('Confirm Cancellation')}
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {/* Order Form Settings Modal */}
            {settingsOpen && (
                <div className="overlay" onClick={() => setSettingsOpen(false)} role="presentation">
                    <div
                        className="modal"
                        style={{ maxWidth: 420, width: '100%' }}
                        role="dialog"
                        aria-modal="true"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="ord-modal-head">
                            <div>
                                <h3 className="ord-modal-title">{t('Order Form Settings')}</h3>
                                <p className="ord-modal-sub">{t('Customize what appears on this order workspace.')}</p>
                            </div>
                            <button
                                type="button"
                                className="ord-icon-x"
                                onClick={() => setSettingsOpen(false)}
                                aria-label={t('Close')}
                            >
                                <X size={16} />
                            </button>
                        </div>
                        <label
                            style={{
                                display: 'flex',
                                alignItems: 'center',
                                justifyContent: 'space-between',
                                padding: '10px 12px',
                                borderRadius: 10,
                                border: '1px solid var(--line)',
                                marginBottom: 12,
                                cursor: 'pointer',
                                fontSize: 13,
                                fontWeight: 600,
                            }}
                        >
                            <span>{t('Show product SKU in Ordered Products')}</span>
                            <input
                                type="checkbox"
                                checked={showSkuInItems}
                                onChange={(e) => setShowSkuInItems(e.target.checked)}
                            />
                        </label>
                        <div style={{ display: 'flex', justifyContent: 'flex-end', gap: 8 }}>
                            <Link href="/settings" className="sn-btn sn-btn-sm">
                                {t('Manage courier settings')}
                            </Link>
                            <button type="button" className="sn-btn sn-btn-pri sn-btn-sm" onClick={() => setSettingsOpen(false)}>
                                {t('Done')}
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {/* Delete Order Modal */}
            {delOpen && (
                <div className="overlay" onClick={() => setDelOpen(false)} role="presentation">
                    <div
                        className="modal"
                        style={{ maxWidth: 440, width: '100%' }}
                        role="dialog"
                        aria-modal="true"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="ord-modal-head">
                            <div>
                                <h3 className="ord-modal-title">{t('Delete Order')}</h3>
                                <p className="ord-modal-sub">
                                    {order.invoice} · {order.name}
                                </p>
                            </div>
                            <button
                                type="button"
                                className="ord-icon-x"
                                onClick={() => setDelOpen(false)}
                                aria-label={t('Close')}
                            >
                                <X size={16} />
                            </button>
                        </div>
                        {rules.needsDeleteReason && (
                            <div className="ord-field" style={{ marginBottom: 14 }}>
                                <label htmlFor="sh-del-r">{t('Reason for deletion (required)')}</label>
                                <input
                                    id="sh-del-r"
                                    className="sn-input"
                                    value={delReason}
                                    onChange={(e) => setDelReason(e.target.value)}
                                    placeholder={t('e.g., Duplicate order, customer cancelled...')}
                                />
                            </div>
                        )}
                        <div style={{ display: 'flex', justifyContent: 'flex-end', gap: 8 }}>
                            <button type="button" className="sn-btn" onClick={() => setDelOpen(false)}>
                                {t('Cancel')}
                            </button>
                            <button
                                type="button"
                                className="sn-btn"
                                style={{ background: 'var(--bad)', borderColor: 'var(--bad)', color: '#ffffff' }}
                                disabled={rules.needsDeleteReason && !delReason.trim()}
                                onClick={confirmDelete}
                            >
                                {t('Confirm Delete')}
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {/* Send to Courier Modal */}
            <SendCourierModal
                open={sendOpen}
                onClose={() => setSendOpen(false)}
                order={{
                    ...order,
                    cod: totals.due,
                    due: totals.due,
                    total: totals.grand,
                    shipping_note: form.data.shipping_note,
                    delivery_note: form.data.delivery_note,
                }}
                methods={courierMethods}
                unconnected={unconnectedCouriers}
            />

            {/* Call Panel */}
            {callOpen && (
                <CallPanel
                    orderId={order.id}
                    phone={order.phone}
                    customerName={order.name}
                    onClose={() => setCallOpen(false)}
                />
            )}
        </AppLayout>
    );
}
