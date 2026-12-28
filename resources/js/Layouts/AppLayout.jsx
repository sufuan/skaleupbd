import ConfirmHost from '@/Components/ConfirmHost';
import PhoneHost from '@/Components/PhoneHost';
import LanguageSwitcher from '@/Components/LanguageSwitcher';
import { NotificationPanelRow } from '@/Components/PushControl';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import {
    claimSoundKey,
    initAudioUnlock,
    isSoundEnabled,
    notifyIncomingMessage,
    playNotificationChime,
    setSoundEnabled as persistSoundEnabled,
} from '@/lib/notificationSound';
import {
    buildAdaptiveStorefrontMenu,
    buildLockedSellerNav,
    isFirstTimeSellerLocked,
} from '@/lib/storefrontOnboarding';
import { buildSettingsSearchIndex } from '@/Pages/Settings/settingsSearch';
import { Link, router, usePage } from '@inertiajs/react';
import {
    AlertCircle,
    AlertTriangle,
    ArrowLeft,
    BarChart3,
    Bell,
    Briefcase,
    CheckCircle2,
    CheckSquare,
    ChevronRight,
    Coins,
    CreditCard,
    FileBarChart2,
    FileText,
    HelpCircle,
    Inbox,
    Layers,
    LayoutGrid,
    LifeBuoy,
    Lock,
    LogOut,
    Megaphone,
    Menu,
    MessageSquare,
    Moon,
    Package,
    PanelLeftClose,
    PanelLeftOpen,
    Phone,
    Plus,
    Search,
    Send,
    Settings,
    ShieldAlert,
    ShoppingCart,
    Store,
    Sun,
    Truck,
    User,
    Users,
    Volume2,
    VolumeX,
    Wallet,
    X,
} from 'lucide-react';
import { createContext, useContext, useEffect, useMemo, useRef, useState } from 'react';
import './sidebar.css';

// Live counts for sidebar/topbar badges, refreshed by polling /sidebar-counts.
const CountsContext = createContext({});

// Badge keys backed by the server-side seen watermark (visiting the
// owning sub-menu page clears the badge until something new arrives).
// messages_inbox is NOT here: it counts AI drafts waiting for approval.
const WATERMARKED_KEYS = ['orders_list', 'delivery_ready', 'purchases_toreceive', 'work_control', 'sellers_pending'];

// Consistent Lucide SVG line icons mapped to the backend RouteRegistry::menuFor icon keys.
const ICON_MAP = {
    grid: LayoutGrid,
    search: Search,
    box: Package,
    truck: Truck,
    layers: Layers,
    chat: MessageSquare,
    cart: ShoppingCart,
    check: CheckSquare,
    phone: Phone,
    inbox: Inbox,
    chart: BarChart3,
    megaphone: Megaphone,
    users: Users,
    briefcase: Briefcase,
    wallet: Wallet,
    store: Store,
    report: FileBarChart2,
    gear: Settings,
    help: HelpCircle,
    send: Send,
    bell: Bell,
    bulb: LifeBuoy,
    sun: Sun,
    moon: Moon,
    plus: Plus,
    file: FileText,
    logout: LogOut,
    x: X,
};

function NavIcon({ name, size = 17, strokeWidth = 1.75 }) {
    const Icon = ICON_MAP[name] || LayoutGrid;
    return <Icon size={size} strokeWidth={strokeWidth} aria-hidden="true" />;
}

const mod = (slug) => `/module/${slug}`;

// ধাপ ২: the sidebar structure arrives server-built in props.nav
// (RouteRegistry::menuFor), already filtered by the user's module
// ticks. Quick Search derives its index from those same sections,
// so a page the user cannot open is never offered here either.
function buildSearchIndex(sections, settingsMode = 'seller') {
    return (sections || []).flatMap((g) => g.items.filter((item) => !item.locked).flatMap((item) => {
        if (item.settings) {
            const subEntries = buildSettingsSearchIndex({ mode: settingsMode }).map((s) => ({
                label: s.label,
                href: s.tid ? `/settings?group=${s.gid}&tab=${s.tid}` : `/settings?group=${s.gid}`,
                group: `Settings · ${s.groupLabel}`,
                keywords: s.keywords || '',
            }));
            return [
                { label: item.label, href: item.href, group: g.sec || 'Scalenow Bd' },
                ...subEntries,
            ];
        }
        return [
            { label: item.label, href: item.href, group: g.sec || 'Scalenow Bd' },
            ...(item.children || []).filter((c) => !(c && typeof c === 'object' && c.note)).map((c) => (typeof c === 'object'
                ? { label: c.label, href: c.href, group: item.label }
                : { label: c, href: item.href, group: item.label })),
        ];
    }));
}

const ASK_TOPICS = [
    { q: 'How do I connect a courier?', a: 'Go to Settings → Connect Accounts → Courier. Open your courier (Pathao, Steadfast and others), put in the account details from your own courier account, and save. Delivery charges are set on the same card.', href: '/settings?group=api&tab=courier', link: 'Open Courier Integration' },
    { q: 'How do I change the default courier?', a: 'Settings → Connect Accounts → Courier - the Default Courier choice at the bottom of the page. New orders suggest this courier first in Ready to Ship.', href: '/settings?group=api&tab=courier', link: 'Open Courier Integration' },
    { q: 'How does AI reply work?', a: 'Settings → AI & Auto Reply is where everything is set: Rule Brain holds your ready answers, AI Reply sets how much the AI may do alone, and Price & Negotiation sets the discount steps and the lowest price. Messages is only for daily work.', href: '/settings?group=ai', link: 'Open AI & Auto Reply' },
    { q: 'How do I connect WhatsApp?', a: 'Settings → Connect Accounts → Messaging. WhatsApp connects through the guided sign-up - you do not need to type any long keys. One WhatsApp account per shop.', href: '/settings?group=api&tab=channels', link: 'Open Messaging Channels' },
    { q: 'Where do I see low stock?', a: 'Inventory → Inventory Dashboard has a Low Stock tab with every product that is running out, so you can purchase or transfer stock in time.', href: '/inventory/dashboard', link: 'Open Inventory' },
    { q: 'An order is not going to the courier', a: 'Open Delivery → Ready to Ship. Approved orders wait there. Pick the courier and press Send to Courier - if a booking fails, the reason shows on the row and you can press Retry.', href: '/delivery/ready', link: 'Open Ready to Ship' },
];

const KIND_ICON = { message: 'chat', order: 'box', delivery: 'truck', stock: 'layers', task: 'check', info: 'bell' };

// Remember at most ONE manually opened dropdown across Inertia page remounts
// (single-accordion pattern so multiple open dropdowns never crowd the sidebar).
let LAST_OPEN_GROUP = null;

// Sidebar scroll position kept across per-page remounts.
let SB_SCROLL_TOP = 0;

function isItemActive(item, current, pageUrl, winHref) {
    const childIsWinner = (c) => !!c && typeof c === 'object' && !!c.href && winHref != null && c.href === winHref;
    const settingsGroup = item.settings && current.startsWith('/settings')
        ? (new URLSearchParams((pageUrl || '').split('?')[1] || '').get('group') || 'home')
        : null;
    const activeSettingsChild = settingsGroup
        ? (item.children || []).find((c) => c.g === settingsGroup) || null
        : null;
    return {
        childIsWinner,
        activeSettingsChild,
        active: !!activeSettingsChild
            || (item.children || []).some(childIsWinner)
            || (winHref != null && item.href === winHref)
            || (winHref == null && item.href && current.startsWith(item.href)),
    };
}

