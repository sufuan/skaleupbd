import { Link, useForm, usePage } from '@inertiajs/react';
import PasswordInput from '@/Components/PasswordInput';
import { useEffect, useMemo, useState } from 'react';
import {
    AlertTriangle,
    ArrowUpRight,
    Bot,
    CheckCircle2,
    Globe,
    Headphones,
    LayoutTemplate,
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

export function PlatformServicesSettings({ platformDynamic }) {
    const dyn = platformDynamic || DEFAULT_PLATFORM_DYNAMIC;
    const smsForm = useForm({
        ...DEFAULT_PLATFORM_DYNAMIC.sms_otp,
        ...(dyn.sms_otp || {}),
        rate_bdt: Number(dyn.sms_otp?.rate_paisa ?? 0) > 0 ? (Number(dyn.sms_otp.rate_paisa) / 100).toFixed(2) : '',
        api_key: '',
    });
    const courierForm = useForm({
        ...DEFAULT_PLATFORM_DYNAMIC.courier_platform,
        ...(dyn.courier_platform || {}),
        central_fraud_api_key: '',
        central_fraud_api_secret: '',
    });
    const ccForm = useForm({
        ...DEFAULT_PLATFORM_DYNAMIC.call_center_pricing,
        ...(dyn.call_center_pricing || {}),
    });
    const aiLimitsForm = useForm({
        ...DEFAULT_PLATFORM_DYNAMIC.ai_limits,
        ...(dyn.ai_limits || {}),
    });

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

    return (
        <div className="space-y-4">
            {/* SMS & OTP Platform Gateway */}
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
                    <span className="sx-pill is-ok">{t('Live Active')}</span>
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

            {/* Courier Platform Controls */}
            <form
                className="card setx-card"
                onSubmit={(e) => {
                    e.preventDefault();
                    courierForm.post('/admin/settings/courier-platform', {
                        preserveScroll: true,
                        onSuccess: () => courierForm.reset('central_fraud_api_key', 'central_fraud_api_secret'),
                    });
                }}
            >
                <div className="sx-card-head">
                    <div className="sx-card-head-left">
                        <span className="sx-icon-box"><Truck size={17} aria-hidden="true" /></span>
                        <div>
                            <h3>{t('Courier Platform Settings')}</h3>
                            <div className="card-sub">
                                {t('Default courier visibility and shared webhook preferences stored for future multi-tenant policy enforcement.')}
                            </div>
                        </div>
                    </div>
                    <span className="sx-pill is-warn">{t('Stored Config')}</span>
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

                <div style={{ marginTop: 14, paddingTop: 14, borderTop: '1px solid var(--line)' }}>
                    <div className="flex items-center justify-between gap-2 flex-wrap mb-2">
                        <div>
                            <div className="b">{t('Central Fraud Checker (Priority 1) & Seller Fallback')}</div>
                            <div className="sm mut">
                                {t('Every fraud check tries the Central API first, then falls back to explicitly opted-in seller Steadfast accounts if unavailable or quota-exhausted.')}
                            </div>
                        </div>
                        <span className="sx-pill is-ok">
                            {t('Opted-in Fallback Pool')}: {toLocaleDigits(dyn.courier_platform?.shared_fallback_pool_count ?? 0)}
                        </span>
                    </div>
                    <SwitchRow
                        title="Enable Platform Central Fraud Checker"
                        desc="Always attempted first before any authorized seller fallback credential."
                        checked={courierForm.data.central_fraud_enabled !== false}
                        onToggle={() => courierForm.setData('central_fraud_enabled', !(courierForm.data.central_fraud_enabled !== false))}
                    />
                    <div className="setx-form2" style={{ marginTop: 10 }}>
                        <div className="frow">
                            <label className="fl">{t('Central Fraud Provider')}</label>
                            <select
                                className="inp"
                                value={courierForm.data.central_fraud_provider || 'steadfast'}
                                onChange={(e) => courierForm.setData('central_fraud_provider', e.target.value)}
                            >
                                <option value="steadfast">{t('Steadfast Central Fraud API (Default)')}</option>
                                <option value="custom_http">{t('Custom Central Aggregator HTTP API')}</option>
                            </select>
                        </div>
                        <div className="frow">
                            <label className="fl">{t('Central Endpoint URL (optional)')}</label>
                            <input
                                className="inp"
                                value={courierForm.data.central_fraud_endpoint || ''}
                                onChange={(e) => courierForm.setData('central_fraud_endpoint', e.target.value)}
                                placeholder="https://portal.packzy.com/api/v1/fraud_check/score/{phone}"
                            />
                        </div>
                        <div className="frow">
                            <label className="fl">{t('Central Fraud API Key')}</label>
                            <PasswordInput
                                className="inp"
                                autoComplete="new-password"
                                value={courierForm.data.central_fraud_api_key || ''}
                                onChange={(e) => courierForm.setData('central_fraud_api_key', e.target.value)}
                                placeholder={dyn.courier_platform?.central_fraud_api_key_set
                                    ? `${dyn.courier_platform?.central_fraud_api_key_masked || '••••'} — ${t('leave blank to keep')}`
                                    : t('Paste Central API Key')}
                            />
                        </div>
                        <div className="frow">
                            <label className="fl">{t('Central Fraud Secret Key')}</label>
                            <PasswordInput
                                className="inp"
                                autoComplete="new-password"
                                value={courierForm.data.central_fraud_api_secret || ''}
                                onChange={(e) => courierForm.setData('central_fraud_api_secret', e.target.value)}
                                placeholder={dyn.courier_platform?.central_fraud_api_secret_set
                                    ? `${dyn.courier_platform?.central_fraud_api_secret_masked || '••••'} — ${t('leave blank to keep')}`
                                    : t('Paste Central Secret Key')}
                            />
                        </div>
                    </div>
                </div>
                <div className="setx-save">
                    <span className="spacer" />
                    <button type="submit" className="btn pri" disabled={courierForm.processing}>{t('Save Courier Platform')}</button>
                </div>
            </form>

            {/* Call Center Rates & Minute Packages */}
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

            {/* AI Platform Limits */}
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
        </div>
    );
}
