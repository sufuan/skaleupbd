import { useRef, useState } from 'react';
import { Head, useForm } from '@inertiajs/react';
import { Image as ImageIcon, Palette, Radio, Save, Upload, X } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { PageHeader } from '@/Components/UI/DesignSystem';
import PasswordInput from '@/Components/PasswordInput';
import { t } from '@/lib/i18n';

export default function Branding({ sf = {}, branding = {}, charges = {}, imageUsageMb = 0, imageQuotaMb = 100 }) {
    const form = useForm({
        display_name: branding.display_name || '',
        theme_color: branding.theme_color || '#4F46E5',
        pixel_id: branding.pixel_id || '',
        ga4_id: branding.ga4_id || '',
        footer_text: branding.footer_text || '',
        capi_token: '',
        delivery_inside: charges.delivery_inside ?? 60,
        delivery_outside: charges.delivery_outside ?? 120,
        logo: null,
        remove_logo: false,
    });
    const fileRef = useRef(null);
    const [logoPreview, setLogoPreview] = useState(branding.logoUrl || null);

    const quotaPct = imageQuotaMb > 0 ? Math.min(100, Math.round((Number(imageUsageMb || 0) / Number(imageQuotaMb)) * 100)) : 0;

    const submit = (e) => {
        e.preventDefault();
        form.post('/storefront/branding', { preserveScroll: true, forceFormData: true });
    };

    return (
        <AppLayout title={t('Branding & Tracking')}>
            <Head title={t('Branding & Tracking')} />
            <div className="sf-page sf-settings-wrap">
                <PageHeader
                    title={t('Branding & Tracking')}
                    subtitle={t('Shop identity, logo, delivery charges, and Meta / GA4 conversion tracking')}
                    action={(
                        <button type="button" className="sn-btn sn-btn-pri" onClick={submit} disabled={form.processing}>
                            <Save size={15} aria-hidden="true" />
                            <span>{form.processing ? t('Saving…') : t('Save branding')}</span>
                        </button>
                    )}
                />

                <form onSubmit={submit} className="grid items-start gap-4 lg:grid-cols-2">
                    <section className="grid gap-4 rounded-xl border border-[var(--line)] bg-[var(--surf)] p-5">
                        <div className="flex items-center gap-2 border-b border-[var(--line)] pb-3">
                            <Palette size={17} className="text-[var(--pri)]" aria-hidden="true" />
                            <h2 className="text-[15.5px] font-bold text-[var(--ink)]">{t('Shop branding')}</h2>
                        </div>

                        <div className="grid gap-1.5">
                            <label className="text-[13px] font-semibold text-[var(--ink)]">{t('Shop display name')}</label>
                            <input
                                className="sn-input"
                                value={form.data.display_name}
                                onChange={(e) => form.setData('display_name', e.target.value)}
                                required
                                maxLength={80}
                            />
                        </div>

                        <div className="grid gap-2">
                            <label className="text-[13px] font-semibold text-[var(--ink)]">{t('Logo')}</label>
                            <div className="flex flex-wrap items-center gap-3">
                                {logoPreview ? (
                                    <img
                                        src={logoPreview}
                                        alt=""
                                        className="h-14 w-14 rounded-xl border border-[var(--line)] object-cover"
                                    />
                                ) : (
                                    <div className="flex h-14 w-14 items-center justify-center rounded-xl border border-dashed border-[var(--line)] bg-[var(--surf2)] text-[var(--mut)]">
                                        <ImageIcon size={20} aria-hidden="true" />
                                    </div>
                                )}
                                <input
                                    ref={fileRef}
                                    type="file"
                                    accept="image/*"
                                    className="hidden"
                                    onChange={(e) => {
                                        const f = e.target.files?.[0];
                                        if (f) {
                                            form.setData('logo', f);
                                            form.setData('remove_logo', false);
                                            setLogoPreview(URL.createObjectURL(f));
                                        }
                                    }}
                                />
                                <button type="button" className="sn-btn sn-btn-sm" onClick={() => fileRef.current?.click()}>
                                    <Upload size={14} aria-hidden="true" />
                                    <span>{t('Upload logo')}</span>
                                </button>
                                {logoPreview && (
                                    <button
                                        type="button"
                                        className="sn-btn sn-btn-sm"
                                        onClick={() => {
                                            form.setData('remove_logo', true);
                                            form.setData('logo', null);
                                            setLogoPreview(null);
                                        }}
                                    >
                                        <X size={14} aria-hidden="true" />
                                        <span>{t('Remove')}</span>
                                    </button>
                                )}
                            </div>
                            <div className="grid gap-1">
                                <div className="text-[12.5px] text-[var(--mut)] sn-num">
                                    {t('Images are converted to WebP. Storage used:')} {imageUsageMb} / {imageQuotaMb} MB ({quotaPct}%)
                                </div>
                                <div className="h-1.5 w-full overflow-hidden rounded-full bg-[var(--surf2)]">
                                    <div
                                        className="h-full rounded-full bg-[var(--pri)]"
                                        style={{ width: `${quotaPct}%` }}
                                    />
                                </div>
                            </div>
                        </div>

                        <div className="grid gap-1.5">
                            <label className="text-[13px] font-semibold text-[var(--ink)]">{t('Theme colour')}</label>
                            <div className="flex items-center gap-2.5">
                                <input
                                    type="color"
                                    value={form.data.theme_color}
                                    onChange={(e) => form.setData('theme_color', e.target.value)}
                                    className="h-10 w-14 cursor-pointer rounded-lg border border-[var(--line)] bg-[var(--surf)] p-1"
                                    aria-label={t('Pick theme colour')}
                                />
                                <input
                                    className="sn-input sn-mono max-w-[140px]"
                                    value={form.data.theme_color}
                                    onChange={(e) => form.setData('theme_color', e.target.value)}
                                />
                            </div>
                        </div>

                        <div className="grid gap-1.5">
                            <label className="text-[13px] font-semibold text-[var(--ink)]">{t('Footer text (optional)')}</label>
                            <input
                                className="sn-input"
                                value={form.data.footer_text}
                                onChange={(e) => form.setData('footer_text', e.target.value)}
                                maxLength={300}
                                placeholder={t('e.g. a phone number or address line')}
                            />
                        </div>

                        <div className="grid gap-3 sm:grid-cols-2">
                            <div className="grid gap-1.5">
                                <label className="text-[13px] font-semibold text-[var(--ink)]">{t('Delivery charge — inside Dhaka (৳)')}</label>
                                <input
                                    className="sn-input sn-num"
                                    type="number"
                                    min="0"
                                    step="1"
                                    value={form.data.delivery_inside}
                                    onChange={(e) => form.setData('delivery_inside', e.target.value)}
                                    required
                                />
                            </div>
                            <div className="grid gap-1.5">
                                <label className="text-[13px] font-semibold text-[var(--ink)]">{t('Delivery charge — outside Dhaka (৳)')}</label>
                                <input
                                    className="sn-input sn-num"
                                    type="number"
                                    min="0"
                                    step="1"
                                    value={form.data.delivery_outside}
                                    onChange={(e) => form.setData('delivery_outside', e.target.value)}
                                    required
                                />
                            </div>
                        </div>
                    </section>

                    <section className="grid gap-4 rounded-xl border border-[var(--line)] bg-[var(--surf)] p-5">
                        <div className="flex items-center gap-2 border-b border-[var(--line)] pb-3">
                            <Radio size={17} className="text-[var(--pri)]" aria-hidden="true" />
                            <h2 className="text-[15.5px] font-bold text-[var(--ink)]">{t('Ad tracking')}</h2>
                        </div>

                        <p className="text-[13.5px] leading-relaxed text-[var(--mut)]">
                            {t('PageView, ViewContent, InitiateCheckout and Purchase events fire from your storefront. Browser and server events share one event ID, so Meta counts each purchase once.')}
                        </p>

                        <div className="grid gap-1.5">
                            <label className="text-[13px] font-semibold text-[var(--ink)]">{t('Meta Pixel ID')}</label>
                            <input
                                className="sn-input sn-mono"
                                value={form.data.pixel_id}
                                onChange={(e) => form.setData('pixel_id', e.target.value)}
                                placeholder="123456789012345"
                                maxLength={40}
                            />
                        </div>

                        <div className="grid gap-1.5">
                            <div className="flex items-center justify-between gap-2">
                                <label className="text-[13px] font-semibold text-[var(--ink)]">{t('Meta Conversions API token')}</label>
                                {branding.capi_token_set && (
                                    <span className="sf-badge sf-badge-ok">{t('Saved')}</span>
                                )}
                            </div>
                            <PasswordInput
                                className="sn-input sn-mono"
                                autoComplete="new-password"
                                value={form.data.capi_token}
                                onChange={(e) => form.setData('capi_token', e.target.value)}
                                placeholder={branding.capi_token_set ? t('Saved — leave blank to keep') : t('Paste the token from Meta Events Manager')}
                                maxLength={500}
                            />
                        </div>

                        <div className="grid gap-1.5">
                            <label className="text-[13px] font-semibold text-[var(--ink)]">{t('GA4 measurement ID')}</label>
                            <input
                                className="sn-input sn-mono"
                                value={form.data.ga4_id}
                                onChange={(e) => form.setData('ga4_id', e.target.value)}
                                placeholder="G-XXXXXXXXXX"
                                maxLength={40}
                            />
                        </div>

                        <div className="pt-2">
                            <button type="submit" className="sn-btn sn-btn-pri" disabled={form.processing}>
                                <Save size={15} aria-hidden="true" />
                                <span>{form.processing ? t('Saving…') : t('Save branding')}</span>
                            </button>
                        </div>
                    </section>
                </form>
            </div>
        </AppLayout>
    );
}
