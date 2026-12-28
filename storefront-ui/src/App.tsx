import { useState, useEffect, useCallback, useRef } from 'react';
import { AlertTriangle, Check, CheckCircle2, Palette, Rocket, Upload, X } from 'lucide-react';
import { createInitialStoreConfig } from './data/businessTypes';
import { DEFAULT_SECTION_ORDER } from './data/templates';
import {
  DRAFT_STORAGE_KEY,
  applyTemplateSwitch,
  createHistory,
  deserializeStoreConfig,
  pushHistory,
  redoHistory,
  sanitizeSubdomain,
  serializeStoreConfig,
  undoHistory,
} from './utils/storeConfigEngine';
import type {
  ActiveBusinessTypeId,
  EditorLeftTab,
  InspectorTarget,
  Language,
  PageId,
  SectionId,
  SelectedElementTarget,
  StoreConfig,
  ViewportMode,
} from './types/store';
import { OnboardingScreen, type WizardCompletionPayload } from './components/OnboardingScreen';
import { TopBar } from './components/TopBar';
import { LeftSidebar } from './components/LeftSidebar';
import { RightPanel } from './components/RightPanel';
import { StorefrontPreview } from './components/StorefrontPreview';
import { VisitWebsiteModal } from './components/VisitWebsiteModal';
import { AiDesignAssistant } from './components/AiDesignAssistant';
import {
  emit,
  isEmbedded,
  mapHostProducts,
  setCsrf,
  stripForSave,
  type HostProduct,
  type HydratePayload,
} from './bridge';

function readSavedDraft(): StoreConfig | null {
  if (isEmbedded) return null;
  try {
    return deserializeStoreConfig(window.localStorage.getItem(DRAFT_STORAGE_KEY));
  } catch {
    return null;
  }
}

/**
 * Deep-merge a persisted/sanitized SFX payload onto a full default StoreConfig
 * so saved colors, fonts, texts, templates, and elementStyles ALWAYS persist cleanly
 * even when backend sanitizer strips domain/products/categories.
 */
function mergeSavedSfx(raw: Partial<StoreConfig>): StoreConfig {
  const bizType: ActiveBusinessTypeId = raw.businessType === 'ecommerce' ? 'ecommerce' : 'fashion';
  const base = createInitialStoreConfig(bizType);

  const mergedSections = { ...base.sections };
  if (raw.sections && typeof raw.sections === 'object') {
    for (const id of DEFAULT_SECTION_ORDER) {
      const inc = raw.sections[id];
      if (inc && typeof inc === 'object') {
        mergedSections[id] = {
          ...base.sections[id],
          ...inc,
          texts: {
            en: { ...base.sections[id].texts.en, ...(inc.texts?.en ?? {}) },
            bn: { ...base.sections[id].texts.bn, ...(inc.texts?.bn ?? {}) },
          },
          image: inc.image || base.sections[id].image,
        };
      }
    }
  }

  const validOrder = Array.isArray(raw.sectionOrder)
    ? raw.sectionOrder.filter((id): id is SectionId => DEFAULT_SECTION_ORDER.includes(id as SectionId))
    : [];
  const sectionOrder: SectionId[] =
    validOrder.length > 0
      ? [...validOrder, ...DEFAULT_SECTION_ORDER.filter((id) => !validOrder.includes(id))]
      : base.sectionOrder;

  const mergedPages = { ...base.pages };
  if (raw.pages && typeof raw.pages === 'object') {
    for (const pid of Object.keys(base.pages) as PageId[]) {
      const inc = raw.pages[pid];
      if (inc && typeof inc === 'object') {
        mergedPages[pid] = {
          ...base.pages[pid],
          ...inc,
          content: {
            en: { ...base.pages[pid].content.en, ...(inc.content?.en ?? {}) },
            bn: { ...base.pages[pid].content.bn, ...(inc.content?.bn ?? {}) },
          },
        };
      }
    }
  }

  const rawBanners = Array.isArray(raw.banners) && raw.banners.length > 0 ? raw.banners : base.banners;
  const banners = rawBanners.map((b, i) => {
    const fb = base.banners[i % base.banners.length];
    return {
      ...fb,
      ...b,
      kicker: { ...fb.kicker, ...(b?.kicker ?? {}) },
      title: { ...fb.title, ...(b?.title ?? {}) },
      badge: { ...fb.badge, ...(b?.badge ?? {}) },
      image: b?.image || fb.image,
      gradient: b?.gradient || fb.gradient,
    };
  });

  return {
    ...base,
    ...raw,
    businessType: bizType,
    storeLanguage: raw.storeLanguage === 'en' ? 'en' : 'bn',
    theme: { ...base.theme, ...(raw.theme ?? {}) },
    header: {
      ...base.header,
      ...(raw.header ?? {}),
      logoText: { ...base.header.logoText, ...(raw.header?.logoText ?? {}) },
      location: { ...base.header.location, ...(raw.header?.location ?? {}) },
    },
    footer: {
      ...base.footer,
      ...(raw.footer ?? {}),
      tagline: { ...base.footer.tagline, ...(raw.footer?.tagline ?? {}) },
      address: { ...base.footer.address, ...(raw.footer?.address ?? {}) },
      copyright: { ...base.footer.copyright, ...(raw.footer?.copyright ?? {}) },
    },
    domain: { ...base.domain, ...(raw.domain ?? {}) },
    sectionOrder,
    sections: mergedSections,
    banners,
    testimonials: Array.isArray(raw.testimonials) && raw.testimonials.length > 0 ? raw.testimonials : base.testimonials,
    whyChooseItems: Array.isArray(raw.whyChooseItems) && raw.whyChooseItems.length > 0 ? raw.whyChooseItems : base.whyChooseItems,
    stats: Array.isArray(raw.stats) && raw.stats.length > 0 ? raw.stats : base.stats,
    pages: mergedPages,
    elementStyles: raw.elementStyles && typeof raw.elementStyles === 'object' ? raw.elementStyles : {},
  };
}

