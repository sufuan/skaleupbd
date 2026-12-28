import { useState, useRef, useEffect } from 'react';
import {
  ArrowDown,
  ArrowUp,
  Check,
  GripVertical,
  ImagePlus,
  Pencil,
  RotateCcw,
  Sparkles,
  Upload,
  X,
} from 'lucide-react';
import {
  FONT_OPTIONS,
  PRIMARY_COLOR_PRESETS,
  SECONDARY_COLOR_PRESETS,
} from '../data/fonts';
import {
  PAGE_LABELS,
  SECTION_LABELS,
  SECTION_TEMPLATES,
  getTemplateMeta,
} from '../data/templates';
import type {
  FontFamilyId,
  InspectorTarget,
  Language,
  LocalizedSectionText,
  SectionId,
  StoreConfig,
} from '../types/store';
import { TemplateThumbnail } from './TemplateThumbnail';
import { isEmbedded, uploadImage } from '../bridge';

interface RightPanelProps {
  config: StoreConfig;
  target: InspectorTarget;
  uiLanguage: Language;
  onUpdateConfig: (updater: (prev: StoreConfig) => StoreConfig) => void;
  onSwitchTemplate: (sectionId: SectionId, templateId: string) => void;
  onPublishChanges: () => void;
  publishedFeedback: boolean;
  onClose?: () => void;
}

