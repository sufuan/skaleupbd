import { Link, useForm, usePage } from '@inertiajs/react';
import * as TabsPrimitive from '@radix-ui/react-tabs';
import PasswordInput from '@/Components/PasswordInput';
import { useEffect, useMemo, useState } from 'react';
import {
    Activity,
    AlertTriangle,
    ArrowUpRight,
    Bot,
    CheckCircle2,
    Globe,
    Headphones,
    LayoutTemplate,
    Loader2,
    Megaphone,
    MessageSquare,
    Palette,
    PhoneCall,
    Plus,
    ShieldCheck,
    Sparkles,
    Trash2,
    Truck,
    Upload,
    XCircle,
} from 'lucide-react';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { confirmDialog } from '@/lib/confirm';
import {
    buildDynamicLandingPricing,
    DEFAULT_PLATFORM_DYNAMIC,
    maskSecretValue,
} from '@/lib/step14Modules';

const COURIER_CATALOG = [
    { key: 'PATHAO', label: 'Pathao' },
    { key: 'STEADFAST', label: 'Steadfast' },
    { key: 'PAPERFLY', label: 'Paperfly' },
    { key: 'CARRYBEE', label: 'Carrybee' },
    { key: 'REDX', label: 'RedX' },
    { key: 'ECOURIER', label: 'eCourier' },
];

function SwitchRow({ title, desc, checked, onToggle, badge }) {
    return (
        <div className="conn-row">
            <div style={{ flex: 1, minWidth: 0 }}>
                <div className="flex items-center gap-2 flex-wrap">
                    <span className="b">{t(title)}</span>
                    {badge}
                </div>
                {desc && <div className="sm mut" style={{ marginTop: 2 }}>{t(desc)}</div>}
            </div>
            <button
                type="button"
                className={`switch ${checked ? 'on' : ''}`}
                aria-label={t(title)}
                onClick={onToggle}
            />
        </div>
    );
}

export function PlatformControlOverview({
    platformDynamic,
    packagesData,
    paymentGateway,
    channels,
    totpEnabled,
    onGo,
}) {
    const isPlatformAdmin = Boolean(usePage().props.auth?.user?.is_platform_admin);
    const dyn = platformDynamic || DEFAULT_PLATFORM_DYNAMIC;
    const packs = packagesData?.packs || [];
    const activePacks = packs.filter((p) => p.active);
    const totalSellers = packs.reduce((sum, p) => sum + Number(p.sellers || 0), 0);
    const brand = dyn.branding || DEFAULT_PLATFORM_DYNAMIC.branding;
    const sms = dyn.sms_otp || DEFAULT_PLATFORM_DYNAMIC.sms_otp;

    return (
        <div className="space-y-4">
            <div className="setx-hero-card">
                <div className="setx-hero-main">
                    <div className="setx-hero-eyebrow">
                        <Globe size={14} aria-hidden="true" />
                        <span>{t('Platform Control Studio')}</span>
                    </div>
                    <h2>{brand.site_name || 'Scalenow Bd'}</h2>
                    <p>{brand.tagline || t('Control landing copy, seller packages, payment numbers, SMS/OTP, AI models and access from one studio.')}</p>
                    <div className="setx-hero-stats">
                        <span className="setx-hero-chip">
                            {brand.registration_open ? t('Registration Open') : t('Registration Closed')}
                        </span>
                        <span className="setx-hero-chip">
                            {brand.maintenance_mode ? t('Maintenance Mode ON') : t('System Live')}
                        </span>
                        <span className="setx-hero-chip">
                            {toLocaleDigits(activePacks.length)} {t('active packages')} · {toLocaleDigits(totalSellers)} {t('sellers')}
                        </span>
                    </div>
                </div>
                <div className="setx-hero-actions">
                    <button type="button" className="btn pri" onClick={() => onGo('platform_landing')}>
                        <LayoutTemplate size={15} aria-hidden="true" />
                        <span>{t('Edit Landing Page')}</span>
                    </button>
                    <button type="button" className="btn" onClick={() => onGo('packages')}>
                        <Sparkles size={15} aria-hidden="true" />
                        <span>{t('Packages & Points')}</span>
                    </button>
                </div>
            </div>

            <div className="setx-grid">
                <button type="button" className="setx-group" onClick={() => onGo('platform_branding')}>
                    <div className="setx-group-ic"><Palette size={17} aria-hidden="true" /></div>
                    <h3>{t('Brand, Logo & Access')}</h3>
                    <p>{t('Site name, logo, signup open/close, registration verification (OTP/email) and maintenance banner.')}</p>
                    <div className="setx-summary">
                        {brand.site_name} · {brand.announcement_enabled ? t('Announcement active') : t('Announcement hidden')}
                    </div>
                </button>

                <button type="button" className="setx-group" onClick={() => onGo('platform_landing')}>
                    <div className="setx-group-ic"><LayoutTemplate size={17} aria-hidden="true" /></div>
                    <h3>{t('Dynamic Landing Page')}</h3>
                    <p>{t('Hero text, features, how it works, FAQ, footer and contact details synced with packages.')}</p>
                    <div className="setx-summary">
                        {toLocaleDigits((dyn.landing?.features || []).length)} {t('features')} · {toLocaleDigits((dyn.landing?.faqs || []).length)} {t('FAQs')}
                    </div>
                </button>

                <button type="button" className="setx-group" onClick={() => onGo('packages')}>
                    <div className="setx-group-ic"><Sparkles size={17} aria-hidden="true" /></div>
                    <h3>{t('Seller Packages & Pricing')}</h3>
                    <p>{t('Create or hide point packs, toggle PBX Call Center and set the one-time onboarding fee.')}</p>
                    <div className="setx-summary">
                        {toLocaleDigits(packs.length)} {t('packs')} · {t('Onboarding fee')}: ৳{toLocaleDigits(packagesData?.pricing?.onboarding_fee_bdt ?? 1000)}
                    </div>
                </button>

                <button type="button" className="setx-group" onClick={() => onGo('platform_services')}>
                    <div className="setx-group-ic"><PhoneCall size={17} aria-hidden="true" /></div>
                    <h3>{t('SMS/OTP, Courier & Voice')}</h3>
                    <p>{t('Platform OTP gateway, courier defaults, call center per-minute rates and AI shop caps.')}</p>
                    <div className="setx-summary">
                        OTP: {sms.provider ? `${sms.provider} (${sms.mode === 'live' ? t('Live') : t('Demo')})` : t('Not configured')} · {t('Voice')}: ৳{toLocaleDigits(dyn.call_center_pricing?.rate_per_minute_bdt ?? 1.5)}/{t('min')}
                    </div>
                </button>

                <button type="button" className="setx-group" onClick={() => onGo('api', 'gateway')}>
                    <div className="setx-group-ic"><CheckCircle2 size={17} aria-hidden="true" /></div>
                    <h3>{t('Platform Payment Numbers')}</h3>
                    <p>{t('bKash, Nagad, Rocket and gateway accounts shown on seller Billing & top-up pages.')}</p>
                    <div className="setx-summary">
                        {paymentGateway?.bkash_number ? `bKash: ${paymentGateway.bkash_number}` : t('Configure manual payment numbers')}
                    </div>
                </button>

                <button type="button" className="setx-group" onClick={() => onGo('platform_ai')}>
                    <div className="setx-group-ic"><Bot size={17} aria-hidden="true" /></div>
                    <h3>{t('AI Integration')}</h3>
                    <p>{t('Encrypted Gemini/Claude keys, heavy & light models, fallback chains, seller limits and live AI cost.')}</p>
                    <div className="setx-summary">
                        {dyn.ai_integration?.heavy_model || 'gemini-4-hydrogen'} · {dyn.ai_integration?.light_model || 'gemini-3.5-flash-lite'}
                    </div>
                </button>

                <button type="button" className="setx-group" onClick={() => onGo('home', 'branding')}>
                    <div className="setx-group-ic"><MessageSquare size={17} aria-hidden="true" /></div>
                    <h3>{t('Platform Security & 2FA')}</h3>
                    <p>{t('Control platform-wide Two-Factor Login (TOTP), site branding, and registration access.')}</p>
                    <div className="setx-summary">
                        App ID: {channels?.app_id || t('Not set')} · 2FA: {totpEnabled ? t('On') : t('Off')}
                    </div>
                </button>
            </div>

            {isPlatformAdmin && (
                <div className="card setx-card">
                    <div className="conn-row" style={{ borderBottom: 'none', padding: 0 }}>
                        <div style={{ flex: 1 }}>
                            <div className="b">{t('Manage a seller shop as owner (View-as)')}</div>
                            <div className="sm mut">
                                {t('To inspect or edit any seller\'s couriers, business profile, templates or AI rules with full permission, open All Sellers and click View shop.')}
                            </div>
                        </div>
                        <Link className="btn pri" href="/admin/sellers">
                            <span>{t('Open All Sellers')}</span>
                            <ArrowUpRight size={14} aria-hidden="true" />
                        </Link>
                    </div>
                </div>
            )}
        </div>
    );
}

