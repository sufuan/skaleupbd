import { X } from 'lucide-react';
import type { BilingualText, Locale } from '../data/scalenowData';

export interface RouteNoticeState {
  href: string;
  label: BilingualText;
}

interface RouteNoticeProps {
  notice: RouteNoticeState | null;
  locale: Locale;
  onDismiss: () => void;
}

export function RouteNotice({ notice, locale, onDismiss }: RouteNoticeProps) {
  if (!notice) return null;

  return (
    <div
      role="status"
      aria-live="polite"
      className="fixed bottom-4 right-4 left-4 sm:left-auto z-50 sm:max-w-sm rounded-xl border border-[#411550]/25 bg-[#1C0823] px-4 py-3 text-white shadow-[0_18px_40px_-14px_rgba(28,8,35,0.55)] animate-card-in"
    >
      <div className="flex items-start justify-between gap-3">
        <div className="min-w-0">
          <div className="text-[13.5px] font-semibold text-white">
            {notice.label[locale]}
          </div>
          <p className="mt-0.5 text-[12px] text-[#DFC8EC]">
            {locale === 'bn'
              ? `আসল site-এ এটি ${notice.href} পাতায় যাবে।`
              : `Links directly to ${notice.href} in the live app.`}
          </p>
        </div>
        <button
          type="button"
          onClick={onDismiss}
          aria-label={locale === 'bn' ? 'বার্তা বন্ধ করুন' : 'Dismiss notice'}
          className="inline-flex h-7 w-7 items-center justify-center rounded-md text-white/70 hover:bg-white/10 hover:text-white shrink-0"
        >
          <X className="h-4 w-4" strokeWidth={2} />
        </button>
      </div>
    </div>
  );
}
