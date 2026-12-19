import { Head, Link, router, usePage } from '@inertiajs/react';
import { ArrowLeft, Check, Eye, Globe, Link2, Maximize2, Minimize2, Save, Send } from 'lucide-react';
import { useCallback, useMemo, useRef, useState } from 'react';
import StorefrontBuilderFrame, { CustomerShopModal } from '@/Components/Storefront/StorefrontBuilderFrame';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import DomainLocked from './DomainLocked';

function csrf() {
    return document.querySelector('meta[name="csrf-token"]')?.content || '';
}

export default function Wizard({ sf = {}, shopName = '', onboarding = {}, presetColors = [], products = [] }) {
    const page = usePage();
    const { flash } = page.props || {};
    const frameRef = useRef(null);
    const [publishing, setPublishing] = useState(false);
    const [savingDraft, setSavingDraft] = useState(false);
    const [draftSaved, setDraftSaved] = useState(false);
    const [currentStep, setCurrentStep] = useState(() => Math.min(7, Math.max(1, Number(onboarding?.step || 1))));
    const [lastPayload, setLastPayload] = useState(() => (
        onboarding && typeof onboarding.payload === 'object' && onboarding.payload !== null
            ? onboarding.payload
            : {}
    ));
    const [shopPreviewOpen, setShopPreviewOpen] = useState(false);
    const [fullScreen, setFullScreen] = useState(false);

    const payload = onboarding && typeof onboarding.payload === 'object' && onboarding.payload !== null
        ? onboarding.payload
        : {};

    const initialStep = Math.min(7, Math.max(1, Number(onboarding?.step || 1)));
    const defaultColor = Array.isArray(presetColors) && presetColors.length > 0
        ? presetColors[0]
        : '#411550';

    const fromDomainCase = String(page.url || '').includes('case=domain')
        || (typeof window !== 'undefined' && window.location.search.includes('case=domain'));

    const hydration = useMemo(() => ({
        storeName: payload.name || shopName || 'Ruposhi Fashion BD',
        slug: payload.slug || sf.subdomain || '',
        themeColor: payload.color || defaultColor,
        products: Array.isArray(products) && products.length > 0 ? products : undefined,
        screen: 'wizard',
        step: initialStep,
    }), [payload.name, payload.slug, payload.color, shopName, sf.subdomain, defaultColor, products, initialStep]);

    const persistOnboarding = useCallback((step, nextPayload) => {
        try {
            return fetch('/storefront/onboarding', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf(), Accept: 'application/json' },
                body: JSON.stringify({ step, payload: nextPayload }),
            }).catch(() => {});
        } catch {
            return Promise.resolve();
        }
    }, []);

    const checkAvailability = useCallback((slug) => {
        if (!slug) return;
        try {
            fetch(`/storefront/availability?slug=${encodeURIComponent(slug)}`, {
                headers: { Accept: 'application/json' },
            }).catch(() => {});
        } catch {
            // ignore in offline preview
        }
    }, []);

    const handleLogoUpload = useCallback((file) => {
        if (!file) return;
        try {
            const fd = new FormData();
            fd.append('logo', file);
            fetch('/storefront/logo', {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': csrf(), Accept: 'application/json' },
                body: fd,
            }).catch(() => {});
        } catch {
            // ignore
        }
    }, []);

    const handleSaveDraft = useCallback(async () => {
        setSavingDraft(true);
        frameRef.current?.saveDraft();
        await persistOnboarding(currentStep, {
            ...lastPayload,
            name: lastPayload?.name || hydration.storeName,
            slug: lastPayload?.slug || hydration.slug,
            color: lastPayload?.color || hydration.themeColor,
            draft: true,
        });
        setSavingDraft(false);
        setDraftSaved(true);
        setTimeout(() => setDraftSaved(false), 2400);
    }, [currentStep, lastPayload, hydration.storeName, hydration.slug, hydration.themeColor, persistOnboarding]);

    const handleBuilderEvent = useCallback((event, data) => {
        if (event === 'wizard-step' && data?.step) {
            setCurrentStep(Number(data.step));
            setLastPayload(data);
            persistOnboarding(data.step, data);
            if (data.slug) checkAvailability(data.slug);
        }
        if (event === 'save-draft') {
            setLastPayload((prev) => ({ ...prev, ...(data || {}) }));
            persistOnboarding(currentStep, { ...(data || {}), draft: true });
            setDraftSaved(true);
            setTimeout(() => setDraftSaved(false), 2400);
        }
        if (event === 'logo-upload' && data?.file) {
            handleLogoUpload(data.file);
        }
        if (event === 'publish-store') {
            setPublishing(true);
            router.post('/storefront/wizard/publish', {
                template: data.template || 'noksha',
                name: data.name || shopName || 'My Shop',
                color: data.color || defaultColor,
                slug: data.slug || sf.subdomain || 'my-shop',
                agree: true,
            }, {
                onFinish: () => setPublishing(false),
            });
        }
    }, [persistOnboarding, checkAvailability, handleLogoUpload, currentStep, shopName, defaultColor, sf.subdomain]);

    return (
        <AppLayout>
            <Head title={t('Create Your Store')} />

            <div className={`sf-builder-page ${fullScreen ? 'is-fullscreen' : ''}`}>
                <div className="sf-builder-topbar">
                    <div className="sf-builder-topbar-left">
                        <Link href="/storefront/setup" className="sn-btn sn-btn-ghost sn-btn-sm">
                            <ArrowLeft size={15} strokeWidth={2} aria-hidden="true" />
                            <span>{t('Setup options')}</span>
                        </Link>
                        <div className="sf-builder-title-group">
                            <h1 className="sf-builder-heading">{t('Create Your Store')}</h1>
                            <span className="sf-builder-caption" dir="ltr">
                                {sf.subdomainUrl || `${sf.subdomain || 'yourshop'}.${sf.platformDomain || 'scalenowbd.com'}`}
                            </span>
                        </div>
                    </div>
                    <div className="sf-builder-topbar-right">
                        <button
                            type="button"
                            className="sn-btn sn-btn-ghost sn-btn-sm"
                            onClick={() => router.visit('/storefront/connect')}
                        >
                            <Link2 size={14} strokeWidth={1.9} aria-hidden="true" />
                            <span>{t('Already have a website?')}</span>
                        </button>
                        <button
                            type="button"
                            className="sn-btn sn-btn-secondary sn-btn-sm"
                            disabled={savingDraft}
                            onClick={handleSaveDraft}
                        >
                            {draftSaved
                                ? <Check size={14} strokeWidth={2.2} aria-hidden="true" />
                                : <Save size={14} strokeWidth={1.9} aria-hidden="true" />}
                            <span>{savingDraft ? t('Saving...') : draftSaved ? t('Draft saved') : t('Save draft')}</span>
                        </button>
                        <button
                            type="button"
                            className="sn-btn sn-btn-secondary sn-btn-sm"
                            onClick={() => setFullScreen((v) => !v)}
                            title={fullScreen ? t('Exit full screen') : t('Full screen')}
                        >
                            {fullScreen
                                ? <Minimize2 size={14} strokeWidth={1.9} aria-hidden="true" />
                                : <Maximize2 size={14} strokeWidth={1.9} aria-hidden="true" />}
                            <span>{fullScreen ? t('Exit full screen') : t('Full screen')}</span>
                        </button>
                        <button
                            type="button"
                            className="sn-btn sn-btn-preview sn-btn-sm"
                            onClick={() => setShopPreviewOpen(true)}
                        >
                            <Eye size={14} strokeWidth={1.9} aria-hidden="true" />
                            <span>{t('Customer preview')}</span>
                        </button>
                        <button
                            type="button"
                            className="sn-btn sn-btn-publish sn-btn-sm"
                            disabled={publishing}
                            onClick={() => frameRef.current?.publish()}
                        >
                            <Send size={14} strokeWidth={1.9} aria-hidden="true" />
                            <span>{publishing ? t('Publishing...') : t('Publish shop')}</span>
                        </button>
                    </div>
                </div>

                {fromDomainCase && (
                    <div className="sf-alert sf-alert-info" role="status">
                        <Globe size={16} strokeWidth={2} aria-hidden="true" />
                        <div style={{ flex: 1 }}>
                            <strong>{t('Starting on your free subdomain — attach your custom domain anytime.')}</strong>{' '}
                            <span>{t('Finish building your store here, then connect your domain in Store Settings.')}</span>
                        </div>
                        <Link href="/storefront/settings" className="sn-btn sn-btn-ghost sn-btn-xs">
                            {t('Domain DNS settings')}
                        </Link>
                    </div>
                )}

                {sf.domainLocked && <DomainLocked />}

                {flash?.error && (
                    <div className="sf-alert sf-alert-danger" role="alert">
                        {flash.error}
                    </div>
                )}

                <StorefrontBuilderFrame
                    ref={frameRef}
                    initialScreen="wizard"
                    initialStep={initialStep}
                    hideReturn
                    fullScreen={fullScreen}
                    hydration={hydration}
                    onEvent={handleBuilderEvent}
                    minHeight={fullScreen ? 'calc(100vh - 82px)' : 'calc(100vh - 152px)'}
                    title={t('Scalenow Bd Storefront Builder')}
                />
            </div>

            <CustomerShopModal
                open={shopPreviewOpen}
                onClose={() => setShopPreviewOpen(false)}
                storeName={hydration.storeName}
                storeUrl={sf.subdomainUrl || `https://${hydration.slug || 'ruposhi-fashion'}.scalenowbd.com`}
                slug={hydration.slug || 'ruposhi-fashion'}
                themeColor={hydration.themeColor}
                products={products}
            />
        </AppLayout>
    );
}
