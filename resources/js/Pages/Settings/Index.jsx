import CourierSettings from './CourierSettings';
import PasswordInput from '@/Components/PasswordInput';
import FacebookChannelCard from './FacebookChannelCard';
import ZernioMessengerCard from './ZernioMessengerCard';
import WhatsAppConnectCard from '../../Components/WhatsAppConnectCard';
import WhatsAppTemplatesPanel from '../../Components/WhatsAppTemplatesPanel';
import TikTokChannelCard from '../../Components/TikTokChannelCard';
import ZernioSettingsCard from './ZernioSettingsCard';
import { buildSettingsSearchIndex, searchSettingsIndex } from './settingsSearch';
import PixelSettings from './PixelSettings';
import AdsSettingsPanel from './AdsSettingsPanel';
import SmsOtpPanel from './SmsOtpPanel';
import AdminSellerMenusPanel from './AdminSellerMenusPanel';
import AiSettingsWorkspace from './AiSettingsWorkspace';
import TemplatesStudio from './TemplatesStudio';
import SmartSecretInput from '@/Components/SmartSecretInput';
import PaymentGatewayForm from './PaymentGatewayForm';
import StaffRoles from './StaffRoles';
import {
    PlatformBrandingForm,
    PlatformControlOverview,
    PlatformLandingStudio,
    PlatformServicesSettings,
} from './PlatformDynamicSettings';
import PlatformAiIntegration from './PlatformAiIntegration';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { confirmDialog } from '@/lib/confirm';
import {
    computeNegotiationLadder,
    computeSetupReadiness,
    DEFAULT_PLATFORM_DYNAMIC,
    filterSettingsCatalog,
    getPaperSizeMeta,
    previewSmsTemplate,
    resolveSettingsScope,
    validatePackInput,
} from '@/lib/step14Modules';
import {
    ArrowLeft,
    ArrowUpRight,
    Bot,
    Building2,
    Check,
    CheckCircle2,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    Circle,
    Copy,
    CreditCard,
    FileText,
    Globe,
    Headphones,
    KeyRound,
    Layers,
    LayoutGrid,
    LayoutTemplate,
    LifeBuoy,
    Megaphone,
    MessageSquare,
    MessageSquareText,
    Package,
    Palette,
    PhoneCall,
    Plug,
    Search,
    Settings as SettingsIcon,
    ShieldAlert,
    ShieldCheck,
    Sliders,
    Sparkles,
    Store,
    Truck,
    Users,
    X,
} from 'lucide-react';
import './settings.css';

const GROUP_SUB = {
    home: 'Your complete shop control center. Monitor every connection, payment number, AI rule and tool from one screen.',
    api: 'Connect your couriers, messaging channels, website, ad accounts, pixels and SMS gateway in one place.',
    gateway: 'Platform bKash, Nagad, Rocket numbers and instructions shown on seller manual payment requests.',
    pbx: 'PBX call setup, calling minutes, auto confirmation calls and calling team.',
    business: 'Shop identity, invoice prefix, order form rules, order sources, inventory and merchant payout details.',
    calls: 'Print templates, invoice SKU visibility and message texts.',
    ai: 'How the AI answers, negotiates and learns for your shop.',
    security: 'Device approvals, deleted order restore and settings change history.',
    staff: 'Who can log in and which pages each role can open.',
    packages: 'Create and edit point packs, custom landing page features, call center availability, onboarding fee and verification.',
    platform_features: 'Control sidebar modules individually for each seller shop.',
    platform_services: 'Platform SMS/OTP gateway defaults, courier platform defaults, voice minute rates and AI quotas.',
    platform_ai: 'AI provider keys, task-based models, fallback chains, per-seller limits and live usage costs.',
};

const GROUPS = [
    { id: 'home', label: 'Settings Dashboard', tabs: [] },
    { id: 'api', label: 'Connect Accounts', tabs: [['courier', 'Courier'], ['channels', 'Messaging'], ['website', 'Website'], ['ads', 'Ads'], ['sms', 'SMS and OTP']] },
    { id: 'pbx', label: 'PBX & Auto Call', tabs: [] },
    { id: 'business', label: 'Business & Merchant', tabs: [['profile', 'Shop Info'], ['orders', 'Orders & Sources'], ['inventory', 'Inventory'], ['finance', 'Finance'], ['merchant', 'Merchant & 2FA']] },
    { id: 'calls', label: 'Templates', tabs: [['templates', 'Templates']] },
    { id: 'ai', label: 'AI & Auto Reply', tabs: [['training', 'AI Training'], ['brain', 'Rule Brain'], ['ailvl', 'AI Reply'], ['negotiation', 'Price & Negotiation'], ['knowledge', 'Knowledge']] },
    { id: 'security', label: 'Security & Logs', tabs: [['devices', 'Device Approvals'], ['records', 'Deletion Logs & History']] },
];

const NAV_ICONS = {
    home: LayoutGrid,
    api: Plug,
    courier: Truck,
    channels: MessageSquare,
    website: Globe,
    ads: Megaphone,
    sms: MessageSquareText,
    gateway: CreditCard,
    pbx: PhoneCall,
    merchant: ShieldCheck,
    profile: Building2,
    orders: Sliders,
    inventory: Package,
    finance: CreditCard,
    staff: Users,
    devices: ShieldCheck,
    features: Layers,
    platform_features: Layers,
    app: KeyRound,
    templates: FileText,
    sources: Sliders,
    deletion: ShieldAlert,
    advanced: SettingsIcon,
    security: ShieldCheck,
    ai: Bot,
    packages: Sparkles,
    platform_branding: Palette,
    platform_landing: LayoutTemplate,
    platform_fraud: ShieldCheck,
    platform_services: Headphones,
    platform_ai: Bot,
};

function SaveBar() {
    return (
        <div className="flex mt16">
            <span className="spacer" />
            <button type="submit" className="btn pri">{t('Save Changes')}</button>
        </div>
    );
}

// Local form state that follows the server value until the user edits it.
function useSyncedState(serverValue) {
    const [value, setValue] = useState(serverValue);
    const prevServer = useRef(serverValue);
    useEffect(() => {
        setValue((cur) => (JSON.stringify(cur) === JSON.stringify(prevServer.current) ? serverValue : cur));
        prevServer.current = serverValue;
    }, [serverValue]);
    return [value, setValue];
}

function ShopScopeNotice() {
    return (
        <div className="card setx-card">
            <h3>{t('These settings belong to a shop')}</h3>
            <div className="card-sub">
                {t('You are signed in as the platform admin, so there is no shop here to change. Open a shop from All Sellers and use View shop to see its settings with full owner permission.')}
            </div>
            <div className="mt-3">
                <Link className="btn pri" href="/admin/sellers">{t('Open All Sellers')}</Link>
            </div>
        </div>
    );
}

function Field({ label, value, type = 'text', area = false }) {
    return (
        <div className="frow">
            <label className="fl">{t(label)}</label>
            {area
                ? <textarea className="inp" rows="3" defaultValue={value} readOnly />
                : <input className="inp" type={type} defaultValue={value} readOnly />}
        </div>
    );
}

function ConnRow({ name, desc, status, pillCls }) {
    return (
        <div className="conn-row">
            <div className="conn-ic"><b>{name[0]}</b></div>
            <div style={{ flex: 1 }}>
                <div className="b">{name}</div>
                <div className="sm mut">{t(desc)}</div>
            </div>
            <span className={`pill ${pillCls}`}>{t(status)}</span>
        </div>
    );
}

const SETUP_TARGETS = {
    'Business profile filled': ['business', 'profile'],
    'At least one courier connected': ['api', 'courier'],
    'Facebook Page connected': ['api', 'channels'],
    'WhatsApp connected': ['api', 'channels'],
    'Order sources set up': ['business', 'orders'],
    'AI reply level chosen': ['ai', 'ailvl'],
};

function ReadinessRing({ pct }) {
    const r = 24;
    const circ = 2 * Math.PI * r;
    const offset = circ - (Math.min(100, Math.max(0, pct)) / 100) * circ;
    return (
        <svg width="64" height="64" viewBox="0 0 64 64" aria-hidden="true">
            <defs>
                <linearGradient id="setxRingGrad" x1="0%" y1="0%" x2="100%" y2="100%">
                    <stop offset="0%" stopColor="#c084fc" />
                    <stop offset="100%" stopColor="#34d399" />
                </linearGradient>
            </defs>
            <circle cx="32" cy="32" r={r} fill="none" stroke="rgba(255,255,255,0.16)" strokeWidth="6" />
            <circle
                cx="32"
                cy="32"
                r={r}
                fill="none"
                stroke="url(#setxRingGrad)"
                strokeWidth="6"
                strokeLinecap="round"
                strokeDasharray={circ}
                strokeDashoffset={offset}
                transform="rotate(-90 32 32)"
            />
        </svg>
    );
}

