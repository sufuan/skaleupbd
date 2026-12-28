import { Head, Link, router, usePage } from '@inertiajs/react';
import { AlertTriangle, Globe, X } from 'lucide-react';
import { useCallback, useMemo, useRef, useState } from 'react';
import SfxBuilderFrame from '@/Components/Storefront/SfxBuilderFrame';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import DomainLocked from './DomainLocked';

function csrf() {
    return document.querySelector('meta[name="csrf-token"]')?.content || '';
}

export default function Wizard({ sf = {}, shopName = '', onboarding = {}, presetColors = [], products = [], setup = null, themeColor = '' }) {
    const page = usePage();
    const { flash } = page.props || {};
    const frameRef = useRef(null);
    const [publishing, setPublishing] = useState(false);
    const [currentStep, setCurrentStep] = useState(() => Math.min(7, Math.max(1, Number(onboarding?.step || 1))));
    const [fullScreen, setFullScreen] = useState(false);
    const [switchWarnTarget, setSwitchWarnTarget] = useState(null); // '/storefront/connect' | null
    const [resetting, setResetting] = useState(false);

    const payload = onboarding && typeof onboarding.payload === 'object' && onboarding.payload !== null
        ? onboarding.payload
        : {};

    const initialStep = Math.min(7, Math.max(1, Number(onboarding?.step || 1)));
    const defaultColor = Array.isArray(presetColors) && presetColors.length > 0
        ? presetColors[0]
        : '#411550';

    const hasStore = Boolean(sf.subdomain);

    const fromDomainCase = String(page.url || '').includes('case=domain')
        || (typeof window !== 'undefined' && window.location.search.includes('case=domain'));

    const hydration = useMemo(() => ({
        storeName: payload.name || shopName || '',
        slug: payload.slug || sf.subdomain || '',
        themeColor: payload.color || themeColor || defaultColor,
        products: Array.isArray(products) ? products : [],
        ...(payload.design ? { design: payload.design } : {}),
        sfx: payload.sfx || null,
        platformDomain: sf.platformDomain || 'scalenowbd.com',
        storeUrl: sf.subdomainUrl || '',
        ...(setup ? { setup } : {}),
        screen: 'wizard',
        hasStore,
        backLabel: t('Setup options'),
        step: initialStep,
    }), [payload, shopName, sf.subdomain, sf.platformDomain, sf.subdomainUrl, themeColor, defaultColor, products, setup, initialStep, hasStore]);

    const persistOnboarding = useCallback(async (step, nextPayload) => {
        try {
            const res = await fetch('/storefront/onboarding', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf(), Accept: 'application/json' },
                body: JSON.stringify({ step, payload: nextPayload }),
            });
            return res.ok;
        } catch {
            return false;
        }
    }, []);

    const checkAvailability = useCallback((slug) => {
        if (!slug) return;
        try {
            fetch(`/storefront/availability?slug=${encodeURIComponent(slug)}`, {
                headers: { Accept: 'application/json' },
            }).catch(() => {});
        } catch {
            // ignore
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

    const handleBuilderEvent = useCallback((event, data) => {
        if (event === 'go-back') {
            router.visit('/storefront/setup');
            return;
        }
        if (event === 'toggle-fullscreen') {
            setFullScreen((v) => !v);
            return;
        }
        if (event === 'connect-website') {
            if (hasStore) {
                setSwitchWarnTarget('/storefront/connect');
            } else {
                router.visit('/storefront/connect');
            }
            return;
        }
        if (event === 'wizard-step' && data?.step) {
            setCurrentStep(Number(data.step));
            persistOnboarding(data.step, data);
            if (data.slug) checkAvailability(data.slug);
        }
        if (event === 'save-draft') {
            persistOnboarding(currentStep, { ...(data || {}), draft: true }).then((ok) => {
                frameRef.current?.ack('save', ok, ok ? '' : t('Draft was not saved. Please try again.'));
            });
        }
        if (event === 'logo-upload' && data?.file) {
            handleLogoUpload(data.file);
        }
        if (event === 'publish-store') {
            if (publishing) return;
            setPublishing(true);
            router.post('/storefront/wizard/publish', {
                template: 'noksha',
                name: data.name || shopName,
                color: data.color || defaultColor,
                slug: data.slug || sf.subdomain || '',
                sfx: data.sfx || null,
            }, {
                onSuccess: (pg) => {
                    const err = pg?.props?.flash?.error;
                    frameRef.current?.ack('publish', !err, err || '');
                },
                onError: (errors) => frameRef.current?.ack('publish', false, Object.values(errors || {})[0] || t('Publishing failed. Please check the form.')),
                onFinish: () => setPublishing(false),
            });
        }
    }, [persistOnboarding, checkAvailability, handleLogoUpload, currentStep, shopName, defaultColor, sf.subdomain, hasStore, publishing]);

    const confirmResetHosted = () => {
        if (!switchWarnTarget || resetting) return;
        setResetting(true);
        router.post('/storefront/reset-hosted', { redirect_to: switchWarnTarget }, {
            onFinish: () => {
                setResetting(false);
                setSwitchWarnTarget(null);
            },
        });
    };

    return (
        <AppLayout>
            <Head title={t('Create Your Store')} />

            <div className={`sf-builder-page ${fullScreen ? 'is-fullscreen' : ''}`} style={{ padding: 0 }}>
                {fromDomainCase && !fullScreen && (
                    <div className="sf-alert sf-alert-info" role="status" style={{ margin: '8px 12px 0' }}>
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

                {sf.domainLocked && !fullScreen && <div style={{ margin: '8px 12px 0' }}><DomainLocked /></div>}

                {flash?.error && (
                    <div className="sf-alert sf-alert-danger" role="alert" style={{ margin: '8px 12px 0' }}>
                        {flash.error}
                    </div>
                )}

                <SfxBuilderFrame
                    ref={frameRef}
                    fullScreen={fullScreen}
                    hydration={hydration}
                    onEvent={handleBuilderEvent}
                    minHeight={fullScreen ? '100vh' : 'calc(100vh - 64px)'}
                    title={t('Scalenow Bd Storefront Builder')}
                />
            </div>

            {switchWarnTarget && (
                <div className="sf-modal-backdrop" role="presentation" onClick={() => setSwitchWarnTarget(null)}>
                    <div className="sf-dialog" role="dialog" aria-modal="true" onClick={(e) => e.stopPropagation()}>
                        <div className="sf-dialog-head">
                            <h2 className="inline-flex items-center gap-2 text-rose-700">
                                <AlertTriangle size={18} />
                                <span>{t('Reset existing storefront?')}</span>
                            </h2>
                            <button type="button" className="sn-btn sn-btn-ghost sn-btn-sm" onClick={() => setSwitchWarnTarget(null)}>
                                <X size={16} />
                            </button>
                        </div>
                        <div className="sf-dialog-body space-y-2 text-sm text-slate-600">
                            <p>
                                {t('You already have a hosted storefront (:sub). Switching to Connect Website / WooCommerce will permanently remove your current hosted storefront design and free your subdomain so nothing is wasted.', { sub: sf.subdomainUrl || sf.subdomain })}
                            </p>
                        </div>
                        <div className="sf-dialog-foot">
                            <button type="button" className="sn-btn sn-btn-ghost" onClick={() => setSwitchWarnTarget(null)}>
                                {t('Cancel')}
                            </button>
                            <button type="button" className="sn-btn sn-btn-danger" disabled={resetting} onClick={confirmResetHosted}>
                                {resetting ? t('Resetting...') : t('Yes, Reset & Switch')}
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </AppLayout>
    );
}