// Badge counts live on the SUB-MENU item they belong to (each child may
// carry a badgeKey into the counts object). A parent with children shows
// the SUM of its own + its children's counts, but only while collapsed —
// once the dropdown opens, the badge moves down to the owning child.
function NavGroup({ item, groupId, current, winHref, rail, open, onToggle }) {
    const page = usePage();
    const pageProps = page.props;
    const counts = useContext(CountsContext);
    const val = (k) => (k ? Number(counts[k] ?? pageProps.sidebarCounts?.[k] ?? 0) : 0);
    const childVal = (c) => (c && typeof c === 'object' ? val(c.badgeKey) : 0);
    const ownVal = val(item.badgeKey);
    const total = ownVal + (item.children || []).reduce((s, c) => s + childVal(c), 0);

    const { childIsWinner, activeSettingsChild, active } = isItemActive(item, current, page.url, winHref);
    const labelText = t(item.label);

    // Store setup lock: the menu stays VISIBLE but disabled until the
    // seller finishes store setup (owner spec 2026-12-07).
    if (item.locked) {
        return (
            <div className="nav-item locked" aria-disabled="true" title={t('Locked - finish your store setup first')}>
                <span className="nav-ic"><NavIcon name={item.icon} /></span>
                <span className="nav-item-label">{labelText}</span>
                <Lock size={13} strokeWidth={2} style={{ marginLeft: 'auto', flexShrink: 0 }} aria-hidden="true" />
            </div>
        );
    }

    // No children - or an EMPTY children list: plain link to the group's page.
    if (!item.children || item.children.length === 0) {
        return (
            <Link
                href={item.href}
                className={`nav-item ${active ? 'act' : ''}`}
                title={rail ? labelText : undefined}
                aria-current={active ? 'page' : undefined}
            >
                <span className="nav-ic"><NavIcon name={item.icon} /></span>
                <span className="nav-item-label">{labelText}</span>
                {ownVal > 0 && <span className="badge">{toLocaleDigits(ownVal)}</span>}
            </Link>
        );
    }

    return (
        <>
            <button
                type="button"
                className={`nav-item nav-item-btn ${open ? 'open' : ''} ${active ? 'act' : ''}`}
                onClick={() => onToggle(groupId)}
                aria-expanded={open}
                title={rail ? labelText : undefined}
            >
                <span className="nav-ic"><NavIcon name={item.icon} /></span>
                <span className="nav-item-label">{labelText}</span>
                {item.badge && <span className="badge">{toLocaleDigits(item.badge)}</span>}
                {!open && total > 0 && <span className="badge">{toLocaleDigits(total)}</span>}
                <span className="chev" aria-hidden="true">
                    <ChevronRight size={15} strokeWidth={2} />
                </span>
            </button>
            {open && (
                <div className="sub-items">
                    {item.children.map((c) => item.settings ? (
                        c.href ? (
                            <Link key={c.label} href={c.href} className={`nav-item ${childIsWinner(c) ? 'act' : ''}`} aria-current={childIsWinner(c) ? 'page' : undefined}>
                                <span className="nav-item-label">{t(c.label)}</span>
                            </Link>
                        ) : (
                            <Link key={`${c.g}-${c.t || ''}`} href={c.t ? `/settings?group=${c.g}&tab=${c.t}` : `/settings?group=${c.g}`} className={`nav-item ${activeSettingsChild === c ? 'act' : ''}`} aria-current={activeSettingsChild === c ? 'page' : undefined}>
                                <span className="nav-item-label">{t(c.label)}</span>
                            </Link>
                        )
                    ) : typeof c === 'object' ? (
                        c.note ? (
                            <div key={c.note} className="sm mut" style={{ padding: '8px 10px', fontSize: 12 }}>{t(c.note)}</div>
                        ) : (
                            <Link
                                key={c.label}
                                href={c.href}
                                title={c.badgeTitle ? t(c.badgeTitle) : undefined}
                                className={`nav-item ${childIsWinner(c) ? 'act' : ''}`}
                                aria-current={childIsWinner(c) ? 'page' : undefined}
                            >
                                <span className="nav-item-label">{t(c.label)}</span>
                                {childVal(c) > 0 && <span className="badge">{toLocaleDigits(childVal(c))}</span>}
                            </Link>
                        )
                    ) : (
                        <Link key={c} href={item.href} className="nav-item">
                            <span className="nav-item-label">{t(c)}</span>
                        </Link>
                    ))}
                </div>
            )}
        </>
    );
}

function SearchModal({ close, index }) {
    const [q, setQ] = useState('');
    const [sel, setSel] = useState(0);
    const inputRef = useRef(null);
    useEffect(() => { inputRef.current?.focus(); }, []);
    const results = useMemo(() => {
        const needle = q.trim().toLowerCase();
        const words = needle.split(/\s+/).filter(Boolean);
        const list = words.length
            ? index.filter((x) => {
                const hay = `${t(x.label)} ${x.label} ${x.group || ''} ${x.keywords || ''}`.toLowerCase();
                return words.every((w) => hay.includes(w));
            })
            : index;
        return list.slice(0, 9);
    }, [q, index]);
    useEffect(() => { setSel(0); }, [q]);
    const go = (item) => { if (item) { close(); router.visit(item.href); } };
    return (
        <div className="overlay" onClick={close}>
            <div className="search-box" role="dialog" aria-modal="true" aria-label={t('Quick Search')} onClick={(e) => e.stopPropagation()}>
                <div className="search-inp">
                    <Search size={18} strokeWidth={1.75} style={{ color: 'var(--mut)', flexShrink: 0 }} aria-hidden="true" />
                    <input
                        ref={inputRef}
                        value={q}
                        onChange={(e) => setQ(e.target.value)}
                        placeholder={t('Search pages, orders, settings…')}
                        aria-label={t('Quick Search')}
                        onKeyDown={(e) => {
                            if (e.key === 'ArrowDown') { e.preventDefault(); setSel((s) => Math.min(s + 1, results.length - 1)); }
                            if (e.key === 'ArrowUp') { e.preventDefault(); setSel((s) => Math.max(s - 1, 0)); }
                            if (e.key === 'Enter') { e.preventDefault(); go(results[sel]); }
                        }}
                    />
                    <kbd style={{ fontSize: 10, fontFamily: 'var(--sn-font-mono)', border: '1px solid var(--line)', borderRadius: 5, padding: '2px 6px', color: 'var(--mut)' }}>ESC</kbd>
                </div>
                <div className="search-list">
                    {results.length === 0 && <div className="sm mut" style={{ padding: '16px 14px' }}>{t('Nothing found for that search')}</div>}
                    {results.map((r, i) => (
                        <button key={`${r.label}-${r.href}-${i}`} type="button" className={`search-item ${i === sel ? 'sel' : ''}`} onMouseEnter={() => setSel(i)} onClick={() => go(r)}>
                            <span>{t(r.label)}</span>
                            <small>{t(r.group)}</small>
                        </button>
                    ))}
                </div>
            </div>
        </div>
    );
}