function Home({ home, m2, callCenterAccess, ai, staffRoles, onSetup, onGo, scopeMode = 'seller' }) {
    const readiness = useMemo(() => computeSetupReadiness(home), [home]);
    const ig = m2?.integrations || {};
    const [q, setQ] = useState('');
    const searchInputRef = useRef(null);
    const searchIndex = useMemo(() => buildSettingsSearchIndex({ mode: scopeMode }), [scopeMode]);
    const results = useMemo(() => searchSettingsIndex(searchIndex, q), [searchIndex, q]);

    useEffect(() => {
        const onKey = (e) => {
            if (e.key === '/' && !e.metaKey && !e.ctrlKey && !e.altKey) {
                const tag = String(document.activeElement?.tagName || '').toLowerCase();
                if (tag !== 'input' && tag !== 'textarea' && tag !== 'select') {
                    e.preventDefault();
                    searchInputRef.current?.focus();
                }
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, []);

    const couriersActive = Number(ig.couriers_active ?? 0);
    const messagingCount = Number(Boolean(ig.facebook)) + Number(Boolean(ig.whatsapp)) + Number(Boolean(ig.tiktok)) + Number(Boolean(ig.instagram));
    const websiteOn = Boolean(ig.woo && ig.woo.status === 'active') || Boolean(ig.api_key);
    const adsCount = Number(Boolean(ig.ads_meta)) + Number(Boolean(ig.ads_tiktok)) + Number(Boolean(ig.ads_google));
    const pixelCount = Number(ig.pixel_count ?? 0);
    const smsOn = Boolean(ig.sms_has_key);
    const hasCallPack = Boolean(callCenterAccess?.has_pack);
    const aiMode = ai?.autonomy?.facebook || 'draft';
    const aiModeLabel = { auto: 'Auto reply on', full_auto: 'Full auto on', draft: 'Draft only', off: 'AI off' }[aiMode] || 'Draft only';

    const quickHints = [
        ['Courier', 'api', 'courier'],
        ['WhatsApp', 'api', 'channels'],
        ['Meta Ads', 'api', 'ads'],
        ['SMS & OTP', 'api', 'sms'],
        ['AI Reply', 'ai', 'ailvl'],
        ['Templates', 'calls', 'templates'],
    ];

    const connectTiles = [
        {
            key: 'courier',
            tone: 't-courier',
            label: 'Courier',
            Icon: Truck,
            ok: couriersActive > 0,
            status: couriersActive > 0 ? `${toLocaleDigits(couriersActive)} ${t('active')}` : t('Not connected'),
            sub: 'Pathao · Steadfast · RedX · CarryBee',
            gid: 'api',
            tid: 'courier',
        },
        {
            key: 'channels',
            tone: 't-messaging',
            label: 'Messaging',
            Icon: MessageSquare,
            ok: messagingCount > 0,
            status: messagingCount > 0 ? `${toLocaleDigits(messagingCount)} ${t('connected')}` : t('Not connected'),
            sub: 'Messenger · WhatsApp · TikTok',
            gid: 'api',
            tid: 'channels',
        },
        {
            key: 'website',
            tone: 't-website',
            label: 'Website',
            Icon: Globe,
            ok: websiteOn,
            status: ig.woo?.status === 'active' ? t('WooCommerce live') : ig.api_key ? t('API key active') : t('Not connected'),
            sub: 'WooCommerce · External API',
            gid: 'api',
            tid: 'website',
        },
        {
            key: 'ads',
            tone: 't-ads',
            label: 'Ads & Pixel',
            Icon: Megaphone,
            ok: adsCount > 0 || pixelCount > 0,
            status: adsCount > 0 || pixelCount > 0
                ? `${toLocaleDigits(adsCount)} ${t('ads')} · ${toLocaleDigits(pixelCount)} ${t('pixels')}`
                : t('Not connected'),
            sub: 'Meta · TikTok · Google · CAPI',
            gid: 'api',
            tid: 'ads',
        },
        {
            key: 'sms',
            tone: 't-sms',
            label: 'SMS and OTP',
            Icon: MessageSquareText,
            ok: smsOn,
            status: ig.sms_channel_mode === 'platform'
                ? `${t('Scalenow SMS')} · ৳${toLocaleDigits(Number(ig.sms_balance ?? 0).toLocaleString('en-IN'))}`
                : (smsOn
                    ? `${ig.sms_mode === 'live' ? t('Live') : t('Demo')} · ${t('Own Provider')}`
                    : `${t('Demo')} · ${t('Own Provider')}`),
            sub: 'Own provider or Scalenow SMS',
            gid: 'api',
            tid: 'sms',
        },
    ];

    const controlCards = [
        {
            id: 'pbx',
            tone: 'c-indigo',
            wide: false,
            label: 'PBX & Auto Call',
            desc: 'Dialer, call minutes, auto confirmation calls & calling seat.',
            status: hasCallPack ? t('Included in plan') : t('Upgrade to enable'),
            ok: hasCallPack,
            Icon: PhoneCall,
            gid: 'pbx',
            tid: null,
        },
        {
            id: 'business',
            tone: 'c-emerald',
            wide: false,
            label: 'Business Profile',
            desc: 'Shop identity, invoice prefix, default Dhaka & outside delivery fees.',
            status: m2?.business?.name ? `${m2.business.invoice_slug || 'OB'} · ${t('Active')}` : t('Incomplete'),
            ok: Boolean(m2?.business?.name),
            Icon: Building2,
            gid: 'business',
            tid: 'profile',
        },
        {
            id: 'ai',
            tone: 'c-violet',
            wide: true,
            label: 'AI & Auto Reply',
            desc: 'Control automated replies, rule brain, negotiation floor & shop knowledge across every inbox channel.',
            status: t(aiModeLabel),
            ok: aiMode === 'auto' || aiMode === 'full_auto',
            chips: [t('Training'), t('Rule Brain'), t('Negotiation')],
            Icon: Bot,
            gid: 'ai',
            tid: 'training',
        },
        {
            id: 'templates',
            tone: 'c-amber',
            wide: false,
            label: 'Templates',
            desc: 'Invoice paper sizes, packing stickers, labels & order messages.',
            status: (m2?.templates?.invoice_template || 'A4').toUpperCase(),
            ok: true,
            Icon: FileText,
            gid: 'calls',
            tid: 'templates',
        },
        ...(staffRoles?.can_manage ? [{
            id: 'staff',
            tone: 'c-sky',
            wide: false,
            label: 'Staff & Roles',
            desc: 'Team logins, custom roles and page-level access permissions.',
            status: t('Manage team'),
            ok: true,
            Icon: Users,
            gid: 'staff',
            tid: null,
        }] : []),
        {
            id: 'merchant',
            tone: 'c-emerald',
            wide: false,
            label: 'Merchant Profile & 2FA',
            desc: 'Trade licence, bank payout details, personal 2FA security and account password.',
            status: m2?.merchant?.bank_account_name ? t('Saved') : t('Optional'),
            ok: Boolean(m2?.merchant?.bank_account_name),
            Icon: Store,
            gid: 'business',
            tid: 'merchant',
        },
    ];

    return (
        <>
            {/* Command Spotlight Search Launcher */}
            <div className="setx-search">
                <div className="setx-search-shell">
                    <div className="setx-search-wrap">
                        <Search size={18} className="setx-search-ic" aria-hidden="true" />
                        <input
                            ref={searchInputRef}
                            className="inp"
                            placeholder={t('Search settings: courier, whatsapp, meta ads, pixel, bkash, sms, invoice, 2fa...')}
                            value={q}
                            onChange={(e) => setQ(e.target.value)}
                        />
                        {q ? (
                            <button type="button" className="setx-search-clear" aria-label={t('Clear search')} onClick={() => setQ('')}>
                                <X size={15} aria-hidden="true" />
                            </button>
                        ) : (
                            <span className="setx-kbd" aria-hidden="true">/</span>
                        )}
                    </div>
                    <div className="setx-search-hints">
                        <span className="setx-search-hint-lbl">{t('Quick jump')}:</span>
                        {quickHints.map(([lbl, gid, tid]) => (
                            <button key={lbl} type="button" className="setx-hint-chip" onClick={() => onGo(gid, tid)}>
                                {t(lbl)}
                            </button>
                        ))}
                    </div>
                </div>
                {results.length > 0 && (
                    <div className="setx-results">
                        {results.map((item) => {
                            const Icon = NAV_ICONS[item.tid || item.gid] || SettingsIcon;
                            return (
                                <button
                                    key={`${item.gid}-${item.tid}-${item.label}`}
                                    type="button"
                                    className="setx-result"
                                    onClick={() => { setQ(''); onGo(item.gid, item.tid, item.targetId || null); }}
                                >
                                    <span className="setx-result-ic"><Icon size={15} aria-hidden="true" /></span>
                                    <b>{t(item.label)}</b>
                                    <span className="setx-result-meta">
                                        <span>{t(item.groupLabel)}</span>
                                        <ArrowUpRight size={13} aria-hidden="true" />
                                    </span>
                                </button>
                            );
                        })}
                    </div>
                )}
            </div>

            {/* Aurora Mesh Studio Hero */}
            <div className="setx-hero-card">
                <div className="setx-hero-main">
                    <div className="setx-hero-eyebrow">
                        <span className="setx-pulse-dot" aria-hidden="true" />
                        <span>{t('Dynamic Control Center')}</span>
                    </div>
                    <h2>
                        {readiness.pct === 100
                            ? t('Your shop studio is live & ready')
                            : `${toLocaleDigits(readiness.done)} ${t('of')} ${toLocaleDigits(readiness.total)} ${t('setup steps done')}`}
                    </h2>
                    <p>
                        {readiness.nextStep
                            ? `${t('Recommended next')}: ${t(readiness.nextStep.label)}`
                            : t('Couriers, messaging channels, ad pixels and AI controls are unified in one command center.')}
                    </p>
                    <div className="setx-hero-stats">
                        <button type="button" className="setx-hero-chip" onClick={() => onGo('api', 'courier')}>
                            <Plug size={14} aria-hidden="true" />
                            <span>{t('Connect Accounts')}</span>
                        </button>
                        <button type="button" className="setx-hero-chip" onClick={() => onGo('pbx', null)}>
                            <PhoneCall size={14} aria-hidden="true" />
                            <span>{t('PBX & Auto Call')}</span>
                        </button>
                        <button type="button" className="setx-hero-chip" onClick={() => onGo('ai', 'training')}>
                            <Bot size={14} aria-hidden="true" />
                            <span>{t('AI & Auto Reply')}</span>
                        </button>
                    </div>
                </div>
                <div className="setx-hero-actions">
                    <div className="setx-ring-box">
                        <ReadinessRing pct={readiness.pct} />
                        <div>
                            <div className="setx-ring-pct">{toLocaleDigits(readiness.pct)}%</div>
                            <div style={{ fontSize: 12, color: 'rgba(255,255,255,0.78)', marginTop: 2 }}>{t('Configured')}</div>
                        </div>
                    </div>
                    {readiness.nextStep && SETUP_TARGETS[readiness.nextStep.label] && (
                        <button type="button" className="btn pri" onClick={() => onSetup(readiness.nextStep.label)}>
                            <span>{t('Set up next step')}</span>
                            <ChevronRight size={15} aria-hidden="true" />
                        </button>
                    )}
                </div>
            </div>

            {/* Brand-Tinted 5-Tile Connect Accounts Bento Dock */}
            <div style={{ marginBottom: 20 }}>
                <div className="setx-bento-section-head">
                    <div>
                        <h3>{t('Connect Accounts')}</h3>
                        <div className="sm mut">{t('One place for couriers, messaging, website, ad accounts, pixels and SMS')}</div>
                    </div>
                    <button type="button" className="btn" onClick={() => onGo('api', 'courier')}>
                        <span>{t('Open All Connections')}</span>
                        <ArrowUpRight size={14} aria-hidden="true" />
                    </button>
                </div>
                <div className="setx-connect-grid">
                    {connectTiles.map(({ key, tone, label, Icon, ok, status, sub, gid, tid }) => (
                        <button
                            key={key}
                            type="button"
                            className={`setx-connect-tile ${tone} ${ok ? 'is-live' : ''}`}
                            onClick={() => onGo(gid, tid)}
                        >
                            <div className="setx-connect-tile-head">
                                <span className="setx-medallion">
                                    <Icon size={18} aria-hidden="true" />
                                </span>
                                <span className={`setx-status-dot ${ok ? 'is-ok' : ''}`}>{status}</span>
                            </div>
                            <div className="setx-connect-tile-title">
                                <span>{t(label)}</span>
                                <ArrowUpRight size={14} className="setx-connect-tile-arrow" aria-hidden="true" />
                            </div>
                            <div className="setx-connect-tile-sub">{sub}</div>
                        </button>
                    ))}
                </div>
            </div>

            {/* Asymmetric Bento Control Matrix */}
            <div style={{ marginBottom: 20 }}>
                <div className="setx-bento-section-head">
                    <div>
                        <h3>{t('Shop Controls & Automation')}</h3>
                        <div className="sm mut">{t('Direct access to payments, call center, AI automation, templates and team')}</div>
                    </div>
                </div>
                <div className="setx-grid" style={{ marginTop: 0 }}>
                    {controlCards.map(({ id, tone, wide, full, label, desc, status, ok, chips, Icon, gid, tid }) => (
                        <button key={id} type="button" className={`setx-group ${tone} ${full ? 'is-full' : wide ? 'is-wide' : ''}`} onClick={() => onGo(gid, tid)}>
                            <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', width: '100%', gap: 8, marginBottom: 12 }}>
                                <div className="setx-group-ic" style={{ marginBottom: 0 }}><Icon size={19} aria-hidden="true" /></div>
                                <span className={`setx-status-dot ${ok ? 'is-ok' : ''}`}>{status}</span>
                            </div>
                            <h3>{t(label)}</h3>
                            <p>{t(desc)}</p>
                            <div className="setx-group-foot">
                                {chips ? (
                                    <span className="setx-brand-dots">
                                        {chips.map((c) => <span key={c} className="setx-brand-dot">{c}</span>)}
                                    </span>
                                ) : <span />}
                                <span style={{ display: 'inline-flex', alignItems: 'center', gap: 4 }}>
                                    <span>{t('Open')}</span>
                                    <ArrowUpRight size={14} aria-hidden="true" />
                                </span>
                            </div>
                        </button>
                    ))}
                </div>
            </div>

            {/* Interactive Setup Checklist */}
            <div className="card setx-card">
                <div className="setx-check-head">
                    <h3>{t('Your shop setup')}</h3>
                    <span className="setx-done-pill">
                        {toLocaleDigits(readiness.done)} {t('of')} {toLocaleDigits(readiness.total)} {t('done')}
                    </span>
                </div>
                <div className="setx-progress-bar" aria-hidden="true">
                    <div className="setx-progress-fill" style={{ width: `${readiness.pct}%` }} />
                </div>
                <div className="setx-check-grid">
                    {readiness.checks.map((c) => (
                        <div className={`setx-check ${c.done ? 'is-done' : ''}`} key={c.label}>
                            {c.done
                                ? <CheckCircle2 size={18} color="#16A34A" aria-hidden="true" />
                                : <Circle size={17} color="#D97706" aria-hidden="true" />}
                            <span>{t(c.label)}</span>
                            {!c.done && SETUP_TARGETS[c.label] && (
                                <button type="button" className="btn" onClick={() => onSetup(c.label)}>
                                    {t('Set up')}
                                </button>
                            )}
                        </div>
                    ))}
                </div>
            </div>
        </>
    );
}

const SETTINGS_PAGES = [
    ['Overview', [
        ['home', 'Settings Dashboard', 'home', null, 'Dynamic control center & search'],
    ]],
    ['Connections', [
        ['api', 'Connect Accounts', 'api', 'courier', 'Courier, Messaging, Website, Ads & SMS'],
        ['pbx', 'PBX & Auto Call', 'pbx', null, 'Call setup, minutes & auto confirmation'],
    ]],
    ['Shop', [
        ['business', 'Business & Merchant', 'business', 'profile', 'Shop info, orders, inventory & 2FA'],
        ['ai', 'AI & Auto Reply', 'ai', 'training', 'Rules, reply mode & bargaining'],
        ['templates', 'Templates', 'calls', 'templates', 'Invoice sizes, SKU, labels & messages'],
        ['security', 'Security & Logs', 'security', 'devices', 'Device approvals, deleted orders & history'],
        ['staff', 'Staff & Roles', 'staff', null, 'Team logins and permission ticks'],
    ]],
];

const PLATFORM_SETTINGS_PAGES = [
    ['Platform Studio', [
        ['home', 'Platform Control Studio', 'home', null, 'Brand, landing page, overview & cache'],
        ['packages', 'Seller Packages & Pricing', 'packages', null, 'Packs, custom features & verification'],
        ['platform_features', 'Seller Menu Access', 'platform_features', null, 'Turn sidebar modules on/off per seller'],
        ['platform_ai', 'AI Integration', 'platform_ai', null, 'Models, keys, seller limits & cost'],
    ]],
    ['Infrastructure', [
        ['platform_fraud', 'Central Fraud Checker & Couriers', 'platform_services', 'fraud', 'Steadfast, Pathao, Paperfly, eCourier central keys & fallback pool'],
        ['platform_services', 'SMS/OTP, Voice & Quotas', 'platform_services', 'sms', 'OTP gateway, voice minute rates & caps'],
        ['channels', 'Meta App Webhook & Channels', 'api', 'channels', 'Global webhook & app credentials'],
        ['gateway', 'Platform Payment Numbers', 'gateway', null, 'bKash, Nagad & Rocket numbers for manual top-up'],
    ]],
];

function Business({ tab, m2, orderArchive, totpEnrolled }) {
    const activeTab = tab || 'profile';
    if (activeTab === 'merchant') return <MerchantProfileForm m2={m2} totpEnrolled={totpEnrolled} />;
    if (activeTab === 'finance') return <FinanceSettingsForm m2={m2} />;
    return <BusinessProfileWorkspace subTab={activeTab} m2={m2} orderArchive={orderArchive} />;
}

function BusinessProfileWorkspace({ subTab = 'profile', m2, orderArchive }) {
    const [adv, setAdv] = useSyncedState(m2?.advanced || { invoice_show_sku: true, default_source: '', auto_call_enabled: false });
    const [oa, setOa] = useSyncedState(orderArchive || { enabled: true, days: 30 });
    const visibleSources = (m2?.sources || []).filter((s) => s.is_visible);

    return (
        <div className="sx-stack">
            {subTab === 'profile' && <BusinessProfileForm m2={m2} />}

            {subTab === 'orders' && (
                <>
                    <div className="card setx-card">
                        <div className="sx-card-head">
                            <div className="sx-card-head-left">
                                <span className="sx-icon-box"><Sliders size={17} aria-hidden="true" /></span>
                                <div>
                                    <h3>{t('Default Order Source')}</h3>
                                    <div className="card-sub">{t('Pre-selected on the New Order form. Staff can still change it per order.')}</div>
                                </div>
                            </div>
                        </div>
                        <div className="conn-row" style={{ borderBottom: 'none', paddingBottom: 0 }}>
                            <div style={{ flex: 1 }}>
                                <div className="b">{t('Starting Source')}</div>
                                <div className="sm mut">{t('Choose the starting source when creating a manual order')}</div>
                            </div>
                            <select
                                className="inp"
                                style={{ maxWidth: 240 }}
                                value={adv.default_source || ''}
                                onChange={(e) => setAdv({ ...adv, default_source: e.target.value })}
                            >
                                <option value="">{t('None - staff must choose')}</option>
                                {visibleSources.map((s) => <option key={s.code} value={s.code}>{s.label}</option>)}
                            </select>
                        </div>
                        <div className="setx-save">
                            <span className="spacer" />
                            <button
                                type="button"
                                className="btn pri"
                                onClick={() => router.post('/settings/advanced', { invoice_show_sku: !!adv.invoice_show_sku, default_source: adv.default_source || '' }, { preserveScroll: true })}
                            >
                                {t('Save Changes')}
                            </button>
                        </div>
                    </div>

                    <SourcesForm m2={m2} />

                    <OrderTogglesForm m2={m2} />

                    <div className="card setx-card">
                        <div className="sx-card-head">
                            <div className="sx-card-head-left">
                                <span className="sx-icon-box"><FileText size={17} aria-hidden="true" /></span>
                                <div>
                                    <h3>{t('Order Archive')}</h3>
                                    <div className="card-sub">
                                        {t('Delivered orders move out of the main order list after this many days. Nothing is deleted, and reports stay intact.')}
                                    </div>
                                </div>
                            </div>
                            <span className={`sx-pill ${oa.enabled ? 'is-ok' : 'is-muted'}`}>
                                {oa.enabled ? `${oa.days} ${t('days')}` : t('Off')}
                            </span>
                        </div>
                        <div className="conn-row" style={{ borderBottom: 'none', paddingBottom: 0 }}>
                            <div style={{ flex: 1 }}>
                                <div className="b">{t('Auto-archive delivered orders')}</div>
                                <div className="sm mut">{t('Counted from the delivery date')}</div>
                            </div>
                            <input
                                className="inp"
                                type="number"
                                min="1"
                                max="3650"
                                style={{ maxWidth: 96 }}
                                value={oa.days}
                                onChange={(e) => setOa({ ...oa, days: e.target.value })}
                                aria-label={t('Archive after days')}
                            />
                            <span className="sm mut">{t('days')}</span>
                            <button
                                type="button"
                                className={`switch ${oa.enabled ? 'on' : ''}`}
                                aria-label="Auto-archive delivered orders"
                                onClick={() => setOa({ ...oa, enabled: !oa.enabled })}
                            />
                        </div>
                        <div className="setx-save">
                            <span className="spacer" />
                            <button
                                type="button"
                                className="btn pri"
                                onClick={() => router.post('/settings/order-archive', { auto_archive_enabled: !!oa.enabled, auto_archive_days: Number(oa.days) || 30 }, { preserveScroll: true })}
                            >
                                {t('Save Changes')}
                            </button>
                        </div>
                    </div>
                </>
            )}

            {subTab === 'inventory' && (
                <>
                    <InventorySettingsForm m2={m2} />
                    <div className="card setx-card">
                        <div className="sx-card-head">
                            <div className="sx-card-head-left">
                                <span className="sx-icon-box"><Package size={17} aria-hidden="true" /></span>
                                <div>
                                    <h3>{t('Stock Maintenance')}</h3>
                                    <div className="card-sub">{t('Safe stock recalculation for your shop. Nothing here deletes products or orders.')}</div>
                                </div>
                            </div>
                        </div>
                        <div className="conn-row" style={{ borderBottom: 'none', padding: 0 }}>
                            <div style={{ flex: 1 }}>
                                <div className="b">{t('Rebuild Branch Stock')}</div>
                                <div className="sm mut">{t('Re-derives branch stock figures from product stock')}</div>
                            </div>
                            <button
                                type="button"
                                className="btn"
                                onClick={() => router.post('/settings/maintenance/rederive-stock', {}, { preserveScroll: true })}
                            >
                                {t('Rebuild')}
                            </button>
                        </div>
                    </div>
                </>
            )}
        </div>
    );
}

function MerchantProfileForm({ m2, totpEnrolled = false }) {
    const form = useForm({ ...(m2?.merchant || {}) });
    const [disabling2fa, setDisabling2fa] = useState(false);

    const disablePersonal2fa = async () => {
        if (!(await confirmDialog(t('Turn off personal two-factor authentication for your login?')))) return;
        setDisabling2fa(true);
        router.post('/totp/disable', {}, {
            preserveScroll: true,
            onFinish: () => setDisabling2fa(false),
        });
    };

    return (
        <div className="sx-stack">
            <form className="card setx-card" onSubmit={(e) => { e.preventDefault(); form.post('/settings/merchant', { preserveScroll: true }); }}>
                <div className="sx-card-head">
                    <div className="sx-card-head-left">
                        <span className="sx-icon-box"><Store size={18} aria-hidden="true" /></span>
                        <div>
                            <h3>{t('Merchant Profile & Settlement Bank')}</h3>
                            <div className="card-sub">{t('Verification details for courier COD settlement and payout accounts')}</div>
                        </div>
                    </div>
                </div>
                <div className="sx-grid-2">
                    <div className="frow" style={{ marginBottom: 0 }}><label className="fl">{t('Trade Licence No.')}</label><input className="inp" value={form.data.trade_licence || ''} onChange={(e) => form.setData('trade_licence', e.target.value)} /></div>
                    <div className="frow" style={{ marginBottom: 0 }}><label className="fl">{t('TIN')}</label><input className="inp" value={form.data.tin || ''} onChange={(e) => form.setData('tin', e.target.value)} /></div>
                    <div className="frow" style={{ marginBottom: 0 }}><label className="fl">{t('Bank Account Name')}</label><input className="inp" value={form.data.bank_account_name || ''} onChange={(e) => form.setData('bank_account_name', e.target.value)} /></div>
                    <div className="frow" style={{ marginBottom: 0 }}><label className="fl">{t('Bank / Branch')}</label><input className="inp" value={form.data.bank_branch || ''} onChange={(e) => form.setData('bank_branch', e.target.value)} /></div>
                    <div className="frow full" style={{ marginBottom: 0 }}><label className="fl">{t('Account Number')}</label><input className="inp" value={form.data.account_number || ''} onChange={(e) => form.setData('account_number', e.target.value)} /></div>
                </div>
                <div className="setx-save"><span className="spacer" /><button type="submit" className="btn pri" disabled={form.processing}>{t('Save Changes')}</button></div>
            </form>

            {/* Personal 2FA Security */}
            <div className="card setx-card">
                <div className="sx-card-head" style={{ marginBottom: 12 }}>
                    <div className="sx-card-head-left">
                        <span className={`sx-icon-box ${totpEnrolled ? 'is-ok' : ''}`}><ShieldCheck size={18} aria-hidden="true" /></span>
                        <div>
                            <h3>{t('Personal Two-Factor Login (2FA)')}</h3>
                            <div className="card-sub">
                                {totpEnrolled
                                    ? t('Active for your login. Every sign-in asks for a 6-digit code from your authenticator app.')
                                    : t('Protect your login with a 6-digit code from Google Authenticator or Authy. Only applies to your account.')}
                            </div>
                        </div>
                    </div>
                    <span className={`sx-pill ${totpEnrolled ? 'is-ok' : 'is-muted'}`}>
                        {totpEnrolled ? t('Active') : t('Off')}
                    </span>
                </div>
                <div className="flex" style={{ gap: 8 }}>
                    {totpEnrolled ? (
                        <button type="button" className="btn" disabled={disabling2fa} onClick={disablePersonal2fa}>
                            {disabling2fa ? t('Turning off...') : t('Turn off 2FA')}
                        </button>
                    ) : (
                        <Link href="/totp/setup" className="btn pri">{t('Set up Authenticator (2FA)')}</Link>
                    )}
                </div>
            </div>

            {/* Profile & Account Shortcut */}
            <div className="card setx-card">
                <div className="conn-row" style={{ borderBottom: 'none', padding: 0 }}>
                    <span className="sx-icon-box"><KeyRound size={16} aria-hidden="true" /></span>
                    <div style={{ flex: 1 }}>
                        <div className="b">{t('Profile & Password')}</div>
                        <div className="sm mut">{t('Update your personal display name, login email and account password.')}</div>
                    </div>
                    <Link href="/profile" className="btn">
                        <span>{t('Manage Account')}</span>
                        <ArrowUpRight size={14} aria-hidden="true" />
                    </Link>
                </div>
            </div>
        </div>
    );
}

function BusinessProfileForm({ m2 }) {
    const form = useForm({
        owner_name: '',
        email: '',
        category: 'Fashion & Lifestyle',
        website: '',
        currency: 'BDT',
        timezone: 'Asia/Dhaka',
        language: 'English',
        facebook_page: '',
        ...(m2?.business || {}),
    });
    const F = (label, key, opts) => (
        <div className="frow">
            <label className="fl">{t(label)}</label>
            {opts ? (
                <select className="inp" value={form.data[key] || ''} onChange={(e) => form.setData(key, e.target.value)}>
                    {opts.map((o) => <option key={o} value={o}>{t(o)}</option>)}
                </select>
            ) : (
                <input className="inp" value={form.data[key] || ''} onChange={(e) => form.setData(key, e.target.value)} />
            )}
        </div>
    );
    return (
        <form className="card setx-card" onSubmit={(e) => { e.preventDefault(); form.post('/settings/business', { preserveScroll: true }); }}>
            <div className="sx-card-head">
                <div className="sx-card-head-left">
                    <span className="sx-icon-box"><Building2 size={18} aria-hidden="true" /></span>
                    <div>
                        <h3>{t('Shop Information & Delivery Defaults')}</h3>
                        <div className="card-sub">{t('Your shop name, contact info, invoice numbering prefix, and default Dhaka/outside delivery charges.')}</div>
                    </div>
                </div>
            </div>
            <div className="sx-grid-2">
                {F('Business Name', 'name')}{F('Owner Name', 'owner_name')}
                {F('Phone', 'mobile')}{F('Email', 'email')}
                {F('Business Category', 'category', ['Fashion & Lifestyle', 'Electronics', 'Grocery & Food', 'Health & Beauty', 'Home & Living', 'Other'])}
                {F('Website', 'website')}
                {F('Currency', 'currency', ['BDT', 'USD'])}
                {F('Timezone', 'timezone', ['Asia/Dhaka', 'Asia/Kolkata', 'UTC'])}
                {F('Language', 'language', ['English', 'Bangla'])}
                {F('Facebook Page', 'facebook_page')}
                <div className="frow full"><label className="fl">{t('Address')}</label><textarea className="inp" rows="3" value={form.data.address || ''} onChange={(e) => form.setData('address', e.target.value)} /></div>
                <div className="frow">
                    <label className="fl">{t('Invoice Prefix')}</label>
                    <input className="inp" value={form.data.invoice_slug || ''} onChange={(e) => form.setData('invoice_slug', e.target.value)} />
                    <div className="sm mut mt8">{t('Invoice numbers look like')} {form.data.invoice_slug || 'OB'}287 - {t('changing the prefix only affects new orders')}</div>
                </div>
                <div className="frow"><label className="fl">{t('Default Delivery Charge (৳)')}</label><input className="inp" type="number" min="0" value={form.data.default_delivery_cost ?? 60} onChange={(e) => form.setData('default_delivery_cost', e.target.value)} /></div>
                <div className="frow"><label className="fl">{t('Default Delivery Charge Outside Dhaka (৳)')}</label><input className="inp" type="number" min="0" value={form.data.default_delivery_cost_outside ?? ''} onChange={(e) => form.setData('default_delivery_cost_outside', e.target.value)} /></div>
            </div>
            <div className="setx-save"><span className="spacer" /><button type="submit" className="btn pri" disabled={form.processing}>{t('Save Changes')}</button></div>
        </form>
    );
}

function AutoApproveForm({ data }) {
    const blank = { auto_approve_enabled: data?.enabled ?? true, auto_approve_threshold: data?.threshold ?? 60 };
    const form = useForm(blank);
    useEffect(() => { form.setData(blank); }, [data]);
    return (
        <form className="card setx-card" style={{ marginBottom: 16 }} onSubmit={(e) => { e.preventDefault(); form.post('/settings/auto-approve', { preserveScroll: true }); }}>
            <div className="conn-row">
                <div style={{ flex: 1 }}>
                    <div className="b">{t('Auto-approve trusted customers')}</div>
                    <div className="sm mut">{t('Orders from customers at or above this rate go straight to Ready to Ship. Others wait in the Order List for manual confirmation.')}</div>
                </div>
                <button type="button" className={`switch ${form.data.auto_approve_enabled ? 'on' : ''}`} aria-label="toggle auto-approve"
                    onClick={() => form.setData('auto_approve_enabled', !form.data.auto_approve_enabled)} />
            </div>
            <div className="frow">
                <label className="fl">{t('Minimum success rate %')}</label>
                <input className="inp" type="number" min="1" max="100" style={{ maxWidth: 140 }} value={form.data.auto_approve_threshold}
                    onChange={(e) => form.setData('auto_approve_threshold', e.target.value)} />
            </div>
            <div className="flex mt16"><span className="spacer" /><button className="btn pri" disabled={form.processing}>{t('Save Changes')}</button></div>
        </form>
    );
}

function PaymentGatewayPanel({ platformPaymentGateway }) {
    if (!platformPaymentGateway) return null;
    return (
        <PaymentGatewayForm
            title={t('Platform Manual Payment Numbers (Scalenow Bd)')}
            subtitle={t("Scalenow Bd's manual bKash, Nagad & Rocket numbers shown to sellers when submitting a manual top-up or points purchase request.")}
            data={platformPaymentGateway}
            action="/settings/payment-gateway/platform"
            saveLabel={t('Save payment numbers')}
        />
    );
}

function PbxAutoCallPanel({ m2 = null }) {
    const { callCenterAccess } = usePage().props;
    const hasCallCenterPack = Boolean(callCenterAccess?.has_pack);
    const canManageCallCenter = Boolean(callCenterAccess?.can_manage);
    const [autoCallOn, setAutoCallOn] = useSyncedState(Boolean(m2?.advanced?.auto_call_enabled));

    return (
        <div className="card setx-card">
            <h3>{t('PBX & Auto Call')}</h3>
            <div className="card-sub">{t('Call setup, agents, minutes and auto confirmation calls for your shop')}</div>
            {!hasCallCenterPack ? (
                <div className="sm" role="status" style={{ marginTop: 12, padding: '14px 16px', borderRadius: 10, border: '1px solid var(--sx-border)', background: 'var(--sx-muted)' }}>
                    <div className="b" style={{ marginBottom: 4 }}>{t('Call Center is not included in your current package')}</div>
                    <div className="mut" style={{ marginBottom: 12 }}>{t('Upgrade to a package with PBX Call Center enabled to access the dialer, call minutes, auto confirmation calls, and calling team.')}</div>
                    <Link className="btn pri" href="/billing">{t('View Packages & Upgrade')}</Link>
                </div>
            ) : (
                <>
                    <div className="conn-row">
                        <div style={{ flex: 1 }}>
                            <div className="b">{t('Auto Confirmation Call')}</div>
                            <div className="sm mut">{t('New orders trigger an automatic press-1 / press-2 confirmation call.')}</div>
                        </div>
                        <button
                            type="button"
                            className={`switch ${autoCallOn ? 'on' : ''}`}
                            aria-label="Auto Confirmation Call"
                            disabled={!canManageCallCenter}
                            onClick={() => {
                                const next = !autoCallOn;
                                setAutoCallOn(next);
                                router.post('/call-center/auto/toggle', { enabled: next }, { preserveScroll: true });
                            }}
                        />
                    </div>
                    {!canManageCallCenter ? (
                        <div className="sm mut" role="status" style={{ marginTop: 12 }}>
                            {t('Only the shop owner can open Call Center setup and team settings.')}
                        </div>
                    ) : (
                        <>
                            <div className="conn-row"><div style={{ flex: 1 }}><div className="b">{t('Call Center')}</div><div className="sm mut">{t('Dashboard, dial pad, minutes remaining and talked time')}</div></div><Link className="btn" href="/call-center/dashboard">{t('Open')}</Link></div>
                            <div className="conn-row"><div style={{ flex: 1 }}><div className="b">{t('Call Setup & Minutes')}</div><div className="sm mut">{t('Request call minutes from the admin and see your balance')}</div></div><Link className="btn" href="/call-center/setup">{t('Open')}</Link></div>
                            <div className="conn-row"><div style={{ flex: 1 }}><div className="b">{t('Calling Team')}</div><div className="sm mut">{t('The one calling staff seat for your shop')}</div></div><Link className="btn" href="/call-center/team">{t('Open')}</Link></div>
                        </>
                    )}
                </>
            )}
        </div>
    );
}

function Api({ tab, couriers, autoApprove, channels, myChannels, sharedMetaApp = null, channelsPlatform, channelsReadOnly, zernio = null, highlightTarget = null, paymentGateway, platformPaymentGateway, integration, woo = null, pixel = null, adsConnections = null, hasShop = true, m2 = null, onGo = null }) {
    if (tab === 'channels') {
        return (
            <>
                {channelsPlatform && <ChannelsForm channels={channels} />}
                {channelsPlatform && <ZernioSettingsCard zernio={zernio} highlighted={highlightTarget === 'admin-zernio-transport-card'} />}
                {myChannels && <SellerChannelsForm data={myChannels} sharedMetaApp={sharedMetaApp} readOnly={channelsReadOnly} highlightTarget={highlightTarget} />}
            </>
        );
    }
    if (tab === 'gateway') {
        return <PaymentGatewayPanel paymentGateway={paymentGateway} platformPaymentGateway={platformPaymentGateway} />;
    }
    if (tab === 'ads') {
        if (!hasShop) return <ShopScopeNotice />;
        return <AdsSettingsPanel adsConnections={adsConnections} pixel={pixel} />;
    }
    if (tab === 'sms') {
        if (!hasShop) return <ShopScopeNotice />;
        return <SmsOtpPanel ms={m2?.marketing_sms} />;
    }
    if (tab === 'website') {
        if (!hasShop) return <ShopScopeNotice />;
        return <WebsiteIntegrationPanel woo={woo} integration={integration} onGo={onGo} />;
    }
    if (!hasShop) return <ShopScopeNotice />;
    return (
        <>
            <AutoApproveForm data={autoApprove} />
            <CourierSettings couriers={couriers} />
        </>
    );
}

function WebsiteIntegrationPanel({ woo, integration, onGo }) {
    const [copiedEndpoint, setCopiedEndpoint] = useState(false);
    const wooStatusMap = {
        active: [t('Connected'), 'is-ok'],
        pending: [t('Connecting'), 'is-warn'],
        failed: [t('Connection failed'), 'is-warn'],
        disabled: [t('Disconnected'), 'is-muted'],
        paused: [t('Paused - no points'), 'is-warn'],
    };
    const [wooLabel, wooCls] = woo ? (wooStatusMap[woo.status] || [woo.status, 'is-warn']) : [t('Not connected'), 'is-muted'];

    const copyEndpoint = () => {
        if (!integration?.endpoint) return;
        navigator.clipboard?.writeText(integration.endpoint);
        setCopiedEndpoint(true);
        setTimeout(() => setCopiedEndpoint(false), 1800);
    };

    return (
        <div className="sx-stack">
            <div className="sx-grid-2">
                {/* Card 1: WooCommerce */}
                <div className="card setx-card" style={{ display: 'flex', flexDirection: 'column' }}>
                    <div className="sx-card-head">
                        <div className="sx-card-head-left">
                            <span className="sx-icon-box">
                                <Globe size={18} aria-hidden="true" />
                            </span>
                            <div>
                                <h3>{t('WooCommerce Store')}</h3>
                                <div className="card-sub">
                                    {t('Sync WordPress / WooCommerce orders and products automatically in one click.')}
                                </div>
                            </div>
                        </div>
                        <span className={`sx-pill ${wooCls}`}>{wooLabel}</span>
                    </div>

                    {woo ? (
                        <div className="sx-inline-panel" style={{ marginBottom: 14 }}>
                            <div className="sx-copy-label">{t('Connected Store URL')}</div>
                            <div style={{ fontWeight: 600, fontSize: 13.5, wordBreak: 'break-all' }}>{woo.site_url}</div>
                            {woo.last_event_at && (
                                <div className="sm mut" style={{ marginTop: 6 }}>
                                    {t('Last order synced')}: {woo.last_event_at}
                                </div>
                            )}
                        </div>
                    ) : (
                        <div className="sx-empty-box" style={{ marginBottom: 14, flex: 1 }}>
                            <Globe size={20} aria-hidden="true" />
                            <div style={{ fontWeight: 600, color: 'var(--sx-fg)' }}>{t('No WooCommerce store connected')}</div>
                            <div className="sm mut">{t('Orders placed on your WordPress store arrive straight into your Order List.')}</div>
                        </div>
                    )}

                    <div style={{ marginTop: 'auto', display: 'flex', justifyContent: 'flex-end' }}>
                        <Link className="btn pri" href="/storefront/connect">
                            <span>{woo ? t('Manage WooCommerce') : t('Connect WooCommerce')}</span>
                            <ArrowUpRight size={14} aria-hidden="true" />
                        </Link>
                    </div>
                </div>

                {/* Card 2: Custom Website Order API */}
                <div className="card setx-card" style={{ display: 'flex', flexDirection: 'column' }}>
                    <div className="sx-card-head">
                        <div className="sx-card-head-left">
                            <span className="sx-icon-box">
                                <KeyRound size={18} aria-hidden="true" />
                            </span>
                            <div>
                                <h3>{t('Custom Website Order API')}</h3>
                                <div className="card-sub">
                                    {t('Send orders from any custom storefront, Shopify webhook, or plugin.')}
                                </div>
                            </div>
                        </div>
                        <span className={`sx-pill ${integration?.api_key ? 'is-ok' : 'is-muted'}`}>
                            {integration?.api_key ? (integration.api_key.last_used_at ? t('Active & In Use') : t('Key Active')) : t('No Key')}
                        </span>
                    </div>

                    <div className="sx-copy-box" style={{ marginBottom: 12 }}>
                        <div style={{ minWidth: 0, flex: 1 }}>
                            <div className="sx-copy-label">POST {t('Order Endpoint')}</div>
                            <code className="sx-copy-val">{integration?.endpoint || ''}</code>
                        </div>
                        <button type="button" className="btn" onClick={copyEndpoint}>
                            {copiedEndpoint ? <Check size={13} aria-hidden="true" /> : <Copy size={13} aria-hidden="true" />}
                            <span>{copiedEndpoint ? t('Copied') : t('Copy')}</span>
                        </button>
                    </div>

                    <div className="sx-inline-panel" style={{ marginBottom: 14 }}>
                        <div className="sx-copy-label">{t('API Key Status')}</div>
                        {integration?.api_key ? (
                            <div className="sm">
                                <strong>{integration.api_key.label || t('Store API Key')}</strong> (••••{integration.api_key.last4})
                                {integration.api_key.last_used_at ? ` · ${t('Last used')} ${integration.api_key.last_used_at}` : ''}
                            </div>
                        ) : (
                            <div className="sm mut">
                                {t('Only required for custom websites. WooCommerce uses automatic OAuth keys.')}
                            </div>
                        )}
                    </div>

                    <div style={{ marginTop: 'auto', display: 'flex', justifyContent: 'flex-end' }}>
                        <Link className="btn" href="/storefront/connect">
                            <span>{t('Manage API Keys')}</span>
                            <ArrowUpRight size={14} aria-hidden="true" />
                        </Link>
                    </div>
                </div>
            </div>

            <div className="card setx-card">
                <div className="conn-row" style={{ borderBottom: 'none', padding: 0 }}>
                    <span className="sx-icon-box"><Megaphone size={16} aria-hidden="true" /></span>
                    <div style={{ flex: 1 }}>
                        <div className="b">{t('Meta Pixel, TikTok Pixel & Google Analytics 4')}</div>
                        <div className="sm mut">{t('Track purchases and ad conversions across your storefront and landing pages.')}</div>
                    </div>
                    <button type="button" className="btn pri" onClick={() => onGo && onGo('api', 'ads')}>
                        <span>{t('Open Ads & Pixels')}</span>
                        <ArrowUpRight size={14} aria-hidden="true" />
                    </button>
                </div>
            </div>
        </div>
    );
}

function ChannelsForm({ channels }) {
    const c = channels || {};
    const [activeCh, setActiveCh] = useState('facebook');
    const [copiedKey, setCopiedKey] = useState('');
    const form = useForm({
        app_id: c.app_id || '',
        app_secret: '',
        facebook_account_id: c.facebook?.account_id || '',
        facebook_page_name: c.facebook?.page_name || '',
        facebook_token: '',
        whatsapp_account_id: c.whatsapp?.account_id || '',
        whatsapp_waba_id: c.whatsapp?.waba_id || '',
        whatsapp_phone_number: c.whatsapp?.phone_number || '',
        whatsapp_token: '',
        instagram_account_id: c.instagram?.account_id || '',
        instagram_username: c.instagram?.username || '',
        instagram_token: '',
    });
    const [checks, setChecks] = useState({});
    const save = (e) => {
        e.preventDefault();
        form.post('/settings/channels', {
            preserveScroll: true,
            onSuccess: () => form.reset('app_secret', 'facebook_token', 'whatsapp_token', 'instagram_token'),
        });
    };
    const check = async (channel) => {
        setChecks((s) => ({ ...s, [channel]: t('Checking...') }));
        try {
            const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
            const res = await fetch('/settings/channels/check', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token, Accept: 'application/json' }, body: JSON.stringify({ channel }) });
            const j = await res.json();
            setChecks((s) => ({ ...s, [channel]: j.detail || (j.ok ? t('Connected') : t('Failed')) }));
        } catch { setChecks((s) => ({ ...s, [channel]: t('Check failed - try again') })); }
    };
    const copyVal = (key, val) => {
        if (!val) return;
        navigator.clipboard?.writeText(val);
        setCopiedKey(key);
        setTimeout(() => setCopiedKey(''), 1800);
    };

    return (
        <form onSubmit={save} className="sx-stack" style={{ marginBottom: 16 }}>
            {/* Card 1: Global Meta App & Webhook */}
            <div className="card setx-card">
                <div className="sx-card-head">
                    <div className="sx-card-head-left">
                        <span className="sx-icon-box"><Globe size={18} aria-hidden="true" /></span>
                        <div>
                            <h3>{t('Global Meta App & Webhook')}</h3>
                            <div className="card-sub">
                                {t('Paste this Callback URL and Verify Token inside your Meta App Dashboard to receive Messenger, WhatsApp and Instagram webhooks.')}
                            </div>
                        </div>
                    </div>
                    {c.app_secret_set
                        ? <span className="sx-pill is-ok">{t('App Secret')}: ••••{c.app_secret_last4}</span>
                        : <span className="sx-pill is-warn">{t('App Secret Not Set')}</span>}
                </div>

                {!c.app_secret_set && (
                    <div className="sx-alert is-danger" role="alert" style={{ marginBottom: 14 }}>
                        <ShieldAlert size={16} aria-hidden="true" style={{ flexShrink: 0 }} />
                        <div>
                            <strong>{t('Meta App Secret is missing.')}</strong>{' '}
                            {t('Paste your Meta App Secret below and save so incoming webhook signatures are verified.')}
                        </div>
                    </div>
                )}

                <div className="sx-grid-2" style={{ marginBottom: 14 }}>
                    <div className="sx-copy-box">
                        <div style={{ minWidth: 0, flex: 1 }}>
                            <div className="sx-copy-label">{t('Callback Webhook URL')}</div>
                            <code className="sx-copy-val">{c.webhook_url || ''}</code>
                        </div>
                        <button type="button" className="btn" onClick={() => copyVal('url', c.webhook_url)}>
                            {copiedKey === 'url' ? <Check size={13} aria-hidden="true" /> : <Copy size={13} aria-hidden="true" />}
                            <span>{copiedKey === 'url' ? t('Copied') : t('Copy')}</span>
                        </button>
                    </div>
                    <div className="sx-copy-box">
                        <div style={{ minWidth: 0, flex: 1 }}>
                            <div className="sx-copy-label">{t('Verify Token')}</div>
                            <code className="sx-copy-val">{c.verify_token || ''}</code>
                        </div>
                        <button type="button" className="btn" onClick={() => copyVal('tok', c.verify_token)}>
                            {copiedKey === 'tok' ? <Check size={13} aria-hidden="true" /> : <Copy size={13} aria-hidden="true" />}
                            <span>{copiedKey === 'tok' ? t('Copied') : t('Copy')}</span>
                        </button>
                    </div>
                </div>

                <div className="sx-grid-2">
                    <div className="frow" style={{ marginBottom: 0 }}>
                        <label className="fl">{t('Meta App ID')}</label>
                        <input className="inp" value={form.data.app_id} onChange={(e) => form.setData('app_id', e.target.value)} placeholder="e.g. 1868393160858315" />
                    </div>
                    <div className="frow" style={{ marginBottom: 0 }}>
                        <label className="fl">{t('Meta App Secret')}</label>
                        <SmartSecretInput
                            value={form.data.app_secret}
                            onChange={(v) => form.setData('app_secret', v)}
                            saved={Boolean(c.app_secret_set)}
                            last4={c.app_secret_last4 || null}
                            placeholder={t('Paste Meta App Secret')}
                        />
                    </div>
                </div>
            </div>

            {/* Card 2: Platform Channel Fallback Credentials (3-Tab Switcher) */}
            <div className="card setx-card">
                <div className="sx-card-head">
                    <div className="sx-card-head-left">
                        <span className="sx-icon-box"><MessageSquare size={18} aria-hidden="true" /></span>
                        <div>
                            <h3>{t('Platform Channel Credentials')}</h3>
                            <div className="card-sub">
                                {t('Select a channel below to configure platform-level fallback credentials and run a live connection test.')}
                            </div>
                        </div>
                    </div>
                    <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                        {checks[activeCh] && <span className="sx-pill is-brand">{checks[activeCh]}</span>}
                        <button type="button" className="btn" onClick={() => check(activeCh)}>
                            {t('Test Connection')}
                        </button>
                    </div>
                </div>

                <div className="setx-tabs" role="tablist" style={{ marginTop: 0, marginBottom: 16 }}>
                    {[
                        ['facebook', 'Facebook Page', Boolean(c.facebook?.token_set)],
                        ['whatsapp', 'WhatsApp', Boolean(c.whatsapp?.token_set)],
                        ['instagram', 'Instagram', Boolean(c.instagram?.token_set)],
                    ].map(([id, label, live]) => (
                        <button
                            key={id}
                            type="button"
                            role="tab"
                            aria-selected={activeCh === id}
                            className={`setx-tab ${activeCh === id ? 'act' : ''}`}
                            onClick={() => setActiveCh(id)}
                        >
                            <span>{t(label)}</span>
                            {live && <span className="setx-tab-dot" aria-hidden="true" />}
                        </button>
                    ))}
                </div>

                {activeCh === 'facebook' && (
                    <div className="sx-grid-2">
                        <div className="frow" style={{ marginBottom: 0 }}>
                            <label className="fl">{t('Page ID')}</label>
                            <input className="inp" value={form.data.facebook_account_id} onChange={(e) => form.setData('facebook_account_id', e.target.value)} />
                        </div>
                        <div className="frow" style={{ marginBottom: 0 }}>
                            <label className="fl">{t('Page Name')}</label>
                            <input className="inp" value={form.data.facebook_page_name} onChange={(e) => form.setData('facebook_page_name', e.target.value)} />
                        </div>
                        <div className="frow full" style={{ marginBottom: 0 }}>
                            <label className="fl">{t('Page Access Token')}</label>
                            <SmartSecretInput
                                value={form.data.facebook_token}
                                onChange={(v) => form.setData('facebook_token', v)}
                                saved={Boolean(c.facebook?.token_set)}
                                placeholder={t('Paste Page Access Token')}
                            />
                        </div>
                    </div>
                )}

                {activeCh === 'whatsapp' && (
                    <div className="sx-grid-2">
                        <div className="frow" style={{ marginBottom: 0 }}>
                            <label className="fl">{t('Phone Number ID')}</label>
                            <input className="inp" value={form.data.whatsapp_account_id} onChange={(e) => form.setData('whatsapp_account_id', e.target.value)} />
                        </div>
                        <div className="frow" style={{ marginBottom: 0 }}>
                            <label className="fl">{t('WhatsApp Business Account ID (WABA)')}</label>
                            <input className="inp" value={form.data.whatsapp_waba_id} onChange={(e) => form.setData('whatsapp_waba_id', e.target.value)} />
                        </div>
                        <div className="frow" style={{ marginBottom: 0 }}>
                            <label className="fl">{t('Phone Number')}</label>
                            <input className="inp" value={form.data.whatsapp_phone_number} onChange={(e) => form.setData('whatsapp_phone_number', e.target.value)} />
                        </div>
                        <div className="frow" style={{ marginBottom: 0 }}>
                            <label className="fl">{t('Permanent Access Token')}</label>
                            <SmartSecretInput
                                value={form.data.whatsapp_token}
                                onChange={(v) => form.setData('whatsapp_token', v)}
                                saved={Boolean(c.whatsapp?.token_set)}
                                placeholder={t('Paste Permanent Access Token')}
                            />
                        </div>
                    </div>
                )}

                {activeCh === 'instagram' && (
                    <div className="sx-grid-2">
                        <div className="frow" style={{ marginBottom: 0 }}>
                            <label className="fl">{t('Instagram User ID')}</label>
                            <input className="inp" value={form.data.instagram_account_id} onChange={(e) => form.setData('instagram_account_id', e.target.value)} />
                        </div>
                        <div className="frow" style={{ marginBottom: 0 }}>
                            <label className="fl">{t('Username')}</label>
                            <input className="inp" value={form.data.instagram_username} onChange={(e) => form.setData('instagram_username', e.target.value)} />
                        </div>
                        <div className="frow full" style={{ marginBottom: 0 }}>
                            <label className="fl">{t('Access Token')}</label>
                            <SmartSecretInput
                                value={form.data.instagram_token}
                                onChange={(v) => form.setData('instagram_token', v)}
                                saved={Boolean(c.instagram?.token_set)}
                                placeholder={t('Paste Access Token')}
                            />
                        </div>
                    </div>
                )}

                <div className="setx-save">
                    <span className="spacer" />
                    <button type="submit" className="btn pri" disabled={form.processing}>
                        {form.processing ? t('Saving...') : t('Save Meta & Channel Settings')}
                    </button>
                </div>
            </div>
        </form>
    );
}

function SellerChannelCard({ channel, title, intro, conn, fields, readOnly }) {
    const form = useForm({
        channel,
        external_id: conn?.external_id || '',
        parent_external_id: conn?.parent_external_id || '',
        phone_number: conn?.phone_number || '',
        token: '',
    });
    const [checkMsg, setCheckMsg] = useState('');
    const save = (e) => {
        e.preventDefault();
        form.post('/settings/my-channels', { preserveScroll: true, onSuccess: () => form.reset('token') });
    };
    const check = async () => {
        setCheckMsg(t('Checking...'));
        try {
            const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
            const res = await fetch('/settings/my-channels/check', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, Accept: 'application/json' }, body: JSON.stringify({ channel }) });
            const j = await res.json();
            setCheckMsg(j.detail || (j.ok ? t('Connected') : t('Not connected')));
        } catch { setCheckMsg(t('Check failed - try again')); }
    };
    const disconnect = async () => { if (await confirmDialog(t('Disconnect this channel?'))) router.post('/settings/my-channels/disconnect', { channel }, { preserveScroll: true }); };
    const broken = conn?.status === 'error';

    if (readOnly) {
        return (
            <div className="card setx-card" style={{ marginBottom: 12 }}>
                <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                    <h3 style={{ margin: 0 }}>{t(title)}</h3>
                    <span style={{ marginLeft: 'auto' }}>{conn ? (broken ? <span className="pill red">{t('Not working')}</span> : <span className="pill green">{t('Connected')}</span>) : <span className="pill amber">{t('Not connected')}</span>}</span>
                </div>
                {conn ? (
                    <>
                        <Field label={fields[0].label} value={conn.external_id} />
                        {conn.display_name ? <Field label="Name" value={conn.display_name} /> : null}
                        <div className="sm mut">{conn.token_set ? t('Token saved') : t('Not saved yet')}{conn.last_checked_at ? ` · ${t('Last checked')} ${conn.last_checked_at}` : ''}</div>
                    </>
                ) : <div className="card-sub">{t(intro)}</div>}
            </div>
        );
    }

    return (
        <form onSubmit={save}>
            <div className="card setx-card" style={{ marginBottom: 12 }}>
                <div style={{ display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
                    <h3 style={{ margin: 0 }}>{t(title)}</h3>
                    <span style={{ marginLeft: 'auto', display: 'flex', gap: 8, alignItems: 'center' }}>
                        {checkMsg ? <span style={{ fontSize: 12.5 }}>{checkMsg}</span> : null}
                        {conn ? <button type="button" className="btn" onClick={check}>{t('Check connection')}</button> : null}
                    </span>
                </div>
                <div className="card-sub">{t(intro)}</div>
                {conn && (broken
                    ? <div className="sm" style={{ color: 'var(--bad)', marginBottom: 8 }}>{t('Not working')}{conn.last_error ? ` - ${t('Meta said:')} ${conn.last_error}` : ''}</div>
                    : <div className="sm mut" style={{ marginBottom: 8 }}><span className="pill green">{t('Connected')}</span> {conn.display_name || conn.external_id}{conn.phone_number ? ` · ${conn.phone_number}` : ''}{conn.last_checked_at ? ` · ${t('Last checked')} ${conn.last_checked_at}` : ''}</div>)}
                {fields.map((f) => (
                    <div className="frow" key={f.key}>
                        <label className="fl">{t(f.label)}</label>
                        {f.password ? (
                            <PasswordInput
                                className="inp"
                                autoComplete="new-password"
                                value={form.data[f.key]}
                                onChange={(e) => form.setData(f.key, e.target.value)}
                                placeholder={conn?.token_set ? t('Saved - leave blank to keep it') : ''}
                            />
                        ) : (
                            <input
                                className="inp"
                                type="text"
                                value={form.data[f.key]}
                                onChange={(e) => form.setData(f.key, e.target.value)}
                            />
                        )}
                        {form.errors[f.key] && <div className="sm" style={{ color: 'var(--bad)', marginTop: 6 }}>{form.errors[f.key]}</div>}
                    </div>
                ))}
                {conn?.token_set ? <div className="sm mut">{t('Token saved')}{conn.token_last4 ? ` (••••${conn.token_last4})` : ''}</div> : null}
                <div className="flex mt16">
                    {conn ? <button type="button" className="btn" onClick={disconnect}>{t('Disconnect')}</button> : null}
                    <span className="spacer" />
                    <button className="btn pri" disabled={form.processing}>{conn ? (broken ? t('Reconnect') : t('Save Changes')) : t('Connect')}</button>
                </div>
            </div>
        </form>
    );
}

function SharedMetaAppCard({ sharedMetaApp, readOnly = false, highlighted = false }) {
    const form = useForm({
        app_id: sharedMetaApp?.app_id || '',
        app_secret: '',
    });
    const isSaved = Boolean(sharedMetaApp?.app_id && sharedMetaApp?.app_secret_set);

    return (
        <form
            id="seller-shared-meta-card"
            className="card setx-card"
            style={{
                marginBottom: 14,
                scrollMarginTop: 88,
                ...(highlighted ? { outline: '2px solid var(--sx-primary)', outlineOffset: 2 } : {}),
            }}
            onSubmit={(e) => {
                e.preventDefault();
                form.post('/settings/meta-app', {
                    preserveScroll: true,
                    onSuccess: () => form.reset('app_secret'),
                });
            }}
        >
            <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 10, flexWrap: 'wrap', marginBottom: 4 }}>
                <div>
                    <h3 style={{ margin: 0 }}>{t('Shared Meta App Credentials')}</h3>
                    <div className="card-sub" style={{ marginBottom: 0 }}>
                        {t('Enter your Meta App ID and App Secret once here. Both Messenger and WhatsApp Direct reuse them automatically.')}
                    </div>
                </div>
                {isSaved ? <span className="setx-status-dot is-ok">{t('Connected')}</span> : null}
            </div>
            <div className="setx-form2" style={{ marginTop: 14 }}>
                <div className="frow">
                    <label className="fl">{t('Meta App ID')}</label>
                    <input
                        className="inp"
                        value={form.data.app_id}
                        disabled={readOnly}
                        onChange={(e) => form.setData('app_id', e.target.value)}
                        placeholder="e.g. 1868393160858315"
                    />
                </div>
                <div className="frow">
                    <label className="fl">{t('Meta App Secret')}</label>
                    <SmartSecretInput
                        value={form.data.app_secret}
                        onChange={(v) => form.setData('app_secret', v)}
                        saved={Boolean(sharedMetaApp?.app_secret_set)}
                        last4={sharedMetaApp?.app_secret_last4 || null}
                        disabled={readOnly}
                        placeholder={t('Paste Meta App Secret')}
                    />
                </div>
            </div>
            {!readOnly && (
                <div className="flex mt16">
                    <span className="spacer" />
                    <button type="submit" className="btn pri" disabled={form.processing}>
                        {form.processing ? t('Saving...') : t('Save Shared Credentials')}
                    </button>
                </div>
            )}
        </form>
    );
}

