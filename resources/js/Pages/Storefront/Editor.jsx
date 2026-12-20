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
    setup = null,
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
        storeName: brandingIn?.display_name || sf.subdomain || '',
        slug: sf.subdomain || '',
        themeColor: defaultColor,
        setup: setup || {
            deliveryInside: String(brandingIn?.delivery_inside ?? ''),
            deliveryOutside: String(brandingIn?.delivery_outside ?? ''),
            phone: '',
            whatsapp: '',
        },
        products: Array.isArray(products) ? products : [],
        ...(safePage.draft?.design ? { design: safePage.draft.design } : {}),
        screen: 'editor',
    }), [brandingIn, sf.subdomain, defaultColor, products, setup, safePage.draft]);

    const saveDraftToServer = useCallback(async (payload = {}) => {
        setSaveState('saving');
        try {
            const res = await fetch(`/storefront/pages/${pageId}/draft`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf(), Accept: 'application/json' },
                body: JSON.stringify(payload.design ? { design: payload.design } : { blocks: safePage.draft || [] }),
            });
            const json = await res.json().catch(() => ({}));
            if (res.ok) {
                setSaveState('saved');
                setStatusMsg(t('Draft saved'));
                frameRef.current?.ack('save', true);
                return true;
            }
            setSaveState('error');
            setStatusMsg(json.message || t('Draft was not saved'));
            frameRef.current?.ack('save', false, json.message || '');
            return false;
        } catch {
            setSaveState('error');
            setStatusMsg(t('Draft was not saved'));
            frameRef.current?.ack('save', false);
            return false;
        }
    }, [pageId, safePage.draft]);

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
        }
        if (event === 'image-upload' && data?.file) {
            uploadImageToServer(data.file);
        }
        if (event === 'publish-store') {
            setPublishing(true);
            router.post(`/storefront/pages/${pageId}/publish`, { design: data?.design || null, color: data?.color || null }, {
                preserveScroll: true,
                onSuccess: (pg) => {
                    const err = pg?.props?.flash?.error;
                    frameRef.current?.ack('publish', !err, err || '');
                    setStatusMsg(err || t('Page published'));
                    if (!err) setPublishOpen(false);
                },
                onError: (errors) => {
                    const msg = Object.values(errors || {}).flat()[0] || t('Publishing failed');
                    frameRef.current?.ack('publish', false, msg);
                    setStatusMsg(msg);
                },
                onFinish: () => setPublishing(false),
            });
        }
    }, [saveDraftToServer, uploadImageToServer, pageId]);

    const confirmPublish = () => {
        // The frame answers with the full design; the publish event
        // handler posts it and only a server success closes this.
        setPublishing(true);
        frameRef.current?.publish();
    };

    const restoreVersion = (v) => {
        router.post(`/storefront/pages/${pageId}/restore/${v.id}`, {}, {
            onSuccess: (pg) => {
                const err = pg?.props?.flash?.error;
                setStatusMsg(err || t('Version restored'));
                if (!err) setVersionsOpen(false);
            },
            onError: () => setStatusMsg(t('Restore failed')),
        });
    };

    const pausePage = () => {
        router.post(`/storefront/pages/${pageId}/pause`, {}, {
            onSuccess: (pg) => setStatusMsg(pg?.props?.flash?.error || t('Page paused')),
            onError: () => setStatusMsg(t('Pause failed')),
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
                design={safePage.draft?.design || null}
            />
        </AppLayout>
    );
}
