import { useEffect, useMemo, useRef, useState } from 'react';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowLeft,
    Ban,
    BarChart3,
    Bell,
    Bot,
    CheckCircle2,
    ChevronDown,
    ChevronUp,
    Clock,
    ExternalLink,
    FileText,
    Image as ImageIcon,
    Inbox as InboxIcon,
    Link2,
    MessageSquare,
    Package,
    Paperclip,
    RefreshCw,
    Search,
    Send,
    Settings,
    ShieldAlert,
    ShieldCheck,
    ShoppingBag,
    Sparkles,
    User,
    UserCheck,
    Volume2,
    VolumeX,
    X,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import Spinner from '@/Components/Spinner';
import ProductThumb from '@/Components/Inventory/ProductThumb';
import {
    Button,
    CopyText,
    EmptyState,
    Money,
    PageHeader,
    StatCard,
    StatusBadge,
} from '@/Components/UI/DesignSystem';
import { t } from '@/lib/i18n';
import {
    initAudioUnlock,
    isSoundEnabled,
    notifyIncomingMessage,
    playNotificationChime,
    setSoundEnabled as persistSoundEnabled,
} from '@/lib/notificationSound';
import {
    buildProductReplyText,
    canCreateOrderFromChat,
    countConversationTabs,
    evaluateDraftMoneyGuard,
    filterConversations,
    formatHandoffSla,
    formatSuccessVerdict,
    friendlyDeliveryError,
    friendlyHandoffReason,
    getSavedReplies,
    isProductOutOfStock,
    sortHandoffsQueue,
} from './messagesHelpers';
import { confirmDialog } from '@/lib/confirm';

function CustomerAvatar({ name, src, size = 28 }) {
    const [broken, setBroken] = useState(false);
    useEffect(() => { setBroken(false); }, [src]);
    const initials = String(name || '?').trim().slice(0, 1).toUpperCase() || '?';
    if (src && !broken) {
        return (
            <img
                src={src}
                alt={name || 'Customer'}
                referrerPolicy="no-referrer"
                onError={() => setBroken(true)}
                style={{ width: size, height: size, borderRadius: '9999px', objectFit: 'cover', flexShrink: 0 }}
            />
        );
    }
    return (
        <span
            aria-hidden="true"
            style={{
                width: size,
                height: size,
                borderRadius: '9999px',
                display: 'inline-flex',
                alignItems: 'center',
                justifyContent: 'center',
                fontSize: Math.max(11, Math.round(size * 0.42)),
                fontWeight: 700,
                background: 'var(--acc-bg, rgba(99,102,241,0.12))',
                color: 'var(--acc-ink, var(--ink))',
                flexShrink: 0,
            }}
        >
            {initials}
        </span>
    );
}

const CH = {
    facebook: { label: 'Messenger', tone: 'info', avatar: '#411550' },
    whatsapp: { label: 'WhatsApp', tone: 'ok', avatar: '#065f46' },
    instagram: { label: 'Instagram', tone: 'plum', avatar: '#be185d' },
    tiktok: { label: 'TikTok', tone: 'ink', avatar: '#111827' },
};

const ALL_CHANNEL_TABS = ['all', 'facebook', 'whatsapp', 'instagram', 'tiktok'];

const AI_MODE_META = {
    full_auto: { label: 'Full auto', tone: 'ok', banner: 'AI is on · Full auto - AI handles replies & bargaining' },
    auto: { label: 'Auto (safe replies)', tone: 'ok', banner: 'AI is on · Auto (safe replies) - safe replies go automatically' },
    draft: { label: 'Draft only', tone: 'warn', banner: 'AI is on · Draft only - AI writes, you send' },
    off: { label: 'Off', tone: 'neutral', banner: 'AI is off for this channel' },
};

function playInboxChime() {
    playNotificationChime();
}

const refreshCounts = () => window.dispatchEvent(new Event('skaleup:counts-refresh'));

