import { useEffect, useMemo, useRef, useState } from 'react';
import {
  AlertCircle,
  ArrowDown,
  ArrowUp,
  ArrowUpDown,
  Check,
  CheckCircle2,
  ChevronDown,
  ChevronRight,
  ChevronUp,
  ExternalLink,
  FileText,
  Globe,
  GripVertical,
  HelpCircle,
  ImagePlus,
  Info,
  LayoutGrid,
  Palette,
  RotateCcw,
  Settings,
  ShieldCheck,
  Sparkles,
  Trash2,
} from 'lucide-react';
import {
  BRAND_LOOK_PRESETS,
  FONT_OPTIONS,
  PRIMARY_COLOR_PRESETS,
  SECONDARY_COLOR_PRESETS,
} from '../data/fonts';
import {
  PAGE_LABELS,
  PAGE_ORDER,
  SECTION_LABELS,
  SECTION_TEMPLATES,
} from '../data/templates';
import type {
  ActiveBusinessTypeId,
  EditorLeftTab,
  FontFamilyId,
  InspectorTarget,
  Language,
  PageId,
  SectionId,
  StoreConfig,
} from '../types/store';
import {
  sanitizeSubdomain,
  validateSubdomainAvailability,
} from '../utils/storeConfigEngine';
import { isEmbedded, uploadImage } from '../bridge';
import { TemplateThumbnail } from './TemplateThumbnail';

interface LeftSidebarProps {
  config: StoreConfig;
  activeTab: EditorLeftTab;
  onChangeTab: (tab: EditorLeftTab) => void;
  target: InspectorTarget;
  rightDrawerOpen: boolean;
  onSelectSection: (sectionId: SectionId) => void;
  onOpenPositioning: () => void;
  onSelectPage: (pageId: PageId) => void;
  onOpenGlobalInRightDrawer: () => void;
  onUpdateConfig: (updater: (prev: StoreConfig) => StoreConfig) => void;
  onSwitchTemplate: (sectionId: SectionId, templateId: string) => void;
  onPublishChanges: () => void;
  publishedFeedback: boolean;
  onVisitWebsite: () => void;
  onRestartWizard: () => void;
  onSwitchBusinessTypeDirect?: (type: ActiveBusinessTypeId) => void;
  onConnectWebsite?: () => void;
  hasStore?: boolean;
  uiLanguage: Language;
}

function getPageIcon(pageId: PageId) {
  switch (pageId) {
    case 'privacy':
    case 'terms':
      return ShieldCheck;
    case 'help':
      return HelpCircle;
    default:
      return FileText;
  }
}