export default function App() {
  const [savedDraft] = useState<StoreConfig | null>(() => readSavedDraft());

  // First visit opens the 2-step wizard; returning vendors / Edit Store go straight to editor
  const [started, setStarted] = useState<boolean>(() => {
    const params = new URLSearchParams(window.location.search);
    if (params.get('wizard') === '1') return false;
    if (params.get('autostart') === '1') return true;
    return !isEmbedded && Boolean(readSavedDraft());
  });

  const [history, setHistory] = useState(() =>
    createHistory<StoreConfig>(savedDraft ?? createInitialStoreConfig('fashion'))
  );

  const [uiLanguage, setUiLanguage] = useState<Language>(
    () => history.present.storeLanguage
  );
  const [viewport, setViewport] = useState<ViewportMode>('desktop');

  // 4-tab Left Panel (Design open by default) + Smart 2-Panel Slide-In Right Drawer
  const [activeLeftTab, setActiveLeftTab] = useState<EditorLeftTab>('design');
  const [rightDrawerOpen, setRightDrawerOpen] = useState<boolean>(false);
  const [target, setTarget] = useState<InspectorTarget>({
    kind: 'section',
    sectionId: 'intro',
  });
  const [scrollRequest, setScrollRequest] = useState<{ sectionId: SectionId; seq: number } | null>(
    null
  );
  const [selectedElement, setSelectedElement] = useState<SelectedElementTarget | null>(null);
  const [aiPanelOpen, setAiPanelOpen] = useState(false);
  const [refreshKey, setRefreshKey] = useState(0);
  const [visitModalOpen, setVisitModalOpen] = useState(false);
  const [draftSavedFeedback, setDraftSavedFeedback] = useState(false);
  const [publishedFeedback, setPublishedFeedback] = useState(false);
  const [showLaunchChecklist, setShowLaunchChecklist] = useState(true);
  const [ackMessage, setAckMessage] = useState<string | null>(null);
  const [fullScreen, setFullScreen] = useState(false);
  const [resetConfirm, setResetConfirm] = useState<{
    kind: 'switch-type' | 'reset-design';
    nextType?: ActiveBusinessTypeId;
  } | null>(null);

  const [hostMeta, setHostMeta] = useState<{
    storeName: string;
    slug: string;
    platformDomain: string;
    screen: 'wizard' | 'editor';
    hasStore: boolean;
    backLabel?: string;
    storeUrl?: string;
    pageStatus?: string;
    allPages: Array<{ id: number; name: string; isRoot: boolean }>;
    currentPageId?: number;
    versionsCount: number;
  }>({
    storeName: '',
    slug: '',
    platformDomain: 'scalenowbd.com',
    screen: 'wizard',
    hasStore: false,
    allPages: [],
    versionsCount: 0,
  });

  const storeConfig = history.present;
  const isBn = uiLanguage === 'bn';

  const hostRef = useRef<{
    products: HostProduct[];
    slug: string;
    storeName: string;
    platformDomain: string;
    themeColor: string;
  }>({
    products: [],
    slug: '',
    storeName: '',
    platformDomain: 'scalenowbd.com',
    themeColor: '',
  });
  const configRef = useRef<StoreConfig>(storeConfig);
  configRef.current = storeConfig;

  /** Put the seller's real catalogue + chosen name/link into a config. */
  const applyHost = useCallback((cfg: StoreConfig, isFresh = false): StoreConfig => {
    const host = hostRef.current;
    let next = cfg;
    // Inside Scalenow Bd, inventory is ALWAYS the single source of truth (even when 0 products — never leak demo items).
    if (isEmbedded || host.products.length > 0) {
      const mapped = mapHostProducts(host.products);
      next = { ...next, products: mapped.products, categories: mapped.categories };
    }
    if (host.storeName && (isFresh || !next.header.logoText.en.trim())) {
      next = {
        ...next,
        header: { ...next.header, logoText: { en: host.storeName, bn: host.storeName } },
      };
    }
    const derivedSlug =
      host.slug || (isFresh && host.storeName ? sanitizeSubdomain(host.storeName) : '');
    if (derivedSlug) {
      next = {
        ...next,
        domain: {
          ...next.domain,
          subdomain: derivedSlug,
          baseDomain: host.platformDomain || 'scalenowbd.com',
        },
      };
    } else if (host.platformDomain) {
      next = {
        ...next,
        domain: { ...next.domain, baseDomain: host.platformDomain },
      };
    }
    return next;
  }, []);

  const commitConfig = useCallback((updater: (prev: StoreConfig) => StoreConfig) => {
    setHistory((prev) => {
      const next = updater(prev.present);
      return pushHistory(prev, next);
    });
  }, []);

  const handleUndo = useCallback(() => {
    setHistory((prev) => undoHistory(prev));
  }, []);

  const handleRedo = useCallback(() => {
    setHistory((prev) => redoHistory(prev));
  }, []);

  // Keyboard shortcuts for Undo / Redo (Ctrl+Z / Ctrl+Y)
  useEffect(() => {
    if (!started) return;
    const onKeyDown = (e: KeyboardEvent) => {
      const tag = (e.target as HTMLElement | null)?.tagName;
      if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') return;
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'z' && !e.shiftKey) {
        e.preventDefault();
        handleUndo();
      } else if (
        (e.ctrlKey || e.metaKey) &&
        (e.key.toLowerCase() === 'y' || (e.shiftKey && e.key.toLowerCase() === 'z'))
      ) {
        e.preventDefault();
        handleRedo();
      }
    };
    window.addEventListener('keydown', onKeyDown);
    return () => window.removeEventListener('keydown', onKeyDown);
  }, [started, handleUndo, handleRedo]);

  // Auto-save draft silently to localStorage whenever storeConfig updates (standalone only)
  useEffect(() => {
    if (!started || isEmbedded) return;
    try {
      window.localStorage.setItem(DRAFT_STORAGE_KEY, serializeStoreConfig(storeConfig));
    } catch {
      // Ignore storage quota errors cleanly
    }
  }, [started, storeConfig]);

  const designPayload = useCallback(() => {
    const cfg = configRef.current;
    const host = hostRef.current;
    const name = (cfg.header.logoText.en || cfg.header.logoText.bn || host.storeName || '').trim();
    return {
      name,
      slug: host.slug || cfg.domain.subdomain,
      color: cfg.theme.primaryColor,
      template: 'noksha',
      sfx: stripForSave(cfg),
    };
  }, []);

  const doEmbeddedSave = useCallback(() => {
    emit('save-draft', designPayload());
  }, [designPayload]);

  const doEmbeddedPublish = useCallback(() => {
    emit('publish-store', designPayload());
  }, [designPayload]);

  // Host (Laravel dashboard) <-> builder messages.
  useEffect(() => {
    if (!isEmbedded) return;
    const onMessage = (e: MessageEvent) => {
      if (e.source !== window.parent) return;
      const msg = e.data;
      if (!msg || typeof msg !== 'object') return;
      if (msg.type === 'scalenow:fullscreen') {
        setFullScreen(Boolean(msg.value));
        return;
      }
      if (msg.type === 'scalenow:hydrate' && msg.payload) {
        const p = msg.payload as HydratePayload;
        setCsrf(p.csrf);
        const domain = p.platformDomain || 'scalenowbd.com';
        const hostScreen = p.screen === 'editor' ? 'editor' : 'wizard';
        const hasStore = Boolean(p.hasStore || p.slug);
        setFullScreen(Boolean(p.fullScreen));

        hostRef.current = {
          products: Array.isArray(p.products) ? p.products : [],
          slug: p.slug || '',
          storeName: p.storeName || '',
          platformDomain: domain,
          themeColor: p.themeColor || '',
        };
        setHostMeta({
          storeName: p.storeName || '',
          slug: p.slug || '',
          platformDomain: domain,
          screen: hostScreen,
          hasStore,
          backLabel: p.backLabel,
          storeUrl: p.storeUrl,
          pageStatus: p.pageStatus,
          allPages: Array.isArray(p.allPages) ? p.allPages : [],
          currentPageId: p.currentPageId,
          versionsCount: Number(p.versionsCount || 0),
        });

        const parsed = p.sfx ? deserializeStoreConfig(JSON.stringify(p.sfx)) : null;
        if (parsed) {
          const merged = applyHost(mergeSavedSfx(parsed), false);
          setHistory((prev) => (prev.past.length === 0 ? createHistory(merged) : prev));
          setUiLanguage(merged.storeLanguage);
          setStarted(true);
        } else if (hostScreen === 'editor' || hasStore) {
          // Existing store without SFX yet: open editor directly with host branding (never bounce back to 4-option onboarding!)
          const base = createInitialStoreConfig('fashion');
          if (p.themeColor && /^#[0-9a-fA-F]{6}$/.test(p.themeColor)) {
            base.theme.primaryColor = p.themeColor;
          }
          const merged = applyHost(base, true);
          setHistory((prev) => (prev.past.length === 0 ? createHistory(merged) : prev));
          setStarted(true);
        }
      } else if (msg.type === 'scalenow:save-draft') {
        doEmbeddedSave();
      } else if (msg.type === 'scalenow:publish') {
        doEmbeddedPublish();
      } else if (msg.type === 'scalenow:ack') {
        if (msg.action === 'publish' && msg.ok) {
          setPublishedFeedback(true);
          window.setTimeout(() => setPublishedFeedback(false), 2000);
        } else if (msg.action === 'save' && msg.ok) {
          setDraftSavedFeedback(true);
          window.setTimeout(() => setDraftSavedFeedback(false), 1800);
        }
        if (!msg.ok && msg.message) {
          setAckMessage(String(msg.message));
          window.setTimeout(() => setAckMessage(null), 5000);
        }
      }
    };
    window.addEventListener('message', onMessage);
    emit('ready');
    return () => window.removeEventListener('message', onMessage);
  }, [applyHost, doEmbeddedSave, doEmbeddedPublish]);

  const handleCompleteWizard = (payload: WizardCompletionPayload) => {
    const base = createInitialStoreConfig(payload.businessType);
    base.storeLanguage = uiLanguage;
    base.header = {
      ...base.header,
      logoText: {
        en: payload.storeName,
        bn: payload.storeName,
      },
      location: {
        en: payload.location,
        bn: payload.location,
      },
    };
    base.footer = {
      ...base.footer,
      address: {
        en: payload.location,
        bn: payload.location,
      },
      copyright: {
        en: `© 2026 ${payload.storeName}. Powered by Scalenow Bd.`,
        bn: `© ২০২৬ ${payload.storeName}। Scalenow Bd দ্বারা পরিচালিত।`,
      },
    };
    base.domain = {
      ...base.domain,
      subdomain: hostRef.current.slug || payload.subdomain,
      baseDomain: hostRef.current.platformDomain || 'scalenowbd.com',
    };

    const fresh = applyHost(base, false);
    fresh.header = {
      ...fresh.header,
      logoText: { en: payload.storeName, bn: payload.storeName },
    };
    fresh.domain = {
      ...fresh.domain,
      subdomain: hostRef.current.slug || payload.subdomain,
      baseDomain: hostRef.current.platformDomain || 'scalenowbd.com',
    };

    setHistory(createHistory(fresh));
    setActiveLeftTab('design');
    setRightDrawerOpen(false);
    setTarget({ kind: 'section', sectionId: 'intro' });
    setSelectedElement(null);
    setViewport('desktop');
    setStarted(true);
  };

  const applyBusinessTypeReset = (businessType: ActiveBusinessTypeId) => {
    const fresh = applyHost(createInitialStoreConfig(businessType), true);
    fresh.storeLanguage = uiLanguage;
    setHistory(createHistory(fresh));
    setActiveLeftTab('design');
    setRightDrawerOpen(false);
    setTarget({ kind: 'section', sectionId: 'intro' });
    setSelectedElement(null);
    setViewport('desktop');
    setStarted(true);
  };

  const requestSwitchBusinessType = (nextType?: ActiveBusinessTypeId) => {
    if (hostMeta.hasStore) {
      setResetConfirm({ kind: 'switch-type', nextType });
      return;
    }
    if (nextType) {
      applyBusinessTypeReset(nextType);
    } else {
      setStarted(false);
    }
  };

  const requestResetStore = () => {
    if (hostMeta.hasStore) {
      setResetConfirm({ kind: 'reset-design', nextType: storeConfig.businessType });
      return;
    }
    applyBusinessTypeReset(storeConfig.businessType);
  };

  const handleResumeDraft = () => {
    const latest = readSavedDraft() ?? savedDraft;
    if (latest) {
      setHistory(createHistory(latest));
      setUiLanguage(latest.storeLanguage);
    }
    setActiveLeftTab('design');
    setRightDrawerOpen(false);
    setStarted(true);
  };

  const handleChangeLanguage = (lang: Language) => {
    setUiLanguage(lang);
    if (started) {
      commitConfig((prev) => ({ ...prev, storeLanguage: lang }));
    }
  };

  const handleSaveDraft = () => {
    if (isEmbedded) {
      doEmbeddedSave();
      return;
    }
    try {
      window.localStorage.setItem(DRAFT_STORAGE_KEY, serializeStoreConfig(storeConfig));
    } catch {
      // ignore
    }
    setDraftSavedFeedback(true);
    window.setTimeout(() => setDraftSavedFeedback(false), 1800);
  };

  const handlePublishChanges = () => {
    if (isEmbedded) {
      if (hostMeta.screen === 'editor') {
        emit('open-publish-modal');
      } else {
        doEmbeddedPublish();
      }
      return;
    }
    const now = new Date().toISOString();
    commitConfig((prev) => ({
      ...prev,
      publishedAt: now,
      domain: { ...prev.domain, visible: true },
    }));
    setPublishedFeedback(true);
    window.setTimeout(() => setPublishedFeedback(false), 2000);
  };

  const handleSwitchTemplate = (sectionId: SectionId, templateId: string) => {
    commitConfig((prev) => applyTemplateSwitch(prev, { sectionId, template: templateId }).config);
  };

  // Auto-sync Left Sidebar tab whenever user clicks inside Preview canvas!
  const handleSelectSection = (sectionId: SectionId, shouldScroll = false) => {
    setActiveLeftTab('homepage');
    setTarget({ kind: 'section', sectionId });
    setRightDrawerOpen(true);
    if (selectedElement && selectedElement.sectionId !== sectionId) {
      setSelectedElement(null);
    }
    if (shouldScroll) {
      setScrollRequest((prev) => ({ sectionId, seq: (prev?.seq ?? 0) + 1 }));
    }
  };

  const handleSelectPageFromSidebar = (pageId: PageId) => {
    setSelectedElement(null);
    setTarget({ kind: 'page', pageId });
    setRightDrawerOpen(true);
  };

  const handleSelectPageFromPreview = (pageId: PageId | null) => {
    setSelectedElement(null);
    if (pageId) {
      setActiveLeftTab('pages');
      setTarget({ kind: 'page', pageId });
      setRightDrawerOpen(true);
    } else {
      setActiveLeftTab('homepage');
      setTarget({ kind: 'section', sectionId: 'intro' });
    }
  };

  const handleSelectElementFromPreview = (elTarget: SelectedElementTarget) => {
    setActiveLeftTab('homepage');
    setSelectedElement(elTarget);
    setTarget({ kind: 'section', sectionId: elTarget.sectionId });
    setRightDrawerOpen(true);
  };

  const handleOpenAiForTarget = (elTarget: SelectedElementTarget) => {
    setActiveLeftTab('homepage');
    setSelectedElement(elTarget);
    setTarget({ kind: 'section', sectionId: elTarget.sectionId });
    setRightDrawerOpen(true);
    setAiPanelOpen(true);
  };

  if (!started) {
    return (
      <OnboardingScreen
        uiLanguage={uiLanguage}
        onChangeLanguage={handleChangeLanguage}
        onCompleteWizard={handleCompleteWizard}
        hasSavedDraft={Boolean(readSavedDraft() ?? savedDraft)}
        savedDraftType={(readSavedDraft() ?? savedDraft)?.businessType}
        onResumeDraft={handleResumeDraft}
        platformDomain={hostMeta.platformDomain}
        initialStoreName={hostMeta.storeName}
        initialSubdomain={hostMeta.slug}
        isEmbedded={isEmbedded}
        backLabel={hostMeta.backLabel}
        onBack={isEmbedded ? () => emit('go-back') : undefined}
        onConnectWebsite={isEmbedded ? () => emit('connect-website') : undefined}
        fullScreen={fullScreen}
        onToggleFullScreen={isEmbedded ? () => emit('toggle-fullscreen') : undefined}
      />
    );
  }

  const checklistLogoDone = Boolean(storeConfig.header.logoImage);
  const checklistDesignDone = history.past.length > 0;
  const checklistLiveDone = Boolean(storeConfig.publishedAt || hostMeta.hasStore);
  const storeAddress =
    hostMeta.storeUrl?.replace(/^https?:\/\//, '') ||
    (storeConfig.domain.subdomain
      ? `${storeConfig.domain.subdomain}.${storeConfig.domain.baseDomain}`
      : '');

  return (
    <div className="h-screen w-screen overflow-hidden flex flex-col bg-slate-100">
      <TopBar
        storeName={storeConfig.header.logoText[uiLanguage]}
        storeAddress={storeAddress}
        businessType={storeConfig.businessType}
        canUndo={history.past.length > 0}
        canRedo={history.future.length > 0}
        onUndo={handleUndo}
        onRedo={handleRedo}
        viewport={viewport}
        onChangeViewport={setViewport}
        onRefreshPreview={() => setRefreshKey((k) => k + 1)}
        onVisitWebsite={() => setVisitModalOpen(true)}
        onSaveDraft={handleSaveDraft}
        draftSavedFeedback={draftSavedFeedback}
        onPublish={handlePublishChanges}
        publishedFeedback={publishedFeedback}
        uiLanguage={uiLanguage}
        onChangeLanguage={handleChangeLanguage}
        onSwitchBusinessType={() => requestSwitchBusinessType()}
        onResetStore={requestResetStore}
        isEmbedded={isEmbedded}
        hostScreen={hostMeta.screen}
        hasStore={hostMeta.hasStore}
        backLabel={hostMeta.backLabel}
        onBack={() => emit('go-back')}
        onConnectWebsite={() => emit('connect-website')}
        fullScreen={fullScreen}
        onToggleFullScreen={() => emit('toggle-fullscreen')}
        allPages={hostMeta.allPages}
        currentPageId={hostMeta.currentPageId}
        onSwitchPage={(id) => emit('switch-page', { pageId: id })}
        onNewPage={() => emit('open-new-page')}
        versionsCount={hostMeta.versionsCount}
        onOpenVersions={() => emit('open-versions')}
        pageStatus={hostMeta.pageStatus}
        onPausePage={() => emit('pause-page')}
      />

      <div className="flex-1 flex overflow-hidden min-h-0">
        {/* 4-Tab Left Workspace Panel (Design open by default, auto-syncs on preview click) */}
        <LeftSidebar
          config={storeConfig}
          activeTab={activeLeftTab}
          onChangeTab={(nextTab) => {
            setActiveLeftTab(nextTab);
            if (nextTab === 'design' || nextTab === 'settings') {
              if (target.kind === 'page') {
                setTarget({ kind: 'section', sectionId: 'intro' });
              }
            }
          }}
          target={target}
          rightDrawerOpen={rightDrawerOpen}
          onSelectSection={(sectionId) => handleSelectSection(sectionId, true)}
          onOpenPositioning={() => {
            setSelectedElement(null);
            setTarget({ kind: 'positioning' });
            setRightDrawerOpen(true);
          }}
          onSelectPage={handleSelectPageFromSidebar}
          onOpenGlobalInRightDrawer={() => {
            setSelectedElement(null);
            setTarget({ kind: 'global' });
            setRightDrawerOpen(true);
          }}
          onUpdateConfig={commitConfig}
          onSwitchTemplate={handleSwitchTemplate}
          onPublishChanges={handlePublishChanges}
          publishedFeedback={publishedFeedback}
          onVisitWebsite={() => setVisitModalOpen(true)}
          onRestartWizard={() => requestSwitchBusinessType()}
          onSwitchBusinessTypeDirect={(type) => requestSwitchBusinessType(type)}
          onConnectWebsite={isEmbedded ? () => emit('connect-website') : undefined}
          hasStore={hostMeta.hasStore}
          uiLanguage={uiLanguage}
        />

        {/* Center Live Storefront Preview + Optional Quick Launch Checklist */}
        <main className="flex-1 min-w-0 flex flex-col overflow-hidden">
          {showLaunchChecklist && !hostMeta.hasStore && (
            <div
              data-testid="launch-checklist-bar"
              className="bg-white/95 backdrop-blur border-b border-slate-200/90 px-4 py-2 flex items-center justify-between gap-3 shrink-0"
            >
              <div className="flex items-center gap-2 sm:gap-4 overflow-x-auto text-xs">
                <span className="font-bold text-slate-700 whitespace-nowrap shrink-0">
                  {isBn ? 'দ্রুত শুরু:' : 'Quick start:'}
                </span>

                <button
                  type="button"
                  onClick={() => setActiveLeftTab('design')}
                  className={`inline-flex items-center gap-1.5 whitespace-nowrap font-medium transition-colors ${
                    checklistLogoDone ? 'text-emerald-700' : 'text-slate-600 hover:text-teal-700'
                  }`}
                >
                  {checklistLogoDone ? (
                    <CheckCircle2 className="w-3.5 h-3.5 text-emerald-600" />
                  ) : (
                    <Upload className="w-3.5 h-3.5 text-teal-600" />
                  )}
                  <span>{isBn ? '১. লোগো দিন' : '1. Add logo'}</span>
                </button>

                <span className="text-slate-300" aria-hidden="true">→</span>

                <button
                  type="button"
                  onClick={() => setActiveLeftTab('design')}
                  className={`inline-flex items-center gap-1.5 whitespace-nowrap font-medium transition-colors ${
                    checklistDesignDone ? 'text-emerald-700' : 'text-slate-600 hover:text-teal-700'
                  }`}
                >
                  {checklistDesignDone ? (
                    <CheckCircle2 className="w-3.5 h-3.5 text-emerald-600" />
                  ) : (
                    <Palette className="w-3.5 h-3.5 text-teal-600" />
                  )}
                  <span>{isBn ? '২. রঙ ও ডিজাইন দেখুন' : '2. Pick look'}</span>
                </button>

                <span className="text-slate-300" aria-hidden="true">→</span>

                <button
                  type="button"
                  onClick={handlePublishChanges}
                  className={`inline-flex items-center gap-1.5 whitespace-nowrap font-semibold transition-colors ${
                    checklistLiveDone ? 'text-emerald-700' : 'text-teal-700 hover:text-teal-900'
                  }`}
                >
                  {checklistLiveDone ? (
                    <Check className="w-3.5 h-3.5 text-emerald-600" />
                  ) : (
                    <Rocket className="w-3.5 h-3.5 text-teal-600" />
                  )}
                  <span>{isBn ? '৩. ওয়েবসাইট লাইভ করুন' : '3. Go live'}</span>
                </button>
              </div>

              <button
                type="button"
                onClick={() => setShowLaunchChecklist(false)}
                aria-label={isBn ? 'গাইড লুকান' : 'Hide quick start bar'}
                className="w-6 h-6 rounded-md inline-flex items-center justify-center text-slate-400 hover:text-slate-700 hover:bg-slate-100 shrink-0"
              >
                <X className="w-3.5 h-3.5" />
              </button>
            </div>
          )}

          <div className="flex-1 min-h-0 overflow-hidden">
            <StorefrontPreview
              config={storeConfig}
              viewport={viewport}
              selectedSectionId={
                rightDrawerOpen && target.kind === 'section' ? target.sectionId : null
              }
              selectedElement={selectedElement}
              activePageId={target.kind === 'page' ? target.pageId : null}
              onSelectSection={(sectionId) => handleSelectSection(sectionId, false)}
              onSelectElement={handleSelectElementFromPreview}
              onOpenAiForTarget={handleOpenAiForTarget}
              onSelectPage={handleSelectPageFromPreview}
              onClickHeader={() => {
                setActiveLeftTab('design');
                setSelectedElement(null);
                setTarget({ kind: 'global' });
                setRightDrawerOpen(true);
              }}
              scrollRequest={scrollRequest}
              refreshKey={refreshKey}
            />
          </div>
        </main>

        {/* Smart 2-Panel Slide-In Contextual Right Inspector Drawer */}
        {rightDrawerOpen && (
          <RightPanel
            config={storeConfig}
            target={target}
            uiLanguage={uiLanguage}
            onUpdateConfig={commitConfig}
            onSwitchTemplate={handleSwitchTemplate}
            onPublishChanges={handlePublishChanges}
            publishedFeedback={publishedFeedback}
            onClose={() => {
              setRightDrawerOpen(false);
              setSelectedElement(null);
            }}
          />
        )}
      </div>

      {/* AI Design Assistant stays visible on EVERY tab */}
      <AiDesignAssistant
        config={storeConfig}
        uiLanguage={uiLanguage}
        open={aiPanelOpen}
        onOpenChange={setAiPanelOpen}
        activeTarget={selectedElement}
        onClearTarget={() => setSelectedElement(null)}
        onApplyAiConfig={(nextConfig) => commitConfig(() => nextConfig)}
        onUndoToSnapshot={(snapshot) => commitConfig(() => snapshot)}
        rightDrawerOpen={rightDrawerOpen}
      />

      {ackMessage && (
        <div className="fixed bottom-4 left-1/2 -translate-x-1/2 z-50 rounded-lg bg-red-600 px-4 py-2 text-sm font-medium text-white shadow-lg">
          {ackMessage}
        </div>
      )}

      {visitModalOpen && (
        <VisitWebsiteModal
          config={storeConfig}
          uiLanguage={uiLanguage}
          onClose={() => setVisitModalOpen(false)}
        />
      )}

      {/* Warning modal before resetting an already-published store's design / business type */}
      {resetConfirm && (
        <div
          role="dialog"
          aria-modal="true"
          className="fixed inset-0 z-[100] bg-slate-950/55 flex items-center justify-center p-4"
          onClick={() => setResetConfirm(null)}
        >
          <div
            onClick={(e) => e.stopPropagation()}
            className="w-full max-w-md rounded-2xl bg-white shadow-2xl border border-slate-200 overflow-hidden"
          >
            <div className="px-5 py-4 border-b border-slate-200 flex items-center justify-between">
              <div className="flex items-center gap-2 text-rose-700 font-bold text-sm">
                <AlertTriangle className="w-4 h-4 shrink-0" />
                <span>
                  {isBn ? 'বর্তমান স্টোর রিসেট করবেন?' : 'Reset existing store design?'}
                </span>
              </div>
              <button
                type="button"
                onClick={() => setResetConfirm(null)}
                className="w-7 h-7 rounded-lg inline-flex items-center justify-center text-slate-500 hover:bg-slate-100"
              >
                <X className="w-4 h-4" />
              </button>
            </div>
            <div className="p-5 space-y-2.5 text-xs text-slate-600 leading-relaxed">
              <p>
                {isBn
                  ? 'আপনার স্টোর ইতিমধ্যে তৈরি করা আছে। বিজনেস টাইপ বদলালে বা রিসেট করলে আপনার বর্তমান রঙ, লেখা এবং কাস্টম ডিজাইন মুছে নতুন টেমপ্লেট বসে যাবে।'
                  : 'Your store is already set up. Switching business type or resetting will replace your saved colors, copy, and section styles with a fresh template.'}
              </p>
              <p className="font-semibold text-slate-800">
                {isBn
                  ? 'আপনার ইনভেন্টরির প্রোডাক্ট ও অর্ডার অক্ষত থাকবে।'
                  : 'Your inventory products and orders will remain safe.'}
              </p>
            </div>
            <div className="px-5 py-3.5 bg-slate-50 border-t border-slate-200 flex items-center justify-end gap-2">
              <button
                type="button"
                onClick={() => setResetConfirm(null)}
                className="px-3.5 py-2 rounded-lg border border-slate-200 bg-white text-xs font-semibold text-slate-700 hover:bg-slate-100"
              >
                {isBn ? 'বাতিল করুন' : 'Cancel'}
              </button>
              <button
                type="button"
                onClick={() => {
                  const targetType =
                    resetConfirm.nextType ??
                    (storeConfig.businessType === 'fashion' ? 'ecommerce' : 'fashion');
                  setResetConfirm(null);
                  applyBusinessTypeReset(targetType);
                }}
                className="px-4 py-2 rounded-lg bg-rose-600 text-white text-xs font-bold hover:bg-rose-700"
              >
                {isBn ? 'হ্যাঁ, রিসেট করে বদলান' : 'Yes, Reset & Switch'}
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