export function PlatformBrandingForm({ platformDynamic }) {
    const initial = useMemo(() => ({
        ...DEFAULT_PLATFORM_DYNAMIC.branding,
        ...(platformDynamic?.branding || {}),
    }), [platformDynamic]);

    const form = useForm(initial);
    useEffect(() => {
        form.setData(initial);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [initial]);

    const [logoPreview, setLogoPreview] = useState(initial.logo_url || '/images/scalenow-logo.png');
    useEffect(() => {
        setLogoPreview(form.data.logo_url || '/images/scalenow-logo.png');
    }, [form.data.logo_url]);

    const handleLogoFile = (e) => {
        const file = e.target.files?.[0];
        if (!file) return;
        const reader = new FileReader();
        reader.onload = () => {
            if (typeof reader.result === 'string') {
                setLogoPreview(reader.result);
                form.setData('logo_url', reader.result);
            }
        };
        reader.readAsDataURL(file);
    };

    const save = (e) => {
        e.preventDefault();
        form.post('/admin/settings/branding', { preserveScroll: true });
    };

    return (
        <form className="space-y-4" onSubmit={save}>
            <div className="card setx-card">
                <h3>{t('Site Name, Branding & Logo')}</h3>
                <div className="card-sub">
                    {t('Shown across the public landing page, login screen, invoices and browser tabs.')}
                </div>
                <div className="setx-brand-preview">
                    <div className="setx-brand-logo-box">
                        {logoPreview ? (
                            <img src={logoPreview} alt={form.data.site_name || 'Logo'} />
                        ) : (
                            <span>{(form.data.site_name || 'S')[0]}</span>
                        )}
                    </div>
                    <div style={{ flex: 1, minWidth: 0 }}>
                        <div className="b">{form.data.site_name || 'Scalenow Bd'}</div>
                        <div className="sm mut">{form.data.tagline}</div>
                    </div>
                    <label className="btn" style={{ cursor: 'pointer' }}>
                        <Upload size={14} aria-hidden="true" />
                        <span>{t('Upload Logo')}</span>
                        <input type="file" accept="image/*" hidden onChange={handleLogoFile} />
                    </label>
                </div>

                <div className="setx-form2" style={{ marginTop: 14 }}>
                    <div className="frow">
                        <label className="fl">{t('Platform / Site Name')}</label>
                        <input
                            className="inp"
                            value={form.data.site_name || ''}
                            onChange={(e) => form.setData('site_name', e.target.value)}
                            required
                        />
                    </div>
                    <div className="frow">
                        <label className="fl">{t('Logo URL')}</label>
                        <input
                            className="inp"
                            value={form.data.logo_url || ''}
                            onChange={(e) => form.setData('logo_url', e.target.value)}
                            placeholder="/images/scalenow-logo.png"
                        />
                    </div>
                    <div className="frow full">
                        <label className="fl">{t('Tagline')}</label>
                        <input
                            className="inp"
                            value={form.data.tagline || ''}
                            onChange={(e) => form.setData('tagline', e.target.value)}
                        />
                    </div>
                </div>
            </div>

            <div className="card setx-card">
                <div className="flex items-center gap-2 mb-1">
                    <Megaphone size={17} aria-hidden="true" />
                    <h3 style={{ margin: 0 }}>{t('Announcement Bar & Platform Access')}</h3>
                </div>
                <div className="card-sub">
                    {t('Control new seller registration, top announcement banner and emergency maintenance lock.')}
                </div>

                <SwitchRow
                    title="Show announcement bar on landing & signup"
                    desc="Displays a dismissible top ribbon for offers, holidays or policy updates."
                    checked={!!form.data.announcement_enabled}
                    onToggle={() => form.setData('announcement_enabled', !form.data.announcement_enabled)}
                />
                {form.data.announcement_enabled && (
                    <div className="setx-form2" style={{ marginTop: 10, paddingBottom: 10, borderBottom: '1px solid var(--card-line)' }}>
                        <div className="frow">
                            <label className="fl">{t('Announcement text')}</label>
                            <input
                                className="inp"
                                value={form.data.announcement_text || ''}
                                onChange={(e) => form.setData('announcement_text', e.target.value)}
                            />
                        </div>
                        <div className="frow">
                            <label className="fl">{t('Button / link URL')}</label>
                            <input
                                className="inp"
                                value={form.data.announcement_link || ''}
                                onChange={(e) => form.setData('announcement_link', e.target.value)}
                            />
                        </div>
                    </div>
                )}

                <SwitchRow
                    title="Allow new seller registration"
                    desc="Turn off to pause public signups while onboarding invited shops only."
                    checked={!!form.data.registration_open}
                    onToggle={() => form.setData('registration_open', !form.data.registration_open)}
                />

                <SwitchRow
                    title="Maintenance Mode"
                    desc="Temporarily holds seller traffic with the notice below while keeping Admin Panel open."
                    checked={!!form.data.maintenance_mode}
                    onToggle={() => form.setData('maintenance_mode', !form.data.maintenance_mode)}
                    badge={form.data.maintenance_mode ? (
                        <span className="pill red"><AlertTriangle size={11} aria-hidden="true" /> {t('Maintenance ON')}</span>
                    ) : null}
                />

                {form.data.maintenance_mode && (
                    <div className="frow" style={{ marginTop: 10 }}>
                        <label className="fl">{t('Maintenance message shown to sellers')}</label>
                        <textarea
                            className="inp"
                            rows={2}
                            value={form.data.maintenance_message || ''}
                            onChange={(e) => form.setData('maintenance_message', e.target.value)}
                        />
                    </div>
                )}

                <div className="setx-save">
                    <span className="spacer" />
                    <button type="submit" className="btn pri" disabled={form.processing}>
                        {t('Save Brand & Access Settings')}
                    </button>
                </div>
            </div>
        </form>
    );
}

export function PlatformLandingStudio({ platformDynamic, packagesData, onGo }) {
    const initial = useMemo(() => ({
        ...DEFAULT_PLATFORM_DYNAMIC.landing,
        ...(platformDynamic?.landing || {}),
        contact: {
            ...DEFAULT_PLATFORM_DYNAMIC.landing.contact,
            ...(platformDynamic?.landing?.contact || {}),
        },
    }), [platformDynamic]);

    const form = useForm(initial);
    useEffect(() => {
        form.setData(initial);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [initial]);

    const [activeSection, setActiveSection] = useState('hero');
    const syncedPricing = useMemo(
        () => buildDynamicLandingPricing(packagesData?.packs || [], packagesData?.pricing || {}),
        [packagesData],
    );

    const save = (e) => {
        e.preventDefault();
        form.post('/admin/settings/landing', { preserveScroll: true });
    };

    const updateListItem = (key, idx, patch) => {
        const list = [...(form.data[key] || [])];
        list[idx] = { ...list[idx], ...patch };
        form.setData(key, list);
    };

    const removeListItem = async (key, idx) => {
        if (!(await confirmDialog(t('Remove this item from the landing page?')))) return;
        const list = (form.data[key] || []).filter((_, i) => i !== idx);
        form.setData(key, list);
    };

    const addFeature = () => {
        form.setData('features', [
            ...(form.data.features || []),
            { id: `f_${Date.now()}`, title: '', desc: '' },
        ]);
    };

    const addStep = () => {
        const nextNum = toLocaleDigits((form.data.how_it_works || []).length + 1);
        form.setData('how_it_works', [
            ...(form.data.how_it_works || []),
            { step: nextNum, title: '', desc: '' },
        ]);
    };

    const addFaq = () => {
        form.setData('faqs', [
            ...(form.data.faqs || []),
            { id: `q_${Date.now()}`, q: '', a: '' },
        ]);
    };

    const subtabs = [
        ['hero', 'Hero & CTAs'],
        ['features', 'Features'],
        ['how', 'How It Works'],
        ['faq', 'FAQ'],
        ['footer', 'Footer & Contact'],
    ];

    return (
        <div className="setx-landing-split">
            <form className="card setx-card" onSubmit={save}>
                <div className="flex items-center justify-between gap-2 flex-wrap">
                    <div>
                        <h3 style={{ margin: 0 }}>{t('Dynamic Landing Page Studio')}</h3>
                        <div className="card-sub" style={{ marginBottom: 0 }}>
                            {t('Every headline, feature, FAQ and contact number updates the public website without editing code.')}
                        </div>
                    </div>
                </div>

                <div className="setx-tabs" style={{ marginTop: 14 }}>
                    {subtabs.map(([id, label]) => (
                        <button
                            key={id}
                            type="button"
                            className={`setx-tab ${activeSection === id ? 'act' : ''}`}
                            onClick={() => setActiveSection(id)}
                        >
                            {t(label)}
                        </button>
                    ))}
                </div>

                {activeSection === 'hero' && (
                    <div className="space-y-3">
                        <div className="frow">
                            <label className="fl">{t('Hero badge line')}</label>
                            <input className="inp" value={form.data.hero_badge || ''} onChange={(e) => form.setData('hero_badge', e.target.value)} />
                        </div>
                        <div className="frow">
                            <label className="fl">{t('Main hero headline')}</label>
                            <input className="inp" value={form.data.hero_title || ''} onChange={(e) => form.setData('hero_title', e.target.value)} required />
                        </div>
                        <div className="frow">
                            <label className="fl">{t('Hero subtitle')}</label>
                            <textarea className="inp" rows={3} value={form.data.hero_subtitle || ''} onChange={(e) => form.setData('hero_subtitle', e.target.value)} />
                        </div>
                        <div className="setx-form2">
                            <div className="frow">
                                <label className="fl">{t('Primary CTA button')}</label>
                                <input className="inp" value={form.data.hero_cta || ''} onChange={(e) => form.setData('hero_cta', e.target.value)} />
                            </div>
                            <div className="frow">
                                <label className="fl">{t('Secondary button')}</label>
                                <input className="inp" value={form.data.hero_secondary_cta || ''} onChange={(e) => form.setData('hero_secondary_cta', e.target.value)} />
                            </div>
                        </div>
                        <SwitchRow
                            title="Sync public pricing table directly from Seller Packages"
                            desc="Active packages, prices, points, onboarding fee and PBX Call Center badges update the landing page automatically."
                            checked={!!form.data.sync_pricing_from_packages}
                            onToggle={() => form.setData('sync_pricing_from_packages', !form.data.sync_pricing_from_packages)}
                        />
                    </div>
                )}

                {activeSection === 'features' && (
                    <div className="space-y-3">
                        {(form.data.features || []).map((f, idx) => (
                            <div className="rule-card" key={f.id || idx}>
                                <div className="flex items-center gap-2 mb-2">
                                    <span className="b">{t('Feature')} #{toLocaleDigits(idx + 1)}</span>
                                    <span className="spacer" />
                                    <button type="button" className="btn" onClick={() => removeListItem('features', idx)}>
                                        <Trash2 size={13} aria-hidden="true" />
                                    </button>
                                </div>
                                <div className="frow">
                                    <label className="fl">{t('Title')}</label>
                                    <input className="inp" value={f.title || ''} onChange={(e) => updateListItem('features', idx, { title: e.target.value })} required />
                                </div>
                                <div className="frow">
                                    <label className="fl">{t('Description')}</label>
                                    <textarea className="inp" rows={2} value={f.desc || ''} onChange={(e) => updateListItem('features', idx, { desc: e.target.value })} />
                                </div>
                            </div>
                        ))}
                        <button type="button" className="btn" onClick={addFeature}>
                            <Plus size={14} aria-hidden="true" />
                            <span>{t('Add Feature Card')}</span>
                        </button>
                    </div>
                )}

                {activeSection === 'how' && (
                    <div className="space-y-3">
                        {(form.data.how_it_works || []).map((st, idx) => (
                            <div className="rule-card" key={idx}>
                                <div className="flex items-center gap-2 mb-2">
                                    <span className="b">{t('Step')} {st.step || toLocaleDigits(idx + 1)}</span>
                                    <span className="spacer" />
                                    <button type="button" className="btn" onClick={() => removeListItem('how_it_works', idx)}>
                                        <Trash2 size={13} aria-hidden="true" />
                                    </button>
                                </div>
                                <div className="setx-form2">
                                    <div className="frow">
                                        <label className="fl">{t('Step badge')}</label>
                                        <input className="inp" value={st.step || ''} onChange={(e) => updateListItem('how_it_works', idx, { step: e.target.value })} />
                                    </div>
                                    <div className="frow">
                                        <label className="fl">{t('Step title')}</label>
                                        <input className="inp" value={st.title || ''} onChange={(e) => updateListItem('how_it_works', idx, { title: e.target.value })} required />
                                    </div>
                                </div>
                                <div className="frow">
                                    <label className="fl">{t('Step explanation')}</label>
                                    <textarea className="inp" rows={2} value={st.desc || ''} onChange={(e) => updateListItem('how_it_works', idx, { desc: e.target.value })} />
                                </div>
                            </div>
                        ))}
                        <button type="button" className="btn" onClick={addStep}>
                            <Plus size={14} aria-hidden="true" />
                            <span>{t('Add Step')}</span>
                        </button>
                    </div>
                )}

                {activeSection === 'faq' && (
                    <div className="space-y-3">
                        {(form.data.faqs || []).map((fq, idx) => (
                            <div className="rule-card" key={fq.id || idx}>
                                <div className="flex items-center gap-2 mb-2">
                                    <span className="b">{t('FAQ')} #{toLocaleDigits(idx + 1)}</span>
                                    <span className="spacer" />
                                    <button type="button" className="btn" onClick={() => removeListItem('faqs', idx)}>
                                        <Trash2 size={13} aria-hidden="true" />
                                    </button>
                                </div>
                                <div className="frow">
                                    <label className="fl">{t('Question')}</label>
                                    <input className="inp" value={fq.q || ''} onChange={(e) => updateListItem('faqs', idx, { q: e.target.value })} required />
                                </div>
                                <div className="frow">
                                    <label className="fl">{t('Answer')}</label>
                                    <textarea className="inp" rows={2} value={fq.a || ''} onChange={(e) => updateListItem('faqs', idx, { a: e.target.value })} required />
                                </div>
                            </div>
                        ))}
                        <button type="button" className="btn" onClick={addFaq}>
                            <Plus size={14} aria-hidden="true" />
                            <span>{t('Add FAQ')}</span>
                        </button>
                    </div>
                )}

                {activeSection === 'footer' && (
                    <div className="space-y-3">
                        <div className="setx-form2">
                            <div className="frow">
                                <label className="fl">{t('Support Phone')}</label>
                                <input className="inp" value={form.data.contact?.phone || ''} onChange={(e) => form.setData('contact', { ...form.data.contact, phone: e.target.value })} />
                            </div>
                            <div className="frow">
                                <label className="fl">{t('WhatsApp Number')}</label>
                                <input className="inp" value={form.data.contact?.whatsapp || ''} onChange={(e) => form.setData('contact', { ...form.data.contact, whatsapp: e.target.value })} />
                            </div>
                            <div className="frow">
                                <label className="fl">{t('Contact Email')}</label>
                                <input className="inp" type="email" value={form.data.contact?.email || ''} onChange={(e) => form.setData('contact', { ...form.data.contact, email: e.target.value })} />
                            </div>
                            <div className="frow">
                                <label className="fl">{t('Office Address')}</label>
                                <input className="inp" value={form.data.contact?.address || ''} onChange={(e) => form.setData('contact', { ...form.data.contact, address: e.target.value })} />
                            </div>
                        </div>
                        <div className="frow">
                            <label className="fl">{t('Footer about summary')}</label>
                            <textarea className="inp" rows={2} value={form.data.footer_about || ''} onChange={(e) => form.setData('footer_about', e.target.value)} />
                        </div>
                        <div className="frow">
                            <label className="fl">{t('Copyright line')}</label>
                            <input className="inp" value={form.data.footer_copyright || ''} onChange={(e) => form.setData('footer_copyright', e.target.value)} />
                        </div>
                    </div>
                )}

                <div className="setx-save">
                    <span className="spacer" />
                    <button type="submit" className="btn pri" disabled={form.processing}>
                        {t('Publish Landing Changes')}
                    </button>
                </div>
            </form>

            {/* Live synced public preview */}
            <div className="setx-landing-preview card setx-card">
                <div className="setx-preview-bar">
                    <span className="setx-preview-dot" />
                    <span className="setx-preview-dot" />
                    <span className="setx-preview-dot" />
                    <span className="setx-preview-url">{t('Live Landing Preview')}</span>
                </div>
                <div className="setx-preview-hero">
                    <div className="setx-preview-badge">{form.data.hero_badge}</div>
                    <h4>{form.data.hero_title}</h4>
                    <p>{form.data.hero_subtitle}</p>
                    <div className="setx-preview-ctas">
                        <span className="setx-preview-btn">{form.data.hero_cta}</span>
                        {form.data.hero_secondary_cta && (
                            <span className="setx-preview-btn is-ghost">{form.data.hero_secondary_cta}</span>
                        )}
                    </div>
                </div>

                <div className="setx-preview-sec">
                    <div className="flex items-center justify-between gap-2 mb-2">
                        <span className="b">{t('Synced Pricing Cards')}</span>
                        <button type="button" className="setx-link-btn" onClick={() => onGo('packages')}>
                            {t('Edit Packages')}
                        </button>
                    </div>
                    <div className="setx-preview-pkgs">
                        {syncedPricing.map((p) => (
                            <div className="setx-preview-pkg" key={p.id}>
                                <div className="flex items-center justify-between gap-1">
                                    <strong>{p.name}</strong>
                                    {p.has_call_center && <span className="pill green">{t('Call Center')}</span>}
                                </div>
                                <div className="setx-preview-price">৳{toLocaleDigits(p.price_bdt)}</div>
                                <div className="sm mut">
                                    {toLocaleDigits(p.credits)} {t('points')} · ৳{toLocaleDigits(p.rate_per_order)}/{t('order')}
                                </div>
                                {p.onboarding_fee_included && (
                                    <div className="sm" style={{ marginTop: 4, color: 'var(--sn-acc)' }}>
                                        {t('First checkout')}: ৳{toLocaleDigits(p.first_checkout_total_bdt)}
                                    </div>
                                )}
                            </div>
                        ))}
                        {syncedPricing.length === 0 && (
                            <div className="sm mut">{t('No active packages yet - turn on at least one package.')}</div>
                        )}
                    </div>
                </div>

                <div className="setx-preview-sec">
                    <div className="b mb-1">{t('Footer & Contact')}</div>
                    <div className="sm mut">{form.data.contact?.phone} · {form.data.contact?.email}</div>
                    <div className="sm mut">{form.data.contact?.address}</div>
                    <div className="sm mut" style={{ marginTop: 4 }}>{form.data.footer_copyright}</div>
                </div>
            </div>
        </div>
    );
}

function csrfToken() {
    const meta = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
    if (meta) return meta;
    const match = document.cookie.match(/XSRF-TOKEN=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : '';
}

const CENTRAL_COURIER_SPECS = [
    {
        key: 'STEADFAST',
        name: 'Steadfast',
        badge: 'Direct Fraud Score API',
        accent: '#2fa08c',
        endpointNote: 'GET portal.packzy.com/api/v1/fraud_check/score/{phone}',
        fields: [
            ['api_key', 'API Key', 'secret', 'Steadfast merchant API Key'],
            ['api_secret', 'Secret Key', 'secret', 'Steadfast merchant Secret Key'],
        ],
    },
    {
        key: 'PATHAO',
        name: 'Pathao',
        badge: 'Merchant Panel Success API',
        accent: '#e8332a',
        endpointNote: 'POST merchant.pathao.com/api/v1/user/success (V2 official Fraud API coming soon)',
        fields: [
            ['client_email', 'Pathao Panel Email', 'text', 'Central Pathao merchant panel login email'],
            ['password', 'Pathao Panel Password', 'secret', 'Central Pathao merchant panel password'],
        ],
    },
    {
        key: 'PAPERFLY',
        name: 'Paperfly',
        badge: 'Smart Check v2 API',
        accent: '#0284c7',
        endpointNote: 'POST go-app.paperfly.com.bd/.../smart-check-v2.php',
        fields: [
            ['username', 'Paperfly Username', 'text', 'Central Paperfly panel username'],
            ['password', 'Paperfly Password', 'secret', 'Central Paperfly panel password'],
            ['api_key', 'Paperfly Key (optional)', 'secret', 'Optional override key'],
        ],
    },
    {
        key: 'ECOURIER',
        name: 'eCourier',
        badge: 'Fraud Status API',
        accent: '#16a34a',
        endpointNote: 'POST backoffice.ecourier.com.bd/api/fraud-status-check',
        fields: [
            ['api_key', 'API Key', 'secret', 'eCourier API-KEY'],
            ['api_secret', 'API Secret', 'secret', 'eCourier API-SECRET'],
            ['user_id', 'User ID', 'text', 'eCourier USER-ID'],
        ],
    },
];

const UNSUPPORTED_DIRECT_COURIERS = [
    {
        key: 'CARRYBEE',
        name: 'Carrybee',
        accent: '#ca8a04',
        note: 'Carrybee has no official public phone fraud-check API yet. Orders still track own-shop Carrybee history and support Custom Aggregator data below.',
    },
    {
        key: 'REDX',
        name: 'RedX',
        accent: '#ed1c24',
        note: 'RedX has no official public phone fraud-check API yet. Orders still track own-shop RedX history and support Custom Aggregator data below.',
    },
];

export function PlatformServicesSettings({ platformDynamic, initialTab = 'fraud', onTabChange }) {
    const dyn = platformDynamic || DEFAULT_PLATFORM_DYNAMIC;
    const cp = dyn.courier_platform || DEFAULT_PLATFORM_DYNAMIC.courier_platform;
    const smsConfigured = Boolean(dyn.sms_otp?.api_key_set && dyn.sms_otp?.provider);
    const [activeTab, setActiveTab] = useState(
        ['fraud', 'courier', 'sms', 'voice'].includes(initialTab) ? initialTab : 'fraud',
    );
    useEffect(() => {
        if (['fraud', 'courier', 'sms', 'voice'].includes(initialTab)) {
            setActiveTab(initialTab);
        }
    }, [initialTab]);
    const handleTabChange = (nextTab) => {
        setActiveTab(nextTab);
        onTabChange?.(nextTab);
    };

    const buildCentralCourierState = (src) => {
        const out = {};
        ['STEADFAST', 'PATHAO', 'PAPERFLY', 'ECOURIER', 'CUSTOM_AGGREGATOR'].forEach((k) => {
            const e = src?.[k] || {};
            out[k] = {
                enabled: e.enabled !== false,
                client_email: e.client_email || '',
                username: e.username || '',
                user_id: e.user_id || '',
                endpoint: e.endpoint || '',
                api_key: '',
                api_secret: '',
                password: '',
            };
        });
        return out;
    };

    const smsForm = useForm({
        ...DEFAULT_PLATFORM_DYNAMIC.sms_otp,
        ...(dyn.sms_otp || {}),
        rate_bdt: Number(dyn.sms_otp?.rate_paisa ?? 0) > 0 ? (Number(dyn.sms_otp.rate_paisa) / 100).toFixed(2) : '',
        api_key: '',
    });

    const courierForm = useForm({
        ...DEFAULT_PLATFORM_DYNAMIC.courier_platform,
        ...cp,
        central_fraud_enabled: cp.central_fraud_enabled !== false,
        central_couriers: buildCentralCourierState(cp.central_couriers),
    });

    const ccForm = useForm({
        ...DEFAULT_PLATFORM_DYNAMIC.call_center_pricing,
        ...(dyn.call_center_pricing || {}),
    });

    const aiLimitsForm = useForm({
        ...DEFAULT_PLATFORM_DYNAMIC.ai_limits,
        ...(dyn.ai_limits || {}),
    });

    const [testPhone, setTestPhone] = useState('01700000000');
    const [testingCourier, setTestingCourier] = useState(null);
    const [testResults, setTestResults] = useState({});

    const poolByCourier = cp.shared_fallback_pool_by_courier || {};
    const totalPoolCount = Number(cp.shared_fallback_pool_count ?? 0);
    const configuredCentralCount = ['STEADFAST', 'PATHAO', 'PAPERFLY', 'ECOURIER']
        .filter((k) => Boolean(cp.central_couriers?.[k]?.configured)).length;

    const updateCentralCourier = (cKey, field, val) => {
        courierForm.setData('central_couriers', {
            ...(courierForm.data.central_couriers || {}),
            [cKey]: {
                ...(courierForm.data.central_couriers?.[cKey] || {}),
                [field]: val,
            },
        });
    };

    const runCentralTest = async (cKey) => {
        setTestingCourier(cKey);
        try {
            const res = await fetch('/admin/settings/courier-platform/test-fraud', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({
                    courier: cKey,
                    credentials: courierForm.data.central_couriers?.[cKey] || {},
                    test_phone: testPhone || '01700000000',
                }),
            });
            const data = await res.json().catch(() => ({ ok: false, detail: `HTTP ${res.status}` }));
            setTestResults((prev) => ({ ...prev, [cKey]: data }));
        } catch (err) {
            setTestResults((prev) => ({
                ...prev,
                [cKey]: { ok: false, detail: String(err?.message || 'Network error while testing') },
            }));
        } finally {
            setTestingCourier(null);
        }
    };

    const toggleCourier = (key) => {
        const cur = courierForm.data.enabled_couriers || [];
        const next = cur.includes(key) ? cur.filter((x) => x !== key) : [...cur, key];
        courierForm.setData('enabled_couriers', next);
    };

    const addCcPack = () => {
        ccForm.setData('packages', [
            ...(ccForm.data.packages || []),
            { id: `cc_${Date.now()}`, name: 'Custom Minutes', minutes: 500, price_bdt: 700, active: true },
        ]);
    };

    const updateCcPack = (idx, patch) => {
        const next = [...(ccForm.data.packages || [])];
        next[idx] = { ...next[idx], ...patch };
        ccForm.setData('packages', next);
    };

    const saveCourierPlatform = (e) => {
        e.preventDefault();
        courierForm.post('/admin/settings/courier-platform', {
            preserveScroll: true,
            onSuccess: () => {
                courierForm.setData('central_couriers', buildCentralCourierState(courierForm.data.central_couriers));
            },
        });
    };

    return (
        <div className="space-y-4">
            {/* Executive Infrastructure & Fraud Control Header */}
            <div
                className="rounded-xl border border-purple-900/30 p-5 text-white shadow-sm"
                style={{ background: 'linear-gradient(135deg, #2e1065 0%, #411550 52%, #1e1b4b 100%)' }}
            >
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <div className="inline-flex items-center gap-1.5 rounded-full bg-white/15 px-2.5 py-0.5 text-[11px] font-semibold uppercase tracking-wide text-white">
                            <ShieldCheck size={12} aria-hidden="true" />
                            <span>{t('Platform Infrastructure Control Center')}</span>
                        </div>
                        <h2 className="mt-2 mb-1 text-[20px] font-bold tracking-tight text-white">
                            {t('Central Fraud Checker, Couriers, SMS & Voice')}
                        </h2>
                        <p className="m-0 text-[12.5px] text-purple-100/90 max-w-2xl">
                            {t('Configure multi-courier Central Fraud Checker APIs (Priority 1), monitor opted-in seller fallback pools (Priority 2), and manage platform SMS/OTP and Call Center rates.')}
                        </p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <span className="inline-flex items-center gap-1.5 rounded-lg bg-white/15 px-3 py-1.5 text-[12px] font-medium text-white">
                            <CheckCircle2 size={13} className="text-emerald-300" aria-hidden="true" />
                            <span>{t('Central Couriers')}: {toLocaleDigits(configuredCentralCount)}/4</span>
                        </span>
                        <span className="inline-flex items-center gap-1.5 rounded-lg bg-white/15 px-3 py-1.5 text-[12px] font-medium text-white">
                            <Truck size={13} className="text-amber-300" aria-hidden="true" />
                            <span>{t('Seller Fallback Pool')}: {toLocaleDigits(totalPoolCount)}</span>
                        </span>
                        <span className="inline-flex items-center gap-1.5 rounded-lg bg-white/15 px-3 py-1.5 text-[12px] font-medium text-white">
                            <MessageSquare size={13} className="text-sky-300" aria-hidden="true" />
                            <span>
                                OTP: {smsConfigured
                                    ? `${dyn.sms_otp.provider} (${dyn.sms_otp.mode || 'live'})`
                                    : t('Not Configured')}
                            </span>
                        </span>
                    </div>
                </div>
            </div>

            <TabsPrimitive.Root value={activeTab} onValueChange={handleTabChange} className="space-y-4">
                <TabsPrimitive.List
                    aria-label={t('Platform Services Sections')}
                    className="flex flex-wrap gap-1.5 rounded-xl border border-[var(--line)] bg-[var(--card)] p-1.5"
                >
                    {[
                        ['fraud', ShieldCheck, 'Central Fraud Checker'],
                        ['courier', Truck, 'Courier Platform'],
                        ['sms', MessageSquare, 'SMS & OTP Gateway'],
                        ['voice', Headphones, 'Call Center & Quotas'],
                    ].map(([id, Icon, lbl]) => (
                        <TabsPrimitive.Trigger
                            key={id}
                            value={id}
                            className={`inline-flex items-center gap-2 rounded-lg px-3.5 py-2 text-[12.5px] font-semibold transition-all cursor-pointer border-0 ${
                                activeTab === id
                                    ? 'bg-[#411550] text-white shadow-sm'
                                    : 'bg-transparent text-[var(--mut)] hover:bg-[var(--bg)] hover:text-[var(--ink)]'
                            }`}
                        >
                            <Icon size={14} aria-hidden="true" />
                            <span>{t(lbl)}</span>
                            {id === 'fraud' && (
                                <span className={`rounded-full px-1.5 py-0.2 text-[10.5px] ${activeTab === id ? 'bg-white/20 text-white' : 'bg-[var(--bg)] text-[var(--mut)]'}`}>
                                    {toLocaleDigits(configuredCentralCount)}/4
                                </span>
                            )}
                        </TabsPrimitive.Trigger>
                    ))}
                </TabsPrimitive.List>

                {/* TAB 1: MULTI-COURIER CENTRAL FRAUD CHECKER + LIVE TEST + OPTED-IN SELLER POOL */}
                <TabsPrimitive.Content value="fraud" className="space-y-4">
                    <form onSubmit={saveCourierPlatform} className="space-y-4">
                        <div className="rounded-xl border border-[var(--line)] bg-[var(--card)] p-4">
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <div>
                                    <div className="text-[14px] font-bold text-[var(--ink)]">
                                        {t('Central-First Multi-Courier Fraud Architecture')}
                                    </div>
                                    <div className="text-[12px] text-[var(--mut)] mt-0.5">
                                        {t('Priority 1: Platform Central API per courier → Priority 2: Opted-in Seller Pool (1st → 2nd → 3rd seller) → Shared read-only results shown in every seller’s Order List & Order Details.')}
                                    </div>
                                </div>
                                <div className="flex items-center gap-2">
                                    <label className="text-[11.5px] text-[var(--mut)] font-medium">{t('Test Phone')}:</label>
                                    <input
                                        className="inp"
                                        style={{ width: 145, padding: '5px 10px', fontSize: 12.5 }}
                                        value={testPhone}
                                        onChange={(e) => setTestPhone(e.target.value)}
                                        placeholder="01700000000"
                                    />
                                </div>
                            </div>
                            <div className="mt-3 pt-3 border-t border-[var(--line)]">
                                <SwitchRow
                                    title="Enable Platform Central-First Fraud Checker"
                                    desc="When enabled, every phone fraud check tries configured Central courier credentials first before using opted-in seller fallback credentials."
                                    checked={courierForm.data.central_fraud_enabled !== false}
                                    onToggle={() => courierForm.setData('central_fraud_enabled', !(courierForm.data.central_fraud_enabled !== false))}
                                />
                            </div>
                        </div>

                        {/* 4 Direct Fraud-Capable Couriers Grid */}
                        <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                            {CENTRAL_COURIER_SPECS.map((spec) => {
                                const savedMeta = cp.central_couriers?.[spec.key] || {};
                                const formEntry = courierForm.data.central_couriers?.[spec.key] || {};
                                const poolCnt = Number(poolByCourier[spec.key] ?? 0);
                                const testRes = testResults[spec.key];
                                const isTesting = testingCourier === spec.key;

                                return (
                                    <div key={spec.key} className="rounded-xl border border-[var(--line)] bg-[var(--card)] p-4 flex flex-col justify-between gap-3">
                                        <div>
                                            <div className="flex items-start justify-between gap-2">
                                                <div className="flex items-center gap-2.5">
                                                    <span
                                                        className="inline-flex h-9 w-9 items-center justify-center rounded-lg text-[12px] font-bold text-white shrink-0"
                                                        style={{ backgroundColor: spec.accent }}
                                                    >
                                                        {spec.name.slice(0, 2).toUpperCase()}
                                                    </span>
                                                    <div>
                                                        <div className="flex items-center gap-2 flex-wrap">
                                                            <span className="text-[14px] font-bold text-[var(--ink)]">{spec.name}</span>
                                                            <span className={`inline-flex items-center rounded-full px-2 py-0.5 text-[10.5px] font-semibold ${savedMeta.configured ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-amber-50 text-amber-700 border border-amber-200'}`}>
                                                                {savedMeta.configured ? t('Central Connected') : t('Not Configured')}
                                                            </span>
                                                        </div>
                                                        <div className="text-[11px] text-[var(--mut)] mt-0.5">{spec.badge}</div>
                                                    </div>
                                                </div>
                                                <button
                                                    type="button"
                                                    className={`switch ${formEntry.enabled !== false ? 'on' : ''}`}
                                                    aria-label={`Toggle ${spec.name} Central`}
                                                    onClick={() => updateCentralCourier(spec.key, 'enabled', !(formEntry.enabled !== false))}
                                                />
                                            </div>

                                            <div className="mt-2.5 flex items-center justify-between rounded-lg bg-[var(--bg)] px-2.5 py-1.5 text-[11px] text-[var(--mut)]">
                                                <span className="truncate font-mono">{spec.endpointNote}</span>
                                                <span className="shrink-0 ml-2 font-semibold text-[var(--ink)]">
                                                    {t('Fallback Pool')}: {toLocaleDigits(poolCnt)}
                                                </span>
                                            </div>

                                            <div className="mt-3 space-y-2.5">
                                                {spec.fields.map(([fKey, fLabel, fKind, fPlaceholder]) => {
                                                    const isSet = Boolean(savedMeta[`${fKey}_set`]);
                                                    const masked = savedMeta[`${fKey}_masked`] || '••••';
                                                    return (
                                                        <div className="frow" key={fKey}>
                                                            <label className="fl">{t(fLabel)}</label>
                                                            {fKind === 'secret' ? (
                                                                <PasswordInput
                                                                    className="inp"
                                                                    autoComplete="new-password"
                                                                    value={formEntry[fKey] || ''}
                                                                    onChange={(e) => updateCentralCourier(spec.key, fKey, e.target.value)}
                                                                    placeholder={isSet ? `${masked} — ${t('leave blank to keep')}` : t(fPlaceholder)}
                                                                />
                                                            ) : (
                                                                <input
                                                                    className="inp"
                                                                    type="text"
                                                                    value={formEntry[fKey] || ''}
                                                                    onChange={(e) => updateCentralCourier(spec.key, fKey, e.target.value)}
                                                                    placeholder={t(fPlaceholder)}
                                                                />
                                                            )}
                                                        </div>
                                                    );
                                                })}
                                            </div>
                                        </div>

                                        <div className="pt-2.5 border-t border-[var(--line)] space-y-2">
                                            <div className="flex items-center justify-between gap-2">
                                                <span className="text-[11px] text-[var(--mut)]">
                                                    {t('Read-only phone check only — never books parcels')}
                                                </span>
                                                <button
                                                    type="button"
                                                    className="btn"
                                                    disabled={isTesting}
                                                    onClick={() => runCentralTest(spec.key)}
                                                >
                                                    {isTesting ? <Loader2 size={13} className="animate-spin" /> : <Activity size={13} />}
                                                    <span>{isTesting ? t('Testing...') : t('Test Connection')}</span>
                                                </button>
                                            </div>
                                            {testRes && (
                                                <div className={`flex items-start gap-2 rounded-lg px-2.5 py-2 text-[11.5px] ${testRes.ok ? 'bg-emerald-50 text-emerald-800 border border-emerald-200' : 'bg-rose-50 text-rose-800 border border-rose-200'}`}>
                                                    {testRes.ok
                                                        ? <CheckCircle2 size={14} className="shrink-0 mt-0.5 text-emerald-600" />
                                                        : <XCircle size={14} className="shrink-0 mt-0.5 text-rose-600" />}
                                                    <span>{testRes.detail}</span>
                                                </div>
                                            )}
                                        </div>
                                    </div>
                                );
                            })}
                        </div>

                        {/* Carrybee & RedX Transparent Info + Optional Multi-Courier Aggregator */}
                        <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                            {UNSUPPORTED_DIRECT_COURIERS.map((u) => (
                                <div key={u.key} className="rounded-xl border border-dashed border-[var(--line)] bg-[var(--card)] p-4">
                                    <div className="flex items-center justify-between gap-2">
                                        <div className="flex items-center gap-2">
                                            <span
                                                className="inline-flex h-7 w-7 items-center justify-center rounded-md text-[11px] font-bold text-white"
                                                style={{ backgroundColor: u.accent }}
                                            >
                                                {u.name.slice(0, 2).toUpperCase()}
                                            </span>
                                            <span className="text-[13.5px] font-bold text-[var(--ink)]">{u.name}</span>
                                        </div>
                                        <span className="rounded-full bg-[var(--bg)] px-2.5 py-0.5 text-[11px] font-medium text-[var(--mut)]">
                                            {t('Aggregator / Shop History')}
                                        </span>
                                    </div>
                                    <p className="mt-2 mb-0 text-[12px] text-[var(--mut)] leading-relaxed">{t(u.note)}</p>
                                </div>
                            ))}
                        </div>

                        {/* Optional Custom Multi-Courier Central Aggregator */}
                        <div className="rounded-xl border border-[var(--line)] bg-[var(--card)] p-4 space-y-3">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <div className="text-[14px] font-bold text-[var(--ink)]">
                                        {t('Optional Multi-Courier Central Aggregator API')}
                                    </div>
                                    <div className="text-[12px] text-[var(--mut)]">
                                        {t('If you connect a central aggregator returning Steadfast, Pathao, RedX, Carrybee, Paperfly & eCourier scores together, it runs first and fills all courier cards at once.')}
                                    </div>
                                </div>
                                <button
                                    type="button"
                                    className="btn"
                                    disabled={testingCourier === 'CUSTOM_AGGREGATOR'}
                                    onClick={() => runCentralTest('CUSTOM_AGGREGATOR')}
                                >
                                    {testingCourier === 'CUSTOM_AGGREGATOR' ? <Loader2 size={13} className="animate-spin" /> : <Activity size={13} />}
                                    <span>{t('Test Aggregator')}</span>
                                </button>
                            </div>
                            <div className="grid grid-cols-1 md:grid-cols-3 gap-3">
                                <div className="frow">
                                    <label className="fl">{t('Aggregator Endpoint URL')}</label>
                                    <input
                                        className="inp"
                                        value={courierForm.data.central_couriers?.CUSTOM_AGGREGATOR?.endpoint || ''}
                                        onChange={(e) => updateCentralCourier('CUSTOM_AGGREGATOR', 'endpoint', e.target.value)}
                                        placeholder="https://api.example.com/fraud-check/{phone}"
                                    />
                                </div>
                                <div className="frow">
                                    <label className="fl">{t('Aggregator API Key')}</label>
                                    <PasswordInput
                                        className="inp"
                                        autoComplete="new-password"
                                        value={courierForm.data.central_couriers?.CUSTOM_AGGREGATOR?.api_key || ''}
                                        onChange={(e) => updateCentralCourier('CUSTOM_AGGREGATOR', 'api_key', e.target.value)}
                                        placeholder={cp.central_couriers?.CUSTOM_AGGREGATOR?.api_key_set
                                            ? `${cp.central_couriers.CUSTOM_AGGREGATOR.api_key_masked} — ${t('leave blank to keep')}`
                                            : t('Bearer / API Key')}
                                    />
                                </div>
                                <div className="frow">
                                    <label className="fl">{t('Secret Key (optional)')}</label>
                                    <PasswordInput
                                        className="inp"
                                        autoComplete="new-password"
                                        value={courierForm.data.central_couriers?.CUSTOM_AGGREGATOR?.api_secret || ''}
                                        onChange={(e) => updateCentralCourier('CUSTOM_AGGREGATOR', 'api_secret', e.target.value)}
                                        placeholder={cp.central_couriers?.CUSTOM_AGGREGATOR?.api_secret_set
                                            ? `${cp.central_couriers.CUSTOM_AGGREGATOR.api_secret_masked} — ${t('leave blank to keep')}`
                                            : t('Optional Secret Key')}
                                    />
                                </div>
                            </div>
                            {testResults.CUSTOM_AGGREGATOR && (
                                <div className={`flex items-start gap-2 rounded-lg px-3 py-2 text-[12px] ${testResults.CUSTOM_AGGREGATOR.ok ? 'bg-emerald-50 text-emerald-800 border border-emerald-200' : 'bg-rose-50 text-rose-800 border border-rose-200'}`}>
                                    {testResults.CUSTOM_AGGREGATOR.ok
                                        ? <CheckCircle2 size={14} className="shrink-0 mt-0.5 text-emerald-600" />
                                        : <XCircle size={14} className="shrink-0 mt-0.5 text-rose-600" />}
                                    <span>{testResults.CUSTOM_AGGREGATOR.detail}</span>
                                </div>
                            )}
                        </div>

                        <div className="flex justify-end">
                            <button type="submit" className="btn pri" disabled={courierForm.processing}>
                                {courierForm.processing ? t('Saving...') : t('Save Central Fraud Checker Settings')}
                            </button>
                        </div>
                    </form>
                </TabsPrimitive.Content>

                {/* TAB 2: COURIER PLATFORM DEFAULTS */}
                <TabsPrimitive.Content value="courier">
                    <form className="card setx-card" onSubmit={saveCourierPlatform}>
                        <div className="sx-card-head">
                            <div className="sx-card-head-left">
                                <span className="sx-icon-box"><Truck size={17} aria-hidden="true" /></span>
                                <div>
                                    <h3>{t('Courier Platform Settings')}</h3>
                                    <div className="card-sub">
                                        {t('Control enabled courier integrations, sandbox testing mode, shared webhook base URL, and tracking sync interval.')}
                                    </div>
                                </div>
                            </div>
                            <span className="sx-pill is-ok">{t('Pathao V2.0 Ready')}</span>
                        </div>
                        <div className="setx-courier-grid">
                            {COURIER_CATALOG.map((c) => {
                                const on = (courierForm.data.enabled_couriers || []).includes(c.key);
                                return (
                                    <label key={c.key} className={`setx-courier-pill ${on ? 'is-on' : ''}`}>
                                        <input type="checkbox" checked={on} onChange={() => toggleCourier(c.key)} />
                                        <span>{c.label}</span>
                                    </label>
                                );
                            })}
                        </div>
                        <div className="setx-form2" style={{ marginTop: 12 }}>
                            <div className="frow">
                                <label className="fl">{t('Shared Courier Webhook Base URL')}</label>
                                <input className="inp" value={courierForm.data.webhook_base_url || ''} onChange={(e) => courierForm.setData('webhook_base_url', e.target.value)} />
                            </div>
                            <div className="frow">
                                <label className="fl">{t('Auto tracking sync interval (minutes)')}</label>
                                <input className="inp" type="number" min="5" max="120" value={courierForm.data.auto_sync_interval_minutes} onChange={(e) => courierForm.setData('auto_sync_interval_minutes', Number(e.target.value))} />
                            </div>
                        </div>
                        <SwitchRow
                            title="Platform Sandbox Testing Mode"
                            desc="Routes new platform courier verification checks through sandbox endpoints when available."
                            checked={!!courierForm.data.sandbox_mode}
                            onToggle={() => courierForm.setData('sandbox_mode', !courierForm.data.sandbox_mode)}
                        />
                        <div className="setx-save">
                            <span className="spacer" />
                            <button type="submit" className="btn pri" disabled={courierForm.processing}>{t('Save Courier Platform')}</button>
                        </div>
                    </form>
                </TabsPrimitive.Content>

                {/* TAB 3: SMS & OTP GATEWAY */}
                <TabsPrimitive.Content value="sms">
                    <form
                        className="card setx-card"
                        onSubmit={(e) => {
                            e.preventDefault();
                            smsForm.post('/admin/settings/sms-otp', {
                                preserveScroll: true,
                                onSuccess: () => smsForm.reset('api_key'),
                            });
                        }}
                    >
                        <div className="sx-card-head">
                            <div className="sx-card-head-left">
                                <span className="sx-icon-box"><MessageSquare size={17} aria-hidden="true" /></span>
                                <div>
                                    <h3>{t('Platform SMS & OTP Gateway')}</h3>
                                    <div className="card-sub">
                                        {t('Used for seller signup OTP, 2FA SMS alerts and platform notifications (charged to platform balance).')}
                                    </div>
                                </div>
                            </div>
                            <span className={`sx-pill ${smsConfigured ? 'is-ok' : 'is-warn'}`}>
                                {smsConfigured ? (dyn.sms_otp?.mode === 'demo' ? t('Demo Mode') : t('Live Active')) : t('Not Configured')}
                            </span>
                        </div>
                        <div className="setx-form2">
                            <div className="frow">
                                <label className="fl">{t('SMS Provider')}</label>
                                <select className="inp" value={smsForm.data.provider} onChange={(e) => smsForm.setData('provider', e.target.value)}>
                                    <option value="nishchit">Nishchit</option>
                                    <option value="amarsms">Amar SMS</option>
                                </select>
                            </div>
                            <div className="frow">
                                <label className="fl">{t('Scalenow SMS Price per Part (BDT)')}</label>
                                <input
                                    className="inp"
                                    type="number"
                                    min="0"
                                    max="100"
                                    step="0.01"
                                    value={smsForm.data.rate_bdt}
                                    onChange={(e) => smsForm.setData('rate_bdt', e.target.value)}
                                    placeholder="0.00 (disabled until set)"
                                />
                                <div className="sm mut mt8">{t('Leave empty or 0 to keep Scalenow SMS disabled for sellers.')}</div>
                            </div>
                            <div className="frow">
                                <label className="fl">{t('Mode')}</label>
                                <select className="inp" value={smsForm.data.mode} onChange={(e) => smsForm.setData('mode', e.target.value)}>
                                    <option value="demo">{t('Demo - logged only, no real SMS sent')}</option>
                                    <option value="live">{t('Live - send real OTP SMS')}</option>
                                </select>
                            </div>
                            <div className="frow">
                                <label className="fl">{t('Sender ID (masking name)')}</label>
                                <input className="inp" value={smsForm.data.sender_id || ''} onChange={(e) => smsForm.setData('sender_id', e.target.value)} />
                            </div>
                            <div className="frow">
                                <label className="fl">{t('Platform SMS API key')}</label>
                                <PasswordInput
                                    className="inp"
                                    autoComplete="new-password"
                                    value={smsForm.data.api_key}
                                    onChange={(e) => smsForm.setData('api_key', e.target.value)}
                                    placeholder={t(maskSecretValue(smsForm.data.api_key_set, false) || 'Paste API key')}
                                />
                            </div>
                            <div className="frow">
                                <label className="fl">{t('OTP digits')}</label>
                                <select className="inp" value={smsForm.data.otp_length} onChange={(e) => smsForm.setData('otp_length', Number(e.target.value))}>
                                    <option value={4}>4 {t('digits')}</option>
                                    <option value={6}>6 {t('digits')}</option>
                                </select>
                            </div>
                            <div className="frow">
                                <label className="fl">{t('OTP valid for (minutes)')}</label>
                                <input className="inp" type="number" min="1" max="60" value={smsForm.data.otp_expiry_minutes} onChange={(e) => smsForm.setData('otp_expiry_minutes', Number(e.target.value))} />
                            </div>
                            <div className="frow">
                                <label className="fl">{t('Max OTP per hour per phone')}</label>
                                <input className="inp" type="number" min="1" max="20" value={smsForm.data.max_otp_per_hour} onChange={(e) => smsForm.setData('max_otp_per_hour', Number(e.target.value))} />
                            </div>
                            <div className="frow">
                                <label className="fl">{t('Admin alert mobile')}</label>
                                <input className="inp" value={smsForm.data.admin_alert_phone || ''} onChange={(e) => smsForm.setData('admin_alert_phone', e.target.value)} placeholder="01XXXXXXXXX" />
                            </div>
                        </div>
                        <div className="setx-save">
                            <span className="spacer" />
                            <button type="submit" className="btn pri" disabled={smsForm.processing}>{t('Save SMS & OTP Settings')}</button>
                        </div>
                    </form>
                </TabsPrimitive.Content>

                {/* TAB 4: CALL CENTER RATES & AI QUOTAS */}
                <TabsPrimitive.Content value="voice" className="space-y-4">
                    <form
                        className="card setx-card"
                        onSubmit={(e) => {
                            e.preventDefault();
                            ccForm.post('/admin/settings/call-center-pricing', { preserveScroll: true });
                        }}
                    >
                        <div className="sx-card-head">
                            <div className="sx-card-head-left">
                                <span className="sx-icon-box"><Headphones size={17} aria-hidden="true" /></span>
                                <div>
                                    <h3>{t('Call Center Rate & Minute Packs')}</h3>
                                    <div className="card-sub">
                                        {t('Per-minute rate and minimum recharge sync live to Call Center billing. Trial minutes and pack presets are stored config.')}
                                    </div>
                                </div>
                            </div>
                            <span className="sx-pill is-ok">{t('Rates Live')}</span>
                        </div>
                        <div className="setx-form2">
                            <div className="frow">
                                <label className="fl">{t('Rate per minute (৳)')}</label>
                                <input className="inp" type="number" step="0.1" min="0" value={ccForm.data.rate_per_minute_bdt} onChange={(e) => ccForm.setData('rate_per_minute_bdt', Number(e.target.value))} />
                            </div>
                            <div className="frow">
                                <label className="fl">{t('Minimum recharge (৳)')}</label>
                                <input className="inp" type="number" min="0" value={ccForm.data.minimum_recharge_bdt} onChange={(e) => ccForm.setData('minimum_recharge_bdt', Number(e.target.value))} />
                            </div>
                            <div className="frow">
                                <label className="fl">{t('Free trial minutes for new shops')}</label>
                                <input className="inp" type="number" min="0" value={ccForm.data.free_trial_minutes} onChange={(e) => ccForm.setData('free_trial_minutes', Number(e.target.value))} />
                            </div>
                            <div className="frow">
                                <label className="fl">{t('Included agent seats per pack')}</label>
                                <input className="inp" type="number" min="1" value={ccForm.data.included_agent_seats} onChange={(e) => ccForm.setData('included_agent_seats', Number(e.target.value))} />
                            </div>
                        </div>

                        <div className="b" style={{ marginTop: 12, marginBottom: 8 }}>{t('Voice Minute Packages')}</div>
                        <div className="space-y-2">
                            {(ccForm.data.packages || []).map((pk, idx) => (
                                <div className="rule-card setx-cc-pack" key={pk.id || idx}>
                                    <input className="inp" value={pk.name} onChange={(e) => updateCcPack(idx, { name: e.target.value })} placeholder={t('Pack name')} />
                                    <input className="inp" type="number" min="1" value={pk.minutes} onChange={(e) => updateCcPack(idx, { minutes: Number(e.target.value) })} placeholder={t('Minutes')} />
                                    <input className="inp" type="number" min="0" value={pk.price_bdt} onChange={(e) => updateCcPack(idx, { price_bdt: Number(e.target.value) })} placeholder={t('Price ৳')} />
                                    <button
                                        type="button"
                                        className={`switch ${pk.active ? 'on' : ''}`}
                                        aria-label="toggle pack active"
                                        onClick={() => updateCcPack(idx, { active: !pk.active })}
                                    />
                                </div>
                            ))}
                        </div>
                        <div className="flex mt16" style={{ gap: 8 }}>
                            <button type="button" className="btn" onClick={addCcPack}>
                                <Plus size={14} aria-hidden="true" />
                                <span>{t('Add Minute Pack')}</span>
                            </button>
                            <span className="spacer" />
                            <button type="submit" className="btn pri" disabled={ccForm.processing}>{t('Save Call Center Rates')}</button>
                        </div>
                    </form>

                    <form
                        className="card setx-card"
                        onSubmit={(e) => {
                            e.preventDefault();
                            aiLimitsForm.post('/admin/settings/ai-limits', { preserveScroll: true });
                        }}
                    >
                        <div className="sx-card-head">
                            <div className="sx-card-head-left">
                                <span className="sx-icon-box"><ShieldCheck size={17} aria-hidden="true" /></span>
                                <div>
                                    <h3>{t('Platform AI Quota & Guardrails')}</h3>
                                    <div className="card-sub">
                                        {t('Stored reference defaults. Live per-seller daily LLM caps are enforced from AI Integration > Seller Limits.')}
                                    </div>
                                </div>
                            </div>
                            <span className="sx-pill is-warn">{t('Stored Config')}</span>
                        </div>
                        <div className="setx-form2">
                            <div className="frow">
                                <label className="fl">{t('Default daily AI calls per shop (0 = unlimited)')}</label>
                                <input className="inp" type="number" min="0" value={aiLimitsForm.data.default_daily_shop_cap} onChange={(e) => aiLimitsForm.setData('default_daily_shop_cap', Number(e.target.value))} />
                            </div>
                            <div className="frow">
                                <label className="fl">{t('Max free-tier shops per owner')}</label>
                                <input className="inp" type="number" min="1" value={aiLimitsForm.data.max_shops_free_tier} onChange={(e) => aiLimitsForm.setData('max_shops_free_tier', Number(e.target.value))} />
                            </div>
                        </div>
                        <SwitchRow
                            title="Allow sellers to teach custom shop Q&A rules"
                            desc="When off, sellers rely only on core stock/delivery/price rules without adding custom training notes."
                            checked={!!aiLimitsForm.data.allow_custom_seller_prompts}
                            onToggle={() => aiLimitsForm.setData('allow_custom_seller_prompts', !aiLimitsForm.data.allow_custom_seller_prompts)}
                        />
                        <div className="setx-save">
                            <span className="spacer" />
                            <button type="submit" className="btn pri" disabled={aiLimitsForm.processing}>{t('Save AI Quotas')}</button>
                        </div>
                    </form>
                </TabsPrimitive.Content>
            </TabsPrimitive.Root>
        </div>
    );
}
