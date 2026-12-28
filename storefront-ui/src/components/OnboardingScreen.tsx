import { useEffect, useMemo, useState } from 'react';
import {
  AlertCircle,
  ArrowLeft,
  ArrowRight,
  Check,
  CheckCircle2,
  Clock,
  Globe,
  Link2,
  Loader2,
  MapPin,
  Maximize2,
  Minimize2,
  Pill,
  RotateCcw,
  Shirt,
  ShoppingBag,
  Sparkles,
  Store,
  UtensilsCrossed,
} from 'lucide-react';
import { BUSINESS_TYPES } from '../data/businessTypes';
import type { ActiveBusinessTypeId, BusinessTypeId, Language } from '../types/store';
import {
  suggestSubdomainFromName,
  validateSubdomainAvailability,
} from '../utils/storeConfigEngine';
import { isEmbedded } from '../bridge';
import { ScalenowLogo } from './ScalenowLogo';

export interface WizardCompletionPayload {
  businessType: ActiveBusinessTypeId;
  storeName: string;
  subdomain: string;
  location: string;
}

interface OnboardingScreenProps {
  uiLanguage: Language;
  onChangeLanguage: (lang: Language) => void;
  onCompleteWizard: (payload: WizardCompletionPayload) => void;
  hasSavedDraft: boolean;
  savedDraftType?: ActiveBusinessTypeId;
  onResumeDraft: () => void;
  platformDomain?: string;
  initialStoreName?: string;
  initialSubdomain?: string;
  isEmbedded?: boolean;
  backLabel?: string;
  onBack?: () => void;
  onConnectWebsite?: () => void;
  fullScreen?: boolean;
  onToggleFullScreen?: () => void;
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

function getDefaultStoreInfo(type: ActiveBusinessTypeId, lang: Language) {
  if (type === 'ecommerce') {
    return {
      name: lang === 'bn' ? 'মেট্রোমার্ট বিডি' : 'MetroMart',
      subdomain: 'metromart',
      location: lang === 'bn' ? 'ধানমন্ডি ২৭, ঢাকা ১২০৯' : 'Dhanmondi 27, Dhaka 1209',
    };
  }
  return {
    name: lang === 'bn' ? 'নূর লুম' : 'Noor Loom',
    subdomain: 'noorloom',
    location: lang === 'bn' ? 'বনানী, ঢাকা ১২১৩' : 'Banani, Dhaka 1213',
  };
}

export function OnboardingScreen({
  uiLanguage,
  onChangeLanguage,
  onCompleteWizard,
  hasSavedDraft,
  savedDraftType,
  onResumeDraft,
  platformDomain = 'scalenowbd.com',
  initialStoreName = '',
  initialSubdomain = '',
  isEmbedded: embeddedProp = false,
  backLabel,
  onBack,
  onConnectWebsite,
  fullScreen = false,
  onToggleFullScreen,
}: OnboardingScreenProps) {
  const isBn = uiLanguage === 'bn';

  const [step, setStep] = useState<1 | 2>(1);
  const [selectedType, setSelectedType] = useState<ActiveBusinessTypeId>('fashion');

  const initialDefaults = getDefaultStoreInfo('fashion', uiLanguage);
  const [storeName, setStoreName] = useState(initialStoreName || initialDefaults.name);
  const [subdomain, setSubdomain] = useState(
    initialSubdomain ||
      (initialStoreName ? suggestSubdomainFromName(initialStoreName, initialDefaults.subdomain) : initialDefaults.subdomain)
  );
  const [subdomainEditedManually, setSubdomainEditedManually] = useState(Boolean(initialSubdomain));
  const [location, setLocation] = useState(initialDefaults.location);
  const [checkingAvailability, setCheckingAvailability] = useState(false);
  const [serverAvailability, setServerAvailability] = useState<{
    status: 'valid' | 'taken' | 'invalid';
    message?: string;
  } | null>(null);

  const selectedBusinessMeta = useMemo(
    () => BUSINESS_TYPES.find((b) => b.id === selectedType) ?? BUSINESS_TYPES[0],
    [selectedType]
  );

  // Sync host-provided defaults when hydrated inside Scalenow Bd dashboard
  useEffect(() => {
    if (initialStoreName && !subdomainEditedManually) {
      setStoreName(initialStoreName);
      setSubdomain(initialSubdomain || suggestSubdomainFromName(initialStoreName, 'myshop'));
    } else if (initialSubdomain) {
      setSubdomain(initialSubdomain);
      setSubdomainEditedManually(true);
    }
  }, [initialStoreName, initialSubdomain, subdomainEditedManually]);

  const localAvailability = useMemo(
    () => validateSubdomainAvailability(subdomain),
    [subdomain]
  );

  // Live availability check (queries real /storefront/availability when embedded in Scalenow Bd)
  useEffect(() => {
    if (step !== 2) return;
    if (!isEmbedded || localAvailability.status !== 'valid') {
      setServerAvailability(null);
      setCheckingAvailability(true);
      const timer = window.setTimeout(() => setCheckingAvailability(false), 160);
      return () => window.clearTimeout(timer);
    }
    let cancelled = false;
    setCheckingAvailability(true);
    const timer = window.setTimeout(async () => {
      try {
        const res = await fetch(
          `/storefront/availability?slug=${encodeURIComponent(localAvailability.normalized)}`,
          { headers: { Accept: 'application/json' }, credentials: 'same-origin' }
        );
        if (cancelled) return;
        if (res.ok) {
          const json = (await res.json()) as { state?: string; message?: string };
          if (json.state === 'available') {
            setServerAvailability({ status: 'valid', message: json.message });
          } else if (json.state === 'taken' || json.state === 'blocked') {
            setServerAvailability({ status: 'taken', message: json.message });
          } else {
            setServerAvailability({ status: 'invalid', message: json.message });
          }
        } else {
          setServerAvailability(null);
        }
      } catch {
        if (!cancelled) setServerAvailability(null);
      } finally {
        if (!cancelled) setCheckingAvailability(false);
      }
    }, 240);
    return () => {
      cancelled = true;
      window.clearTimeout(timer);
    };
  }, [subdomain, step, localAvailability.status, localAvailability.normalized]);

  const availability = useMemo(() => {
    if (!serverAvailability) return localAvailability;
    if (serverAvailability.status === 'valid') return localAvailability;
    return {
      ...localAvailability,
      status: serverAvailability.status,
      messageEn: serverAvailability.message || localAvailability.messageEn,
      messageBn: serverAvailability.message || localAvailability.messageBn,
    };
  }, [localAvailability, serverAvailability]);

  const goToStep2 = (type: ActiveBusinessTypeId) => {
    const typeChanged = type !== selectedType;
    setSelectedType(type);
    if (typeChanged) {
      const defaults = getDefaultStoreInfo(type, uiLanguage);
      setStoreName(defaults.name);
      setSubdomain(defaults.subdomain);
      setLocation(defaults.location);
      setSubdomainEditedManually(false);
    }
    setStep(2);
  };

  const handleStoreNameChange = (value: string) => {
    setStoreName(value);
    if (!subdomainEditedManually) {
      const fallback = selectedType === 'ecommerce' ? 'metromart' : 'noorloom';
      setSubdomain(suggestSubdomainFromName(value, fallback));
    }
  };

  const handleSubdomainChange = (value: string) => {
    setSubdomainEditedManually(true);
    setSubdomain(value.toLowerCase().replace(/\s+/g, '-'));
  };

  const canLaunch =
    storeName.trim().length >= 2 &&
    !checkingAvailability &&
    availability.status === 'valid';

  const handleSubmit = () => {
    if (!canLaunch) return;
    onCompleteWizard({
      businessType: selectedType,
      storeName: storeName.trim(),
      subdomain: availability.normalized,
      location: location.trim() || getDefaultStoreInfo(selectedType, uiLanguage).location,
    });
  };

  return (
    <div className="min-h-screen bg-slate-50 flex flex-col">
      {/* Top Header (Unified Single Header) */}
      <header className="bg-white border-b border-slate-200 px-4 lg:px-8 h-14 flex items-center justify-between gap-4 sticky top-0 z-20">
        <div className="flex items-center gap-2.5 shrink-0">
          {embeddedProp && onBack ? (
            <button
              type="button"
              onClick={onBack}
              className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white text-xs font-semibold text-slate-700 hover:bg-slate-50 transition-colors whitespace-nowrap"
            >
              <ArrowLeft className="w-3.5 h-3.5" />
              <span>{backLabel || (isBn ? 'সেটআপ অপশন' : 'Setup options')}</span>
            </button>
          ) : (
            <ScalenowLogo />
          )}
        </div>

        {/* 2-Step Progress Indicator */}
        <div
          className="hidden md:flex items-center gap-3"
          aria-label={isBn ? 'সেটআপ অগ্রগতি' : 'Setup progress'}
        >
          <button
            type="button"
            onClick={() => setStep(1)}
            className="inline-flex items-center gap-2 text-xs font-semibold"
          >
            <span
              className={`w-6 h-6 rounded-full inline-flex items-center justify-center text-[11px] font-bold transition-colors ${
                step === 1
                  ? 'bg-teal-700 text-white'
                  : 'bg-emerald-100 text-emerald-700'
              }`}
            >
              {step > 1 ? <Check className="w-3.5 h-3.5" /> : '1'}
            </span>
            <span className={step === 1 ? 'text-slate-900' : 'text-slate-500'}>
              {isBn ? 'ব্যবসার ধরন' : 'Business Type'}
            </span>
          </button>

          <div className="w-12 h-1 rounded-full bg-slate-200 overflow-hidden">
            <div
              className={`h-full bg-teal-600 transition-all duration-300 ${
                step === 2 ? 'w-full' : 'w-0'
              }`}
            />
          </div>

          <div className="inline-flex items-center gap-2 text-xs font-semibold">
            <span
              className={`w-6 h-6 rounded-full inline-flex items-center justify-center text-[11px] font-bold transition-colors ${
                step === 2
                  ? 'bg-teal-700 text-white'
                  : 'bg-slate-200 text-slate-500'
              }`}
            >
              2
            </span>
            <span className={step === 2 ? 'text-slate-900' : 'text-slate-400'}>
              {isBn ? 'দোকানের নাম ও ঠিকানা' : 'Store Name & Link'}
            </span>
          </div>
        </div>

        <div className="flex items-center gap-2 shrink-0">
          {embeddedProp && onConnectWebsite && (
            <button
              type="button"
              onClick={onConnectWebsite}
              className="hidden sm:inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold text-slate-600 hover:bg-slate-100 hover:text-slate-900 transition-colors whitespace-nowrap shrink-0"
            >
              <Link2 className="w-3.5 h-3.5" />
              <span>{isBn ? 'নিজের ওয়েবসাইট আছে?' : 'Already have a website?'}</span>
            </button>
          )}
          {hasSavedDraft && (
            <button
              type="button"
              onClick={onResumeDraft}
              className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg border border-slate-300 bg-white text-xs font-semibold text-slate-800 hover:bg-slate-50 transition-colors whitespace-nowrap shrink-0"
            >
              <RotateCcw className="w-3.5 h-3.5" />
              <span>
                {isBn
                  ? `আগের স্টোরে ফিরুন (${savedDraftType === 'fashion' ? 'ফ্যাশন' : 'ই-কমার্স'})`
                  : `Back to editor (${savedDraftType === 'fashion' ? 'Fashion' : 'E-commerce'})`}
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
          {embeddedProp && onToggleFullScreen && (
            <button
              type="button"
              onClick={onToggleFullScreen}
              className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white text-xs font-semibold text-slate-700 hover:bg-slate-50 transition-colors whitespace-nowrap shrink-0"
            >
              {fullScreen ? <Minimize2 className="w-3.5 h-3.5" /> : <Maximize2 className="w-3.5 h-3.5" />}
              <span className="hidden md:inline">
                {fullScreen ? (isBn ? 'এক্সিট ফুল স্ক্রিন' : 'Exit full screen') : (isBn ? 'ফুল স্ক্রিন' : 'Full screen')}
              </span>
            </button>
          )}
        </div>
      </header>

      {/* Thin top progress bar */}
      <div className="h-1 w-full bg-slate-200/80">
        <div
          className="h-full bg-teal-600 transition-all duration-300"
          style={{ width: step === 1 ? '50%' : '100%' }}
        />
      </div>

      <main className="flex-1 max-w-5xl w-full mx-auto px-6 py-10 lg:py-12">
        {step === 1 ? (
          <div>
            <div className="max-w-2xl mb-8">
              <p className="text-xs font-semibold tracking-wide text-teal-700 mb-2">
                {isBn ? 'ধাপ ১ / ২ · ব্যবসার ধরন নির্বাচন' : 'Step 1 of 2 · Business Type'}
              </p>
              <h1
                className="text-3xl sm:text-4xl font-bold tracking-tight text-slate-900 leading-tight mb-3"
                style={{ textWrap: 'balance' }}
              >
                {isBn
                  ? 'আপনি কী ধরনের দোকান বানাতে চান?'
                  : 'What kind of store are you building?'}
              </h1>
              <p className="text-sm sm:text-base text-slate-600 leading-relaxed">
                {isBn
                  ? 'আপনার ব্যবসার জন্য রেডিমেড ক্যাটাগরি, সুন্দর ছবি ও ডেমো প্রোডাক্টসহ পুরো স্টোর তৈরি হয়ে যাবে।'
                  : 'We will set up ready-made categories, sample products in ৳ Taka, and a clean storefront you can customize in seconds.'}
              </p>
            </div>

            <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
              {BUSINESS_TYPES.map((item) => {
                const Icon = getBusinessIcon(item.id);
                const isAvailable = item.available;
                const isChosen = isAvailable && selectedType === item.id;

                return (
                  <div
                    key={item.id}
                    onClick={() => {
                      if (isAvailable) setSelectedType(item.id as ActiveBusinessTypeId);
                    }}
                    className={`group relative rounded-2xl border bg-white overflow-hidden transition-all flex flex-col ${
                      isAvailable
                        ? isChosen
                          ? 'border-teal-600 ring-2 ring-teal-600/20 shadow-md cursor-pointer'
                          : 'border-slate-200 hover:border-slate-400 hover:shadow-md cursor-pointer'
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
                        <div className="absolute inset-0 bg-gradient-to-t from-slate-950/65 via-slate-950/10 to-transparent" />
                        {isChosen && (
                          <span className="absolute top-3 right-3 inline-flex items-center gap-1 px-2.5 py-1 rounded-full bg-teal-600 text-white text-[11px] font-bold shadow-sm">
                            <Check className="w-3.5 h-3.5" />
                            <span>{isBn ? 'নির্বাচিত' : 'Selected'}</span>
                          </span>
                        )}
                        <div className="absolute bottom-3 left-4 right-4 flex items-center justify-between text-white">
                          <span className="inline-flex items-center gap-2 text-xs font-medium text-white/95">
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

                    <div className="p-5 flex-1 flex flex-col justify-between gap-4">
                      <div>
                        <div className="flex items-center justify-between gap-3 mb-1.5">
                          <h2 className="text-lg font-bold text-slate-900">
                            {item.name[uiLanguage]}
                          </h2>
                          {isAvailable ? (
                            <span className="inline-flex items-center gap-1 text-xs font-semibold text-teal-700">
                              <Check className="w-3.5 h-3.5" />
                              <span>{isBn ? 'প্রস্তুত' : 'Ready'}</span>
                            </span>
                          ) : (
                            <span className="text-xs font-medium text-slate-500">
                              {isBn ? 'শীঘ্রই আসছে' : 'Coming soon'}
                            </span>
                          )}
                        </div>

                        <p className="text-sm text-slate-600 leading-relaxed mb-3.5">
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
                          data-testid={`wizard-choose-${item.id}`}
                          onClick={(e) => {
                            e.stopPropagation();
                            goToStep2(item.id as ActiveBusinessTypeId);
                          }}
                          className={`w-full inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-xl text-sm font-semibold transition-colors ${
                            isChosen
                              ? 'bg-teal-700 text-white hover:bg-teal-800'
                              : 'bg-slate-900 text-white hover:bg-slate-800'
                          }`}
                        >
                          <span>
                            {isBn
                              ? `${item.name.bn} বেছে নিন`
                              : `Continue with ${item.name.en}`}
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

            {/* Step 1 Footer Bar */}
            <div className="mt-8 pt-5 border-t border-slate-200 flex items-center justify-between gap-4">
              <p className="text-xs text-slate-500">
                {isBn
                  ? `নির্বাচিত ব্যবসা: ${selectedBusinessMeta.name.bn}`
                  : `Selected: ${selectedBusinessMeta.name.en}`}
              </p>
              <button
                type="button"
                data-testid="wizard-next-btn"
                onClick={() => goToStep2(selectedType)}
                className="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl bg-slate-900 text-white text-sm font-semibold hover:bg-slate-800 transition-colors"
              >
                <span>{isBn ? 'পরবর্তী: দোকানের নাম ও লিংক' : 'Next: Store Name & Link'}</span>
                <ArrowRight className="w-4 h-4" />
              </button>
            </div>
          </div>
        ) : (
          <div className="max-w-2xl mx-auto">
            <div className="mb-7">
              <div className="flex items-center justify-between gap-3 mb-2">
                <p className="text-xs font-semibold tracking-wide text-teal-700">
                  {isBn ? 'ধাপ ২ / ২ · দোকানের নাম ও ওয়েব ঠিকানা' : 'Step 2 of 2 · Store Name & Web Address'}
                </p>
                <button
                  type="button"
                  onClick={() => setStep(1)}
                  className="text-xs font-semibold text-slate-500 hover:text-slate-900 underline underline-offset-2"
                >
                  {selectedBusinessMeta.name[uiLanguage]} · {isBn ? 'বদলান' : 'Change'}
                </button>
              </div>
              <h1 className="text-3xl font-bold tracking-tight text-slate-900 leading-tight mb-2">
                {isBn
                  ? 'আপনার দোকানের নাম ও ঠিকানা দিন'
                  : 'Name your store & claim your free link'}
              </h1>
              <p className="text-sm text-slate-600 leading-relaxed">
                {isBn
                  ? 'দোকানের নাম লিখলেই ওয়েবসাইটের লিংক অটো তৈরি হবে। আপনি চাইলে লিংকটি এডিট করতে পারবেন এবং পরেও যেকোনো সময় বদলাতে পারবেন।'
                  : 'We automatically suggest a clean store link from your name. You can customize it now or anytime later in Settings.'}
              </p>
            </div>

            <div className="bg-white rounded-2xl border border-slate-200 shadow-xs p-6 sm:p-7 space-y-6">
              {/* Store Name */}
              <div>
                <label
                  htmlFor="wizard-store-name"
                  className="block text-sm font-semibold text-slate-900 mb-1.5"
                >
                  {isBn ? 'আপনার দোকানের নাম' : 'Store Name'}
                </label>
                <div className="relative">
                  <Store className="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                  <input
                    id="wizard-store-name"
                    data-testid="wizard-store-name"
                    type="text"
                    value={storeName}
                    onChange={(e) => handleStoreNameChange(e.target.value)}
                    placeholder={isBn ? 'যেমন: নূর লুম বা ঢাকা ফ্যাশন' : 'e.g. Noor Loom or Dhaka Threads'}
                    className="w-full pl-10 pr-4 py-3 rounded-xl border border-slate-300 bg-white text-sm font-medium text-slate-900 focus:outline-none focus:border-teal-600 focus:ring-2 focus:ring-teal-600/15"
                  />
                </div>
              </div>

              {/* Subdomain / Website Address */}
              <div>
                <div className="flex items-center justify-between gap-2 mb-1.5">
                  <label
                    htmlFor="wizard-subdomain"
                    className="block text-sm font-semibold text-slate-900"
                  >
                    {isBn ? 'দোকানের ওয়েবসাইট লিংক (ফ্রি)' : 'Store Web Address (Free Subdomain)'}
                  </label>
                  <span className="text-[11px] font-semibold text-teal-700">
                    {isBn ? 'অটো সাজেস্টেড' : 'Auto-suggested'}
                  </span>
                </div>

                <div
                  className={`flex items-center rounded-xl border bg-white overflow-hidden transition-all ${
                    availability.status === 'invalid'
                      ? 'border-rose-400 focus-within:ring-2 focus-within:ring-rose-500/15'
                      : availability.status === 'taken'
                      ? 'border-amber-400 focus-within:ring-2 focus-within:ring-amber-500/15'
                      : 'border-slate-300 focus-within:border-teal-600 focus-within:ring-2 focus-within:ring-teal-600/15'
                  }`}
                >
                  <Globe className="w-4 h-4 text-slate-400 ml-3.5 shrink-0" />
                  <input
                    id="wizard-subdomain"
                    data-testid="wizard-subdomain"
                    type="text"
                    value={subdomain}
                    onChange={(e) => handleSubdomainChange(e.target.value)}
                    placeholder="yourshop"
                    className="flex-1 px-2.5 py-3 text-sm font-mono font-semibold text-slate-900 focus:outline-none min-w-0"
                  />
                  <span className="px-3.5 py-3 bg-slate-50 border-l border-slate-200 text-xs font-mono text-slate-500 whitespace-nowrap">
                    .{platformDomain}
                  </span>
                </div>

                {/* Live Availability Status */}
                <div className="mt-2.5 min-h-[24px]">
                  {checkingAvailability ? (
                    <div className="inline-flex items-center gap-1.5 text-xs text-slate-500">
                      <Loader2 className="w-3.5 h-3.5 animate-spin text-teal-600" />
                      <span>{isBn ? 'লিংক যাচাই করা হচ্ছে...' : 'Checking availability...'}</span>
                    </div>
                  ) : availability.status === 'valid' ? (
                    <div
                      data-testid="subdomain-available-badge"
                      className="inline-flex items-center gap-1.5 text-xs font-semibold text-emerald-700"
                    >
                      <CheckCircle2 className="w-4 h-4 shrink-0" />
                      <span>{isBn ? availability.messageBn : availability.messageEn}</span>
                    </div>
                  ) : availability.status === 'taken' ? (
                    <div className="space-y-2">
                      <div className="inline-flex items-center gap-1.5 text-xs font-semibold text-amber-700">
                        <AlertCircle className="w-4 h-4 shrink-0" />
                        <span>{isBn ? availability.messageBn : availability.messageEn}</span>
                      </div>
                      <div className="flex flex-wrap gap-1.5">
                        {availability.suggestions.map((sug) => (
                          <button
                            key={sug}
                            type="button"
                            onClick={() => {
                              setSubdomainEditedManually(true);
                              setSubdomain(sug);
                            }}
                            className="px-2.5 py-1 rounded-lg bg-amber-50 border border-amber-200 hover:bg-amber-100 text-xs font-mono font-semibold text-amber-900 transition-colors"
                          >
                            {sug}.{platformDomain}
                          </button>
                        ))}
                      </div>
                    </div>
                  ) : (
                    <div className="inline-flex items-center gap-1.5 text-xs font-medium text-rose-600">
                      <AlertCircle className="w-4 h-4 shrink-0" />
                      <span>{isBn ? availability.messageBn : availability.messageEn}</span>
                    </div>
                  )}
                </div>

                {/* Live URL Preview */}
                {availability.normalized.length >= 3 && (
                  <div className="mt-2.5 rounded-xl bg-slate-50 border border-slate-200/80 px-3.5 py-2.5 flex items-center justify-between gap-2">
                    <span className="text-xs text-slate-500 truncate">
                      {isBn ? 'আপনার ওয়েবসাইট: ' : 'Live preview URL: '}
                      <strong className="font-mono text-slate-900">
                        https://{availability.normalized}.{platformDomain}
                      </strong>
                    </span>
                    <span className="text-[11px] font-semibold text-teal-700 shrink-0">
                      {isBn ? 'ফ্রি SSL সহ' : 'Free SSL'}
                    </span>
                  </div>
                )}
              </div>

              {/* Store Location / Address */}
              <div>
                <label
                  htmlFor="wizard-location"
                  className="block text-sm font-semibold text-slate-900 mb-1.5"
                >
                  {isBn ? 'দোকানের ঠিকানা (হেডার ও ফুটারে দেখাবে)' : 'Store Address (Shown in Header & Footer)'}
                </label>
                <div className="relative">
                  <MapPin className="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                  <input
                    id="wizard-location"
                    data-testid="wizard-location"
                    type="text"
                    value={location}
                    onChange={(e) => setLocation(e.target.value)}
                    placeholder={isBn ? 'যেমন: বনানী, ঢাকা ১২১৩' : 'e.g. Banani, Dhaka 1213'}
                    className="w-full pl-10 pr-4 py-3 rounded-xl border border-slate-300 bg-white text-sm text-slate-900 focus:outline-none focus:border-teal-600 focus:ring-2 focus:ring-teal-600/15"
                  />
                </div>
              </div>

              {/* Reassurance note */}
              <div className="rounded-xl bg-teal-50/70 border border-teal-200/70 px-4 py-3 flex items-start gap-2.5 text-xs text-teal-900">
                <Sparkles className="w-4 h-4 text-teal-600 shrink-0 mt-0.5" />
                <p className="leading-relaxed">
                  {isBn
                    ? 'এখনই একটি সুন্দর রেডিমেড টেমপ্লেট ও আপনার ইনভেন্টরির লাইভ প্রোডাক্টসহ এডিটর ওপেন হবে। সেখানে রঙ, ফন্ট, লোগো ও যেকোনো সেকশন ১ ক্লিকেই বদলাতে পারবেন।'
                    : 'Your editor will open immediately with a curated template connected to your live inventory, ready to customize colors, fonts, logo, and sections.'}
                </p>
              </div>
            </div>

            {/* Step 2 Footer Bar (Back / Create Store) */}
            <div className="mt-6 flex items-center justify-between gap-4">
              <button
                type="button"
                data-testid="wizard-back-btn"
                onClick={() => setStep(1)}
                className="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl border border-slate-300 bg-white text-sm font-semibold text-slate-700 hover:bg-slate-50 transition-colors"
              >
                <ArrowLeft className="w-4 h-4" />
                <span>{isBn ? 'পেছনে যান' : 'Back'}</span>
              </button>

              <button
                type="button"
                data-testid="wizard-launch-btn"
                disabled={!canLaunch}
                onClick={handleSubmit}
                className="inline-flex items-center gap-2 px-6 py-3 rounded-xl bg-teal-700 text-white text-sm font-bold hover:bg-teal-800 disabled:opacity-40 disabled:cursor-not-allowed shadow-sm transition-colors"
              >
                <span>{isBn ? 'আমার স্টোর তৈরি করুন' : 'Create My Store'}</span>
                <ArrowRight className="w-4 h-4" />
              </button>
            </div>
          </div>
        )}
      </main>
    </div>
  );
}