function SellerChannelsForm({ data, sharedMetaApp = null, readOnly = false, highlightTarget = null }) {
    const { whatsappDirect } = usePage().props;
    const fbOauthOn = Boolean(data?.messenger_oauth?.enabled || data?.messenger_oauth?.connection);
    const fbConnected = Boolean(
        (data?.messenger_oauth?.connection?.is_connected && !data?.messenger_oauth?.connection?.is_expired)
        || (data?.facebook && data?.facebook?.status !== 'error' && data?.facebook?.status !== 'expired'),
    );
    const waConnected = Boolean(
        (whatsappDirect?.enabled && whatsappDirect?.account?.status === 'connected')
        || (!whatsappDirect?.enabled && data?.whatsapp && data?.whatsapp?.status !== 'error'),
    );
    const ttConnected = Boolean(data?.tiktok?.connection?.is_connected && !data?.tiktok?.connection?.is_expired);
    const hasSharedMeta = Boolean(sharedMetaApp?.app_id && sharedMetaApp?.app_secret_set);

    const [selectedChannel, setSelectedChannel] = useState(() => {
        if (typeof window !== 'undefined') {
            const ch = new URLSearchParams(window.location.search).get('channel');
            if (ch && ['messenger', 'whatsapp', 'tiktok', 'instagram'].includes(ch)) return ch;
        }
        if (highlightTarget === 'seller-shared-meta-card') return 'whatsapp';
        if (highlightTarget === 'seller-messenger-connect-card') return 'messenger';
        return 'messenger';
    });
    const [showManualFb, setShowManualFb] = useState(!fbOauthOn);
    const [showSharedMeta, setShowSharedMeta] = useState(!hasSharedMeta);

    useEffect(() => {
        if (highlightTarget === 'seller-messenger-connect-card') setSelectedChannel('messenger');
        if (highlightTarget === 'seller-shared-meta-card') {
            setSelectedChannel('whatsapp');
            setShowSharedMeta(true);
        }
    }, [highlightTarget]);

    const CHANNELS = [
        {
            id: 'messenger',
            name: 'Facebook Messenger',
            sub: fbConnected
                ? (data?.messenger_oauth?.connection?.display_name || data?.facebook?.display_name || t('Page active'))
                : t('1-click Facebook Page connect'),
            badge: 'M',
            accent: '#1877F2',
            soft: 'rgba(24, 119, 242, 0.12)',
            connected: fbConnected,
            statusLabel: fbConnected ? t('Connected') : t('Setup needed'),
        },
        {
            id: 'whatsapp',
            name: 'WhatsApp Cloud API',
            sub: waConnected
                ? (whatsappDirect?.account?.display_phone_number || data?.whatsapp?.phone_number || t('Number active'))
                : t('Own Meta App & WABA'),
            badge: 'W',
            accent: '#16A34A',
            soft: 'rgba(22, 163, 74, 0.12)',
            connected: waConnected,
            statusLabel: waConnected ? t('Connected') : t('Guided setup'),
        },
        {
            id: 'tiktok',
            name: 'TikTok',
            sub: ttConnected
                ? (data?.tiktok?.connection?.username
                    ? `@${data.tiktok.connection.username}`
                    : (data?.tiktok?.connection?.display_name || t('Business account active')))
                : t('DM & comments'),
            badge: 'T',
            accent: 'var(--sx-fg)',
            soft: 'var(--sx-muted)',
            connected: ttConnected,
            statusLabel: ttConnected ? t('Connected') : t('Optional'),
        },
        {
            id: 'instagram',
            name: 'Instagram',
            sub: t('DM & story replies'),
            badge: 'I',
            accent: '#E1306C',
            soft: 'rgba(225, 48, 108, 0.12)',
            connected: false,
            statusLabel: t('Coming soon'),
        },
    ];

    return (
        <div className="sx-stack">
            {/* Step 1: Crisp 4-Channel Selector Cards — pick ONE channel to manage below */}
            <div className="sx-channel-dock" role="tablist" aria-label={t('Select messaging channel')}>
                {CHANNELS.map((ch) => {
                    const active = selectedChannel === ch.id;
                    return (
                        <button
                            key={ch.id}
                            type="button"
                            role="tab"
                            aria-selected={active}
                            className={`sx-channel-card ${active ? 'is-selected' : ''}`}
                            onClick={() => setSelectedChannel(ch.id)}
                        >
                            <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 8 }}>
                                <span
                                    className="sx-brand-tag"
                                    style={{ background: ch.soft, color: ch.accent, borderColor: `${ch.accent}33`, width: 28, height: 28, padding: 0, fontSize: 13 }}
                                >
                                    {ch.badge}
                                </span>
                                <span className={`sx-pill ${ch.connected ? 'is-ok' : ch.id === 'instagram' ? 'is-muted' : 'is-warn'}`}>
                                    {ch.connected && <CheckCircle2 size={11} aria-hidden="true" />}
                                    <span>{ch.statusLabel}</span>
                                </span>
                            </div>
                            <div>
                                <div className="sx-subcard-title">{ch.name}</div>
                                <div className="sx-subcard-meta" style={{ overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>
                                    {ch.sub}
                                </div>
                            </div>
                        </button>
                    );
                })}
            </div>

            {/* Step 2: Dedicated Single-Channel Workspace (zero cross-channel confusion) */}
            {selectedChannel === 'messenger' && (
                <div className="sx-channel-stage">
                    <div className="sx-channel-stage-head">
                        <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
                            <span className="sx-step-badge">1</span>
                            <div>
                                <div className="sx-subcard-title">{t('Facebook Messenger Setup')}</div>
                                <div className="sx-subcard-meta">
                                    {t('Connect your Facebook Page to receive inbox messages and enable AI auto-reply.')}
                                </div>
                            </div>
                        </div>
                        <Link href="/help/facebook-setup" className="btn">
                            <span>{t('Facebook Setup Guide')}</span>
                            <ArrowUpRight size={13} aria-hidden="true" />
                        </Link>
                    </div>

                    <ZernioMessengerCard
                        messengerOauth={data?.messenger_oauth}
                        readOnly={readOnly}
                        highlighted={highlightTarget === 'seller-messenger-connect-card'}
                    />

                    {/* Single deduplicated Advanced Manual Facebook / Meta App Disclosure (Q6-003) */}
                    <div id="seller-manual-facebook-wrap" className="setx-disclosure" style={{ scrollMarginTop: 88 }}>
                        <button
                            type="button"
                            className="setx-disclosure-btn"
                            aria-expanded={showManualFb}
                            onClick={() => setShowManualFb((v) => !v)}
                        >
                            <span>
                                <b>{t('Advanced: Connect Facebook Page Manually (Own Meta App)')}</b>
                                <span className="sm mut" style={{ display: 'block' }}>
                                    {t('Only needed if you are not using the 1-click connect button above and want to paste your own Meta Page Access Token.')}
                                </span>
                            </span>
                            <ChevronDown
                                size={17}
                                aria-hidden="true"
                                style={{ transform: showManualFb ? 'rotate(180deg)' : 'none', transition: 'transform 0.16s ease', flexShrink: 0 }}
                            />
                        </button>
                        {showManualFb && (
                            <div className="sx-stack" style={{ marginTop: 12 }}>
                                <SharedMetaAppCard
                                    sharedMetaApp={sharedMetaApp}
                                    readOnly={readOnly}
                                    highlighted={highlightTarget === 'seller-shared-meta-card'}
                                />
                                <FacebookChannelCard conn={data?.facebook} webhook={data?.webhook} readOnly={readOnly} />
                            </div>
                        )}
                    </div>
                </div>
            )}

            {selectedChannel === 'whatsapp' && (
                <div id="seller-whatsapp-wrap" className="sx-channel-stage" style={{ scrollMarginTop: 88 }}>
                    <div className="sx-channel-stage-head">
                        <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
                            <span className="sx-step-badge">W</span>
                            <div>
                                <div className="sx-subcard-title">{t('WhatsApp Cloud API (Direct) Workspace')}</div>
                                <div className="sx-subcard-meta">
                                    {t('Follow Steps 1 to 3 in order: Meta App Credentials -> WhatsApp Number & Diagnostics -> Message Templates.')}
                                </div>
                            </div>
                        </div>
                        <Link href="/help/whatsapp-setup" className="btn">
                            <span>{t('WhatsApp Setup Guide')}</span>
                            <ArrowUpRight size={13} aria-hidden="true" />
                        </Link>
                    </div>

                    {/* Step 1: Shared Meta App Credentials (cleanly collapsible once saved) */}
                    <div className="setx-disclosure">
                        <button
                            type="button"
                            className="setx-disclosure-btn"
                            aria-expanded={showSharedMeta}
                            onClick={() => setShowSharedMeta((v) => !v)}
                        >
                            <span style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
                                <span className="sx-step-badge">1</span>
                                <span>
                                    <b>{t('Step 1: Meta App ID & App Secret')}</b>
                                    <span className="sm mut" style={{ display: 'block' }}>
                                        {hasSharedMeta
                                            ? `${t('Saved')} (App ID: ${sharedMetaApp.app_id}) - ${t('click to edit')}`
                                            : t('Required once for webhook signature verification')}
                                    </span>
                                </span>
                            </span>
                            <span style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                                {hasSharedMeta && <span className="sx-pill is-ok">{t('Saved')}</span>}
                                <ChevronDown
                                    size={17}
                                    aria-hidden="true"
                                    style={{ transform: showSharedMeta ? 'rotate(180deg)' : 'none', transition: 'transform 0.16s ease' }}
                                />
                            </span>
                        </button>
                        {showSharedMeta && (
                            <div style={{ marginTop: 12 }}>
                                <SharedMetaAppCard
                                    sharedMetaApp={sharedMetaApp}
                                    readOnly={readOnly}
                                    highlighted={highlightTarget === 'seller-shared-meta-card'}
                                />
                            </div>
                        )}
                    </div>

                    {/* Step 2: WhatsApp Account, Webhook & 5-Check Diagnostics */}
                    <div>
                        <div className="sx-section-label" style={{ marginBottom: 8 }}>
                            <span className="sx-step-badge">2</span>
                            <span>{t('Step 2: Phone Number, WABA Token, Webhook & 5-Check Diagnostics')}</span>
                        </div>
                        {whatsappDirect?.enabled ? (
                            <WhatsAppConnectCard whatsappDirect={whatsappDirect} />
                        ) : (
                            <SellerChannelCard
                                channel="whatsapp"
                                title="WhatsApp - your shop"
                                intro="Customers who message your WhatsApp number appear in your Inbox, and replies go out from here."
                                conn={data?.whatsapp}
                                readOnly={readOnly}
                                fields={[
                                    { key: 'external_id', label: 'Phone Number ID' },
                                    { key: 'parent_external_id', label: 'WhatsApp Business Account ID' },
                                    { key: 'phone_number', label: 'Phone number' },
                                    { key: 'token', label: 'Permanent Access Token', password: true },
                                ]}
                            />
                        )}
                    </div>

                    {/* Step 3: WhatsApp Message Templates */}
                    {whatsappDirect?.enabled && whatsappDirect?.account && (
                        <div>
                            <div className="sx-section-label" style={{ marginBottom: 8 }}>
                                <span className="sx-step-badge">3</span>
                                <span>{t('Step 3: Utility Message Templates (Order Updates)')}</span>
                            </div>
                            <WhatsAppTemplatesPanel whatsappDirect={whatsappDirect} />
                        </div>
                    )}
                </div>
            )}

            {selectedChannel === 'tiktok' && (
                <div id="seller-tiktok-wrap" className="sx-channel-stage" style={{ scrollMarginTop: 88 }}>
                    <div className="sx-channel-stage-head">
                        <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
                            <span className="sx-step-badge">T</span>
                            <div>
                                <div className="sx-subcard-title">{t('TikTok Business Messaging')}</div>
                                <div className="sx-subcard-meta">
                                    {t('Connect your verified TikTok Business Account for DM and comment automation.')}
                                </div>
                            </div>
                        </div>
                        <Link href="/help/tiktok-setup" className="btn">
                            <span>{t('TikTok Setup Guide')}</span>
                            <ArrowUpRight size={13} aria-hidden="true" />
                        </Link>
                    </div>
                    {(data?.tiktok?.enabled || data?.tiktok?.connection || data?.tiktok?.connect_enabled) ? (
                        <TikTokChannelCard tiktok={data?.tiktok} readOnly={readOnly} />
                    ) : (
                        <div className="sx-empty-box">
                            <MessageSquare size={22} aria-hidden="true" />
                            <div style={{ fontWeight: 600, color: 'var(--sx-fg)' }}>{t('TikTok Business Messaging')}</div>
                            <div className="sm mut">
                                {t('TikTok integration is not enabled for your shop yet. Contact support or Platform Admin to activate TikTok messaging.')}
                            </div>
                        </div>
                    )}
                </div>
            )}

            {selectedChannel === 'instagram' && (
                <div id="seller-instagram-wrap" className="sx-channel-stage" style={{ scrollMarginTop: 88 }}>
                    <div className="sx-empty-box">
                        <MessageSquare size={22} aria-hidden="true" />
                        <div style={{ fontWeight: 600, color: 'var(--sx-fg)' }}>{t('Instagram DM & Comments')}</div>
                        <div className="sm mut">
                            {t('Instagram connection is not available yet. Once enabled, you will connect your Instagram Business Account here.')}
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}

function Calls({ tab, m2, onGo }) {
    if (tab === 'templates') {
        return (
            <>
                <TemplatesStudio m2={m2} />
                <div className="card setx-card" style={{ marginTop: 14 }}>
                    <div className="setx-inline-callout" style={{ marginTop: 0 }}>
                        <span>{t('SMS Gateway, Prepaid Balance and Test SMS live under Connect Accounts > SMS and OTP.')}</span>
                        <button type="button" className="btn" onClick={() => onGo && onGo('api', 'sms')}>
                            <span>{t('Open SMS & OTP')}</span>
                            <ArrowUpRight size={14} aria-hidden="true" />
                        </button>
                    </div>
                </div>
            </>
        );
    }
    if (tab === 'pbx') {
        return <PbxAutoCallPanel />;
    }
    return <SourcesForm m2={m2} />;
}

function SourcesForm({ m2 }) {
    const [rows, setRows] = useState(m2?.sources || []);
    useEffect(() => { setRows(m2?.sources || []); }, [m2?.sources]);
    const [newLabel, setNewLabel] = useState('');
    const save = () => router.post('/settings/sources', { sources: rows.map((r) => ({ id: r.id, label: r.label, is_visible: !!r.is_visible })) }, { preserveScroll: true });
    const add = () => { if (newLabel.trim()) router.post('/settings/sources/add', { label: newLabel.trim() }, { preserveScroll: true, onSuccess: () => setNewLabel('') }); };
    const remove = async (r) => { if (await confirmDialog(`${t('Delete source')} ${r.label}?`)) router.delete(`/settings/sources/${r.id}`, { preserveScroll: true }); };
    return (
        <div className="card setx-card">
            <h3>{t('Order Sources')}</h3>
            <div className="card-sub">{t('Which places orders may enter from - hidden sources do not appear on the New Order form')}</div>
            {rows.map((r, i) => (
                <div className="conn-row" key={r.id}>
                    <div style={{ flex: 1 }}>
                        <input
                            className="inp"
                            style={{ maxWidth: 260 }}
                            value={r.label}
                            onChange={(e) => setRows(rows.map((x, j) => j === i ? { ...x, label: e.target.value } : x))}
                        />
                        <div className="sm mut" style={{ marginTop: 4 }}>
                            {r.code} · {toLocaleDigits(r.order_count ?? 0)} {t('orders')}
                            {r.is_system && <span className="chip chip-grey" style={{ marginLeft: 6 }}>{t('System type')}</span>}
                        </div>
                        <div className="sm mut">{r.is_visible ? t('Shown on New Order form') : t('Hidden from New Order form')}</div>
                    </div>
                    {!r.is_system && <button type="button" className="btn" onClick={() => remove(r)}>{t('Delete')}</button>}
                    <button
                        type="button"
                        className={`switch ${r.is_visible ? 'on' : ''}`}
                        aria-label="toggle source"
                        onClick={() => setRows(rows.map((x, j) => j === i ? { ...x, is_visible: !x.is_visible } : x))}
                    />
                </div>
            ))}
            <div className="conn-row">
                <input
                    className="inp"
                    style={{ maxWidth: 260 }}
                    value={newLabel}
                    placeholder={t('New source name, e.g. Daraz')}
                    onChange={(e) => setNewLabel(e.target.value)}
                    onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); add(); } }}
                />
                <button type="button" className="btn pri" onClick={add}>{t('Add Source')}</button>
            </div>
            <div className="sm mut">{t('A source that already has orders cannot be deleted - hide it with the switch instead.')}</div>
            <div className="flex mt16">
                <button type="button" className="btn" onClick={() => router.post('/settings/sources/reset', {}, { preserveScroll: true })}>{t('Reset to Default')}</button>
                <span className="spacer" />
                <button type="button" className="btn pri" onClick={save}>{t('Save Changes')}</button>
            </div>
        </div>
    );
}

