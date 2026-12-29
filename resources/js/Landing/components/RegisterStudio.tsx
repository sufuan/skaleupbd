import { useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import {
  ArrowLeft,
  ArrowRight,
  Check,
  CheckCircle2,
  Copy,
  Eye,
  EyeOff,
  Globe,
  Lock,
  PhoneCall,
  ShieldCheck,
  SlidersHorizontal,
  Smartphone,
  Store,
  Truck,
  X,
} from 'lucide-react';
import {
  BRAND_NAME,
  COURIERS,
  ONBOARDING_FEE_BDT,
  PACKAGES,
  ROUTES,
  type Locale,
} from '../data/scalenowData';
import {
  formatBdt,
  formatNumber,
  formatPerOrderCost,
  recommendPack,
  toBengaliDigits,
} from '../utils/pricing';
import {
  computeFirstPaymentTotal,
  isValidBangladeshPhone,
  normalizeBdPhone,
  validateRegisterAccount,
  type RegisterFormState,
  type RegisterValidationErrors,
} from '../utils/registerFlow';

export interface PlatformPaymentNumber {
  method: string;
  label: string;
  number: string;
}

interface RegisterStudioProps {
  open: boolean;
  locale: Locale;
  initialPackId: string;
  initialShopName?: string;
  onboardingFee?: number;
  platformPayment?: PlatformPaymentNumber[];
  paymentInstructions?: string;
  onClose: () => void;
  onPackSync: (packId: string) => void;
}

type StudioStep = 1 | 2 | 3 | 4 | 5;

const STEP_META: Array<{ step: 1 | 2 | 3 | 4; bn: string; en: string }> = [
  { step: 1, bn: 'Pack', en: 'Pack' },
  { step: 2, bn: 'দোকান', en: 'Shop' },
  { step: 3, bn: 'Setup', en: 'Setup' },
  { step: 4, bn: 'পেমেন্ট', en: 'Payment' },
];

export function RegisterStudio({
  open,
  locale,
  initialPackId,
  initialShopName = '',
  onboardingFee,
  platformPayment = [],
  paymentInstructions = '',
  onClose,
  onPackSync,
}: RegisterStudioProps) {
  const enabledPayments = Array.isArray(platformPayment)
    ? platformPayment.filter((p) => p && p.method && p.number)
    : [];
  const defaultPaymentMethod = enabledPayments[0]?.method || '';

  const [step, setStep] = useState<StudioStep>(1);
  const [packFilter, setPackFilter] = useState<'all' | 'monthly' | 'yearly'>('all');
  const [copiedNumber, setCopiedNumber] = useState(false);
  const [errors, setErrors] = useState<RegisterValidationErrors>({});
  const [estimatedOrders, setEstimatedOrders] = useState<number>(1500);
  const [form, setForm] = useState<RegisterFormState>({
    packId: initialPackId,
    ownerName: '',
    shopName: initialShopName,
    email: '',
    phone: '',
    password: '',
    passwordConfirmation: '',
    websiteMode: 'need_storefront',
    websiteUrl: '',
    couriers: ['Pathao', 'Steadfast'],
    paymentMethod: defaultPaymentMethod,
    senderNumber: '',
    trxId: '',
  });

  const [processing, setProcessing] = useState(false);
  const [showPassword, setShowPassword] = useState(false);
  const [showConfirmPassword, setShowConfirmPassword] = useState(false);
  const wasOpenRef = useRef(false);

  // Sync pack, slider estimate, payment method & shop name when studio transitions from closed to open
  useEffect(() => {
    if (!open) {
      wasOpenRef.current = false;
      return;
    }
    if (wasOpenRef.current) return;
    wasOpenRef.current = true;
    setStep(1);
    setPackFilter('all');
    setErrors({});
    const matchedPack =
      PACKAGES.find((p) => p.id === initialPackId) ?? PACKAGES[2] ?? PACKAGES[0];
    setEstimatedOrders(Math.min(4500, matchedPack?.points ?? 1500));
    setForm((prev) => ({
      ...prev,
      packId: initialPackId || prev.packId,
      shopName: initialShopName || prev.shopName,
      paymentMethod:
        enabledPayments.some((m) => m.method === prev.paymentMethod)
          ? prev.paymentMethod
          : enabledPayments[0]?.method || '',
    }));
  }, [open, initialPackId, initialShopName]);

  useEffect(() => {
    document.querySelector('[data-testid="register-studio-scroll"]')?.scrollTo({ top: 0 });
  }, [step]);
  // Close on Escape and lock background body scroll while open
  useEffect(() => {
    if (!open) return;
    const prevOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') onClose();
    };
    window.addEventListener('keydown', onKey);
    return () => {
      document.body.style.overflow = prevOverflow;
      window.removeEventListener('keydown', onKey);
    };
  }, [open, onClose]);

  if (!open) return null;

  const selectedPack =
    PACKAGES.find((p) => p.id === form.packId) ?? PACKAGES[2] ?? PACKAGES[0];
  const effectiveOnboardingFee =
    typeof onboardingFee === 'number' ? Math.max(0, onboardingFee) : ONBOARDING_FEE_BDT;
  const firstTotal = computeFirstPaymentTotal(
    selectedPack.priceBdt,
    effectiveOnboardingFee,
  );
  const activePayment =
    enabledPayments.find((m) => m.method === form.paymentMethod) ?? enabledPayments[0] ?? null;
  const activePaymentLabel = activePayment?.label || (locale === 'bn' ? 'ম্যানুয়াল পেমেন্ট' : 'Manual payment');

  const monthlyPacks = PACKAGES.filter((p) => p.validityType !== 'yearly');
  const yearlyPacks = PACKAGES.filter((p) => p.validityType === 'yearly');
  const hasBothBillingCycles = monthlyPacks.length > 0 && yearlyPacks.length > 0;

  const copyPaymentNumber = async (numText: string) => {
    try {
      if (navigator.clipboard?.writeText) {
        await navigator.clipboard.writeText(numText);
      }
      setCopiedNumber(true);
      window.setTimeout(() => setCopiedNumber(false), 1800);
    } catch {
      setCopiedNumber(false);
    }
  };
  const customWooUrl =
    form.websiteMode === 'has_website' && form.websiteUrl.trim()
      ? form.websiteUrl.trim().replace(/^https?:\/\//, '')
      : '';

  const readinessPercent =
    step === 5 ? 100 : step === 4 ? 90 : step === 3 ? 70 : step === 2 ? 45 : 25;

  const selectPack = (packId: string, syncSlider = true) => {
    setForm((prev) => ({ ...prev, packId }));
    onPackSync(packId);
    if (syncSlider) {
      const target = PACKAGES.find((p) => p.id === packId);
      if (target) setEstimatedOrders(Math.min(4500, target.points));
    }
  };

  const handleSliderVolume = (nextOrders: number) => {
    const clamped = Math.min(4500, Math.max(100, nextOrders));
    setEstimatedOrders(clamped);
    const best = recommendPack(clamped);
    selectPack(best.id, false);
  };

  const toggleCourier = (name: string) => {
    setForm((prev) => {
      const exists = prev.couriers.includes(name);
      if (exists && prev.couriers.length === 1) return prev;
      return {
        ...prev,
        couriers: exists
          ? prev.couriers.filter((c) => c !== name)
          : [...prev.couriers, name],
      };
    });
  };

  const handleStep2Next = () => {
    const validation = validateRegisterAccount(form);
    if (Object.keys(validation).length > 0) {
      setErrors(validation);
      return;
    }
    setErrors({});
    setStep(3);
  };

  const submitRegistration = () => {
    if (processing || !selectedPack.dbId) return;

    const paymentErrors: RegisterValidationErrors = {};
    if (enabledPayments.length > 0) {
      if (!activePayment) {
        paymentErrors.paymentMethod = 'paymentMethod';
      }
      if (!isValidBangladeshPhone(form.senderNumber)) {
        paymentErrors.senderNumber = 'senderNumber';
      }
      const cleanedTrx = form.trxId.replace(/[^A-Za-z0-9]/g, '').trim();
      if (cleanedTrx.length < 4) {
        paymentErrors.trxId = 'trxId';
      }
      if (Object.keys(paymentErrors).length > 0) {
        setErrors((prev) => ({ ...prev, ...paymentErrors }));
        return;
      }
    }

    const payload: Record<string, any> = {
      name: form.ownerName.trim(),
      shop_name: form.shopName.trim(),
      email: form.email.trim().toLowerCase(),
      mobile: normalizeBdPhone(form.phone),
      password: form.password,
      password_confirmation: form.passwordConfirmation,
      pack_id: selectedPack.dbId,
    };
    if (enabledPayments.length > 0 && activePayment) {
      payload.payment_method = activePayment.label;
      payload.sender_number = normalizeBdPhone(form.senderNumber);
      payload.trx_id = form.trxId.replace(/[^A-Za-z0-9]/g, '').toUpperCase();
    }

    router.post('/register', payload, {
      preserveState: true,
      preserveScroll: true,
      onStart: () => setProcessing(true),
      onFinish: () => setProcessing(false),
      onError: (e: any) => {
        setErrors({
          ownerName: e.name,
          shopName: e.shop_name,
          email: e.email,
          phone: e.mobile,
          password: e.password,
          paymentMethod: e.payment_method,
          senderNumber: e.sender_number,
          trxId: e.trx_id,
        });
        if (e.name || e.shop_name || e.email || e.mobile || e.password) {
          setStep(2);
        } else if (e.pack_id) {
          setStep(1);
        } else if (e.payment_method || e.sender_number || e.trx_id) {
          setStep(4);
        }
      },
    });
  };

  const errorText = (field: keyof RegisterValidationErrors): string => {
    if (errors[field] && errors[field] !== field) return errors[field] as string;
    if (field === 'passwordConfirmation') {
      return locale === 'bn' ? 'Password দুটো মিলছে না' : 'Passwords do not match';
    }
    switch (field) {
      case 'ownerName':
        return locale === 'bn' ? 'আপনার পুরো নাম লিখুন' : 'Please enter your name';
      case 'shopName':
        return locale === 'bn' ? 'দোকানের নাম লিখুন' : 'Please enter your shop name';
      case 'email':
        return locale === 'bn' ? 'সঠিক email দিন' : 'Enter a valid email address';
      case 'phone':
        return locale === 'bn'
          ? '১১ ডিজিটের সঠিক BD মোবাইল নম্বর দিন (01XXXXXXXXX)'
          : 'Enter a valid 11-digit BD mobile number (01XXXXXXXXX)';
      case 'password':
        return locale === 'bn'
          ? 'কমপক্ষে ৮ অক্ষরের password দিন'
          : 'Password must be at least 8 characters';
      case 'paymentMethod':
        return locale === 'bn'
          ? 'একটি পেমেন্ট মাধ্যম বাছাই করুন'
          : 'Please select a payment method';
      case 'senderNumber':
        return locale === 'bn'
          ? 'যে ১১ ডিজিটের মোবাইল নম্বর থেকে টাকা পাঠিয়েছেন সেটি দিন (01XXXXXXXXX)'
          : 'Enter the 11-digit BD mobile number you paid from (01XXXXXXXXX)';
      case 'trxId':
        return locale === 'bn'
          ? 'কমপক্ষে ৪ অক্ষরের সঠিক Transaction ID (TrxID) লিখুন'
          : 'Enter a valid Transaction ID (at least 4 characters)';
    }
  };

  const fieldInputClass = (hasErr?: string, mono = false) =>
    `mt-1.5 w-full rounded-xl border bg-white px-3.5 py-2.5 ${mono ? 'font-mono ' : ''}text-[14px] focus:outline-none transition-colors ${
      hasErr
        ? 'border-red-500 ring-1 ring-red-500/25 focus:border-red-600'
        : 'border-[#411550]/22 focus:border-[#411550]'
    }`;

  const renderPackCard = (pack: (typeof PACKAGES)[number]) => {
    const active = form.packId === pack.id;
    return (
      <button
        key={pack.id}
        type="button"
        onClick={() => selectPack(pack.id, true)}
        aria-pressed={active}
        className={`rounded-xl border p-3.5 text-left transition-all ${
          active
            ? 'border-[#411550] bg-[#F4EEF8] ring-1 ring-[#411550]'
            : 'border-[#411550]/16 bg-white hover:border-[#411550]/45'
        }`}
      >
        <div className="flex items-center justify-between gap-2">
          <span className="font-bold text-[14px] text-[#1C0823]">
            {pack.name}
          </span>
          <span className="font-mono text-[14.5px] font-bold text-[#411550] tabular-nums">
            {formatBdt(pack.priceBdt, locale)}
          </span>
        </div>
        <div className="mt-1 flex items-center justify-between text-[12px] text-[#5B4566]">
          <span>
            {formatNumber(pack.points, locale)} pts · {pack.validityLabel[locale]}
          </span>
          <span className="font-mono font-semibold text-[#0B6E4B]">
            {formatPerOrderCost(pack, locale)}/ord
          </span>
        </div>
        <div className="mt-1.5 flex items-center justify-between text-[11.5px] font-medium">
          <span className={pack.hasCallCenter ? 'text-[#0B6E4B]' : 'text-[#6A5675]'}>
            {pack.hasCallCenter
              ? locale === 'bn'
                ? 'Call Center আছে'
                : 'Includes Call Center'
              : locale === 'bn'
                ? 'Call Center নাই'
                : 'No Call Center'}
          </span>
          {active && (
            <span className="inline-flex items-center gap-1 text-[11px] font-semibold text-[#411550]">
              <Check className="h-3.5 w-3.5" strokeWidth={2.5} />
              {locale === 'bn' ? 'বাছাইকৃত' : 'Selected'}
            </span>
          )}
        </div>
      </button>
    );
  };

  return (
    <div
      role="dialog"
      aria-modal="true"
      aria-labelledby="register-studio-title"
      data-testid="register-studio"
      className="fixed inset-0 z-50 flex items-end sm:items-center justify-center bg-[#14051A]/85 p-0 sm:p-4 lg:p-6"
    >
      <div className="relative flex max-h-[94dvh] sm:max-h-[90vh] w-full max-w-[1080px] flex-col overflow-hidden rounded-t-2xl sm:rounded-2xl bg-[#FCFBFD] text-[#1C0823] shadow-[0_40px_100px_-24px_rgba(0,0,0,0.68)] border border-[#411550]/25 animate-card-in">
        {/* Top Studio Bar */}
        <div className="flex shrink-0 items-center justify-between gap-3 border-b border-[#411550]/12 bg-white px-4 sm:px-7 py-3.5 sm:py-4">
          <div className="min-w-0">
            <div className="flex items-center gap-2 font-mono text-[11px] font-semibold text-[#411550]">
              <span>{BRAND_NAME}</span>
              <span aria-hidden="true" className="text-[#411550]/35">/</span>
              <span className="text-[#5B4566]">{ROUTES.register}</span>
            </div>
            <h2
              id="register-studio-title"
              className="mt-0.5 text-[16.5px] sm:text-[20px] font-bold text-[#1C0823] leading-snug"
            >
              {step === 5
                ? locale === 'bn'
                  ? 'আপনার দোকানের আবেদন তৈরি হয়েছে'
                  : 'Your shop application is ready'
                : locale === 'bn'
                  ? 'আপনার দোকান খুলুন: ধাপে ধাপে, কোনো চাপ ছাড়াই'
                  : 'Open your shop: step by step, zero pressure'}
            </h2>
          </div>

          <button
            type="button"
            onClick={onClose}
            aria-label={locale === 'bn' ? 'রেজিস্টার বন্ধ করুন' : 'Close registration'}
            className="inline-flex h-10 w-10 items-center justify-center rounded-xl border border-[#411550]/15 bg-[#FAF7FC] text-[#1C0823] hover:bg-[#F4EEF8] shrink-0"
          >
            <X className="h-5 w-5" strokeWidth={2} />
          </button>
        </div>

        {/* Mobile Compact Live Shop Pass Strip (< lg only) */}
        <div className="flex lg:hidden shrink-0 items-center justify-between gap-3 bg-[#1C0823] px-4 py-2.5 text-white border-b border-white/10">
          <div className="min-w-0">
            <div className="text-[11px] font-mono text-[#C9A6DF] truncate">
              {form.shopName.trim() || (locale === 'bn' ? 'আপনার দোকান' : 'Your Shop')}
            </div>
            <div className="text-[12.5px] font-semibold text-white truncate">
              {selectedPack.name} · {formatNumber(selectedPack.points, locale)} pts
            </div>
          </div>
          <div className="text-right shrink-0">
            <div className="text-[10.5px] text-white/65">
              {locale === 'bn' ? 'Approve-এর পর' : 'After approval'}
            </div>
            <div className="font-mono text-[14.5px] font-bold text-[#8CE2BF] tabular-nums">
              {formatBdt(firstTotal, locale)}
            </div>
          </div>
        </div>

        {/* Split Studio Body: Pinned height with independent scroll panes so buttons NEVER clip */}
        <div className="grid flex-1 min-h-0 grid-cols-1 lg:grid-cols-12 lg:grid-rows-[minmax(0,1fr)] overflow-hidden">
          {/* Left Guided Steps Canvas (7 cols) — flex column with scrollable body + pinned action bar */}
          <div className="lg:col-span-7 flex flex-col min-h-0 overflow-hidden">
            <div data-testid="register-studio-scroll" className="flex-1 min-h-0 overflow-y-auto p-4 sm:p-6">
            {/* Named Interactive Step Rail */}
            {step < 5 && (
              <div className="mb-5 grid grid-cols-4 gap-1.5 sm:gap-2">
                {STEP_META.map((item) => {
                  const isCurrent = item.step === step;
                  const isDone = item.step < step;
                  return (
                    <button
                      key={item.step}
                      type="button"
                      disabled={item.step > step}
                      onClick={() => isDone && setStep(item.step)}
                      className={`flex items-center justify-center gap-1.5 rounded-lg px-2 py-2 text-[11.5px] sm:text-[12px] font-semibold transition-colors ${
                        isCurrent
                          ? 'bg-[#411550] text-white shadow-sm'
                          : isDone
                            ? 'bg-[#E5F6EE] text-[#0B6E4B] hover:bg-[#D5EFE2]'
                            : 'bg-[#F4EEF8] text-[#7D668A] cursor-default'
                      }`}
                    >
                      <span className="font-mono text-[10.5px]">
                        {isDone ? (
                          <Check className="h-3.5 w-3.5" strokeWidth={2.5} />
                        ) : locale === 'bn' ? (
                          `০${toBengaliDigits(item.step)}`
                        ) : (
                          `0${item.step}`
                        )}
                      </span>
                      <span className="truncate">
                        {locale === 'bn' ? item.bn : item.en}
                      </span>
                    </button>
                  );
                })}
              </div>
            )}

            {/* STEP 1: Pack Selection + Interactive Order Volume Slider */}
            {step === 1 && (
              <div className="animate-card-in space-y-4">
                <div className="flex flex-wrap items-start justify-between gap-3">
                  <div className="min-w-0 flex-1">
                    <h3 className="text-[16.5px] sm:text-[17.5px] font-bold text-[#1C0823]">
                      {locale === 'bn'
                        ? '১ · কোন Point Pack দিয়ে শুরু করবেন?'
                        : '1 · Which Point Pack fits your shop?'}
                    </h3>
                    <p className="mt-1 text-[13px] sm:text-[13.5px] text-[#5B4566]">
                      {locale === 'bn'
                        ? 'পছন্দের মাসিক বা বাৎসরিক প্যাক বেছে নিয়ে পরের ধাপে যান।'
                        : 'Pick your monthly or yearly pack and continue to the next step.'}
                    </p>
                  </div>

                  {/* Desktop/Laptop top Next button (Note 6 — always visible without scrolling; mobile keeps bottom button) */}
                  <button
                    type="button"
                    onClick={() => setStep(2)}
                    data-testid="register-step1-next-desktop"
                    className="btn-plum-sweep hidden sm:inline-flex min-h-10 shrink-0 items-center justify-center gap-2 rounded-xl bg-[#411550] px-4 py-2 text-[13.5px] font-semibold text-white hover:bg-[#571D6B] shadow-sm"
                  >
                    <span>{locale === 'bn' ? 'পরের ধাপ: Account তথ্য' : 'Next: Account details'}</span>
                    <ArrowRight className="h-4 w-4" strokeWidth={2} />
                  </button>
                </div>

                {/* Note 7: Separate Monthly vs Yearly switcher + clearly grouped sections while preserving card design */}
                {hasBothBillingCycles && (
                  <div
                    role="tablist"
                    aria-label={locale === 'bn' ? 'প্যাকের ধরন' : 'Pack billing cycle'}
                    className="inline-flex items-center gap-1 rounded-xl border border-[#411550]/16 bg-[#F4EEF8]/80 p-1"
                  >
                    {(
                      [
                        { id: 'all', bn: 'সব প্যাক', en: 'All Packs' },
                        { id: 'monthly', bn: 'মাসিক প্যাক', en: 'Monthly Packs' },
                        { id: 'yearly', bn: 'বাৎসরিক প্যাক', en: 'Yearly Packs' },
                      ] as const
                    ).map((tab) => {
                      const activeTab = packFilter === tab.id;
                      return (
                        <button
                          key={tab.id}
                          type="button"
                          role="tab"
                          aria-selected={activeTab}
                          onClick={() => setPackFilter(tab.id)}
                          className={`rounded-lg px-3 py-1.5 text-[12px] font-semibold transition-colors ${
                            activeTab
                              ? 'bg-[#411550] text-white shadow-sm'
                              : 'text-[#5B4566] hover:text-[#1C0823]'
                          }`}
                        >
                          {locale === 'bn' ? tab.bn : tab.en}
                        </button>
                      );
                    })}
                  </div>
                )}

                <div className="space-y-4">
                  {(packFilter === 'all' || packFilter === 'monthly') && monthlyPacks.length > 0 && (
                    <div className="space-y-2.5">
                      {hasBothBillingCycles && (
                        <div className="flex items-center gap-2">
                          <span className="inline-flex items-center rounded-md bg-[#F4EEF8] px-2.5 py-0.5 text-[11.5px] font-bold text-[#411550] border border-[#411550]/15">
                            {locale === 'bn' ? 'মাসিক প্যাক (৩০ দিন মেয়াদ)' : 'Monthly Packs (30-day cycle)'}
                          </span>
                          <span className="h-px flex-1 bg-[#411550]/12" aria-hidden="true" />
                        </div>
                      )}
                      <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                        {monthlyPacks.map(renderPackCard)}
                      </div>
                    </div>
                  )}

                  {(packFilter === 'all' || packFilter === 'yearly') && yearlyPacks.length > 0 && (
                    <div className="space-y-2.5">
                      {hasBothBillingCycles && (
                        <div className="flex items-center gap-2">
                          <span className="inline-flex items-center rounded-md bg-[#E5F6EE] px-2.5 py-0.5 text-[11.5px] font-bold text-[#0B6E4B] border border-[#0F8A5F]/20">
                            {locale === 'bn' ? 'বাৎসরিক ওয়ালেট (১২ মাস মেয়াদ)' : 'Yearly Wallet (12-month validity)'}
                          </span>
                          <span className="h-px flex-1 bg-[#0F8A5F]/20" aria-hidden="true" />
                        </div>
                      )}
                      <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                        {yearlyPacks.map(renderPackCard)}
                      </div>
                    </div>
                  )}
                </div>

                {/* Interactive Monthly Order Volume Slider inside Register Studio */}
                <div
                  data-testid="register-volume-slider"
                  className="rounded-xl border border-[#411550]/25 bg-[#1C0823] p-4 text-white"
                >
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <div>
                      <div className="inline-flex items-center gap-1.5 text-[12px] font-semibold text-[#8CE2BF]">
                        <SlidersHorizontal className="h-3.5 w-3.5" strokeWidth={2} />
                        <span>
                          {locale === 'bn'
                            ? 'প্যাকেজ পছন্দ হয়নি? নিজের order অনুযায়ী মিলিয়ে নিন'
                            : 'Not sure which pack? Match to your monthly orders'}
                        </span>
                      </div>
                    </div>
                    <div className="font-mono text-[13.5px] font-bold text-[#8CE2BF] tabular-nums">
                      {formatNumber(estimatedOrders, locale)}{' '}
                      <span className="font-sans text-[11.5px] font-normal text-[#DFC8EC]">
                        {locale === 'bn' ? 'order / মাস' : 'orders / mo'}
                      </span>
                    </div>
                  </div>

                  <div className="mt-3">
                    <input
                      id="reg-monthly-orders"
                      type="range"
                      min={100}
                      max={4500}
                      step={50}
                      value={estimatedOrders}
                      onChange={(e) => handleSliderVolume(Number(e.target.value))}
                      aria-label={
                        locale === 'bn'
                          ? 'রেজিস্টার মাসিক order স্লাইডার'
                          : 'Registration monthly orders slider'
                      }
                      className="w-full h-2 cursor-pointer appearance-none rounded-full bg-white/15 accent-[#8CE2BF]"
                    />
                    <div className="mt-1.5 flex items-center justify-between text-[11px] text-[#DFC8EC]">
                      <span className="font-mono">{locale === 'bn' ? '১০০' : '100'}</span>
                      <span>
                        {locale === 'bn'
                          ? `আপনার জন্য মিলছে: ${selectedPack.name} (${formatBdt(selectedPack.priceBdt, 'bn')})`
                          : `Matched pack: ${selectedPack.name} (${formatBdt(selectedPack.priceBdt, 'en')})`}
                      </span>
                      <span className="font-mono">{locale === 'bn' ? '৪,৫০০+' : '4,500+'}</span>
                    </div>
                  </div>
                </div>

                {/* Mobile bottom Next button lives in the pinned footer bar below */}
              </div>
            )}

            {/* STEP 2: Account & Shop Identity with Live Passport Engraving */}
            {step === 2 && (
              <div className="animate-card-in space-y-4">
                <div>
                  <h3 className="text-[16.5px] sm:text-[17.5px] font-bold text-[#1C0823]">
                    {locale === 'bn'
                      ? '২ · আপনার ও দোকানের পরিচয়'
                      : '2 · Your account & shop identity'}
                  </h3>
                  <p className="mt-1 text-[13px] sm:text-[13.5px] text-[#5B4566]">
                    {locale === 'bn'
                      ? 'লিখলেই লাইভ দোকান পাসপোর্টে আপনার দোকানের নাম ও পরিচয় সাথে সাথে আপডেট হবে।'
                      : 'Watch your live Shop Passport update with your shop identity as you type.'}
                  </p>
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                  <div>
                    <label htmlFor="reg-owner" className="block text-[12.5px] font-semibold text-[#1C0823]">
                      {locale === 'bn' ? 'আপনার নাম' : 'Your full name'}
                    </label>
                    <input
                      id="reg-owner"
                      type="text"
                      value={form.ownerName}
                      onChange={(e) => {
                        setForm((p) => ({ ...p, ownerName: e.target.value }));
                        if (errors.ownerName) setErrors((er) => ({ ...er, ownerName: undefined }));
                      }}
                      placeholder={locale === 'bn' ? 'যেমন: আপনার পূর্ণ নাম' : 'e.g. Your full name'}
                      className={fieldInputClass(errors.ownerName)}
                    />
                    {errors.ownerName && (
                      <p role="alert" className="mt-1.5 font-sans text-[12.5px] font-medium leading-relaxed text-red-600">{errorText('ownerName')}</p>
                    )}
                  </div>

                  <div>
                    <label htmlFor="reg-shop" className="block text-[12.5px] font-semibold text-[#1C0823]">
                      {locale === 'bn' ? 'দোকানের নাম' : 'Shop / Page name'}
                    </label>
                    <input
                      id="reg-shop"
                      type="text"
                      value={form.shopName}
                      onChange={(e) => {
                        setForm((p) => ({ ...p, shopName: e.target.value }));
                        if (errors.shopName) setErrors((er) => ({ ...er, shopName: undefined }));
                      }}
                      placeholder={locale === 'bn' ? 'যেমন: Dhaka Loom' : 'e.g. Dhaka Loom'}
                      className={fieldInputClass(errors.shopName)}
                    />
                    {errors.shopName && (
                      <p role="alert" className="mt-1.5 font-sans text-[12.5px] font-medium leading-relaxed text-red-600">{errorText('shopName')}</p>
                    )}
                  </div>

                  <div>
                    <label htmlFor="reg-phone" className="block text-[12.5px] font-semibold text-[#1C0823]">
                      {locale === 'bn' ? 'Mobile নম্বর' : 'Mobile number'}
                    </label>
                    <input
                      id="reg-phone"
                      type="tel"
                      value={form.phone}
                      onChange={(e) => {
                        setForm((p) => ({ ...p, phone: e.target.value }));
                        if (errors.phone) setErrors((er) => ({ ...er, phone: undefined }));
                      }}
                      placeholder="017XXXXXXXX"
                      className={fieldInputClass(errors.phone, true)}
                    />
                    {errors.phone && (
                      <p role="alert" className="mt-1.5 font-sans text-[12.5px] font-medium leading-relaxed text-red-600">{errorText('phone')}</p>
                    )}
                  </div>

                  <div>
                    <label htmlFor="reg-email" className="block text-[12.5px] font-semibold text-[#1C0823]">
                      Email
                    </label>
                    <input
                      id="reg-email"
                      type="email"
                      value={form.email}
                      onChange={(e) => {
                        setForm((p) => ({ ...p, email: e.target.value }));
                        if (errors.email) setErrors((er) => ({ ...er, email: undefined }));
                      }}
                      placeholder="owner@shop.com"
                      className={fieldInputClass(errors.email)}
                    />
                    {errors.email && (
                      <p role="alert" className="mt-1.5 font-sans text-[12.5px] font-medium leading-relaxed text-red-600">{errorText('email')}</p>
                    )}
                  </div>
                </div>

                <div>
                  <label htmlFor="reg-password" className="block text-[12.5px] font-semibold text-[#1C0823]">
                    Password
                  </label>
                  <div className="relative">
                    <input
                      id="reg-password"
                      type={showPassword ? 'text' : 'password'}
                      value={form.password}
                      onChange={(e) => {
                        setForm((p) => ({ ...p, password: e.target.value }));
                        if (errors.password) setErrors((er) => ({ ...er, password: undefined }));
                      }}
                      placeholder={locale === 'bn' ? 'কমপক্ষে ৮ অক্ষর' : 'At least 8 characters'}
                      className={`${fieldInputClass(errors.password)} pr-11`}
                    />
                    <button
                      type="button"
                      onClick={() => setShowPassword((v) => !v)}
                      aria-label={showPassword ? (locale === 'bn' ? 'পাসওয়ার্ড লুকান' : 'Hide password') : (locale === 'bn' ? 'পাসওয়ার্ড দেখুন' : 'Show password')}
                      title={showPassword ? (locale === 'bn' ? 'পাসওয়ার্ড লুকান' : 'Hide password') : (locale === 'bn' ? 'পাসওয়ার্ড দেখুন' : 'Show password')}
                      className="absolute right-2.5 top-1/2 -translate-y-1/2 inline-flex h-8 w-8 items-center justify-center rounded-md text-[#5B4566] hover:text-[#1C0823] transition-colors"
                    >
                      {showPassword ? <EyeOff className="h-4 w-4" aria-hidden="true" /> : <Eye className="h-4 w-4" aria-hidden="true" />}
                    </button>
                  </div>
                  {errors.password && (
                    <p role="alert" className="mt-1.5 font-sans text-[12.5px] font-medium leading-relaxed text-red-600">{errorText('password')}</p>
                  )}
                </div>
                <div>
                  <label htmlFor="reg-password-confirm" className="block text-[12.5px] font-semibold text-[#1C0823]">
                    {locale === 'bn' ? 'Password আবার লিখুন' : 'Confirm password'}
                  </label>
                  <div className="relative">
                    <input
                      id="reg-password-confirm"
                      type={showConfirmPassword ? 'text' : 'password'}
                      value={form.passwordConfirmation}
                      onChange={(e) => {
                        setForm((p) => ({ ...p, passwordConfirmation: e.target.value }));
                        if (errors.passwordConfirmation) setErrors((er) => ({ ...er, passwordConfirmation: undefined }));
                      }}
                      placeholder={locale === 'bn' ? 'কমপক্ষে ৮ অক্ষর' : 'At least 8 characters'}
                      className={`${fieldInputClass(errors.passwordConfirmation)} pr-11`}
                    />
                    <button
                      type="button"
                      onClick={() => setShowConfirmPassword((v) => !v)}
                      aria-label={showConfirmPassword ? (locale === 'bn' ? 'পাসওয়ার্ড লুকান' : 'Hide password') : (locale === 'bn' ? 'পাসওয়ার্ড দেখুন' : 'Show password')}
                      title={showConfirmPassword ? (locale === 'bn' ? 'পাসওয়ার্ড লুকান' : 'Hide password') : (locale === 'bn' ? 'পাসওয়ার্ড দেখুন' : 'Show password')}
                      className="absolute right-2.5 top-1/2 -translate-y-1/2 inline-flex h-8 w-8 items-center justify-center rounded-md text-[#5B4566] hover:text-[#1C0823] transition-colors"
                    >
                      {showConfirmPassword ? <EyeOff className="h-4 w-4" aria-hidden="true" /> : <Eye className="h-4 w-4" aria-hidden="true" />}
                    </button>
                  </div>
                  {errors.passwordConfirmation && (
                    <p role="alert" className="mt-1.5 font-sans text-[12.5px] font-medium leading-relaxed text-red-600">{errorText('passwordConfirmation')}</p>
                  )}
                </div>
              </div>
            )}

            {/* STEP 3: Website Door + Couriers */}
            {step === 3 && (
              <div className="animate-card-in space-y-5">
                <div>
                  <h3 className="text-[16.5px] sm:text-[17.5px] font-bold text-[#1C0823]">
                    {locale === 'bn'
                      ? '৩ · আপনার Website ও Courier বেছে নিন'
                      : '3 · Choose your website mode & couriers'}
                  </h3>
                  <p className="mt-1 text-[13px] sm:text-[13.5px] text-[#5B4566]">
                    {locale === 'bn'
                      ? 'Approve হওয়ার সাথে সাথে আপনার dashboard সেভাবেই সাজানো থাকবে।'
                      : 'Your dashboard will be pre-configured this way as soon as approved.'}
                  </p>
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  <button
                    type="button"
                    onClick={() => setForm((p) => ({ ...p, websiteMode: 'need_storefront' }))}
                    aria-pressed={form.websiteMode === 'need_storefront'}
                    className={`rounded-xl border p-4 text-left transition-all ${
                      form.websiteMode === 'need_storefront'
                        ? 'border-[#411550] bg-[#F4EEF8] ring-1 ring-[#411550]'
                        : 'border-[#411550]/16 bg-white hover:border-[#411550]/45'
                    }`}
                  >
                    <Store className="h-5 w-5 text-[#411550]" strokeWidth={1.9} />
                    <div className="mt-2 font-bold text-[14.5px]">
                      {locale === 'bn' ? 'নতুন Storefront বানাবো' : 'Build new Storefront'}
                    </div>
                    <div className="mt-1 text-[12px] text-[#5B4566]">
                      {locale === 'bn' ? 'নিজের link ও COD checkoutসহ' : 'With your own link & COD checkout'}
                    </div>
                  </button>

                  <button
                    type="button"
                    onClick={() => setForm((p) => ({ ...p, websiteMode: 'has_website' }))}
                    aria-pressed={form.websiteMode === 'has_website'}
                    className={`rounded-xl border p-4 text-left transition-all ${
                      form.websiteMode === 'has_website'
                        ? 'border-[#411550] bg-[#F4EEF8] ring-1 ring-[#411550]'
                        : 'border-[#411550]/16 bg-white hover:border-[#411550]/45'
                    }`}
                  >
                    <Globe className="h-5 w-5 text-[#411550]" strokeWidth={1.9} />
                    <div className="mt-2 font-bold text-[14.5px]">
                      {locale === 'bn' ? 'WooCommerce Connect করবো' : 'Connect WooCommerce'}
                    </div>
                    <div className="mt-1 text-[12px] text-[#5B4566]">
                      {locale === 'bn' ? 'শুধু link দেবো, কোনো plugin না' : 'Link only, zero plugins'}
                    </div>
                  </button>
                </div>

                {form.websiteMode === 'has_website' && (
                  <div>
                    <label htmlFor="reg-woo-url" className="block text-[12.5px] font-semibold text-[#1C0823]">
                      {locale === 'bn' ? 'আপনার WooCommerce site-এর link (ঐচ্ছিক)' : 'Your WooCommerce site link (optional)'}
                    </label>
                    <input
                      id="reg-woo-url"
                      type="text"
                      value={form.websiteUrl}
                      onChange={(e) => setForm((p) => ({ ...p, websiteUrl: e.target.value }))}
                      placeholder="amarshop.com"
                      className="mt-1.5 w-full rounded-xl border border-[#411550]/22 bg-white px-3.5 py-2.5 font-mono text-[14px] focus:border-[#411550] focus:outline-none"
                    />
                  </div>
                )}

                <div>
                  <div className="text-[12.5px] font-semibold text-[#1C0823]">
                    {locale === 'bn' ? 'কোন Courier-গুলো ব্যবহার করেন? (একাধিক বাছা যাবে)' : 'Which couriers do you ship with? (multi-select)'}
                  </div>
                  <div className="mt-2 flex flex-wrap gap-2">
                    {COURIERS.map((c) => {
                      const active = form.couriers.includes(c);
                      return (
                        <button
                          key={c}
                          type="button"
                          onClick={() => toggleCourier(c)}
                          aria-pressed={active}
                          className={`inline-flex min-h-10 items-center gap-1.5 rounded-lg border px-3.5 py-1.5 text-[13px] font-semibold transition-colors ${
                            active
                              ? 'border-[#411550] bg-[#411550] text-white'
                              : 'border-[#411550]/18 bg-white text-[#4E3A59] hover:border-[#411550]/45'
                          }`}
                        >
                          {active && <Check className="h-3.5 w-3.5" strokeWidth={2.3} />}
                          <span>{c}</span>
                        </button>
                      );
                    })}
                  </div>
                </div>
              </div>
            )}

            {/* STEP 4: Dynamic Enabled Payment Methods + Account Number + TrxID Submission (Note 11 & 14) */}
            {step === 4 && (
              <div className="animate-card-in space-y-4">
                <div>
                  <h3 className="text-[16.5px] sm:text-[17.5px] font-bold text-[#1C0823]">
                    {enabledPayments.length > 0
                      ? locale === 'bn'
                        ? '৪ · পেমেন্ট পাঠিয়ে TrxID জমা দিন'
                        : '4 · Send payment & submit your TrxID'
                      : locale === 'bn'
                        ? '৪ · স্বচ্ছ হিসাব ও আবেদন জমা'
                        : '4 · Payment summary & application'}
                  </h3>
                  <p className="mt-1 text-[13px] sm:text-[13.5px] text-[#5B4566]">
                    {enabledPayments.length > 0
                      ? locale === 'bn'
                        ? 'নিচের নম্বরে মোট টাকা পাঠিয়ে আপনার মোবাইল নম্বর ও TrxID দিন। অ্যাডমিন যাচাই করলেই পয়েন্ট চালু হবে।'
                        : 'Send the exact total to the number below and enter your sender number & TrxID. Admin will verify and activate your points.'
                      : locale === 'bn'
                        ? 'আবেদন জমা দিন — অ্যাডমিন যাচাই করার পর Points & Billing পেজ থেকে পেমেন্ট সম্পন্ন করতে পারবেন।'
                        : 'Submit your application — you can complete payment from Points & Billing after review.'}
                  </p>
                </div>

                {/* Transparent Payment Ledger (Dynamic Onboarding Fee — Note 14) */}
                <div className="rounded-xl border border-[#411550]/16 bg-white p-4 space-y-2 text-[13.5px]">
                  <div className="flex items-center justify-between">
                    <span className="text-[#4E3A59]">{selectedPack.name}</span>
                    <span className="font-mono font-semibold tabular-nums">
                      {formatBdt(selectedPack.priceBdt, locale)}
                    </span>
                  </div>
                  {effectiveOnboardingFee > 0 && (
                    <div className="flex items-center justify-between">
                      <span className="text-[#4E3A59]">
                        {locale === 'bn' ? 'প্রথমবার এককালীন Onboarding Fee' : 'One-time Onboarding Fee'}
                      </span>
                      <span className="font-mono font-semibold tabular-nums">
                        {formatBdt(effectiveOnboardingFee, locale)}
                      </span>
                    </div>
                  )}
                  <div className="flex items-center justify-between border-t border-[#EFE8F4] pt-2.5 text-[15px] font-bold text-[#1C0823]">
                    <span>{locale === 'bn' ? 'মোট পরিশোধযোগ্য' : 'Total payable'}</span>
                    <span className="font-mono text-[#0B6E4B] tabular-nums">
                      {formatBdt(firstTotal, locale)}
                    </span>
                  </div>
                </div>

                {enabledPayments.length > 0 && (
                  <>
                    <div>
                      <div className="text-[12.5px] font-semibold text-[#1C0823] mb-2">
                        {locale === 'bn' ? 'পেমেন্ট মাধ্যম বাছাই করুন' : 'Select payment method'}
                      </div>
                      <div
                        className={`grid gap-2.5 ${
                          enabledPayments.length === 1
                            ? 'grid-cols-1'
                            : enabledPayments.length === 2
                              ? 'grid-cols-2'
                              : 'grid-cols-3'
                        }`}
                      >
                        {enabledPayments.map((method) => {
                          const isSelected = activePayment?.method === method.method;
                          return (
                            <button
                              key={method.method}
                              type="button"
                              onClick={() => {
                                setForm((p) => ({ ...p, paymentMethod: method.method }));
                                if (errors.paymentMethod) setErrors((er) => ({ ...er, paymentMethod: undefined }));
                              }}
                              aria-pressed={isSelected}
                              className={`flex min-h-12 items-center justify-center gap-2 rounded-xl border text-[14.5px] font-bold transition-colors ${
                                isSelected
                                  ? 'border-[#411550] bg-[#411550] text-white'
                                  : 'border-[#411550]/18 bg-white text-[#1C0823] hover:border-[#411550]/45'
                              }`}
                            >
                              <Smartphone className="h-4 w-4" strokeWidth={2} />
                              <span>{method.label}</span>
                            </button>
                          );
                        })}
                      </div>
                      {errors.paymentMethod && (
                        <p role="alert" className="mt-1.5 font-sans text-[12.5px] font-medium leading-relaxed text-red-600">
                          {errorText('paymentMethod')}
                        </p>
                      )}
                    </div>

                    {/* Selected Payment Account Number Card */}
                    {activePayment && (
                      <div className="rounded-xl border border-[#411550]/20 bg-[#FAF7FC] p-3.5 space-y-2.5">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                          <div>
                            <div className="text-[11.5px] font-semibold text-[#5B4566]">
                              {locale === 'bn'
                                ? `${activePayment.label} নম্বর (Send Money / Payment)`
                                : `${activePayment.label} account number`}
                            </div>
                            <div className="mt-0.5 font-mono text-[17px] font-bold text-[#411550] tracking-wide tabular-nums">
                              {activePayment.number}
                            </div>
                          </div>
                          <button
                            type="button"
                            onClick={() => copyPaymentNumber(activePayment.number)}
                            className="inline-flex items-center gap-1.5 rounded-lg border border-[#411550]/25 bg-white px-3 py-1.5 text-[12.5px] font-semibold text-[#411550] hover:bg-[#F4EEF8]"
                          >
                            {copiedNumber ? (
                              <>
                                <Check className="h-3.5 w-3.5 text-[#0F8A5F]" strokeWidth={2.5} />
                                <span>{locale === 'bn' ? 'কপি হয়েছে' : 'Copied'}</span>
                              </>
                            ) : (
                              <>
                                <Copy className="h-3.5 w-3.5" strokeWidth={2} />
                                <span>{locale === 'bn' ? 'নম্বর কপি করুন' : 'Copy number'}</span>
                              </>
                            )}
                          </button>
                        </div>
                        {paymentInstructions ? (
                          <div className="border-t border-[#411550]/10 pt-2 text-[12px] text-[#4E3A59] leading-relaxed whitespace-pre-line">
                            {paymentInstructions}
                          </div>
                        ) : null}
                      </div>
                    )}

                    {/* Sender Number + TrxID Fields */}
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                      <div>
                        <label htmlFor="reg-sender-number" className="block text-[12.5px] font-semibold text-[#1C0823]">
                          {locale === 'bn' ? 'যে নম্বর থেকে টাকা পাঠিয়েছেন' : 'Sender mobile number'}
                        </label>
                        <input
                          id="reg-sender-number"
                          type="tel"
                          inputMode="numeric"
                          value={form.senderNumber}
                          onChange={(e) => {
                            setForm((p) => ({ ...p, senderNumber: e.target.value }));
                            if (errors.senderNumber) setErrors((er) => ({ ...er, senderNumber: undefined }));
                          }}
                          placeholder="01XXXXXXXXX"
                          className={fieldInputClass(errors.senderNumber, true)}
                        />
                        {errors.senderNumber && (
                          <p role="alert" className="mt-1.5 font-sans text-[12.5px] font-medium leading-relaxed text-red-600">
                            {errorText('senderNumber')}
                          </p>
                        )}
                      </div>

                      <div>
                        <label htmlFor="reg-trx-id" className="block text-[12.5px] font-semibold text-[#1C0823]">
                          {locale === 'bn' ? 'Transaction ID (TrxID)' : 'Transaction ID (TrxID)'}
                        </label>
                        <input
                          id="reg-trx-id"
                          type="text"
                          value={form.trxId}
                          onChange={(e) => {
                            setForm((p) => ({ ...p, trxId: e.target.value.toUpperCase() }));
                            if (errors.trxId) setErrors((er) => ({ ...er, trxId: undefined }));
                          }}
                          placeholder="e.g. BK8X94M2Q1"
                          className={fieldInputClass(errors.trxId, true)}
                        />
                        {errors.trxId && (
                          <p role="alert" className="mt-1.5 font-sans text-[12.5px] font-medium leading-relaxed text-red-600">
                            {errorText('trxId')}
                          </p>
                        )}
                      </div>
                    </div>
                  </>
                )}

                <div className="flex items-start gap-2.5 text-[12.5px] text-[#4E3A59]">
                  <ShieldCheck className="h-4.5 w-4.5 text-[#0F8A5F] shrink-0 mt-0.5" strokeWidth={2} />
                  <span>
                    {locale === 'bn'
                      ? 'প্রথম কেনাকাটা কাজে না লাগলে ৭ দিনের মধ্যে refund সুবিধা আছে। TrxID একবার জমা দিলে পরিবর্তন করা যাবে না।'
                      : '7-day refund guarantee on your first purchase. Once submitted, TrxID is locked for admin verification.'}
                  </span>
                </div>
              </div>
            )}

            {/* STEP 5: Live Shop Application Receipt & Verification Tracker */}
            {step === 5 && (
              <div data-testid="register-receipt" className="animate-card-in space-y-5">
                <div className="rounded-2xl border border-[#0F8A5F]/35 bg-[#E5F6EE] p-5 text-[#0B6E4B]">
                  <div className="flex items-center gap-2.5 text-[16px] font-bold">
                    <CheckCircle2 className="h-5 w-5 shrink-0" strokeWidth={2.2} />
                    <span>
                      {locale === 'bn'
                        ? `${form.shopName}-এর আবেদন তৈরি হয়েছে!`
                        : `Application prepared for ${form.shopName}!`}
                    </span>
                  </div>
                  <p className="mt-1.5 text-[13.5px] leading-relaxed">
                    {locale === 'bn'
                      ? `আসল live site-এ এই তথ্যগুলো সরাসরি ${ROUTES.register}-এ জমা হবে এবং আমাদের টিম যাচাই করে আপনাকে জানাবে।`
                      : `On the live platform this submits directly to ${ROUTES.register} and enters our team approval queue.`}
                  </p>
                </div>

                {/* Live 5-Stage Tracker */}
                <ol className="space-y-2.5 text-[13.5px]">
                  {[
                    {
                      done: true,
                      current: false,
                      bn: `১. Pack বাছাই (${selectedPack.name})`,
                      en: `1. Pack selected (${selectedPack.name})`,
                    },
                    {
                      done: true,
                      current: false,
                      bn: `২. Account তথ্য (${form.ownerName} · ${form.phone})`,
                      en: `2. Account created (${form.ownerName} · ${form.phone})`,
                    },
                    {
                      done: false,
                      current: true,
                      bn: '৩. আমাদের টিম দোকান যাচাই করে approve করবে',
                      en: '3. Our team verifies and approves your shop',
                    },
                    {
                      done: false,
                      current: false,
                      bn: `৪. ${form.paymentMethod === 'bkash' ? 'bKash' : 'Nagad'}-এ ${formatBdt(firstTotal, 'bn')} পাঠিয়ে TrxID দেওয়া`,
                      en: `4. Send ${formatBdt(firstTotal, 'en')} via ${form.paymentMethod === 'bkash' ? 'bKash' : 'Nagad'} & submit TrxID`,
                    },
                    {
                      done: false,
                      current: false,
                      bn: '৫. Website ও Courier connect করে কাজ শুরু',
                      en: '5. Connect website & couriers to go live',
                    },
                  ].map((row) => (
                    <li
                      key={row.en}
                      className={`flex items-center gap-3 rounded-xl border px-4 py-2.5 ${
                        row.done
                          ? 'border-[#0F8A5F]/25 bg-white text-[#0B6E4B] font-semibold'
                          : row.current
                            ? 'border-[#411550]/40 bg-[#F4EEF8] text-[#1C0823] font-semibold'
                            : 'border-[#411550]/12 bg-white text-[#5B4566]'
                      }`}
                    >
                      <CheckCircle2
                        className={`h-4 w-4 shrink-0 ${
                          row.done
                            ? 'text-[#0F8A5F]'
                            : row.current
                              ? 'text-[#411550]'
                              : 'text-[#C6B3D1]'
                        }`}
                        strokeWidth={2}
                      />
                      <span>{locale === 'bn' ? row.bn : row.en}</span>
                    </li>
                  ))}
                </ol>

                <div className="flex flex-wrap items-center justify-between gap-3 pt-1">
                  <button
                    type="button"
                    onClick={onClose}
                    className="inline-flex min-h-11 items-center gap-2 rounded-xl bg-[#411550] px-5 py-2.5 text-[14px] font-semibold text-white hover:bg-[#571D6B]"
                  >
                    <span>{locale === 'bn' ? 'Page-এ ফিরে যান' : 'Return to page'}</span>
                  </button>
                  <span className="font-mono text-[12px] text-[#5B4566]">
                    Target route: {ROUTES.register}
                  </span>
                </div>
              </div>
            )}
            </div>

            {/* Pinned Bottom Action Bar: always visible (never clipped on laptops/mobile) */}
            {step === 1 && (
              <div className="flex sm:hidden shrink-0 border-t border-[#411550]/12 bg-white px-4 py-3">
                <button
                  type="button"
                  onClick={() => setStep(2)}
                  data-testid="register-step1-next-mobile"
                  className="btn-plum-sweep inline-flex min-h-11 w-full items-center justify-center gap-2 rounded-xl bg-[#411550] px-5 py-2.5 text-[14.5px] font-semibold text-white hover:bg-[#571D6B]"
                >
                  <span>{locale === 'bn' ? 'পরের ধাপ: Account তথ্য' : 'Next: Account details'}</span>
                  <ArrowRight className="h-4 w-4" strokeWidth={2} />
                </button>
              </div>
            )}

            {step === 2 && (
              <div className="flex shrink-0 items-center justify-between gap-3 border-t border-[#411550]/12 bg-white px-4 sm:px-6 py-3.5">
                <button
                  type="button"
                  onClick={() => setStep(1)}
                  data-testid="register-back-btn"
                  className="inline-flex min-h-11 items-center gap-1.5 rounded-xl border border-[#411550]/25 bg-white px-4 py-2 text-[14px] font-semibold text-[#411550] hover:bg-[#F4EEF8]"
                >
                  <ArrowLeft className="h-4 w-4" strokeWidth={2} />
                  <span>{locale === 'bn' ? 'আগের ধাপ' : 'Back'}</span>
                </button>

                <button
                  type="button"
                  onClick={handleStep2Next}
                  data-testid="register-step2-next-btn"
                  className="btn-plum-sweep inline-flex min-h-11 items-center gap-2 rounded-xl bg-[#411550] px-5 py-2.5 text-[14.5px] font-semibold text-white hover:bg-[#571D6B]"
                >
                  <span>{locale === 'bn' ? 'পরের ধাপ: দোকান সাজানো' : 'Next: Shop setup'}</span>
                  <ArrowRight className="h-4 w-4" strokeWidth={2} />
                </button>
              </div>
            )}

            {step === 3 && (
              <div className="flex shrink-0 items-center justify-between gap-3 border-t border-[#411550]/12 bg-white px-4 sm:px-6 py-3.5">
                <button
                  type="button"
                  onClick={() => setStep(2)}
                  data-testid="register-back-btn"
                  className="inline-flex min-h-11 items-center gap-1.5 rounded-xl border border-[#411550]/25 bg-white px-4 py-2 text-[14px] font-semibold text-[#411550] hover:bg-[#F4EEF8]"
                >
                  <ArrowLeft className="h-4 w-4" strokeWidth={2} />
                  <span>{locale === 'bn' ? 'আগের ধাপ' : 'Back'}</span>
                </button>

                <button
                  type="button"
                  onClick={() => setStep(4)}
                  data-testid="register-step3-next-btn"
                  className="btn-plum-sweep inline-flex min-h-11 items-center gap-2 rounded-xl bg-[#411550] px-5 py-2.5 text-[14.5px] font-semibold text-white hover:bg-[#571D6B]"
                >
                  <span>{locale === 'bn' ? 'পরের ধাপ: পেমেন্ট' : 'Next: Payment'}</span>
                  <ArrowRight className="h-4 w-4" strokeWidth={2} />
                </button>
              </div>
            )}

            {step === 4 && (
              <div className="flex shrink-0 items-center justify-between gap-3 border-t border-[#411550]/12 bg-white px-4 sm:px-6 py-3.5">
                <button
                  type="button"
                  onClick={() => setStep(3)}
                  data-testid="register-back-btn"
                  className="inline-flex min-h-11 items-center gap-1.5 rounded-xl border border-[#411550]/25 bg-white px-4 py-2 text-[14px] font-semibold text-[#411550] hover:bg-[#F4EEF8]"
                >
                  <ArrowLeft className="h-4 w-4" strokeWidth={2} />
                  <span>{locale === 'bn' ? 'আগের ধাপ' : 'Back'}</span>
                </button>

                <button
                  type="button"
                  onClick={submitRegistration}
                  disabled={processing}
                  data-testid="register-submit-btn"
                  className="btn-plum-sweep inline-flex min-h-11 items-center gap-2 rounded-xl bg-[#0F8A5F] px-5 sm:px-6 py-2.5 text-[14px] sm:text-[14.5px] font-semibold text-white hover:bg-[#0B6E4B] disabled:opacity-60"
                >
                  <CheckCircle2 className="h-4.5 w-4.5 shrink-0" strokeWidth={2} />
                  <span>
                    {processing
                      ? locale === 'bn'
                        ? 'জমা হচ্ছে...'
                        : 'Submitting...'
                      : locale === 'bn'
                        ? 'দোকান খোলার আবেদন জমা দিন'
                        : 'Submit shop application'}
                  </span>
                </button>
              </div>
            )}
          </div>

          {/* Right Live Engraved "Shop Activation Passport" (Desktop split-screen, & Step 5 footer on mobile) */}
          <div
            className={`${
              step === 5 ? 'flex' : 'hidden lg:flex'
            } lg:col-span-5 min-h-0 lg:overflow-y-auto bg-[#1C0823] p-5 sm:p-6 text-white flex-col justify-between border-t lg:border-t-0 lg:border-l border-white/10`}
          >
            <div>
              <div className="flex items-center justify-between text-[11px] font-mono text-[#C9A6DF]">
                <span>SCALENOW BD · SHOP PASSPORT</span>
                <span className="inline-flex items-center gap-1.5 text-[#8CE2BF]">
                  <Lock className="h-3.5 w-3.5" strokeWidth={2} />
                  <span>{step === 5 ? 'READY' : 'DRAFT'}</span>
                </span>
              </div>

              {/* Live Readiness Meter */}
              <div className="mt-3.5">
                <div className="flex items-center justify-between text-[11px] text-white/65">
                  <span>{locale === 'bn' ? 'দোকান প্রস্তুতি' : 'Shop readiness'}</span>
                  <span className="font-mono font-semibold text-[#8CE2BF] tabular-nums">
                    {locale === 'bn' ? `${toBengaliDigits(readinessPercent)}%` : `${readinessPercent}%`}
                  </span>
                </div>
                <div className="mt-1.5 h-1.5 w-full overflow-hidden rounded-full bg-white/12">
                  <div
                    className="h-full rounded-full bg-[#0F8A5F] transition-all duration-300"
                    style={{ width: `${readinessPercent}%` }}
                  />
                </div>
              </div>

              {/* Engraved Shop Name Plate */}
              <div className="mt-4 rounded-xl border border-white/16 bg-[#290D34] p-4 shadow-[inset_0_1px_0_rgba(255,255,255,0.08)]">
                <div className="flex items-center justify-between gap-2 text-[10.5px] font-mono text-[#C9A6DF]">
                  <span>{locale === 'bn' ? 'দোকানের নাম' : 'SHOP IDENTITY'}</span>
                  <span className="text-[#8CE2BF]">
                    {form.websiteMode === 'has_website' ? 'WooCommerce' : 'Storefront'}
                  </span>
                </div>
                <div className="mt-1.5 text-[21px] font-bold text-white truncate">
                  {form.shopName.trim() || (locale === 'bn' ? 'আপনার দোকান' : 'Your Shop Name')}
                </div>
                <div className="mt-1 text-[12px] text-[#8CE2BF] truncate">
                  {customWooUrl
                    ? customWooUrl
                    : form.websiteMode === 'has_website'
                      ? locale === 'bn'
                        ? 'WooCommerce ১ ক্লিক সংযোগের জন্য প্রস্তুত'
                        : 'Ready for 1-click WooCommerce connect'
                      : locale === 'bn'
                        ? 'নিজের Storefront চালু করার জন্য প্রস্তুত'
                        : 'Ready to launch your own Storefront'}
                </div>
              </div>

              {/* Live Passport Details */}
              <div className="mt-4 space-y-2.5 text-[13px]">
                <div className="flex items-center justify-between border-b border-white/10 pb-2">
                  <span className="text-white/65">{locale === 'bn' ? 'মালিক' : 'Owner'}</span>
                  <span className="font-medium truncate max-w-[190px]">
                    {form.ownerName.trim() || (locale === 'bn' ? 'লিখুন...' : 'Pending...')}
                  </span>
                </div>

                <div className="flex items-center justify-between border-b border-white/10 pb-2">
                  <span className="text-white/65">{locale === 'bn' ? 'বাছাই Pack' : 'Pack'}</span>
                  <span className="font-semibold text-[#8CE2BF]">{selectedPack.name}</span>
                </div>

                <div className="flex items-center justify-between border-b border-white/10 pb-2">
                  <span className="text-white/65">{locale === 'bn' ? 'Point ও মেয়াদ' : 'Points & Validity'}</span>
                  <span className="font-mono tabular-nums">
                    {formatNumber(selectedPack.points, locale)} · {selectedPack.validityLabel[locale]}
                  </span>
                </div>

                <div className="flex items-center justify-between border-b border-white/10 pb-2">
                  <span className="text-white/65">Call Center</span>
                  <span className="inline-flex items-center gap-1 font-medium">
                    <PhoneCall className="h-3.5 w-3.5 text-[#8CE2BF]" strokeWidth={2} />
                    {selectedPack.hasCallCenter
                      ? locale === 'bn'
                        ? 'আছে'
                        : 'Included'
                      : locale === 'bn'
                        ? 'নাই'
                        : 'Not included'}
                  </span>
                </div>

                <div className="border-b border-white/10 pb-2.5">
                  <div className="flex items-center justify-between text-white/65">
                    <span>Courier</span>
                    <Truck className="h-3.5 w-3.5 text-[#C9A6DF]" strokeWidth={2} />
                  </div>
                  <div className="mt-1.5 flex flex-wrap gap-1.5">
                    {form.couriers.map((c) => (
                      <span
                        key={c}
                        className="rounded-md border border-white/15 bg-white/8 px-2 py-0.5 text-[11.5px] font-medium text-white"
                      >
                        {c}
                      </span>
                    ))}
                  </div>
                </div>

                <div className="flex items-center justify-between border-b border-white/10 pb-2">
                  <span className="text-white/65">{locale === 'bn' ? 'পেমেন্ট মাধ্যম' : 'Payment'}</span>
                  <span className="font-semibold text-white">
                    {activePaymentLabel}
                    {form.trxId.trim() ? (
                      <>
                        {' · '}
                        <span className="font-mono text-[#8CE2BF]">{form.trxId.trim()}</span>
                      </>
                    ) : null}
                  </span>
                </div>

                <div className="flex items-center justify-between pt-1">
                  <span className="text-white/85 font-medium">
                    {effectiveOnboardingFee > 0
                      ? locale === 'bn'
                        ? 'মোট (Onboarding সহ)'
                        : 'Total (incl. Onboarding)'
                      : locale === 'bn'
                        ? 'মোট পরিশোধযোগ্য'
                        : 'Total payable'}
                  </span>
                  <span className="font-mono text-[18px] font-bold text-[#8CE2BF] tabular-nums">
                    {formatBdt(firstTotal, locale)}
                  </span>
                </div>
              </div>
            </div>

            <div className="mt-5 border-t border-white/12 pt-3.5 text-[11.5px] leading-relaxed text-[#DFC8EC]">
              {locale === 'bn'
                ? 'আপনার courier data ও customer তালিকা সবসময় ব্যক্তিগত থাকবে, অন্য কারো সাথে শেয়ার হয় না।'
                : 'Your courier data and buyer list always stay private, never shared with any other seller.'}
            </div>
          </div>
        </div>
      </div>
    </div>
  );
}