export function RightPanel({
  config,
  target,
  uiLanguage,
  onUpdateConfig,
  onSwitchTemplate,
  onPublishChanges,
  publishedFeedback,
  onClose,
}: RightPanelProps) {
  const [editLang, setEditLang] = useState<Language>(config.storeLanguage);
  const [templateDrawerOpen, setTemplateDrawerOpen] = useState(false);
  const [draggedSectionId, setDraggedSectionId] = useState<SectionId | null>(null);
  const [dragOverSectionId, setDragOverSectionId] = useState<SectionId | null>(null);
  const fileInputRef = useRef<HTMLInputElement>(null);
  const isBn = uiLanguage === 'bn';

  const targetSectionKey = target.kind === 'section' ? target.sectionId : target.kind;

  useEffect(() => {
    setTemplateDrawerOpen(false);
  }, [targetSectionKey]);

  useEffect(() => {
    setEditLang(config.storeLanguage);
  }, [config.storeLanguage]);

  const handleFileUpload = (
    file: File | undefined,
    onLoadDataUrl: (dataUrl: string) => void
  ) => {
    if (!file || !file.type.startsWith('image/')) return;
    if (isEmbedded) {
      uploadImage(file)
        .then((url) => onLoadDataUrl(url))
        .catch(() => {
          // Ignore upload error silently; user can retry
        });
      return;
    }
    const reader = new FileReader();
    reader.onload = () => {
      if (typeof reader.result === 'string') {
        onLoadDataUrl(reader.result);
      }
    };
    reader.readAsDataURL(file);
  };

  const renderSectionEditor = (sectionId: SectionId) => {
    const section = config.sections[sectionId];
    const currentTemplate = getTemplateMeta(sectionId, section.template);
    const availableTemplates = SECTION_TEMPLATES[sectionId];
    const textValues = section.texts[editLang];

    const updateText = (field: keyof LocalizedSectionText, value: string) => {
      const limits: Record<keyof LocalizedSectionText, number> = {
        promoTitle: 80,
        title: 80,
        subtitle: 100,
        buttonText: 20,
      };
      const clamped = value.slice(0, limits[field]);
      onUpdateConfig((prev) => ({
        ...prev,
        sections: {
          ...prev.sections,
          [sectionId]: {
            ...prev.sections[sectionId],
            texts: {
              ...prev.sections[sectionId].texts,
              [editLang]: {
                ...prev.sections[sectionId].texts[editLang],
                [field]: clamped,
              },
            },
          },
        },
      }));
    };

    if (templateDrawerOpen) {
      return (
        <div className="flex-1 flex flex-col overflow-hidden">
          <div className="px-4 py-3.5 border-b border-slate-200 flex items-center justify-between gap-2">
            <div>
              <h2 className="text-sm font-bold text-slate-900">
                {isBn
                  ? `${SECTION_LABELS[sectionId].bn} টেমপ্লেট`
                  : `${SECTION_LABELS[sectionId].en} Templates`}
              </h2>
              <p className="text-xs text-slate-500">
                {isBn
                  ? 'টেমপ্লেট বদলালে আপনার লেখা অপরিবর্তিত থাকবে।'
                  : 'Your custom texts stay intact when switching designs.'}
              </p>
            </div>
            <button
              type="button"
              onClick={() => setTemplateDrawerOpen(false)}
              aria-label="Close templates drawer"
              className="w-7 h-7 rounded-lg inline-flex items-center justify-center text-slate-500 hover:bg-slate-100 hover:text-slate-900"
            >
              <X className="w-4 h-4" />
            </button>
          </div>

          <div className="flex-1 overflow-y-auto builder-scroll p-4 space-y-4">
            {availableTemplates.map((tpl) => {
              const isActive = tpl.id === section.template;
              return (
                <div
                  key={tpl.id}
                  className={`rounded-xl border p-3.5 transition-colors ${
                    isActive
                      ? 'border-teal-600 bg-teal-50/40'
                      : 'border-slate-200 bg-white hover:border-slate-300'
                  }`}
                >
                  <div className="flex items-center justify-between gap-2 mb-2">
                    <span className="text-xs font-bold text-slate-900">
                      {isBn ? tpl.labelBn : tpl.name}
                    </span>
                    {isActive && (
                      <span className="inline-flex items-center gap-1 text-[11px] font-semibold text-teal-700">
                        <Check className="w-3.5 h-3.5" />
                        <span>{isBn ? 'ব্যবহৃত' : 'Active'}</span>
                      </span>
                    )}
                  </div>

                  <TemplateThumbnail
                    kind={tpl.thumbnailKind}
                    primaryColor={config.theme.primaryColor}
                    imageUrl={section.image}
                  />

                  <p className="text-xs text-slate-600 mt-2.5 leading-relaxed">
                    {tpl.description}
                  </p>

                  <button
                    type="button"
                    onClick={() => {
                      onSwitchTemplate(sectionId, tpl.id);
                      setTemplateDrawerOpen(false);
                    }}
                    disabled={isActive}
                    className={`mt-3 w-full py-2 px-3 rounded-lg text-xs font-semibold transition-colors ${
                      isActive
                        ? 'bg-teal-700/15 text-teal-800 cursor-default'
                        : 'bg-slate-900 text-white hover:bg-slate-800'
                    }`}
                  >
                    {isActive
                      ? isBn
                        ? 'বর্তমানে ব্যবহৃত'
                        : 'Currently in use'
                      : isBn
                      ? 'এই টেমপ্লেট ব্যবহার করুন'
                      : 'Use this template'}
                  </button>
                </div>
              );
            })}
          </div>
        </div>
      );
    }

    return (
      <div className="flex-1 overflow-y-auto builder-scroll p-4 space-y-5">
        {/* Section header + Show/Hide toggle */}
        <div className="flex items-start justify-between gap-3">
          <div>
            <h2 className="text-sm font-bold text-slate-900">
              {SECTION_LABELS[sectionId][uiLanguage]}
            </h2>
            <p className="text-xs text-slate-500 mt-0.5">
              {isBn
                ? 'লিখলেই মাঝের প্রিভিউ সাথে সাথে বদলাবে।'
                : 'Every keystroke updates the live preview instantly.'}
            </p>
          </div>
          <label className="inline-flex items-center gap-2 shrink-0 cursor-pointer">
            <span className="text-xs font-medium text-slate-600">
              {section.visible ? (isBn ? 'দৃশ্যমান' : 'Show') : isBn ? 'লুকানো' : 'Hide'}
            </span>
            <button
              type="button"
              role="switch"
              aria-checked={section.visible}
              aria-label={`Toggle ${SECTION_LABELS[sectionId].en} visibility`}
              onClick={() =>
                onUpdateConfig((prev) => ({
                  ...prev,
                  sections: {
                    ...prev.sections,
                    [sectionId]: {
                      ...prev.sections[sectionId],
                      visible: !prev.sections[sectionId].visible,
                    },
                  },
                }))
              }
              className={`relative w-9 h-5 rounded-full transition-colors ${
                section.visible ? 'bg-teal-600' : 'bg-slate-300'
              }`}
            >
              <span
                className={`block w-3.5 h-3.5 bg-white rounded-full shadow-xs transition-transform ${
                  section.visible ? 'translate-x-4.5' : 'translate-x-1'
                }`}
              />
            </button>
          </label>
        </div>

        {/* Currently using template card */}
        <div className="rounded-xl border border-slate-200 bg-slate-50/70 p-3 space-y-2.5">
          <div className="flex items-center justify-between gap-2">
            <p className="text-xs font-semibold text-slate-700 truncate">
              {isBn ? 'বর্তমানে ব্যবহৃত: ' : 'Currently using: '}
              <span className="text-slate-900">
                {isBn ? currentTemplate.labelBn : currentTemplate.name}
              </span>
            </p>
            <button
              type="button"
              onClick={() => setTemplateDrawerOpen(true)}
              aria-label="Edit template"
              className="inline-flex items-center gap-1 px-2.5 py-1 rounded-md bg-white border border-slate-200 text-xs font-semibold text-slate-700 hover:bg-slate-100 transition-colors shrink-0"
            >
              <Pencil className="w-3 h-3" />
              <span>{isBn ? 'পরিবর্তন' : 'Edit'}</span>
            </button>
          </div>

          <TemplateThumbnail
            kind={currentTemplate.thumbnailKind}
            primaryColor={config.theme.primaryColor}
            imageUrl={section.image}
          />
        </div>

        {/* Active AI Custom Element Styles for this section */}
        {(() => {
          const sectionOverrides = Object.entries(config.elementStyles ?? {}).filter(([k]) =>
            k.startsWith(`${sectionId}.`)
          );
          if (sectionOverrides.length === 0) return null;
          return (
            <div className="rounded-xl border border-teal-200/80 bg-teal-50/50 p-3 space-y-2">
              <div className="flex items-center justify-between gap-2">
                <span className="inline-flex items-center gap-1.5 text-[11px] font-bold text-teal-900">
                  <Sparkles className="w-3.5 h-3.5 text-teal-600" />
                  <span>{isBn ? 'কাস্টম AI স্টাইল' : 'Custom AI Styles'}</span>
                </span>
                <button
                  type="button"
                  onClick={() =>
                    onUpdateConfig((prev) => {
                      const next = { ...(prev.elementStyles ?? {}) };
                      for (const [key] of sectionOverrides) {
                        delete next[key];
                      }
                      return { ...prev, elementStyles: next };
                    })
                  }
                  className="inline-flex items-center gap-1 text-[11px] font-semibold text-teal-700 hover:text-teal-950"
                >
                  <RotateCcw className="w-3 h-3" />
                  <span>{isBn ? 'রিসেট' : 'Reset'}</span>
                </button>
              </div>
              <div className="flex flex-wrap gap-1.5">
                {sectionOverrides.map(([key, styleObj]) => {
                  const kind = key.split('.')[1];
                  return (
                    <span
                      key={key}
                      className="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-md bg-white border border-teal-200/80 text-[11px] font-medium text-slate-700"
                    >
                      {styleObj.backgroundColor && (
                        <span
                          className="w-2.5 h-2.5 rounded-full border border-slate-300"
                          style={{ backgroundColor: styleObj.backgroundColor }}
                        />
                      )}
                      <span className="capitalize">{kind}</span>
                    </span>
                  );
                })}
              </div>
            </div>
          );
        })()}

        {/* EN / BN content language tabs */}
        <div>
          <div className="flex items-center justify-between mb-3">
            <span className="text-xs font-semibold text-slate-800">
              {isBn ? 'সেকশনের লেখা ও শিরোনাম' : 'Section Copy'}
            </span>
            <div
              className="inline-flex items-center p-0.5 bg-slate-100 rounded-lg border border-slate-200"
              role="tablist"
              aria-label="Content language"
            >
              <button
                type="button"
                role="tab"
                aria-selected={editLang === 'en'}
                onClick={() => setEditLang('en')}
                className={`px-2.5 py-1 rounded-md text-xs font-semibold transition-colors ${
                  editLang === 'en'
                    ? 'bg-teal-700 text-white'
                    : 'text-slate-600 hover:text-slate-900'
                }`}
              >
                EN
              </button>
              <button
                type="button"
                role="tab"
                aria-selected={editLang === 'bn'}
                onClick={() => setEditLang('bn')}
                className={`px-2.5 py-1 rounded-md text-xs font-semibold transition-colors ${
                  editLang === 'bn'
                    ? 'bg-teal-700 text-white'
                    : 'text-slate-600 hover:text-slate-900'
                }`}
              >
                BN
              </button>
            </div>
          </div>

          <div className="space-y-3.5">
            <div>
              <label
                htmlFor={`promo-${sectionId}`}
                className="block text-xs font-medium text-slate-700 mb-1"
              >
                {isBn ? 'প্রোমো শিরোনাম' : 'Promo Title'} ({editLang.toUpperCase()})
              </label>
              <input
                id={`promo-${sectionId}`}
                type="text"
                value={textValues.promoTitle}
                onChange={(e) => updateText('promoTitle', e.target.value)}
                className="w-full px-3 py-2 rounded-lg border border-slate-300 bg-white text-xs text-slate-900 focus:outline-none focus:border-teal-600"
              />
            </div>

            <div>
              <label
                htmlFor={`title-${sectionId}`}
                className="block text-xs font-medium text-slate-700 mb-1"
              >
                {isBn ? 'মূল শিরোনাম' : 'Title'} ({editLang.toUpperCase()})
              </label>
              <input
                id={`title-${sectionId}`}
                type="text"
                value={textValues.title}
                onChange={(e) => updateText('title', e.target.value)}
                className="w-full px-3 py-2 rounded-lg border border-slate-300 bg-white text-xs text-slate-900 focus:outline-none focus:border-teal-600"
              />
            </div>

            <div>
              <div className="flex items-center justify-between mb-1">
                <label
                  htmlFor={`subtitle-${sectionId}`}
                  className="text-xs font-medium text-slate-700"
                >
                  {isBn ? 'সাবটাইটেল' : 'Subtitle'} ({editLang.toUpperCase()})
                </label>
                <span className="text-[11px] font-mono tabular-nums text-slate-400">
                  {textValues.subtitle.length}/100
                </span>
              </div>
              <textarea
                id={`subtitle-${sectionId}`}
                rows={3}
                maxLength={100}
                value={textValues.subtitle}
                onChange={(e) => updateText('subtitle', e.target.value)}
                className="w-full px-3 py-2 rounded-lg border border-slate-300 bg-white text-xs text-slate-900 focus:outline-none focus:border-teal-600 resize-none leading-relaxed"
              />
            </div>

            {/* Button Toggle & Text */}
            <div className="pt-2 border-t border-slate-100 space-y-2.5">
              <div className="flex items-center justify-between">
                <span className="text-xs font-semibold text-slate-800">
                  {isBn ? 'বাটন' : 'Button'}
                </span>
                <button
                  type="button"
                  role="switch"
                  aria-checked={section.showButton}
                  aria-label="Show section button"
                  onClick={() =>
                    onUpdateConfig((prev) => ({
                      ...prev,
                      sections: {
                        ...prev.sections,
                        [sectionId]: {
                          ...prev.sections[sectionId],
                          showButton: !prev.sections[sectionId].showButton,
                        },
                      },
                    }))
                  }
                  className={`relative w-9 h-5 rounded-full transition-colors ${
                    section.showButton ? 'bg-teal-600' : 'bg-slate-300'
                  }`}
                >
                  <span
                    className={`block w-3.5 h-3.5 bg-white rounded-full shadow-xs transition-transform ${
                      section.showButton ? 'translate-x-4.5' : 'translate-x-1'
                    }`}
                  />
                </button>
              </div>

              {section.showButton && (
                <div>
                  <div className="flex items-center justify-between mb-1">
                    <label
                      htmlFor={`btn-${sectionId}`}
                      className="text-xs font-medium text-slate-700"
                    >
                      {isBn ? 'বাটনের লেখা' : 'Button Text'} ({editLang.toUpperCase()})
                    </label>
                    <span className="text-[11px] font-mono tabular-nums text-slate-400">
                      {textValues.buttonText.length}/20
                    </span>
                  </div>
                  <input
                    id={`btn-${sectionId}`}
                    type="text"
                    maxLength={20}
                    value={textValues.buttonText}
                    onChange={(e) => updateText('buttonText', e.target.value)}
                    className="w-full px-3 py-2 rounded-lg border border-slate-300 bg-white text-xs text-slate-900 focus:outline-none focus:border-teal-600"
                  />
                </div>
              )}
            </div>

            {/* Section Image Upload */}
            <div className="pt-2 border-t border-slate-100 space-y-2">
              <span className="block text-xs font-semibold text-slate-800">
                {isBn ? 'সেকশন ছবি আপলোড' : 'Section Image'}
              </span>
              <div className="relative h-28 rounded-lg overflow-hidden border border-slate-200 bg-slate-100">
                <img
                  src={section.image}
                  alt={SECTION_LABELS[sectionId].en}
                  referrerPolicy="no-referrer"
                  className="w-full h-full object-cover"
                />
                <input
                  ref={fileInputRef}
                  type="file"
                  accept="image/*"
                  aria-label="Upload section image"
                  className="sr-only"
                  onChange={(e) =>
                    handleFileUpload(e.target.files?.[0], (dataUrl) => {
                      onUpdateConfig((prev) => ({
                        ...prev,
                        sections: {
                          ...prev.sections,
                          [sectionId]: {
                            ...prev.sections[sectionId],
                            image: dataUrl,
                          },
                        },
                      }));
                    })
                  }
                />
                <button
                  type="button"
                  onClick={() => fileInputRef.current?.click()}
                  className="absolute bottom-2 right-2 inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg bg-slate-900/85 text-white text-[11px] font-semibold hover:bg-slate-900 transition-colors"
                >
                  <Upload className="w-3 h-3" />
                  <span>{isBn ? 'ছবি বদলান' : 'Upload Image'}</span>
                </button>
              </div>
            </div>

            {/* Extra Banner Editor when editing Banners section */}
            {sectionId === 'banners' && (
              <div className="pt-3 border-t border-slate-100 space-y-3">
                <span className="block text-xs font-semibold text-slate-800">
                  {isBn ? '৩টি ব্যানার কার্ড' : 'Promo Banner Cards (3)'}
                </span>
                {config.banners.map((banner, idx) => (
                  <div
                    key={banner.id}
                    className="p-2.5 rounded-lg border border-slate-200 bg-slate-50/70 space-y-2"
                  >
                    <div className="flex items-center gap-2">
                      <img
                        src={banner.image}
                        alt={banner.title[editLang]}
                        referrerPolicy="no-referrer"
                        className="w-12 h-9 rounded object-cover border border-slate-200 shrink-0"
                      />
                      <div className="flex-1 min-w-0">
                        <label className="text-[11px] font-medium text-slate-500 block">
                          Banner {idx + 1}
                        </label>
                        <input
                          type="text"
                          value={banner.title[editLang]}
                          onChange={(e) => {
                            const nextVal = e.target.value;
                            onUpdateConfig((prev) => ({
                              ...prev,
                              banners: prev.banners.map((b) =>
                                b.id === banner.id
                                  ? { ...b, title: { ...b.title, [editLang]: nextVal } }
                                  : b
                              ),
                            }));
                          }}
                          className="w-full px-2 py-1 rounded border border-slate-300 bg-white text-xs text-slate-900"
                        />
                      </div>
                      <label className="p-1.5 rounded-md border border-slate-200 bg-white text-slate-600 hover:text-slate-900 cursor-pointer shrink-0">
                        <ImagePlus className="w-3.5 h-3.5" />
                        <input
                          type="file"
                          accept="image/*"
                          className="sr-only"
                          aria-label={`Upload image for Banner ${idx + 1}`}
                          onChange={(e) =>
                            handleFileUpload(e.target.files?.[0], (dataUrl) => {
                              onUpdateConfig((prev) => ({
                                ...prev,
                                banners: prev.banners.map((b) =>
                                  b.id === banner.id ? { ...b, image: dataUrl } : b
                                ),
                              }));
                            })
                          }
                        />
                      </label>
                    </div>
                  </div>
                ))}
              </div>
            )}
          </div>
        </div>
      </div>
    );
  };

  const renderGlobalSettings = () => (
    <div className="flex-1 overflow-y-auto builder-scroll p-4 space-y-6">
      <div>
        <h2 className="text-sm font-bold text-slate-900">
          {isBn ? 'টাইপোগ্রাফি ও রঙ' : 'Typography & Color'}
        </h2>
        <p className="text-xs text-slate-500 mt-0.5">
          {isBn
            ? 'রঙ বা ফন্ট বদলালেই স্টোর প্রিভিউ সাথে সাথে আপডেট হবে।'
            : 'Customize brand colors, Bangla/English fonts, header, and footer.'}
        </p>
      </div>

      {/* Theme Colors */}
      <div className="space-y-4">
        <div>
          <label htmlFor="primary-color-hex" className="block text-xs font-semibold text-slate-800 mb-1.5">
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
              className="w-9 h-9 rounded-lg border border-slate-300 p-0.5 cursor-pointer bg-white shrink-0"
            />
            <input
              id="primary-color-hex"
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
              className="flex-1 px-3 py-2 rounded-lg border border-slate-300 bg-white text-xs font-mono text-slate-900"
            />
          </div>
          <div className="flex flex-wrap gap-1.5 mt-2">
            {PRIMARY_COLOR_PRESETS.map((swatch) => (
              <button
                key={swatch.hex}
                type="button"
                aria-label={`Primary color ${swatch.name}`}
                title={swatch.name}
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
          <label htmlFor="secondary-color-hex" className="block text-xs font-semibold text-slate-800 mb-1.5">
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
              className="w-9 h-9 rounded-lg border border-slate-300 p-0.5 cursor-pointer bg-white shrink-0"
            />
            <input
              id="secondary-color-hex"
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
              className="flex-1 px-3 py-2 rounded-lg border border-slate-300 bg-white text-xs font-mono text-slate-900"
            />
          </div>
          <div className="flex flex-wrap gap-1.5 mt-2">
            {SECONDARY_COLOR_PRESETS.map((swatch) => (
              <button
                key={swatch.hex}
                type="button"
                aria-label={`Secondary color ${swatch.name}`}
                title={swatch.name}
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

        {/* Font Family */}
        <div>
          <label htmlFor="font-family-select" className="block text-xs font-semibold text-slate-800 mb-1.5">
            {isBn ? 'ফন্ট ফ্যামিলি (বাংলা ও ইংরেজি)' : 'Font Family (EN & Bangla)'}
          </label>
          <select
            id="font-family-select"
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
            className="mt-2 p-2.5 rounded-lg bg-slate-50 border border-slate-200 text-xs text-slate-700"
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
      </div>

      {/* Header Options */}
      <div className="pt-4 border-t border-slate-200 space-y-3">
        <h3 className="text-xs font-bold text-slate-900">
          {isBn ? 'হেডার অপশন' : 'Header Options'}
        </h3>

        <div>
          <label htmlFor="store-logo-text" className="block text-xs font-medium text-slate-700 mb-1">
            {isBn ? 'স্টোরের নাম' : 'Store Brand Name'} ({uiLanguage.toUpperCase()})
          </label>
          <input
            id="store-logo-text"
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
            className="w-full px-3 py-2 rounded-lg border border-slate-300 bg-white text-xs text-slate-900"
          />
        </div>

        <div>
          <label htmlFor="store-location-text" className="block text-xs font-medium text-slate-700 mb-1">
            {isBn ? 'দোকানের ঠিকানা' : 'Store Location'} ({uiLanguage.toUpperCase()})
          </label>
          <input
            id="store-location-text"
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
            className="w-full px-3 py-2 rounded-lg border border-slate-300 bg-white text-xs text-slate-900"
          />
        </div>

        <div className="space-y-2 pt-1">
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
      <div className="pt-4 border-t border-slate-200 space-y-3">
        <h3 className="text-xs font-bold text-slate-900">
          {isBn ? 'ফুটার অপশন' : 'Footer Options'}
        </h3>

        <div>
          <label htmlFor="footer-email" className="block text-xs font-medium text-slate-700 mb-1">
            {isBn ? 'সাপোর্ট ইমেইল' : 'Support Email'}
          </label>
          <input
            id="footer-email"
            type="email"
            value={config.footer.email}
            onChange={(e) =>
              onUpdateConfig((prev) => ({
                ...prev,
                footer: { ...prev.footer, email: e.target.value },
              }))
            }
            className="w-full px-3 py-2 rounded-lg border border-slate-300 bg-white text-xs text-slate-900"
          />
        </div>

        <div>
          <label htmlFor="footer-phone" className="block text-xs font-medium text-slate-700 mb-1">
            {isBn ? 'হটলাইন নম্বর' : 'Phone Number'}
          </label>
          <input
            id="footer-phone"
            type="text"
            value={config.footer.phone}
            onChange={(e) =>
              onUpdateConfig((prev) => ({
                ...prev,
                footer: { ...prev.footer, phone: e.target.value },
              }))
            }
            className="w-full px-3 py-2 rounded-lg border border-slate-300 bg-white text-xs text-slate-900"
          />
        </div>

        <div className="flex items-center justify-between">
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
  );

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

  const renderSectionPositioning = () => (
    <div className="flex-1 overflow-y-auto builder-scroll p-4 space-y-4">
      <div>
        <h2 className="text-sm font-bold text-slate-900">
          {isBn ? 'সেকশন পজিশনিং' : 'Section Positioning'}
        </h2>
        <p className="text-xs text-slate-500 mt-1">
          {isBn
            ? 'ড্র্যাগ অ্যান্ড ড্রপ করে অথবা তীর বাটন চেপে হোম পেজের সেকশন সাজান ও দেখান/লুকান।'
            : 'Drag and drop or use the arrows to reorder sections, and toggle visibility for each.'}
        </p>
      </div>

      <div className="space-y-2">
        {config.sectionOrder.map((sectionId, index) => {
          const section = config.sections[sectionId];
          const isDragOver = dragOverSectionId === sectionId && draggedSectionId !== sectionId;

          return (
            <div
              key={sectionId}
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
              className={`flex items-center justify-between gap-2 px-2.5 py-2 rounded-xl border bg-white transition-all cursor-grab active:cursor-grabbing ${
                isDragOver
                  ? 'border-teal-600 ring-2 ring-teal-600/20'
                  : 'border-slate-200 hover:border-slate-300'
              }`}
            >
              <div className="flex items-center gap-2 min-w-0">
                <GripVertical className="w-4 h-4 text-slate-400 shrink-0" aria-hidden="true" />
                <span className="text-[11px] font-mono tabular-nums text-slate-400 w-4">
                  {index + 1}
                </span>
                <span
                  className={`text-xs font-semibold truncate ${
                    section.visible ? 'text-slate-800' : 'text-slate-400 line-through'
                  }`}
                >
                  {SECTION_LABELS[sectionId][uiLanguage]}
                </span>
              </div>

              <div className="flex items-center gap-1 shrink-0">
                <button
                  type="button"
                  disabled={index === 0}
                  onClick={() => moveSectionByOffset(sectionId, -1)}
                  aria-label={`Move ${SECTION_LABELS[sectionId].en} up`}
                  className="w-6 h-6 rounded inline-flex items-center justify-center text-slate-500 hover:bg-slate-100 hover:text-slate-900 disabled:opacity-25"
                >
                  <ArrowUp className="w-3.5 h-3.5" />
                </button>
                <button
                  type="button"
                  disabled={index === config.sectionOrder.length - 1}
                  onClick={() => moveSectionByOffset(sectionId, 1)}
                  aria-label={`Move ${SECTION_LABELS[sectionId].en} down`}
                  className="w-6 h-6 rounded inline-flex items-center justify-center text-slate-500 hover:bg-slate-100 hover:text-slate-900 disabled:opacity-25"
                >
                  <ArrowDown className="w-3.5 h-3.5" />
                </button>

                <button
                  type="button"
                  role="switch"
                  aria-checked={section.visible}
                  aria-label={`Show or hide ${SECTION_LABELS[sectionId].en}`}
                  onClick={() =>
                    onUpdateConfig((prev) => ({
                      ...prev,
                      sections: {
                        ...prev.sections,
                        [sectionId]: {
                          ...prev.sections[sectionId],
                          visible: !prev.sections[sectionId].visible,
                        },
                      },
                    }))
                  }
                  className={`ml-1 relative w-8 h-4.5 rounded-full transition-colors ${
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
            </div>
          );
        })}
      </div>
    </div>
  );

  const renderPageEditor = () => {
    if (target.kind !== 'page') return null;
    const page = config.pages[target.pageId];
    const pageText = page.content[editLang];

    const updateField = (field: 'title' | 'subtitle' | 'body', value: string) => {
      onUpdateConfig((prev) => ({
        ...prev,
        pages: {
          ...prev.pages,
          [target.pageId]: {
            ...prev.pages[target.pageId],
            content: {
              ...prev.pages[target.pageId].content,
              [editLang]: {
                ...prev.pages[target.pageId].content[editLang],
                [field]: value,
              },
            },
          },
        },
      }));
    };

    return (
      <div className="flex-1 overflow-y-auto builder-scroll p-4 space-y-4">
        <div className="flex items-center justify-between gap-2">
          <div>
            <h2 className="text-sm font-bold text-slate-900">
              {PAGE_LABELS[target.pageId][uiLanguage]}
            </h2>
            <p className="text-xs text-slate-500 mt-0.5">
              {isBn ? 'তৈরি পেজের লেখা সম্পাদনা করুন।' : 'Edit ready-made legal and store info copy.'}
            </p>
          </div>
          <div className="inline-flex items-center p-0.5 bg-slate-100 rounded-lg border border-slate-200">
            <button
              type="button"
              onClick={() => setEditLang('en')}
              className={`px-2 py-1 rounded-md text-xs font-semibold ${
                editLang === 'en' ? 'bg-teal-700 text-white' : 'text-slate-600'
              }`}
            >
              EN
            </button>
            <button
              type="button"
              onClick={() => setEditLang('bn')}
              className={`px-2 py-1 rounded-md text-xs font-semibold ${
                editLang === 'bn' ? 'bg-teal-700 text-white' : 'text-slate-600'
              }`}
            >
              BN
            </button>
          </div>
        </div>

        <div>
          <label htmlFor="page-title-input" className="block text-xs font-medium text-slate-700 mb-1">
            {isBn ? 'পেজের শিরোনাম' : 'Page Title'} ({editLang.toUpperCase()})
          </label>
          <input
            id="page-title-input"
            type="text"
            value={pageText.title}
            onChange={(e) => updateField('title', e.target.value)}
            className="w-full px-3 py-2 rounded-lg border border-slate-300 bg-white text-xs text-slate-900"
          />
        </div>

        <div>
          <label htmlFor="page-subtitle-input" className="block text-xs font-medium text-slate-700 mb-1">
            {isBn ? 'সাবটাইটেল' : 'Subtitle'} ({editLang.toUpperCase()})
          </label>
          <input
            id="page-subtitle-input"
            type="text"
            value={pageText.subtitle}
            onChange={(e) => updateField('subtitle', e.target.value)}
            className="w-full px-3 py-2 rounded-lg border border-slate-300 bg-white text-xs text-slate-900"
          />
        </div>

        <div>
          <label htmlFor="page-body-input" className="block text-xs font-medium text-slate-700 mb-1">
            {isBn ? 'মূল বিবরণ' : 'Page Content'} ({editLang.toUpperCase()})
          </label>
          <textarea
            id="page-body-input"
            rows={11}
            value={pageText.body}
            onChange={(e) => updateField('body', e.target.value)}
            className="w-full px-3 py-2 rounded-lg border border-slate-300 bg-white text-xs text-slate-900 leading-relaxed resize-y"
          />
        </div>

        {target.pageId === 'help' && (
          <div className="pt-3 border-t border-slate-200 space-y-3">
            <h3 className="text-xs font-bold text-slate-900">
              {isBn ? 'যোগাযোগের তথ্য' : 'Support Contact Cards'}
            </h3>
            <div>
              <label htmlFor="help-email" className="block text-xs font-medium text-slate-700 mb-1">
                Email
              </label>
              <input
                id="help-email"
                type="email"
                value={page.contactEmail ?? ''}
                onChange={(e) =>
                  onUpdateConfig((prev) => ({
                    ...prev,
                    pages: {
                      ...prev.pages,
                      help: { ...prev.pages.help, contactEmail: e.target.value },
                    },
                  }))
                }
                className="w-full px-3 py-2 rounded-lg border border-slate-300 bg-white text-xs text-slate-900"
              />
            </div>
            <div>
              <label htmlFor="help-phone" className="block text-xs font-medium text-slate-700 mb-1">
                Phone
              </label>
              <input
                id="help-phone"
                type="text"
                value={page.contactPhone ?? ''}
                onChange={(e) =>
                  onUpdateConfig((prev) => ({
                    ...prev,
                    pages: {
                      ...prev.pages,
                      help: { ...prev.pages.help, contactPhone: e.target.value },
                    },
                  }))
                }
                className="w-full px-3 py-2 rounded-lg border border-slate-300 bg-white text-xs text-slate-900"
              />
            </div>
            <div>
              <label htmlFor="help-address" className="block text-xs font-medium text-slate-700 mb-1">
                Address
              </label>
              <input
                id="help-address"
                type="text"
                value={page.contactAddress ?? ''}
                onChange={(e) =>
                  onUpdateConfig((prev) => ({
                    ...prev,
                    pages: {
                      ...prev.pages,
                      help: { ...prev.pages.help, contactAddress: e.target.value },
                    },
                  }))
                }
                className="w-full px-3 py-2 rounded-lg border border-slate-300 bg-white text-xs text-slate-900"
              />
            </div>
          </div>
        )}
      </div>
    );
  };

  const renderDomainSidebarSummary = () => (
    <div className="flex-1 overflow-y-auto builder-scroll p-4 space-y-4">
      <div>
        <h2 className="text-sm font-bold text-slate-900">
          {isBn ? 'ডোমেইন সারসংক্ষেপ' : 'Domain Summary'}
        </h2>
        <p className="text-xs text-slate-500 mt-1">
          {isBn
            ? 'মাঝের স্ক্রিন থেকে সাবডোমেইন, ভিজিবিলিটি এবং কাস্টম ডোমেইন নিয়ন্ত্রণ করুন।'
            : 'Manage your live URL, storefront visibility, and custom domain settings in the main workspace.'}
        </p>
      </div>

      <div className="rounded-xl border border-slate-200 bg-slate-50 p-3.5 space-y-2.5 text-xs">
        <div className="flex items-center justify-between">
          <span className="text-slate-500">{isBn ? 'স্ট্যাটাস' : 'Status'}</span>
          <span className={`font-semibold ${config.domain.visible ? 'text-emerald-700' : 'text-amber-700'}`}>
            {config.domain.visible ? (isBn ? 'লাইভ' : 'Live') : isBn ? 'লুকানো' : 'Hidden'}
          </span>
        </div>
        <div className="flex items-center justify-between gap-2">
          <span className="text-slate-500">{isBn ? 'সাবডোমেইন' : 'Subdomain'}</span>
          <span className="font-mono font-semibold text-slate-900 truncate">
            {config.domain.subdomain}.{config.domain.baseDomain}
          </span>
        </div>
        {config.domain.customDomain && (
          <div className="flex items-center justify-between gap-2">
            <span className="text-slate-500">{isBn ? 'কাস্টম ডোমেইন' : 'Custom'}</span>
            <span className="font-mono font-semibold text-slate-900 truncate">
              {config.domain.customDomain}
            </span>
          </div>
        )}
      </div>
    </div>
  );

  const drawerHeaderTitle =
    target.kind === 'section'
      ? SECTION_LABELS[target.sectionId][uiLanguage]
      : target.kind === 'page'
      ? PAGE_LABELS[target.pageId][uiLanguage]
      : target.kind === 'positioning'
      ? isBn
        ? 'সেকশন পজিশনিং'
        : 'Section Positioning'
      : target.kind === 'global'
      ? isBn
        ? 'টাইপোগ্রাফি, রঙ, হেডার ও ফুটার'
        : 'Typography, Colors, Header & Footer'
      : isBn
      ? 'ডোমেইন সেটিংস'
      : 'Domain Settings';

  return (
    <aside
      aria-label="Settings Inspector"
      data-testid="right-inspector-drawer"
      className="ai-pop-in w-80 xl:w-[344px] bg-white border-l border-slate-200 shadow-lg flex flex-col shrink-0 overflow-hidden z-20"
    >
      {onClose && (
        <div className="px-4 py-2.5 border-b border-slate-200 bg-slate-50/90 flex items-center justify-between gap-2 shrink-0">
          <div className="min-w-0">
            <p className="text-[10px] font-bold uppercase tracking-wider text-teal-700">
              {isBn ? 'এডিট প্যানেল' : 'Editing'}
            </p>
            <p className="text-xs font-bold text-slate-900 truncate">{drawerHeaderTitle}</p>
          </div>
          <button
            type="button"
            data-testid="close-right-drawer"
            onClick={onClose}
            aria-label={isBn ? 'এডিট প্যানেল বন্ধ করুন' : 'Close inspector panel'}
            className="w-7 h-7 rounded-lg inline-flex items-center justify-center text-slate-500 hover:bg-slate-200/70 hover:text-slate-900 transition-colors shrink-0"
          >
            <X className="w-4 h-4" />
          </button>
        </div>
      )}

      {target.kind === 'section' && renderSectionEditor(target.sectionId)}
      {target.kind === 'global' && renderGlobalSettings()}
      {target.kind === 'positioning' && renderSectionPositioning()}
      {target.kind === 'page' && renderPageEditor()}
      {target.kind === 'domain' && renderDomainSidebarSummary()}

      {/* Sticky Bottom Publish Bar */}
      <div className="p-3.5 border-t border-slate-200 bg-white shrink-0">
        <button
          type="button"
          onClick={onPublishChanges}
          className={`w-full py-2.5 px-4 rounded-xl text-xs font-bold inline-flex items-center justify-center gap-2 transition-colors ${
            publishedFeedback
              ? 'bg-emerald-600 text-white'
              : 'bg-teal-700 text-white hover:bg-teal-800'
          }`}
        >
          {publishedFeedback && <Check className="w-4 h-4" />}
          <span>
            {publishedFeedback
              ? isBn
                ? 'পরিবর্তন প্রকাশিত হয়েছে'
                : 'Changes Published'
              : isBn
              ? 'পরিবর্তন প্রকাশ করুন'
              : 'Publish changes'}
          </span>
        </button>
      </div>
    </aside>
  );
}