function DeletionLogs({ m2 }) {
    const [q, setQ] = useState('');
    const [by, setBy] = useState('');
    const [from, setFrom] = useState('');
    const [to, setTo] = useState('');
    const logs = m2?.deletionLogs || [];
    const people = [...new Set(logs.map((l) => l.by).filter(Boolean))];
    const shown = logs.filter((l) =>
        (!q || `${l.ref} ${l.reason || ''} ${l.by || ''}`.toLowerCase().includes(q.toLowerCase()))
        && (!by || l.by === by)
        && (!from || (l.date && l.date >= from))
        && (!to || (l.date && l.date <= to)));
    const restore = async (l) => { if (await confirmDialog(`${t('Restore order')} ${l.ref}?`)) router.post(`/settings/deletion-logs/${l.id}/restore`, {}, { preserveScroll: true }); };
    return (
        <div className="card setx-card mb12">
            <h3>{t('Deletion Logs')}</h3>
            <div className="card-sub">{t('Deleted orders can be restored from here - the order comes back exactly as it was')}</div>
            <div className="flex" style={{ gap: 8, flexWrap: 'wrap', marginBottom: 12 }}>
                <input className="inp" style={{ maxWidth: 240 }} placeholder={t('Search invoice, reason, person')} value={q} onChange={(e) => setQ(e.target.value)} />
                <select className="inp" style={{ maxWidth: 200 }} value={by} onChange={(e) => setBy(e.target.value)}>
                    <option value="">{t('Deleted by: everyone')}</option>
                    {people.map((person) => <option key={person} value={person}>{person}</option>)}
                </select>
                <input className="inp" type="date" style={{ maxWidth: 170 }} value={from} onChange={(e) => setFrom(e.target.value)} aria-label={t('From date')} />
                <input className="inp" type="date" style={{ maxWidth: 170 }} value={to} onChange={(e) => setTo(e.target.value)} aria-label={t('To date')} />
            </div>
            <div style={{ overflowX: 'auto' }}>
                <table className="tbl">
                    <thead><tr><th>{t('Item')}</th><th>{t('Deleted By')}</th><th>{t('Reason')}</th><th>{t('When')}</th><th></th></tr></thead>
                    <tbody>
                        {shown.map((l) => (
                            <tr key={l.id}>
                                <td>{t(l.type || 'Order')} {l.ref}</td>
                                <td>{l.by}</td>
                                <td>{l.reason}</td>
                                <td>{l.when}</td>
                                <td>
                                    {l.restored ? <span className="pill green">{t('Restored')}</span>
                                        : l.restorable ? <button type="button" className="btn" onClick={() => restore(l)}>{t('Restore')}</button>
                                        : <span className="sm mut">{t('View only')}</span>}
                                </td>
                            </tr>
                        ))}
                        {shown.length === 0 && <tr><td colSpan="5" className="mut">{logs.length === 0 ? t('Nothing has been deleted yet') : t('No deletion matches this search')}</td></tr>}
                    </tbody>
                </table>
            </div>
        </div>
    );
}

