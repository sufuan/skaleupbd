import { useState, useEffect, useCallback, useRef } from 'react';
import { Check, CheckCircle2, Palette, Rocket, Upload, X } from 'lucide-react';
import { createInitialStoreConfig } from './data/businessTypes';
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
  // Inside the seller dashboard the draft lives on the server, never in localStorage.
  if (isEmbedded) return null;
  try {
    return deserializeStoreConfig(window.localStorage.getItem(DRAFT_STORAGE_KEY));
  } catch {
    return null;
  }
}

export default function App() {
  const [savedDraft] = useState<StoreConfig | null>(() => readSavedDraft());

  // First visit opens the 2-step wizard; returning vendors with a saved draft go straight to the editor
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
  const [hostMeta, setHostMeta] = useState<{
    storeName: string;
    slug: string;
    platformDomain: string;
  }>({ storeName: '', slug: '', platformDomain: 'scalenowbd.com' });

  const storeConfig = history.present;
  const isBn = uiLanguage === 'bn';

  const hostRef = useRef<{
    products: HostProduct[];
    slug: string;
    storeName: string;
    platformDomain: string;
  }>({
    products: [],
    slug: '',
    storeName: '',
    platformDomain: 'scalenowbd.com',
  });
  const configRef = useRef<StoreConfig>(storeConfig);
  configRef.current = storeConfig;

  /** Put the seller's real catalogue + chosen name/link into a config. */
  const applyHost = useCallback((cfg: StoreConfig, isFresh = false): StoreConfig => {
    const host = hostRef.current;
    let next = cfg;
    if (host.products.length > 0) {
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
      slug: cfg.domain.subdomain || host.slug,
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
      if (msg.type === 'scalenow:hydrate' && msg.payload) {
        const p = msg.payload as HydratePayload;
        setCsrf(p.csrf);
        const domain = p.platformDomain || 'scalenowbd.com';
        hostRef.current = {
          products: Array.isArray(p.products) ? p.products : [],
          slug: p.slug || '',
          storeName: p.storeName || '',
          platformDomain: domain,
        };
        setHostMeta({
          storeName: p.storeName || '',
          slug: p.slug || '',
          platformDomain: domain,
        });
        const saved = p.sfx ? deserializeStoreConfig(JSON.stringify(p.sfx)) : null;
        if (saved) {
          const merged = applyHost(saved);
          setHistory((prev) => (prev.past.length === 0 ? createHistory(merged) : prev));
          setUiLanguage(merged.storeLanguage);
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
      subdomain: payload.subdomain,
      baseDomain: hostRef.current.platformDomain || 'scalenowbd.com',
    };

    const fresh = applyHost(base, false);
    fresh.header = {
      ...fresh.header,
      logoText: { en: payload.storeName, bn: payload.storeName },
    };
    fresh.domain = {
      ...fresh.domain,
      subdomain: payload.subdomain,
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

  const handleResetBusinessType = (businessType: ActiveBusinessTypeId) => {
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
      doEmbeddedPublish();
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

  const handleSelectSection = (sectionId: SectionId, shouldScroll = false) => {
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
      setTarget({ kind: 'section', sectionId: 'intro' });
    }
  };

  const handleSelectElementFromPreview = (elTarget: SelectedElementTarget) => {
    setSelectedElement(elTarget);
    setTarget({ kind: 'section', sectionId: elTarget.sectionId });
    setRightDrawerOpen(true);
  };

  const handleOpenAiForTarget = (elTarget: SelectedElementTarget) => {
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
      />
    );
  }

  const checklistLogoDone = Boolean(storeConfig.header.logoImage);
  const checklistDesignDone = history.past.length > 0;
  const checklistLiveDone = Boolean(storeConfig.publishedAt);

  return (
    <div className="h-screen w-screen overflow-hidden flex flex-col bg-slate-100">
      <TopBar
        storeName={storeConfig.header.logoText[uiLanguage]}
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
        uiLanguage={uiLanguage}
        onChangeLanguage={handleChangeLanguage}
        onSwitchBusinessType={() => setStarted(false)}
        onResetStore={() => handleResetBusinessType(storeConfig.businessType)}
      />

      <div className="flex-1 flex overflow-hidden min-h-0">
        {/* 4-Tab Left Workspace Panel (Design open by default) */}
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
          onRestartWizard={() => setStarted(false)}
          uiLanguage={uiLanguage}
        />

        {/* Center Live Storefront Preview + Optional Quick Launch Checklist */}
        <main className="flex-1 min-w-0 flex flex-col overflow-hidden">
          {showLaunchChecklist && (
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
    </div>
  );
}
