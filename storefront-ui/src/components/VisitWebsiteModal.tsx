import { useState } from 'react';
import { Globe, Monitor, Smartphone, Tablet, X } from 'lucide-react';
import type { Language, PageId, StoreConfig, ViewportMode } from '../types/store';
import { StorefrontPreview } from './StorefrontPreview';

interface VisitWebsiteModalProps {
  config: StoreConfig;
  uiLanguage: Language;
  onClose: () => void;
}

export function VisitWebsiteModal({
  config,
  uiLanguage,
  onClose,
}: VisitWebsiteModalProps) {
  const [previewViewport, setPreviewViewport] = useState<ViewportMode>('desktop');
  const [activePage, setActivePage] = useState<PageId | null>(null);
  const isBn = uiLanguage === 'bn';

  return (
    <div
      role="dialog"
      aria-modal="true"
      aria-label="Live Storefront Preview"
      className="fixed inset-0 z-50 bg-slate-950/70 backdrop-blur-xs flex flex-col"
    >
      <div className="h-12 bg-slate-900 text-white px-4 flex items-center justify-between gap-4 shrink-0">
        <div className="flex items-center gap-2.5 min-w-0 text-xs">
          <Globe className="w-4 h-4 text-teal-400 shrink-0" />
          <span className="font-mono truncate">
            https://{config.domain.subdomain}.{config.domain.baseDomain}
            {activePage ? `/${activePage}` : ''}
          </span>
          <span className="text-slate-400 hidden sm:inline">
            · {config.domain.visible ? (isBn ? 'লাইভ' : 'Live') : isBn ? 'ড্রাফট' : 'Hidden'}
          </span>
        </div>

        <div className="flex items-center gap-2 shrink-0">
          <div className="inline-flex items-center p-0.5 bg-slate-800 rounded-lg">
            <button
              type="button"
              onClick={() => setPreviewViewport('desktop')}
              aria-label="Fullscreen desktop view"
              className={`p-1.5 rounded ${
                previewViewport === 'desktop' ? 'bg-slate-700 text-white' : 'text-slate-400'
              }`}
            >
              <Monitor className="w-3.5 h-3.5" />
            </button>
            <button
              type="button"
              onClick={() => setPreviewViewport('tablet')}
              aria-label="Fullscreen tablet view"
              className={`p-1.5 rounded ${
                previewViewport === 'tablet' ? 'bg-slate-700 text-white' : 'text-slate-400'
              }`}
            >
              <Tablet className="w-3.5 h-3.5" />
            </button>
            <button
              type="button"
              onClick={() => setPreviewViewport('mobile')}
              aria-label="Fullscreen mobile view"
              className={`p-1.5 rounded ${
                previewViewport === 'mobile' ? 'bg-slate-700 text-white' : 'text-slate-400'
              }`}
            >
              <Smartphone className="w-3.5 h-3.5" />
            </button>
          </div>

          <button
            type="button"
            onClick={onClose}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-white text-slate-900 text-xs font-semibold hover:bg-slate-100"
          >
            <X className="w-3.5 h-3.5" />
            <span>{isBn ? 'বিল্ডারে ফিরুন' : 'Back to Builder'}</span>
          </button>
        </div>
      </div>

      <div className="flex-1 overflow-y-auto bg-slate-100 flex justify-center">
        <div
          className={`min-h-full transition-all ${
            previewViewport === 'mobile'
              ? 'w-[390px] shadow-2xl'
              : previewViewport === 'tablet'
              ? 'w-[768px] shadow-2xl'
              : 'w-full'
          }`}
        >
          <StorefrontPreview
            config={config}
            viewport={previewViewport}
            activePageId={activePage}
            onSelectPage={setActivePage}
            interactiveStandalone
          />
        </div>
      </div>
    </div>
  );
}
