import { ArrowRight, Check, Clock, RotateCcw, ShoppingBag, Shirt, Store, UtensilsCrossed, Pill } from 'lucide-react';
import { BUSINESS_TYPES } from '../data/businessTypes';
import type { ActiveBusinessTypeId, BusinessTypeId, Language } from '../types/store';
import { ScalenowLogo } from './ScalenowLogo';

interface OnboardingScreenProps {
  uiLanguage: Language;
  onChangeLanguage: (lang: Language) => void;
  onSelectBusinessType: (type: ActiveBusinessTypeId) => void;
  hasSavedDraft: boolean;
  savedDraftType?: ActiveBusinessTypeId;
  onResumeDraft: () => void;
}

function getBusinessIcon(id: BusinessTypeId) {
  switch (id) {
    case 'fashion':
      return Shirt;
    case 'ecommerce':
      return ShoppingBag;
    case 'restaurant':
      return UtensilsCrossed;
    case 'pharmacy':
      return Pill;
    default:
      return Store;
  }
}

export function OnboardingScreen({
  uiLanguage,
  onChangeLanguage,
  onSelectBusinessType,
  hasSavedDraft,
  savedDraftType,
  onResumeDraft,
}: OnboardingScreenProps) {
  const isBn = uiLanguage === 'bn';

  return (
    <div className="min-h-screen bg-slate-50 flex flex-col">
      <header className="bg-white border-b border-slate-200 px-6 lg:px-10 h-16 flex items-center justify-between gap-8">
        <ScalenowLogo />

        <div className="flex items-center gap-3 shrink-0">
          {hasSavedDraft && (
            <button
              type="button"
              onClick={onResumeDraft}
              className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg border border-slate-300 bg-white text-xs font-semibold text-slate-800 hover:bg-slate-50 transition-colors whitespace-nowrap shrink-0"
            >
              <RotateCcw className="w-3.5 h-3.5" />
              <span>
                {isBn
                  ? `সেভ করা ড্রাফট খুলুন (${savedDraftType === 'fashion' ? 'ফ্যাশন' : 'ই-কমার্স'})`
                  : `Resume saved draft (${savedDraftType === 'fashion' ? 'Fashion' : 'E-commerce'})`}
              </span>
            </button>
          )}

          <div
            className="inline-flex items-center p-0.5 bg-slate-100 rounded-lg border border-slate-200"
            role="group"
            aria-label="Interface language"
          >
            <button
              type="button"
              onClick={() => onChangeLanguage('en')}
              className={`px-3 py-1.5 text-xs font-semibold rounded-md transition-colors whitespace-nowrap ${
                uiLanguage === 'en'
                  ? 'bg-white text-slate-900 shadow-xs'
                  : 'text-slate-600 hover:text-slate-900'
              }`}
            >
              English
            </button>
            <button
              type="button"
              onClick={() => onChangeLanguage('bn')}
              className={`px-3 py-1.5 text-xs font-semibold rounded-md transition-colors whitespace-nowrap ${
                uiLanguage === 'bn'
                  ? 'bg-white text-slate-900 shadow-xs'
                  : 'text-slate-600 hover:text-slate-900'
              }`}
            >
              বাংলা
            </button>
          </div>
        </div>
      </header>

      <main className="flex-1 max-w-6xl w-full mx-auto px-6 py-12 lg:py-16">
        <div className="max-w-2xl mb-10">
          <p className="text-xs font-semibold tracking-wide text-teal-700 mb-2">
            {isBn ? 'ধাপ ০ · স্টোর সেটআপ' : 'Step 0 · Store Setup'}
          </p>
          <h1
            className="text-3xl sm:text-4xl font-bold tracking-tight text-slate-900 leading-tight mb-3"
            style={{ textWrap: 'balance' }}
          >
            {isBn
              ? 'আপনার ব্যবসার ধরন নির্বাচন করুন'
              : 'Choose your business type to launch your storefront'}
          </h1>
          <p className="text-base text-slate-600 leading-relaxed">
            {isBn
              ? 'প্রতিটি টেমপ্লেটে আগে থেকেই তৈরি ক্যাটাগরি, বাংলা ও ইংরেজি কনটেন্ট, এবং লাইভ কাস্টমাইজেশন সুবিধা থাকছে।'
              : 'Each preset comes with tailored categories, Bangladeshi Taka pricing, bilingual EN/BN copy, and 3 instant hero templates.'}
          </p>
        </div>

        <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
          {BUSINESS_TYPES.map((item) => {
            const Icon = getBusinessIcon(item.id);
            const isAvailable = item.available;

            return (
              <div
                key={item.id}
                className={`group relative rounded-2xl border bg-white overflow-hidden transition-all flex flex-col ${
                  isAvailable
                    ? 'border-slate-200 hover:border-slate-400 hover:shadow-md'
                    : 'border-slate-200/80 bg-slate-50/80 opacity-80'
                }`}
              >
                {item.previewImage ? (
                  <div className="relative h-48 w-full overflow-hidden bg-slate-100">
                    <img
                      src={item.previewImage}
                      alt={item.name[uiLanguage]}
                      referrerPolicy="no-referrer"
                      className="w-full h-full object-cover transition-transform duration-300 group-hover:scale-[1.03]"
                    />
                    <div className="absolute inset-0 bg-gradient-to-t from-slate-950/60 via-slate-950/10 to-transparent" />
                    <div className="absolute bottom-3 left-4 right-4 flex items-center justify-between text-white">
                      <span className="inline-flex items-center gap-2 text-xs font-medium text-white/90">
                        <Icon className="w-4 h-4" />
                        <span>{item.tagline[uiLanguage]}</span>
                      </span>
                    </div>
                  </div>
                ) : (
                  <div className="h-32 w-full bg-slate-100/90 border-b border-slate-200/80 px-6 flex items-center justify-between">
                    <div className="w-12 h-12 rounded-xl bg-white border border-slate-200 flex items-center justify-center text-slate-400">
                      <Icon className="w-6 h-6" />
                    </div>
                    <span className="inline-flex items-center gap-1.5 text-xs font-semibold text-slate-500">
                      <Clock className="w-3.5 h-3.5" />
                      <span>{isBn ? 'শীঘ্রই আসছে' : 'Coming soon'}</span>
                    </span>
                  </div>
                )}

                <div className="p-6 flex-1 flex flex-col justify-between gap-5">
                  <div>
                    <div className="flex items-center justify-between gap-3 mb-2">
                      <h2 className="text-lg font-bold text-slate-900">
                        {item.name[uiLanguage]}
                      </h2>
                      {isAvailable ? (
                        <span className="inline-flex items-center gap-1 text-xs font-medium text-teal-700">
                          <Check className="w-3.5 h-3.5" />
                          <span>{isBn ? 'প্রস্তুত' : 'Ready'}</span>
                        </span>
                      ) : (
                        <span className="text-xs font-medium text-slate-500">
                          {isBn ? 'শীঘ্রই আসছে' : 'Coming soon'}
                        </span>
                      )}
                    </div>

                    <p className="text-sm text-slate-600 leading-relaxed mb-4">
                      {item.description[uiLanguage]}
                    </p>

                    <div className="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-slate-500">
                      {item.sampleTags[uiLanguage].map((tag, idx) => (
                        <span key={tag} className="inline-flex items-center gap-2">
                          {idx > 0 && <span aria-hidden="true">·</span>}
                          <span>{tag}</span>
                        </span>
                      ))}
                    </div>
                  </div>

                  {isAvailable ? (
                    <button
                      type="button"
                      onClick={() => onSelectBusinessType(item.id as ActiveBusinessTypeId)}
                      className="w-full inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-xl bg-slate-900 text-white text-sm font-semibold hover:bg-slate-800 transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-900"
                    >
                      <span>
                        {isBn
                          ? `${item.name.bn} দিয়ে শুরু করুন`
                          : `Start with ${item.name.en}`}
                      </span>
                      <ArrowRight className="w-4 h-4" />
                    </button>
                  ) : (
                    <button
                      type="button"
                      disabled
                      className="w-full inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-xl bg-slate-100 text-slate-400 text-sm font-semibold cursor-not-allowed"
                    >
                      <span>{isBn ? 'শীঘ্রই আসছে' : 'Coming soon'}</span>
                    </button>
                  )}
                </div>
              </div>
            );
          })}
        </div>
      </main>
    </div>
  );
}