function AdvancedSections({ m2, autoApprove, orderArchive }) {
    const [adv, setAdv] = useSyncedState(m2?.advanced || { invoice_show_sku: true, default_source: '', auto_call_enabled: false });
    const [aa, setAa] = useSyncedState(autoApprove || { enabled: true, threshold: 60 });
    const [oa, setOa] = useSyncedState(orderArchive || { enabled: true, days: 30 });
    const visibleSources = (m2?.sources || []).filter((s) => s.is_visible);
    return (
        <>
            <div className="card setx-card mb12">
                <h3>{t('Order Creation & Invoice')}</h3>
                <div className="card-sub">{t('Defaults the New Order form and the printed invoice start with')}</div>
                <div className="conn-row">
                    <div style={{ flex: 1 }}><div className="b">{t('Default Order Source')}</div><div className="sm mut">{t('Pre-selected on the New Order form - staff can still change it')}</div></div>
                    <select className="inp" style={{ maxWidth: 240 }} value={adv.default_source || ''} onChange={(e) => setAdv({ ...adv, default_source: e.target.value })}>
                        <option value="">{t('None - staff must choose')}</option>
                        {visibleSources.map((s) => <option key={s.code} value={s.code}>{s.label}</option>)}
                    </select>
                </div>
                <div className="conn-row">
                    <div style={{ flex: 1 }}><div className="b">{t('Show SKU on Invoice')}</div><div className="sm mut">{t('The printed invoice shows each product SKU next to its name')}</div></div>
                    <button type="button" className={`switch ${adv.invoice_show_sku ? 'on' : ''}`} aria-label="Show SKU on Invoice" onClick={() => setAdv({ ...adv, invoice_show_sku: !adv.invoice_show_sku })} />
                </div>
                <div className="flex mt16"><span className="spacer" /><button type="button" className="btn pri" onClick={() => router.post('/settings/advanced', { invoice_show_sku: !!adv.invoice_show_sku, default_source: adv.default_source || '' }, { preserveScroll: true })}>{t('Save Changes')}</button></div>
            </div>

            <div className="card setx-card mb12">
                <h3>{t('Auto Call & Courier Automation')}</h3>
                <div className="card-sub">{t('Automatic confirmation calls and courier auto-approve for this shop')}</div>
                <div className="conn-row">
                    <div style={{ flex: 1 }}><div className="b">{t('Auto Confirmation Call')}</div><div className="sm mut">{t('New orders get an automatic press-1 / press-2 confirmation call. Key actions and the announcement are set in Call Center.')}</div></div>
                    <button type="button" className={`switch ${adv.auto_call_enabled ? 'on' : ''}`} aria-label="Auto Confirmation Call"
                        onClick={() => { const next = !adv.auto_call_enabled; setAdv({ ...adv, auto_call_enabled: next }); router.post('/call-center/auto/toggle', { enabled: next }, { preserveScroll: true }); }} />
                </div>
                <div className="conn-row">
                    <div style={{ flex: 1 }}><div className="b">{t('Courier Auto-Approve')}</div><div className="sm mut">{t('Orders from customers with a good delivery history approve themselves')}</div></div>
                    <input className="inp" type="number" min="1" max="100" style={{ maxWidth: 90 }} value={aa.threshold}
                        onChange={(e) => setAa({ ...aa, threshold: e.target.value })} aria-label={t('Minimum success rate %')} />
                    <span className="sm mut">% {t('success')}</span>
                    <button type="button" className={`switch ${aa.enabled ? 'on' : ''}`} aria-label="Courier Auto-Approve" onClick={() => setAa({ ...aa, enabled: !aa.enabled })} />
                </div>
                <div className="flex mt16"><span className="spacer" /><button type="button" className="btn pri" onClick={() => router.post('/settings/auto-approve', { auto_approve_enabled: !!aa.enabled, auto_approve_threshold: Number(aa.threshold) || 60 }, { preserveScroll: true })}>{t('Save Changes')}</button></div>
            </div>

            <div className="card setx-card mb12">
                <h3>{t('Order Archive')}</h3>
                <div className="card-sub">{t('Delivered orders move out of the order list after this many days. Nothing is deleted - money, reports and success rate stay exactly the same, and archived orders are under the Archived tab.')}</div>
                <div className="conn-row">
                    <div style={{ flex: 1 }}><div className="b">{t('Auto-archive delivered orders')}</div><div className="sm mut">{t('Counted from the delivery date')}</div></div>
                    <input className="inp" type="number" min="1" max="3650" style={{ maxWidth: 90 }} value={oa.days}
                        onChange={(e) => setOa({ ...oa, days: e.target.value })} aria-label={t('Archive after days')} />
                    <span className="sm mut">{t('days')}</span>
                    <button type="button" className={`switch ${oa.enabled ? 'on' : ''}`} aria-label="Auto-archive delivered orders" onClick={() => setOa({ ...oa, enabled: !oa.enabled })} />
                </div>
                <div className="flex mt16"><span className="spacer" /><button type="button" className="btn pri" onClick={() => router.post('/settings/order-archive', { auto_archive_enabled: !!oa.enabled, auto_archive_days: Number(oa.days) || 30 }, { preserveScroll: true })}>{t('Save Changes')}</button></div>
            </div>

            <div className="card setx-card mb12">
                <h3>{t('Maintenance')}</h3>
                <div className="card-sub">{t('Safe housekeeping actions for this shop - nothing here deletes orders or products')}</div>
                <div className="conn-row">
                    <div style={{ flex: 1 }}><div className="b">{t('Clear Cache')}</div><div className="sm mut">{t("Drops this shop's cached settings and summary figures so every screen re-reads fresh values")}</div></div>
                    <button type="button" className="btn" onClick={() => router.post('/settings/cache-clear', {}, { preserveScroll: true })}>{t('Clear Cache')}</button>
                </div>
                <div className="conn-row">
                    <div style={{ flex: 1 }}><div className="b">{t('Rebuild Branch Stock')}</div><div className="sm mut">{t('Re-derives branch stock figures from product stock')}</div></div>
                    <button type="button" className="btn" onClick={() => router.post('/settings/maintenance/rederive-stock', {}, { preserveScroll: true })}>{t('Rebuild')}</button>
                </div>
            </div>
        </>
    );
}