const URL_REGEX = /(https?:\/\/[^\s<>"{}|\\^`[\]]+)/gi;

function formatFileSize(bytes) {
    const n = Number(bytes || 0);
    if (!Number.isFinite(n) || n <= 0) return '';
    if (n < 1024) return `${n} B`;
    if (n < 1024 * 1024) return `${Math.round(n / 1024)} KB`;
    return `${(n / (1024 * 1024)).toFixed(1)} MB`;
}

function renderLinkedText(text) {
    const str = String(text || '');
    if (!str) return null;
    const parts = str.split(URL_REGEX);
    return parts.map((part, idx) => {
        if (/^https?:\/\//i.test(part)) {
            return (
                <a
                    key={idx}
                    href={part}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="underline break-all"
                    style={{ color: 'inherit', fontWeight: 600 }}
                >
                    {part}
                </a>
            );
        }
        return <span key={idx}>{part}</span>;
    });
}

function DraftCard({ draft, isNewest, product }) {
    const [editing, setEditing] = useState(false);
    const [body, setBody] = useState(draft.body);
    const [busy, setBusy] = useState(false);

    useEffect(() => {
        setBody(draft.body);
    }, [draft.id, draft.body]);

    const isOrder = draft.kind === 'order_summary';
    const outOfStock = isProductOutOfStock(product);
    const moneyGuard = evaluateDraftMoneyGuard(draft, product);
    const blockApproveOrder = isOrder && outOfStock;

    const afterAction = () => {
        refreshCounts();
        router.reload({ only: ['conversations', 'selected', 'report'], preserveState: true, preserveScroll: true });
    };

    const approve = () => {
        if (blockApproveOrder) return;
        setBusy(true);
        router.post(
            `/messages/drafts/${draft.id}/approve`,
            editing ? { body } : {},
            { preserveScroll: true, onSuccess: afterAction, onFinish: () => setBusy(false) },
        );
    };

    const reject = () => {
        setBusy(true);
        router.post(
            `/messages/drafts/${draft.id}/reject`,
            {},
            { preserveScroll: true, onSuccess: afterAction, onFinish: () => setBusy(false) },
        );
    };

    return (
        <div
            className={`msg-draft-card ${isNewest ? 'is-newest' : ''} ${moneyGuard.flagged ? 'is-flagged' : ''}`.trim()}
        >
            <div className="flex flex-wrap items-center gap-2">
                <Bot size={15} strokeWidth={2} style={{ color: moneyGuard.flagged ? 'var(--bad)' : 'var(--sn-acc)' }} aria-hidden="true" />
                <strong className="text-[13.5px] text-[var(--ink)]">
                    {isOrder ? t('AI Order Summary') : t('AI Suggested Reply')}
                </strong>
                {isNewest && <StatusBadge label={t('New')} tone="ok" dot={false} />}
                {moneyGuard.flagged ? (
                    <StatusBadge label={t('Money figures did not match - check before sending')} tone="bad" />
                ) : (
                    <StatusBadge label={t('Needs your approval')} tone="warn" />
                )}
            </div>

            {moneyGuard.flagged && (
                <div className="msg-guard-alert">
                    <ShieldAlert size={15} className="shrink-0 mt-0.5" aria-hidden="true" />
                    <div>
                        {t('Money Guard blocked auto-send')}:{' '}
                        {moneyGuard.expectedTotal !== null
                            ? `${t('Expected')} ৳${moneyGuard.expectedTotal.toLocaleString('en-IN')} vs ${t('Draft')} ৳${moneyGuard.listedTotal.toLocaleString('en-IN')}`
                            : t('Money figures did not match - check before sending')}
                    </div>
                </div>
            )}

            {isOrder && draft.order_summary && (
                <div className="msg-order-summary-box">
                    <div>
                        <span className="text-[11px] font-semibold uppercase tracking-wide text-[var(--mut)]">{t('Customer')}</span>
                        <div className="font-bold text-[var(--ink)]">{draft.order_summary.customer_name} · {draft.order_summary.customer_phone}</div>
                        <div className="text-[11.5px] text-[var(--mut)]">{draft.order_summary.customer_address}</div>
                    </div>
                    <div>
                        <span className="text-[11px] font-semibold uppercase tracking-wide text-[var(--mut)]">{t('Order total')}</span>
                        <div className="font-bold text-[var(--ink)]">
                            {draft.order_summary.product_name} <span className="whitespace-nowrap">× {draft.order_summary.qty}</span>
                        </div>
                        <div className="text-[12px] text-[var(--mut)] sn-num">
                            <Money value={draft.order_summary.subtotal} /> + {t('Delivery')} <Money value={draft.order_summary.delivery_charge} /> = <strong className="text-[var(--ink)]"><Money value={draft.order_summary.total} /></strong>
                        </div>
                    </div>
                    <div className="col-span-full flex items-center gap-1.5 text-[11.5px] font-semibold text-[var(--ok)]">
                        <CheckCircle2 size={13} aria-hidden="true" />
                        <span>{t('Customer confirmed - ready for seller approval')}</span>
                    </div>
                </div>
            )}

            {draft.attachment_type === 'image' && (draft.attachment_path || draft.attachment_meta?.url) && (
                <div className="my-2 flex flex-wrap gap-2">
                    {(Array.isArray(draft.attachment_meta?.all_urls) && draft.attachment_meta.all_urls.length > 0
                        ? draft.attachment_meta.all_urls
                        : [draft.attachment_path ? `/storage/${draft.attachment_path}` : draft.attachment_meta.url]
                    ).slice(0, 3).map((u, idx) => (
                        <a key={idx} href={u} target="_blank" rel="noopener noreferrer">
                            <img
                                src={u}
                                alt={draft.attachment_meta?.name || t('Original product photo')}
                                className="h-20 w-20 rounded-lg object-cover border border-[var(--line)]"
                            />
                        </a>
                    ))}
                </div>
            )}

            {editing ? (
                <textarea
                    value={body}
                    onChange={(e) => setBody(e.target.value)}
                    rows={4}
                    className="sn-input my-2 !h-auto"
                    aria-label={t('Edit draft reply')}
                />
            ) : (
                <p className="my-2 whitespace-pre-wrap text-[13.5px] leading-relaxed text-[var(--ink)]">
                    {draft.body}
                </p>
            )}

            <div className="mb-2.5 flex flex-wrap items-center gap-2 text-[12px] text-[var(--mut)]">
                {draft.time && <span>{draft.time} ·</span>}
                {draft.no_rule || !draft.rule ? (
                    <span>{t('No rule matched - the AI drafted this from the product description. Check it before sending.')}</span>
                ) : (
                    <span>
                        {t('Rule')}: <strong className="text-[var(--ink)]">{draft.rule}</strong>
                        {draft.ladder_step ? ` · ${t('ladder step')} ${draft.ladder_step}` : ''} ·{' '}
                        <Link href="/settings?group=ai" className="font-bold text-[var(--acc-ink)] hover:underline">
                            {t('Change the rule in Settings')}
                        </Link>
                    </span>
                )}
            </div>

            {blockApproveOrder && (
                <div className="mb-2.5 flex items-center gap-2 rounded-lg border border-[var(--bad-line)] bg-[var(--bad-bg)] px-2.5 py-2 text-[12px] font-bold text-[var(--bad)]">
                    <Ban size={14} aria-hidden="true" />
                    <span>{t('Stock is 0 — order blocked until restocked')}</span>
                </div>
            )}

            <div className="flex flex-wrap items-center gap-2">
                <Button
                    variant="primary"
                    size="sm"
                    onClick={approve}
                    disabled={busy || blockApproveOrder}
                    loading={busy}
                >
                    {blockApproveOrder
                        ? t('Order Blocked (Stock 0)')
                        : isOrder
                            ? t('Approve & Create Order')
                            : t('Approve & Send')}
                </Button>
                {!isOrder && (
                    <Button variant="secondary" size="sm" onClick={() => setEditing(!editing)} disabled={busy}>
                        {editing ? t('Done editing') : t('Edit')}
                    </Button>
                )}
                <Button variant="ghost" size="sm" onClick={reject} disabled={busy}>
                    {t('Reject')}
                </Button>
            </div>
        </div>
    );
}

function HandoffQueuePanel({ handoffs = [], locale = 'en' }) {
    const [resolvingId, setResolvingId] = useState(null);
    const [note, setNote] = useState('');
    const [teachAi, setTeachAi] = useState(false);
    const [teachQ, setTeachQ] = useState('');
    const [teachA, setTeachA] = useState('');
    const [busy, setBusy] = useState(false);

    const sorted = useMemo(() => sortHandoffsQueue(handoffs), [handoffs]);

    const priorityTone = (p) => (p === 'urgent' || p === 'high' ? 'bad' : p === 'normal' ? 'warn' : 'neutral');

    const openResolve = (h) => {
        setResolvingId(h.id);
        setNote('');
        setTeachAi(false);
        setTeachQ(h.last_customer_message || h.reason_code || '');
        setTeachA('');
    };

    const claim = (h) => {
        setBusy(true);
        router.post(`/messages/handoffs/${h.id}/claim`, {}, {
            preserveScroll: true,
            onFinish: () => setBusy(false),
        });
    };

    const submitResolve = (e, h) => {
        e.preventDefault();
        if (!note.trim()) return;
        setBusy(true);
        router.post(`/messages/handoffs/${h.id}/resolve`, {
            resolution_note: note,
            teach_ai: teachAi,
            teach_question: teachAi ? teachQ : null,
            teach_answer: teachAi ? (teachA || note) : null,
        }, {
            preserveScroll: true,
            onSuccess: () => {
                setResolvingId(null);
                setNote('');
                setTeachAi(false);
            },
            onFinish: () => setBusy(false),
        });
    };

    if (!sorted.length) {
        return (
            <div className="sn-card">
                <EmptyState
                    icon={CheckCircle2}
                    title={t('No open handoffs')}
                    description={t('Escalated conversations requiring human help will appear here sorted by priority and SLA.')}
                />
            </div>
        );
    }

    return (
        <div className="space-y-3">
            {sorted.map((h) => {
                const sla = formatHandoffSla(h, locale);
                const ch = CH[h.channel] || CH.facebook;
                const isResolving = resolvingId === h.id;
                return (
                    <div key={h.id} className="sn-card !p-4">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div className="flex flex-wrap items-center gap-2">
                                <strong className="text-[14px] text-[var(--ink)]">{h.customer_name}</strong>
                                <StatusBadge label={ch.label} tone={ch.tone} dot={false} />
                                <StatusBadge label={h.priority} tone={priorityTone(h.priority)} dot={false} />
                                <StatusBadge label={friendlyHandoffReason(h, locale)} tone="plum" dot={false} />
                                <StatusBadge label={sla.label} tone={sla.tone} dot={false} />
                                {h.status === 'claimed' && (
                                    <StatusBadge label={`${t('Claimed')}${h.claimed_by_name ? `: ${h.claimed_by_name}` : ''}`} tone="ok" dot={false} />
                                )}
                            </div>
                            <div className="flex flex-wrap gap-2">
                                <Link href={`/messages/inbox?c=${h.conversation_id}`} className="sn-btn sn-btn-sm">
                                    {t('Open chat')}
                                </Link>
                                {h.status === 'open' && (
                                    <Button variant="secondary" size="sm" disabled={busy} onClick={() => claim(h)}>
                                        {t('Claim')}
                                    </Button>
                                )}
                                <Button variant="primary" size="sm" disabled={busy} onClick={() => (isResolving ? setResolvingId(null) : openResolve(h))}>
                                    {isResolving ? t('Cancel') : t('Resolve')}
                                </Button>
                            </div>
                        </div>

                        {h.summary_note && (
                            <div className="mt-1.5 text-[12.5px] text-[var(--mut)]">{h.summary_note}</div>
                        )}
                        {h.last_customer_message && (
                            <div className="mt-1.5 rounded-lg border border-[var(--line)] bg-[var(--track-bg)] px-3 py-2 text-[12.5px] text-[var(--ink)]">
                                {t('Customer')}: &ldquo;{h.last_customer_message}&rdquo;
                            </div>
                        )}

                        {isResolving && (
                            <form onSubmit={(e) => submitResolve(e, h)} className="mt-3 space-y-2.5 border-t border-[var(--line)] pt-3">
                                <div>
                                    <label className="mb-1 block text-[12px] font-bold text-[var(--ink)]">
                                        {t('Resolution note')}
                                    </label>
                                    <textarea
                                        rows={2}
                                        required
                                        value={note}
                                        onChange={(e) => {
                                            setNote(e.target.value);
                                            if (!teachA) setTeachA(e.target.value);
                                        }}
                                        placeholder={t('How did you resolve this?')}
                                        className="sn-input !h-auto"
                                    />
                                </div>
                                <label className="inline-flex items-center gap-2 text-[12.5px] font-semibold text-[var(--ink)] cursor-pointer">
                                    <input
                                        type="checkbox"
                                        checked={teachAi}
                                        onChange={(e) => setTeachAi(e.target.checked)}
                                    />
                                    <span>{t('Teach the AI — save this answer to shop knowledge')}</span>
                                </label>
                                {teachAi && (
                                    <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                        <input
                                            className="sn-input !min-h-[36px] !text-[12.5px]"
                                            value={teachQ}
                                            onChange={(e) => setTeachQ(e.target.value)}
                                            placeholder={t('Customer question')}
                                        />
                                        <input
                                            className="sn-input !min-h-[36px] !text-[12.5px]"
                                            value={teachA}
                                            onChange={(e) => setTeachA(e.target.value)}
                                            placeholder={t('Correct answer for AI')}
                                        />
                                    </div>
                                )}
                                <div className="flex justify-end gap-2">
                                    <Button type="button" variant="ghost" size="sm" onClick={() => setResolvingId(null)}>
                                        {t('Cancel')}
                                    </Button>
                                    <Button type="submit" variant="primary" size="sm" disabled={busy || !note.trim()} loading={busy}>
                                        {teachAi ? t('Resolve & Teach AI') : t('Resolve Handoff')}
                                    </Button>
                                </div>
                            </form>
                        )}
                    </div>
                );
            })}
        </div>
    );
}

export default function Inbox({
    conversations = [],
    selected,
    handoffs = [],
    initialView = 'main',
    initialFilter = 'all',
    report = {},
    aiMode,
    aiModes = {},
    aiPanic,
    listTruncated,
    hasMoreConversations = false,
    totalFiltered = 0,
    channelCounts: initialChannelCounts = null,
    filterCounts: initialFilterCounts = null,
    activeChannel = 'all',
    activeSearch = '',
    activeLimit = 50,
    sidebarUnreadCount = null,
    messengerReconnect = null,
}) {
    const pageProps = usePage().props;
    const isPlatformAdmin = !!pageProps.auth?.user?.is_platform_admin;
    const canDeleteContact = !!(pageProps.auth?.user?.is_owner || isPlatformAdmin || pageProps.auth?.user?.role === 'admin');
    const canCreateOrder = pageProps.auth?.permission_ticks?.orders?.edit !== undefined
        ? !!pageProps.auth.permission_ticks.orders.edit
        : true;
    const locale = pageProps.locale === 'bn' ? 'bn' : 'en';

    const [view, setView] = useState(initialView || 'main');
    const [statusFilter, setStatusFilter] = useState(initialFilter || 'all');
    const [channel, setChannel] = useState(activeChannel || 'all');
    const [search, setSearch] = useState(activeSearch || '');
    const [liveChannelCounts, setLiveChannelCounts] = useState(initialChannelCounts);
    const [liveFilterCounts, setLiveFilterCounts] = useState(initialFilterCounts);
    const [listLoading, setListLoading] = useState(false);
    const [detailOpen, setDetailOpen] = useState(false);
    const [savedOpen, setSavedOpen] = useState(false);
    const [savedQuery, setSavedQuery] = useState('');
    const [productPickerOpen, setProductPickerOpen] = useState(false);
    const [productSearch, setProductSearch] = useState('');
    const [productResults, setProductResults] = useState([]);
    const [productBusy, setProductBusy] = useState(false);
    const [sendProductBusy, setSendProductBusy] = useState(false);
    const [staffNote, setStaffNote] = useState(selected?.staff_note || '');
    const [summaryEditing, setSummaryEditing] = useState(false);
    const [summaryDraft, setSummaryDraft] = useState(selected?.summary?.text || '');
    const [inspectorBusy, setInspectorBusy] = useState(false);
    const [soundEnabled, setSoundEnabled] = useState(() => isSoundEnabled());
    useEffect(() => {
        initAudioUnlock();
    }, []);
    const [notifPerm, setNotifPerm] = useState(() => (typeof Notification !== 'undefined' ? Notification.permission : 'unsupported'));
    const [liveToast, setLiveToast] = useState(null);
    const [mobilePane, setMobilePane] = useState(() => {
        if (typeof window === 'undefined') return 'list';
        const srcUrl = window.__PREVIEW_URL__ || window.location.search || '';
        const q = srcUrl.includes('?') ? srcUrl.split('?')[1] : srcUrl.replace(/^\?/, '');
        return new URLSearchParams(q).has('c') ? 'thread' : 'list';
    });
    const composerRef = useRef(null);
    const threadScrollRef = useRef(null);
    const photoInputRef = useRef(null);
    const docInputRef = useRef(null);
    const reply = useForm({ body: '', attachment: null, link_url: '', link_title: '' });
    const [attachmentPreview, setAttachmentPreview] = useState(null);
    const [linkBarOpen, setLinkBarOpen] = useState(false);
    const [attachError, setAttachError] = useState('');

    useEffect(() => { setLiveChannelCounts(initialChannelCounts); }, [initialChannelCounts]);
    useEffect(() => { setLiveFilterCounts(initialFilterCounts); }, [initialFilterCounts]);
    useEffect(() => {
        if (initialFilter && initialFilter !== statusFilter) {
            setStatusFilter(initialFilter);
        }
    }, [initialFilter]);

    const selectStatusFilter = (nextFilter) => {
        const safe = nextFilter || 'all';
        setStatusFilter(safe);
        if (typeof window !== 'undefined') {
            try {
                const url = new URL(window.location.href);
                if (safe !== 'all') {
                    url.searchParams.set('filter', safe);
                } else {
                    url.searchParams.delete('filter');
                }
                window.history.replaceState(window.history.state, '', url.pathname + url.search + url.hash);
            } catch {}
        }
    };

    const buildInboxHref = (convId) => {
        const params = new URLSearchParams();
        if (convId) params.set('c', String(convId));
        if (channel && channel !== 'all') params.set('channel', channel);
        if (statusFilter && statusFilter !== 'all') params.set('filter', statusFilter);
        if (search.trim()) params.set('q', search.trim());
        if (activeLimit && Number(activeLimit) !== 50) params.set('limit', String(activeLimit));
        const qs = params.toString();
        return qs ? `/messages/inbox?${qs}` : '/messages/inbox';
    };
    useEffect(() => {
        if (sidebarUnreadCount !== null && typeof window !== 'undefined') {
            window.dispatchEvent(new CustomEvent('scalenow:inbox-unread', { detail: { count: sidebarUnreadCount } }));
        }
    }, [sidebarUnreadCount]);

    const channelCounts = liveChannelCounts || {
        all: conversations.length,
        facebook: conversations.filter((c) => c.channel === 'facebook').length,
        whatsapp: conversations.filter((c) => c.channel === 'whatsapp').length,
        instagram: conversations.filter((c) => c.channel === 'instagram').length,
        tiktok: conversations.filter((c) => c.channel === 'tiktok').length,
    };

    const filterCounts = liveFilterCounts || countConversationTabs(conversations, channel);

    const list = useMemo(() => {
        const filtered = filterConversations(conversations, { filterKey: statusFilter, channel, search });
        return [...filtered].sort((a, b) => (Number(b.last_message_ts || 0) - Number(a.last_message_ts || 0)) || (Number(b.id) - Number(a.id)));
    }, [conversations, statusFilter, channel, search]);

    // Never keep a stale Messenger chat open in the center pane when switching to an empty channel like TikTok
    const activeSelected = useMemo(() => {
        if (!selected) return null;
        if (channel !== 'all' && selected.channel && selected.channel !== channel) return null;
        if (!listLoading && conversations.length === 0) return null;
        return selected;
    }, [selected, channel, listLoading, conversations.length]);

    const ch = activeSelected ? (CH[activeSelected.channel] || CH.facebook) : null;
    const productOut = activeSelected?.product ? isProductOutOfStock(activeSelected.product) : false;
    const orderGate = canCreateOrderFromChat(activeSelected?.product, canCreateOrder);
    const deliveryCharge = Number(activeSelected?.delivery_charge ?? 60);
    const deliveryInside = Number(activeSelected?.delivery_inside ?? deliveryCharge);
    const deliveryOutside = Number(activeSelected?.delivery_outside ?? 120);
    const rawSavedReplies = useMemo(
        () => (activeSelected?.saved_replies?.length ? activeSelected.saved_replies : getSavedReplies(activeSelected?.product, deliveryInside, locale)),
        [activeSelected?.saved_replies, activeSelected?.product, deliveryInside, locale],
    );
    const savedReplies = useMemo(() => {
        const q = savedQuery.trim().toLowerCase();
        if (!q) return rawSavedReplies;
        return rawSavedReplies.filter((r) => `${r.label || ''} ${r.body || ''}`.toLowerCase().includes(q));
    }, [rawSavedReplies, savedQuery]);
    const successVerdict = formatSuccessVerdict(activeSelected?.stats?.success);

    const effectiveMode = activeSelected?.effective_ai_mode || (activeSelected?.ai_paused ? 'off' : aiMode) || 'draft';
    const topBannerMode = activeSelected?.shop_channel_ai_mode || aiModes?.[channel] || aiMode || 'draft';
    const topBannerMeta = AI_MODE_META[topBannerMode] || AI_MODE_META.draft;
    const effectiveModeMeta = AI_MODE_META[effectiveMode] || AI_MODE_META.draft;

    const channelToOrderSource = (chKey) => ({
        facebook: 'Facebook',
        whatsapp: 'WhatsApp',
        instagram: 'Instagram',
        tiktok: 'TikTok',
    }[chKey] || 'Facebook');

    const createOrderHref = activeSelected
        ? '/orders/create?' + new URLSearchParams({
            customer_name: activeSelected.customer_name || '',
            customer_phone: activeSelected.customer_phone || '',
            customer_address: activeSelected.customer_address || '',
            channel: activeSelected.channel || 'facebook',
            source: channelToOrderSource(activeSelected.channel),
            delivery_charge: String(deliveryCharge),
            ...(activeSelected.delivery_district ? { district: activeSelected.delivery_district } : {}),
            ...(activeSelected.delivery_thana ? { area: activeSelected.delivery_thana } : {}),
            ...(activeSelected.product ? { product_id: String(activeSelected.product.id) } : {}),
            ...(activeSelected.neg_offer !== null && activeSelected.neg_offer !== undefined ? { agreed_price: String(activeSelected.neg_offer) } : {}),
        }).toString()
        : '/orders/create';

    const toggleSound = () => {
        setSoundEnabled((prev) => {
            const next = !prev;
            persistSoundEnabled(next);
            if (next) playNotificationChime(true);
            return next;
        });
    };

    const requestBrowserNotif = async () => {
        if (typeof Notification === 'undefined') return;
        try {
            const p = await Notification.requestPermission();
            setNotifPerm(p);
        } catch {}
    };

    // Immediate server sync on channel change or search clear; debounced (220ms) while typing search
    const searchMountedRef = useRef(false);
    const prevChannelRef = useRef(channel);
    useEffect(() => {
        if (!searchMountedRef.current) {
            searchMountedRef.current = true;
            return undefined;
        }
        const channelChanged = prevChannelRef.current !== channel;
        prevChannelRef.current = channel;
        const delay = channelChanged || search.trim() === '' ? 0 : 220;
        const timer = setTimeout(() => {
            setListLoading(true);
            router.get('/messages/inbox', {
                ...(!channelChanged && activeSelected?.id ? { c: activeSelected.id } : {}),
                channel,
                filter: statusFilter,
                ...(search.trim() ? { q: search.trim() } : {}),
                limit: activeLimit,
            }, {
                only: channelChanged
                    ? ['conversations', 'selected', 'channelCounts', 'filterCounts', 'hasMoreConversations', 'totalFiltered', 'activeChannel', 'activeSearch', 'activeLimit', 'sidebarUnreadCount']
                    : ['conversations', 'channelCounts', 'filterCounts', 'hasMoreConversations', 'totalFiltered', 'activeChannel', 'activeSearch', 'activeLimit', 'sidebarUnreadCount'],
                preserveState: true,
                preserveScroll: true,
                replace: true,
                onFinish: () => setListLoading(false),
            });
        }, delay);
        return () => clearTimeout(timer);
    }, [search, channel]);

    // Product picker live search
    useEffect(() => {
        if (!productPickerOpen) return undefined;
        let stop = false;
        const timer = setTimeout(async () => {
            setProductBusy(true);
            try {
                const qs = new URLSearchParams({
                    q: productSearch.trim(),
                    ...(activeSelected?.id ? { conversation_id: String(activeSelected.id) } : {}),
                });
                const res = await fetch(`/messages/products/search?${qs.toString()}`, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                });
                const json = await res.json();
                if (!stop && json?.ok) setProductResults(json.products || []);
            } catch {} finally {
                if (!stop) setProductBusy(false);
            }
        }, 180);
        return () => { stop = true; clearTimeout(timer); };
    }, [productPickerOpen, productSearch, activeSelected?.id]);

    const clearAttachment = () => {
        if (attachmentPreview?.previewUrl) {
            try { URL.revokeObjectURL(attachmentPreview.previewUrl); } catch {}
        }
        setAttachmentPreview(null);
        setAttachError('');
        reply.setData('attachment', null);
        if (photoInputRef.current) photoInputRef.current.value = '';
        if (docInputRef.current) docInputRef.current.value = '';
    };

    const handleFilePick = (file, kind) => {
        if (!file) return;
        setAttachError('');
        if (file.size > 10 * 1024 * 1024) {
            setAttachError(t('File is too large. Maximum allowed size is 10 MB.'));
            return;
        }
        if (attachmentPreview?.previewUrl) {
            try { URL.revokeObjectURL(attachmentPreview.previewUrl); } catch {}
        }
        const isImage = kind === 'image' || /^image\//i.test(file.type || '');
        const previewUrl = isImage ? URL.createObjectURL(file) : null;
        setAttachmentPreview({
            kind: isImage ? 'image' : 'document',
            name: file.name,
            size: file.size,
            previewUrl,
        });
        reply.setData('attachment', file);
    };

    const canSendReply = Boolean(
        reply.data.body.trim()
        || reply.data.attachment
        || reply.data.link_url.trim(),
    );

    const sendReply = (e) => {
        e.preventDefault();
        if (!selected || !canSendReply) return;
        const linkVal = reply.data.link_url.trim();
        if (linkVal && !/^https?:\/\//i.test(linkVal)) {
            setAttachError(t('Link must start with http:// or https://'));
            return;
        }
        setAttachError('');
        reply.post(`/messages/conversations/${selected.id}/reply`, {
            forceFormData: Boolean(reply.data.attachment),
            preserveScroll: true,
            onSuccess: () => {
                reply.reset();
                clearAttachment();
                setLinkBarOpen(false);
            },
        });
    };

    const insertText = (text) => {
        if (!text) return;
        reply.setData('body', text);
        setSavedOpen(false);
        setTimeout(() => composerRef.current?.focus(), 20);
    };

    const productInfoText = useMemo(
        () => (activeSelected?.product
            ? buildProductReplyText(activeSelected.product, deliveryInside, locale, deliveryOutside)
            : ''),
        [activeSelected?.product, deliveryInside, locale, deliveryOutside],
    );

    const isProductInfoInserted = Boolean(
        productInfoText && reply.data.body.trim() && reply.data.body.includes(productInfoText.trim()),
    );

    const toggleProductInfo = () => {
        if (!productInfoText) return;
        setSavedOpen(false);
        if (isProductInfoInserted) {
            const next = reply.data.body
                .replace(productInfoText.trim(), '')
                .replace(/\n{3,}/g, '\n\n')
                .trim();
            reply.setData('body', next);
            return;
        }
        const existing = reply.data.body.trim();
        reply.setData('body', existing ? `${existing}\n\n${productInfoText}` : productInfoText);
        setTimeout(() => composerRef.current?.focus(), 20);
    };

    const clearComposer = () => {
        reply.setData((prev) => ({ ...prev, body: '', link_url: '', link_title: '' }));
        clearAttachment();
        setLinkBarOpen(false);
        setSavedOpen(false);
        setTimeout(() => composerRef.current?.focus(), 20);
    };

    const sendProductNow = () => {
        if (!selected?.product || sendProductBusy) return;
        setSendProductBusy(true);
        router.post(`/messages/conversations/${selected.id}/send-product`, { product_id: selected.product.id }, {
            preserveScroll: true,
            onFinish: () => setSendProductBusy(false),
        });
    };

    const selectProduct = (productId) => {
        if (!selected) return;
        setProductPickerOpen(false);
        router.post(`/messages/conversations/${selected.id}/product`, { product_id: productId }, { preserveScroll: true });
    };

    const loadMoreConversations = () => {
        const nextLimit = Math.min(500, Number(activeLimit || 50) + 50);
        router.get('/messages/inbox', {
            ...(selected?.id ? { c: selected.id } : {}),
            channel,
            filter: statusFilter,
            ...(search.trim() ? { q: search.trim() } : {}),
            limit: nextLimit,
        }, {
            only: ['conversations', 'hasMoreConversations', 'totalFiltered', 'activeLimit'],
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    // Phase 2: Fast 3-second lightweight JSON delta polling + sound/toast/browser notification
    // with multi-tab deduplication and reconnect catch-up (never switches open chat).
    const sendingRef = useRef(false);
    sendingRef.current = reply.processing;
    const pollingRef = useRef(false);
    const lastInboundIdRef = useRef(0);
    const lastSelectedMsgIdRef = useRef(
        selected?.messages?.length ? Math.max(...selected.messages.map((m) => Number(m.id || 0))) : 0
    );
    const soundRef = useRef(soundEnabled);
    soundRef.current = soundEnabled;
    const channelRef = useRef(channel);
    channelRef.current = channel;
    const selectedIdRef = useRef(selected?.id || 0);
    selectedIdRef.current = selected?.id || 0;

    useEffect(() => {
        const maxSel = selected?.messages?.length ? Math.max(...selected.messages.map((m) => Number(m.id || 0))) : 0;
        lastSelectedMsgIdRef.current = maxSel;
    }, [selected?.id, selected?.messages?.length]);

    useEffect(() => {
        const runPoll = async () => {
            if (pollingRef.current || sendingRef.current) return;
            pollingRef.current = true;
            try {
                const params = new URLSearchParams({
                    channel: channelRef.current || 'all',
                    c: String(selectedIdRef.current || 0),
                    since_msg_id: String(lastInboundIdRef.current || 0),
                });
                const res = await fetch(`/messages/inbox/poll?${params.toString()}`, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                });
                if (!res.ok) return;
                const data = await res.json();
                if (!data?.ok) return;

                if (data.channel_counts) setLiveChannelCounts(data.channel_counts);
                if (data.filter_counts) setLiveFilterCounts(data.filter_counts);
                if (typeof data.sidebar_unread_count === 'number') {
                    window.dispatchEvent(new CustomEvent('scalenow:inbox-unread', { detail: { count: data.sidebar_unread_count } }));
                }

                const prevIn = lastInboundIdRef.current;
                const nextIn = Number(data.latest_inbound_id || 0);
                if (prevIn === 0) {
                    lastInboundIdRef.current = nextIn;
                } else if (nextIn > prevIn) {
                    lastInboundIdRef.current = nextIn;
                    const freshItems = Array.isArray(data.new_inbound) ? data.new_inbound : [];
                    if (freshItems.length > 0) {
                        const newest = freshItems[freshItems.length - 1];
                        notifyIncomingMessage({
                            id: newest.id,
                            title: `${newest.customer_name} (${CH[newest.channel]?.label || newest.channel})`,
                            body: newest.body || t('New message'),
                            onToast: () => {
                                setLiveToast(newest);
                                setTimeout(() => setLiveToast((cur) => (cur?.id === newest.id ? null : cur)), 5500);
                            },
                        });
                    }
                    router.reload({
                        only: ['conversations', 'selected', 'handoffs', 'report', 'channelCounts', 'filterCounts', 'sidebarUnreadCount'],
                        preserveState: true,
                        preserveScroll: true,
                    });
                    return;
                }

                // Also refresh open thread if a new AI/staff reply landed on it
                const selLatest = Number(data.selected_latest_msg_id || 0);
                if (selectedIdRef.current > 0 && selLatest > lastSelectedMsgIdRef.current) {
                    lastSelectedMsgIdRef.current = selLatest;
                    router.reload({
                        only: ['conversations', 'selected', 'handoffs', 'channelCounts', 'filterCounts', 'sidebarUnreadCount'],
                        preserveState: true,
                        preserveScroll: true,
                    });
                }
            } catch {
                // Ignore transient network drops; reconnect handler catches up
            } finally {
                pollingRef.current = false;
            }
        };

        runPoll();
        const id = setInterval(runPoll, 5000);
        const onWake = () => { if (!document.hidden) runPoll(); };
        window.addEventListener('online', runPoll);
        document.addEventListener('visibilitychange', onWake);

        return () => {
            clearInterval(id);
            window.removeEventListener('online', runPoll);
            document.removeEventListener('visibilitychange', onWake);
        };
    }, []);

    const prevSelRef = useRef(selected?.id ?? null);
    useEffect(() => {
        const selId = selected?.id ?? null;
        if (selId !== prevSelRef.current) {
            prevSelRef.current = selId;
            setSavedOpen(false);
            setDetailOpen(false);
            setSummaryEditing(false);
            clearAttachment();
            setLinkBarOpen(false);
            reply.setData((prev) => ({ ...prev, link_url: '', link_title: '' }));
        }
        setStaffNote(selected?.staff_note || '');
        setSummaryDraft(selected?.summary?.text || '');
    }, [selected?.id, selected?.staff_note, selected?.summary?.text]);

    // Auto-scroll chat thread to the latest messages whenever chat opens or new messages arrive
    const msgCount = (activeSelected?.messages || []).length;
    const draftCount = (activeSelected?.drafts || []).length;
    useEffect(() => {
        const el = threadScrollRef.current;
        if (!el) return;
        requestAnimationFrame(() => {
            el.scrollTop = el.scrollHeight;
        });
    }, [activeSelected?.id, msgCount, draftCount]);

    const sortedDrafts = useMemo(() => {
        if (!selected?.drafts?.length) return [];
        return [...selected.drafts].sort(
            (a, b) => (Number(b.kind === 'order_summary') - Number(a.kind === 'order_summary')) || (a.id - b.id),
        );
    }, [selected?.drafts]);

    const newestDraftId = useMemo(
        () => (sortedDrafts.length > 1 ? Math.max(...sortedDrafts.map((x) => x.id)) : null),
        [sortedDrafts],
    );

    const statusFilters = [
        { key: 'all', label: t('All'), count: filterCounts.all },
        { key: 'unread', label: t('Unread'), count: filterCounts.unread },
        { key: 'ai_handled', label: t('AI Handled'), count: filterCounts.ai_handled },
        { key: 'needs_human', label: t('Needs Human'), count: filterCounts.needs_human },
        { key: 'order_taken', label: t('Order Taken'), count: filterCounts.order_taken },
    ];

    const [prodBarCompact, setProdBarCompact] = useState(false);

    // Auto-grow composer textarea so full "Insert product info" / "Saved replies" text is always readable
    useEffect(() => {
        const el = composerRef.current;
        if (!el) return;
        el.style.height = 'auto';
        const nextH = Math.min(170, Math.max(38, el.scrollHeight));
        el.style.height = `${nextH}px`;
        el.style.overflowY = el.scrollHeight > 170 ? 'auto' : 'hidden';
    }, [reply.data.body, selected?.id]);

    return (
        <AppLayout title={t('Inbox')}>
            <Head title={t('Messages Inbox')} />
            <div className="msg-pg">
                <PageHeader
                    title={t('Inbox')}
                    subtitle={t('Unified messaging inbox (Messenger, WhatsApp, Instagram & TikTok) with live inventory, AI replies, and seller takeover')}
                    action={
                        <>
                            <div className="inline-flex rounded-[10px] border border-[var(--line)] bg-[var(--track-bg)] p-1">
                                <button
                                    type="button"
                                    className={`rounded-[7px] px-3 py-1.5 text-[12.5px] font-bold transition ${
                                        view === 'main'
                                            ? 'bg-[var(--sn-acc)] text-white'
                                            : 'text-[var(--mut)] hover:text-[var(--ink)]'
                                    }`}
                                    onClick={() => setView('main')}
                                >
                                    {t('Inbox')}
                                </button>
                                <button
                                    type="button"
                                    className={`rounded-[7px] px-3 py-1.5 text-[12.5px] font-bold transition ${
                                        view === 'handoffs'
                                            ? 'bg-[var(--sn-acc)] text-white'
                                            : 'text-[var(--mut)] hover:text-[var(--ink)]'
                                    }`}
                                    onClick={() => setView('handoffs')}
                                >
                                    {t('Handoffs')}{handoffs.length > 0 ? ` (${handoffs.length})` : ''}
                                </button>
                                <button
                                    type="button"
                                    className={`rounded-[7px] px-3 py-1.5 text-[12.5px] font-bold transition ${
                                        view === 'report'
                                            ? 'bg-[var(--sn-acc)] text-white'
                                            : 'text-[var(--mut)] hover:text-[var(--ink)]'
                                    }`}
                                    onClick={() => setView('report')}
                                >
                                    {t('Report')}
                                </button>
                            </div>
                            <Link href="/messages/activity" className="sn-btn sn-btn-sm">
                                <Bot size={14} aria-hidden="true" />
                                <span>{t('AI Activity')}</span>
                            </Link>
                            <Link href="/settings?group=ai" className="sn-btn sn-btn-sm">
                                <Settings size={14} aria-hidden="true" />
                                <span>{t('AI Auto Reply')}</span>
                            </Link>
                            <button
                                type="button"
                                className="sn-btn sn-btn-sm !px-2"
                                onClick={toggleSound}
                                title={soundEnabled ? t('Sound on — click to mute') : t('Sound off — click to unmute')}
                                aria-label={soundEnabled ? t('Mute notification sound') : t('Unmute notification sound')}
                            >
                                {soundEnabled ? <Volume2 size={14} aria-hidden="true" /> : <VolumeX size={14} aria-hidden="true" />}
                            </button>
                            {notifPerm !== 'unsupported' && notifPerm !== 'granted' && (
                                <button
                                    type="button"
                                    className="sn-btn sn-btn-sm !px-2"
                                    onClick={requestBrowserNotif}
                                    title={notifPerm === 'denied' ? t('Browser notifications blocked in browser settings') : t('Enable browser notifications')}
                                    aria-label={t('Enable notifications')}
                                >
                                    <Bell size={14} aria-hidden="true" />
                                </button>
                            )}
                            <Button
                                variant={aiPanic ? 'primary' : 'danger'}
                                size="sm"
                                onClick={() => router.post('/messages/panic', {}, { preserveScroll: true })}
                            >
                                {aiPanic ? t('Resume AI') : t('Pause all AI')}
                            </Button>
                        </>
                    }
                />

                {view === 'handoffs' && (
                    <HandoffQueuePanel handoffs={handoffs} locale={locale} />
                )}

                {view === 'report' && (
                    <div className="space-y-4">
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                            <StatCard
                                label={t('CONVERSATIONS')}
                                value={Number(report.conversations || 0).toLocaleString('en-IN')}
                                sub={t('All channels')}
                                icon={InboxIcon}
                            />
                            <StatCard
                                label={t('AI REPLIES')}
                                value={Number(report.ai_replies || 0).toLocaleString('en-IN')}
                                sub={`${Number(report.ai_approved || 0).toLocaleString('en-IN')} ${t('approved by staff')}`}
                                icon={Bot}
                            />
                            <StatCard
                                label={t('DRAFTS WAITING')}
                                value={Number(report.drafts_waiting || 0).toLocaleString('en-IN')}
                                sub={t('AI made them - you send')}
                                icon={Clock}
                            />
                            <StatCard
                                label={t('ORDERS FROM CHAT')}
                                value={Number(report.orders_from_chat || 0).toLocaleString('en-IN')}
                                sub={<><Money value={report.orders_revenue || 0} /> {t('revenue')}</>}
                                icon={ShoppingBag}
                            />
                        </div>

                        <div className="sn-card">
                            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                                <h3 className="m-0 flex items-center gap-2 text-[15px] font-bold">
                                    <BarChart3 size={16} aria-hidden="true" />
                                    <span>{t('Which rule ran how many times')}</span>
                                </h3>
                                <Link href="/settings?group=ai" className="text-[12.5px] font-bold text-[var(--acc-ink)] hover:underline">
                                    {t('See the rule in Settings')}
                                </Link>
                            </div>
                            <div className="overflow-x-auto">
                                <table className="tbl">
                                    <thead>
                                        <tr>
                                            <th>{t('Rule')}</th>
                                            <th>{t('Times run')}</th>
                                            <th>{t('Last ran')}</th>
                                            <th></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {(report.rule_stats || []).map((r) => (
                                            <tr key={r.name}>
                                                <td className="font-semibold">{r.name}</td>
                                                <td className="sn-num font-bold">{r.count}</td>
                                                <td className="text-[var(--mut)]">{r.last}</td>
                                                <td className="text-right">
                                                    <Link href="/settings?group=ai" className="font-semibold text-[var(--acc-ink)] hover:underline">
                                                        {t('See the rule in Settings')}
                                                    </Link>
                                                </td>
                                            </tr>
                                        ))}
                                        {(!report.rule_stats || report.rule_stats.length === 0) && (
                                            <tr>
                                                <td colSpan={4} className="py-6 text-center text-[var(--mut)]">{t('No rules yet')}</td>
                                            </tr>
                                        )}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                )}

                {view === 'main' && (
                    <>
                        {messengerReconnect && (
                            <div className="msg-window-bar" role="status" style={{ marginBottom: 10 }}>
                                <AlertTriangle size={15} className="shrink-0" aria-hidden="true" />
                                <span>
                                    {t('Facebook Page Messenger connection needs reconnect')}: <strong>{messengerReconnect.page_name}</strong>
                                    {messengerReconnect.last_error ? ` — ${messengerReconnect.last_error}` : ''}
                                </span>
                                <Link href="/settings?group=api&tab=channels" className="ml-auto font-bold underline">
                                    {t('Reconnect')}
                                </Link>
                            </div>
                        )}

                        {liveToast && (
                            <div
                                role="status"
                                className="flex items-center justify-between gap-3 rounded-xl border border-[var(--sn-acc)] bg-[var(--card)] px-3.5 py-2 text-[12.5px] shadow-sm"
                                style={{ marginBottom: 8 }}
                            >
                                <div className="min-w-0 truncate">
                                    <strong>{liveToast.customer_name}</strong>{' '}
                                    <span className="text-[var(--mut)]">({CH[liveToast.channel]?.label || liveToast.channel}):</span>{' '}
                                    <span>{liveToast.body}</span>
                                </div>
                                <div className="flex shrink-0 items-center gap-2">
                                    <Link
                                        href={`/messages/inbox?c=${liveToast.conversation_id}`}
                                        className="text-[12px] font-bold text-[var(--acc-ink)] hover:underline"
                                        onClick={() => setLiveToast(null)}
                                    >
                                        {t('Open')}
                                    </Link>
                                    <button type="button" className="icon-btn !h-6 !w-6" onClick={() => setLiveToast(null)} aria-label={t('Close')}>
                                        <X size={12} />
                                    </button>
                                </div>
                            </div>
                        )}

                        {aiPanic && (
                            <div className="msg-window-bar" role="status" style={{ marginBottom: 8 }}>
                                <AlertTriangle size={14} className="shrink-0" aria-hidden="true" />
                                <span>{t('AI is paused - Pause all AI is on')}</span>
                            </div>
                        )}

                        <div className={`msg-panes ${mobilePane === 'thread' && activeSelected ? 'is-mobile-thread' : 'is-mobile-list'}`}>
                            {/* LEFT PANE — Calm Conversation List */}
                            <div className="sn-card msg-list !p-3">
                                <div className="relative mb-2.5">
                                    <Search size={14} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-[var(--mut)]" aria-hidden="true" />
                                    <input
                                        type="search"
                                        placeholder={t('Search name, phone, product...')}
                                        aria-label={t('Search conversations')}
                                        value={search}
                                        onChange={(e) => setSearch(e.target.value)}
                                        className="sn-input !pl-8 !min-h-[36px] !text-[12.5px]"
                                    />
                                </div>

                                <div className="msg-filter-pills mb-2.5" role="tablist" aria-label={t('Filter conversations')}>
                                    {statusFilters.map((f) => (
                                        <button
                                            key={f.key}
                                            type="button"
                                            role="tab"
                                            aria-selected={statusFilter === f.key}
                                            className={`msg-filter-btn ${statusFilter === f.key ? 'is-act' : ''}`}
                                            onClick={() => selectStatusFilter(f.key)}
                                        >
                                            <span>{f.label}</span>
                                            <span className="msg-filter-cnt sn-num">{f.count}</span>
                                        </button>
                                    ))}
                                </div>

                                <div className="mb-2 flex flex-wrap gap-1.5" role="tablist" aria-label={t('Filter by channel')}>
                                    {ALL_CHANNEL_TABS.map((cKey) => {
                                        const cCount = Number(channelCounts?.[cKey] ?? 0);
                                        return (
                                            <button
                                                key={cKey}
                                                type="button"
                                                role="tab"
                                                aria-selected={channel === cKey}
                                                onClick={() => setChannel(cKey)}
                                                className={`inline-flex items-center gap-1 rounded-md px-2 py-0.5 text-[11px] font-bold border transition ${
                                                    channel === cKey
                                                        ? 'border-[var(--sn-acc)] bg-[var(--sn-acc-soft)] text-[var(--acc-ink)]'
                                                        : 'border-[var(--line)] bg-transparent text-[var(--mut)] hover:text-[var(--ink)]'
                                                }`}
                                            >
                                                <span>{cKey === 'all' ? t('All channels') : (CH[cKey]?.label || cKey)}</span>
                                                <span className="sn-num opacity-80">{cCount}</span>
                                            </button>
                                        );
                                    })}
                                </div>

                                <div className="msg-list-scroll">
                                    {listLoading && list.length === 0 ? (
                                        <div className="py-8 text-center text-[12.5px] text-[var(--mut)]">{t('Loading conversations...')}</div>
                                    ) : list.length > 0 ? (
                                        <div className="msg-conv-list" style={listLoading ? { opacity: 0.6 } : undefined}>
                                            {list.map((c) => {
                                                const cc = CH[c.channel] || CH.facebook;
                                                const isSel = activeSelected && Number(activeSelected.id) === Number(c.id);
                                                return (
                                                    <Link
                                                        key={c.id}
                                                        href={buildInboxHref(c.id)}
                                                        preserveState
                                                        preserveScroll
                                                        onClick={() => setMobilePane('thread')}
                                                        className={`msg-conv-row ${isSel ? 'is-sel' : ''} ${c.unread > 0 ? 'is-unread' : ''}`.trim()}
                                                    >
                                                        <div className="msg-conv-top">
                                                            <span style={{ display: 'inline-flex', alignItems: 'center', gap: 8, minWidth: 0 }}>
                                                                <CustomerAvatar name={c.customer_name} src={c.customer_avatar} size={28} />
                                                                <span className="msg-conv-name">{c.customer_name}</span>
                                                            </span>
                                                            <span className="msg-conv-time">{c.time}</span>
                                                        </div>
                                                        <div className="msg-conv-snip">{c.snippet}</div>
                                                        {c.product_name && (
                                                            <div className="truncate text-[11px] font-semibold text-[var(--acc-ink)]">
                                                                {c.product_name}
                                                            </div>
                                                        )}
                                                        <div className="msg-conv-meta">
                                                            <StatusBadge label={cc.label} tone={cc.tone} dot={false} />
                                                            {c.shop_name && <StatusBadge label={c.shop_name} tone="neutral" dot={false} />}
                                                            {c.handoff ? (
                                                                <StatusBadge
                                                                    label={`${friendlyHandoffReason(c.handoff, locale)} · ${formatHandoffSla(c.handoff, locale).label}`}
                                                                    tone={formatHandoffSla(c.handoff, locale).overdue ? 'bad' : 'warn'}
                                                                    dot={false}
                                                                />
                                                            ) : (
                                                                c.needs_human && <StatusBadge label={t('Needs a human')} tone="bad" dot={false} />
                                                            )}
                                                            {c.has_draft && !c.needs_human && <StatusBadge label={t('Draft ready')} tone="warn" dot={false} />}
                                                            {c.order_taken && <StatusBadge label={t('Order taken')} tone="ok" dot={false} />}
                                                            {c.ai_replied && !c.order_taken && !c.needs_human && (
                                                                <StatusBadge label={t('AI replied')} tone="plum" dot={false} />
                                                            )}
                                                            {c.unread > 0 && <span className="msg-unread-dot sn-num">{c.unread}</span>}
                                                        </div>
                                                    </Link>
                                                );
                                            })}
                                        </div>
                                    ) : (
                                        <div className="py-6">
                                            <EmptyState
                                                icon={MessageSquare}
                                                title={t('No conversations')}
                                                description={search || statusFilter !== 'all' || channel !== 'all'
                                                    ? t('No chats match your current channel, search, or filter.')
                                                    : t('Incoming customer messages across your connected channels will appear here.')}
                                                action={
                                                    (search || statusFilter !== 'all' || channel !== 'all') && (
                                                        <Button
                                                            size="sm"
                                                            onClick={() => {
                                                                setSearch('');
                                                                selectStatusFilter('all');
                                                                setChannel('all');
                                                            }}
                                                        >
                                                            {t('Show all chats')}
                                                        </Button>
                                                    )
                                                }
                                            />
                                        </div>
                                    )}
                                </div>

                                {hasMoreConversations && conversations.length > 0 && (
                                    <div className="mt-2 flex items-center justify-between gap-2 border-t border-[var(--line)] pt-2 text-[11.5px] text-[var(--mut)]">
                                        <span>{conversations.length} / {totalFiltered || conversations.length}</span>
                                        <button type="button" className="sn-btn sn-btn-sm" onClick={loadMoreConversations}>
                                            {t('Load more')}
                                        </button>
                                    </div>
                                )}
                            </div>

                            {/* CENTER PANE — Active Thread */}
                            {activeSelected ? (
                                <div className="sn-card msg-thread flex-1 min-w-0 !p-3">
                                    <div className="msg-thread-head">
                                        <div className="msg-thread-title">
                                            <Button
                                                variant="secondary"
                                                size="sm"
                                                className="msg-back-mobile"
                                                onClick={() => setMobilePane('list')}
                                                aria-label={t('Back to inbox list')}
                                            >
                                                <ArrowLeft size={14} aria-hidden="true" />
                                                <span>{t('Chats')}</span>
                                            </Button>
                                            <CustomerAvatar name={selected.customer_name} src={selected.customer_avatar} size={32} />
                                            <strong className="text-[15.5px] text-[var(--ink)]">{selected.customer_name}</strong>
                                            <StatusBadge label={ch.label} tone={ch.tone} dot={false} />
                                            <StatusBadge
                                                label={selected.window_open
                                                    ? (selected.window_hours_left
                                                        ? `${selected.window_hours || 24}h ${t('window: Open')} (${selected.window_hours_left}h)`
                                                        : `${selected.window_hours || 24}h ${t('window: Open')}`)
                                                    : `${selected.window_hours || 24}h ${t('window: Closed')}`}
                                                tone={selected.window_open ? 'ok' : 'bad'}
                                            />
                                            <StatusBadge
                                                label={selected.ai_paused
                                                    ? `${t('AI')}: ${t('Off')} (${t('Staff takeover')})`
                                                    : `${t('AI')}: ${t(effectiveModeMeta.label)}`}
                                                tone={selected.ai_paused ? 'warn' : effectiveModeMeta.tone}
                                            />
                                        </div>

                                        <div className="msg-thread-actions">
                                            <Button
                                                variant="secondary"
                                                size="sm"
                                                disabled={inspectorBusy}
                                                onClick={() => {
                                                    setInspectorBusy(true);
                                                    router.post(`/messages/conversations/${selected.id}/toggle-ai`, {}, {
                                                        preserveScroll: true,
                                                        onFinish: () => setInspectorBusy(false),
                                                    });
                                                }}
                                            >
                                                {selected.ai_paused ? t('Return to AI') : t('Take over chat')}
                                            </Button>
                                            <Button
                                                variant="secondary"
                                                size="sm"
                                                className="msg-detail-toggle"
                                                onClick={() => setDetailOpen(true)}
                                            >
                                                {t('Customer details')}
                                            </Button>
                                            {canCreateOrder && (
                                                orderGate.allowed ? (
                                                    <Link href={createOrderHref} className="sn-btn sn-btn-pri sn-btn-sm">
                                                        {t('Create Order')}
                                                    </Link>
                                                ) : (
                                                    <Button
                                                        variant="danger"
                                                        size="sm"
                                                        disabled
                                                        title={t('Stock 0 means no order, ever')}
                                                    >
                                                        <Ban size={13} aria-hidden="true" />
                                                        <span>{t('Stock 0 · No Order')}</span>
                                                    </Button>
                                                )
                                            )}
                                        </div>
                                    </div>

                                    {/* Live Inventory Product Card & Manual Product Picker */}
                                    <div className={`msg-prod-bar ${productOut ? 'is-out' : ''} ${prodBarCompact ? 'is-compact' : ''}`.trim()} style={{ position: 'relative' }}>
                                        {selected.product ? (
                                            <>
                                                <div className="msg-prod-info">
                                                    {!prodBarCompact && (
                                                        <ProductThumb
                                                            src={selected.product.image}
                                                            alt={selected.product.name}
                                                            size={30}
                                                            statusTone={productOut ? 'bad' : Number(selected.product.available ?? selected.product.stock) <= 5 ? 'warn' : null}
                                                        />
                                                    )}
                                                    <div className="min-w-0 flex-1">
                                                        <div className="flex flex-wrap items-center gap-1.5">
                                                            <strong className="truncate text-[12.5px] text-[var(--ink)]">{selected.product.name}</strong>
                                                            {!prodBarCompact && selected.product.sku && (
                                                                <span className="sn-mono text-[10.5px] text-[var(--mut)]">{selected.product.sku}</span>
                                                            )}
                                                            {prodBarCompact && (
                                                                <span className="text-[11.5px] font-bold text-[var(--ink)] sn-num">
                                                                    · <Money value={selected.product.price} />
                                                                </span>
                                                            )}
                                                        </div>
                                                        {!prodBarCompact && (
                                                            <div className="flex flex-wrap items-center gap-1.5 text-[11.5px] leading-tight mt-0.5">
                                                                <span className="font-bold text-[var(--ink)]">
                                                                    {t('Live price')}: <Money value={selected.product.price} />
                                                                </span>
                                                                <span
                                                                    className={`font-bold sn-num ${
                                                                        productOut
                                                                            ? 'text-[var(--bad)]'
                                                                            : Number(selected.product.available ?? selected.product.stock) <= 5
                                                                                ? 'text-[var(--warn)]'
                                                                                : 'text-[var(--ok)]'
                                                                    }`}
                                                                >
                                                                    {productOut
                                                                        ? t('Stock: 0 (Order blocked)')
                                                                        : `${t('Live stock')}: ${selected.product.available ?? selected.product.stock}`}
                                                                </span>
                                                                <span className="text-[var(--mut)]">
                                                                    · {t('Delivery')}: <Money value={deliveryCharge} />
                                                                </span>
                                                            </div>
                                                        )}
                                                    </div>
                                                </div>
                                                <div className="msg-prod-actions flex items-center gap-1">
                                                    <Button
                                                        variant="ghost"
                                                        size="sm"
                                                        onClick={() => setProductPickerOpen((o) => !o)}
                                                    >
                                                        {t('Change')}
                                                    </Button>
                                                    <Button
                                                        variant="secondary"
                                                        size="sm"
                                                        disabled={sendProductBusy}
                                                        loading={sendProductBusy}
                                                        onClick={sendProductNow}
                                                    >
                                                        <Package size={12} aria-hidden="true" />
                                                        <span>{t('Send Product')}</span>
                                                    </Button>
                                                    <button
                                                        type="button"
                                                        className="icon-btn !h-7 !w-7"
                                                        onClick={() => setProdBarCompact((v) => !v)}
                                                        title={prodBarCompact ? t('Expand product details') : t('Compact product bar for more chat space')}
                                                        aria-label={prodBarCompact ? t('Expand product details') : t('Compact product bar')}
                                                    >
                                                        {prodBarCompact ? <ChevronDown size={14} /> : <ChevronUp size={14} />}
                                                    </button>
                                                </div>
                                            </>
                                        ) : (
                                            <div className="flex w-full items-center justify-between gap-2">
                                                <span className="text-[12px] text-[var(--mut)]">
                                                    {t('No product detected yet for this conversation.')}
                                                </span>
                                                <Button
                                                    variant="secondary"
                                                    size="sm"
                                                    onClick={() => setProductPickerOpen((o) => !o)}
                                                >
                                                    <Package size={13} aria-hidden="true" />
                                                    <span>{t('Select product')}</span>
                                                </Button>
                                            </div>
                                        )}

                                        {productPickerOpen && (
                                            <div
                                                role="dialog"
                                                aria-label={t('Select product')}
                                                className="absolute left-0 right-0 top-full z-30 mt-1 rounded-xl border border-[var(--line)] bg-[var(--card)] p-2.5 shadow-lg"
                                            >
                                                <div className="mb-2 flex items-center gap-2">
                                                    <input
                                                        type="search"
                                                        className="sn-input !min-h-[34px] flex-1 !text-[12px]"
                                                        placeholder={t('Search product by name or SKU...')}
                                                        value={productSearch}
                                                        onChange={(e) => setProductSearch(e.target.value)}
                                                        autoFocus
                                                    />
                                                    <button type="button" className="icon-btn !h-7 !w-7" onClick={() => setProductPickerOpen(false)} aria-label={t('Close')}>
                                                        <X size={13} />
                                                    </button>
                                                </div>
                                                <div className="max-h-52 space-y-1 overflow-y-auto">
                                                    {productBusy ? (
                                                        <div className="py-3 text-center text-[12px] text-[var(--mut)]">{t('Searching...')}</div>
                                                    ) : productResults.length === 0 ? (
                                                        <div className="py-3 text-center text-[12px] text-[var(--mut)]">{t('No products found')}</div>
                                                    ) : (
                                                        productResults.map((p) => (
                                                            <button
                                                                key={p.id}
                                                                type="button"
                                                                onClick={() => selectProduct(p.id)}
                                                                className="flex w-full items-center justify-between gap-2 rounded-lg border border-transparent px-2 py-1.5 text-left text-[12px] hover:border-[var(--line)] hover:bg-[var(--track-bg)]"
                                                            >
                                                                <span className="min-w-0 truncate font-semibold text-[var(--ink)]">
                                                                    {p.name} {p.sku ? <span className="sn-mono text-[11px] text-[var(--mut)]">({p.sku})</span> : null}
                                                                </span>
                                                                <span className="shrink-0 sn-num font-bold text-[var(--ink)]">
                                                                    ৳{Number(p.price).toLocaleString('en-IN')} · {t('Stock')}: {p.available}
                                                                </span>
                                                            </button>
                                                        ))
                                                    )}
                                                </div>
                                            </div>
                                        )}
                                    </div>

                                    {!selected.window_open && (
                                        <div className="msg-window-bar" role="status">
                                            <AlertTriangle size={15} className="shrink-0" aria-hidden="true" />
                                            <span>
                                                {selected.channel === 'whatsapp'
                                                    ? `${selected.window_hours || 24}h ${t('WhatsApp window is closed — customer must message first or send an approved WhatsApp template.')}`
                                                    : selected.channel === 'tiktok'
                                                        ? `${selected.window_hours || 48}h ${t('TikTok window is closed — customer must message first before you can reply.')}`
                                                        : selected.channel === 'instagram'
                                                            ? `${selected.window_hours || 24}h ${t('Instagram window is closed — customer must message first before you can reply.')}`
                                                            : `${selected.window_hours || 24}h ${t('Messenger window is closed — customer must message first before you can reply.')}`}
                                            </span>
                                        </div>
                                    )}

                                    {/* Thread Messages */}
                                    <div ref={threadScrollRef} className="msg-scroll flex flex-col gap-2 py-2 pr-1">
                                        {selected.thread_truncated && (
                                            <div className="self-center text-[11.5px] text-[var(--mut)]">
                                                {t('Showing the latest 300 messages')}
                                            </div>
                                        )}

                                        {(selected.messages || []).map((m) => {
                                            const role = m.direction === 'in'
                                                ? 'customer'
                                                : (m.sender === 'ai' ? 'ai' : 'seller');

                                            return (
                                                <div key={m.id} className={`msg-row is-${role}`}>
                                                    <div className="msg-sender-cap">
                                                        {role === 'customer' && (
                                                            <>
                                                                <User size={11} aria-hidden="true" />
                                                                <span>{selected.customer_name}</span>
                                                            </>
                                                        )}
                                                        {role === 'ai' && (
                                                            <>
                                                                <Bot size={11} style={{ color: 'var(--sn-acc)' }} aria-hidden="true" />
                                                                <span className="text-[var(--acc-ink)]">{t('AI Reply')}</span>
                                                            </>
                                                        )}
                                                        {role === 'seller' && (
                                                            <>
                                                                <UserCheck size={11} style={{ color: 'var(--sn-acc)' }} aria-hidden="true" />
                                                                <span>{t('Seller')}</span>
                                                            </>
                                                        )}
                                                        {m.time && <span className="font-normal">· {m.time}</span>}
                                                    </div>

                                                    <div className={`msg-bub msg-bub-${role}`}>
                                                        {(() => {
                                                            const imgSrc = m.attachment_type === 'image'
                                                                ? (m.attachment_path ? `/storage/${m.attachment_path}` : (m.attachment_meta?.url || null))
                                                                : null;
                                                            const docUrl = (m.attachment_type === 'document' || m.attachment_type === 'file')
                                                                ? (m.attachment_path ? `/storage/${m.attachment_path}` : (m.attachment_meta?.url || null))
                                                                : null;
                                                            const linkUrl = m.attachment_type === 'link'
                                                                ? (m.attachment_meta?.url || null)
                                                                : null;
                                                            return (
                                                                <>
                                                                    {imgSrc && (
                                                                        <a href={imgSrc} target="_blank" rel="noopener noreferrer" className="block mb-1.5">
                                                                            <img
                                                                                src={imgSrc}
                                                                                alt={m.attachment_meta?.name || t('Photo attachment')}
                                                                                referrerPolicy="no-referrer"
                                                                                className="block max-w-[230px] max-h-[260px] rounded-lg object-cover border border-black/10"
                                                                            />
                                                                        </a>
                                                                    )}
                                                                    {docUrl && (
                                                                        <a
                                                                            href={docUrl}
                                                                            target="_blank"
                                                                            rel="noopener noreferrer"
                                                                            className="mb-1.5 flex items-center gap-2 rounded-lg border border-black/10 bg-black/5 px-2.5 py-2 text-[12.5px] hover:opacity-90"
                                                                            style={{ color: 'inherit', textDecoration: 'none' }}
                                                                        >
                                                                            <FileText size={16} className="shrink-0" aria-hidden="true" />
                                                                            <div className="min-w-0 flex-1">
                                                                                <div className="truncate font-semibold">
                                                                                    {m.attachment_meta?.name || t('Document')}
                                                                                </div>
                                                                                {m.attachment_meta?.size ? (
                                                                                    <div className="text-[11px] opacity-75">
                                                                                        {formatFileSize(m.attachment_meta.size)}
                                                                                    </div>
                                                                                ) : null}
                                                                            </div>
                                                                            <ExternalLink size={13} className="shrink-0 opacity-75" aria-hidden="true" />
                                                                        </a>
                                                                    )}
                                                                    {linkUrl && (
                                                                        <a
                                                                            href={linkUrl}
                                                                            target="_blank"
                                                                            rel="noopener noreferrer"
                                                                            className="mb-1.5 flex items-center gap-2 rounded-lg border border-black/10 bg-black/5 px-2.5 py-1.5 text-[12px] hover:opacity-90"
                                                                            style={{ color: 'inherit', textDecoration: 'none' }}
                                                                        >
                                                                            <Link2 size={14} className="shrink-0" aria-hidden="true" />
                                                                            <div className="min-w-0 flex-1 truncate font-semibold">
                                                                                {m.attachment_meta?.title || linkUrl}
                                                                            </div>
                                                                            <ExternalLink size={12} className="shrink-0 opacity-75" aria-hidden="true" />
                                                                        </a>
                                                                    )}
                                                                    {(m.attachment_type === 'audio' || m.attachment_type === 'voice') && (() => {
                                                                        const audioSrc = m.audio_url || (m.attachment_path ? `/storage/${m.attachment_path}` : (m.attachment_meta?.url || null));
                                                                        const durSec = Number(m.duration ?? m.attachment_meta?.duration ?? 0);
                                                                        const durLabel = durSec > 0 ? `${String(Math.floor(durSec / 60)).padStart(2, '0')}:${String(Math.round(durSec % 60)).padStart(2, '0')}` : null;
                                                                        const voiceStatus = m.voice_status || (audioSrc ? 'audio_available' : 'audio_unavailable');
                                                                        const tStatus = m.direction === 'in' ? (m.transcript_status || (m.transcript ? 'ok' : null)) : null;
                                                                        const isTikTok = selected?.channel === 'tiktok';
                                                                        const unavailableMsg = m.direction === 'out'
                                                                            ? (isTikTok
                                                                                ? 'ভয়েস বার্তাটি TikTok অ্যাপে শুনুন। এই মুহূর্তে ইনবক্সে অডিও পাওয়া যাচ্ছে না।'
                                                                                : 'এই মুহূর্তে ইনবক্সে অডিও পাওয়া যাচ্ছে না।')
                                                                            : (isTikTok
                                                                                ? 'কাস্টমার একটি ভয়েস বার্তা পাঠিয়েছেন, কিন্তু ইনবক্সে অডিও পাওয়া যায়নি। অনুগ্রহ করে TikTok অ্যাপে শুনুন।'
                                                                                : 'কাস্টমারের ভয়েস বার্তার অডিও এই মুহূর্তে পাওয়া যায়নি।');
                                                                        return (
                                                                            <div className="mb-1 space-y-1">
                                                                                {audioSrc ? (
                                                                                    <>
                                                                                        <audio controls preload="metadata" src={audioSrc} className="max-w-[230px] h-8" />
                                                                                        <div className="text-[12px] opacity-85">
                                                                                            ভয়েস বার্তা{durLabel ? ` (${durLabel})` : ''}{m.transcript ? `: "${m.transcript}"` : ''}
                                                                                        </div>
                                                                                    </>
                                                                                ) : voiceStatus === 'audio_pending' ? (
                                                                                    <div className="rounded-md border border-black/10 bg-black/5 px-2.5 py-1.5 text-[12px]">
                                                                                        <div className="font-semibold">
                                                                                            ভয়েস বার্তা{durLabel ? ` (${durLabel})` : ''}
                                                                                        </div>
                                                                                        <div className="text-[11px] opacity-75">
                                                                                            ভয়েস বার্তা প্রস্তুত হচ্ছে...
                                                                                        </div>
                                                                                    </div>
                                                                                ) : (
                                                                                    <div className="rounded-md border border-black/10 bg-black/5 px-2.5 py-1.5 text-[12px]">
                                                                                        <div className="font-semibold">
                                                                                            ভয়েস বার্তা{durLabel ? ` (${durLabel})` : ''}
                                                                                        </div>
                                                                                        <div className="text-[11px] opacity-80">
                                                                                            {unavailableMsg}
                                                                                        </div>
                                                                                    </div>
                                                                                )}
                                                                                {m.direction === 'in' && tStatus && voiceStatus === 'audio_available' && (
                                                                                    <div className="text-[10.5px] opacity-70">
                                                                                        {tStatus === 'ok'
                                                                                            ? 'ট্রান্সক্রিপ্ট সম্পন্ন'
                                                                                            : tStatus === 'unclear'
                                                                                            ? 'ভয়েস স্পষ্ট বোঝা যায়নি'
                                                                                            : tStatus === 'failed'
                                                                                            ? 'ট্রান্সক্রিপশন ব্যর্থ হয়েছে'
                                                                                            : 'ট্রান্সক্রিপ্ট তৈরি হচ্ছে...'}
                                                                                    </div>
                                                                                )}
                                                                            </div>
                                                                        );
                                                                    })()}
                                                                    {m.body ? (
                                                                        <div className="whitespace-pre-wrap break-words">{renderLinkedText(m.body)}</div>
                                                                    ) : null}
                                                                </>
                                                            );
                                                        })()}
                                                    </div>

                                                    {m.direction === 'out' && m.send_status === 'failed' && (() => {
                                                        const msgs = selected.messages || [];
                                                        const hasNewerSent = msgs.some((o) => o.direction === 'out' && o.send_status !== 'failed' && Number(o.id) > Number(m.id));
                                                        return (
                                                            <div
                                                                className={hasNewerSent ? 'text-[11px] text-[var(--mut)]' : 'text-[11.5px] font-medium text-[var(--warn)]'}
                                                                title={isPlatformAdmin && m.send_error ? m.send_error : undefined}
                                                            >
                                                                {friendlyDeliveryError(m.send_error, locale)}
                                                            </div>
                                                        );
                                                    })()}

                                                    {role === 'ai' && m.rule && (
                                                        <div className="msg-ai-rule-note">
                                                            <ShieldCheck size={11} style={{ color: 'var(--ok)' }} aria-hidden="true" />
                                                            <span>{t('Rule')}: {m.rule}</span>
                                                            <span>·</span>
                                                            <Link href="/settings?group=ai">{t('Settings')}</Link>
                                                        </div>
                                                    )}
                                                </div>
                                            );
                                        })}

                                        {(!selected.messages || selected.messages.length === 0) && sortedDrafts.length === 0 && (
                                            <div className="py-6 text-center text-[13px] text-[var(--mut)]">
                                                {t('No messages yet')}
                                            </div>
                                        )}

                                        {/* Draft Queue Stack (scrolls seamlessly with thread so composer stays pinned) */}
                                        {sortedDrafts.length > 0 && (
                                            <div className="pt-1">
                                                {sortedDrafts.map((d) => (
                                                    <DraftCard
                                                        key={d.id}
                                                        draft={d}
                                                        product={selected.product}
                                                        isNewest={newestDraftId !== null && d.id === newestDraftId}
                                                    />
                                                ))}
                                            </div>
                                        )}
                                    </div>

                                    {/* Composer */}
                                    <div className="msg-composer-wrap">
                                        {savedOpen && (
                                            <div className="msg-popover" role="dialog" aria-label={t('Saved replies')}>
                                                <div className="mb-1.5 flex items-center justify-between gap-2 px-1">
                                                    <span className="text-[12px] font-bold text-[var(--ink)]">{t('Saved replies (one-tap insert)')}</span>
                                                    <button
                                                        type="button"
                                                        className="icon-btn !w-6 !h-6"
                                                        onClick={() => setSavedOpen(false)}
                                                        aria-label={t('Close')}
                                                    >
                                                        <X size={13} />
                                                    </button>
                                                </div>
                                                <div className="mb-1.5 px-1">
                                                    <input
                                                        type="search"
                                                        className="sn-input !min-h-[30px] !text-[12px]"
                                                        placeholder={t('Search saved replies...')}
                                                        value={savedQuery}
                                                        onChange={(e) => setSavedQuery(e.target.value)}
                                                    />
                                                </div>
                                                {savedReplies.length === 0 ? (
                                                    <div className="px-2 py-2 text-[12px] text-[var(--mut)]">{t('No saved replies match your search.')}</div>
                                                ) : (
                                                    savedReplies.map((sr) => (
                                                        <button
                                                            key={sr.id}
                                                            type="button"
                                                            className="msg-reply-opt"
                                                            onClick={() => insertText(sr.body)}
                                                        >
                                                            <div className="flex items-center justify-between gap-2">
                                                                <span className="text-[12.5px] font-bold text-[var(--acc-ink)]">{sr.label}</span>
                                                                {sr.relevant && <span className="rounded bg-[var(--sn-acc-soft)] px-1.5 py-0.5 text-[10px] font-bold text-[var(--acc-ink)]">{t('Suggested')}</span>}
                                                            </div>
                                                            <div className="text-[12px] text-[var(--mut)] line-clamp-2">{sr.body}</div>
                                                        </button>
                                                    ))
                                                )}
                                            </div>
                                        )}

                                        <div className="msg-composer-tools">
                                            <input
                                                ref={photoInputRef}
                                                type="file"
                                                accept="image/jpeg,image/png,image/webp,image/gif"
                                                className="hidden"
                                                data-testid="inbox-photo-input"
                                                onChange={(e) => handleFilePick(e.target.files?.[0], 'image')}
                                            />
                                            <input
                                                ref={docInputRef}
                                                type="file"
                                                accept=".pdf,.doc,.docx,.xls,.xlsx,.txt,application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document"
                                                className="hidden"
                                                data-testid="inbox-doc-input"
                                                onChange={(e) => handleFilePick(e.target.files?.[0], 'document')}
                                            />
                                            <Button
                                                type="button"
                                                variant="secondary"
                                                size="sm"
                                                onClick={() => photoInputRef.current?.click()}
                                                title={t('Attach photo (JPG, PNG, WEBP, GIF)')}
                                                data-testid="inbox-attach-photo-btn"
                                            >
                                                <ImageIcon size={13} aria-hidden="true" />
                                                <span>{t('Photo')}</span>
                                            </Button>
                                            <Button
                                                type="button"
                                                variant="secondary"
                                                size="sm"
                                                onClick={() => docInputRef.current?.click()}
                                                title={t('Attach document (PDF, DOC, DOCX, XLS, TXT)')}
                                                data-testid="inbox-attach-doc-btn"
                                            >
                                                <Paperclip size={13} aria-hidden="true" />
                                                <span>{t('Document')}</span>
                                            </Button>
                                            <Button
                                                type="button"
                                                variant={linkBarOpen || reply.data.link_url.trim() ? 'primary' : 'secondary'}
                                                size="sm"
                                                onClick={() => setLinkBarOpen((v) => !v)}
                                                title={t('Attach a clickable link')}
                                                data-testid="inbox-attach-link-btn"
                                            >
                                                <Link2 size={13} aria-hidden="true" />
                                                <span>{t('Link')}</span>
                                            </Button>
                                            <Button
                                                type="button"
                                                variant="secondary"
                                                size="sm"
                                                onClick={() => setSavedOpen((o) => !o)}
                                            >
                                                <Sparkles size={13} aria-hidden="true" />
                                                <span>{t('Saved replies')}</span>
                                            </Button>
                                            {selected.product && (
                                                <Button
                                                    type="button"
                                                    variant={isProductInfoInserted ? 'primary' : 'secondary'}
                                                    size="sm"
                                                    onClick={toggleProductInfo}
                                                    title={isProductInfoInserted ? t('Click again to remove inserted product info') : t('Insert product info')}
                                                >
                                                    {isProductInfoInserted ? <X size={13} aria-hidden="true" /> : <Package size={13} aria-hidden="true" />}
                                                    <span>{isProductInfoInserted ? t('Remove product info') : t('Insert product info')}</span>
                                                </Button>
                                            )}
                                            {canSendReply && (
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="sm"
                                                    onClick={clearComposer}
                                                    title={t('Clear message box')}
                                                    className="ml-auto"
                                                >
                                                    <X size={13} aria-hidden="true" />
                                                    <span>{t('Clear')}</span>
                                                </Button>
                                            )}
                                        </div>

                                        {linkBarOpen && (
                                            <div className="mb-2 flex flex-wrap items-center gap-1.5 rounded-lg border border-[var(--line)] bg-[var(--track-bg)] p-2" data-testid="inbox-link-bar">
                                                <input
                                                    type="url"
                                                    className="sn-input !min-h-[32px] flex-1 min-w-[180px] !text-[12px]"
                                                    placeholder="https://example.com/product"
                                                    value={reply.data.link_url}
                                                    onChange={(e) => {
                                                        setAttachError('');
                                                        reply.setData('link_url', e.target.value);
                                                    }}
                                                    data-testid="inbox-link-url-input"
                                                />
                                                <input
                                                    type="text"
                                                    className="sn-input !min-h-[32px] w-[160px] !text-[12px]"
                                                    placeholder={t('Link title (optional)')}
                                                    value={reply.data.link_title}
                                                    onChange={(e) => reply.setData('link_title', e.target.value)}
                                                    data-testid="inbox-link-title-input"
                                                />
                                                <button
                                                    type="button"
                                                    className="icon-btn !h-7 !w-7"
                                                    onClick={() => {
                                                        reply.setData((prev) => ({ ...prev, link_url: '', link_title: '' }));
                                                        setLinkBarOpen(false);
                                                    }}
                                                    aria-label={t('Remove link')}
                                                >
                                                    <X size={13} />
                                                </button>
                                            </div>
                                        )}

                                        {attachmentPreview && (
                                            <div className="mb-2 flex items-center gap-2.5 rounded-lg border border-[var(--line)] bg-[var(--track-bg)] px-2.5 py-2 text-[12px]" data-testid="inbox-attachment-preview">
                                                {attachmentPreview.kind === 'image' && attachmentPreview.previewUrl ? (
                                                    <img
                                                        src={attachmentPreview.previewUrl}
                                                        alt={attachmentPreview.name}
                                                        className="h-10 w-10 rounded object-cover border border-[var(--line)] shrink-0"
                                                    />
                                                ) : (
                                                    <span className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded bg-[var(--card)] border border-[var(--line)] text-[var(--acc-ink)]">
                                                        <FileText size={16} aria-hidden="true" />
                                                    </span>
                                                )}
                                                <div className="min-w-0 flex-1">
                                                    <div className="truncate font-semibold text-[var(--ink)]">{attachmentPreview.name}</div>
                                                    <div className="text-[11px] text-[var(--mut)]">
                                                        {formatFileSize(attachmentPreview.size)}
                                                        {selected.channel === 'tiktok' && attachmentPreview.kind === 'document'
                                                            ? ` · ${t('On TikTok, documents are delivered as a direct download link')}`
                                                            : null}
                                                    </div>
                                                </div>
                                                <button
                                                    type="button"
                                                    className="icon-btn !h-7 !w-7"
                                                    onClick={clearAttachment}
                                                    aria-label={t('Remove attachment')}
                                                >
                                                    <X size={13} />
                                                </button>
                                            </div>
                                        )}

                                        {(attachError || reply.errors.attachment || reply.errors.link_url || reply.errors.body) && (
                                            <div className="mb-1.5 text-[11.5px] font-medium text-[var(--bad)]" role="alert">
                                                {attachError || reply.errors.attachment || reply.errors.link_url || reply.errors.body}
                                            </div>
                                        )}

                                        <form onSubmit={sendReply} className="flex items-end gap-2">
                                            <textarea
                                                ref={composerRef}
                                                rows={1}
                                                placeholder={selected.window_open ? t('Type a message...') : t('24h window closed - write follow-up carefully...')}
                                                aria-label={t('Message reply')}
                                                value={reply.data.body}
                                                onChange={(e) => reply.setData('body', e.target.value)}
                                                onKeyDown={(e) => {
                                                    if (e.key === 'Enter' && !e.shiftKey) {
                                                        e.preventDefault();
                                                        sendReply(e);
                                                    }
                                                }}
                                                className="sn-input flex-1 min-w-0 !min-h-[38px] !max-h-[170px] !py-2 leading-snug resize-none"
                                            />
                                            <Button
                                                type="submit"
                                                variant="primary"
                                                disabled={reply.processing || !canSendReply}
                                                loading={reply.processing}
                                                data-testid="inbox-send-btn"
                                            >
                                                <Send size={14} aria-hidden="true" />
                                                <span>{t('Send')}</span>
                                            </Button>
                                        </form>
                                    </div>
                                </div>
                            ) : (
                                <div className="sn-card msg-thread flex-1 min-w-0 items-center justify-center !p-8">
                                    <EmptyState
                                        icon={InboxIcon}
                                        title={t('No conversation selected')}
                                        description={t('Select a customer chat from the list to view live inventory prices, AI drafts, and courier record.')}
                                    />
                                </div>
                            )}

                            {activeSelected && detailOpen && (
                                <div className="msg-detail-backdrop" onClick={() => setDetailOpen(false)} />
                            )}

                            {/* RIGHT PANE — Customer Intelligence, Courier Success Rate, Delivery & Orders */}
                            {activeSelected && (
                                <div className={`sn-card msg-detail !p-4 ${detailOpen ? 'open' : ''}`.trim()}>
                                    <div className="flex justify-end">
                                        <button
                                            type="button"
                                            className="msg-detail-close icon-btn"
                                            onClick={() => setDetailOpen(false)}
                                            aria-label={t('Close customer details')}
                                        >
                                            <X size={16} />
                                        </button>
                                    </div>

                                    <div className="text-center">
                                        <div
                                            className="mx-auto inline-flex h-12 w-12 items-center justify-center rounded-full text-[18px] font-extrabold text-white"
                                            style={{ background: ch.avatar }}
                                        >
                                            {selected.customer_name.replace('+', '').charAt(0).toUpperCase()}
                                        </div>
                                        <div className="mt-2 text-[14.5px] font-bold text-[var(--ink)]">{selected.customer_name}</div>
                                        {selected.customer_phone && (
                                            <div className="mt-1 flex justify-center">
                                                <CopyText text={selected.customer_phone} />
                                            </div>
                                        )}
                                        <div className="mt-1 text-[12px] text-[var(--mut)]">
                                            {selected.customer_address || t('No delivery address collected yet')}
                                        </div>
                                    </div>

                                    <div className="msg-cust-stats">
                                        <div>
                                            <strong className="block text-[15px] text-[var(--ink)] sn-num">{selected.stats?.orders ?? 0}</strong>
                                            <span className="text-[11px] text-[var(--mut)]">{t('Orders')}</span>
                                        </div>
                                        <div
                                            title={selected.stats?.completed > 0
                                                ? `${selected.stats.delivered}/${selected.stats.completed} (${t('Delivered')} ÷ (${t('Delivered')} + ${t('Returned')}))`
                                                : undefined}
                                        >
                                            <strong
                                                className={`block text-[15px] sn-num ${
                                                    successVerdict.tone === 'ok'
                                                        ? 'text-[var(--ok)]'
                                                        : successVerdict.tone === 'warn'
                                                            ? 'text-[var(--warn)]'
                                                            : successVerdict.tone === 'bad'
                                                                ? 'text-[var(--bad)]'
                                                                : 'text-[var(--mut)]'
                                                }`}
                                            >
                                                {selected.stats?.success !== null && selected.stats?.success !== undefined
                                                    ? `${selected.stats.success}%`
                                                    : t('New')}
                                            </strong>
                                            <span className="text-[11px] text-[var(--mut)]">
                                                {t('Success rate')}
                                                {selected.stats?.completed > 0 ? ` (${selected.stats.delivered}/${selected.stats.completed})` : ''}
                                            </span>
                                        </div>
                                        <div>
                                            <strong className="block text-[15px] text-[var(--ink)]">
                                                <Money value={selected.stats?.ltv ?? 0} />
                                            </strong>
                                            <span className="text-[11px] text-[var(--mut)]">{t('Lifetime value (delivered)')}</span>
                                        </div>
                                    </div>

                                    <div className="rounded-lg border border-[var(--line)] bg-[var(--track-bg)] px-2.5 py-2 text-[12px]">
                                        <div className="flex items-center justify-between">
                                            <span className="text-[var(--mut)]">
                                                {t('Delivery charge')} ({selected.delivery_area === 'outside' ? t('Outside Dhaka') : t('Inside Dhaka')})
                                            </span>
                                            <strong className="text-[var(--ink)]"><Money value={deliveryCharge} /></strong>
                                        </div>
                                        <div className="mt-0.5 text-[11px] text-[var(--mut)] sn-num">
                                            {t('Inside Dhaka')}: ৳{deliveryInside} · {t('Outside Dhaka')}: ৳{deliveryOutside}
                                        </div>
                                    </div>

                                    {selected.product && selected.ladder && selected.ladder.length > 1 && (
                                        <div className="mt-3.5">
                                            <div className="text-[12.5px] font-bold text-[var(--ink)]">{t('Negotiation - where the bargaining stands')}</div>
                                            <div className="mt-2 flex flex-wrap items-center gap-1.5">
                                                {selected.ladder.map((rung, i) => {
                                                    const isFloor = i === selected.ladder.length - 1;
                                                    const isNow = selected.neg_offer !== null && selected.neg_offer !== undefined && Math.abs(rung - selected.neg_offer) < 0.01;
                                                    return (
                                                        <span key={i} className="inline-flex items-center gap-1">
                                                            {i > 0 && <span className="text-[var(--mut)]">→</span>}
                                                            <span className={`msg-ladder-chip sn-num ${isNow ? 'is-now' : isFloor ? 'is-floor' : ''}`.trim()}>
                                                                ৳{Number(rung).toLocaleString('en-IN')}
                                                                {i === 0 ? ` ${t('price')}` : isNow ? ` ${t('now')}` : isFloor ? ` ${t('floor')}` : ''}
                                                            </span>
                                                        </span>
                                                    );
                                                })}
                                            </div>
                                            <div className="mt-1.5 text-[11.5px] text-[var(--mut)]">
                                                {t('The AI never goes below the floor - held back by code.')}
                                            </div>
                                        </div>
                                    )}

                                    <div className="mt-3.5">
                                        <div className="text-[12.5px] font-bold text-[var(--ink)]">{t('Previous orders (latest 5)')}</div>
                                        {selected.orders && selected.orders.length > 0 ? (
                                            <div className="mt-1.5 space-y-1.5">
                                                {selected.orders.map((o) => (
                                                    <Link
                                                        key={o.invoice}
                                                        href={o.id ? `/orders/${o.id}` : `/orders?q=${encodeURIComponent(o.invoice)}`}
                                                        className="flex items-center justify-between rounded-lg border border-[var(--line)] px-2.5 py-1.5 text-[12px] hover:border-[var(--sn-acc)]"
                                                    >
                                                        <span className="sn-mono font-bold text-[var(--acc-ink)] underline">{o.invoice}</span>
                                                        <StatusBadge label={t(o.status)} tone={o.status === 'Delivered' ? 'ok' : o.status === 'Returned' || o.status === 'Cancelled' ? 'bad' : 'info'} dot={false} />
                                                        <Money value={o.total} className="font-bold text-[var(--ink)]" />
                                                    </Link>
                                                ))}
                                            </div>
                                        ) : (
                                            <div className="mt-1 text-[12px] text-[var(--mut)]">{t('No previous orders yet')}</div>
                                        )}
                                    </div>

                                    {/* Staff Controls: Assign, Per-Conversation AI Mode, Note, Block/Unblock */}
                                    <div className="mt-3.5 space-y-2.5 border-t border-[var(--line)] pt-3">
                                        <div className="text-[12.5px] font-bold text-[var(--ink)]">{t('Staff controls')}</div>

                                        <div>
                                            <label className="mb-1 block text-[11.5px] font-semibold text-[var(--mut)]">{t('Assign to staff')}</label>
                                            <select
                                                className="sn-input !min-h-[34px] !text-[12px]"
                                                aria-label={t('Assign to staff')}
                                                value={selected.assigned_to || ''}
                                                disabled={inspectorBusy}
                                                onChange={(e) => {
                                                    setInspectorBusy(true);
                                                    router.post(
                                                        `/messages/conversations/${selected.id}/assign`,
                                                        { user_id: e.target.value ? Number(e.target.value) : null },
                                                        { preserveScroll: true, onFinish: () => setInspectorBusy(false) },
                                                    );
                                                }}
                                            >
                                                <option value="">{t('Unassigned')}</option>
                                                {(selected.staff_options || []).map((st) => (
                                                    <option key={st.id} value={st.id}>{st.name}</option>
                                                ))}
                                            </select>
                                        </div>

                                        <div>
                                            <label className="mb-1 block text-[11.5px] font-semibold text-[var(--mut)]">{t('AI mode for this chat')}</label>
                                            <select
                                                className="sn-input !min-h-[34px] !text-[12px]"
                                                aria-label={t('AI mode for this chat')}
                                                value={selected.ai_mode_override || ''}
                                                disabled={inspectorBusy}
                                                onChange={(e) => {
                                                    setInspectorBusy(true);
                                                    router.post(
                                                        `/messages/conversations/${selected.id}/ai-mode`,
                                                        { ai_mode_override: e.target.value || null },
                                                        { preserveScroll: true, onFinish: () => setInspectorBusy(false) },
                                                    );
                                                }}
                                            >
                                                <option value="">{t('Shop default')}</option>
                                                <option value="full_auto">{t('Full auto')}</option>
                                                <option value="auto">{t('Auto (safe replies)')}</option>
                                                <option value="draft">{t('Draft only')}</option>
                                                <option value="off">{t('Off')}</option>
                                            </select>
                                        </div>

                                        <form
                                            onSubmit={(e) => {
                                                e.preventDefault();
                                                setInspectorBusy(true);
                                                router.post(
                                                    `/messages/conversations/${selected.id}/note`,
                                                    { note: staffNote },
                                                    { preserveScroll: true, onFinish: () => setInspectorBusy(false) },
                                                );
                                            }}
                                            className="space-y-1.5"
                                        >
                                            <label className="block text-[11.5px] font-semibold text-[var(--mut)]">{t('Internal note')}</label>
                                            <textarea
                                                rows={2}
                                                className="sn-input !h-auto !text-[12px]"
                                                value={staffNote}
                                                onChange={(e) => setStaffNote(e.target.value)}
                                                placeholder={t('Private note for your team...')}
                                            />
                                            <div className="flex items-center justify-between gap-2">
                                                <Button type="submit" variant="secondary" size="sm" disabled={inspectorBusy}>
                                                    {t('Save note')}
                                                </Button>
                                                <Button
                                                    type="button"
                                                    variant={selected.is_blocked ? 'secondary' : 'danger'}
                                                    size="sm"
                                                    disabled={inspectorBusy}
                                                    onClick={async () => {
                                                        if (!selected.is_blocked) {
                                                            const ok = await confirmDialog(t('Block this customer? Blocked customers will receive no AI replies and cannot place chat orders.'));
                                                            if (!ok) return;
                                                        }
                                                        setInspectorBusy(true);
                                                        router.post(
                                                            `/messages/conversations/${selected.id}/block`,
                                                            {},
                                                            { preserveScroll: true, onFinish: () => setInspectorBusy(false) },
                                                        );
                                                    }}
                                                >
                                                    {selected.is_blocked ? t('Unblock customer') : t('Block customer')}
                                                </Button>
                                            </div>
                                        </form>
                                    </div>

                                    {/* Collapsible Conversation Summary (View & Edit, versioned + audit-logged) */}
                                    <details className="mt-3.5 rounded-lg border border-[var(--line)] bg-[var(--track-bg)] p-2.5 text-[12px]">
                                        <summary className="cursor-pointer font-bold text-[var(--ink)]">
                                            {t('Conversation Summary')}
                                            {selected.summary ? ` (v${selected.summary.version})` : ''}
                                        </summary>
                                        <div className="mt-2 space-y-2">
                                            {summaryEditing ? (
                                                <form
                                                    onSubmit={(e) => {
                                                        e.preventDefault();
                                                        if (!summaryDraft.trim()) return;
                                                        setInspectorBusy(true);
                                                        router.post(
                                                            `/messages/conversations/${selected.id}/summary`,
                                                            { summary_text: summaryDraft },
                                                            {
                                                                preserveScroll: true,
                                                                onSuccess: () => setSummaryEditing(false),
                                                                onFinish: () => setInspectorBusy(false),
                                                            },
                                                        );
                                                    }}
                                                    className="space-y-1.5"
                                                >
                                                    <textarea
                                                        rows={3}
                                                        className="sn-input !h-auto !text-[12px]"
                                                        value={summaryDraft}
                                                        onChange={(e) => setSummaryDraft(e.target.value)}
                                                        placeholder={t('Write or edit conversation summary...')}
                                                        required
                                                    />
                                                    <div className="flex gap-1.5">
                                                        <Button type="submit" variant="primary" size="sm" disabled={inspectorBusy}>
                                                            {t('Save summary')}
                                                        </Button>
                                                        <Button type="button" variant="ghost" size="sm" onClick={() => setSummaryEditing(false)}>
                                                            {t('Cancel')}
                                                        </Button>
                                                    </div>
                                                </form>
                                            ) : (
                                                <>
                                                    <div className="whitespace-pre-wrap text-[var(--ink)]">
                                                        {selected.summary?.text || t('No conversation summary yet.')}
                                                    </div>
                                                    {selected.summary?.updated_at && (
                                                        <div className="text-[11px] text-[var(--mut)]">
                                                            {selected.summary.updated_at}
                                                            {selected.summary.is_manual ? ` · ${t('Edited manually')}` : ''}
                                                        </div>
                                                    )}
                                                    <div className="flex flex-wrap gap-1.5">
                                                        <Button type="button" variant="secondary" size="sm" onClick={() => setSummaryEditing(true)}>
                                                            {t('Edit summary')}
                                                        </Button>
                                                        <Button
                                                            type="button"
                                                            variant="ghost"
                                                            size="sm"
                                                            disabled={inspectorBusy}
                                                            onClick={() => {
                                                                setInspectorBusy(true);
                                                                router.post(`/messages/conversations/${selected.id}/summary/regenerate`, {}, {
                                                                    preserveScroll: true,
                                                                    onFinish: () => setInspectorBusy(false),
                                                                });
                                                            }}
                                                        >
                                                            <RefreshCw size={12} aria-hidden="true" />
                                                            <span>{t('Regenerate')}</span>
                                                        </Button>
                                                    </div>
                                                </>
                                            )}
                                        </div>
                                    </details>

                                    {/* Collapsible AI Run Trace (Simple for seller; Full trace for admin & view-as) */}
                                    {selected.ai_run_trace && (
                                        <details className="mt-3 rounded-lg border border-[var(--line)] bg-[var(--track-bg)] p-2.5 text-[12px]">
                                            <summary className="cursor-pointer font-bold text-[var(--ink)]">
                                                {selected.ai_run_trace.is_full ? t('AI Run Trace (Admin)') : t('Why the AI replied this way')}
                                            </summary>
                                            <div className="mt-2 space-y-1.5 text-[11.5px] text-[var(--ink)]">
                                                <div>
                                                    <span className="text-[var(--mut)]">{t('Action')}: </span>
                                                    <strong>{selected.ai_run_trace.final_action}</strong>
                                                </div>
                                                {selected.ai_run_trace.mode && (
                                                    <div>
                                                        <span className="text-[var(--mut)]">{t('Mode')}: </span>
                                                        <strong>{selected.ai_run_trace.mode}</strong>
                                                    </div>
                                                )}
                                                {selected.ai_run_trace.rule_used && (
                                                    <div>
                                                        <span className="text-[var(--mut)]">{t('Rule used')}: </span>
                                                        <strong>{selected.ai_run_trace.rule_used}</strong>
                                                    </div>
                                                )}
                                                {selected.ai_run_trace.intents?.length > 0 && (
                                                    <div>
                                                        <span className="text-[var(--mut)]">{t('Intent')}: </span>
                                                        <span>{selected.ai_run_trace.intents.join(', ')}</span>
                                                    </div>
                                                )}
                                                {selected.ai_run_trace.product_used && (
                                                    <div>
                                                        <span className="text-[var(--mut)]">{t('Product used')}: </span>
                                                        <strong>{selected.ai_run_trace.product_used}</strong>
                                                    </div>
                                                )}
                                                {selected.ai_run_trace.tools_used?.length > 0 && (
                                                    <div>
                                                        <span className="text-[var(--mut)]">{t('Tools used')}: </span>
                                                        <span>{selected.ai_run_trace.tools_used.join(', ')}</span>
                                                    </div>
                                                )}
                                                {selected.ai_run_trace.handoff_reason && (
                                                    <div>
                                                        <span className="text-[var(--mut)]">{t('Handoff reason')}: </span>
                                                        <strong>{selected.ai_run_trace.handoff_reason}</strong>
                                                    </div>
                                                )}
                                                {selected.ai_run_trace.is_full && (
                                                    <div className="mt-2 space-y-1.5 border-t border-[var(--line)] pt-2">
                                                        <div>
                                                            <span className="text-[var(--mut)]">{t('Pipeline')}: </span>
                                                            <strong>{selected.ai_run_trace.pipeline_mode}</strong> · {t('Fallback L')}{selected.ai_run_trace.fallback_level}
                                                            {selected.ai_run_trace.fallback_reason ? ` (${selected.ai_run_trace.fallback_reason})` : ''}
                                                        </div>
                                                        <div>
                                                            <span className="text-[var(--mut)]">{t('Cost / Latency')}: </span>
                                                            <span className="sn-num">
                                                                ৳{Number(selected.ai_run_trace.cost_bdt || 0).toFixed(4)} (${Number(selected.ai_run_trace.cost_usd || 0).toFixed(6)}) · {selected.ai_run_trace.latency_ms}ms
                                                            </span>
                                                        </div>
                                                        {selected.ai_run_trace.context_sections?.length > 0 && (
                                                            <div>
                                                                <span className="text-[var(--mut)]">{t('Context sections')}: </span>
                                                                <span>{selected.ai_run_trace.context_sections.join(', ')}</span>
                                                                {selected.ai_run_trace.trimmed_sections?.length > 0 && (
                                                                    <span className="text-[var(--warn)]"> ({t('Trimmed')}: {selected.ai_run_trace.trimmed_sections.join(', ')})</span>
                                                                )}
                                                            </div>
                                                        )}
                                                        <details>
                                                            <summary className="cursor-pointer font-semibold text-[var(--acc-ink)]">{t('Understanding JSON')}</summary>
                                                            <pre className="mt-1 max-h-36 overflow-auto rounded bg-[var(--card)] p-1.5 text-[10.5px]">
                                                                {JSON.stringify(selected.ai_run_trace.understanding_json, null, 2)}
                                                            </pre>
                                                        </details>
                                                        <details>
                                                            <summary className="cursor-pointer font-semibold text-[var(--acc-ink)]">{t('Tool calls & results')}</summary>
                                                            <pre className="mt-1 max-h-36 overflow-auto rounded bg-[var(--card)] p-1.5 text-[10.5px]">
                                                                {JSON.stringify(selected.ai_run_trace.tool_calls, null, 2)}
                                                            </pre>
                                                        </details>
                                                        <details>
                                                            <summary className="cursor-pointer font-semibold text-[var(--acc-ink)]">{t('Validator result')}</summary>
                                                            <pre className="mt-1 max-h-36 overflow-auto rounded bg-[var(--card)] p-1.5 text-[10.5px]">
                                                                {JSON.stringify(selected.ai_run_trace.validator_result, null, 2)}
                                                            </pre>
                                                        </details>
                                                    </div>
                                                )}
                                            </div>
                                        </details>
                                    )}

                                    <div className="mt-4 space-y-2 border-t border-[var(--line)] pt-3">
                                        <Button
                                            variant={selected.ai_paused ? 'primary' : 'secondary'}
                                            className="w-full"
                                            onClick={() => router.post(`/messages/conversations/${selected.id}/toggle-ai`, {}, { preserveScroll: true })}
                                        >
                                            {selected.ai_paused ? t('Give the chat back to AI') : t('Take over chat')}
                                        </Button>

                                        {canCreateOrder && (
                                            orderGate.allowed ? (
                                                <Link href={createOrderHref} className="sn-btn sn-btn-pri w-full justify-center">
                                                    {t('Create Order')}
                                                </Link>
                                            ) : (
                                                <Button variant="danger" className="w-full" disabled>
                                                    <Ban size={14} aria-hidden="true" />
                                                    <span>{t('Order Blocked (Stock 0)')}</span>
                                                </Button>
                                            )
                                        )}

                                        {canDeleteContact && (
                                            <Button
                                                variant="ghost"
                                                size="sm"
                                                className="w-full"
                                                disabled={inspectorBusy}
                                                onClick={async () => {
                                                    if (await confirmDialog(t('Delete this contact\'s messages, summaries, and AI context snapshots? Past orders are retained as required by law.'))) {
                                                        setInspectorBusy(true);
                                                        router.post(
                                                            `/messages/conversations/${selected.id}/delete-contact-data`,
                                                            { confirmed: true },
                                                            { preserveScroll: true, onFinish: () => setInspectorBusy(false) },
                                                        );
                                                    }
                                                }}
                                            >
                                                {t('Delete contact data')}
                                            </Button>
                                        )}
                                    </div>
                                </div>
                            )}
                        </div>
                    </>
                )}
            </div>
        </AppLayout>
    );
}
