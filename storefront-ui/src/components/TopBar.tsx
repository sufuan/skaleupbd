import { useState, useRef, useEffect } from 'react';
import {
  ArrowLeft,
  Check,
  Clock,
  ExternalLink,
  FilePlus2,
  Link2,
  Maximize2,
  Minimize2,
  Monitor,
  Pause,
  Redo2,
  RefreshCw,
  Repeat,
  RotateCcw,
  Save,
  Send,
  Smartphone,
  Tablet,
  Undo2,
} from 'lucide-react';
import type { ActiveBusinessTypeId, Language, ViewportMode } from '../types/store';
import { ScalenowLogo } from './ScalenowLogo';

interface TopBarProps {
  storeName: string;
  storeAddress?: string;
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
  onPublish?: () => void;
  publishedFeedback?: boolean;
  uiLanguage: Language;
  onChangeLanguage: (lang: Language) => void;
  onSwitchBusinessType: () => void;
  onResetStore: () => void;
  // Unified host controls (eliminates duplicate outer Laravel topbar)
  isEmbedded?: boolean;
  hostScreen?: 'wizard' | 'editor';
  hasStore?: boolean;
  backLabel?: string;
  onBack?: () => void;
  onConnectWebsite?: () => void;
  fullScreen?: boolean;
  onToggleFullScreen?: () => void;
  allPages?: Array<{ id: number; name: string; isRoot: boolean }>;
  currentPageId?: number;
  onSwitchPage?: (pageId: number) => void;
  onNewPage?: () => void;
  versionsCount?: number;
  onOpenVersions?: () => void;
  pageStatus?: string;
  onPausePage?: () => void;
}

