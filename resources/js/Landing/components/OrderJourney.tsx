import { useEffect, useRef, useState } from 'react';
import {
  CheckCircle2,
  PackageCheck,
  PhoneCall,
  Printer,
  ShieldCheck,
  Store,
  Truck,
  Wallet,
} from 'lucide-react';
import type { Locale } from '../data/scalenowData';
import {
  ORDER_JOURNEY_STEPS,
  computeOrderSettlement,
  type JourneyStepId,
} from '../utils/journeyAndStages';
import { formatBdt, toBengaliDigits } from '../utils/pricing';

interface OrderJourneyProps {
  locale: Locale;
}

const BARCODE_WIDTHS = [2, 1, 3, 1, 2, 2, 1, 3, 1, 1, 2, 3, 1, 2, 1, 3, 2, 1, 2, 1, 3, 1, 2, 2];

export function OrderJourney({ locale }: OrderJourneyProps) {
  const [activeStep, setActiveStep] = useState<JourneyStepId>('arrived');
  const stepRefs = useRef<Partial<Record<JourneyStepId, HTMLDivElement | null>>>({});

  // Scroll-driven scrollytelling observer on desktop
  useEffect(() => {
    if (typeof window === 'undefined' || typeof IntersectionObserver === 'undefined') {
      return;
    }

    const observer = new IntersectionObserver(
      (entries) => {
        // Only auto-drive from scroll on desktop lg+ where sticky split is active
        if (window.innerWidth < 1024) return;
        const visible = entries
          .filter((entry) => entry.isIntersecting)
          .sort((a, b) => b.intersectionRatio - a.intersectionRatio);
        if (visible.length > 0) {
          const stepId = visible[0].target.getAttribute('data-journey-step') as JourneyStepId | null;
          if (stepId) {
            setActiveStep(stepId);
          }
        }
      },
      {
        rootMargin: '-30% 0px -42% 0px',
        threshold: [0.25, 0.5, 0.75],
      },
    );

    ORDER_JOURNEY_STEPS.forEach((step) => {
      const node = stepRefs.current[step.id];
      if (node) observer.observe(node);
    });

    return () => observer.disconnect();
  }, []);

  const activeIndex = ORDER_JOURNEY_STEPS.findIndex((s) => s.id === activeStep);
  const currentStepObj = ORDER_JOURNEY_STEPS[activeIndex] ?? ORDER_JOURNEY_STEPS[0];
  const settlement = computeOrderSettlement(1650, 950, 70);

  const renderMorphingCanvas = () => {
    switch (activeStep) {
      case 'arrived':
        return (
          <div key="arrived" className="animate-card-in space-y-5">
            <div className="grid grid-cols-3 gap-2 text-center text-[11.5px]">
              {['Facebook Page', 'Storefront', 'WooCommerce'].map((src, i) => (
                <div
                  key={src}
                  className={`rounded-lg border px-2 py-2 font-medium ${
                    i === 0
                      ? 'border-[#8CE2BF]/50 bg-[#0F8A5F]/18 text-white'
                      : 'border-white/12 bg-white/5 text-white/65'
                  }`}
                >
                  {src}
                </div>
              ))}
            </div>

            {/* Convergence SVG connector */}
            <svg viewBox="0 0 360 44" className="w-full h-10" aria-hidden="true">
              <path
                d="M60 0 V18 C60 28 180 18 180 34 M180 0 V34 M300 0 V18 C300 28 180 18 180 34"
                fill="none"
                stroke="#C9A6DF"
                strokeOpacity="0.45"
                strokeWidth="1.5"
              />
              <circle cx="180" cy="36" r="4.5" fill="#8CE2BF" />
            </svg>

            <div className="rounded-xl bg-white p-4 sm:p-5 text-[#1C0823]">
              <div className="flex items-center justify-between gap-2 border-b border-[#EFE8F4] pb-3">
                <div className="flex items-center gap-2">
                  <Store className="h-4 w-4 text-[#411550]" strokeWidth={2} />
                  <span className="font-mono text-[13px] font-bold text-[#411550]">#SN-5104</span>
                </div>
                <span className="text-[12px] font-semibold text-[#3B2545]">Pending · Facebook Page</span>
              </div>
              <div className="mt-3.5 grid grid-cols-2 gap-3 text-[13px]">
                <div>
                  <div className="text-[11.5px] text-[#6B5478]">
                    {locale === 'bn' ? 'Customer' : 'Customer'}
                  </div>
                  <div className="font-semibold">
                    {locale === 'bn' ? 'নাহিদুল ইসলাম' : 'Nahidul Islam'}
                  </div>
                  <div className="text-[12px] text-[#5B4566]">
                    {locale === 'bn' ? 'মিরপুর ৬, ঢাকা' : 'Mirpur 6, Dhaka'}
                  </div>
                </div>
                <div className="text-right">
                  <div className="text-[11.5px] text-[#6B5478]">
                    {locale === 'bn' ? 'পণ্য ও COD' : 'Item & COD'}
                  </div>
                  <div className="font-semibold">Cotton Panjabi · L</div>
                  <div className="font-mono text-[15px] font-bold text-[#411550] tabular-nums">
                    {formatBdt(1650, locale)}
                  </div>
                </div>
              </div>
            </div>
          </div>
        );

      case 'success_rate':
        return (
          <div key="success_rate" className="animate-card-in space-y-5">
            <div className="flex flex-col sm:flex-row items-center gap-6 rounded-xl bg-white p-5 text-[#1C0823]">
              {/* Crisp SVG Radial Gauge */}
              <div className="relative flex h-32 w-32 items-center justify-center shrink-0">
                <svg viewBox="0 0 120 120" className="h-full w-full -rotate-90" aria-hidden="true">
                  <circle
                    cx="60"
                    cy="60"
                    r="50"
                    fill="none"
                    stroke="#EFE7F4"
                    strokeWidth="9"
                  />
                  <circle
                    cx="60"
                    cy="60"
                    r="50"
                    fill="none"
                    stroke="#0F8A5F"
                    strokeWidth="9"
                    strokeLinecap="round"
                    strokeDasharray={314}
                    strokeDashoffset={314 * (1 - 0.91)}
                  />
                </svg>
                <div className="absolute text-center">
                  <div className="font-mono text-[24px] font-bold text-[#0B6E4B] tabular-nums leading-none">
                    {locale === 'bn' ? '৯১%' : '91%'}
                  </div>
                  <div className="mt-1 font-mono text-[11px] text-[#5B4566] tabular-nums">
                    {locale === 'bn' ? '১০/১১' : '10/11'}
                  </div>
                </div>
              </div>

              <div className="flex-1 min-w-0">
                <div className="flex items-center gap-2 text-[#0B6E4B]">
                  <ShieldCheck className="h-4.5 w-4.5 shrink-0" strokeWidth={2} />
                  <span className="text-[14px] font-bold">
                    {locale === 'bn' ? 'বিশ্বস্ত ক্রেতা, ভালো Success Rate' : 'Reliable buyer, high success rate'}
                  </span>
                </div>
                <p className="mt-2 text-[13px] leading-relaxed text-[#4E3A59]">
                  {locale === 'bn'
                    ? 'আগের ১১টি parcel-এর মধ্যে ১০টি নিয়েছেন, ১টি ফেরত গেছে। ভালো rate হওয়ায় auto Ready to Ship চালু করা যায়।'
                    : 'Accepted 10 of 11 previous parcels in your courier history. Eligible for auto Ready to Ship.'}
                </p>

                {/* 11-parcel tick strip */}
                <div className="mt-3 flex items-center gap-1.5" aria-hidden="true">
                  {Array.from({ length: 11 }).map((_, idx) => (
                    <span
                      key={idx}
                      className={`h-2.5 flex-1 rounded-sm ${
                        idx === 7 ? 'bg-[#411550]/35' : 'bg-[#0F8A5F]'
                      }`}
                    />
                  ))}
                </div>
              </div>
            </div>

            <div className="rounded-xl border border-white/12 bg-[#2A0D35] px-4 py-3 text-[12.5px] text-[#DFC8EC]">
              {locale === 'bn'
                ? 'সততা: এই হিসাব শুধুই আপনার নিজের courier account-এর, কোনো seller-এর সাথে data শেয়ার হয় না।'
                : 'Honest privacy: derived strictly from your own courier account, never shared across sellers.'}
            </div>
          </div>
        );

      case 'call_confirmed':
        return (
          <div key="call_confirmed" className="animate-card-in space-y-4">
            <div className="rounded-xl border border-[#8CE2BF]/45 bg-[#2A0D35] p-5 text-white">
              <div className="flex items-center justify-between gap-2">
                <div className="flex items-center gap-2.5">
                  <div className="flex h-9 w-9 items-center justify-center rounded-lg bg-[#0F8A5F] text-white">
                    <PhoneCall className="h-4.5 w-4.5" strokeWidth={2} />
                  </div>
                  <div>
                    <div className="text-[14px] font-semibold">
                      {locale === 'bn' ? 'Auto Call সম্পন্ন · #SN-5104' : 'Auto-call completed · #SN-5104'}
                    </div>
                    <div className="text-[12px] text-[#DFC8EC]">
                      {locale === 'bn' ? 'নাহিদুল ইসলাম · ০১৭১১-XXXXXX' : 'Nahidul Islam · 01711-XXXXXX'}
                    </div>
                  </div>
                </div>
                <span className="font-mono text-[14px] font-semibold text-[#8CE2BF] tabular-nums">
                  {locale === 'bn' ? '০০:১২' : '00:12'}
                </span>
              </div>

              <div className="mt-4 grid grid-cols-2 gap-3">
                <div className="rounded-lg border border-[#8CE2BF]/55 bg-[#0F8A5F]/20 p-3">
                  <div className="font-mono text-[11px] text-[#8CE2BF]">KEY PRESSED</div>
                  <div className="mt-1 flex items-center gap-1.5 text-[15px] font-bold text-white">
                    <CheckCircle2 className="h-4 w-4 text-[#8CE2BF]" strokeWidth={2} />
                    <span>{locale === 'bn' ? '1 · Confirm' : '1 · Confirmed'}</span>
                  </div>
                </div>
                <div className="rounded-lg border border-white/12 bg-white/5 p-3">
                  <div className="font-mono text-[11px] text-[#C9A6DF]">NEW STATUS</div>
                  <div className="mt-1 text-[15px] font-bold text-[#8CE2BF]">Ready to Ship</div>
                </div>
              </div>
            </div>

            <div className="flex items-center justify-between rounded-xl bg-white px-4 py-3 text-[12.5px] text-[#4E3A59]">
              <span>{locale === 'bn' ? 'Call recording ও log স্বয়ংক্রিয়ভাবে সংরক্ষিত' : 'Call recording & log saved automatically'}</span>
              <span className="font-mono font-semibold text-[#411550]">MP3 · LOG</span>
            </div>
          </div>
        );

      case 'courier_booked':
        return (
          <div key="courier_booked" className="animate-card-in">
            {/* Authentic Bangladeshi Thermal Shipping Sticker Mockup (100x150mm proportion) */}
            <div className="mx-auto max-w-[400px] rounded-xl bg-white p-5 text-[#1C0823] border-2 border-dashed border-[#411550]/35 shadow-sm">
              <div className="flex items-center justify-between border-b-2 border-[#1C0823] pb-2.5">
                <div>
                  <div className="font-mono text-[11px] font-semibold uppercase tracking-wider text-[#5B4566]">
                    PATHAO COURIER · COD
                  </div>
                  <div className="text-[16px] font-bold text-[#1C0823]">Scalenow Bd</div>
                </div>
                <div className="text-right">
                  <div className="font-mono text-[11px] text-[#5B4566]">INVOICE</div>
                  <div className="font-mono text-[14px] font-bold text-[#411550]">#SN-5104</div>
                </div>
              </div>

              <div className="mt-3 grid grid-cols-[1fr_auto] gap-3 border-b border-[#E5D7EE] pb-3 text-[12.5px]">
                <div>
                  <div className="font-semibold text-[#1C0823]">
                    {locale === 'bn' ? 'নাহিদুল ইসলাম' : 'Nahidul Islam'}
                  </div>
                  <div className="text-[#4E3A59]">
                    {locale === 'bn'
                      ? 'রোড ৪, ব্লক সি, মিরপুর ৬, ঢাকা'
                      : 'Road 4, Block C, Mirpur 6, Dhaka'}
                  </div>
                  <div className="mt-1 text-[11.5px] text-[#6B5478]">
                    Cotton Panjabi · Size L (1 pc)
                  </div>
                </div>
                <div className="rounded-lg bg-[#1C0823] px-3 py-2 text-right text-white self-start">
                  <div className="font-mono text-[10px] text-[#C9A6DF]">COLLECT COD</div>
                  <div className="font-mono text-[16px] font-bold tabular-nums">
                    {formatBdt(1650, locale)}
                  </div>
                </div>
              </div>

              {/* Real Geometric Vector Barcode */}
              <div className="mt-3 flex flex-col items-center">
                <div className="flex h-11 w-full items-stretch justify-center gap-[2px]" aria-hidden="true">
                  {BARCODE_WIDTHS.map((w, idx) => (
                    <span
                      key={idx}
                      className="bg-[#1C0823]"
                      style={{ width: `${w * 2.4}px` }}
                    />
                  ))}
                </div>
                <div className="mt-1.5 flex w-full items-center justify-between font-mono text-[11px] text-[#4E3A59]">
                  <span>SN5104-DHK-MP6</span>
                  <span className="inline-flex items-center gap-1 font-semibold text-[#411550]">
                    <Printer className="h-3.5 w-3.5" strokeWidth={2} />
                    {locale === 'bn' ? 'Sticker Ready' : 'Sticker Ready'}
                  </span>
                </div>
              </div>
            </div>
          </div>
        );

      case 'delivered':
        return (
          <div key="delivered" className="animate-card-in space-y-4">
            <div className="rounded-xl bg-white p-5 text-[#1C0823]">
              <div className="flex items-center justify-between border-b border-[#EFE8F4] pb-3">
                <div className="flex items-center gap-2 text-[#0B6E4B]">
                  <PackageCheck className="h-5 w-5" strokeWidth={2} />
                  <span className="text-[15px] font-bold">
                    {locale === 'bn' ? 'Delivered · স্বয়ংক্রিয় আপডেট' : 'Delivered · Auto-synced'}
                  </span>
                </div>
                <span className="font-mono text-[12px] text-[#5B4566]">Pathao</span>
              </div>

              <ol className="mt-4 space-y-3 text-[13px]">
                {[
                  {
                    t: locale === 'bn' ? 'Parcel বুক করা হয়েছে' : 'Parcel booked from dashboard',
                    time: '11:20 AM',
                  },
                  {
                    t: locale === 'bn' ? 'Rider পিকআপ সম্পন্ন' : 'Picked up by courier rider',
                    time: '04:05 PM',
                  },
                  {
                    t: locale === 'bn' ? 'Customer-এর হাতে ডেলিভারি ও ৳১,৬৫০ সংগ্রহ' : 'Delivered to buyer · ৳1,650 COD collected',
                    time: 'Next day · 02:18 PM',
                  },
                ].map((ev) => (
                  <li key={ev.time} className="flex items-center justify-between gap-3">
                    <span className="inline-flex items-center gap-2.5 text-[#1C0823] font-medium">
                      <CheckCircle2 className="h-4 w-4 text-[#0F8A5F] shrink-0" strokeWidth={2} />
                      <span>{ev.t}</span>
                    </span>
                    <span className="font-mono text-[11.5px] text-[#6B5478] whitespace-nowrap">
                      {ev.time}
                    </span>
                  </li>
                ))}
              </ol>
            </div>
          </div>
        );

      case 'settled':
        return (
          <div key="settled" className="animate-card-in">
            <div className="rounded-xl bg-white p-5 text-[#1C0823]">
              <div className="flex items-center justify-between border-b border-[#EFE8F4] pb-3">
                <div className="flex items-center gap-2">
                  <Wallet className="h-4.5 w-4.5 text-[#411550]" strokeWidth={2} />
                  <span className="text-[14.5px] font-bold">
                    {locale === 'bn' ? 'Order #SN-5104 · লাভ-ক্ষতি হিসাব' : 'Order #SN-5104 · Profit Breakdown'}
                  </span>
                </div>
                <span className="font-mono text-[12px] font-semibold text-[#0B6E4B]">SETTLED</span>
              </div>

              <div className="mt-4 space-y-2.5 text-[13.5px]">
                <div className="flex items-center justify-between">
                  <span className="text-[#4E3A59]">
                    {locale === 'bn' ? 'COD সংগ্রহ (Courier থেকে)' : 'COD collected (via courier)'}
                  </span>
                  <span className="font-mono font-semibold tabular-nums">
                    {formatBdt(settlement.codCollected, locale)}
                  </span>
                </div>
                <div className="flex items-center justify-between">
                  <span className="text-[#4E3A59]">
                    {locale === 'bn' ? 'পণ্যের কেনা খরচ' : 'Product purchase cost'}
                  </span>
                  <span className="font-mono text-[#5B4566] tabular-nums">
                    -{formatBdt(settlement.productCost, locale)}
                  </span>
                </div>
                <div className="flex items-center justify-between">
                  <span className="text-[#4E3A59]">
                    {locale === 'bn' ? 'Courier ডেলিভারি চার্জ' : 'Courier delivery fee'}
                  </span>
                  <span className="font-mono text-[#5B4566] tabular-nums">
                    -{formatBdt(settlement.courierCharge, locale)}
                  </span>
                </div>

                <div className="mt-3 flex items-center justify-between border-t-2 border-[#411550]/15 pt-3">
                  <span className="text-[15px] font-bold text-[#1C0823]">
                    {locale === 'bn' ? 'এই order-এ নিট লাভ' : 'Net profit on this order'}
                  </span>
                  <span className="font-mono text-[22px] font-bold text-[#0B6E4B] tabular-nums">
                    +{formatBdt(settlement.netProfit, locale)}
                  </span>
                </div>
              </div>
            </div>
          </div>
        );
    }
  };

  return (
    <section
      id="how-it-works"
      aria-labelledby="order-journey-heading"
      className="relative bg-[#FAF7FC] py-16 sm:py-22 lg:py-28 border-t border-[#411550]/10"
    >
      <div className="mx-auto max-w-[1360px] px-4 sm:px-6 lg:px-8">
        {/* Section Heading */}
        <div className="max-w-3xl">
          <div className="flex items-center gap-3 text-[13px] font-medium text-[#5A3F68]">
            <span>
              {locale === 'bn'
                ? 'শুরু থেকে শেষ: একটি বাস্তব COD order-এর ৬ ধাপ'
                : 'Start to finish: 6 stages of one live COD order'}
            </span>
          </div>
          <h2
            id="order-journey-heading"
            className="mt-4 text-[1.95rem] sm:text-[2.6rem] lg:text-[3.1rem] font-bold leading-[1.12] tracking-[-0.025em] text-[#1C0823]"
          >
            {locale === 'bn'
              ? 'Order ঢোকা থেকে লাভের খাতায় বসা, পুরো পথটা একটানা দেখুন'
              : 'From incoming order to settled profit, follow the entire line'}
          </h2>
        </div>

        {/* Desktop True Sticky Scrollytelling Split */}
        <div className="mt-12 hidden lg:grid lg:grid-cols-12 gap-12 items-start">
          {/* Left Narrative Scroll Column (5 cols) */}
          <div className="lg:col-span-5 relative">
            {/* Continuous Architectural Spine */}
            <div
              aria-hidden="true"
              className="absolute left-[15px] top-6 bottom-6 w-[1.5px] bg-[#411550]/15"
            />

            <div className="space-y-6">
              {ORDER_JOURNEY_STEPS.map((step, idx) => {
                const isActive = step.id === activeStep;
                const isPast = idx < activeIndex;
                return (
                  <div
                    key={step.id}
                    ref={(el) => {
                      stepRefs.current[step.id] = el;
                    }}
                    data-journey-step={step.id}
                    className="relative pl-12 py-12"
                  >
                    {/* Spine Node */}
                    <button
                      type="button"
                      onClick={() => setActiveStep(step.id)}
                      aria-label={step.stageTag[locale]}
                      className={`absolute left-0 top-12 flex h-8 w-8 items-center justify-center rounded-full border font-mono text-[11px] font-bold transition-colors ${
                        isActive
                          ? 'border-[#411550] bg-[#411550] text-white'
                          : isPast
                            ? 'border-[#0F8A5F] bg-[#0F8A5F] text-white'
                            : 'border-[#411550]/25 bg-white text-[#411550]'
                      }`}
                    >
                      {step.index}
                    </button>

                    <button
                      type="button"
                      onClick={() => setActiveStep(step.id)}
                      className={`w-full text-left rounded-2xl border p-6 transition-[border-color,background-color,opacity] duration-300 focus-visible:outline-2 focus-visible:outline-[#411550] ${
                        isActive
                          ? 'border-[#411550]/35 bg-white opacity-100 shadow-[0_18px_40px_-24px_rgba(65,21,80,0.35)]'
                          : 'border-transparent bg-transparent opacity-55 hover:opacity-85'
                      }`}
                    >
                      <div className="text-[12.5px] font-semibold text-[#411550]">
                        {step.stageTag[locale]}
                      </div>
                      <h3 className="mt-2 text-[1.45rem] font-bold leading-snug text-[#1C0823]">
                        {step.title[locale]}
                      </h3>
                      <p className="mt-2.5 text-[15px] leading-relaxed text-[#4E3A59]">
                        {step.body[locale]}
                      </p>
                    </button>
                  </div>
                );
              })}
            </div>
          </div>

          {/* Right Sticky Morphing Stage (7 cols) */}
          <div className="lg:col-span-7 sticky top-24">
            <div
              data-testid="order-journey-stage"
              data-active-step={activeStep}
              className="rounded-2xl bg-[#1C0823] p-6 xl:p-7 text-white shadow-[0_32px_80px_-28px_rgba(28,8,35,0.55)] border border-[#411550]/45"
            >
              {/* Persistent 6-Node Order Pipeline Header */}
              <div className="flex items-center justify-between gap-3 border-b border-white/12 pb-4">
                <div className="flex items-center gap-2.5">
                  <Truck className="h-4.5 w-4.5 text-[#8CE2BF]" strokeWidth={2} />
                  <span className="font-mono text-[13px] font-semibold tracking-tight">
                    Order #SN-5104
                  </span>
                  <span aria-hidden="true" className="text-white/30">
                    ·
                  </span>
                  <span className="text-[12.5px] text-[#DFC8EC]">
                    {currentStepObj.statusBadge}
                  </span>
                </div>
                <span className="font-mono text-[12px] text-[#C9A6DF] tabular-nums">
                  {locale === 'bn'
                    ? `ধাপ ${toBengaliDigits(activeIndex + 1)}/৬`
                    : `Step ${activeIndex + 1}/6`}
                </span>
              </div>

              {/* Clickable 6-step pipeline strip inside the stage */}
              <div className="mt-4 grid grid-cols-6 gap-1.5">
                {ORDER_JOURNEY_STEPS.map((step, idx) => {
                  const isCurrent = step.id === activeStep;
                  const isDone = idx < activeIndex;
                  return (
                    <button
                      key={step.id}
                      type="button"
                      onClick={() => setActiveStep(step.id)}
                      className={`rounded-lg px-2 py-2 text-left transition-colors focus-visible:outline-2 focus-visible:outline-white ${
                        isCurrent
                          ? 'bg-[#411550] text-white border border-[#C9A6DF]/45'
                          : isDone
                            ? 'bg-[#0F8A5F]/20 text-[#8CE2BF] border border-[#8CE2BF]/25'
                            : 'bg-white/6 text-white/55 border border-transparent hover:bg-white/10'
                      }`}
                    >
                      <div className="font-mono text-[10.5px] tabular-nums">{step.index}</div>
                      <div className="mt-0.5 text-[11px] font-semibold truncate">
                        {step.statusBadge}
                      </div>
                    </button>
                  );
                })}
              </div>

              {/* Morphing Live Instrument Surface */}
              <div className="mt-6 min-h-[300px] flex flex-col justify-center">
                {renderMorphingCanvas()}
              </div>
            </div>
          </div>
        </div>

        {/* Mobile Clean Vertical Stack (Zero sticky trap!) */}
        <div className="mt-8 lg:hidden">
          <div className="grid grid-cols-3 gap-1.5">
            {ORDER_JOURNEY_STEPS.map((step) => {
              const isSelected = step.id === activeStep;
              return (
                <button
                  key={step.id}
                  type="button"
                  onClick={() => setActiveStep(step.id)}
                  className={`min-h-11 rounded-xl border px-2.5 py-2 text-left transition-colors ${
                    isSelected
                      ? 'border-[#411550] bg-[#411550] text-white'
                      : 'border-[#411550]/15 bg-white text-[#1C0823]'
                  }`}
                >
                  <div
                    className={`font-mono text-[10.5px] tabular-nums ${
                      isSelected ? 'text-[#DFC8EC]' : 'text-[#6B5478]'
                    }`}
                  >
                    {step.index}
                  </div>
                  <div className="text-[12px] font-semibold truncate">{step.statusBadge}</div>
                </button>
              );
            })}
          </div>

          <div className="mt-4 rounded-2xl border border-[#411550]/15 bg-white p-5">
            <div className="text-[12px] font-semibold text-[#411550]">
              {currentStepObj.stageTag[locale]}
            </div>
            <h3 className="mt-1.5 text-[1.3rem] font-bold leading-snug text-[#1C0823]">
              {currentStepObj.title[locale]}
            </h3>
            <p className="mt-2 text-[14.5px] leading-relaxed text-[#4E3A59]">
              {currentStepObj.body[locale]}
            </p>
          </div>

          <div className="mt-3 rounded-2xl bg-[#1C0823] p-4 text-white">
            {renderMorphingCanvas()}
          </div>
        </div>
      </div>
    </section>
  );
}
