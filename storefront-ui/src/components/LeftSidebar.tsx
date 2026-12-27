import { useState } from 'react';
import {
  ArrowUpDown,
  ChevronDown,
  ChevronRight,
  EyeOff,
  FileText,
  Globe,
  HelpCircle,
  Home,
  LayoutGrid,
  Palette,
  ShieldCheck,
} from 'lucide-react';
import { PAGE_LABELS, PAGE_ORDER, SECTION_LABELS } from '../data/templates';
import type { InspectorTarget, Language, PageId, StoreConfig } from '../types/store';

interface LeftSidebarProps {
  config: StoreConfig;
  target: InspectorTarget;
  onSelectTarget: (target: InspectorTarget) => void;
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
  target,
  onSelectTarget,
  uiLanguage,
}: LeftSidebarProps) {
  const [homeExpanded, setHomeExpanded] = useState(true);
  const isBn = uiLanguage === 'bn';

  const isSelected = (candidate: InspectorTarget): boolean => {
    if (candidate.kind !== target.kind) return false;
    if (candidate.kind === 'section' && target.kind === 'section') {
      return candidate.sectionId === target.sectionId;
    }
    if (candidate.kind === 'page' && target.kind === 'page') {
      return candidate.pageId === target.pageId;
    }
    return true;
  };

  return (
    <aside
      aria-label="Store Builder Navigation"
      className="w-60 xl:w-64 bg-white border-r border-slate-200 flex flex-col shrink-0 overflow-hidden"
    >
      <nav className="flex-1 overflow-y-auto builder-scroll p-3 space-y-1">
        {/* Global Settings */}
        <button
          type="button"
          onClick={() => onSelectTarget({ kind: 'global' })}
          className={`w-full flex items-center justify-between gap-2 px-3 py-2 rounded-lg text-xs font-semibold transition-colors ${
            isSelected({ kind: 'global' })
              ? 'bg-slate-900 text-white'
              : 'text-slate-700 hover:bg-slate-100'
          }`}
        >
          <span className="inline-flex items-center gap-2.5 truncate">
            <Palette className="w-4 h-4 shrink-0" />
            <span className="truncate">{isBn ? 'গ্লোবাল সেটিংস' : 'Global Settings'}</span>
          </span>
          <ChevronRight className="w-3.5 h-3.5 opacity-60 shrink-0" />
        </button>

        {/* Domain Settings */}
        <button
          type="button"
          onClick={() => onSelectTarget({ kind: 'domain' })}
          className={`w-full flex items-center justify-between gap-2 px-3 py-2 rounded-lg text-xs font-semibold transition-colors ${
            isSelected({ kind: 'domain' })
              ? 'bg-slate-900 text-white'
              : 'text-slate-700 hover:bg-slate-100'
          }`}
        >
          <span className="inline-flex items-center gap-2.5 truncate">
            <Globe className="w-4 h-4 shrink-0" />
            <span className="truncate">{isBn ? 'ডোমেইন সেটিংস' : 'Domain Settings'}</span>
          </span>
          <ChevronRight className="w-3.5 h-3.5 opacity-60 shrink-0" />
        </button>

        <div className="my-2 border-t border-slate-100" />

        {/* Home Page Accordion */}
        <div>
          <button
            type="button"
            onClick={() => setHomeExpanded((v) => !v)}
            aria-expanded={homeExpanded}
            className="w-full flex items-center justify-between gap-2 px-3 py-2 rounded-lg text-xs font-semibold text-slate-900 hover:bg-slate-100 transition-colors"
          >
            <span className="inline-flex items-center gap-2.5">
              <Home className="w-4 h-4 text-teal-700 shrink-0" />
              <span>{isBn ? 'হোম পেজ' : 'Home Page'}</span>
            </span>
            {homeExpanded ? (
              <ChevronDown className="w-3.5 h-3.5 text-slate-400" />
            ) : (
              <ChevronRight className="w-3.5 h-3.5 text-slate-400" />
            )}
          </button>

          {homeExpanded && (
            <div className="mt-1 pl-2.5 ml-2 border-l border-slate-200/80 space-y-0.5">
              {config.sectionOrder.map((sectionId) => {
                const section = config.sections[sectionId];
                const active = isSelected({ kind: 'section', sectionId });
                return (
                  <button
                    key={sectionId}
                    type="button"
                    onClick={() => onSelectTarget({ kind: 'section', sectionId })}
                    className={`w-full flex items-center justify-between gap-2 px-2.5 py-1.5 rounded-lg text-xs font-medium transition-all ${
                      active
                        ? 'bg-teal-50/90 text-teal-800 font-semibold ring-1 ring-teal-200/80'
                        : 'text-slate-600 hover:bg-slate-100/80 hover:text-slate-900'
                    }`}
                  >
                    <span className="inline-flex items-center gap-2 truncate">
                      <LayoutGrid className={`w-3.5 h-3.5 shrink-0 ${active ? 'text-teal-600' : 'opacity-55'}`} />
                      <span className="truncate">{SECTION_LABELS[sectionId][uiLanguage]}</span>
                    </span>
                    {!section.visible && (
                      <EyeOff
                        className="w-3.5 h-3.5 text-slate-400 shrink-0"
                        aria-label="Hidden section"
                      />
                    )}
                  </button>
                );
              })}

              <button
                type="button"
                onClick={() => onSelectTarget({ kind: 'positioning' })}
                className={`w-full flex items-center gap-2 px-2.5 py-1.5 mt-1 rounded-lg text-xs font-medium transition-colors ${
                  isSelected({ kind: 'positioning' })
                    ? 'bg-teal-50 text-teal-800 font-semibold'
                    : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900'
                }`}
              >
                <ArrowUpDown className="w-3.5 h-3.5 opacity-70 shrink-0" />
                <span className="truncate">
                  {isBn ? 'সেকশন পজিশনিং' : 'Section Positioning'}
                </span>
              </button>
            </div>
          )}
        </div>

        <div className="my-2 border-t border-slate-100" />

        {/* Essential Pages */}
        <div className="pt-1">
          <p className="px-3 pb-1.5 text-[11px] font-semibold text-slate-400">
            {isBn ? 'প্রয়োজনীয় পেজসমূহ' : 'Essential Pages'}
          </p>
          <div className="space-y-0.5">
            {PAGE_ORDER.map((pageId) => {
              const Icon = getPageIcon(pageId);
              const active = isSelected({ kind: 'page', pageId });
              return (
                <button
                  key={pageId}
                  type="button"
                  onClick={() => onSelectTarget({ kind: 'page', pageId })}
                  className={`w-full flex items-center gap-2.5 px-3 py-1.5 rounded-lg text-xs font-medium transition-colors ${
                    active
                      ? 'bg-teal-50 text-teal-800 font-semibold'
                      : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900'
                  }`}
                >
                  <Icon className="w-3.5 h-3.5 opacity-65 shrink-0" />
                  <span className="truncate">{PAGE_LABELS[pageId][uiLanguage]}</span>
                </button>
              );
            })}
          </div>
        </div>
      </nav>
    </aside>
  );
}