function NotificationsPanel({ close, liveItems = null }) {
    const { notifications } = usePage().props;
    const items = Array.isArray(liveItems) ? liveItems : (notifications?.items || []);
    const [soundOn, setSoundOn] = useState(() => isSoundEnabled());
    const toggleSound = () => {
        const next = !soundOn;
        setSoundOn(next);
        persistSoundEnabled(next);
        if (next) playNotificationChime(true);
    };
    const countsRefresh = () => window.dispatchEvent(new Event('skaleup:counts-refresh'));
    const openItem = (n) => {
        close();
        if (!n.read) {
            router.post(`/notifications/${n.id}/read`, {}, {
                preserveScroll: true,
                onSuccess: countsRefresh,
                onFinish: () => { if (n.link) router.visit(n.link); },
            });
        } else if (n.link) {
            router.visit(n.link);
        }
    };
    return (
        <div className="notif-panel" role="dialog" aria-label={t('Notifications')}>
            <div className="notif-head">
                <b>{t('Notifications')}</b>
                <span className="spacer" />
                <button
                    type="button"
                    className="icon-btn"
                    style={{ width: 28, height: 28, marginRight: 6 }}
                    onClick={toggleSound}
                    title={soundOn ? t('Notification sound on — click to mute') : t('Notification sound muted — click to enable')}
                    aria-label={soundOn ? t('Mute notification sound') : t('Enable notification sound')}
                    data-testid="topbar-sound-toggle"
                >
                    {soundOn ? <Volume2 size={14} aria-hidden="true" /> : <VolumeX size={14} aria-hidden="true" />}
                </button>
                <button
                    type="button"
                    className="auth-link"
                    onClick={() => router.post('/notifications/read-all', {}, { preserveScroll: true, onSuccess: countsRefresh })}
                >
                    {t('Mark all read')}
                </button>
            </div>
            <NotificationPanelRow />
            {items.length === 0 && <div className="sm mut" style={{ padding: '18px 16px', textAlign: 'center' }}>{t('No notifications yet')}</div>}
            {items.map((n) => (
                <button key={n.id} type="button" className={`notif-item ${n.read ? '' : 'unread'}`} onClick={() => openItem(n)}>
                    <span className="notif-ic"><NavIcon name={KIND_ICON[n.kind] || 'bell'} size={16} /></span>
                    <span style={{ flex: 1, minWidth: 0 }}>
                        <span className="b" style={{ display: 'block', fontSize: 13.5 }}>{n.title}</span>
                        {n.body && <span className="sm mut" style={{ display: 'block', marginTop: 1 }}>{n.body}</span>}
                        <span className="sm mut">{n.time}</span>
                    </span>
                    {!n.read && <span aria-hidden="true" style={{ width: 8, height: 8, borderRadius: '50%', background: 'var(--sn-acc)', flexShrink: 0, marginTop: 5 }} />}
                </button>
            ))}
        </div>
    );
}

