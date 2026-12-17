import { useState } from 'react';
import { ArrowRight } from 'lucide-react';
import { ROUTES, type Locale } from '../data/scalenowData';

interface FinalCtaSectionProps {
  locale: Locale;
  onLaunchRegister: (prefillShopName?: string) => void;
}

export function FinalCtaSection({
  locale,
  onLaunchRegister,
}: FinalCtaSectionProps) {
  const [quickShopName, setQuickShopName] = useState('');

  return (
    <section
      aria-labelledby="final-cta-heading"
      className="relative overflow-x-clip bg-[#1A0621] py-20 sm:py-26 lg:py-32 text-white"
    >
      {/* Architectural subtle radial plum light */}
      <div
        aria-hidden="true"
        className="pointer-events-none absolute inset-0"
        style={{
          background:
            'radial-gradient(58% 62% at 50% 40%, rgba(97, 31, 120, 0.55), transparent 72%)',
        }}
      />

      <div className="relative mx-auto max-w-[920px] px-4 sm:px-6 lg:px-8 text-center">
        <div className="font-mono text-[12px] font-semibold tracking-wider text-[#8CE2BF]">
          SCALENOW BD
        </div>

        <h2
          id="final-cta-heading"
          className="mt-4 text-[2.15rem] sm:text-[3rem] lg:text-[3.5rem] font-bold leading-[1.1] tracking-[-0.025em] text-white"
        >
          {locale === 'bn'
            ? 'খাতা, Excel আর আলাদা panel ছেড়ে আপনার দোকান এক dashboard-এ আনুন'
            : 'Leave Excel and scattered courier tabs behind, run your shop in one place'}
        </h2>

        <p className="mx-auto mt-5 max-w-[54ch] text-[16px] sm:text-[17.5px] leading-relaxed text-[#DFC8EC]">
          {locale === 'bn'
            ? 'দোকানের নাম লিখে শুরু করুন। এখন কোনো টাকা লাগে না, card লাগে না। টিম approve করলে bKash বা Nagad-এ পরিশোধ।'
            : 'Type your shop name to preview your Shop Passport. No payment today, no card needed.'}
        </p>

        {/* Creative 1-Line Shop Passport Launcher + Single Commanding Primary CTA */}
        <form
          onSubmit={(e) => {
            e.preventDefault();
            onLaunchRegister(quickShopName.trim());
          }}
          className="mx-auto mt-9 flex max-w-[580px] flex-col sm:flex-row items-stretch gap-3 rounded-2xl border border-white/18 bg-[#280D32]/90 p-2"
        >
          <input
            type="text"
            value={quickShopName}
            onChange={(e) => setQuickShopName(e.target.value)}
            aria-label={locale === 'bn' ? 'আপনার দোকানের নাম' : 'Your shop name'}
            placeholder={
              locale === 'bn'
                ? 'আপনার দোকানের নাম লিখুন (ঐচ্ছিক)...'
                : 'Type your shop name (optional)...'
            }
            className="min-h-12 flex-1 rounded-xl bg-transparent px-4 text-[15px] text-white placeholder:text-white/50 focus:outline-none"
          />

          <a
            href={ROUTES.register}
            onClick={(e) => {
              e.preventDefault();
              onLaunchRegister(quickShopName.trim());
            }}
            className="btn-plum-sweep inline-flex min-h-12 items-center justify-center gap-2 rounded-xl bg-[#0F8A5F] px-7 py-3 text-[15.5px] font-bold text-white hover:bg-[#0B6E4B] transition-colors whitespace-nowrap shrink-0"
          >
            <span>{locale === 'bn' ? 'দোকান খুলুন' : 'Open your shop'}</span>
            <ArrowRight className="h-4.5 w-4.5 shrink-0" strokeWidth={2.2} />
          </a>
        </form>
      </div>
    </section>
  );
}