export function TopBar({
  storeName,
  storeAddress,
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
  onPublish,
  publishedFeedback = false,
  uiLanguage,
  onChangeLanguage,
  onSwitchBusinessType,
  onResetStore,
  isEmbedded = false,
  hostScreen = 'wizard',
  hasStore = false,
  backLabel,
  onBack,
  onConnectWebsite,
  fullScreen = false,
  onToggleFullScreen,
  allPages = [],
  currentPageId,
  onSwitchPage,
  onNewPage,
  versionsCount = 0,
  onOpenVersions,
  pageStatus,
  onPausePage,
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
    <header
      data-testid="unified-builder-topbar"
      className="h-14 bg-white/95 backdrop-blur-sm border-b border-slate-200/90 px-3 flex items-center justify-between gap-2 shrink-0 z-30 shadow-[0_1px_2px_rgba(15,23,42,0.03)] overflow-x-auto builder-scroll"
    >
      {/* Left: Back (Setup options / Pages & Editor) + Store identity + Editor Page Switcher */}
      <div className="flex items-center gap-2 min-w-0 shrink-0">
        {isEmbedded && onBack ? (
          <button
            type="button"
            onClick={onBack}
            className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white text-xs font-semibold text-slate-700 hover:bg-slate-50 hover:text-slate-900 transition-colors whitespace-nowrap shrink-0"
          >
            <ArrowLeft className="w-3.5 h-3.5" />
            <span>
              {backLabel ||
                (hostScreen === 'editor'
                  ? isBn
                    ? 'পেজ ও এডিটর'
                    : 'Pages & Editor'
                  : isBn
                  ? 'সেটআপ অপশন'
                  : 'Setup options')}
            </span>
          </button>
        ) : (
          <ScalenowLogo size="sm" />
        )}

        <div className="min-w-0 hidden sm:flex flex-col leading-tight">
          <div className="flex items-center gap-1.5">
            <span
              className="text-xs font-bold text-slate-900 truncate max-w-[130px]"
              title={storeName}
            >
              {storeName}
            </span>
            {hostScreen === 'editor' && pageStatus && (
              <span
                className={`px-1.5 py-0.5 rounded-full text-[10px] font-bold uppercase ${
                  pageStatus === 'live'
                    ? 'bg-emerald-50 text-emerald-700'
                    : pageStatus === 'paused'
                    ? 'bg-amber-50 text-amber-700'
                    : 'bg-slate-100 text-slate-600'
                }`}
              >
                {pageStatus}
              </span>
            )}
          </div>
          {storeAddress && (
            <span className="text-[10px] font-mono text-slate-500 truncate max-w-[170px]" dir="ltr">
              {storeAddress}
            </span>
          )}
        </div>

        {isEmbedded && hostScreen === 'editor' && allPages.length > 0 && onSwitchPage && (
          <select
            value={currentPageId}
            aria-label="Switch storefront page"
            onChange={(e) => onSwitchPage(Number(e.target.value))}
            className="h-8 px-2 rounded-lg border border-slate-200 bg-slate-50 text-xs font-medium text-slate-700 max-w-[130px] focus:outline-none focus:border-teal-600 hidden 2xl:block"
          >
            {allPages.map((p) => (
              <option key={p.id} value={p.id}>
                {p.isRoot ? `${p.name} (Home)` : p.name}
              </option>
            ))}
          </select>
        )}

        {isEmbedded && hostScreen === 'editor' && onNewPage && (
          <button
            type="button"
            onClick={onNewPage}
            title={isBn ? 'নতুন পেজ তৈরি করুন' : 'Create new page'}
            className="hidden 2xl:inline-flex items-center gap-1 px-2 py-1.5 rounded-lg text-xs font-semibold text-slate-600 hover:bg-slate-100 hover:text-slate-900 whitespace-nowrap shrink-0"
          >
            <FilePlus2 className="w-3.5 h-3.5" />
            <span>{isBn ? 'নতুন পেজ' : 'New Page'}</span>
          </button>
        )}
      </div>

      {/* Center: Undo / Redo + Viewport Switcher + Refresh */}
      <div className="flex items-center gap-1.5 shrink-0">
        <div className="inline-flex items-center gap-0.5 pr-1.5 border-r border-slate-200">
          <button
            type="button"
            onClick={onUndo}
            disabled={!canUndo}
            aria-label={isBn ? 'আনডু' : 'Undo'}
            title={isBn ? 'আনডু (Ctrl+Z)' : 'Undo (Ctrl+Z)'}
            className="w-7 h-7 rounded-lg inline-flex items-center justify-center text-slate-600 hover:bg-slate-100 hover:text-slate-900 disabled:opacity-35 disabled:hover:bg-transparent transition-colors"
          >
            <Undo2 className="w-3.5 h-3.5" />
          </button>
          <button
            type="button"
            onClick={onRedo}
            disabled={!canRedo}
            aria-label={isBn ? 'রিডু' : 'Redo'}
            title={isBn ? 'রিডু (Ctrl+Y)' : 'Redo (Ctrl+Y)'}
            className="w-7 h-7 rounded-lg inline-flex items-center justify-center text-slate-600 hover:bg-slate-100 hover:text-slate-900 disabled:opacity-35 disabled:hover:bg-transparent transition-colors"
          >
            <Redo2 className="w-3.5 h-3.5" />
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
            className={`px-2 py-1 rounded-md inline-flex items-center gap-1 text-xs font-medium transition-colors whitespace-nowrap ${
              viewport === 'desktop'
                ? 'bg-white text-slate-900 shadow-xs'
                : 'text-slate-500 hover:text-slate-900'
            }`}
          >
            <Monitor className="w-3.5 h-3.5" />
            <span className="hidden 2xl:inline">{isBn ? 'ডেস্কটপ' : 'Desktop'}</span>
          </button>
          <button
            type="button"
            onClick={() => onChangeViewport('tablet')}
            aria-label="Tablet preview"
            aria-pressed={viewport === 'tablet'}
            title="Tablet"
            className={`px-2 py-1 rounded-md inline-flex items-center gap-1 text-xs font-medium transition-colors whitespace-nowrap ${
              viewport === 'tablet'
                ? 'bg-white text-slate-900 shadow-xs'
                : 'text-slate-500 hover:text-slate-900'
            }`}
          >
            <Tablet className="w-3.5 h-3.5" />
            <span className="hidden 2xl:inline">{isBn ? 'ট্যাবলেট' : 'Tablet'}</span>
          </button>
          <button
            type="button"
            onClick={() => onChangeViewport('mobile')}
            aria-label="Mobile preview"
            aria-pressed={viewport === 'mobile'}
            title="Mobile"
            className={`px-2 py-1 rounded-md inline-flex items-center gap-1 text-xs font-medium transition-colors whitespace-nowrap ${
              viewport === 'mobile'
                ? 'bg-white text-slate-900 shadow-xs'
                : 'text-slate-500 hover:text-slate-900'
            }`}
          >
            <Smartphone className="w-3.5 h-3.5" />
            <span className="hidden 2xl:inline">{isBn ? 'মোবাইল' : 'Mobile'}</span>
          </button>
        </div>

        <button
          type="button"
          onClick={onRefreshPreview}
          aria-label={isBn ? 'প্রিভিউ রিফ্রেশ' : 'Refresh preview'}
          title={isBn ? 'প্রিভিউ রিফ্রেশ করুন' : 'Refresh preview'}
          className="w-7 h-7 rounded-lg inline-flex items-center justify-center text-slate-600 hover:bg-slate-100 hover:text-slate-900 transition-colors"
        >
          <RefreshCw className="w-3.5 h-3.5" />
        </button>
      </div>

      {/* Right: Unified Host + Builder Controls (Zero Duplicates) */}
      <div className="flex items-center gap-1.5 shrink-0">
        {isEmbedded && hostScreen === 'wizard' && onConnectWebsite && (
          <button
            type="button"
            onClick={onConnectWebsite}
            className="hidden xl:inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-xs font-semibold text-slate-600 hover:bg-slate-100 hover:text-slate-900 transition-colors whitespace-nowrap shrink-0"
          >
            <Link2 className="w-3.5 h-3.5" />
            <span>{isBn ? 'নিজের ওয়েবসাইট আছে?' : 'Already have a website?'}</span>
          </button>
        )}

        {isEmbedded && hostScreen === 'editor' && onOpenVersions && (
          <button
            type="button"
            onClick={onOpenVersions}
            title={isBn ? 'আগের ভার্সনসমূহ' : 'Previous versions'}
            className="hidden xl:inline-flex items-center gap-1 px-2 py-1.5 rounded-lg text-xs font-semibold text-slate-600 hover:bg-slate-100 hover:text-slate-900 whitespace-nowrap shrink-0"
          >
            <Clock className="w-3.5 h-3.5" />
            <span>({versionsCount})</span>
          </button>
        )}

        <button
          type="button"
          onClick={onVisitWebsite}
          className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white text-xs font-semibold text-slate-700 hover:bg-slate-50 hover:text-slate-900 transition-colors whitespace-nowrap shrink-0"
        >
          <ExternalLink className="w-3.5 h-3.5" />
          <span className="hidden lg:inline">{isBn ? 'ওয়েবসাইট দেখুন' : 'Visit Website'}</span>
        </button>

        {/* Single Black Save Draft button (as requested) */}
        <button
          type="button"
          data-testid="topbar-save-draft"
          onClick={onSaveDraft}
          className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold transition-all whitespace-nowrap shrink-0 ${
            draftSavedFeedback
              ? 'bg-emerald-50 text-emerald-700 border border-emerald-200'
              : 'bg-slate-900 text-white hover:bg-slate-800 shadow-xs'
          }`}
        >
          {draftSavedFeedback ? <Check className="w-3.5 h-3.5" /> : <Save className="w-3.5 h-3.5" />}
          <span>
            {draftSavedFeedback
              ? isBn
                ? 'সেভ হয়েছে'
                : 'Saved'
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
            className={`px-2 py-1 text-[11px] font-semibold rounded-md transition-colors whitespace-nowrap ${
              uiLanguage === 'en' ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-600 hover:text-slate-900'
            }`}
          >
            EN
          </button>
          <button
            type="button"
            onClick={() => onChangeLanguage('bn')}
            className={`px-2 py-1 text-[11px] font-semibold rounded-md transition-colors whitespace-nowrap ${
              uiLanguage === 'bn' ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-600 hover:text-slate-900'
            }`}
          >
            বাংলা
          </button>
        </div>

        {isEmbedded && onToggleFullScreen && (
          <button
            type="button"
            data-testid="topbar-fullscreen-btn"
            onClick={onToggleFullScreen}
            title={fullScreen ? (isBn ? 'ফুল স্ক্রিন বন্ধ' : 'Exit full screen') : (isBn ? 'ফুল স্ক্রিন' : 'Full screen')}
            className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white text-xs font-semibold text-slate-700 hover:bg-slate-50 transition-colors whitespace-nowrap shrink-0"
          >
            {fullScreen ? <Minimize2 className="w-3.5 h-3.5" /> : <Maximize2 className="w-3.5 h-3.5" />}
            <span className="hidden xl:inline">
              {fullScreen
                ? isBn
                  ? 'এক্সিট ফুল স্ক্রিন'
                  : 'Exit full screen'
                : isBn
                ? 'ফুল স্ক্রিন'
                : 'Full screen'}
            </span>
          </button>
        )}

        {onPublish && (
          <button
            type="button"
            data-testid="topbar-publish-btn"
            onClick={onPublish}
            className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-bold text-white transition-all whitespace-nowrap shrink-0 shadow-xs ${
              publishedFeedback ? 'bg-emerald-600' : 'bg-teal-700 hover:bg-teal-800'
            }`}
          >
            {publishedFeedback ? <Check className="w-3.5 h-3.5" /> : <Send className="w-3.5 h-3.5" />}
            <span>
              {publishedFeedback
                ? isBn
                  ? 'পাবলিশড!'
                  : 'Published!'
                : hasStore
                ? isBn
                  ? 'পাবলিশ করুন'
                  : 'Publish'
                : isBn
                ? 'শপ পাবলিশ করুন'
                : 'Publish shop'}
            </span>
          </button>
        )}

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
            <div className="absolute right-0 mt-2 w-60 rounded-xl bg-white border border-slate-200 shadow-lg py-1.5 z-50">
              <div className="px-3.5 py-2 border-b border-slate-100">
                <p className="text-xs font-semibold text-slate-900 truncate">{storeName}</p>
                <p className="text-[11px] text-slate-500">
                  {businessType === 'fashion'
                    ? isBn
                      ? 'ফ্যাশন ও পোশাক (চলমান)'
                      : 'Fashion & Clothing (Active)'
                    : isBn
                    ? 'জেনারেল ই-কমার্স (চলমান)'
                    : 'General E-commerce (Active)'}
                </p>
              </div>

              {isEmbedded && hostScreen === 'editor' && pageStatus === 'live' && onPausePage && (
                <button
                  type="button"
                  onClick={() => {
                    setMenuOpen(false);
                    onPausePage();
                  }}
                  className="w-full px-3.5 py-2 text-left text-xs font-medium text-amber-700 hover:bg-amber-50 inline-flex items-center gap-2"
                >
                  <Pause className="w-3.5 h-3.5" />
                  <span>{isBn ? 'পেজ পজ করুন' : 'Pause Page'}</span>
                </button>
              )}

              {isEmbedded && onConnectWebsite && (
                <button
                  type="button"
                  onClick={() => {
                    setMenuOpen(false);
                    onConnectWebsite();
                  }}
                  className="w-full px-3.5 py-2 text-left text-xs font-medium text-slate-700 hover:bg-slate-50 inline-flex items-center gap-2"
                >
                  <Link2 className="w-3.5 h-3.5 text-slate-400" />
                  <span>{isBn ? 'WooCommerce / নিজস্ব সাইট কানেক্ট' : 'Connect WooCommerce / Own Site'}</span>
                </button>
              )}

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
                <span>{isBn ? 'ডিজাইন রিসেট করুন' : 'Reset Store Design'}</span>
              </button>
            </div>
          )}
        </div>
      </div>
    </header>
  );
}