export function LeftSidebar({
  config,
  activeTab,
  onChangeTab,
  target,
  rightDrawerOpen,
  onSelectSection,
  onOpenPositioning,
  onSelectPage,
  onOpenGlobalInRightDrawer,
  onUpdateConfig,
  onSwitchTemplate,
  onPublishChanges,
  publishedFeedback,
  onVisitWebsite,
  onRestartWizard,
  onSwitchBusinessTypeDirect,
  onConnectWebsite,
  hasStore = false,
  uiLanguage,
}: LeftSidebarProps) {
  const isBn = uiLanguage === 'bn';
  const logoInputRef = useRef<HTMLInputElement>(null);

  // Drag-and-drop state for Home Page tab
  const [draggedSectionId, setDraggedSectionId] = useState<SectionId | null>(null);
  const [dragOverSectionId, setDragOverSectionId] = useState<SectionId | null>(null);

  // Settings tab local draft state
  const [subdomainDraft, setSubdomainDraft] = useState(config.domain.subdomain);
  const [customDomainDraft, setCustomDomainDraft] = useState(config.domain.customDomain);
  const [advancedDomainOpen, setAdvancedDomainOpen] = useState(Boolean(config.domain.customDomain));
  const [urlUpdated, setUrlUpdated] = useState(false);
  const [customSaved, setCustomSaved] = useState(false);

  useEffect(() => {
    setSubdomainDraft(config.domain.subdomain);
    setCustomDomainDraft(config.domain.customDomain);
  }, [config.domain.subdomain, config.domain.customDomain]);

  const subdomainCheck = useMemo(
    () => validateSubdomainAvailability(subdomainDraft),
    [subdomainDraft]
  );

  const handleLogoUpload = (file: File | undefined) => {
    if (!file || !file.type.startsWith('image/')) return;
    if (isEmbedded) {
      uploadImage(file)
        .then((url) => {
          onUpdateConfig((prev) => ({
            ...prev,
            header: { ...prev.header, logoImage: url },
          }));
        })
        .catch(() => {
          // Ignore upload error silently; user can retry
        });
      return;
    }
    const reader = new FileReader();
    reader.onload = () => {
      if (typeof reader.result === 'string') {
        const dataUrl = reader.result;
        onUpdateConfig((prev) => ({
          ...prev,
          header: { ...prev.header, logoImage: dataUrl },
        }));
      }
    };
    reader.readAsDataURL(file);
  };

  const moveSectionByOffset = (sectionId: SectionId, delta: number) => {
    onUpdateConfig((prev) => {
      const idx = prev.sectionOrder.indexOf(sectionId);
      const nextIdx = idx + delta;
      if (idx === -1 || nextIdx < 0 || nextIdx >= prev.sectionOrder.length) return prev;
      const nextOrder = [...prev.sectionOrder];
      const [moved] = nextOrder.splice(idx, 1);
      nextOrder.splice(nextIdx, 0, moved);
      return { ...prev, sectionOrder: nextOrder };
    });
  };

  const reorderByDrop = (sourceId: SectionId, targetId: SectionId) => {
    if (sourceId === targetId) return;
    onUpdateConfig((prev) => {
      const nextOrder = [...prev.sectionOrder];
      const fromIdx = nextOrder.indexOf(sourceId);
      const toIdx = nextOrder.indexOf(targetId);
      if (fromIdx === -1 || toIdx === -1) return prev;
      const [moved] = nextOrder.splice(fromIdx, 1);
      nextOrder.splice(toIdx, 0, moved);
      return { ...prev, sectionOrder: nextOrder };
    });
  };

  const handleUpdateSubdomain = () => {
    const clean = sanitizeSubdomain(subdomainDraft.replace(/\s+/g, '-'));
    if (subdomainCheck.status !== 'valid' || clean.length < 3) return;
    setSubdomainDraft(clean);
    onUpdateConfig((prev) => ({
      ...prev,
      domain: { ...prev.domain, subdomain: clean },
    }));
    setUrlUpdated(true);
    window.setTimeout(() => setUrlUpdated(false), 2000);
  };

  const handleSaveCustomDomain = () => {
    const clean = customDomainDraft
      .trim()
      .toLowerCase()
      .replace(/^https?:\/\//, '')
      .replace(/\/.*$/, '');
    setCustomDomainDraft(clean);
    onUpdateConfig((prev) => ({
      ...prev,
      domain: {
        ...prev.domain,
        customDomain: clean,
        customDomainVerified: clean.includes('.') && clean.length >= 4,
      },
    }));
    setCustomSaved(true);
    window.setTimeout(() => setCustomSaved(false), 2000);
  };

  const tabs: Array<{
    id: EditorLeftTab;
    stepEn: string;
    stepBn: string;
    labelEn: string;
    labelBn: string;
    icon: typeof Palette;
  }> = [
    { id: 'design', stepEn: '1', stepBn: '১', labelEn: 'Design', labelBn: 'ডিজাইন', icon: Palette },
    { id: 'homepage', stepEn: '2', stepBn: '২', labelEn: 'Home Page', labelBn: 'হোম পেজ', icon: LayoutGrid },
    { id: 'pages', stepEn: '3', stepBn: '৩', labelEn: 'Pages', labelBn: 'পেজ', icon: FileText },
    { id: 'settings', stepEn: '4', stepBn: '৪', labelEn: 'Settings', labelBn: 'সেটিংস', icon: Settings },
  ];

  return (
    <aside
      aria-label="Store Builder Workspace Panel"
      className="w-[310px] xl:w-[336px] bg-white border-r border-slate-200 flex flex-col shrink-0 overflow-hidden"
    >
      {/* 4 Numbered Primary Tabs (1, 2, 3, 4) */}
      <div
        role="tablist"
        aria-label="Editor sections"
        className="grid grid-cols-4 border-b border-slate-200 bg-slate-50/80 p-1.5 gap-1 shrink-0"
      >
        {tabs.map((tab) => {
          const Icon = tab.icon;
          const active = activeTab === tab.id;
          return (
            <button
              key={tab.id}
              type="button"
              role="tab"
              data-testid={`left-tab-${tab.id}`}
              aria-selected={active}
              onClick={() => onChangeTab(tab.id)}
              className={`relative flex flex-col items-center justify-center gap-1 py-2 px-1 rounded-lg text-[11px] font-semibold transition-all ${
                active
                  ? 'bg-white text-teal-800 shadow-xs ring-1 ring-teal-500/30'
                  : 'text-slate-500 hover:text-slate-900 hover:bg-white/60'
              }`}
            >
              <span className="inline-flex items-center gap-1">
                <span
                  className={`w-4 h-4 rounded-full text-[10px] font-bold inline-flex items-center justify-center leading-none ${
                    active
                      ? 'bg-teal-700 text-white'
                      : 'bg-slate-200/90 text-slate-600'
                  }`}
                >
                  {isBn ? tab.stepBn : tab.stepEn}
                </span>
                <Icon className={`w-3.5 h-3.5 ${active ? 'text-teal-700' : 'text-slate-400'}`} />
              </span>
              <span className="truncate max-w-full">
                {isBn ? tab.labelBn : tab.labelEn}
              </span>
            </button>
          );
        })}
      </div>

      {/* Active Tab Content */}
      <div className="flex-1 overflow-y-auto builder-scroll">
        {/* TAB 1: DESIGN (Default Open) */}
        {activeTab === 'design' && (
          <div className="p-4 space-y-5">
            <div className="flex items-start justify-between gap-2">
              <div>
                <h2 className="text-sm font-bold text-slate-900">
                  {isBn ? 'স্টোর ডিজাইন ও ব্র্যান্ডিং' : 'Store Design & Branding'}
                </h2>
                <p className="text-xs text-slate-500 mt-0.5">
                  {isBn
                    ? 'রঙ, ফন্ট, টেমপ্লেট ও লোগো বদলালেই লাইভ প্রিভিউ আপডেট হবে।'
                    : 'Every change previews live and can be undone anytime.'}
                </p>
              </div>
              <button
                type="button"
                onClick={onOpenGlobalInRightDrawer}
                title={isBn ? 'ডান প্যানেলে খুলুন' : 'Open full style panel on right'}
                className="text-[11px] font-semibold text-teal-700 hover:text-teal-900 whitespace-nowrap shrink-0 underline underline-offset-2"
              >
                {isBn ? 'ডানে খুলুন' : 'Expand'}
              </button>
            </div>

            {/* 1. Theme & Colors (Primary & Secondary) */}
            <div className="space-y-3.5" data-testid="design-section-theme-colors">
              <span className="block text-xs font-bold text-slate-800">
                {isBn ? 'থিম ও রঙ' : 'Theme & Colors'}
              </span>

              <div>
                <label
                  htmlFor="design-primary-color"
                  className="block text-[11px] font-semibold text-slate-600 mb-1.5"
                >
                  {isBn ? 'প্রাইমারি রঙ' : 'Primary Color'}
                </label>
                <div className="flex items-center gap-2">
                  <input
                    type="color"
                    aria-label="Pick primary color"
                    value={config.theme.primaryColor}
                    onChange={(e) =>
                      onUpdateConfig((prev) => ({
                        ...prev,
                        theme: { ...prev.theme, primaryColor: e.target.value.toUpperCase() },
                      }))
                    }
                    className="w-8 h-8 rounded-lg border border-slate-300 p-0.5 cursor-pointer bg-white shrink-0"
                  />
                  <input
                    id="design-primary-color"
                    type="text"
                    value={config.theme.primaryColor}
                    onChange={(e) => {
                      const v = e.target.value.trim();
                      if (/^#[0-9a-fA-F]{0,6}$/.test(v)) {
                        onUpdateConfig((prev) => ({
                          ...prev,
                          theme: { ...prev.theme, primaryColor: v.toUpperCase() },
                        }));
                      }
                    }}
                    className="flex-1 px-2.5 py-1.5 rounded-lg border border-slate-300 bg-white text-xs font-mono text-slate-900"
                  />
                </div>
                <div className="flex flex-wrap gap-1.5 mt-2">
                  {PRIMARY_COLOR_PRESETS.map((swatch) => (
                    <button
                      key={swatch.hex}
                      type="button"
                      title={swatch.name}
                      aria-label={`Primary color ${swatch.name}`}
                      onClick={() =>
                        onUpdateConfig((prev) => ({
                          ...prev,
                          theme: { ...prev.theme, primaryColor: swatch.hex },
                        }))
                      }
                      className={`w-6 h-6 rounded-md border transition-transform ${
                        config.theme.primaryColor.toUpperCase() === swatch.hex
                          ? 'scale-110 ring-2 ring-slate-900 ring-offset-1 border-white'
                          : 'border-slate-200 hover:scale-105'
                      }`}
                      style={{ backgroundColor: swatch.hex }}
                    />
                  ))}
                </div>
              </div>

              <div>
                <label
                  htmlFor="design-secondary-color"
                  className="block text-[11px] font-semibold text-slate-600 mb-1.5"
                >
                  {isBn ? 'সেকেন্ডারি রঙ' : 'Secondary Color'}
                </label>
                <div className="flex items-center gap-2">
                  <input
                    type="color"
                    aria-label="Pick secondary color"
                    value={config.theme.secondaryColor}
                    onChange={(e) =>
                      onUpdateConfig((prev) => ({
                        ...prev,
                        theme: { ...prev.theme, secondaryColor: e.target.value.toUpperCase() },
                      }))
                    }
                    className="w-8 h-8 rounded-lg border border-slate-300 p-0.5 cursor-pointer bg-white shrink-0"
                  />
                  <input
                    id="design-secondary-color"
                    type="text"
                    value={config.theme.secondaryColor}
                    onChange={(e) => {
                      const v = e.target.value.trim();
                      if (/^#[0-9a-fA-F]{0,6}$/.test(v)) {
                        onUpdateConfig((prev) => ({
                          ...prev,
                          theme: { ...prev.theme, secondaryColor: v.toUpperCase() },
                        }));
                      }
                    }}
                    className="flex-1 px-2.5 py-1.5 rounded-lg border border-slate-300 bg-white text-xs font-mono text-slate-900"
                  />
                </div>
                <div className="flex flex-wrap gap-1.5 mt-2">
                  {SECONDARY_COLOR_PRESETS.map((swatch) => (
                    <button
                      key={swatch.hex}
                      type="button"
                      title={swatch.name}
                      aria-label={`Secondary color ${swatch.name}`}
                      onClick={() =>
                        onUpdateConfig((prev) => ({
                          ...prev,
                          theme: { ...prev.theme, secondaryColor: swatch.hex },
                        }))
                      }
                      className={`w-6 h-6 rounded-md border transition-transform ${
                        config.theme.secondaryColor.toUpperCase() === swatch.hex
                          ? 'scale-110 ring-2 ring-slate-900 ring-offset-1 border-white'
                          : 'border-slate-200 hover:scale-105'
                      }`}
                      style={{ backgroundColor: swatch.hex }}
                    />
                  ))}
                </div>
              </div>
            </div>

            {/* 2. 1-Click Designer Brand Presets */}
            <div className="pt-4 border-t border-slate-100 space-y-2" data-testid="design-section-presets">
              <div className="flex items-center justify-between">
                <span className="inline-flex items-center gap-1.5 text-xs font-bold text-slate-800">
                  <Sparkles className="w-3.5 h-3.5 text-teal-600" />
                  <span>{isBn ? '১-ক্লিক প্রিমিয়াম লুক' : '1-Click Premium Looks'}</span>
                </span>
                <span className="text-[10px] font-medium text-slate-400">
                  {isBn ? 'রঙ + ফন্ট' : 'Color + Font'}
                </span>
              </div>
              <div className="grid grid-cols-2 gap-2">
                {BRAND_LOOK_PRESETS.map((preset) => {
                  const isActive =
                    config.theme.primaryColor.toUpperCase() === preset.primaryColor.toUpperCase() &&
                    config.theme.secondaryColor.toUpperCase() === preset.secondaryColor.toUpperCase() &&
                    config.theme.fontFamily === preset.fontFamily;
                  return (
                    <button
                      key={preset.id}
                      type="button"
                      data-testid={`brand-preset-${preset.id}`}
                      onClick={() =>
                        onUpdateConfig((prev) => ({
                          ...prev,
                          theme: {
                            primaryColor: preset.primaryColor,
                            secondaryColor: preset.secondaryColor,
                            fontFamily: preset.fontFamily,
                          },
                        }))
                      }
                      className={`text-left p-2.5 rounded-xl border transition-all ${
                        isActive
                          ? 'border-teal-600 bg-teal-50/60 ring-1 ring-teal-500/30'
                          : 'border-slate-200 bg-white hover:border-slate-300'
                      }`}
                    >
                      <div className="flex items-center justify-between gap-1 mb-1.5">
                        <div className="flex items-center -space-x-1">
                          <span
                            className="w-4 h-4 rounded-full border-2 border-white shadow-xs"
                            style={{ backgroundColor: preset.primaryColor }}
                          />
                          <span
                            className="w-4 h-4 rounded-full border-2 border-white shadow-xs"
                            style={{ backgroundColor: preset.secondaryColor }}
                          />
                        </div>
                        {isActive && <Check className="w-3.5 h-3.5 text-teal-700" />}
                      </div>
                      <p className="text-[11px] font-bold text-slate-900 truncate">
                        {isBn ? preset.nameBn : preset.nameEn}
                      </p>
                      <p className="text-[10px] text-slate-500 truncate">{preset.fontFamily}</p>
                    </button>
                  );
                })}
              </div>
            </div>

            {/* 3. Hero Template Switcher */}
            <div className="pt-4 border-t border-slate-100 space-y-2.5" data-testid="design-section-hero-template">
              <div className="flex items-center justify-between">
                <span className="text-xs font-bold text-slate-800">
                  {isBn ? 'হিরো টেমপ্লেট' : 'Hero Template'}
                </span>
                <span className="text-[10px] text-slate-400">
                  {isBn ? 'লেখা ঠিক থাকবে' : 'Keeps your copy'}
                </span>
              </div>
              <div className="grid grid-cols-3 gap-2">
                {SECTION_TEMPLATES.intro.map((tpl) => {
                  const isActive = config.sections.intro.template === tpl.id;
                  return (
                    <button
                      key={tpl.id}
                      type="button"
                      data-testid={`design-intro-tpl-${tpl.id}`}
                      onClick={() => onSwitchTemplate('intro', tpl.id)}
                      className={`rounded-xl border p-1.5 text-left transition-all ${
                        isActive
                          ? 'border-teal-600 bg-teal-50/50 ring-1 ring-teal-500/30'
                          : 'border-slate-200 bg-white hover:border-slate-300'
                      }`}
                    >
                      <div className="overflow-hidden rounded-lg pointer-events-none">
                        <TemplateThumbnail
                          kind={tpl.thumbnailKind}
                          primaryColor={config.theme.primaryColor}
                          imageUrl={config.sections.intro.image}
                        />
                      </div>
                      <p className="mt-1.5 text-[10px] font-bold text-slate-800 text-center truncate">
                        {tpl.id === 'classic'
                          ? isBn
                            ? 'ক্লাসিক'
                            : 'Classic'
                          : tpl.id === 'modern'
                          ? isBn
                            ? 'মডার্ন'
                            : 'Modern'
                          : isBn
                          ? 'মিনিমাল'
                          : 'Minimal'}
                      </p>
                    </button>
                  );
                })}
              </div>
            </div>

            {/* 4. Brand Logo & Name */}
            <div className="pt-4 border-t border-slate-100 space-y-3">
              <span className="block text-xs font-bold text-slate-800">
                {isBn ? 'লোগো ও দোকানের নাম' : 'Logo & Store Identity'}
              </span>

              <div className="flex items-center gap-3 p-2.5 rounded-xl border border-slate-200 bg-slate-50/70">
                {config.header.logoImage ? (
                  <img
                    src={config.header.logoImage}
                    alt={config.header.logoText[uiLanguage]}
                    className="w-11 h-11 rounded-xl object-cover border border-slate-200 bg-white shrink-0"
                  />
                ) : (
                  <div
                    className="w-11 h-11 rounded-xl text-white text-sm font-extrabold flex items-center justify-center shrink-0 shadow-xs"
                    style={{ backgroundColor: config.theme.primaryColor }}
                  >
                    {config.header.logoText[uiLanguage].slice(0, 2).toUpperCase()}
                  </div>
                )}

                <div className="flex-1 min-w-0">
                  <p className="text-xs font-bold text-slate-900 truncate">
                    {config.header.logoText[uiLanguage]}
                  </p>
                  <div className="flex items-center gap-1.5 mt-1">
                    <input
                      ref={logoInputRef}
                      type="file"
                      accept="image/*"
                      aria-label="Upload store logo"
                      className="sr-only"
                      onChange={(e) => handleLogoUpload(e.target.files?.[0])}
                    />
                    <button
                      type="button"
                      onClick={() => logoInputRef.current?.click()}
                      className="inline-flex items-center gap-1 px-2 py-1 rounded-md bg-white border border-slate-200 text-[11px] font-semibold text-slate-700 hover:bg-slate-100 transition-colors"
                    >
                      <ImagePlus className="w-3 h-3" />
                      <span>{isBn ? 'লোগো আপলোড' : 'Upload Logo'}</span>
                    </button>
                    {config.header.logoImage && (
                      <button
                        type="button"
                        onClick={() =>
                          onUpdateConfig((prev) => ({
                            ...prev,
                            header: { ...prev.header, logoImage: undefined },
                          }))
                        }
                        aria-label="Remove logo"
                        className="p-1 rounded-md text-slate-400 hover:text-rose-600 hover:bg-rose-50"
                      >
                        <Trash2 className="w-3.5 h-3.5" />
                      </button>
                    )}
                  </div>
                </div>
              </div>

              <div>
                <label
                  htmlFor="design-store-name"
                  className="block text-[11px] font-semibold text-slate-600 mb-1"
                >
                  {isBn ? 'দোকানের নাম' : 'Store Name'} ({uiLanguage.toUpperCase()})
                </label>
                <input
                  id="design-store-name"
                  type="text"
                  value={config.header.logoText[uiLanguage]}
                  onChange={(e) =>
                    onUpdateConfig((prev) => ({
                      ...prev,
                      header: {
                        ...prev.header,
                        logoText: { ...prev.header.logoText, [uiLanguage]: e.target.value },
                      },
                    }))
                  }
                  className="w-full px-3 py-2 rounded-lg border border-slate-300 bg-white text-xs text-slate-900 focus:outline-none focus:border-teal-600"
                />
              </div>
            </div>

            {/* Typography */}
            <div className="pt-4 border-t border-slate-100 space-y-2">
              <label
                htmlFor="design-font-select"
                className="block text-xs font-bold text-slate-800"
              >
                {isBn ? 'টাইপোগ্রাফি / ফন্ট (বাংলা ও ইংরেজি)' : 'Typography / Font'}
              </label>
              <select
                id="design-font-select"
                value={config.theme.fontFamily}
                onChange={(e) =>
                  onUpdateConfig((prev) => ({
                    ...prev,
                    theme: { ...prev.theme, fontFamily: e.target.value as FontFamilyId },
                  }))
                }
                className="w-full px-3 py-2 rounded-lg border border-slate-300 bg-white text-xs font-medium text-slate-900 focus:outline-none focus:border-teal-600"
              >
                {FONT_OPTIONS.map((font) => (
                  <option key={font.id} value={font.id}>
                    {font.label} — {font.scriptTag}
                  </option>
                ))}
              </select>
              <div
                className="p-2.5 rounded-lg bg-slate-50 border border-slate-200/80 text-xs"
                style={{
                  fontFamily:
                    FONT_OPTIONS.find((f) => f.id === config.theme.fontFamily)?.cssFamily,
                }}
              >
                <p className="font-semibold text-slate-900">
                  {FONT_OPTIONS.find((f) => f.id === config.theme.fontFamily)?.sampleEn}
                </p>
                <p className="text-slate-600 mt-0.5">
                  {FONT_OPTIONS.find((f) => f.id === config.theme.fontFamily)?.sampleBn}
                </p>
              </div>
            </div>

            {/* Header Options */}
            <div className="pt-4 border-t border-slate-100 space-y-3">
              <span className="block text-xs font-bold text-slate-800">
                {isBn ? 'হেডার অপশন' : 'Header Options'}
              </span>

              <div>
                <label
                  htmlFor="design-location"
                  className="block text-[11px] font-semibold text-slate-600 mb-1"
                >
                  {isBn ? 'দোকানের ঠিকানা' : 'Store Location'}
                </label>
                <input
                  id="design-location"
                  type="text"
                  value={config.header.location[uiLanguage]}
                  onChange={(e) =>
                    onUpdateConfig((prev) => ({
                      ...prev,
                      header: {
                        ...prev.header,
                        location: { ...prev.header.location, [uiLanguage]: e.target.value },
                      },
                    }))
                  }
                  className="w-full px-3 py-1.5 rounded-lg border border-slate-300 bg-white text-xs text-slate-900"
                />
              </div>

              <div className="space-y-2">
                {(
                  [
                    ['showSearch', isBn ? 'সার্চ বার দেখান' : 'Show Search Bar'],
                    ['showWishlist', isBn ? 'উইশলিস্ট আইকন' : 'Show Wishlist Icon'],
                    ['showCart', isBn ? 'কার্ট আইকন' : 'Show Cart Icon'],
                  ] as const
                ).map(([key, label]) => (
                  <div key={key} className="flex items-center justify-between">
                    <span className="text-xs text-slate-700">{label}</span>
                    <button
                      type="button"
                      role="switch"
                      aria-checked={config.header[key]}
                      aria-label={label}
                      onClick={() =>
                        onUpdateConfig((prev) => ({
                          ...prev,
                          header: { ...prev.header, [key]: !prev.header[key] },
                        }))
                      }
                      className={`relative w-9 h-5 rounded-full transition-colors ${
                        config.header[key] ? 'bg-teal-600' : 'bg-slate-300'
                      }`}
                    >
                      <span
                        className={`block w-3.5 h-3.5 bg-white rounded-full shadow-xs transition-transform ${
                          config.header[key] ? 'translate-x-4.5' : 'translate-x-1'
                        }`}
                      />
                    </button>
                  </div>
                ))}
              </div>
            </div>

            {/* Footer Options */}
            <div className="pt-4 border-t border-slate-100 space-y-3">
              <div className="flex items-center justify-between">
                <span className="text-xs font-bold text-slate-800">
                  {isBn ? 'ফুটার অপশন' : 'Footer Options'}
                </span>
                <button
                  type="button"
                  onClick={() => onSelectSection('footer')}
                  className="text-[11px] font-semibold text-teal-700 hover:underline"
                >
                  {isBn ? 'ফুটার এডিট' : 'Edit Footer'}
                </button>
              </div>

              <div className="grid grid-cols-2 gap-2">
                {SECTION_TEMPLATES.footer.map((tpl) => {
                  const active = config.sections.footer.template === tpl.id;
                  return (
                    <button
                      key={tpl.id}
                      type="button"
                      onClick={() => onSwitchTemplate('footer', tpl.id)}
                      className={`px-2.5 py-2 rounded-lg border text-[11px] font-semibold transition-colors ${
                        active
                          ? 'border-teal-600 bg-teal-50 text-teal-800'
                          : 'border-slate-200 bg-white text-slate-600 hover:border-slate-300'
                      }`}
                    >
                      {isBn ? tpl.labelBn : tpl.name.replace(' Store Footer', '').replace(' Minimal Footer', '')}
                    </button>
                  );
                })}
              </div>

              <div className="grid grid-cols-1 gap-2.5">
                <div>
                  <label htmlFor="design-footer-email" className="block text-[11px] font-semibold text-slate-600 mb-1">
                    {isBn ? 'সাপোর্ট ইমেইল' : 'Support Email'}
                  </label>
                  <input
                    id="design-footer-email"
                    type="email"
                    value={config.footer.email}
                    onChange={(e) =>
                      onUpdateConfig((prev) => ({
                        ...prev,
                        footer: { ...prev.footer, email: e.target.value },
                      }))
                    }
                    className="w-full px-3 py-1.5 rounded-lg border border-slate-300 bg-white text-xs text-slate-900"
                  />
                </div>
                <div>
                  <label htmlFor="design-footer-phone" className="block text-[11px] font-semibold text-slate-600 mb-1">
                    {isBn ? 'হটলাইন নম্বর' : 'Phone Number'}
                  </label>
                  <input
                    id="design-footer-phone"
                    type="text"
                    value={config.footer.phone}
                    onChange={(e) =>
                      onUpdateConfig((prev) => ({
                        ...prev,
                        footer: { ...prev.footer, phone: e.target.value },
                      }))
                    }
                    className="w-full px-3 py-1.5 rounded-lg border border-slate-300 bg-white text-xs text-slate-900"
                  />
                </div>
              </div>

              <div className="flex items-center justify-between pt-1">
                <span className="text-xs text-slate-700">
                  {isBn ? 'নিউজলেটার বক্স দেখান' : 'Show Newsletter Signup'}
                </span>
                <button
                  type="button"
                  role="switch"
                  aria-checked={config.footer.showNewsletter}
                  aria-label="Show newsletter signup"
                  onClick={() =>
                    onUpdateConfig((prev) => ({
                      ...prev,
                      footer: { ...prev.footer, showNewsletter: !prev.footer.showNewsletter },
                    }))
                  }
                  className={`relative w-9 h-5 rounded-full transition-colors ${
                    config.footer.showNewsletter ? 'bg-teal-600' : 'bg-slate-300'
                  }`}
                >
                  <span
                    className={`block w-3.5 h-3.5 bg-white rounded-full shadow-xs transition-transform ${
                      config.footer.showNewsletter ? 'translate-x-4.5' : 'translate-x-1'
                    }`}
                  />
                </button>
              </div>
            </div>
          </div>
        )}

        {/* TAB 2: HOME PAGE (ALL 10 Sections + Drag/Reorder + Show/Hide + Positioning) */}
        {activeTab === 'homepage' && (
          <div className="p-4 space-y-3.5">
            <div>
              <h2 className="text-sm font-bold text-slate-900">
                {isBn ? 'হোম পেজ সেকশনসমূহ' : 'Home Page Sections'}
              </h2>
              <p className="text-xs text-slate-500 mt-0.5">
                {isBn
                  ? 'যেকোনো সেকশনে ক্লিক করলে ডানে এডিট খুলবে। ড্র্যাগ করে ওপর-নিচ সাজান ও দেখান/লুকান।'
                  : 'Click any section to edit on the right. Drag to reorder or toggle visibility.'}
              </p>
            </div>

            <div className="space-y-1.5" data-testid="homepage-section-list">
              {config.sectionOrder.map((sectionId, index) => {
                const section = config.sections[sectionId];
                const isSelected =
                  rightDrawerOpen && target.kind === 'section' && target.sectionId === sectionId;
                const isDragOver = dragOverSectionId === sectionId && draggedSectionId !== sectionId;

                return (
                  <div
                    key={sectionId}
                    data-testid={`homepage-section-row-${sectionId}`}
                    draggable
                    onDragStart={() => setDraggedSectionId(sectionId)}
                    onDragOver={(e) => {
                      e.preventDefault();
                      setDragOverSectionId(sectionId);
                    }}
                    onDragLeave={() => setDragOverSectionId(null)}
                    onDrop={(e) => {
                      e.preventDefault();
                      if (draggedSectionId) {
                        reorderByDrop(draggedSectionId, sectionId);
                      }
                      setDraggedSectionId(null);
                      setDragOverSectionId(null);
                    }}
                    onDragEnd={() => {
                      setDraggedSectionId(null);
                      setDragOverSectionId(null);
                    }}
                    className={`group flex items-center gap-1.5 px-2 py-2 rounded-xl border transition-all ${
                      isDragOver
                        ? 'border-teal-600 ring-2 ring-teal-500/20 bg-teal-50/40'
                        : isSelected
                        ? 'border-teal-600 bg-teal-50/70 ring-1 ring-teal-500/20'
                        : 'border-slate-200 bg-white hover:border-slate-300'
                    }`}
                  >
                    <span
                      title={isBn ? 'ড্র্যাগ করে সরান' : 'Drag to reorder'}
                      className="text-slate-400 hover:text-slate-600 cursor-grab active:cursor-grabbing p-0.5 shrink-0"
                    >
                      <GripVertical className="w-3.5 h-3.5" />
                    </span>

                    <button
                      type="button"
                      data-testid={`homepage-section-btn-${sectionId}`}
                      onClick={() => onSelectSection(sectionId)}
                      className="flex-1 min-w-0 text-left flex items-center gap-1.5 py-0.5"
                    >
                      <span className="text-[10px] font-mono tabular-nums text-slate-400 w-3.5 shrink-0">
                        {index + 1}
                      </span>
                      <span
                        className={`text-xs font-semibold truncate ${
                          !section.visible
                            ? 'text-slate-400 line-through'
                            : isSelected
                            ? 'text-teal-900'
                            : 'text-slate-800 group-hover:text-teal-800'
                        }`}
                      >
                        {SECTION_LABELS[sectionId][uiLanguage]}
                      </span>
                    </button>

                    {/* Quick Up/Down reorder buttons */}
                    <div className="flex items-center shrink-0">
                      <button
                        type="button"
                        disabled={index === 0}
                        onClick={(e) => {
                          e.stopPropagation();
                          moveSectionByOffset(sectionId, -1);
                        }}
                        aria-label={`Move ${SECTION_LABELS[sectionId].en} up`}
                        className="w-5 h-5 rounded inline-flex items-center justify-center text-slate-400 hover:text-slate-800 hover:bg-slate-100 disabled:opacity-20"
                      >
                        <ArrowUp className="w-3 h-3" />
                      </button>
                      <button
                        type="button"
                        disabled={index === config.sectionOrder.length - 1}
                        onClick={(e) => {
                          e.stopPropagation();
                          moveSectionByOffset(sectionId, 1);
                        }}
                        aria-label={`Move ${SECTION_LABELS[sectionId].en} down`}
                        className="w-5 h-5 rounded inline-flex items-center justify-center text-slate-400 hover:text-slate-800 hover:bg-slate-100 disabled:opacity-20"
                      >
                        <ArrowDown className="w-3 h-3" />
                      </button>
                    </div>

                    {/* Show / Hide Switch */}
                    <button
                      type="button"
                      role="switch"
                      aria-checked={section.visible}
                      aria-label={`Toggle ${SECTION_LABELS[sectionId].en} visibility`}
                      onClick={(e) => {
                        e.stopPropagation();
                        onUpdateConfig((prev) => ({
                          ...prev,
                          sections: {
                            ...prev.sections,
                            [sectionId]: {
                              ...prev.sections[sectionId],
                              visible: !prev.sections[sectionId].visible,
                            },
                          },
                        }));
                      }}
                      className={`ml-0.5 relative w-8 h-4.5 rounded-full transition-colors shrink-0 ${
                        section.visible ? 'bg-teal-600' : 'bg-slate-300'
                      }`}
                    >
                      <span
                        className={`block w-3 h-3 bg-white rounded-full shadow-xs transition-transform ${
                          section.visible ? 'translate-x-4' : 'translate-x-0.5'
                        }`}
                      />
                    </button>
                  </div>
                );
              })}
            </div>

            {/* Dedicated Section Positioning Drawer Shortcut */}
            <button
              type="button"
              data-testid="homepage-positioning-btn"
              onClick={onOpenPositioning}
              className={`w-full flex items-center justify-between gap-2 px-3 py-2.5 rounded-xl border text-xs font-semibold transition-all ${
                rightDrawerOpen && target.kind === 'positioning'
                  ? 'border-teal-600 bg-teal-50 text-teal-800'
                  : 'border-slate-200 bg-slate-50/80 text-slate-700 hover:bg-slate-100 hover:border-slate-300'
              }`}
            >
              <span className="inline-flex items-center gap-2">
                <ArrowUpDown className="w-3.5 h-3.5 text-teal-700" />
                <span>{isBn ? 'সেকশন পজিশনিং (সম্পূর্ণ ভিউ)' : 'Section Positioning'}</span>
              </span>
              <ChevronRight className="w-3.5 h-3.5 opacity-60" />
            </button>
          </div>
        )}

        {/* TAB 3: PAGES (All 6 Ready-Made Essential Pages) */}
        {activeTab === 'pages' && (
          <div className="p-4 space-y-3.5">
            <div>
              <h2 className="text-sm font-bold text-slate-900">
                {isBn ? 'প্রয়োজনীয় পেজসমূহ' : 'Essential Pages'}
              </h2>
              <p className="text-xs text-slate-500 mt-0.5">
                {isBn
                  ? 'সব পেজ আগে থেকেই তৈরি আছে। যেকোনো পেজে ক্লিক করে লেখা এডিট করুন।'
                  : 'All policy & info pages come pre-written. Click any page to customize.'}
              </p>
            </div>

            <div className="space-y-1.5">
              {PAGE_ORDER.map((pageId) => {
                const Icon = getPageIcon(pageId);
                const active =
                  rightDrawerOpen && target.kind === 'page' && target.pageId === pageId;
                return (
                  <button
                    key={pageId}
                    type="button"
                    data-testid={`pages-item-${pageId}`}
                    onClick={() => onSelectPage(pageId)}
                    className={`w-full flex items-center justify-between gap-2.5 px-3 py-2.5 rounded-xl border text-left transition-all ${
                      active
                        ? 'border-teal-600 bg-teal-50/70 ring-1 ring-teal-500/20'
                        : 'border-slate-200 bg-white hover:border-slate-300 hover:bg-slate-50/50'
                    }`}
                  >
                    <span className="inline-flex items-center gap-2.5 min-w-0">
                      <span
                        className={`w-7 h-7 rounded-lg inline-flex items-center justify-center shrink-0 ${
                          active
                            ? 'bg-teal-600 text-white'
                            : 'bg-slate-100 text-slate-600'
                        }`}
                      >
                        <Icon className="w-3.5 h-3.5" />
                      </span>
                      <span className="min-w-0">
                        <span className="block text-xs font-semibold text-slate-900 truncate">
                          {PAGE_LABELS[pageId][uiLanguage]}
                        </span>
                        <span className="block text-[10px] text-emerald-700 font-medium">
                          {isBn ? 'প্রস্তুত ✓' : 'Ready ✓'}
                        </span>
                      </span>
                    </span>
                    <ChevronRight className="w-3.5 h-3.5 text-slate-400 shrink-0" />
                  </button>
                );
              })}
            </div>
          </div>
        )}

        {/* TAB 4: SETTINGS (Subdomain, Visibility, Custom Domain) */}
        {activeTab === 'settings' && (
          <div className="p-4 space-y-5">
            <div>
              <h2 className="text-sm font-bold text-slate-900">
                {isBn ? 'ডোমেইন ও স্টোর সেটিংস' : 'Domain & Store Settings'}
              </h2>
              <p className="text-xs text-slate-500 mt-0.5">
                {isBn
                  ? 'আপনার দোকানের ওয়েব লিংক, লাইভ স্ট্যাটাস ও কাস্টম ডোমেইন নিয়ন্ত্রণ করুন।'
                  : 'Manage your live store link, public visibility, and custom domain.'}
              </p>
            </div>

            {/* Store Visibility Toggle */}
            <div className="rounded-xl border border-slate-200 bg-slate-50/70 p-3.5 space-y-2.5">
              <div className="flex items-center justify-between gap-2">
                <div>
                  <p className="text-xs font-bold text-slate-900">
                    {isBn ? 'ওয়েবসাইট ভিজিবিলিটি' : 'Website Visibility'}
                  </p>
                  <p className="text-[11px] text-slate-500 mt-0.5">
                    {config.domain.visible
                      ? isBn
                        ? 'সবাই আপনার স্টোর দেখতে পাচ্ছে'
                        : 'Publicly visible to shoppers'
                      : isBn
                      ? 'এখন শুধুমাত্র আপনি দেখতে পাচ্ছেন'
                      : 'Hidden while you edit'}
                  </p>
                </div>

                <button
                  type="button"
                  role="switch"
                  aria-checked={config.domain.visible}
                  aria-label="Website Visibility"
                  onClick={() =>
                    onUpdateConfig((prev) => ({
                      ...prev,
                      domain: { ...prev.domain, visible: !prev.domain.visible },
                    }))
                  }
                  className={`relative w-10 h-5.5 rounded-full transition-colors shrink-0 ${
                    config.domain.visible ? 'bg-teal-600' : 'bg-slate-300'
                  }`}
                >
                  <span
                    className={`block w-4 h-4 bg-white rounded-full shadow-xs transition-transform ${
                      config.domain.visible ? 'translate-x-5' : 'translate-x-1'
                    }`}
                  />
                </button>
              </div>

              <div className="flex items-center justify-between pt-2 border-t border-slate-200/80 text-[11px]">
                <span
                  className={`inline-flex items-center gap-1.5 font-semibold ${
                    config.domain.visible ? 'text-emerald-700' : 'text-amber-700'
                  }`}
                >
                  <span
                    className={`w-2 h-2 rounded-full ${
                      config.domain.visible ? 'bg-emerald-500' : 'bg-amber-500'
                    }`}
                  />
                  <span>
                    {config.domain.visible
                      ? isBn
                        ? 'লাইভ আছে'
                        : 'Live'
                      : isBn
                      ? 'লুকানো'
                      : 'Hidden'}
                  </span>
                </span>
                <button
                  type="button"
                  onClick={onVisitWebsite}
                  className="inline-flex items-center gap-1 font-semibold text-teal-700 hover:underline"
                >
                  <span>{isBn ? 'সাইট দেখুন' : 'Visit site'}</span>
                  <ExternalLink className="w-3 h-3" />
                </button>
              </div>
            </div>

            {/* Free Subdomain (Locked once published; editable only during initial setup) */}
            <div className="space-y-2.5">
              <div className="flex items-center justify-between">
                <label htmlFor="settings-subdomain" className="text-xs font-bold text-slate-800">
                  {isBn ? 'ফ্রি সাবডোমেইন লিংক' : 'Free Subdomain'}
                </label>
                <span className="text-[10px] font-semibold text-teal-700">
                  {hasStore ? (isBn ? 'সক্রিয় ও লকড' : 'Active & Locked') : isBn ? 'ফ্রি' : 'Free'}
                </span>
              </div>

              {hasStore ? (
                <div className="rounded-xl bg-emerald-50/70 border border-emerald-200 px-3 py-2.5 space-y-1">
                  <div className="flex items-center justify-between gap-2 text-xs">
                    <span className="font-mono font-bold text-slate-900 truncate" dir="ltr">
                      https://{config.domain.subdomain}.{config.domain.baseDomain}
                    </span>
                    <span className="text-[10px] font-bold text-emerald-700 shrink-0">
                      {isBn ? 'লাইভ' : 'Live'}
                    </span>
                  </div>
                  <p className="text-[11px] text-slate-600">
                    {isBn
                      ? 'স্টোর পাবলিশ হয়ে যাওয়ায় সাবডোমেইন স্থায়ীভাবে সেট করা আছে।'
                      : 'Your subdomain is locked once published. Connect a custom domain anytime below.'}
                  </p>
                </div>
              ) : (
                <>
                  <div className="flex items-center rounded-lg border border-slate-300 bg-white overflow-hidden focus-within:border-teal-600">
                    <Globe className="w-3.5 h-3.5 text-slate-400 ml-2.5 shrink-0" />
                    <input
                      id="settings-subdomain"
                      type="text"
                      value={subdomainDraft}
                      onChange={(e) => setSubdomainDraft(e.target.value)}
                      onKeyDown={(e) => {
                        if (e.key === 'Enter') handleUpdateSubdomain();
                      }}
                      className="flex-1 px-2 py-2 text-xs font-mono font-semibold text-slate-900 focus:outline-none min-w-0"
                    />
                    <span className="px-2 py-2 bg-slate-50 border-l border-slate-200 text-[10px] font-mono text-slate-500 whitespace-nowrap">
                      .{config.domain.baseDomain}
                    </span>
                  </div>

                  {subdomainCheck.status === 'valid' ? (
                    <p className="inline-flex items-center gap-1 text-[11px] font-medium text-emerald-700">
                      <CheckCircle2 className="w-3.5 h-3.5 shrink-0" />
                      <span>{isBn ? subdomainCheck.messageBn : subdomainCheck.messageEn}</span>
                    </p>
                  ) : (
                    <div className="space-y-1.5">
                      <p className="inline-flex items-center gap-1 text-[11px] font-medium text-amber-700">
                        <AlertCircle className="w-3.5 h-3.5 shrink-0" />
                        <span>{isBn ? subdomainCheck.messageBn : subdomainCheck.messageEn}</span>
                      </p>
                      {subdomainCheck.suggestions.length > 0 && (
                        <div className="flex flex-wrap gap-1">
                          {subdomainCheck.suggestions.map((sug) => (
                            <button
                              key={sug}
                              type="button"
                              onClick={() => setSubdomainDraft(sug)}
                              className="px-2 py-0.5 rounded bg-amber-50 border border-amber-200 text-[10px] font-mono font-semibold text-amber-900 hover:bg-amber-100"
                            >
                              {sug}
                            </button>
                          ))}
                        </div>
                      )}
                    </div>
                  )}

                  <button
                    type="button"
                    disabled={subdomainCheck.status !== 'valid'}
                    onClick={handleUpdateSubdomain}
                    className="w-full py-2 px-3 rounded-lg bg-slate-900 text-white text-xs font-semibold hover:bg-slate-800 disabled:opacity-40 inline-flex items-center justify-center gap-1.5 transition-colors"
                  >
                    {urlUpdated && <Check className="w-3.5 h-3.5" />}
                    <span>
                      {urlUpdated
                        ? isBn
                          ? 'URL আপডেট হয়েছে'
                          : 'URL Updated'
                        : isBn
                        ? 'URL আপডেট করুন'
                        : 'Update URL'}
                    </span>
                  </button>

                  <div className="rounded-lg bg-slate-50 border border-slate-200 px-3 py-2 text-[11px] flex items-center justify-between gap-2">
                    <span className="font-mono font-semibold text-slate-800 truncate">
                      https://{config.domain.subdomain}.{config.domain.baseDomain}
                    </span>
                    <span className="text-[10px] font-bold text-emerald-700 shrink-0">
                      {config.domain.visible ? (isBn ? 'লাইভ' : 'Live') : isBn ? 'ড্রাফট' : 'Draft'}
                    </span>
                  </div>
                </>
              )}
            </div>

            {/* Collapsible Advanced Settings (Custom Domain) */}
            <div className="rounded-xl border border-slate-200 overflow-hidden bg-white">
              <button
                type="button"
                onClick={() => setAdvancedDomainOpen((v) => !v)}
                aria-expanded={advancedDomainOpen}
                className="w-full px-3.5 py-2.5 flex items-center justify-between text-xs font-semibold text-slate-700 hover:bg-slate-50"
              >
                <span>{isBn ? 'অ্যাডভান্সড: কাস্টম ডোমেইন' : 'Advanced: Custom Domain'}</span>
                {advancedDomainOpen ? (
                  <ChevronUp className="w-4 h-4 text-slate-400" />
                ) : (
                  <ChevronDown className="w-4 h-4 text-slate-400" />
                )}
              </button>

              {advancedDomainOpen && (
                <div className="px-3.5 pb-3.5 pt-2 border-t border-slate-100 space-y-2.5">
                  <div className="flex items-start gap-2 rounded-lg bg-slate-50 border border-slate-200/80 p-2.5 text-[11px] text-slate-600">
                    <Info className="w-3.5 h-3.5 text-slate-400 shrink-0 mt-0.5" />
                    <p>
                      {isBn
                        ? `আপনার ডোমেইনের DNS-এ CNAME রেকর্ড হিসেবে ${config.domain.baseDomain || 'scalenowbd.com'} যুক্ত করুন।`
                        : `Point a CNAME record to ${config.domain.baseDomain || 'scalenowbd.com'} at your registrar.`}
                    </p>
                  </div>
                  <input
                    type="text"
                    value={customDomainDraft}
                    onChange={(e) => setCustomDomainDraft(e.target.value)}
                    placeholder="shop.yourdomain.com"
                    className="w-full px-2.5 py-2 rounded-lg border border-slate-300 text-xs text-slate-900 focus:outline-none focus:border-teal-600"
                  />
                  <button
                    type="button"
                    onClick={handleSaveCustomDomain}
                    className="w-full py-2 px-3 rounded-lg bg-teal-700 text-white text-xs font-semibold hover:bg-teal-800 inline-flex items-center justify-center gap-1.5"
                  >
                    {customSaved && <Check className="w-3.5 h-3.5" />}
                    <span>
                      {customSaved
                        ? isBn
                          ? 'সংরক্ষিত হয়েছে'
                          : 'Saved'
                        : isBn
                        ? 'কাস্টম ডোমেইন যুক্ত করুন'
                        : 'Connect Custom Domain'}
                    </span>
                  </button>
                  {config.domain.customDomain && (
                    <p className="text-[11px] text-slate-600">
                      <strong className="font-mono text-slate-900">
                        {config.domain.customDomain}
                      </strong>{' '}
                      ·{' '}
                      <span className="text-teal-700 font-semibold">
                        {config.domain.customDomainVerified
                          ? isBn
                            ? 'DNS প্রস্তুত (মক)'
                            : 'Mock Verified'
                          : isBn
                          ? 'অপেক্ষমাণ'
                          : 'Pending'}
                      </span>
                    </p>
                  )}
                </div>
              )}
            </div>

            {/* Current Business Type (Prominent) + Compact Switch Options with Reset Warning */}
            <div className="pt-3 border-t border-slate-100 space-y-2.5">
              <div className="rounded-xl border border-teal-200 bg-teal-50/50 p-3 space-y-1">
                <p className="text-[10px] font-bold uppercase tracking-wide text-teal-700">
                  {isBn ? 'আপনার বর্তমান স্টোর টাইপ' : 'Active Store Type'}
                </p>
                <p className="text-xs font-bold text-slate-900">
                  {config.businessType === 'fashion'
                    ? isBn
                      ? 'ফ্যাশন ও পোশাক (Fashion & Clothing)'
                      : 'Fashion & Clothing'
                    : isBn
                    ? 'জেনারেল ই-কমার্স (General E-commerce)'
                    : 'General E-commerce'}
                </p>
              </div>

              <div className="space-y-1.5">
                <p className="text-[10px] font-semibold text-slate-500">
                  {isBn ? 'অন্যান্য অপশন (বদলালে বর্তমান ডিজাইন রিসেট হবে)' : 'Other options (switching resets current design)'}
                </p>
                <div className="grid grid-cols-1 gap-1.5">
                  <button
                    type="button"
                    onClick={() => {
                      const other: ActiveBusinessTypeId =
                        config.businessType === 'fashion' ? 'ecommerce' : 'fashion';
                      if (onSwitchBusinessTypeDirect) onSwitchBusinessTypeDirect(other);
                      else onRestartWizard();
                    }}
                    className="w-full inline-flex items-center justify-between px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white text-[11px] font-semibold text-slate-700 hover:bg-slate-50"
                  >
                    <span>
                      {config.businessType === 'fashion'
                        ? isBn
                          ? 'জেনারেল ই-কমার্সে যান'
                          : 'Switch to General E-commerce'
                        : isBn
                        ? 'ফ্যাশন স্টোরে যান'
                        : 'Switch to Fashion & Clothing'}
                    </span>
                    <RotateCcw className="w-3 h-3 text-slate-400" />
                  </button>

                  {onConnectWebsite && (
                    <button
                      type="button"
                      onClick={onConnectWebsite}
                      className="w-full inline-flex items-center justify-between px-2.5 py-1.5 rounded-lg border border-rose-200 bg-rose-50/50 text-[11px] font-semibold text-rose-700 hover:bg-rose-50"
                    >
                      <span>
                        {isBn
                          ? 'WooCommerce / নিজস্ব ওয়েবসাইটে সুইচ করুন'
                          : 'Switch to WooCommerce / Own Site'}
                      </span>
                      <ExternalLink className="w-3 h-3" />
                    </button>
                  )}
                </div>
              </div>
            </div>
          </div>
        )}
      </div>

      {/* Sticky Publish Footer Bar inside Left Panel (shown in 2-panel mode; Right Drawer displays it when open) */}
      {!rightDrawerOpen && (
        <div className="p-3 border-t border-slate-200 bg-white shrink-0">
          <button
            type="button"
            data-testid="left-publish-btn"
            onClick={onPublishChanges}
            className={`w-full py-2.5 px-4 rounded-xl text-xs font-bold inline-flex items-center justify-center gap-2 transition-colors shadow-xs ${
              publishedFeedback
                ? 'bg-emerald-600 text-white'
                : 'bg-teal-700 text-white hover:bg-teal-800'
            }`}
          >
            {publishedFeedback && <Check className="w-4 h-4" />}
            <span>
              {publishedFeedback
                ? isBn
                  ? 'ওয়েবসাইট লাইভ হয়েছে ✓'
                  : 'Changes Published ✓'
                : isBn
                ? 'ওয়েবসাইট লাইভ করুন'
                : 'Publish changes'}
            </span>
          </button>
        </div>
      )}
    </aside>
  );
}
