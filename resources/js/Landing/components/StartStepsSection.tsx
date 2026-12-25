import { useState } from 'react';
import {
  ArrowRight,
  CheckCircle2,
  Package,
  ShieldCheck,
  Smartphone,
  Store,
  UserPlus,
} from 'lucide-react';
import {
  ONBOARDING_FEE_BDT,
  PACKAGES,
  REGISTER_STEPS,
  ROUTES,
  type Locale,
} from '../data/scalenowData';
import { formatBdt, formatNumber, toBengaliDigits } from '../utils/pricing';
import { computeFirstPaymentTotal } from '../utils/registerFlow';

interface StartStepsSectionProps {
  locale: Locale;
  selectedPackId: string;
  onOpenRegister: (packId?: string) => void;
}

const STEP_ICONS = [Package, UserPlus, ShieldCheck, Smartphone, Store] as const;

export function StartStepsSection({
  locale,
  selectedPackId,
  onOpenRegister,
}: StartStepsSectionProps) {
  const [activeStep, setActiveStep] = useState(1);
  const currentPack =
    PACKAGES.find((p) => p.id === selectedPackId) ?? PACKAGES[2] ?? PACKAGES[0];
  const firstTotal = computeFirstPaymentTotal(currentPack?.priceBdt ?? 0, ONBOARDING_FEE_BDT);

  return (
    <section
      id="start-steps"
      aria-labelledby="start-steps-heading"
      className="relative bg-[#FAF7FC] py-16 sm:py-22 lg:py-28 border-t border-[#411550]/10"
    >
      <div className="mx-auto max-w-[1360px] px-4 sm:px-6 lg:px-8">
        <div className="grid grid-cols-1 lg:grid-cols-12 items-end gap-8 pb-10">
          <div className="lg:col-span-7">
            <div className="flex items-center gap-3 text-[13px] font-medium text-[#5A3F68]">
              <span>
                {locale === 'bn'
                  ? 'ভয় পাওয়ার কিছু নেই, ৫টি পরিষ্কার ধাপ'
                  : 'Zero guesswork, 5 transparent steps to go live'}
              </span>
            </div>
            <h2
              id="start-steps-heading"
              className="mt-4 text-[1.95rem] sm:text-[2.6rem] lg:text-[3rem] font-bold leading-[1.12] tracking-[-0.025em] text-[#1C0823]"
            >
              {locale === 'bn'
                ? 'কিভাবে শুরু করবেন: আগে দেখুন, approve হলে তারপর টাকা'
                : 'How you get started: verified first, pay via bKash or Nagad after'}
            </h2>
          </div>

          <div className="lg:col-span-5">
            <p className="text-[15px] leading-relaxed text-[#4E3A59]">
              {locale === 'bn'
                ? 'Account খুললেই কার্ড চায় না বা টাকা কেটে নেয় না। আমাদের টিম আসল দোকান যাচাই করে approve করার পর bKash বা Nagad-এ পরিশোধ করবেন।'
                : 'No card required on sign-up. Our team verifies real shops first, and points activate once you send your bKash or Nagad TrxID.'}
            </p>
          </div>
        </div>

        <div className="grid grid-cols-1 lg:grid-cols-12 gap-8 items-start">
          {/* Left Interactive 5-Step Journey (7 cols) */}
          <div className="lg:col-span-7 space-y-2.5">
            {REGISTER_STEPS.map((item, idx) => {
              const Icon = STEP_ICONS[idx] ?? CheckCircle2;
              const isSelected = activeStep === item.step;
              return (
                <button
                  key={item.step}
                  type="button"
                  onClick={() => setActiveStep(item.step)}
                  aria-expanded={isSelected}
                  className={`w-full text-left rounded-2xl border p-4 sm:p-5 transition-all duration-200 focus-visible:outline-2 focus-visible:outline-[#411550] ${
                    isSelected
                      ? 'border-[#411550] bg-white shadow-[0_18px_40px_-26px_rgba(65,21,80,0.45)]'
                      : 'border-[#411550]/14 bg-white/70 hover:bg-white hover:border-[#411550]/35'
                  }`}
                >
                  <div className="flex items-start gap-4">
                    <div
                      className={`flex h-10 w-10 items-center justify-center rounded-xl shrink-0 transition-colors ${
                        isSelected
                          ? 'bg-[#411550] text-white'
                          : 'bg-[#F4EEF8] text-[#411550]'
                      }`}
                    >
                      <Icon className="h-5 w-5" strokeWidth={1.9} />
                    </div>

                    <div className="flex-1 min-w-0">
                      <div className="flex items-center justify-between gap-2">
                        <span className="font-mono text-[11.5px] font-semibold text-[#411550] tabular-nums">
                          {locale === 'bn'
                            ? `ধাপ ০${toBengaliDigits(item.step)}`
                            : `Step 0${item.step}`}
                        </span>
                        {item.step === 3 && (
                          <span className="text-[11.5px] font-semibold text-[#0B6E4B]">
                            {locale === 'bn' ? 'নিরাপত্তা যাচাই' : 'Trust verification'}
                          </span>
                        )}
                      </div>
                      <h3 className="mt-1 text-[17px] font-bold text-[#1C0823]">
                        {item.title[locale]}
                      </h3>
                      <p className="mt-1 text-[14px] leading-relaxed text-[#4E3A59]">
                        {item.description[locale]}
                      </p>
                    </div>
                  </div>
                </button>
              );
            })}
          </div>

          {/* Right Live Shop Onboarding Preview Card (5 cols) */}
          <div className="lg:col-span-5 lg:sticky lg:top-24">
            <div className="rounded-2xl bg-[#1C0823] p-6 sm:p-7 text-white border border-[#411550]/45 shadow-[0_28px_70px_-28px_rgba(28,8,35,0.55)]">
              <div className="flex items-center justify-between border-b border-white/12 pb-4">
                <div>
                  <div className="font-mono text-[11px] text-[#C9A6DF]">
                    {locale === 'bn' ? 'দোকান চালু হওয়ার প্রিভিউ' : 'SHOP ACTIVATION PREVIEW'}
                  </div>
                  <div className="mt-1 text-[18px] font-bold">
                    {locale === 'bn' ? 'আপনার নতুন দোকান পাস' : 'Your New Shop Pass'}
                  </div>
                </div>
                <span className="font-mono text-[12px] font-semibold text-[#8CE2BF] tabular-nums">
                  {locale === 'bn'
                    ? `ধাপ ${toBengaliDigits(activeStep)}/৫`
                    : `Step ${activeStep}/5`}
                </span>
              </div>

              {/* Dynamic Step Highlight Visual */}
              <div className="mt-5 space-y-3 text-[13.5px]">
                <div className="flex items-center justify-between rounded-xl border border-white/10 bg-[#280D32] px-4 py-3">
                  <span className="text-[#DFC8EC]">
                    {locale === 'bn' ? 'বাছাই করা Pack' : 'Selected Pack'}
                  </span>
                  <span className="font-semibold text-white">
                    {currentPack.name} ({formatNumber(currentPack.points, locale)} pts)
                  </span>
                </div>

                <div className="flex items-center justify-between rounded-xl border border-white/10 bg-[#280D32] px-4 py-3">
                  <span className="text-[#DFC8EC]">
                    {locale === 'bn' ? 'এককালীন Onboarding' : 'One-time Onboarding'}
                  </span>
                  <span className="font-mono font-semibold text-white tabular-nums">
                    {formatBdt(ONBOARDING_FEE_BDT, locale)}
                  </span>
                </div>

                <div className="flex items-center justify-between rounded-xl border border-[#8CE2BF]/35 bg-[#0F8A5F]/15 px-4 py-3">
                  <span className="text-[#8CE2BF] font-medium">
                    {locale === 'bn' ? 'Approve-এর পর মোট (bKash/Nagad)' : 'Total after approval (bKash/Nagad)'}
                  </span>
                  <span className="font-mono text-[16px] font-bold text-white tabular-nums">
                    {formatBdt(firstTotal, locale)}
                  </span>
                </div>
              </div>

              {/* 5-pip visual activation bar */}
              <div className="mt-5 grid grid-cols-5 gap-1.5" aria-hidden="true">
                {[1, 2, 3, 4, 5].map((s) => (
                  <div
                    key={s}
                    className={`h-1.5 rounded-full transition-colors ${
                      s <= activeStep ? 'bg-[#8CE2BF]' : 'bg-white/15'
                    }`}
                  />
                ))}
              </div>

              <a
                href={ROUTES.register}
                onClick={(e) => {
                  e.preventDefault();
                  onOpenRegister(currentPack.id);
                }}
                className="btn-plum-sweep mt-6 flex min-h-12 w-full items-center justify-center gap-2 rounded-xl bg-[#0F8A5F] px-5 py-3 text-[15px] font-semibold text-white hover:bg-[#0B6E4B] transition-colors"
              >
                <span>
                  {locale === 'bn'
                    ? 'দোকান খোলার প্রক্রিয়া শুরু করুন'
                    : 'Start guided shop registration'}
                </span>
                <ArrowRight className="h-4.5 w-4.5 shrink-0" strokeWidth={2} />
              </a>

              <p className="mt-3 text-center text-[12px] text-[#DFC8EC]">
                {locale === 'bn'
                  ? 'তখনই টাকা দিতে হয় না · Card লাগে না'
                  : 'No payment needed right now · No card required'}
              </p>
            </div>
          </div>
        </div>
      </div>
    </section>
  );
}
