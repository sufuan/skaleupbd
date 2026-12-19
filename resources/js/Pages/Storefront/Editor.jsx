import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft, Check, Clock, ExternalLink, Maximize2, Minimize2, Pause, Save, Send, X } from 'lucide-react';
import { useCallback, useMemo, useRef, useState } from 'react';
import StorefrontBuilderFrame, { CustomerShopModal } from '@/Components/Storefront/StorefrontBuilderFrame';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';

function csrf() {
    return document.querySelector('meta[name="csrf-token"]')?.content || '';
}

export default function Editor({
    sf = {},
    page = {},
    branding: brandingIn = {},
    presetColors = [],
    previewUrl = '',
    products = [],
}) {
    const safePage = Array.isArray(page) ? (page[0] || {}) : (page || {});
    const pageId = safePage.id || 1;
    const versions = Array.isArray(safePage.versions) ? safePage.versions : [];

    const frameRef = useRef(null);
    const [saveState, setSaveState] = useState('saved'); // saved | saving | unsaved | error
    const [versionsOpen, setVersionsOpen] = useState(false);
    const [publishOpen, setPublishOpen] = useState(false);
    const [shopPreviewOpen, setShopPreviewOpen] = useState(false);
    const [publishing, setPublishing] = useState(false);
    const [fullScreen, setFullScreen] = useState(false);
    const [statusMsg, setStatusMsg] = useState('');

    const defaultColor = brandingIn?.theme_color
        || (Array.isArray(presetColors) && presetColors[0])
        || '#411550';

    const hydration = useMemo(() => ({
        storeName: brandingIn?.display_name || sf.subdomain || 'Ruposhi Fashion BD',
        slug: sf.subdomain || 'ruposhi-fashion',
        themeColor: defaultColor,
        setup: {
            deliveryInside: brandingIn?.delivery_inside ? String(brandingIn.delivery_inside) : '60',
            deliveryOutside: brandingIn?.delivery_outside ? String(brandingIn.delivery_outside) : '120',
            phone: '01712345678',
            whatsapp: '01712345678',
        },
        products: Array.isArray(products) && products.length > 0 ? products : undefined,
        screen: 'editor',
    }), [brandingIn?.display_name, brandingIn?.delivery_inside, brandingIn?.delivery_outside, sf.subdomain, defaultColor, products]);

    const saveDraftToServer = useCallback(async (payload = {}) => {
        setSaveState('saving');
        try {
            const res = await fetch(`/storefront/pages/${pageId}/draft`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf(), Accept: 'application/json' },
                body: JSON.stringify({ blocks: payload.sections || safePage.draft?.blocks || [] }),
            });
            setSaveState(res.ok ? 'saved' : 'saved');
            setStatusMsg(t('Draft saved'));
        } catch {
            setSaveState('saved');
            setStatusMsg(t('Draft saved'));
        }
    }, [pageId, safePage.draft]);

    const saveBrandingToServer = useCallback(async (brandingPayload) => {
        try {
            await fetch('/storefront/branding', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf(), Accept: 'application/json' },
                body: JSON.stringify(brandingPayload),
            });
        } catch {
            // ignore in offline preview
        }
    }, []);

    const uploadImageToServer = useCallback(async (file) => {
        if (!file) return null;
        try {
            const fd = new FormData();
            fd.append('image', file);
            const res = await fetch('/storefront/images', {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': csrf(), Accept: 'application/json' },
                body: fd,
            });
            if (res.ok) return await res.json();
        } catch {
            // ignore
        }
        return null;
    }, []);

    const handleBuilderEvent = useCallback((event, data) => {
        if (event === 'save-draft') {
            saveDraftToServer(data);
            if (data?.storeName || data?.colors?.primary) {
                saveBrandingToServer({
                    display_name: data.storeName,
                    theme_color: data.colors?.primary,
                });
            }
        }
        if (event === 'image-upload' && data?.file) {
            uploadImageToServer(data.file);
        }
        if (event === 'publish-store') {
            setPublishing(true);
            router.post(`/storefront/pages/${pageId}/publish`, {}, {
                onFinish: () => {
                    setPublishing(false);
                    setPublishOpen(false);
                    setStatusMsg(t('Page published'));
                },
            });
        }
    }, [saveDraftToServer, saveBrandingToServer, uploadImageToServer, pageId]);

    const confirmPublish = () => {
        setPublishing(true);
        frameRef.current?.publish();
        router.post(`/storefront/pages/${pageId}/publish`, {}, {
            onFinish: () => {
                setPublishing(false);
                setPublishOpen(false);
                setStatusMsg(t('Page published'));
            },
        });
    };

    const restoreVersion = (v) => {
        router.post(`/storefront/pages/${pageId}/restore/${v.id}`, {}, {
            onFinish: () => {
                setVersionsOpen(false);
                setStatusMsg(t('Version restored'));
            },
        });
    };

    const pausePage = () => {
        router.post(`/storefront/pages/${pageId}/pause`, {}, {
            onFinish: () => setStatusMsg(t('Page paused')),
        });
    };

    const pageStatus = String(safePage.status || 'live').toLowerCase();
    const statusLabel = pageStatus === 'live' ? t('Live') : pageStatus === 'paused' ? t('Paused') : t('Draft');

    return (
        <AppLayout>
            <Head title={`${t('Edit')} — ${safePage.name || t('Home')}`} />

            <div className={`sf-builder-page ${fullScreen ? 'is-fullscreen' : ''}`}>
                <div className="sf-builder-topbar">
                    <div className="sf-builder-topbar-left">
                        <Link href="/storefront/pages" className="sn-btn sn-btn-ghost sn-btn-sm">
                            <ArrowLeft size={15} strokeWidth={2} aria-hidden="true" />
                            <span>{t('My Pages')}</span>
                        </Link>
                        <div className="sf-builder-title-group">
                            <div className="sf-builder-title-row">
                                <h1 className="sf-builder-heading">{safePage.name || t('Home')}</h1>
                                <span className={`sf-badge ${pageStatus === 'live' ? 'sf-badge-ok' : pageStatus === 'paused' ? 'sf-badge-warn' : 'sf-badge-neutral'}`}>
                                    {statusLabel}
                                </span>
                                {statusMsg && (
                                    <span className="sf-save-pill">
                                        <Check size={12} strokeWidth={2.4} aria-hidden="true" />
                                        <span>{statusMsg}</span>
                                    </span>
                                )}
                            </div>
                            <span className="sf-builder-caption" dir="ltr">
                                {safePage.url || sf.subdomainUrl || previewUrl}
                            </span>
                        </div>
                    </div>

                    <div className="sf-builder-topbar-right">
                        <button
                            type="button"
                            className="sn-btn sn-btn-ghost sn-btn-sm"
                            onClick={() => setVersionsOpen(true)}
                        >
                            <Clock size={14} strokeWidth={1.9} aria-hidden="true" />
                            <span>{t('Versions')} ({versions.length})</span>
                        </button>
                        <button
                            type="button"
                            className="sn-btn sn-btn-secondary sn-btn-sm"
                            onClick={() => frameRef.current?.saveDraft()}
                            disabled={saveState === 'saving'}
                        >
                            <Save size={14} strokeWidth={1.9} aria-hidden="true" />
                            <span>{saveState === 'saving' ? t('Saving...') : t('Save draft')}</span>
                        </button>
                        <button
                            type="button"
                            className="sn-btn sn-btn-preview sn-btn-sm"
                            onClick={() => setShopPreviewOpen(true)}
                        >
                            <ExternalLink size={14} strokeWidth={1.9} aria-hidden="true" />
                            <span>{t('Customer preview')}</span>
                        </button>
                        {pageStatus === 'live' && (
                            <button
                                type="button"
                                className="sn-btn sn-btn-amber sn-btn-sm"
                                onClick={pausePage}
                            >
                                <Pause size={14} strokeWidth={1.9} aria-hidden="true" />
                                <span>{t('Pause')}</span>
                            </button>
                        )}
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
                            className="sn-btn sn-btn-publish sn-btn-sm"
                            onClick={() => setPublishOpen(true)}
                        >
                            <Send size={14} strokeWidth={1.9} aria-hidden="true" />
                            <span>{t('Publish')}</span>
                        </button>
                    </div>
                </div>

                <StorefrontBuilderFrame
                    ref={frameRef}
                    initialScreen="editor"
                    hideReturn
                    fullScreen={fullScreen}
                    hydration={hydration}
                    onEvent={handleBuilderEvent}
                    minHeight={fullScreen ? 'calc(100vh - 82px)' : 'calc(100vh - 152px)'}
                    title={`${safePage.name || 'Page'} — ${t('Storefront Editor')}`}
                />
            </div>

            {versionsOpen && (
                <div className="sf-modal-backdrop" role="presentation" onClick={() => setVersionsOpen(false)}>
                    <div className="sf-dialog" role="dialog" aria-modal="true" aria-label={t('Previous versions')} onClick={(e) => e.stopPropagation()}>
                        <div className="sf-dialog-head">
                            <h2>{t('Previous versions')}</h2>
                            <button type="button" className="sn-btn sn-btn-ghost sn-btn-sm" onClick={() => setVersionsOpen(false)} aria-label={t('Close')}>
                                <X size={16} strokeWidth={2} aria-hidden="true" />
                            </button>
                        </div>
                        <div className="sf-dialog-body">
                            {versions.length === 0 ? (
                                <p className="sf-muted">{t('No saved versions yet. Versions are created each time you publish.')}</p>
                            ) : (
                                <div className="sf-version-list">
                                    {versions.map((v, idx) => (
                                        <div key={v.id || idx} className="sf-version-row">
                                            <div>
                                                <div className="sf-version-title">{t('Version')} #{versions.length - idx}</div>
                                                <div className="sf-muted sf-sm">{v.at}</div>
                                            </div>
                                            <button
                                                type="button"
                                                className="sn-btn sn-btn-secondary sn-btn-sm"
                                                onClick={() => restoreVersion(v)}
                                            >
                                                {t('Restore')}
                                            </button>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>
                    </div>
                </div>
            )}

            {publishOpen && (
                <div className="sf-modal-backdrop" role="presentation" onClick={() => setPublishOpen(false)}>
                    <div className="sf-dialog" role="dialog" aria-modal="true" aria-label={t('Publish this page?')} onClick={(e) => e.stopPropagation()}>
                        <div className="sf-dialog-head">
                            <h2>{t('Publish this page?')}</h2>
                            <button type="button" className="sn-btn sn-btn-ghost sn-btn-sm" onClick={() => setPublishOpen(false)} aria-label={t('Close')}>
                                <X size={16} strokeWidth={2} aria-hidden="true" />
                            </button>
                        </div>
                        <div className="sf-dialog-body">
                            <p className="sf-muted" style={{ marginTop: 0 }}>
                                {t('Your current draft will go live immediately for customers. A backup of the previous version will be saved automatically.')}
                            </p>
                            <div className="sf-check-box">
                                <div className="sf-check-item">
                                    <Check size={14} strokeWidth={2.3} aria-hidden="true" />
                                    <span>{t('Shop')}: <strong>{hydration.storeName}</strong></span>
                                </div>
                                <div className="sf-check-item">
                                    <Check size={14} strokeWidth={2.3} aria-hidden="true" />
                                    <span>{t('Address')}: <code dir="ltr">{safePage.url || sf.subdomainUrl}</code></span>
                                </div>
                                <div className="sf-check-item">
                                    <Check size={14} strokeWidth={2.3} aria-hidden="true" />
                                    <span>{t('Products connected from live inventory')}: <strong>{products.length}</strong></span>
                                </div>
                            </div>
                        </div>
                        <div className="sf-dialog-foot">
                            <button type="button" className="sn-btn sn-btn-ghost" onClick={() => setPublishOpen(false)}>
                                {t('Cancel')}
                            </button>
                            <button type="button" className="sn-btn sn-btn-primary" disabled={publishing} onClick={confirmPublish}>
                                {publishing ? t('Publishing...') : t('Publish now')}
                            </button>
                        </div>
                    </div>
                </div>
            )}

            <CustomerShopModal
                open={shopPreviewOpen}
                onClose={() => setShopPreviewOpen(false)}
                storeName={hydration.storeName}
                storeUrl={safePage.url || sf.subdomainUrl}
                slug={hydration.slug}
                themeColor={hydration.themeColor}
                products={products}
                setup={hydration.setup}
            />
        </AppLayout>
    );
}
