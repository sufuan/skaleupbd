import type { SectionTemplateOption } from '../types/store';

interface TemplateThumbnailProps {
  kind: SectionTemplateOption['thumbnailKind'];
  primaryColor: string;
  imageUrl?: string;
}

export function TemplateThumbnail({ kind, primaryColor, imageUrl }: TemplateThumbnailProps) {
  if (kind === 'intro-classic') {
    return (
      <div className="relative w-full h-24 rounded-lg overflow-hidden bg-slate-900 border border-slate-200 flex flex-col items-center justify-center p-3 text-center">
        {imageUrl && (
          <img
            src={imageUrl}
            alt=""
            referrerPolicy="no-referrer"
            className="absolute inset-0 w-full h-full object-cover opacity-45"
          />
        )}
        <div className="relative z-10 w-16 h-1.5 rounded bg-white/70 mb-1.5" />
        <div className="relative z-10 w-28 h-2.5 rounded bg-white mb-2" />
        <div className="relative z-10 flex items-center gap-1 bg-white rounded-full p-0.5 pl-2 w-32">
          <div className="h-1.5 flex-1 rounded bg-slate-200" />
          <div className="h-3 w-8 rounded-full" style={{ backgroundColor: primaryColor }} />
        </div>
      </div>
    );
  }

  if (kind === 'intro-modern') {
    return (
      <div className="w-full h-24 rounded-lg overflow-hidden bg-slate-50 border border-slate-200 p-2.5 grid grid-cols-12 gap-2 items-center">
        <div className="col-span-6 space-y-1.5">
          <div className="w-12 h-1.5 rounded bg-slate-300" />
          <div className="w-full h-2 rounded bg-slate-800" />
          <div className="w-3/4 h-2 rounded" style={{ backgroundColor: primaryColor }} />
          <div className="w-12 h-3 rounded-md mt-1" style={{ backgroundColor: primaryColor }} />
          <div className="flex gap-2 pt-1">
            <div className="w-5 h-1.5 rounded bg-slate-400" />
            <div className="w-5 h-1.5 rounded bg-slate-400" />
            <div className="w-5 h-1.5 rounded bg-slate-400" />
          </div>
        </div>
        <div className="col-span-6 relative h-full rounded-md overflow-hidden bg-slate-200">
          {imageUrl && (
            <img
              src={imageUrl}
              alt=""
              referrerPolicy="no-referrer"
              className="w-full h-full object-cover"
            />
          )}
          <div className="absolute top-1.5 right-1.5 w-10 h-5 rounded bg-white/95 shadow-xs border border-slate-200" />
        </div>
      </div>
    );
  }

  if (kind === 'intro-minimal') {
    return (
      <div className="w-full h-24 rounded-lg overflow-hidden bg-white border border-slate-200 flex flex-col items-center justify-center p-3 text-center">
        <div className="w-10 h-1 rounded bg-slate-300 mb-1.5" />
        <div className="w-32 h-2.5 rounded bg-slate-900 mb-1" />
        <div className="w-20 h-1.5 rounded bg-slate-400 mb-2.5" />
        <div className="flex items-center gap-1 border border-slate-300 rounded-lg p-0.5 pl-2 w-32">
          <div className="h-1.5 flex-1 rounded bg-slate-200" />
          <div className="h-3 w-7 rounded-md" style={{ backgroundColor: primaryColor }} />
        </div>
      </div>
    );
  }

  if (kind === 'grid-3' || kind === 'carousel-row') {
    return (
      <div className="w-full h-20 rounded-lg bg-slate-50 border border-slate-200 p-2.5 grid grid-cols-3 gap-2 items-center">
        {[0, 1, 2].map((n) => (
          <div key={n} className="h-full rounded bg-white border border-slate-200 p-1.5 flex flex-col justify-between">
            <div className="h-7 rounded bg-slate-200" />
            <div className="h-1.5 w-3/4 rounded bg-slate-300" />
          </div>
        ))}
      </div>
    );
  }

  if (kind === 'round-cards') {
    return (
      <div className="w-full h-20 rounded-lg bg-slate-50 border border-slate-200 p-2.5 flex items-center justify-around">
        {[0, 1, 2, 3].map((n) => (
          <div key={n} className="flex flex-col items-center gap-1">
            <div className="w-9 h-9 rounded-full bg-slate-200 border border-slate-300" />
            <div className="w-7 h-1.5 rounded bg-slate-300" />
          </div>
        ))}
      </div>
    );
  }

  if (kind === 'banner-dark') {
    return (
      <div className="w-full h-20 rounded-lg bg-slate-900 border border-slate-200 p-3 flex flex-col items-center justify-center gap-1.5">
        <div className="w-28 h-2 rounded bg-white" />
        <div className="w-20 h-1.5 rounded bg-slate-400" />
        <div className="w-14 h-3.5 rounded mt-0.5" style={{ backgroundColor: primaryColor }} />
      </div>
    );
  }

  return (
    <div className="w-full h-20 rounded-lg bg-slate-50 border border-slate-200 p-2.5 grid grid-cols-12 gap-2 items-center">
      <div className="col-span-5 h-full rounded bg-slate-200" />
      <div className="col-span-7 space-y-1.5">
        <div className="w-3/4 h-2 rounded bg-slate-700" />
        <div className="w-full h-1.5 rounded bg-slate-300" />
        <div className="w-12 h-3 rounded" style={{ backgroundColor: primaryColor }} />
      </div>
    </div>
  );
}