function AskDrawer({ close }) {
    const [q, setQ] = useState('');
    const [loading, setLoading] = useState(false);
    const [messages, setMessages] = useState([]);

    const askQuestion = async (rawText) => {
        const question = String(rawText ?? q).trim();
        if (!question || loading) return;
        setQ('');
        setMessages((prev) => [...prev, { role: 'user', text: question }]);
        setLoading(true);
        try {
            const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
            const res = await fetch('/assistant/ask', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrf,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({ question }),
            });
            const data = await res.json().catch(() => ({}));
            if (res.ok && data?.answer) {
                setMessages((prev) => [
                    ...prev,
                    {
                        role: 'assistant',
                        text: data.answer,
                        links: Array.isArray(data.links) ? data.links : [],
                        source: data.source || 'fallback',
                    },
                ]);
            } else {
                setMessages((prev) => [
                    ...prev,
                    {
                        role: 'assistant',
                        text: data?.message || t('Could not reach the assistant right now. Please try again in a moment.'),
                        links: [],
                        source: 'error',
                    },
                ]);
            }
        } catch {
            setMessages((prev) => [
                ...prev,
                {
                    role: 'assistant',
                    text: t('Connection issue while contacting the assistant. Please try again.'),
                    links: [],
                    source: 'error',
                },
            ]);
        } finally {
            setLoading(false);
        }
    };

    const onSubmit = (e) => {
        e.preventDefault();
        askQuestion(q);
    };

    return (
        <>
            <div className="overlay" style={{ padding: 0, background: 'rgba(24,10,38,.4)' }} onClick={close} />
            <div className="ask-drawer" role="dialog" aria-modal="true" aria-label={t('Ask Scalenow Bd')}>
                <div className="ask-head">
                    <span className="notif-ic" aria-hidden="true">
                        <HelpCircle size={17} strokeWidth={1.8} />
                    </span>
                    <div style={{ flex: 1, minWidth: 0 }}>
                        <div className="b">{t('Ask Scalenow Bd')}</div>
                        <div className="sm mut">{t('AI assistant powered by your live shop settings')}</div>
                    </div>
                    <button type="button" className="icon-btn" onClick={close} aria-label={t('Close')}>
                        <X size={18} strokeWidth={1.75} />
                    </button>
                </div>
                <div className="ask-body" style={{ display: 'flex', flexDirection: 'column', gap: 12 }}>
                    <div>
                        <div className="b sm" style={{ marginBottom: 8 }}>{t('Quick questions')}</div>
                        <div>
                            {ASK_TOPICS.map((x) => (
                                <button
                                    key={x.q}
                                    type="button"
                                    className="topic-chip"
                                    disabled={loading}
                                    onClick={() => askQuestion(t(x.q))}
                                >
                                    {t(x.q)}
                                </button>
                            ))}
                        </div>
                    </div>

                    {messages.length === 0 ? (
                        <div className="ask-answer" style={{ marginTop: 4 }}>
                            <div className="b" style={{ marginBottom: 4 }}>{t('Ask anything about your shop')}</div>
                            <div className="sm mut">
                                {t('Ask about Orders, POS, Inventory, Storefront, Courier, Messenger/WhatsApp AI, or Points in Bangla or English.')}
                            </div>
                        </div>
                    ) : (
                        <div style={{ display: 'flex', flexDirection: 'column', gap: 10 }}>
                            {messages.map((m, idx) => (
                                <div
                                    key={idx}
                                    className={m.role === 'user' ? '' : 'ask-answer'}
                                    style={m.role === 'user' ? {
                                        alignSelf: 'flex-end',
                                        maxWidth: '88%',
                                        background: '#411550',
                                        color: '#ffffff',
                                        borderRadius: 12,
                                        padding: '8px 12px',
                                        fontSize: 13.5,
                                        lineHeight: 1.45,
                                    } : { marginTop: 0 }}
                                >
                                    <div style={{ whiteSpace: 'pre-line', fontSize: 13.5, lineHeight: 1.5 }}>{m.text}</div>
                                    {m.role === 'assistant' && m.source === 'gemini' && (
                                        <div className="sm mut" style={{ marginTop: 6, fontSize: 11 }}>
                                            {t('Answered by Gemini AI')}
                                        </div>
                                    )}
                                    {Array.isArray(m.links) && m.links.length > 0 && (
                                        <div style={{ display: 'flex', flexWrap: 'wrap', gap: 6, marginTop: 10 }}>
                                            {m.links.map((lk) => (
                                                <Link
                                                    key={lk.href}
                                                    href={lk.href}
                                                    className="btn pri"
                                                    style={{ fontSize: 12, padding: '6px 12px', minHeight: 32 }}
                                                    onClick={close}
                                                >
                                                    {t(lk.label)}
                                                </Link>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            ))}
                            {loading && (
                                <div className="ask-answer" style={{ marginTop: 0 }}>
                                    <span className="sm mut">{t('Thinking with your shop data...')}</span>
                                </div>
                            )}
                        </div>
                    )}
                </div>
                <form className="ask-foot" onSubmit={onSubmit} style={{ display: 'flex', gap: 8 }}>
                    <input
                        className="inp"
                        style={{ flex: 1 }}
                        value={q}
                        onChange={(e) => setQ(e.target.value)}
                        placeholder={t('Ask anything in Bangla or English...')}
                        aria-label={t('Ask anything in Bangla or English...')}
                        disabled={loading}
                    />
                    <button
                        type="submit"
                        className="btn pri"
                        style={{ padding: '0 14px', minHeight: 38, flexShrink: 0 }}
                        disabled={loading || !q.trim()}
                    >
                        {t('Send')}
                    </button>
                </form>
            </div>
        </>
    );
}

export default function AppLayout({ children }) {
    const page = usePage();
    const { url, props } = page;
    const current = url.split('?')[0];
    const [searchOpen, setSearchOpen] = useState(false);
    const [sbOpen, setSbOpen] = useState(false);
    const [rail, setRail] = useState(() => typeof localStorage !== 'undefined' && localStorage.getItem('sb-rail') === '1');
    const isSettingsRoute = current === '/settings' || current.startsWith('/settings/');
    const [settingsExpanded, setSettingsExpanded] = useState(false);
    useEffect(() => {
        if (!isSettingsRoute) setSettingsExpanded(false);
    }, [isSettingsRoute]);
    const effectiveRail = isSettingsRoute ? !settingsExpanded : rail;
    const toggleRail = () => {
        if (isSettingsRoute) {
            setSettingsExpanded((v) => !v);
            return;
        }
        setRail((v) => { try { localStorage.setItem('sb-rail', v ? '0' : '1'); } catch {} return !v; });
    };
    const [notifOpen, setNotifOpen] = useState(false);
    const notifRef = useRef(null);
    const [userMenuOpen, setUserMenuOpen] = useState(false);
    const userMenuRef = useRef(null);
    const [askOpen, setAskOpen] = useState(false);
    const [theme, setTheme] = useState(() => {
        if (typeof document !== 'undefined' && document.documentElement.dataset.theme) {
            return document.documentElement.dataset.theme;
        }
        try {
            const saved = typeof localStorage !== 'undefined' ? localStorage.getItem('skaleup_theme') : null;
            if (saved === 'dark' || saved === 'light') return saved;
        } catch { /* ignore */ }
        return 'light';
    });
    const [toast, setToast] = useState(null);
    const [liveCounts, setLiveCounts] = useState(null);
    const [liveNotifItems, setLiveNotifItems] = useState(null);
    const [liveMsgAlert, setLiveMsgAlert] = useState(null);
    const lastInboundIdRef = useRef(0);
    const lastNotifIdRef = useRef(0);
    const currentPathRef = useRef(current);
    currentPathRef.current = current;

    useEffect(() => {
        initAudioUnlock();
    }, []);

    useEffect(() => {
        if (!props.sidebarCounts) return;
        setLiveCounts({
            ...props.sidebarCounts,
            notifications_unread: props.notifications?.unread ?? props.sidebarCounts.notifications_unread ?? 0,
        });
        if (Array.isArray(props.notifications?.items)) {
            setLiveNotifItems(props.notifications.items);
            const topId = Number(props.notifications.items[0]?.id || 0);
            if (topId > lastNotifIdRef.current) lastNotifIdRef.current = topId;
        }
        const initInId = Number(props.sidebarCounts?.latest_inbound?.id || 0);
        if (initInId > lastInboundIdRef.current) lastInboundIdRef.current = initInId;
    }, [props.sidebarCounts, props.notifications?.unread, props.notifications?.items]);
    const counts = {
        orders_list: liveCounts?.orders_list ?? props.sidebarCounts?.orders_list ?? 0,
        delivery_ready: liveCounts?.delivery_ready ?? props.sidebarCounts?.delivery_ready ?? 0,
        notifications_unread: liveCounts?.notifications_unread ?? props.notifications?.unread ?? 0,
        messages_inbox: liveCounts?.messages_inbox ?? props.sidebarCounts?.messages_inbox ?? 0,
        purchases_toreceive: liveCounts?.purchases_toreceive ?? props.sidebarCounts?.purchases_toreceive ?? 0,
        work_control: liveCounts?.work_control ?? props.sidebarCounts?.work_control ?? 0,
        sellers_pending: liveCounts?.sellers_pending ?? props.sidebarCounts?.sellers_pending ?? 0,
        callcenter_missed: liveCounts?.callcenter_missed ?? props.sidebarCounts?.callcenter_missed ?? 0,
        callcenter_pending_payments: liveCounts?.callcenter_pending_payments ?? props.sidebarCounts?.callcenter_pending_payments ?? 0,
        callcenter_new_leads: liveCounts?.callcenter_new_leads ?? props.sidebarCounts?.callcenter_new_leads ?? 0,
    };
    const unread = counts.notifications_unread;

    useEffect(() => {
        if (typeof window === 'undefined') return undefined;
        const onInboxUnread = (e) => {
            const next = Number(e?.detail?.count);
            if (!Number.isFinite(next)) return;
            setLiveCounts((prev) => ({ ...(prev || {}), messages_inbox: Math.max(0, next) }));
        };
        window.addEventListener('scalenow:inbox-unread', onInboxUnread);
        return () => window.removeEventListener('scalenow:inbox-unread', onInboxUnread);
    }, []);

    useEffect(() => {
        if (typeof document !== 'undefined') {
            document.documentElement.dataset.theme = theme;
        }
    }, [theme]);

    useEffect(() => {
        // Reset watermarks whenever the active shop context switches (e.g. entering/exiting View-as-Seller)
        lastInboundIdRef.current = Number(props.sidebarCounts?.latest_inbound?.id || 0);
        lastNotifIdRef.current = Number(props.sidebarCounts?.notifications_items?.[0]?.id || 0);
        setLiveMsgAlert(null);
    }, [props.viewAs?.id, props.auth?.user?.business_id]);

    useEffect(() => {
        let stop = false;
        let inFlight = false;
        const poll = async () => {
            if (inFlight || stop) return;
            inFlight = true;
            try {
                const res = await fetch('/sidebar-counts', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                if (!res.ok || stop) return;
                const data = await res.json();
                setLiveCounts(data);
                if (Array.isArray(data?.notifications_items)) {
                    setLiveNotifItems(data.notifications_items);
                }

                // 1. Detect brand-new incoming customer message across ALL pages (5s live polling).
                // On /messages/inbox, Inbox.jsx owns the notification to avoid duplicate toasts/alerts.
                const latestIn = data?.latest_inbound || null;
                const nextInId = Number(latestIn?.id || 0);
                if (nextInId > 0) {
                    if (lastInboundIdRef.current === 0) {
                        lastInboundIdRef.current = nextInId;
                    } else if (nextInId > lastInboundIdRef.current) {
                        lastInboundIdRef.current = nextInId;
                        if (!currentPathRef.current.startsWith('/messages/inbox')) {
                            notifyIncomingMessage({
                                id: nextInId,
                                title: `${latestIn.customer_name || 'Customer'} (${latestIn.channel || 'message'})`,
                                body: latestIn.body || t('New message'),
                                onToast: () => {
                                    setLiveMsgAlert(latestIn);
                                    setTimeout(() => {
                                        setLiveMsgAlert((cur) => (cur?.id === nextInId ? null : cur));
                                    }, 7000);
                                },
                            });
                        }
                    }
                }

                // 2. Also ring on any other brand-new unread bell notification (orders, handoffs, alerts)
                const topNotif = Array.isArray(data?.notifications_items) ? data.notifications_items[0] : null;
                const nextNotifId = Number(topNotif?.id || 0);
                if (nextNotifId > 0) {
                    if (lastNotifIdRef.current === 0) {
                        lastNotifIdRef.current = nextNotifId;
                    } else if (nextNotifId > lastNotifIdRef.current) {
                        lastNotifIdRef.current = nextNotifId;
                        if (!topNotif.read && topNotif.kind !== 'message' && claimSoundKey(`notif:${nextNotifId}`)) {
                            playNotificationChime();
                        }
                    }
                }
            } catch {
                /* keep the last known counts */
            } finally {
                inFlight = false;
            }
        };
        poll();
        const id = setInterval(poll, 5000);
        const onWake = () => { if (!document.hidden) poll(); };
        window.addEventListener('skaleup:counts-refresh', poll);
        window.addEventListener('focus', poll);
        window.addEventListener('online', poll);
        document.addEventListener('visibilitychange', onWake);
        return () => {
            stop = true;
            clearInterval(id);
            window.removeEventListener('skaleup:counts-refresh', poll);
            window.removeEventListener('focus', poll);
            window.removeEventListener('online', poll);
            document.removeEventListener('visibilitychange', onWake);
        };
    }, []);

    useEffect(() => { setUserMenuOpen(false); setNotifOpen(false); }, [url]);
    useEffect(() => {
        if (!userMenuOpen) return undefined;
        const onDown = (e) => { if (userMenuRef.current && !userMenuRef.current.contains(e.target)) setUserMenuOpen(false); };
        document.addEventListener('mousedown', onDown);
        return () => document.removeEventListener('mousedown', onDown);
    }, [userMenuOpen]);
    useEffect(() => {
        if (!notifOpen) return undefined;
        const onDown = (e) => { if (notifRef.current && !notifRef.current.contains(e.target)) setNotifOpen(false); };
        document.addEventListener('mousedown', onDown);
        return () => document.removeEventListener('mousedown', onDown);
    }, [notifOpen]);

    const userName = props.auth?.user?.name || 'User';
    const isPlatform = !!props.auth?.user?.is_platform_admin;
    const perms = props.auth?.permissions || [];
    const viewAs = props.viewAs || null;
    const shellContext = props.auth?.context || ((isPlatform && !viewAs) ? 'platform' : 'shop');

    const firstTimeLocked = isFirstTimeSellerLocked({
        shellContext,
        storeSetup: props.storeSetup,
        sfMenu: props.sfMenu,
        isPlatformAdmin: isPlatform,
        viewAs,
    });

    const navGroups = firstTimeLocked
        ? buildLockedSellerNav()
        : (props.nav?.sections || []).map((sec) => ({ ...sec, items: sec.items.map((it) => {
            if (it.label !== 'Storefront') return it;
            let kids = buildAdaptiveStorefrontMenu(props.sfMenu?.mode, props.sfMenu?.menu);
            if (isPlatform && !viewAs) {
                kids = [...(kids || []), { label: 'All Storefronts', href: '/admin/storefronts' }];
            }
            return { ...it, children: kids };
        }) }));
    const settingsSearchMode = shellContext === 'platform' ? 'platform_admin' : (viewAs ? 'view_as_seller' : 'seller');
    const searchIndex = useMemo(() => buildSearchIndex(navGroups, settingsSearchMode), [navGroups, settingsSearchMode]);

    const winHref = (() => {
        const hrefs = [];
        navGroups.forEach((g) => g.items.forEach((it) => {
            if (it.href) hrefs.push(it.href);
            (it.children || []).forEach((c) => { if (c && typeof c === 'object' && c.href) hrefs.push(c.href); });
        }));
        return hrefs.filter((h) => current === h || current.startsWith(h + '/')).sort((a, b) => b.length - a.length)[0] || null;
    })();

    // Find the single active dropdown group (if the current page lives inside one).
    // Groups are keyed by section + label + href, not label alone:
    // the admin sidebar has TWO "Call Center" groups (platform
    // /admin/call-center and the shop one) and two Settings groups,
    // and a label-only accordion opened both at once.
    const navGroupId = (gi, it) => `${gi}|${it.label}|${it.href || ''}`;
    const activeGroupLabel = (() => {
        for (let gi = 0; gi < navGroups.length; gi++) {
            for (const it of navGroups[gi].items) {
                if (it.children && it.children.length > 0 && isItemActive(it, current, url, winHref).active) {
                    return navGroupId(gi, it);
                }
            }
        }
        return null;
    })();

    // Single-accordion open state: at most ONE sidebar dropdown is open at any time.
    const [openGroup, setOpenGroup] = useState(() => activeGroupLabel || LAST_OPEN_GROUP || null);
    useEffect(() => {
        if (activeGroupLabel) {
            setOpenGroup(activeGroupLabel);
            LAST_OPEN_GROUP = activeGroupLabel;
        }
    }, [activeGroupLabel]);

    const handleToggleGroup = (label) => {
        if (effectiveRail) {
            if (isSettingsRoute) {
                setSettingsExpanded(true);
            } else {
                setRail(false);
                try { localStorage.setItem('sb-rail', '0'); } catch {}
            }
            setOpenGroup(label);
            LAST_OPEN_GROUP = label;
            return;
        }
        setOpenGroup((prev) => {
            const next = prev === label ? null : label;
            LAST_OPEN_GROUP = next;
            return next;
        });
    };

    const topbar = props.nav?.topbar || {};
    const initials = userName.split(' ').map((w) => w[0]).slice(0, 2).join('').toUpperCase();

    useEffect(() => {
        const onKey = (e) => {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); setSearchOpen(true); }
            if (e.key === 'Escape') { setSearchOpen(false); setAskOpen(false); setNotifOpen(false); setUserMenuOpen(false); }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, []);

    useEffect(() => {
        if (props.flash?.success) {
            setToast(props.flash.success);
            const id = setTimeout(() => setToast(null), 6000);
            return () => clearTimeout(id);
        }
    }, [props.flash]);

    const [toastErr, setToastErr] = useState(null);
    const [bookingDone, setBookingDone] = useState(null);
    useEffect(() => {
        if (props.flash?.booking_done) setBookingDone(props.flash.booking_done);
    }, [props.flash]);
    useEffect(() => {
        if (props.flash?.error) {
            setToastErr(props.flash.error);
            const id = setTimeout(() => setToastErr(null), 6000);
            return () => clearTimeout(id);
        }
    }, [props.flash]);

    useEffect(() => { setSbOpen(false); }, [current]);

    // Sidebar nav scroll persistence (pinned header & footer stay on screen).
    const sbNavRef = useRef(null);
    const sbCountsSettled = useRef(false);
    const settleSidebarScroll = () => {
        const nav = sbNavRef.current;
        if (!nav) return;
        nav.scrollTop = SB_SCROLL_TOP;
        const box = nav.getBoundingClientRect();
        if (box.right <= 0 || box.left >= window.innerWidth) return;
        const act = nav.querySelector('.sub-items .nav-item.act') || nav.querySelector('.nav-item.act');
        if (!act) return;
        const r = act.getBoundingClientRect();
        if (r.top < box.top || r.bottom > box.bottom) act.scrollIntoView({ block: 'nearest' });
    };
    useEffect(() => {
        const nav = sbNavRef.current;
        if (!nav) return;
        settleSidebarScroll();
        const onScroll = () => { SB_SCROLL_TOP = nav.scrollTop; };
        nav.addEventListener('scroll', onScroll, { passive: true });
        return () => nav.removeEventListener('scroll', onScroll);
    }, []);
    useEffect(() => {
        if (liveCounts === null || sbCountsSettled.current) return;
        sbCountsSettled.current = true;
        settleSidebarScroll();
    }, [liveCounts]);

    // Badge clearing watermark POST
    const seenPosted = useRef({});
    useEffect(() => {
        seenPosted.current = {};
    }, [current]);
    useEffect(() => {
        const kids = [];
        navGroups.forEach((g) => g.items.forEach((it) => (it.children || []).forEach((c) => {
            if (c && typeof c === 'object' && c.href) kids.push(c);
        })));
        const match = kids
            .filter((c) => current === c.href || current.startsWith(c.href + '/'))
            .sort((a, b) => b.href.length - a.href.length)[0];
        if (!match?.badgeKey || !WATERMARKED_KEYS.includes(match.badgeKey)) return;
        const key = match.badgeKey;
        const value = Number(counts[key] ?? 0);
        if (value <= 0) {
            seenPosted.current[key] = 0;
            return;
        }
        if (seenPosted.current[key] === value) return;
        seenPosted.current[key] = value;
        (async () => {
            try {
                const res = await fetch('/sidebar-counts/seen', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                    body: JSON.stringify({ key }),
                });
                if (res.ok) setLiveCounts(await res.json());
            } catch { /* the next poll reconciles */ }
        })();
    }, [current, counts.orders_list, counts.delivery_ready, counts.purchases_toreceive, counts.work_control, counts.sellers_pending]);

    const toggleTheme = () => {
        const next = theme === 'dark' ? 'light' : 'dark';
        document.documentElement.dataset.theme = next;
        try { localStorage.setItem('skaleup_theme', next); } catch { /* ignore */ }
        setTheme(next);
    };

    const wsName = shellContext === 'platform' ? t('Platform Admin') : (props.auth?.business?.name || userName);
    const wsCaption = shellContext === 'platform' ? t('Not a shop') : viewAs ? t('Shop view - full access') : 'Scalenow Bd';
    const wsInitial = shellContext === 'platform' ? 'P' : (props.auth?.business?.name || userName).trim().charAt(0).toUpperCase();

    return (
        <CountsContext.Provider value={counts}>
        <div className={`shell ${shellContext === 'platform' ? 'shell-platform' : ''} ${viewAs ? 'view-mode' : ''} ${effectiveRail ? 'rail' : ''}`}>
            {sbOpen && <div className="sb-overlay" onClick={() => setSbOpen(false)} />}
            <aside className={`sb ${sbOpen ? 'open' : ''} ${effectiveRail ? 'rail' : ''}`} aria-label={t('Main navigation')}>
                <div className="sb-brand">
                    <div className="sb-brand-mark" aria-hidden="true">{wsInitial}</div>
                    <div className="sb-brand-text">
                        <div className="sb-brand-name" title={wsName}>{wsName}</div>
                        <div className="sb-brand-sub">{wsCaption}</div>
                    </div>
                    <button
                        type="button"
                        className="sb-close-mobile"
                        onClick={() => setSbOpen(false)}
                        aria-label={t('Close')}
                    >
                        <X size={18} strokeWidth={1.75} />
                    </button>
                </div>
                {!firstTimeLocked && (
                    <button type="button" className="sb-search" onClick={() => setSearchOpen(true)}>
                        <Search size={14} strokeWidth={1.75} aria-hidden="true" />
                        <span>{t('Quick Search')}</span>
                        <kbd>CTRL K</kbd>
                    </button>
                )}
                <nav ref={sbNavRef} className="sb-nav">
                    {navGroups.map((group, gi) => (
                        <div key={gi}>
                            {group.sec && <div className="nav-sec">{t(group.sec).toUpperCase()}</div>}
                            {group.items.map((item) => (
                                <NavGroup
                                    key={navGroupId(gi, item)}
                                    item={item}
                                    groupId={navGroupId(gi, item)}
                                    current={current}
                                    winHref={winHref}
                                    rail={effectiveRail}
                                    open={openGroup === navGroupId(gi, item)}
                                    onToggle={handleToggleGroup}
                                />
                            ))}
                        </div>
                    ))}
                </nav>
                <div className="sb-foot">
                    {props.pointsBalance !== null && props.pointsBalance !== undefined && (
                        <>
                            <div className="sb-plan">
                                <div className="pl">{t('Your Plan')}</div>
                                <div className="pv">{toLocaleDigits(Number(props.pointsBalance).toLocaleString('en-IN'))} {t('points')}</div>
                                <div className="ps">{t('Points left for new orders')}</div>
                                <Link href="/billing">{t('Top up')}</Link>
                            </div>
                            <Link
                                href="/billing"
                                className="sb-plan-rail"
                                title={`${t('Your Plan')}: ${toLocaleDigits(Number(props.pointsBalance).toLocaleString('en-IN'))} ${t('points')} — ${t('Top up')}`}
                                aria-label={`${t('Your Plan')}: ${toLocaleDigits(Number(props.pointsBalance).toLocaleString('en-IN'))} ${t('points')}`}
                            >
                                <Coins size={16} strokeWidth={1.9} aria-hidden="true" />
                                <span className="sb-plan-rail-val">{toLocaleDigits(Number(props.pointsBalance).toLocaleString('en-IN'))}</span>
                            </Link>
                        </>
                    )}
                    <button type="button" className="sb-collapse" onClick={toggleRail} aria-label={effectiveRail ? t('Expand') : t('Collapse sidebar')} title={effectiveRail ? t('Expand') : t('Collapse')}>
                        {effectiveRail ? <PanelLeftOpen size={17} strokeWidth={1.75} aria-hidden="true" /> : <PanelLeftClose size={17} strokeWidth={1.75} aria-hidden="true" />}
                        <span className="sb-collapse-lbl">{effectiveRail ? t('Expand') : t('Collapse')}</span>
                    </button>
                    <div style={{ padding: '2px 0 8px' }}>
                        <Link href={route('logout')} method="post" as="button" className="nav-item nav-item-btn" title={effectiveRail ? t('Log out') : undefined}>
                            <span className="nav-ic"><LogOut size={17} strokeWidth={1.75} aria-hidden="true" /></span>
                            <span className="nav-item-label">{t('Log out')}</span>
                        </Link>
                    </div>
                </div>
            </aside>
            <div className="main">
                <header className="topbar">
                    <button type="button" className="icon-btn burger" aria-label={t('Menu')} onClick={() => setSbOpen(true)}>
                        <Menu size={20} strokeWidth={1.9} />
                    </button>
                    {/* Note 21: Global Back button beside sidebar on all sub-pages (omitted on root home/dashboard pages) */}
                    {!firstTimeLocked && !['/dashboard', '/admin', '/storefront/setup', '/'].includes(current) && (
                        <button
                            type="button"
                            className="tb-item"
                            onClick={() => {
                                if (typeof window !== 'undefined' && window.history.length > 1) {
                                    window.history.back();
                                } else {
                                    router.visit(shellContext === 'platform' ? '/admin' : '/dashboard');
                                }
                            }}
                            aria-label={t('Go back')}
                            title={t('Back')}
                            data-testid="global-back-btn"
                        >
                            <ArrowLeft size={15} strokeWidth={2} aria-hidden="true" />
                            <span className="tb-hide-sm">{t('Back')}</span>
                        </button>
                    )}
                    <Link href={firstTimeLocked ? '/storefront/setup' : (shellContext === 'platform' ? '/admin' : '/dashboard')} className="tb-brand-title" title={wsName}>
                        {wsName}
                    </Link>
                    {!firstTimeLocked && (
                        <>
                            <Link href="/dashboard" className="tb-item tb-hide-sm" aria-label={t('Dashboard')} title={t('Dashboard')}>
                                <LayoutGrid size={16} strokeWidth={1.75} aria-hidden="true" />
                            </Link>
                            <button type="button" className="tb-item tb-search-btn" onClick={() => setSearchOpen(true)} aria-label={t('Search')}>
                                <Search size={15} strokeWidth={1.75} aria-hidden="true" />
                                <span className="tb-hide-sm">{t('Search')}</span>
                            </button>
                            {topbar.new_order && (
                                <Link href="/orders/create" className="tb-item tb-hide-sm">
                                    <ShoppingCart size={15} strokeWidth={1.75} aria-hidden="true" />
                                    <span>{t('New Order')}</span>
                                </Link>
                            )}
                            {topbar.order_list && (
                                <Link href="/orders" className="tb-item tb-hide-sm">
                                    <FileText size={15} strokeWidth={1.75} aria-hidden="true" />
                                    <span>{t('Order List')}</span>
                                </Link>
                            )}
                            {topbar.send_message && (
                                <Link href="/messages/inbox" className="tb-item tb-hide-sm">
                                    <Send size={15} strokeWidth={1.75} aria-hidden="true" />
                                    <span>{t('Send Message')}</span>
                                </Link>
                            )}
                        </>
                    )}
                    <div className="tb-right">
                        {props.pointsBalance !== null && props.pointsBalance !== undefined && (
                            <Link href="/billing" className="tb-points" title={t('Points & Billing')}>
                                <Coins size={14} strokeWidth={1.85} aria-hidden="true" />
                                <span>{toLocaleDigits(Number(props.pointsBalance).toLocaleString('en-IN'))}</span>
                                <span className="tb-points-unit">{t('points')}</span>
                            </Link>
                        )}
                        <LanguageSwitcher />
                        <button type="button" className="ask-btn" aria-label={t('Ask Scalenow Bd')} title={t('Ask Scalenow Bd')} onClick={() => setAskOpen(true)}>
                            <HelpCircle size={15} strokeWidth={1.85} aria-hidden="true" />
                            <span>{t('Ask Scalenow Bd')}</span>
                        </button>
                        <Link href={mod('support')} className="icon-btn tb-support-btn" aria-label={t('Support')} title={t('Support')}>
                            <LifeBuoy size={17} strokeWidth={1.75} aria-hidden="true" />
                        </Link>
                        <span style={{ position: 'relative' }} ref={notifRef}>
                            <button
                                type="button"
                                className="icon-btn"
                                aria-label={t('Notifications')}
                                aria-expanded={notifOpen}
                                title={t('Notifications')}
                                onClick={() => { setNotifOpen(!notifOpen); setUserMenuOpen(false); }}
                            >
                                <Bell size={17} strokeWidth={1.75} aria-hidden="true" />
                                {unread > 0 && <span className="dot-badge">{toLocaleDigits(unread)}</span>}
                            </button>
                            {notifOpen && <NotificationsPanel close={() => setNotifOpen(false)} liveItems={liveNotifItems} />}
                        </span>
                        <button
                            type="button"
                            className="icon-btn"
                            aria-label={t('Theme')}
                            title={theme === 'dark' ? t('Switch to light mode') : t('Switch to dark mode')}
                            onClick={toggleTheme}
                        >
                            {theme === 'dark' ? <Sun size={17} strokeWidth={1.75} aria-hidden="true" /> : <Moon size={17} strokeWidth={1.75} aria-hidden="true" />}
                        </button>
                        <span style={{ position: 'relative' }} ref={userMenuRef}>
                            <button
                                type="button"
                                className="tb-ava"
                                title={userName}
                                aria-label={t('My Profile')}
                                aria-haspopup="menu"
                                aria-expanded={userMenuOpen}
                                onClick={() => { setUserMenuOpen(!userMenuOpen); setNotifOpen(false); }}
                            >
                                {initials}
                            </button>
                            {userMenuOpen && (
                                <div className="user-menu" role="menu">
                                    <div className="user-menu-head">
                                        <div className="b" style={{ fontSize: 14 }}>{userName}</div>
                                        {props.auth?.user?.email && <div className="sm mut">{props.auth.user.email}</div>}
                                    </div>
                                    <Link href="/profile" className="user-menu-item" role="menuitem" onClick={() => setUserMenuOpen(false)}>
                                        <User size={15} strokeWidth={1.75} aria-hidden="true" />
                                        <span>{t('My Profile')}</span>
                                    </Link>
                                    {perms.includes('billing') && props.auth?.business && !viewAs && (
                                        <Link href="/billing" className="user-menu-item" role="menuitem" onClick={() => setUserMenuOpen(false)}>
                                            <CreditCard size={15} strokeWidth={1.75} aria-hidden="true" />
                                            <span>{t('Points & Billing')}</span>
                                        </Link>
                                    )}
                                    <Link href={route('logout')} method="post" as="button" className="user-menu-item danger" role="menuitem" onClick={() => setUserMenuOpen(false)}>
                                        <LogOut size={15} strokeWidth={1.75} aria-hidden="true" />
                                        <span>{t('Log out')}</span>
                                    </Link>
                                </div>
                            )}
                        </span>
                    </div>
                </header>
                {viewAs && (
                    <div className="viewas-banner" role="status" aria-live="polite">
                        <div className="viewas-left">
                            <span className="viewas-pill">
                                <ShieldAlert size={13} strokeWidth={2.2} aria-hidden="true" />
                                <span>{t('Admin view-as')}</span>
                            </span>
                            <span className="viewas-shop">
                                <strong>{viewAs.shop_name}</strong>
                                {viewAs.owner_name ? <span className="viewas-owner">({viewAs.owner_name})</span> : null}
                            </span>
                            <span className="viewas-sep" aria-hidden="true">·</span>
                            <span className="viewas-note">{t('Working as owner — full access')}</span>
                        </div>
                        <div className="viewas-right">
                            <button
                                type="button"
                                className="btn-exit"
                                data-testid="viewas-exit-btn"
                                onClick={() => {
                                    router.post('/admin/view-as/exit', {}, {
                                        preserveState: false,
                                        onSuccess: () => {
                                            window.location.href = '/admin/sellers';
                                        },
                                    });
                                }}
                            >
                                <LogOut size={13} strokeWidth={2.2} aria-hidden="true" />
                                <span>{t('Exit view')}</span>
                            </button>
                        </div>
                    </div>
                )}
                {props.tokenGate?.blocked && !props.tokenGate?.pending && (
                    <div className="sn-token-banner blocked" role="alert">
                        <AlertCircle size={16} strokeWidth={2} style={{ flexShrink: 0 }} aria-hidden="true" />
                        <span><b>{t('Points finished - your shop is view-only.')}</b> {t('New orders and changes are paused until you top up.')}</span>
                        <Link href="/billing">{t('See Points & Billing')}</Link>
                    </div>
                )}
                {props.tokenGate && !props.tokenGate.blocked && !props.tokenGate.pending && props.tokenGate.low && (
                    <div className="sn-token-banner low" role="status">
                        <AlertTriangle size={16} strokeWidth={2} style={{ flexShrink: 0 }} aria-hidden="true" />
                        <span><b>{t('Points are running low')}</b> ({props.tokenGate.balance} {t('left')}). {t('Top up soon so your orders never stop.')}</span>
                        <Link href="/billing">{t('See Points & Billing')}</Link>
                    </div>
                )}
                <main className="content">{children}</main>
            </div>
            {searchOpen && <SearchModal close={() => setSearchOpen(false)} index={searchIndex} />}
            {askOpen && <AskDrawer close={() => setAskOpen(false)} />}
            <ConfirmHost />
            {!firstTimeLocked && !current.startsWith('/call-center') && navGroups.some((g) => (g.items || []).some((it) => String(it?.href || '').startsWith('/call-center'))) && <PhoneHost />}
            {bookingDone && (
                <div className="overlay ord-booking-overlay" role="presentation">
                    <div
                        className="modal ord-booking-modal"
                        role="dialog"
                        aria-modal="true"
                        aria-labelledby="ord-booking-done-title"
                        style={{ maxWidth: 460 }}
                    >
                        <div className="ord-booking-top">
                            <div className="ord-booking-ok" aria-hidden="true">
                                <CheckCircle2 size={26} strokeWidth={2.2} />
                            </div>
                            <button
                                type="button"
                                className="ord-icon-x"
                                onClick={() => setBookingDone(null)}
                                aria-label={t('Close')}
                            >
                                <X size={16} />
                            </button>
                        </div>
                        <h3 id="ord-booking-done-title" className="ord-booking-title">
                            {t('Booked with')} {bookingDone.method}
                        </h3>
                        <p className="ord-booking-sub">
                            <span className="sn-mono">{bookingDone.invoice}</span> · {t('The order has moved to Shipped.')}
                        </p>
                        {bookingDone.tracking_id && (
                            <div className="ord-booking-cn">
                                <span className="ord-booking-cn-lbl">{t('Tracking')}</span>
                                <div className="ord-booking-cn-row">
                                    <b className="sn-mono">{bookingDone.tracking_id}</b>
                                    <button
                                        type="button"
                                        className="sn-btn sn-btn-sm"
                                        onClick={() => {
                                            try {
                                                navigator.clipboard?.writeText(String(bookingDone.tracking_id));
                                            } catch {}
                                        }}
                                    >
                                        {t('Copy')}
                                    </button>
                                </div>
                            </div>
                        )}
                        <p className="ord-booking-hint">{t('Print the paper for the parcel:')}</p>
                        <div className="ord-booking-actions">
                            <a href={`/orders/${bookingDone.order_id}/invoice`} target="_blank" rel="noreferrer" className="sn-btn">
                                {t('Print Invoice')}
                            </a>
                            <a href={`/orders/${bookingDone.order_id}/packing-slip`} target="_blank" rel="noreferrer" className="sn-btn sn-btn-pri">
                                {t('Print Packing Slip')}
                            </a>
                        </div>
                        <div className="ord-booking-foot">
                            <button
                                type="button"
                                className="sn-btn"
                                data-booking-close="1"
                                onClick={() => setBookingDone(null)}
                            >
                                {t('Done')}
                            </button>
                        </div>
                    </div>
                </div>
            )}
            {liveMsgAlert && (
                <div
                    className="toast"
                    role="status"
                    data-testid="global-live-message-toast"
                    style={{ cursor: 'pointer', alignItems: 'flex-start', gap: 10 }}
                    onClick={() => {
                        const cid = liveMsgAlert.conversation_id;
                        setLiveMsgAlert(null);
                        router.visit(cid ? `/messages/inbox?c=${cid}` : '/messages/inbox');
                    }}
                >
                    <MessageSquare size={17} strokeWidth={2} style={{ flexShrink: 0, marginTop: 2 }} aria-hidden="true" />
                    <span style={{ flex: 1, minWidth: 0 }}>
                        <strong style={{ display: 'block', fontSize: 13 }}>
                            {liveMsgAlert.customer_name || t('New message')}
                        </strong>
                        <span style={{ display: 'block', fontSize: 12, opacity: 0.92, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>
                            {liveMsgAlert.body || t('New incoming message')}
                        </span>
                    </span>
                    <button
                        type="button"
                        className="toast-close"
                        onClick={(e) => { e.stopPropagation(); setLiveMsgAlert(null); }}
                        aria-label={t('Close')}
                    >
                        <X size={15} strokeWidth={2} />
                    </button>
                </div>
            )}
            {toast && (
                <div className="toast" role="status">
                    <CheckCircle2 size={17} strokeWidth={2} style={{ flexShrink: 0 }} aria-hidden="true" />
                    <span style={{ flex: 1 }}>{t(toast)}</span>
                    <button type="button" className="toast-close" onClick={() => setToast(null)} aria-label={t('Close')}>
                        <X size={15} strokeWidth={2} />
                    </button>
                </div>
            )}
            {toastErr && (
                <div className="toast err" role="alert">
                    <AlertCircle size={17} strokeWidth={2} style={{ flexShrink: 0 }} aria-hidden="true" />
                    <span style={{ flex: 1 }}>{t(toastErr)}</span>
                    <button type="button" className="toast-close" onClick={() => setToastErr(null)} aria-label={t('Close')}>
                        <X size={15} strokeWidth={2} />
                    </button>
                </div>
            )}
        </div>
        </CountsContext.Provider>
    );
}
