import { Head, Link, router } from '@inertiajs/react';
import { AlertTriangle, ArrowLeft, Check, Clock, ExternalLink, FilePlus2, Maximize2, Minimize2, Pause, Save, Send, X } from 'lucide-react';
import { useCallback, useMemo, useRef, useState } from 'react';
import StorefrontBuilderFrame, { CustomerShopModal } from '@/Components/Storefront/StorefrontBuilderFrame';
import SfxBuilderFrame from '@/Components/Storefront/SfxBuilderFrame';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';

function csrf() {
    return document.querySelector('meta[name="csrf-token"]')?.content || '';
}

export default function Editor({
    sf = {},
    page = {},
    allPages = [],
    branding: brandingIn = {},
    presetColors = [],
    previewUrl = '',
    products = [],
    setup = null,
}) {
    const safePage = Array.isArray(page) ? (page[0] || {}) : (page || {});
    const pageId = safePage.id || 1;
    const versions = Array.isArray(safePage.versions) ? safePage.versions : [];
    const pageList = Array.isArray(allPages) ? allPages : [];

    const frameRef = useRef(null);
    const [saveState, setSaveState] = useState('saved'); // saved | saving | unsaved | error
    const [versionsOpen, setVersionsOpen] = useState(false);
    const [publishOpen, setPublishOpen] = useState(false);
    const [newPageOpen, setNewPageOpen] = useState(false);
    const [newPageName, setNewPageName] = useState('');
    const [newPageSlug, setNewPageSlug] = useState('');
    const [newPageType, setNewPageType] = useState('landing');
    const [creatingPage, setCreatingPage] = useState(false);
    const [shopPreviewOpen, setShopPreviewOpen] = useState(false);
    const [publishing, setPublishing] = useState(false);
    const [fullScreen, setFullScreen] = useState(false);
    const [statusMsg, setStatusMsg] = useState('');
    const [resetWarnTarget, setResetWarnTarget] = useState(null);
    const [resetting, setResetting] = useState(false);

    const defaultColor = brandingIn?.theme_color
        || (Array.isArray(presetColors) && presetColors[0])
        || '#411550';

    const pageStatus = String(safePage.status || 'live').toLowerCase();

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
        sfx: safePage.draft?.sfx || safePage.published?.sfx || null,
        platformDomain: sf.platformDomain || 'scalenowbd.com',
        storeUrl: safePage.url || sf.subdomainUrl || '',
        screen: 'editor',
        hasStore: Boolean(sf.subdomain),
        pageStatus,
        allPages: pageList.map((p) => ({ id: p.id, name: p.name, isRoot: Boolean(p.isRoot) })),
        currentPageId: pageId,
        versionsCount: versions.length,
        backLabel: t('Pages & Editor'),
    }), [brandingIn, sf.subdomain, sf.platformDomain, sf.subdomainUrl, defaultColor, products, setup, safePage.draft, safePage.published, safePage.url, pageStatus, pageList, pageId, versions.length]);

    const saveDraftToServer = useCallback(async (payload = {}) => {
        setSaveState('saving');
        try {
            const res = await fetch(`/storefront/pages/${pageId}/draft`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf(), Accept: 'application/json' },
                body: JSON.stringify(payload.sfx ? { sfx: payload.sfx } : payload.design ? { design: payload.design } : { blocks: safePage.draft || [] }),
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
        if (event === 'go-back') {
            router.visit('/storefront/pages');
            return;
        }
        if (event === 'toggle-fullscreen') {
            setFullScreen((v) => !v);
            return;
        }
        if (event === 'open-versions') {
            setVersionsOpen(true);
            return;
        }
        if (event === 'open-publish-modal') {
            setPublishOpen(true);
            return;
        }
        if (event === 'switch-page' && data?.pageId) {
            router.visit(`/storefront/pages/${data.pageId}/edit`);
            return;
        }
        if (event === 'pause-page') {
            router.post(`/storefront/pages/${pageId}/pause`, {}, {
                onSuccess: (pg) => setStatusMsg(pg?.props?.flash?.error || t('Page paused')),
                onError: () => setStatusMsg(t('Pause failed')),
            });
            return;
        }
        if (event === 'connect-website' || event === 'reset-hosted') {
            setResetWarnTarget(data?.redirectTo || '/storefront/connect');
            return;
        }
        if (event === 'open-new-page') {
            if (data?.name) setNewPageName(String(data.name));
            setNewPageOpen(true);
            return;
        }
        if (event === 'save-draft') {
            saveDraftToServer(data);
        }
        if (event === 'image-upload' && data?.file) {
            uploadImageToServer(data.file);
        }
        if (event === 'publish-store') {
            setPublishing(true);
            router.post(`/storefront/pages/${pageId}/publish`, { design: data?.design || null, sfx: data?.sfx || null, color: data?.color || null }, {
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

    const confirmResetHosted = () => {
        if (!resetWarnTarget || resetting) return;
        setResetting(true);
        router.post('/storefront/reset-hosted', { redirect_to: resetWarnTarget }, {
            onFinish: () => {
                setResetting(false);
                setResetWarnTarget(null);
            },
        });
    };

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

    const createNewPageFromEditor = (e) => {
        e.preventDefault();
        if (!newPageName.trim() || creatingPage) return;
        setCreatingPage(true);
        router.post('/storefront/pages', {
            name: newPageName.trim(),
            slug: newPageSlug.trim() || undefined,
            page_type: newPageType,
            template: safePage.template || 'shohoj',
        }, {
            onSuccess: () => {
                setNewPageOpen(false);
                setNewPageName('');
                setNewPageSlug('');
            },
            onFinish: () => setCreatingPage(false),
        });
    };

    // The home page uses the storefront-ui design builder; other (landing)
    // pages keep their existing block editor until they are migrated.
    const useSfx = Boolean(safePage.isRoot);
    const Frame = useSfx ? SfxBuilderFrame : StorefrontBuilderFrame;

    const statusLabel = pageStatus === 'live' ? t('Live') : pageStatus === 'paused' ? t('Paused') : t('Draft');

    return (
        <AppLayout>
            <Head title={`${t('Edit')} | ${safePage.name || t('Home')}`} />

            <div className={`sf-builder-page ${fullScreen ? 'is-fullscreen' : ''}`} style={useSfx ? { padding: 0 } : undefined}>
                {!useSfx && (
                <div className="sf-builder-topbar">
                    <div className="sf-builder-topbar-left">
                        <Link href="/storefront/pages" className="sn-btn sn-btn-ghost sn-btn-sm">
                            <ArrowLeft size={15} strokeWidth={2} aria-hidden="true" />
                            <span>{t('Pages & Editor')}</span>
                        </Link>
                        {pageList.length > 0 && (
                            <select
                                className="sn-input !min-h-[34px] !py-1 !text-[12.5px] !w-auto max-w-[180px]"
                                value={pageId}
                                aria-label={t('Switch storefront page')}
                                onChange={(e) => router.visit(`/storefront/pages/${e.target.value}/edit`)}
                            >
                                {pageList.map((p) => (
                                    <option key={p.id} value={p.id}>
                                        {p.isRoot ? `${p.name} (${t('Home')})` : p.name}
                                    </option>
                                ))}
                            </select>
                        )}
                        <button
                            type="button"
                            className="sn-btn sn-btn-ghost sn-btn-sm"
                            onClick={() => setNewPageOpen(true)}
                            title={t('Create a new page')}
                        >
                            <FilePlus2 size={14} strokeWidth={2} aria-hidden="true" />
                            <span>{t('New Page')}</span>
                        </button>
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
                        {!useSfx && (
                        <button
                            type="button"
                            className="sn-btn sn-btn-preview sn-btn-sm"
                            onClick={() => setShopPreviewOpen(true)}
                        >
                            <ExternalLink size={14} strokeWidth={1.9} aria-hidden="true" />
                            <span>{t('Customer preview')}</span>
                        </button>
                        )}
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
                )}

                <Frame
                    ref={frameRef}
                    initialScreen="editor"
                    hideReturn
                    fullScreen={fullScreen}
                    hydration={hydration}
                    onEvent={handleBuilderEvent}
                    minHeight={useSfx ? (fullScreen ? '100vh' : 'calc(100vh - 64px)') : (fullScreen ? 'calc(100vh - 82px)' : 'calc(100vh - 152px)')}
                    title={`${safePage.name || 'Page'} | ${t('Storefront Editor')}`}
                />
            </div>

            {newPageOpen && (
                <div className="sf-modal-backdrop" role="presentation" onClick={() => setNewPageOpen(false)}>
                    <div className="sf-dialog" role="dialog" aria-modal="true" aria-label={t('Create a new page')} onClick={(e) => e.stopPropagation()}>
                        <div className="sf-dialog-head">
                            <h2>{t('Create a new page')}</h2>
                            <button type="button" className="sn-btn sn-btn-ghost sn-btn-sm" onClick={() => setNewPageOpen(false)} aria-label={t('Close')}>
                                <X size={16} strokeWidth={2} aria-hidden="true" />
                            </button>
                        </div>
                        <form onSubmit={createNewPageFromEditor}>
                            <div className="sf-dialog-body space-y-3">
                                <div>
                                    <label className="sf-lbl" htmlFor="ed-new-page-name">{t('Page name')}</label>
                                    <input
                                        id="ed-new-page-name"
                                        className="sn-input"
                                        value={newPageName}
                                        onChange={(e) => setNewPageName(e.target.value)}
                                        placeholder={t('e.g. Eid Special Offer')}
                                        maxLength={100}
                                        required
                                    />
                                </div>
                                <div>
                                    <label className="sf-lbl" htmlFor="ed-new-page-slug">{t('Custom URL slug (optional)')}</label>
                                    <input
                                        id="ed-new-page-slug"
                                        className="sn-input font-mono text-xs"
                                        dir="ltr"
                                        value={newPageSlug}
                                        onChange={(e) => setNewPageSlug(e.target.value.toLowerCase().replace(/[^a-z0-9-]+/g, '-'))}
                                        placeholder="eid-special-offer"
                                        maxLength={60}
                                    />
                                    <p className="sf-muted sf-sm mt-1" dir="ltr">
                                        {sf.subdomainUrl ? `${sf.subdomainUrl}/${newPageSlug.replace(/^-+|-+$/g, '') || 'auto-url'}` : ''}
                                    </p>
                                </div>
                                <div>
                                    <label className="sf-lbl" htmlFor="ed-new-page-type">{t('Page type')}</label>
                                    <select
                                        id="ed-new-page-type"
                                        className="sn-input"
                                        value={newPageType}
                                        onChange={(e) => setNewPageType(e.target.value)}
                                    >
                                        <option value="landing">{t('Landing / Offer Page')}</option>
                                        <option value="standard">{t('Standard Info Page')}</option>
                                        <option value="products">{t('Product Collection Page')}</option>
                                    </select>
                                </div>
                            </div>
                            <div className="sf-dialog-foot">
                                <button type="button" className="sn-btn sn-btn-ghost" onClick={() => setNewPageOpen(false)}>
                                    {t('Cancel')}
                                </button>
                                <button type="submit" className="sn-btn sn-btn-primary" disabled={creatingPage || !newPageName.trim()}>
                                    {creatingPage ? t('Creating...') : t('Create & Open Editor')}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}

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

            {resetWarnTarget && (
                <div className="sf-modal-backdrop" role="presentation" onClick={() => setResetWarnTarget(null)}>
                    <div className="sf-dialog" role="dialog" aria-modal="true" onClick={(e) => e.stopPropagation()}>
                        <div className="sf-dialog-head">
                            <h2 className="inline-flex items-center gap-2 text-rose-700">
                                <AlertTriangle size={18} />
                                <span>{t('Reset existing storefront?')}</span>
                            </h2>
                            <button type="button" className="sn-btn sn-btn-ghost sn-btn-sm" onClick={() => setResetWarnTarget(null)}>
                                <X size={16} />
                            </button>
                        </div>
                        <div className="sf-dialog-body space-y-2 text-sm text-slate-600">
                            <p>
                                {t('Your storefront (:sub) is already set up. Switching to another storefront option will delete your current hosted storefront design and free your subdomain so nothing is wasted.', { sub: sf.subdomainUrl || sf.subdomain })}
                            </p>
                        </div>
                        <div className="sf-dialog-foot">
                            <button type="button" className="sn-btn sn-btn-ghost" onClick={() => setResetWarnTarget(null)}>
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
