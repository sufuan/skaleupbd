import { useState, useRef, useEffect } from 'react';
import {
  Check,
  ExternalLink,
  Monitor,
  Redo2,
  RefreshCw,
  Save,
  Smartphone,
  Tablet,
  Undo2,
  Repeat,
  RotateCcw,
} from 'lucide-react';
import type { ActiveBusinessTypeId, Language, ViewportMode } from '../types/store';
import { ScalenowLogo } from './ScalenowLogo';

interface TopBarProps {
  storeName: string;
  businessType: ActiveBusinessTypeId;
  canUndo: boolean;
  canRedo: boolean;
  onUndo: () => void;
  onRedo: () => void;
  viewport: ViewportMode;
  onChangeViewport: (mode: ViewportMode) => void;
  onRefreshPreview: () => void;
  onVisitWebsite: () => void;
  onSaveDraft: () => void;
  draftSavedFeedback: boolean;
  uiLanguage: Language;
  onChangeLanguage: (lang: Language) => void;
  onSwitchBusinessType: () => void;
  onResetStore: () => void;
}

export function TopBar({
  storeName,
  businessType,
  canUndo,
  canRedo,
  onUndo,
  onRedo,
  viewport,
  onChangeViewport,
  onRefreshPreview,
  onVisitWebsite,
  onSaveDraft,
  draftSavedFeedback,
  uiLanguage,
  onChangeLanguage,
  onSwitchBusinessType,
  onResetStore,
}: TopBarProps) {
  const [menuOpen, setMenuOpen] = useState(false);
  const menuRef = useRef<HTMLDivElement>(null);
  const isBn = uiLanguage === 'bn';

  useEffect(() => {
    const handleOutside = (e: MouseEvent) => {
      if (menuRef.current && !menuRef.current.contains(e.target as Node)) {
        setMenuOpen(false);
      }
    };
    document.addEventListener('mousedown', handleOutside);
    return () => document.removeEventListener('mousedown', handleOutside);
  }, []);

  return (
    <header className="h-14 bg-white/95 backdrop-blur-sm border-b border-slate-200/90 px-4 flex items-center justify-between gap-4 shrink-0 z-30 shadow-[0_1px_2px_rgba(15,23,42,0.03)]">
      {/* Left: Brand & Store breadcrumb */}
      <div className="flex items-center gap-2.5 min-w-0">
        <ScalenowLogo size="sm" />
        <span className="text-slate-300 select-none" aria-hidden="true">/</span>
        <span className="text-sm font-semibold text-slate-800 truncate max-w-[160px]" title={storeName}>
          {storeName}
        </span>
      </div>

      {/* Center: Undo / Redo + Viewport Switcher + Refresh */}
      <div className="flex items-center gap-2 shrink-0">
        <div className="inline-flex items-center gap-1 pr-2 border-r border-slate-200">
          <button
            type="button"
            onClick={onUndo}
            disabled={!canUndo}
            aria-label={isBn ? 'আনডু' : 'Undo'}
            title={isBn ? 'আনডু (Ctrl+Z)' : 'Undo (Ctrl+Z)'}
            className="w-8 h-8 rounded-lg inline-flex items-center justify-center text-slate-600 hover:bg-slate-100 hover:text-slate-900 disabled:opacity-35 disabled:hover:bg-transparent transition-colors"
          >
            <Undo2 className="w-4 h-4" />
          </button>
          <button
            type="button"
            onClick={onRedo}
            disabled={!canRedo}
            aria-label={isBn ? 'রিডু' : 'Redo'}
            title={isBn ? 'রিডু (Ctrl+Y)' : 'Redo (Ctrl+Y)'}
            className="w-8 h-8 rounded-lg inline-flex items-center justify-center text-slate-600 hover:bg-slate-100 hover:text-slate-900 disabled:opacity-35 disabled:hover:bg-transparent transition-colors"
          >
            <Redo2 className="w-4 h-4" />
          </button>
        </div>

        <div
          className="inline-flex items-center p-0.5 bg-slate-100 rounded-lg border border-slate-200/80"
          role="group"
          aria-label="Preview screen size"
        >
          <button
            type="button"
            onClick={() => onChangeViewport('desktop')}
            aria-label="Desktop preview"
            aria-pressed={viewport === 'desktop'}
            title="Desktop"
            className={`px-2.5 py-1.5 rounded-md inline-flex items-center gap-1.5 text-xs font-medium transition-colors whitespace-nowrap ${
              viewport === 'desktop'
                ? 'bg-white text-slate-900 shadow-xs'
                : 'text-slate-500 hover:text-slate-900'
            }`}
          >
            <Monitor className="w-3.5 h-3.5" />
            <span className="hidden xl:inline">{isBn ? 'ডেস্কটপ' : 'Desktop'}</span>
          </button>
          <button
            type="button"
            onClick={() => onChangeViewport('tablet')}
            aria-label="Tablet preview"
            aria-pressed={viewport === 'tablet'}
            title="Tablet"
            className={`px-2.5 py-1.5 rounded-md inline-flex items-center gap-1.5 text-xs font-medium transition-colors whitespace-nowrap ${
              viewport === 'tablet'
                ? 'bg-white text-slate-900 shadow-xs'
                : 'text-slate-500 hover:text-slate-900'
            }`}
          >
            <Tablet className="w-3.5 h-3.5" />
            <span className="hidden xl:inline">{isBn ? 'ট্যাবলেট' : 'Tablet'}</span>
          </button>
          <button
            type="button"
            onClick={() => onChangeViewport('mobile')}
            aria-label="Mobile preview"
            aria-pressed={viewport === 'mobile'}
            title="Mobile"
            className={`px-2.5 py-1.5 rounded-md inline-flex items-center gap-1.5 text-xs font-medium transition-colors whitespace-nowrap ${
              viewport === 'mobile'
                ? 'bg-white text-slate-900 shadow-xs'
                : 'text-slate-500 hover:text-slate-900'
            }`}
          >
            <Smartphone className="w-3.5 h-3.5" />
            <span className="hidden xl:inline">{isBn ? 'মোবাইল' : 'Mobile'}</span>
          </button>
        </div>

        <button
          type="button"
          onClick={onRefreshPreview}
          aria-label={isBn ? 'প্রিভিউ রিফ্রেশ' : 'Refresh preview'}
          title={isBn ? 'প্রিভিউ রিফ্রেশ করুন' : 'Refresh preview'}
          className="w-8 h-8 rounded-lg inline-flex items-center justify-center text-slate-600 hover:bg-slate-100 hover:text-slate-900 transition-colors"
        >
          <RefreshCw className="w-4 h-4" />
        </button>
      </div>

      {/* Right: Visit Website, Save Draft, Language, Avatar */}
      <div className="flex items-center gap-2 shrink-0">
        <button
          type="button"
          onClick={onVisitWebsite}
          className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-slate-200 bg-white text-xs font-semibold text-slate-700 hover:bg-slate-50 hover:text-slate-900 transition-colors whitespace-nowrap shrink-0"
        >
          <ExternalLink className="w-3.5 h-3.5" />
          <span>{isBn ? 'ওয়েবসাইট দেখুন' : 'Visit Website'}</span>
        </button>

        <button
          type="button"
          onClick={onSaveDraft}
          className={`inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-lg text-xs font-semibold transition-all whitespace-nowrap shrink-0 ${
            draftSavedFeedback
              ? 'bg-emerald-50 text-emerald-700 border border-emerald-200'
              : 'bg-slate-900 text-white hover:bg-slate-800 shadow-xs'
          }`}
        >
          {draftSavedFeedback ? <Check className="w-3.5 h-3.5" /> : <Save className="w-3.5 h-3.5" />}
          <span>
            {draftSavedFeedback
              ? isBn
                ? 'ড্রাফট সেভ হয়েছে'
                : 'Draft Saved'
              : isBn
              ? 'ড্রাফট সেভ'
              : 'Save Draft'}
          </span>
        </button>

        <div
          className="inline-flex items-center p-0.5 bg-slate-100 rounded-lg border border-slate-200/80"
          role="group"
          aria-label="Language switch"
        >
          <button
            type="button"
            onClick={() => onChangeLanguage('en')}
            className={`px-2 py-1 text-xs font-semibold rounded-md transition-colors whitespace-nowrap ${
              uiLanguage === 'en' ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-600 hover:text-slate-900'
            }`}
          >
            EN
          </button>
          <button
            type="button"
            onClick={() => onChangeLanguage('bn')}
            className={`px-2 py-1 text-xs font-semibold rounded-md transition-colors whitespace-nowrap ${
              uiLanguage === 'bn' ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-600 hover:text-slate-900'
            }`}
          >
            বাংলা
          </button>
        </div>

        <div className="relative" ref={menuRef}>
          <button
            type="button"
            onClick={() => setMenuOpen((o) => !o)}
            aria-label="Vendor account menu"
            aria-expanded={menuOpen}
            className="w-8 h-8 rounded-full bg-teal-700 text-white text-xs font-bold inline-flex items-center justify-center hover:bg-teal-800 transition-colors shrink-0"
          >
            SN
          </button>

          {menuOpen && (
            <div className="absolute right-0 mt-2 w-56 rounded-xl bg-white border border-slate-200 shadow-lg py-1.5 z-50">
              <div className="px-3.5 py-2 border-b border-slate-100">
                <p className="text-xs font-semibold text-slate-900 truncate">{storeName}</p>
                <p className="text-[11px] text-slate-500">
                  {businessType === 'fashion'
                    ? isBn
                      ? 'ফ্যাশন ও পোশাক'
                      : 'Fashion & Clothing'
                    : isBn
                    ? 'জেনারেল ই-কমার্স'
                    : 'General E-commerce'}
                </p>
              </div>

              <button
                type="button"
                onClick={() => {
                  setMenuOpen(false);
                  onSwitchBusinessType();
                }}
                className="w-full px-3.5 py-2 text-left text-xs font-medium text-slate-700 hover:bg-slate-50 inline-flex items-center gap-2"
              >
                <Repeat className="w-3.5 h-3.5 text-slate-400" />
                <span>{isBn ? 'ব্যবসার ধরন পরিবর্তন করুন' : 'Switch Business Type'}</span>
              </button>

              <button
                type="button"
                onClick={() => {
                  setMenuOpen(false);
                  onResetStore();
                }}
                className="w-full px-3.5 py-2 text-left text-xs font-medium text-rose-600 hover:bg-rose-50 inline-flex items-center gap-2"
              >
                <RotateCcw className="w-3.5 h-3.5" />
                <span>{isBn ? 'ডেমো ডাটা রিসেট করুন' : 'Reset Demo Data'}</span>
              </button>
            </div>
          )}
        </div>
      </div>
    </header>
  );
}