function Security({ tab, totpEnabled, totpEnrolled, m2, devices = null, hasShop = true, isPlatform = false, viewing = false, autoApprove = null, orderArchive = null }) {
    const scope = resolveSettingsScope({ isPlatform, viewing, hasShop });
    if (tab === 'records') {
        return (
            <>
                <DeletionLogs m2={m2} />
                <div className="card setx-card">
                    <h3>{t('Settings Change History')}</h3>
                    <div className="card-sub">{t('Who changed which setting, and when - record only, no rollback (v1)')}</div>
                    <div style={{ overflowX: 'auto' }}>
                        <table className="tbl">
                            <thead><tr><th>{t('Setting')}</th><th>{t('Change')}</th><th>{t('By')}</th><th>{t('When')}</th></tr></thead>
                            <tbody>
                                {(m2?.changeHistory || []).map((c, i) => <tr key={i}><td>{c.key}</td><td>{c.old} → {c.new}</td><td>{c.by}</td><td>{c.when}</td></tr>)}
                                {(m2?.changeHistory || []).length === 0 && <tr><td colSpan="4" className="mut">{t('No setting has been changed yet')}</td></tr>}
                            </tbody>
                        </table>
                    </div>
                </div>
            </>
        );
    }
    if (tab === 'advanced') {
        const canToggleTotp = scope.canToggleTotp;
        const toggleTotp = () => { if (canToggleTotp) router.post('/settings/totp', { enabled: !totpEnabled }, { preserveScroll: true }); };
        return (
            <>
                <div className="card setx-card mb12">
                    <h3>{t('Advanced Settings')}</h3>
                    <div className="card-sub">{t('Change with care - these affect the whole account')}</div>
                    <div className="conn-row">
                        <div style={{ flex: 1 }}>
                            <div className="b">{t('Two-Factor Login (TOTP)')}</div>
                            <div className="sm mut">
                                {totpEnabled
                                    ? (totpEnrolled ? t('On - your account asks for an authenticator code at every login') : t('On - set up your authenticator to finish turning it on for your account'))
                                    : t('When on, every login also needs a 6-digit code from Google Authenticator')}
                            </div>
                            {canToggleTotp
                                ? <div className="sm mut">{t('This switch applies to every login on the platform.')}</div>
                                : (!isPlatform && <div className="sm mut">{t('Set by the platform - only the platform admin can change this')}</div>)}
                        </div>
                        {totpEnabled && !totpEnrolled && <Link href="/totp/setup" className="btn pri">{t('Set up authenticator')}</Link>}
                        <button type="button" className={`switch ${totpEnabled ? 'on' : ''}`} onClick={toggleTotp} disabled={!canToggleTotp} aria-label="toggle two-factor login" style={!canToggleTotp ? { opacity: .5, cursor: 'not-allowed' } : undefined} />
                    </div>
                    {hasShop && (
                        <>
                            <div className="conn-row">
                                <div style={{ flex: 1 }}>
                                    <div className="b">{t('Require Device Approval')}</div>
                                    <div className="sm mut">{t('A new device cannot enter until an admin approves it')}</div>
                                    {!devices?.can_manage && <div className="sm mut">{t('Only the shop owner can change this')}</div>}
                                </div>
                                <button type="button" className={`switch ${devices?.require_device_approval ? 'on' : ''}`} disabled={!devices?.can_manage} onClick={() => router.post('/settings/devices/toggle', { enabled: !devices?.require_device_approval }, { preserveScroll: true })} aria-label="toggle require device approval" style={!devices?.can_manage ? { opacity: .5, cursor: 'not-allowed' } : undefined} />
                            </div>
                            <div className="conn-row">
                                <div style={{ flex: 1 }}>
                                    <div className="b" style={{ color: 'var(--bad)' }}>{t('Reset Shop Data')}</div>
                                    <div className="sm mut">{t('Every order and product will be deleted - this cannot be undone')}</div>
                                    <div className="sm mut">{t('Module is not developed yet')}</div>
                                </div>
                                <button type="button" className="btn" disabled style={{ color: 'var(--bad)', borderColor: '#f0caca', opacity: .5, cursor: 'not-allowed' }}>{t('Reset')}</button>
                            </div>
                        </>
                    )}
                </div>
                {hasShop ? <><AdvancedSections m2={m2} autoApprove={autoApprove} orderArchive={orderArchive} /><OrderTogglesForm m2={m2} /><InventorySettingsForm m2={m2} /><FinanceSettingsForm m2={m2} /></> : <ShopScopeNotice />}
            </>
        );
    }
    if (!hasShop) return <ShopScopeNotice />;
    if (!devices?.can_manage) {
        return (
            <div className="card setx-card">
                <h3>{t('Device Approvals')}</h3>
                <div className="card-sub">{t('Only the shop owner can approve devices.')}</div>
            </div>
        );
    }
    const deviceRow = (d, actions) => (
        <div className="conn-row" key={d.id}>
            <div style={{ flex: 1, minWidth: 0 }}>
                <div className="b">{d.user_name} <span className="sm mut">{d.user_email}</span></div>
                <div className="sm mut" style={{ wordBreak: 'break-all' }}>{d.user_agent || t('Unknown device')}</div>
                <div className="sm mut">{t('IP')}: {d.ip || '-'} · {t('Last seen')}: {d.last_seen_at || '-'} · {t('First seen')}: {d.first_seen_at || '-'}</div>
                {d.approved_by && <div className="sm mut">{t('Approved by')} {d.approved_by}{d.approved_at ? ` · ${d.approved_at}` : ''}</div>}
            </div>
            {actions}
        </div>
    );
    const act = (d, action) => router.post(`/settings/devices/${d.id}/${action}`, {}, { preserveScroll: true });
    return (
        <>
            <div className="card setx-card mb12">
                <div className="conn-row" style={{ paddingTop: 0 }}>
                    <div style={{ flex: 1 }}>
                        <div className="b">{t('Require Device Approval')}</div>
                        <div className="sm mut">
                            {devices.require_device_approval
                                ? t('Device approval is on - a new device cannot sign in until you approve it below')
                                : t('When on, any new browser or phone must be approved by the shop owner before signing in')}
                        </div>
                    </div>
                    <button
                        type="button"
                        className={`switch ${devices.require_device_approval ? 'on' : ''}`}
                        onClick={() => router.post('/settings/devices/toggle', { enabled: !devices.require_device_approval }, { preserveScroll: true })}
                        aria-label="toggle require device approval"
                    />
                </div>
                <h4 style={{ margin: '14px 0 4px' }}>{t('Pending')} ({devices.pending.length})</h4>
                {devices.pending.length === 0 && <div className="sm mut">{t('No pending device requests')}</div>}
                {devices.pending.map((d) => deviceRow(d, (
                    <div className="flex" style={{ gap: 8 }}>
                        <button type="button" className="btn pri" onClick={() => act(d, 'approve')}>{t('Approve')}</button>
                        <button type="button" className="btn" style={{ color: 'var(--bad)' }} onClick={() => act(d, 'reject')}>{t('Reject')}</button>
                    </div>
                )))}
            </div>
            <div className="card setx-card mb12">
                <h3>{t('Approved devices')} ({devices.approved.length})</h3>
                {devices.approved.length === 0 && <div className="sm mut">{t('No approved devices yet')}</div>}
                {devices.approved.map((d) => deviceRow(d, (
                    <button type="button" className="btn" style={{ color: 'var(--bad)' }} onClick={async () => { if (await confirmDialog(t('Revoke this device? It will not be able to sign in while device approval is on.'))) act(d, 'revoke'); }}>{t('Revoke')}</button>
                )))}
            </div>
            {devices.rejected.length > 0 && (
                <div className="card setx-card">
                    <h3>{t('Rejected devices')} ({devices.rejected.length})</h3>
                    {devices.rejected.map((d) => deviceRow(d, (
                        <button type="button" className="btn pri" onClick={() => act(d, 'approve')}>{t('Approve')}</button>
                    )))}
                </div>
            )}
        </>
    );
}

