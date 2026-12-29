import { Head, router, useForm } from '@inertiajs/react';
import PasswordInput from '@/Components/PasswordInput';
import {
    Activity,
    AlertTriangle,
    CheckCircle2,
    Copy,
    Globe,
    Image as ImageIcon,
    MessageSquare,
    Palette,
    Phone,
    RefreshCw,
    Trash2,
    Truck,
} from 'lucide-react';
import { useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import DomainLocked from './DomainLocked';

function csrf() {
    return document.querySelector('meta[name="csrf-token"]')?.content || '';
}

const DEFAULT_COLORS = ['#411550', '#1B4332', '#1E3A5F', '#8B1E3F', '#B45309', '#111827'];

export default function Settings({
    sf = {},
    identity: identityIn = {},
    contact: contactIn = {},
    tracking: trackingIn = {},
    charges = {},
    presetColors = [],
    imageUsageMb = 0,
    imageQuotaMb = 50,
    state = {},
    domains = [],
    reports = [],
    pageConnected = false,
}) {
    const swatches = Array.isArray(presetColors) && presetColors.length > 0 ? presetColors : DEFAULT_COLORS;
    const [logoUrl, setLogoUrl] = useState(identityIn.logoUrl || null);
    const [logoMsg, setLogoMsg] = useState('');
    const [savedSection, setSavedSection] = useState('');
    const [sectionError, setSectionError] = useState('');
    const [copiedDns, setCopiedDns] = useState('');

    const identityForm = useForm({
        section: 'identity',
        display_name: identityIn.display_name || '',
        theme_color: identityIn.theme_color || '#411550',
    });

    const contactForm = useForm({
        section: 'contact',
        phone: contactIn.phone || '',
        whatsapp: contactIn.whatsapp || '',
        facebook: contactIn.facebook || '',
        address: contactIn.address || '',
        return_policy: contactIn.return_policy || '',
        footer_text: contactIn.footer_text || '',
    });

    const deliveryForm = useForm({
        section: 'delivery',
        delivery_inside: charges.delivery_inside ?? 60,
        delivery_outside: charges.delivery_outside ?? 120,
    });

    const trackingForm = useForm({
        section: 'tracking',
        pixel_id: trackingIn.pixel_id || '',
        capi_token: '',
        ga4_id: trackingIn.ga4_id || '',
    });

    const domainForm = useForm({
        domain: '',
    });

    const submitSection = (form, key) => (e) => {
        e.preventDefault();
        form.post('/storefront/settings', {
            preserveScroll: true,
            onSuccess: (pg) => {
                const err = pg?.props?.flash?.error;
                setSectionError(err || '');
                if (!err) {
                    setSavedSection(key);
                    setTimeout(() => setSavedSection(''), 2400);
                }
            },
            onError: (errors) => setSectionError(Object.values(errors || {})[0] || t('Not saved. Please check the form.')),
        });
    };

    const uploadLogo = async (e) => {
        const file = e.target.files?.[0];
        if (!file) return;
        setLogoMsg(t('Uploading...'));
        try {
            const fd = new FormData();
            fd.append('logo', file);
            const res = await fetch('/storefront/logo', {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': csrf(), Accept: 'application/json' },
                body: fd,
            });
            if (res.ok) {
                const json = await res.json();
                if (json.url) setLogoUrl(json.url);
                setLogoMsg(t('Logo updated'));
            } else {
                setLogoMsg(t('Logo was not uploaded. Please try another image.'));
            }
        } catch {
            setLogoMsg(t('Logo was not uploaded. Please try again.'));
        }
    };

    const addDomain = (e) => {
        e.preventDefault();
        if (!domainForm.data.domain.trim()) return;
        domainForm.post('/storefront/domains', {
            preserveScroll: true,
            onSuccess: () => domainForm.reset('domain'),
        });
    };

    const copyDnsVal = async (key, val) => {
        try {
            await navigator.clipboard.writeText(val);
        } catch {
            // ignore
        }
        setCopiedDns(key);
        setTimeout(() => setCopiedDns(''), 1500);
    };

    const domainList = Array.isArray(domains) ? domains : [];
    const reportList = Array.isArray(reports) ? reports : [];
    const quotaPct = imageQuotaMb > 0 ? Math.min(100, Math.round((Number(imageUsageMb) / Number(imageQuotaMb)) * 100)) : 0;

    return (
        <AppLayout>
            <Head title={t('Store Settings')} />

            <div className="sf-page sf-settings-wrap">
                <div className="sf-head">
                    <div>
                        <h1 className="sf-title">{t('Store Settings')}</h1>
                        <p className="sf-sub">
                            {t('Manage your shop identity, delivery charges, custom domain DNS verification, and conversion tracking.')}
                        </p>
                    </div>
                    {state?.mode && (
                        <span className="sf-badge sf-badge-neutral">
                            {t('Mode')}: {t(state.mode)}
                        </span>
                    )}
                </div>

                {sf.domainLocked && <DomainLocked />}
                {sectionError && (
                    <div className="sf-alert sf-alert-danger" role="alert">{sectionError}</div>
                )}

                <div className="sf-settings-grid">
                    {/* 1. Shop Identity & Theme Color */}
                    <section className="sn-card sf-section-card">
                        <div className="sf-sec-head">
                            <Palette size={17} strokeWidth={1.9} aria-hidden="true" />
                            <h2 className="sf-card-title">{t('Shop Identity')}</h2>
                        </div>
                        <form onSubmit={submitSection(identityForm, 'identity')} className="sf-form-stack">
                            <div className="sf-field">
                                <label className="sf-lbl" htmlFor="sf-display-name">{t('Shop display name')}</label>
                                <input
                                    id="sf-display-name"
                                    className="sn-input"
                                    value={identityForm.data.display_name}
                                    onChange={(e) => identityForm.setData('display_name', e.target.value)}
                                    placeholder={t('Your shop name shown to customers')}
                                />
                            </div>

                            <div className="sf-field">
                                <span className="sf-lbl">{t('Shop logo')}</span>
                                <div className="sf-logo-row">
                                    <div className="sf-logo-preview">
                                        {logoUrl ? (
                                            <img src={logoUrl} alt={identityForm.data.display_name || 'Logo'} />
                                        ) : (
                                            <ImageIcon size={20} strokeWidth={1.7} aria-hidden="true" />
                                        )}
                                    </div>
                                    <div>
                                        <label className="sn-btn sn-btn-secondary sn-btn-sm" style={{ cursor: 'pointer' }}>
                                            <span>{t('Upload logo')}</span>
                                            <input type="file" accept="image/*" onChange={uploadLogo} style={{ display: 'none' }} />
                                        </label>
                                        {logoMsg && <div className="sf-muted sf-sm" style={{ marginTop: 4 }}>{logoMsg}</div>}
                                    </div>
                                </div>
                            </div>

                            <div className="sf-field">
                                <span className="sf-lbl">{t('Brand theme color')}</span>
                                <div className="sf-swatches">
                                    {swatches.map((hex) => (
                                        <button
                                            key={hex}
                                            type="button"
                                            className={`sf-swatch ${identityForm.data.theme_color === hex ? 'active' : ''}`}
                                            style={{ background: hex }}
                                            onClick={() => identityForm.setData('theme_color', hex)}
                                            aria-label={hex}
                                        />
                                    ))}
                                    <input
                                        type="color"
                                        className="sf-color-picker"
                                        value={identityForm.data.theme_color || '#411550'}
                                        onChange={(e) => identityForm.setData('theme_color', e.target.value)}
                                        aria-label={t('Custom color')}
                                    />
                                </div>
                            </div>

                            <div className="sf-quota-bar">
                                <div className="sf-quota-row">
                                    <span className="sf-muted sf-sm">{t('Image storage used')}</span>
                                    <span className="sf-sm">
                                        {toLocaleDigits(imageUsageMb)} MB / {toLocaleDigits(imageQuotaMb)} MB
                                    </span>
                                </div>
                                <div className="sf-progress-track">
                                    <span style={{ width: `${quotaPct}%` }} />
                                </div>
                            </div>

                            <div className="sf-btn-row">
                                <button type="submit" className="sn-btn sn-btn-primary" disabled={identityForm.processing}>
                                    {t('Save identity')}
                                </button>
                                {savedSection === 'identity' && <span className="sf-saved-txt">{t('Saved')}</span>}
                            </div>
                        </form>
                    </section>

                    {/* 2. Delivery Charges & COD */}
                    <section className="sn-card sf-section-card">
                        <div className="sf-sec-head">
                            <Truck size={17} strokeWidth={1.9} aria-hidden="true" />
                            <h2 className="sf-card-title">{t('Delivery charges & Cash on Delivery')}</h2>
                        </div>
                        <p className="sf-muted sf-sm" style={{ marginTop: 0 }}>
                            {t('Shown clearly on every product page and added once per COD order at checkout.')}
                        </p>
                        <form onSubmit={submitSection(deliveryForm, 'delivery')} className="sf-form-stack">
                            <div className="sf-grid-2">
                                <div className="sf-field">
                                    <label className="sf-lbl" htmlFor="sf-del-inside">{t('Inside Dhaka (BDT)')}</label>
                                    <input
                                        id="sf-del-inside"
                                        type="number"
                                        min="0"
                                        className="sn-input"
                                        value={deliveryForm.data.delivery_inside}
                                        onChange={(e) => deliveryForm.setData('delivery_inside', e.target.value)}
                                    />
                                </div>
                                <div className="sf-field">
                                    <label className="sf-lbl" htmlFor="sf-del-outside">{t('Outside Dhaka (BDT)')}</label>
                                    <input
                                        id="sf-del-outside"
                                        type="number"
                                        min="0"
                                        className="sn-input"
                                        value={deliveryForm.data.delivery_outside}
                                        onChange={(e) => deliveryForm.setData('delivery_outside', e.target.value)}
                                    />
                                </div>
                            </div>

                            <div className="sf-messenger-row">
                                <MessageSquare size={16} strokeWidth={1.9} aria-hidden="true" />
                                <div style={{ flex: 1 }}>
                                    <strong>{t('Facebook Messenger chat button')}</strong>
                                    <div className="sf-muted sf-sm">
                                        {pageConnected
                                            ? t('Connected Facebook Page — customers can message you from your shop.')
                                            : t('Connect your Facebook Page in Settings to show a Messenger button.')}
                                    </div>
                                </div>
                                <span className={`sf-badge ${pageConnected ? 'sf-badge-ok' : 'sf-badge-neutral'}`}>
                                    {pageConnected ? t('Connected') : t('Not connected')}
                                </span>
                            </div>

                            <div className="sf-btn-row">
                                <button type="submit" className="sn-btn sn-btn-primary" disabled={deliveryForm.processing}>
                                    {t('Save delivery charges')}
                                </button>
                                {savedSection === 'delivery' && <span className="sf-saved-txt">{t('Saved')}</span>}
                            </div>
                        </form>
                    </section>

                    {/* 3. Custom Domain & DNS Verification */}
                    <section className="sn-card sf-section-card sf-span-2">
                        <div className="sf-sec-head">
                            <Globe size={17} strokeWidth={1.9} aria-hidden="true" />
                            <h2 className="sf-card-title">{t('Shop address & Custom Domain')}</h2>
                        </div>
                        <div className="sf-subdomain-banner">
                            <div>
                                <div className="sf-muted sf-sm">{t('Free Scalenow Bd Subdomain')}</div>
                                <strong dir="ltr">{sf.subdomainUrl || t('Not set yet')}</strong>
                            </div>
                            <span className="sf-badge sf-badge-ok">{t('Free forever')}</span>
                        </div>

                        <form onSubmit={addDomain} className="sf-domain-form">
                            <input
                                className="sn-input"
                                type="text"
                                dir="ltr"
                                placeholder="shop.yourdomain.com"
                                value={domainForm.data.domain}
                                onChange={(e) => domainForm.setData('domain', e.target.value)}
                                aria-label={t('Custom domain')}
                            />
                            <button type="submit" className="sn-btn sn-btn-primary" disabled={domainForm.processing || !domainForm.data.domain.trim()}>
                                {t('Add custom domain')}
                            </button>
                        </form>

                        {domainList.length > 0 && (
                            <div className="sf-domain-list">
                                {domainList.map((d) => {
                                    const st = String(d.status || 'pending').toLowerCase();
                                    return (
                                        <div key={d.id} className="sf-domain-card">
                                            <div className="sf-domain-top">
                                                <div className="sf-cell-main">
                                                    <strong dir="ltr">{d.domain}</strong>
                                                    {d.isPrimary && <span className="sf-badge sf-badge-pri">{t('Primary')}</span>}
                                                    <span className={`sf-badge ${st === 'active' ? 'sf-badge-ok' : st === 'verified' ? 'sf-badge-info' : 'sf-badge-warn'}`}>
                                                        {st === 'active' ? t('Active') : st === 'verified' ? t('DNS verified · Awaiting SSL') : t('Pending DNS')}
                                                    </span>
                                                </div>
                                                <div className="sf-row-actions">
                                                    {st !== 'active' && (
                                                        <button
                                                            type="button"
                                                            className="sn-btn sn-btn-secondary sn-btn-xs"
                                                            onClick={() => router.post(`/storefront/domains/${d.id}/verify`, {}, { preserveScroll: true })}
                                                        >
                                                            <RefreshCw size={12} strokeWidth={2} aria-hidden="true" />
                                                            <span>{t('Check now')}</span>
                                                        </button>
                                                    )}
                                                    {st === 'active' && !d.isPrimary && (
                                                        <button
                                                            type="button"
                                                            className="sn-btn sn-btn-secondary sn-btn-xs"
                                                            onClick={() => router.post(`/storefront/domains/${d.id}/primary`, {}, { preserveScroll: true })}
                                                        >
                                                            {t('Make main')}
                                                        </button>
                                                    )}
                                                    <button
                                                        type="button"
                                                        className="sn-btn sn-btn-ghost sn-btn-xs sf-danger-icon"
                                                        onClick={() => router.delete(`/storefront/domains/${d.id}`, { preserveScroll: true })}
                                                    >
                                                        <Trash2 size={13} strokeWidth={2} aria-hidden="true" />
                                                        <span>{t('Remove')}</span>
                                                    </button>
                                                </div>
                                            </div>

                                            {st !== 'active' && (
                                                <div className="sf-dns-steps">
                                                    <div className="sf-dns-step-title">{t('Add these 2 DNS records at your domain provider (Namecheap, Cloudflare, GoDaddy, etc.):')}</div>
                                                    <div className="sf-dns-grid">
                                                        <div className="sf-dns-rec">
                                                            <span className="sf-dns-type">TXT</span>
                                                            <div>
                                                                <div className="sf-muted sf-sm">{t('Host')}: <code dir="ltr">_scalenow-verify</code></div>
                                                                <div className="sf-dns-val" dir="ltr">{d.txtValue || sf.domainTxtToken || 'scalenow-verify=pending'}</div>
                                                            </div>
                                                            <button
                                                                type="button"
                                                                className="sn-btn sn-btn-ghost sn-btn-xs"
                                                                onClick={() => copyDnsVal(`txt-${d.id}`, d.txtValue || sf.domainTxtToken || '')}
                                                            >
                                                                <Copy size={12} strokeWidth={2} aria-hidden="true" />
                                                                <span>{copiedDns === `txt-${d.id}` ? t('Copied') : t('Copy')}</span>
                                                            </button>
                                                        </div>
                                                        <div className="sf-dns-rec">
                                                            <span className="sf-dns-type">CNAME / A</span>
                                                            <div>
                                                                <div className="sf-muted sf-sm">{t('Target CNAME')}: <code dir="ltr">{sf.cnameTarget || 'shops.scalenowbd.com'}</code></div>
                                                                <div className="sf-muted sf-sm">{t('Or A Record IP')}: <code dir="ltr">{sf.serverIp || '103.148.15.42'}</code></div>
                                                            </div>
                                                            <button
                                                                type="button"
                                                                className="sn-btn sn-btn-ghost sn-btn-xs"
                                                                onClick={() => copyDnsVal(`cname-${d.id}`, sf.cnameTarget || 'shops.scalenowbd.com')}
                                                            >
                                                                <Copy size={12} strokeWidth={2} aria-hidden="true" />
                                                                <span>{copiedDns === `cname-${d.id}` ? t('Copied') : t('Copy')}</span>
                                                            </button>
                                                        </div>
                                                    </div>
                                                </div>
                                            )}
                                        </div>
                                    );
                                })}
                            </div>
                        )}
                    </section>

                    {/* 4. Contact & Policies */}
                    <section className="sn-card sf-section-card">
                        <div className="sf-sec-head">
                            <Phone size={17} strokeWidth={1.9} aria-hidden="true" />
                            <h2 className="sf-card-title">{t('Contact & Return Policy')}</h2>
                        </div>
                        <form onSubmit={submitSection(contactForm, 'contact')} className="sf-form-stack">
                            <div className="sf-grid-2">
                                <div className="sf-field">
                                    <label className="sf-lbl" htmlFor="sf-phone">{t('Shop phone')}</label>
                                    <input
                                        id="sf-phone"
                                        className="sn-input"
                                        dir="ltr"
                                        value={contactForm.data.phone}
                                        onChange={(e) => contactForm.setData('phone', e.target.value)}
                                        placeholder="017XXXXXXXX"
                                    />
                                </div>
                                <div className="sf-field">
                                    <label className="sf-lbl" htmlFor="sf-wa">{t('WhatsApp number')}</label>
                                    <input
                                        id="sf-wa"
                                        className="sn-input"
                                        dir="ltr"
                                        value={contactForm.data.whatsapp}
                                        onChange={(e) => contactForm.setData('whatsapp', e.target.value)}
                                        placeholder="017XXXXXXXX"
                                    />
                                </div>
                            </div>
                            <div className="sf-field">
                                <label className="sf-lbl" htmlFor="sf-fb">{t('Facebook page URL')}</label>
                                <input
                                    id="sf-fb"
                                    className="sn-input"
                                    dir="ltr"
                                    value={contactForm.data.facebook}
                                    onChange={(e) => contactForm.setData('facebook', e.target.value)}
                                    placeholder="https://facebook.com/yourpage"
                                />
                            </div>
                            <div className="sf-field">
                                <label className="sf-lbl" htmlFor="sf-address">{t('Shop address')}</label>
                                <input
                                    id="sf-address"
                                    className="sn-input"
                                    value={contactForm.data.address}
                                    onChange={(e) => contactForm.setData('address', e.target.value)}
                                    placeholder={t('House, Road, Area, Dhaka')}
                                />
                            </div>
                            <div className="sf-field">
                                <label className="sf-lbl" htmlFor="sf-return">{t('Return policy')}</label>
                                <textarea
                                    id="sf-return"
                                    className="sn-input"
                                    rows={2}
                                    value={contactForm.data.return_policy}
                                    onChange={(e) => contactForm.setData('return_policy', e.target.value)}
                                />
                            </div>
                            <div className="sf-field">
                                <label className="sf-lbl" htmlFor="sf-footer">{t('Footer note')}</label>
                                <input
                                    id="sf-footer"
                                    className="sn-input"
                                    value={contactForm.data.footer_text}
                                    onChange={(e) => contactForm.setData('footer_text', e.target.value)}
                                />
                            </div>
                            <div className="sf-btn-row">
                                <button type="submit" className="sn-btn sn-btn-primary" disabled={contactForm.processing}>
                                    {t('Save contact info')}
                                </button>
                                {savedSection === 'contact' && <span className="sf-saved-txt">{t('Saved')}</span>}
                            </div>
                        </form>
                    </section>

                    {/* 5. Pixel, CAPI & GA4 Tracking */}
                    <section className="sn-card sf-section-card">
                        <div className="sf-sec-head">
                            <Activity size={17} strokeWidth={1.9} aria-hidden="true" />
                            <h2 className="sf-card-title">{t('Tracking — Meta Pixel, CAPI & GA4')}</h2>
                        </div>
                        <p className="sf-muted sf-sm" style={{ marginTop: 0 }}>
                            {t('Track PageView, AddToCart, InitiateCheckout, and Purchase events cleanly with UTM parameters preserved.')}
                        </p>
                        <form onSubmit={submitSection(trackingForm, 'tracking')} className="sf-form-stack">
                            <div className="sf-field">
                                <label className="sf-lbl" htmlFor="sf-pixel">{t('Meta Pixel ID')}</label>
                                <input
                                    id="sf-pixel"
                                    className="sn-input"
                                    dir="ltr"
                                    value={trackingForm.data.pixel_id}
                                    onChange={(e) => trackingForm.setData('pixel_id', e.target.value)}
                                    placeholder="123456789012345"
                                />
                            </div>
                            <div className="sf-field">
                                <label className="sf-lbl" htmlFor="sf-capi">
                                    {t('Meta Conversions API (CAPI) Token')}
                                    {trackingIn.capi_token_set && (
                                        <span className="sf-badge sf-badge-ok" style={{ marginLeft: 8 }}>
                                            <CheckCircle2 size={11} strokeWidth={2.2} aria-hidden="true" />
                                            <span>{t('Configured')}</span>
                                        </span>
                                    )}
                                </label>
                                <PasswordInput
                                    id="sf-capi"
                                    className="sn-input"
                                    dir="ltr"
                                    value={trackingForm.data.capi_token}
                                    onChange={(e) => trackingForm.setData('capi_token', e.target.value)}
                                    placeholder={trackingIn.capi_token_set ? t('Leave blank to keep existing token') : 'EAAG...'}
                                    autoComplete="new-password"
                                />
                            </div>
                            <div className="sf-field">
                                <label className="sf-lbl" htmlFor="sf-ga4">{t('Google Analytics 4 (GA4) Measurement ID')}</label>
                                <input
                                    id="sf-ga4"
                                    className="sn-input"
                                    dir="ltr"
                                    value={trackingForm.data.ga4_id}
                                    onChange={(e) => trackingForm.setData('ga4_id', e.target.value)}
                                    placeholder="G-XXXXXXXXXX"
                                />
                            </div>
                            <div className="sf-btn-row">
                                <button type="submit" className="sn-btn sn-btn-primary" disabled={trackingForm.processing}>
                                    {t('Save tracking')}
                                </button>
                                {savedSection === 'tracking' && <span className="sf-saved-txt">{t('Saved')}</span>}
                            </div>
                        </form>
                    </section>

                    {/* 6. Shop Reports (only if any reports exist) */}
                    {reportList.length > 0 && (
                        <section className="sn-card sf-section-card sf-span-2">
                            <div className="sf-sec-head">
                                <AlertTriangle size={17} strokeWidth={1.9} aria-hidden="true" />
                                <h2 className="sf-card-title">{t('Customer reports on your shop')}</h2>
                            </div>
                            <div className="sf-table-wrap">
                                <table className="sf-table">
                                    <thead>
                                        <tr>
                                            <th>{t('Date')}</th>
                                            <th>{t('Reason')}</th>
                                            <th>{t('Status')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {reportList.map((r) => (
                                            <tr key={r.id}>
                                                <td className="sf-sm sf-muted">{r.created}</td>
                                                <td>{r.reason}</td>
                                                <td>
                                                    <span className={`sf-badge ${r.status === 'open' ? 'sf-badge-warn' : 'sf-badge-ok'}`}>
                                                        {t(r.status)}
                                                    </span>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </section>
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