function FinanceSettingsForm({ m2 }) {
    const [fin, setFin] = useSyncedState(m2?.finance);
    if (!fin) return null;
    return (
        <div className="card setx-card">
            <h3>{t('Finance')}</h3>
            <div className="card-sub">{t('How the Finance module behaves for this shop')}</div>
            <div className="conn-row">
                <div style={{ flex: 1 }}><div className="b">{t('Daily Closing')}</div><div className="sm mut">{t('Match the cash in hand against the books every day; a mismatch raises a Work Inbox task')}</div></div>
                <button type="button" className={`switch ${fin.daily_closing ? 'on' : ''}`} aria-label="Daily Closing" onClick={() => setFin({ ...fin, daily_closing: !fin.daily_closing })} />
            </div>
            <div className="conn-row">
                <div style={{ flex: 1 }}><div className="b">{t('Advance Money Goes To')}</div><div className="sm mut">{t('When a customer pays an order advance (bKash/Nagad), the money lands in this account')}</div></div>
                <select className="inp" style={{ maxWidth: 240 }} value={fin.advance_account_id || ''} onChange={(e) => setFin({ ...fin, advance_account_id: Number(e.target.value) || 0 })}>
                    <option value="">{t('First mobile account')}</option>
                    {(fin.accounts || []).map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
                </select>
            </div>
            <div className="flex mt16"><span className="spacer" /><button type="button" className="btn pri" onClick={() => router.post('/settings/finance', { daily_closing: !!fin.daily_closing, advance_account_id: fin.advance_account_id || 0 }, { preserveScroll: true })}>{t('Save Changes')}</button></div>
        </div>
    );
}

function InventorySettingsForm({ m2 }) {
    const [inv, setInv] = useSyncedState(m2?.inventory || { branch_stock_enabled: false, warehouse_cartons: false, stock_management_disabled: false, valuation: 'average_cost' });
    const rows = [
        ['branch_stock_enabled', 'Multi Warehouse / Branch Stock', 'Each branch keeps its own stock count; transfers move stock between branches'],
        ['warehouse_cartons', 'Warehouse Cartons', 'Transfers also record how many cartons move'],
        ['stock_management_disabled', 'Disable Stock Management', 'Orders flow without reserving or deducting stock'],
    ];
    return (
        <div className="card setx-card">
            <h3>{t('Inventory')}</h3>
            <div className="card-sub">{t('How stock is kept across the shop')}</div>
            {rows.map(([key, label, desc]) => (
                <div className="conn-row" key={key}>
                    <div style={{ flex: 1 }}><div className="b">{t(label)}</div><div className="sm mut">{t(desc)}</div></div>
                    <button type="button" className={`switch ${inv[key] ? 'on' : ''}`} aria-label={label} onClick={() => setInv({ ...inv, [key]: !inv[key] })} />
                </div>
            ))}
            <div className="conn-row">
                <div style={{ flex: 1 }}><div className="b">{t('Stock Valuation')}</div><div className="sm mut">{t('How the Stock Ledger values your stock')}</div></div>
                <select className="inp" style={{ maxWidth: 240 }} value={inv.valuation} onChange={(e) => setInv({ ...inv, valuation: e.target.value })}>
                    <option value="average_cost">{t('Product Average Cost')}</option>
                </select>
            </div>
            <div className="flex mt16"><span className="spacer" /><button type="button" className="btn pri" onClick={() => router.post('/settings/inventory', inv, { preserveScroll: true })}>{t('Save Changes')}</button></div>
        </div>
    );
}

function OrderTogglesForm({ m2 }) {
    const [tg, setTg] = useSyncedState(m2?.toggles || {});
    const rows = [
        ['show_email', 'Show Email Field', 'The New Order form shows an email field'],
        ['show_alt_number', 'Show Alternative Number Field', 'The New Order form shows a second phone number field'],
        ['mandatory_source', 'Order Source is Mandatory', 'A new order cannot be saved without choosing its source'],
        ['mandatory_shipping_note', 'Shipping Note is Mandatory', 'A new order cannot be saved without a shipping note'],
        ['mandatory_advance_txn', 'Advance Needs a Transaction ID', 'When an advance is taken, the bKash/Nagad transaction ID must be written'],
        ['cross_sale', 'Cross Sale Suggestions', 'Related products can be offered while taking an order'],
    ];
    return (
        <div className="card setx-card">
            <h3>{t('New Order Form')}</h3>
            <div className="card-sub">{t('These switches shape the New Order form - change one and the form changes')}</div>
            {rows.map(([key, label, desc]) => (
                <div className="conn-row" key={key}>
                    <div style={{ flex: 1 }}><div className="b">{t(label)}</div><div className="sm mut">{t(desc)}</div></div>
                    <button type="button" className={`switch ${tg[key] ? 'on' : ''}`} aria-label={label} onClick={() => setTg({ ...tg, [key]: !tg[key] })} />
                </div>
            ))}
            <div className="flex mt16"><span className="spacer" /><button type="button" className="btn pri" onClick={() => router.post('/settings/order-toggles', tg, { preserveScroll: true })}>{t('Save Changes')}</button></div>
        </div>
    );
}

const pkgTk = (n) => `৳${Number(n || 0).toLocaleString('en-IN')}`;
const PACK_FEATURES = [{ key: 'call_center', label: 'PBX Call Center' }];

function PackagesSettings({ data, onGoLanding }) {
    const packs = data?.packs || [];
    const pricing0 = data?.pricing || {};
    const [editing, setEditing] = useState(null);
    const [formErr, setFormErr] = useState('');
    const addForm = useForm({ name: '', price_bdt: '', credits: '', validity_type: 'monthly', validity_days: '', features: [], custom_features: '' });
    const editForm = useForm({ name: '', price_bdt: '', credits: '', validity_type: 'monthly', validity_days: '', active: true, features: [], custom_features: '' });

    const add = (e) => {
        e.preventDefault();
        const check = validatePackInput(addForm.data);
        if (!check.ok) {
            setFormErr(check.error);
            return;
        }
        setFormErr('');
        addForm.post('/settings/packages', { preserveScroll: true, onSuccess: () => addForm.reset() });
    };

    const openEdit = (p) => {
        setEditing(p);
        editForm.setData({
            name: p.name,
            price_bdt: p.price_bdt,
            credits: p.credits,
            validity_type: p.validity_type,
            validity_days: p.validity_days ?? '',
            active: p.active,
            features: Array.isArray(p.features) ? p.features : [],
            custom_features: p.custom_features || '',
        });
    };
    const saveEdit = (e) => {
        e.preventDefault();
        editForm.patch(`/settings/packages/${editing.id}`, { preserveScroll: true, onSuccess: () => setEditing(null) });
    };
    const remove = async (p) => {
        if (await confirmDialog(`${t('Delete pack')} ${p.name}?`)) {
            router.delete(`/settings/packages/${p.id}`, { preserveScroll: true });
        }
    };

    const fields = (form) => (
        <>
            <div className="frow"><label className="fl">{t('Pack name')}</label><input className="inp" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} required /></div>
            <div className="frow"><label className="fl">{t('Price (৳)')}</label><input className="inp" type="number" min="0" value={form.data.price_bdt} onChange={(e) => form.setData('price_bdt', e.target.value)} required /></div>
            <div className="frow"><label className="fl">{t('Points (credits)')}</label><input className="inp" type="number" min="1" value={form.data.credits} onChange={(e) => form.setData('credits', e.target.value)} required /></div>
            <div className="frow">
                <label className="fl">{t('Validity')}</label>
                <select className="inp" value={form.data.validity_type} onChange={(e) => form.setData('validity_type', e.target.value)}>
                    <option value="monthly">{t('Monthly - points reset every 30 days')}</option>
                    <option value="yearly_wallet">{t('Yearly wallet - points carry for 12 months')}</option>
                    <option value="custom">{t('Custom days - points reset after chosen days')}</option>
                </select>
            </div>
            {form.data.validity_type === 'custom' && (
                <div className="frow">
                    <label className="fl">{t('Validity (days)')}</label>
                    <input
                        className="inp"
                        type="number"
                        min="1"
                        max="3650"
                        value={form.data.validity_days}
                        onChange={(e) => form.setData('validity_days', e.target.value)}
                        placeholder={t('e.g. 7, 15, 90')}
                        required
                    />
                </div>
            )}
            {Number(form.data.credits) > 0 && Number(form.data.price_bdt) >= 0 && form.data.price_bdt !== '' && (
                <div style={{ fontSize: 12.5, color: 'var(--mut)' }}>{t('Per-order rate')}: {pkgTk((Number(form.data.price_bdt) / Number(form.data.credits)).toFixed(2))} / {t('order')}</div>
            )}
            <div className="frow">
                <label className="fl">{t('Included features')}</label>
                {PACK_FEATURES.map((f) => (
                    <label key={f.key} style={{ display: 'flex', gap: 8, alignItems: 'center', fontSize: 13.5, marginTop: 4 }}>
                        <input
                            type="checkbox"
                            checked={(form.data.features || []).includes(f.key)}
                            onChange={(e) => form.setData('features', e.target.checked ? [...(form.data.features || []), f.key] : (form.data.features || []).filter((x) => x !== f.key))}
                        />
                        {t(f.label)}
                    </label>
                ))}
                <div style={{ fontSize: 12, color: 'var(--mut)', marginTop: 4 }}>{t('A feature shows for a seller only when their current pack includes it. Changing a pack here applies to new purchases. Sellers who already bought keep the features from their purchase.')}</div>
            </div>
            <div className="frow">
                <label className="fl">{t('Custom Package Features (shown on Landing Page & Pricing)')}</label>
                <textarea
                    className="inp"
                    rows={3}
                    value={form.data.custom_features || ''}
                    onChange={(e) => form.setData('custom_features', e.target.value)}
                    placeholder={t('One feature per line, e.g.:\nPriority WhatsApp onboarding\nFree store setup assistance')}
                />
                <div style={{ fontSize: 12, color: 'var(--mut)', marginTop: 4 }}>
                    {t('Each line appears automatically on the public Landing Page and Pricing cards for this pack.')}
                </div>
            </div>
        </>
    );

    return (
        <div>
            <div className="card setx-card" style={{ marginBottom: 14 }}>
                <div className="conn-row" style={{ borderBottom: 'none', padding: 0 }}>
                    <div style={{ flex: 1 }}>
                        <div className="b">{t('Active packages sync directly with your public Landing Page')}</div>
                        <div className="sm mut">
                            {t('Sellers buy points with these packs. One point is spent when an order enters. Hide a pack by setting it Off. It stops appearing to buyers and landing visitors without breaking active sellers.')}
                        </div>
                    </div>
                    {onGoLanding && (
                        <button type="button" className="btn" onClick={onGoLanding}>{t('Preview on Landing Page')}</button>
                    )}
                </div>
            </div>

            <div className="setx-pkgs-grid">
                {packs.map((p) => {
                    const labels = Array.isArray(p.feature_labels) ? p.feature_labels : [];
                    const customLines = String(p.custom_features || '').split('\n').map((l) => l.trim()).filter(Boolean);
                    return (
                        <div key={p.id} className={`card setx-card sx-subcard ${p.active ? 'is-active' : ''}`} style={{ display: 'flex', flexDirection: 'column' }}>
                            <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                                <div style={{ fontSize: 16, fontWeight: 700, color: 'var(--sx-fg)' }}>{p.name}</div>
                                <span style={{ marginLeft: 'auto' }}>
                                    {p.active ? <span className="sx-pill is-ok">{t('Active')}</span> : <span className="sx-pill is-muted">{t('Hidden')}</span>}
                                </span>
                            </div>
                            <div className="sn-num" style={{ fontSize: 28, fontWeight: 800, color: 'var(--sx-brand)', margin: '10px 0 2px', letterSpacing: '-0.02em' }}>
                                {pkgTk(p.price_bdt)}
                            </div>
                            <div style={{ fontSize: 13.5, fontWeight: 600 }}>
                                {Number(p.credits).toLocaleString('en-IN')} {t('points')} · {pkgTk(p.rate)} / {t('order')}
                            </div>
                            <div style={{ fontSize: 12, color: 'var(--sx-fg-muted)', marginTop: 3 }}>
                                {p.validity_type === 'custom'
                                    ? `${t('Custom')} - ${toLocaleDigits(p.validity_days || 30)} ${t('days')}`
                                    : p.validity_type === 'monthly'
                                        ? t('Monthly - points reset every 30 days')
                                        : t('Yearly wallet - points carry for 12 months')}
                            </div>
                            {(labels.length > 0 || customLines.length > 0) && (
                                <div style={{ display: 'flex', flexWrap: 'wrap', gap: 5, marginTop: 10 }}>
                                    {labels.map((lbl) => (
                                        <span key={lbl} className="sx-pill is-ok">{lbl}</span>
                                    ))}
                                    {customLines.slice(0, 3).map((line) => (
                                        <span key={line} className="sx-tag">{line}</span>
                                    ))}
                                    {customLines.length > 3 && <span className="sx-tag">+{customLines.length - 3}</span>}
                                </div>
                            )}
                            <div style={{ marginTop: 'auto', display: 'flex', gap: 8, alignItems: 'center', paddingTop: 14, borderTop: '1px solid var(--sx-border)' }}>
                                <span className="sx-pill is-muted">{toLocaleDigits(p.sellers)} {t('sellers')}</span>
                                <button type="button" className="btn" style={{ marginLeft: 'auto' }} onClick={() => openEdit(p)}>{t('Edit')}</button>
                                <button type="button" className="btn" style={{ color: '#dc2626' }} onClick={() => remove(p)}>{t('Delete')}</button>
                            </div>
                        </div>
                    );
                })}
            </div>

            <div className="setx-pkgs-forms">
                <div className="card setx-card">
                    <h4 style={{ fontSize: 15, marginBottom: 10 }}>{t('Add a pack')}</h4>
                    {formErr && <div className="sm" style={{ color: 'var(--bad)', marginBottom: 8 }}>{t(formErr)}</div>}
                    <form onSubmit={add}>
                        {fields(addForm)}
                        <div className="flex mt16"><span className="spacer" /><button className="btn pri" disabled={addForm.processing}>{t('Create pack')}</button></div>
                    </form>
                </div>
                <PricingSettingsForm pricing={pricing0} />
            </div>

            {editing && (
                <div className="modal-overlay" onClick={() => setEditing(null)}>
                    <div className="modal" onClick={(e) => e.stopPropagation()} style={{ maxWidth: 560, maxHeight: '88vh', overflowY: 'auto' }}>
                        <h3 style={{ fontSize: 17, marginBottom: 14 }}>{t('Edit pack')} - {editing.name}</h3>
                        <form onSubmit={saveEdit}>
                            {fields(editForm)}
                            <label style={{ display: 'flex', gap: 8, alignItems: 'center', marginTop: 10, fontSize: 13.5 }}>
                                <input type="checkbox" checked={!!editForm.data.active} onChange={(e) => editForm.setData('active', e.target.checked)} /> {t('Pack is active (sellers and visitors can see & buy it)')}
                            </label>
                            <div style={{ display: 'flex', gap: 8, marginTop: 16 }}>
                                <button type="button" className="btn" onClick={() => setEditing(null)}>{t('Cancel')}</button>
                                <button className="btn pri" disabled={editForm.processing} style={{ marginLeft: 'auto' }}>{t('Save')}</button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </div>
    );
}

function PricingSettingsForm({ pricing }) {
    const form = useForm({
        points_per_order: pricing.points_per_order ?? 1,
        onboarding_fee_bdt: pricing.onboarding_fee_bdt ?? 1000,
        onboarding_fee_enabled: pricing.onboarding_fee_enabled ?? true,
        low_balance_threshold: pricing.low_balance_threshold ?? 20,
        payment_instructions: pricing.payment_instructions ?? '',
        enforcement_enabled: pricing.enforcement_enabled ?? true,
    });
    useEffect(() => {
        form.setData({
            points_per_order: pricing.points_per_order ?? 1,
            onboarding_fee_bdt: pricing.onboarding_fee_bdt ?? 1000,
            onboarding_fee_enabled: pricing.onboarding_fee_enabled ?? true,
            low_balance_threshold: pricing.low_balance_threshold ?? 20,
            payment_instructions: pricing.payment_instructions ?? '',
            enforcement_enabled: pricing.enforcement_enabled ?? true,
        });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [pricing.points_per_order, pricing.onboarding_fee_bdt, pricing.onboarding_fee_enabled, pricing.low_balance_threshold, pricing.payment_instructions, pricing.enforcement_enabled]);
    const save = (e) => { e.preventDefault(); form.post('/settings/pricing', { preserveScroll: true }); };
    return (
        <div className="card setx-card">
            <h4 style={{ fontSize: 15, marginBottom: 4 }}>{t('Pricing settings')}</h4>
            <div style={{ fontSize: 12.5, color: 'var(--mut)', marginBottom: 10 }}>{t('These numbers drive the whole points system - change one here and it applies everywhere at once.')}</div>
            <form onSubmit={save}>
                <div className="frow"><label className="fl">{t('Points per order')}</label><input className="inp" type="number" min="1" max="100" value={form.data.points_per_order} onChange={(e) => form.setData('points_per_order', e.target.value)} required /></div>
                <div className="frow"><label className="fl">{t('Onboarding fee (৳, one-time)')}</label><input className="inp" type="number" min="0" value={form.data.onboarding_fee_bdt} onChange={(e) => form.setData('onboarding_fee_bdt', e.target.value)} required /></div>
                <div className="conn-row">
                    <div style={{ flex: 1 }}><div className="b">{t('Onboarding fee on')}</div><div className="sm mut">{t("When on, this fee is added to a new seller's first pack purchase and shown in the total on the pricing page and at checkout. When off, no fee is charged and it is not shown anywhere.")}</div></div>
                    <button type="button" className={`switch ${form.data.onboarding_fee_enabled ? 'on' : ''}`} aria-label={t('Onboarding fee on')} onClick={() => form.setData('onboarding_fee_enabled', !form.data.onboarding_fee_enabled)} />
                </div>
                <div className="frow"><label className="fl">{t('Low-balance warning at (points)')}</label><input className="inp" type="number" min="0" value={form.data.low_balance_threshold} onChange={(e) => form.setData('low_balance_threshold', e.target.value)} required /></div>
                <div className="frow"><label className="fl">{t('How to pay (shown to sellers)')}</label><textarea className="inp" rows={3} value={form.data.payment_instructions} onChange={(e) => form.setData('payment_instructions', e.target.value)} placeholder={t('e.g. Send money to bKash 01XXXXXXXXX, then tell us the transaction ID')} /></div>
                <div className="conn-row">
                    <div style={{ flex: 1 }}><div className="b">{t('Points system on')}</div><div className="sm mut">{t('When off, orders are never blocked and no points are spent. Turn off only in an emergency.')}</div></div>
                    <button type="button" className={`switch ${form.data.enforcement_enabled ? 'on' : ''}`} aria-label={t('Points system on')} onClick={() => form.setData('enforcement_enabled', !form.data.enforcement_enabled)} />
                </div>
                <div className="flex mt16"><span className="spacer" /><button className="btn pri" disabled={form.processing}>{t('Save pricing settings')}</button></div>
            </form>
        </div>
    );
}

function RegistrationVerificationForm({ registration }) {
    const form = useForm({
        verify_enabled: registration.verify_enabled ?? false,
        verify_channel: registration.verify_channel ?? 'email',
    });
    useEffect(() => {
        form.setData({
            verify_enabled: registration.verify_enabled ?? false,
            verify_channel: registration.verify_channel ?? 'email',
        });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [registration.verify_enabled, registration.verify_channel]);
    const save = (e) => { e.preventDefault(); form.post('/settings/registration', { preserveScroll: true }); };
    return (
        <div className="card setx-card">
            <h4 style={{ fontSize: 15, marginBottom: 4 }}>{t('Registration verification')}</h4>
            <div style={{ fontSize: 12.5, color: 'var(--mut)', marginBottom: 10 }}>{t('Controls the code a brand-new seller must enter right after signup, before their account opens. Sellers who already signed up are not affected.')}</div>
            <form onSubmit={save}>
                <div className="conn-row">
                    <div style={{ flex: 1 }}><div className="b">{t('Verify new sellers with a code')}</div><div className="sm mut">{t('When on, a new seller gets one 6-digit code after signup and must enter it to continue. When off, nothing is sent and signup works exactly as before.')}</div></div>
                    <button type="button" className={`switch ${form.data.verify_enabled ? 'on' : ''}`} aria-label={t('Verify new sellers with a code')} onClick={() => form.setData('verify_enabled', !form.data.verify_enabled)} />
                </div>
                <div className="frow" style={{ marginTop: 12 }}>
                    <label className="fl">{t('Send the code by')}</label>
                    <select className="inp" value={form.data.verify_channel} onChange={(e) => form.setData('verify_channel', e.target.value)} disabled={!form.data.verify_enabled}>
                        <option value="email">{t('Email only')}</option>
                        <option value="sms">{t('SMS only (to the mobile number)')}</option>
                        <option value="both">{t('Both SMS and email')}</option>
                    </select>
                </div>
                <div style={{ fontSize: 12.5, color: 'var(--mut)' }}>{t('SMS codes are sent from the platform gateway and paid by the platform - never from a seller balance.')}</div>
                <div className="flex mt16"><span className="spacer" /><button className="btn pri" disabled={form.processing}>{t('Save verification settings')}</button></div>
            </form>
        </div>
    );
}

export default function SettingsIndex({
    group: initial = 'home',
    initialTab = null,
    totpEnabled = false,
    totpEnrolled = false,
    devices = null,
    m2,
    couriers,
    autoApprove = null,
    orderArchive = null,
    ai,
    isPlatform = false,
    hasShop = true,
    callCenterAccess = null,
    packagesData = null,
    channels = null,
    myChannels = null,
    sharedMetaApp = null,
    adminSellersMenus = null,
    channelsPlatform = false,
    paymentGateway = null,
    platformPaymentGateway = null,
    home = null,
    integration = null,
    woo = null,
    pixel = null,
    adsConnections = null,
    staffRoles = null,
    platformDynamic = null,
    aiAnalytics = null,
    aiPoolData = null,
    zernio = null,
}) {
    const pageProps = usePage().props;
    const viewing = !!pageProps.viewAs;

    const scope = resolveSettingsScope({ isPlatform, viewing, hasShop });

    const groups = useMemo(() => ([
        ...GROUPS.map((grp) => (
            grp.id === 'home' && scope.mode === 'platform_admin'
                ? { ...grp, label: 'Platform Control Studio', tabs: [['overview', 'Overview'], ['branding', 'Brand & Access'], ['landing', 'Landing Page'], ['maintenance', 'Maintenance']] }
                : grp
        )),
        ...(staffRoles?.can_manage && hasShop ? [{ id: 'staff', label: 'Staff & Roles', tabs: [] }] : []),
        ...(scope.canEditPlatform ? [
            { id: 'gateway', label: 'Platform Payment Numbers', tabs: [] },
            { id: 'packages', label: 'Seller Packages & Pricing', tabs: [] },
            { id: 'platform_features', label: 'Seller Menu Access', tabs: [] },
            { id: 'platform_services', label: 'Central Fraud Checker, Couriers, SMS & Voice', tabs: [] },
            { id: 'platform_ai', label: 'AI Integration', tabs: [] },
        ] : []),
    ]), [staffRoles?.can_manage, hasShop, scope.canEditPlatform, scope.mode]);

    const normalizeRoute = (rawGid, rawTid) => {
        if (rawGid === 'api' && rawTid === 'gateway') return scope.canEditPlatform ? ['gateway', null] : ['home', null];
        if (rawGid === 'gateway' && !scope.canEditPlatform) return ['home', null];
        if (rawGid === 'api' && rawTid === 'app') return ['home', null];
        if (rawGid === 'calls' && rawTid === 'pbx') return ['pbx', null];
        if (rawGid === 'calls' && rawTid === 'sources') return ['business', 'profile'];
        if (rawGid === 'templates') return ['calls', 'templates'];
        if (rawGid === 'platform_branding') return ['home', 'branding'];
        if (rawGid === 'platform_landing') return ['home', 'landing'];
        if (rawGid === 'features') return ['home', null];
        if (rawGid === 'security' && scope.mode === 'platform_admin') return ['home', 'branding'];
        if (rawGid === 'security' && !rawTid) return ['security', 'devices'];
        return [rawGid, rawTid];
    };

    const syncUrl = (gid, tid) => {
        if (typeof window === 'undefined' || !window.history?.replaceState) return;
        const params = new URLSearchParams();
        if (gid && gid !== 'home') params.set('group', gid);
        if (tid) params.set('tab', tid);
        const qs = params.toString();
        const nextUrl = qs ? `/settings?${qs}` : '/settings';
        if (window.location.pathname + window.location.search !== nextUrl) {
            window.history.replaceState(window.history.state, '', nextUrl);
        }
    };

    const validGroup = (id) => (groups.some((x) => x.id === id) ? id : 'home');
    const [initG, initT] = normalizeRoute(initial, initialTab);
    const [group, setGroup] = useState(() => validGroup(initG));
    const g = groups.find((x) => x.id === group) || groups[0];
    const [tab, setTab] = useState(() => {
        if (initG === 'platform_services') {
            return ['fraud', 'courier', 'sms', 'voice'].includes(initT) ? initT : 'fraud';
        }
        if (initT && g.tabs.some(([id]) => id === initT)) return initT;
        return g.tabs[0]?.[0];
    });

    const pick = (rawId, rawTid = null) => {
        const [normG, normT] = normalizeRoute(rawId, rawTid);
        const id = validGroup(normG);
        setGroup(id);
        const ng = groups.find((x) => x.id === id);
        if (id === 'platform_services') {
            setTab(['fraud', 'courier', 'sms', 'voice'].includes(normT) ? normT : 'fraud');
        } else if (normT && ng?.tabs?.some(([tid]) => tid === normT)) {
            setTab(normT);
        } else if (scope.mode === 'platform_admin' && id === 'api') {
            setTab('channels');
        } else if (scope.mode === 'platform_admin' && id === 'ai') {
            setTab('ailvl');
        } else {
            setTab(ng?.tabs[0]?.[0]);
        }
    };

    useEffect(() => {
        pick(initial, initialTab);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [initial, initialTab, scope.mode]);

    const [colQ, setColQ] = useState('');
    const [cacheBusy, setCacheBusy] = useState(false);
    const [mobileDrawerOpen, setMobileDrawerOpen] = useState(false);
    const [highlightTarget, setHighlightTarget] = useState(null);
    const [navHistory, setNavHistory] = useState([]);
    const pageId = group === 'platform_services'
        ? ((tab === 'sms' || tab === 'voice') ? 'platform_services' : 'platform_fraud')
        : ((group === 'staff' || group === 'business' || group === 'security' || group === 'home' || group === 'gateway' || group === 'pbx' || group === 'api' || group.startsWith('platform_') || group === 'packages')
            ? group
            : (tab || group));

    const resolveSectionLabel = (gid, tid) => {
        if (gid === 'home' && scope.mode === 'platform_admin') {
            if (tid === 'branding') return t('Brand & Access');
            if (tid === 'landing') return t('Dynamic Landing Page');
            if (tid === 'maintenance') return t('Maintenance');
            return t('Platform Control Studio');
        }
        const grp = groups.find((x) => x.id === gid);
        return t(grp?.label || 'Settings Home');
    };

    const go = (rawGid, tid = null, targetId = null, { recordHistory = true } = {}) => {
        const [normG, normT] = normalizeRoute(rawGid, tid);
        const gid = validGroup(normG);
        const ng = groups.find((x) => x.id === gid);
        const nextTab = gid === 'platform_services'
            ? (['fraud', 'courier', 'sms', 'voice'].includes(normT) ? normT : 'fraud')
            : ((normT && ng?.tabs?.some(([id]) => id === normT)) ? normT : ng?.tabs[0]?.[0]);

        if (recordHistory && (gid !== group || (nextTab || null) !== (tab || null))) {
            setNavHistory((prev) => [
                ...prev.slice(-14),
                { gid: group, tid: tab || null, label: resolveSectionLabel(group, tab) },
            ]);
        }

        setGroup(gid);
        setTab(nextTab);
        syncUrl(gid, nextTab || null);
        setMobileDrawerOpen(false);
        if (targetId) {
            setHighlightTarget(targetId);
            setTimeout(() => {
                requestAnimationFrame(() => {
                    const el = document.getElementById(targetId);
                    if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' });
                });
            }, 120);
            setTimeout(() => {
                setHighlightTarget((cur) => (cur === targetId ? null : cur));
            }, 3500);
        } else {
            setHighlightTarget(null);
            window.scrollTo(0, 0);
        }
    };

    const showSettingsBack = group !== 'home' || (scope.mode === 'platform_admin' && Boolean(tab) && tab !== 'overview');
    const prevSettingsEntry = navHistory.length > 0 ? navHistory[navHistory.length - 1] : null;
    const defaultHomeLabel = scope.mode === 'platform_admin' ? t('Platform Control Studio') : t('Settings Home');
    const handleSettingsBack = () => {
        if (prevSettingsEntry) {
            setNavHistory((prev) => prev.slice(0, -1));
            go(prevSettingsEntry.gid, prevSettingsEntry.tid, null, { recordHistory: false });
        } else {
            go('home', scope.mode === 'platform_admin' ? 'overview' : null, null, { recordHistory: false });
        }
    };

    const railSearchIndex = useMemo(() => buildSettingsSearchIndex({ mode: scope.mode }), [scope.mode]);
    const railSearchHits = useMemo(() => searchSettingsIndex(railSearchIndex, colQ), [railSearchIndex, colQ]);

    const navSections = useMemo(() => {
        if (scope.mode === 'platform_admin') return PLATFORM_SETTINGS_PAGES;
        return SETTINGS_PAGES.map(([sec, items]) => [
            sec,
            items.filter(([id]) => (id === 'staff' ? Boolean(staffRoles?.can_manage && hasShop) : true)),
        ]).filter(([, items]) => items.length > 0);
    }, [scope.mode, staffRoles?.can_manage, hasShop]);

    const flatNavItems = useMemo(() => navSections.flatMap(([, items]) => items), [navSections]);
    const activeNavItem = flatNavItems.find(([id, , gid, tid]) => (
        id === pageId
        || (id === 'api' && group === 'api')
        || (id === 'ai' && group === 'ai')
        || (id === 'packages' && group === 'packages')
        || (gid === group && (!tid || tid === tab))
    )) || flatNavItems[0];
    const ActiveNavIcon = NAV_ICONS[activeNavItem?.[0] || group] || SettingsIcon;
    const activeDyn = platformDynamic || DEFAULT_PLATFORM_DYNAMIC;

    const renderNavList = (closeDrawerOnPick = false) => (
        <>
            <div className="setx-col-search">
                <Search size={14} className="setx-col-search-ic" aria-hidden="true" />
                <input
                    className="inp"
                    placeholder={t('Search settings')}
                    value={colQ}
                    onChange={(e) => setColQ(e.target.value)}
                />
                {colQ && (
                    <button type="button" className="setx-search-clear" aria-label={t('Clear search')} onClick={() => setColQ('')}>
                        <X size={14} aria-hidden="true" />
                    </button>
                )}
            </div>

            {colQ.trim() ? (
                <div>
                    <div className="setx-col-sec">{t('Search Results')}</div>
                    {railSearchHits.length === 0 ? (
                        <div className="sm mut" style={{ padding: '8px 10px' }}>{t('No matching settings')}</div>
                    ) : (
                        railSearchHits.map((item) => {
                            const Icon = NAV_ICONS[item.tid || item.gid] || SettingsIcon;
                            return (
                                <button
                                    key={`${item.gid}-${item.tid || 'main'}-${item.label}`}
                                    type="button"
                                    className="setx-col-item"
                                    onClick={() => { setColQ(''); go(item.gid, item.tid, item.targetId || null); if (closeDrawerOnPick) setMobileDrawerOpen(false); }}
                                >
                                    <span className="setx-col-ic"><Icon size={15} aria-hidden="true" /></span>
                                    <span style={{ flex: 1, minWidth: 0 }}>
                                        <span style={{ display: 'block' }}>{t(item.label)}</span>
                                        <span className="setx-col-sub">{t(item.groupLabel)}</span>
                                    </span>
                                    <ChevronRight className="setx-chev" size={17} aria-hidden="true" />
                                </button>
                            );
                        })
                    )}
                </div>
            ) : navSections.map(([sec, items]) => (
                <div key={sec}>
                    <div className="setx-col-sec">{t(sec)}</div>
                    {items.map(([id, label, gid, tid, sub]) => {
                        const Icon = NAV_ICONS[id] || SettingsIcon;
                        const isActive = pageId === id
                            || (id === 'api' && group === 'api')
                            || (id === 'ai' && group === 'ai')
                            || (id === 'packages' && group === 'packages')
                            || (id === 'advanced' && group === 'security');
                        return (
                            <button
                                key={id}
                                type="button"
                                className={`setx-col-item ${isActive ? 'act' : ''}`}
                                onClick={() => { go(gid, tid); if (closeDrawerOnPick) setMobileDrawerOpen(false); }}
                            >
                                <span className="setx-col-ic"><Icon size={15} aria-hidden="true" /></span>
                                <span style={{ flex: 1, minWidth: 0 }}>
                                    <span style={{ display: 'block' }}>{t(label)}</span>
                                    {sub && <span className="setx-col-sub">{t(sub)}</span>}
                                </span>
                                {id === 'api' && <span className="setx-col-badge">{toLocaleDigits(GROUPS.find((x) => x.id === 'api')?.tabs?.length || 5)}</span>}
                                <ChevronRight className="setx-chev" size={17} aria-hidden="true" />
                            </button>
                        );
                    })}
                </div>
            ))}

            <div className="setx-col-foot">
                <Link className="setx-col-item" href="/module/support" onClick={() => closeDrawerOnPick && setMobileDrawerOpen(false)}>
                    <span className="setx-col-ic"><LifeBuoy size={15} aria-hidden="true" /></span>
                    <span>{t('Help & Support')}</span>
                </Link>
            </div>
        </>
    );

    const igState = m2?.integrations || {};
    const tabLiveMap = {
        courier: Number(igState.couriers_active ?? 0) > 0,
        channels: Boolean(igState.facebook || igState.whatsapp || igState.tiktok || igState.instagram),
        website: Boolean((igState.woo && igState.woo.status === 'active') || igState.api_key),
        ads: Boolean(igState.ads_meta || igState.ads_tiktok || igState.ads_google || Number(igState.pixel_count ?? 0) > 0),
        sms: Boolean(igState.sms_has_key),
    };

    const visibleTabs = g.tabs.length > 0
        ? (scope.mode === 'platform_admin' && group === 'api'
            ? g.tabs.filter(([id]) => id === 'channels')
            : scope.mode === 'platform_admin' && group === 'ai'
                ? g.tabs.filter(([id]) => id === 'ailvl')
                : scope.mode === 'platform_admin' && group === 'security'
                    ? g.tabs.filter(([id]) => id === 'advanced')
                    : g.tabs)
        : [];

    return (
        <AppLayout>
            <Head title={t(g.label)} />
            <div className="setx-wrap">
                {/* Mobile / Tablet Sticky Quick Navigator (<=1024px) — replaces awkward double sidebar */}
                <div className="setx-m-nav" role="navigation" aria-label={t('Settings navigation')}>
                    <div className="setx-m-bar">
                        <button
                            type="button"
                            className="setx-m-trigger"
                            aria-expanded={mobileDrawerOpen}
                            onClick={() => setMobileDrawerOpen((v) => !v)}
                        >
                            <span className="setx-m-trigger-ic">
                                <ActiveNavIcon size={16} aria-hidden="true" />
                            </span>
                            <span className="setx-m-trigger-text">
                                <small>{scope.mode === 'platform_admin' ? t('Admin Settings') : t('Settings')}</small>
                                <strong>{t(activeNavItem?.[1] || g.label)}</strong>
                            </span>
                            <span className="setx-m-trigger-pill">
                                <span>{t('All')}</span>
                                <ChevronDown size={15} aria-hidden="true" style={{ transform: mobileDrawerOpen ? 'rotate(180deg)' : 'none', transition: 'transform 0.16s ease' }} />
                            </span>
                        </button>
                        <button
                            type="button"
                            className="setx-m-search-btn"
                            aria-label={t('Search settings')}
                            onClick={() => setMobileDrawerOpen(true)}
                        >
                            <Search size={17} aria-hidden="true" />
                        </button>
                    </div>

                    <div className="setx-m-pills">
                        {flatNavItems.map(([id, label, gid, tid]) => {
                            const Icon = NAV_ICONS[id] || SettingsIcon;
                            const isActive = pageId === id
                                || (id === 'api' && group === 'api')
                                || (id === 'ai' && group === 'ai')
                                || (id === 'packages' && group === 'packages')
                                || (id === 'advanced' && group === 'security');
                            return (
                                <button
                                    key={id}
                                    type="button"
                                    className={`setx-m-pill ${isActive ? 'act' : ''}`}
                                    onClick={() => go(gid, tid)}
                                >
                                    <Icon size={14} aria-hidden="true" />
                                    <span>{t(label)}</span>
                                </button>
                            );
                        })}
                    </div>
                </div>

                {/* Mobile Slide-Over Drawer Modal */}
                {mobileDrawerOpen && (
                    <div className="setx-m-drawer-backdrop" onClick={() => setMobileDrawerOpen(false)}>
                        <div className="setx-m-drawer" role="dialog" aria-modal="true" aria-label={t('Settings menu')} onClick={(e) => e.stopPropagation()}>
                            <div className="setx-m-grab" aria-hidden="true" />
                            <div className="setx-m-drawer-head">
                                <strong>{scope.mode === 'platform_admin' ? t('Admin Settings') : t('Settings')}</strong>
                                <button type="button" className="setx-m-drawer-close" aria-label={t('Close')} onClick={() => setMobileDrawerOpen(false)}>
                                    <X size={18} aria-hidden="true" />
                                </button>
                            </div>
                            <div className="setx-m-drawer-body">
                                {renderNavList(true)}
                            </div>
                        </div>
                    </div>
                )}

                {/* Desktop Sticky Studio Sub-Sidebar (>=1025px) */}
                <aside className="setx-col" aria-label={t('Settings sections')}>
                    <div className="setx-col-brand">
                        <span className="setx-col-brand-mark" aria-hidden="true">
                            <Sparkles size={15} />
                        </span>
                        <div>
                            <h2>{scope.mode === 'platform_admin' ? t('Admin Settings') : t('Settings')}</h2>
                            <small>{scope.mode === 'platform_admin' ? t('Platform Studio') : t('Shop Studio')}</small>
                        </div>
                    </div>
                    {renderNavList(false)}
                </aside>

                <div className="setx-body">
                    <div className="setx-head">
                        <div>
                            {/* Notes 1 & 4: Context-aware Back button across Platform Control Studio, Landing Preview & all Settings */}
                            {showSettingsBack && (
                                <div style={{ marginBottom: 10 }}>
                                    <button
                                        type="button"
                                        className="btn"
                                        style={{ display: 'inline-flex', alignItems: 'center', gap: 6, padding: '6px 12px', fontSize: 12.5, fontWeight: 600 }}
                                        onClick={handleSettingsBack}
                                        data-testid="settings-back-btn"
                                    >
                                        <ArrowLeft size={14} aria-hidden="true" />
                                        <span>
                                            {t('Back to')} {prevSettingsEntry ? prevSettingsEntry.label : defaultHomeLabel}
                                        </span>
                                    </button>
                                </div>
                            )}
                            <div className="setx-head-eyebrow">
                                <ActiveNavIcon size={12} aria-hidden="true" />
                                <span>{scope.mode === 'platform_admin' ? t('Admin Studio') : t('Settings Studio')}</span>
                            </div>
                            <h1>{scope.mode === 'platform_admin' && group === 'home' ? t('Platform Control Studio') : t(g.label)}</h1>
                            {GROUP_SUB[group] && (
                                <p>{scope.mode === 'platform_admin' && group === 'home'
                                    ? t('Manage site name, logo, dynamic landing page, packages, manual payment numbers, SMS/OTP and platform services.')
                                    : t(GROUP_SUB[group])}</p>
                            )}
                        </div>
                    </div>

                    {visibleTabs.length > 1 && (
                        <div className="setx-tabs" role="tablist">
                            {visibleTabs.map(([id, label]) => {
                                const TabIcon = NAV_ICONS[id] || null;
                                const isLive = Boolean(tabLiveMap[id]);
                                return (
                                    <button
                                        type="button"
                                        role="tab"
                                        aria-selected={tab === id}
                                        key={id}
                                        className={`setx-tab ${tab === id ? 'act' : ''}`}
                                        onClick={() => go(group, id)}
                                    >
                                        {TabIcon && <TabIcon size={15} aria-hidden="true" />}
                                        <span>{t(label)}</span>
                                        {isLive && <span className="setx-tab-dot" aria-hidden="true" />}
                                    </button>
                                );
                            })}
                        </div>
                    )}

                    <div style={{ height: visibleTabs.length > 1 ? 0 : 18 }} />

                    {group === 'home' && (
                        scope.mode === 'platform_admin' ? (
                            <>
                                {(!tab || tab === 'overview') && (
                                    <PlatformControlOverview
                                        platformDynamic={activeDyn}
                                        packagesData={packagesData}
                                        paymentGateway={platformPaymentGateway}
                                        channels={channels}
                                        totpEnabled={totpEnabled}
                                        onGo={go}
                                    />
                                )}
                                {tab === 'branding' && (
                                    <>
                                        <PlatformBrandingForm platformDynamic={activeDyn} />
                                        {/* Note 2: Registration verification moved out of Seller Packages & Pricing into Brand & Access */}
                                        <div style={{ marginTop: 14 }} data-testid="registration-verification-section">
                                            <RegistrationVerificationForm registration={packagesData?.registration || {}} />
                                        </div>
                                        <div className="card setx-card" style={{ marginTop: 14 }}>
                                            <h3>{t('Platform Security (Two-Factor Login)')}</h3>
                                            <div className="card-sub">{t('Enforce 6-digit authenticator verification across every login on the platform.')}</div>
                                            <div className="conn-row" style={{ borderBottom: 'none', paddingBottom: 0 }}>
                                                <div style={{ flex: 1 }}>
                                                    <div className="b">{t('Two-Factor Login (TOTP)')}</div>
                                                    <div className="sm mut">
                                                        {totpEnabled
                                                            ? (totpEnrolled ? t('On - every login requires a 6-digit authenticator code') : t('On - set up your authenticator to finish protecting your admin account'))
                                                            : t('Off - turn on to require Google Authenticator codes on login')}
                                                    </div>
                                                </div>
                                                {totpEnabled && !totpEnrolled && (
                                                    <Link href="/totp/setup" className="btn pri">{t('Set up authenticator')}</Link>
                                                )}
                                                <button
                                                    type="button"
                                                    className={`switch ${totpEnabled ? 'on' : ''}`}
                                                    aria-label="toggle platform two-factor login"
                                                    onClick={() => router.post('/settings/totp', { enabled: !totpEnabled }, { preserveScroll: true })}
                                                />
                                            </div>
                                        </div>
                                    </>
                                )}
                                {tab === 'landing' && <PlatformLandingStudio platformDynamic={activeDyn} packagesData={packagesData} onGo={go} />}
                                {tab === 'maintenance' && (
                                    <>
                                        <div className="card setx-card" style={{ marginBottom: 14 }}>
                                            <h3>{t('Platform Maintenance')}</h3>
                                            <div className="card-sub">{t('Safe housekeeping actions. Nothing here deletes seller orders or products.')}</div>
                                            <div className="conn-row">
                                                <div style={{ flex: 1 }}>
                                                    <div className="b">{t('Clear Cache')}</div>
                                                    <div className="sm mut">{t('Clears cached platform settings and summary figures so every screen reads fresh values.')}</div>
                                                </div>
                                                <button
                                                    type="button"
                                                    className="btn pri"
                                                    disabled={cacheBusy}
                                                    onClick={() => {
                                                        setCacheBusy(true);
                                                        router.post('/settings/cache-clear', {}, { preserveScroll: true, onFinish: () => setCacheBusy(false) });
                                                    }}
                                                >
                                                    {cacheBusy ? t('Clearing...') : t('Clear Cache')}
                                                </button>
                                            </div>
                                        </div>
                                        <div className="card setx-card">
                                            <div className="conn-row" style={{ borderBottom: 'none', padding: 0 }}>
                                                <div style={{ flex: 1 }}>
                                                    <div className="b">{t('Profile & Account')}</div>
                                                    <div className="sm mut">{t('Update your platform admin name, login email and password.')}</div>
                                                </div>
                                                <Link href="/profile" className="btn">
                                                    <span>{t('Manage Account')}</span>
                                                    <ArrowUpRight size={14} aria-hidden="true" />
                                                </Link>
                                            </div>
                                        </div>
                                    </>
                                )}
                            </>
                        ) : hasShop ? (
                            <Home
                                home={home}
                                m2={m2}
                                callCenterAccess={callCenterAccess}
                                ai={ai}
                                staffRoles={staffRoles}
                                scopeMode={scope.mode}
                                onGo={go}
                                onSetup={(label) => {
                                    const [gid, tid] = SETUP_TARGETS[label] || [];
                                    if (gid) go(gid, tid);
                                }}
                            />
                        ) : <ShopScopeNotice />
                    )}

                    {group === 'gateway' && scope.canEditPlatform && (
                        <PaymentGatewayPanel platformPaymentGateway={platformPaymentGateway} />
                    )}

                    {group === 'pbx' && (hasShop || scope.mode === 'platform_admin' ? <PbxAutoCallPanel m2={m2} /> : <ShopScopeNotice />)}

                    {group === 'business' && (hasShop ? <Business tab={tab} m2={m2} orderArchive={orderArchive} totpEnrolled={totpEnrolled} /> : <ShopScopeNotice />)}
                    {group === 'api' && (
                        <Api
                            tab={tab}
                            couriers={couriers}
                            autoApprove={autoApprove}
                            channels={channels}
                            myChannels={myChannels}
                            sharedMetaApp={sharedMetaApp}
                            channelsPlatform={channelsPlatform}
                            channelsReadOnly={false}
                            zernio={zernio}
                            highlightTarget={highlightTarget}
                            paymentGateway={paymentGateway}
                            platformPaymentGateway={platformPaymentGateway}
                            integration={integration}
                            woo={woo}
                            pixel={pixel}
                            adsConnections={adsConnections}
                            hasShop={hasShop}
                            m2={m2}
                            onGo={go}
                        />
                    )}
                    {group === 'calls' && (hasShop ? <Calls tab={tab} m2={m2} onGo={go} /> : <ShopScopeNotice />)}
                    {group === 'ai' && <AiSettingsWorkspace tab={tab} ai={ai} hasShop={hasShop} onTab={(tId) => { setTab(tId); syncUrl('ai', tId); }} />}
                    {group === 'security' && (hasShop ? (
                        <Security
                            tab={tab || 'devices'}
                            totpEnabled={totpEnabled}
                            totpEnrolled={totpEnrolled}
                            m2={m2}
                            devices={devices}
                            hasShop={hasShop}
                            isPlatform={isPlatform}
                            viewing={viewing}
                            autoApprove={autoApprove}
                            orderArchive={orderArchive}
                        />
                    ) : <ShopScopeNotice />)}
                    {group === 'packages' && scope.canEditPlatform && (
                        <PackagesSettings data={packagesData} onGoLanding={() => go('home', 'landing')} />
                    )}
                    {group === 'platform_features' && scope.canEditPlatform && (
                        <AdminSellerMenusPanel sellers={adminSellersMenus || []} />
                    )}
                    {group === 'platform_services' && scope.canEditPlatform && (
                        <PlatformServicesSettings
                            platformDynamic={activeDyn}
                            initialTab={tab || 'fraud'}
                            onTabChange={(nextT) => { setTab(nextT); syncUrl('platform_services', nextT); }}
                        />
                    )}
                    {group === 'platform_ai' && scope.canEditPlatform && (
                        <PlatformAiIntegration platformDynamic={activeDyn} aiAnalytics={aiAnalytics} aiPoolData={aiPoolData} />
                    )}
                    {group === 'staff' && staffRoles?.can_manage && hasShop && <StaffRoles data={staffRoles} />}
                </div>
            </div>
        </AppLayout>
    );
}
