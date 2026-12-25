import { useState } from 'react';
import {
  ArrowRight,
  CalendarClock,
  Check,
  CheckCircle2,
  Info,
  PhoneCall,
  PhoneOff,
  SlidersHorizontal,
  X,
} from 'lucide-react';
import {
  ONBOARDING_FEE_BDT,
  POINTS_PER_ORDER,
  PACKAGES,
  ROUTES,
  type Locale,
} from '../data/scalenowData';
import {
  formatBdt,
  formatNumber,
  formatPerOrderCost,
  recommendPack,
} from '../utils/pricing';

interface PackagesSectionProps {
  locale: Locale;
  selectedPackId: string;
  onSelectPack: (packId: string) => void;
  onOpenRegister: (packId: string) => void;
}

export function PackagesSection({
  locale,
  selectedPackId,
  onSelectPack,
  onOpenRegister,
}: PackagesSectionProps) {
  const [monthlyOrders, setMonthlyOrders] = useState<number>(1500);

  const recommended = recommendPack(monthlyOrders);
  // Custom-days packs are cycle packs, so they sit with the monthly
  // cards (same grouping as PricingController); their card label
  // carries their own days and their real Call Center strip.
  const monthlyPacks = PACKAGES.filter((p) => p.validityType === 'monthly' || p.validityType === 'custom');
  const yearlyPacks = PACKAGES.filter((p) => p.validityType === 'yearly');

  const handleOrderNumberInput = (raw: string) => {
    const cleaned = raw.replace(/[^\d]/g, '');
    if (!cleaned) {
      setMonthlyOrders(100);
      return;
    }
    const parsed = Math.min(6000, Math.max(50, Number(cleaned)));
    setMonthlyOrders(parsed);
    onSelectPack(recommendPack(parsed).id);
  };

  return (
    <section
      id="packages"
      aria-labelledby="packages-heading"
      className="relative scroll-mt-20 bg-white py-16 sm:py-22 lg:py-28 border-t border-[#411550]/10"
    >
      <div className="mx-auto max-w-[1360px] px-4 sm:px-6 lg:px-8">
        {/* Heading */}
        <div className="max-w-3xl">
          <div className="text-[13px] font-semibold text-[#5A3F68]">
            {locale === 'bn'
              ? 'মাসের ভাড়া না, স্বচ্ছ Point-এর Pack'
              : 'Transparent Point Packs, not flat monthly rent'}
          </div>
          <h2
            id="packages-heading"
            className="mt-3 text-[1.95rem] sm:text-[2.65rem] lg:text-[3.1rem] font-bold leading-[1.12] tracking-[-0.025em] text-[#1C0823]"
          >
            {locale === 'bn'
              ? 'যতগুলো order আসবে, ঠিক ততটাই খরচ। ১ নতুন order = '+String(POINTS_PER_ORDER).replace(/\d/g,c=>'০১২৩৪৫৬৭৮৯'[+c])+' point'
              : 'Pay only for the orders you get. 1 new order = '+POINTS_PER_ORDER+' point'}
          </h2>
          <p className="mt-3 text-[15px] sm:text-[16px] leading-relaxed text-[#4E3A59]">
            {locale === 'bn'
              ? 'আপনার ব্যবসার ধরন অনুযায়ী নিচের যেকোনো Monthly Pack বা Yearly Wallet বেছে নিন। কনফিউশন থাকলে প্যাকেজগুলোর নিচে স্লাইডার টেনে নিজের মাসিক order অনুযায়ী মিলিয়ে নিন।'
              : 'Pick any Monthly Pack or Yearly Wallet below, or use the interactive slider right underneath to match a pack to your monthly order volume.'}
          </p>
        </div>

        {/* Monthly Packs (30-Day Reset) with Admin-Configurable Detailed Feature Lists */}
        <div className="mt-10">
          <div className="flex flex-wrap items-baseline justify-between gap-2 pb-4 border-b border-[#411550]/12">
            <h3 className="text-[18px] font-bold text-[#1C0823]">
              {locale === 'bn'
                ? 'Point Packs'
                : 'Point Packs'}
            </h3>
            <span className="text-[13px] text-[#5B4566]">
              {locale === 'bn'
                ? 'Pack-এর মেয়াদ শেষ হলে point reset হয়, বাকি থাকলে জমে না — প্রতিটি কার্ডে মেয়াদ লেখা আছে'
                : 'Points reset when the pack ends and do not roll over - each card shows its days'}
            </span>
          </div>

          <div className="mt-6 grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-5">
            {monthlyPacks.map((pack) => {
              const isRecommended = pack.id === recommended.id;
              const isSelected = pack.id === selectedPackId;
              return (
                <div
                  key={pack.id}
                  data-testid={`pack-card-${pack.id}`}
                  data-recommended={isRecommended ? 'true' : 'false'}
                  className={`flex flex-col justify-between rounded-2xl border p-6 transition-all duration-200 ${
                    isRecommended
                      ? 'border-[#411550] bg-[#FAF7FC] ring-2 ring-[#411550]/20 shadow-[0_22px_48px_-24px_rgba(65,21,80,0.45)]'
                      : isSelected
                        ? 'border-[#411550]/50 bg-white'
                        : 'border-[#411550]/15 bg-white hover:border-[#411550]/35'
                  }`}
                >
                  <div>
                    {/* Pack Header & Tier Badge */}
                    <div className="flex items-start justify-between gap-2">
                      <div>
                        <span className="font-mono text-[11px] font-semibold uppercase tracking-wider text-[#6B5478]">
                          {pack.tierGroup === 'startup' ? 'Startup' : 'Growth'}
                        </span>
                        <h4 className="mt-0.5 text-[19px] font-bold text-[#1C0823]">
                          {pack.name}
                        </h4>
                      </div>
                      {isRecommended && (
                        <span className="rounded-md border border-[#0F8A5F]/30 bg-[#E5F6EE] px-2.5 py-1 text-[11.5px] font-bold text-[#0B6E4B] whitespace-nowrap">
                          {locale === 'bn' ? 'আপনার জন্য ঠিক' : 'Best fit'}
                        </span>
                      )}
                    </div>

                    <p className="mt-2 text-[13.5px] leading-relaxed text-[#5B4566]">
                      {pack.summary[locale]}
                    </p>

                    {/* Price & Points Block */}
                    <div className="mt-4 rounded-xl border border-[#411550]/10 bg-white/85 p-3.5">
                      <div className="flex items-baseline justify-between gap-2">
                        <span className="font-mono text-[30px] font-bold text-[#411550] tabular-nums leading-none">
                          {formatBdt(pack.priceBdt, locale)}
                        </span>
                        <span className="font-mono text-[12.5px] font-semibold text-[#0B6E4B] tabular-nums">
                          {locale === 'bn'
                            ? `Order প্রতি ${formatPerOrderCost(pack, locale)}`
                            : `${formatPerOrderCost(pack, locale)} / order`}
                        </span>
                      </div>
                      <div className="mt-2 flex flex-wrap items-center justify-between gap-2 text-[12.5px] text-[#4E3A59]">
                        <span className="font-semibold text-[#1C0823]">
                          {locale === 'bn'
                            ? `${formatNumber(pack.points, locale)} point · প্রায় ${formatNumber(pack.points, locale)}টি order`
                            : `${formatNumber(pack.points, locale)} pts · ~${formatNumber(pack.points, locale)} orders`}
                        </span>
                        <span className="inline-flex items-center gap-1 text-[#5B4566]">
                          <CalendarClock className="h-3.5 w-3.5 shrink-0" strokeWidth={2} />
                          {pack.validityLabel[locale]}
                        </span>
                      </div>
                    </div>

                    {/* Call Center Highlight Strip */}
                    <div className="mt-3.5 flex items-center gap-2 text-[12.5px]">
                      {pack.hasCallCenter ? (
                        <>
                          <PhoneCall className="h-4 w-4 text-[#0F8A5F] shrink-0" strokeWidth={2} />
                          <span className="font-semibold text-[#0B6E4B]">
                            {locale === 'bn'
                              ? 'Browser Call Center অন্তর্ভুক্ত (minute আলাদা)'
                              : 'Browser Call Center included (minutes separate)'}
                          </span>
                        </>
                      ) : (
                        <>
                          <PhoneOff className="h-4 w-4 text-[#876F94] shrink-0" strokeWidth={2} />
                          <span className="text-[#6B5478]">
                            {locale === 'bn' ? 'Call Center অন্তর্ভুক্ত নয়' : 'Call Center not included'}
                          </span>
                        </>
                      )}
                    </div>

                    {/* Admin-Configurable Dynamic Feature Details List */}
                    <ul
                      data-testid={`pack-features-${pack.id}`}
                      className="mt-4 space-y-2.5 border-t border-[#EFE8F4] pt-4 text-[13px]"
                    >
                      {pack.adminFeatureList.map((feat) => (
                        <li
                          key={feat.label.en}
                          className={`flex items-start gap-2.5 leading-snug ${
                            feat.included ? 'text-[#1C0823]' : 'text-[#876F94]'
                          }`}
                        >
                          {feat.included ? (
                            <Check
                              className="h-4 w-4 text-[#0F8A5F] shrink-0 mt-0.5"
                              strokeWidth={2.3}
                            />
                          ) : (
                            <X
                              className="h-4 w-4 text-[#A992B5] shrink-0 mt-0.5"
                              strokeWidth={2}
                            />
                          )}
                          <span className={feat.included ? '' : 'line-through decoration-[#A992B5]/60'}>
                            {feat.label[locale]}
                          </span>
                        </li>
                      ))}
                    </ul>
                  </div>

                  <a
                    href={ROUTES.register}
                    onClick={(e) => {
                      e.preventDefault();
                      onSelectPack(pack.id);
                      onOpenRegister(pack.id);
                    }}
                    className={`mt-6 flex min-h-11 w-full items-center justify-center gap-1.5 rounded-xl px-4 py-2.5 text-[14px] font-semibold transition-colors whitespace-nowrap ${
                      isRecommended
                        ? 'bg-[#411550] text-white hover:bg-[#571D6B]'
                        : 'border border-[#411550]/25 bg-[#FAF7FC] text-[#411550] hover:bg-[#411550] hover:text-white'
                    }`}
                  >
                    <span>{locale === 'bn' ? 'এই Pack নিন' : 'Choose pack'}</span>
                    <ArrowRight className="h-4 w-4 shrink-0" strokeWidth={2} />
                  </a>
                </div>
              );
            })}
          </div>
        </div>

        {/* Yearly Wallet Pack (Clearly Separated, 12 Months Validity + Full Dynamic Feature List) */}
        {yearlyPacks.map((wallet) => {
          const isRecommended = wallet.id === recommended.id;
          return (
            <div
              key={wallet.id}
              data-testid={`pack-card-${wallet.id}`}
              data-recommended={isRecommended ? 'true' : 'false'}
              className={`mt-7 rounded-2xl border p-6 sm:p-8 transition-all ${
                isRecommended
                  ? 'border-[#411550] bg-[#1C0823] text-white ring-2 ring-[#411550]/30'
                  : 'border-[#411550]/25 bg-[#FAF7FC] text-[#1C0823]'
              }`}
            >
              <div className="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
                <div className="lg:col-span-5">
                  <div
                    className={`font-mono text-[12px] font-semibold ${
                      isRecommended ? 'text-[#8CE2BF]' : 'text-[#411550]'
                    }`}
                  >
                    {locale === 'bn'
                      ? 'YEARLY WALLET · মেয়াদ পুরো ১২ মাস'
                      : 'YEARLY WALLET · VALID FOR 12 MONTHS'}
                  </div>
                  <h3 className="mt-1.5 text-[24px] font-bold">{wallet.name}</h3>
                  <p
                    className={`mt-2 text-[14px] leading-relaxed ${
                      isRecommended ? 'text-[#DFC8EC]' : 'text-[#4E3A59]'
                    }`}
                  >
                    {wallet.summary[locale]}
                  </p>

                  <div className="mt-5 flex flex-wrap items-baseline gap-5">
                    <div>
                      <div
                        className={`text-[12px] ${
                          isRecommended ? 'text-[#C9A6DF]' : 'text-[#5B4566]'
                        }`}
                      >
                        {locale === 'bn' ? 'দাম' : 'Price'}
                      </div>
                      <div className="mt-0.5 font-mono text-[30px] font-bold tabular-nums leading-none">
                        {formatBdt(wallet.priceBdt, locale)}
                      </div>
                    </div>

                    <div>
                      <div
                        className={`text-[12px] ${
                          isRecommended ? 'text-[#C9A6DF]' : 'text-[#5B4566]'
                        }`}
                      >
                        {locale === 'bn' ? 'Point ও প্রতি order' : 'Points & per order'}
                      </div>
                      <div className="mt-0.5 font-semibold text-[15px]">
                        {formatNumber(wallet.points, locale)} pts ·{' '}
                        <span
                          className={`font-mono tabular-nums ${
                            isRecommended ? 'text-[#8CE2BF]' : 'text-[#0B6E4B]'
                          }`}
                        >
                          {formatPerOrderCost(wallet, locale)}
                        </span>
                      </div>
                    </div>
                  </div>
                </div>

                {/* Admin-Configurable Feature Details for Yearly Wallet */}
                <div className="lg:col-span-4">
                  <div
                    className={`text-[12px] font-semibold uppercase tracking-wide ${
                      isRecommended ? 'text-[#C9A6DF]' : 'text-[#5A3F68]'
                    }`}
                  >
                    {locale === 'bn' ? 'এই Wallet-এ যা থাকছে' : 'Included in this Wallet'}
                  </div>
                  <ul
                    data-testid={`pack-features-${wallet.id}`}
                    className="mt-3 space-y-2 text-[13px]"
                  >
                    {wallet.adminFeatureList.map((feat) => (
                      <li key={feat.label.en} className="flex items-start gap-2.5 leading-snug">
                        {feat.included ? (
                          <Check
                            className={`h-4 w-4 shrink-0 mt-0.5 ${
                              isRecommended ? 'text-[#8CE2BF]' : 'text-[#0F8A5F]'
                            }`}
                            strokeWidth={2.3}
                          />
                        ) : (
                          <X className="h-4 w-4 text-[#A992B5] shrink-0 mt-0.5" strokeWidth={2} />
                        )}
                        <span className={feat.included ? '' : 'line-through decoration-[#A992B5]/60'}>{feat.label[locale]}</span>
                      </li>
                    ))}
                  </ul>
                </div>

                <div className="lg:col-span-3 lg:self-center">
                  <a
                    href={ROUTES.register}
                    onClick={(e) => {
                      e.preventDefault();
                      onSelectPack(wallet.id);
                      onOpenRegister(wallet.id);
                    }}
                    className={`btn-plum-sweep flex min-h-12 w-full items-center justify-center gap-2 rounded-xl px-5 py-3 text-[14.5px] font-semibold transition-colors whitespace-nowrap ${
                      isRecommended
                        ? 'bg-[#0F8A5F] text-white hover:bg-[#0B6E4B]'
                        : 'bg-[#411550] text-white hover:bg-[#571D6B]'
                    }`}
                  >
                    <span>{locale === 'bn' ? 'Wallet চালু করুন' : 'Choose Wallet'}</span>
                    <ArrowRight className="h-4 w-4 shrink-0" strokeWidth={2} />
                  </a>
                  <p
                    className={`mt-2.5 text-center text-[12px] ${
                      isRecommended ? 'text-[#C9A6DF]' : 'text-[#5B4566]'
                    }`}
                  >
                    {wallet.hasCallCenter
                      ? locale === 'bn'
                        ? 'Call Center আছে · ১২ মাস মেয়াদ'
                        : 'Call Center included · 12-month validity'
                      : locale === 'bn'
                        ? 'Call Center অন্তর্ভুক্ত নয় · ১২ মাস মেয়াদ'
                        : 'Call Center not included · 12-month validity'}
                  </p>
                </div>
              </div>
            </div>
          );
        })}

        {/* Interactive Order-Volume Custom Matcher Slider (Placed AFTER Packages) */}
        <div
          data-testid="pack-recommender"
          className="mt-10 rounded-2xl bg-[#1C0823] p-6 sm:p-8 text-white border border-[#411550]/45 shadow-[0_26px_64px_-28px_rgba(28,8,35,0.5)]"
        >
          <div className="mb-6 max-w-2xl">
            <div className="text-[12.5px] font-semibold text-[#8CE2BF]">
              {locale === 'bn'
                ? 'উপরের প্যাকেজগুলোর মধ্যে কোনটা নেবেন বুঝতে পারছেন না?'
                : 'Not sure which pack above fits your volume?'}
            </div>
            <h3 className="mt-1.5 text-[1.35rem] sm:text-[1.65rem] font-bold leading-snug text-white">
              {locale === 'bn'
                ? 'প্যাকেজ পছন্দ হয়নি? নিজের মাসিক order অনুযায়ী সাজিয়ে নিন'
                : 'Want a closer fit? Tailor your pack to your monthly orders'}
            </h3>
            <p className="mt-1.5 text-[13.5px] sm:text-[14px] leading-relaxed text-[#DFC8EC]">
              {locale === 'bn'
                ? 'মাসে আনুমানিক কতটা order পান স্লাইডার টেনে দেখান। সাথে সাথেই আপনার জন্য সবচেয়ে সাশ্রয়ী Pack ও order প্রতি খরচ বের হয়ে আসবে।'
                : 'Drag the slider to your approximate monthly order count to instantly match the most cost-effective pack and per-order rate.'}
            </p>
          </div>

          <div className="grid grid-cols-1 lg:grid-cols-12 gap-8 items-center">
            <div className="lg:col-span-7">
              <div className="flex flex-wrap items-center justify-between gap-4">
                <label
                  htmlFor="monthly-orders-input"
                  className="inline-flex items-center gap-2 text-[15.5px] sm:text-[17px] font-bold text-white"
                >
                  <SlidersHorizontal className="h-5 w-5 text-[#8CE2BF]" strokeWidth={2} />
                  <span>
                    {locale === 'bn'
                      ? 'আমার দোকানে মাসে প্রায় কতটা order আসে?'
                      : 'About how many orders does your shop get monthly?'}
                  </span>
                </label>

                <div className="flex items-center gap-2 rounded-xl border border-white/20 bg-[#2A0D35] px-3.5 py-2">
                  <input
                    id="monthly-orders-input"
                    type="number"
                    min={50}
                    max={6000}
                    step={50}
                    value={monthlyOrders}
                    onChange={(e) => handleOrderNumberInput(e.target.value)}
                    aria-label={
                      locale === 'bn' ? 'মাসিক order সংখ্যা' : 'Monthly order volume'
                    }
                    className="w-20 bg-transparent font-mono text-[20px] font-bold text-[#8CE2BF] tabular-nums focus:outline-none text-right [appearance:textfield] [&::-webkit-outer-spin-button]:appearance-none [&::-webkit-inner-spin-button]:appearance-none"
                  />
                  <span className="text-[13px] text-[#DFC8EC] whitespace-nowrap">
                    {locale === 'bn' ? 'order / মাস' : 'orders / mo'}
                  </span>
                </div>
              </div>

              {/* Range Slider */}
              <div className="mt-6">
                <input
                  type="range"
                  min={100}
                  max={4500}
                  step={50}
                  value={Math.min(4500, monthlyOrders)}
                  onChange={(e) => {
                    const next = Number(e.target.value);
                    setMonthlyOrders(next);
                    onSelectPack(recommendPack(next).id);
                  }}
                  aria-label={
                    locale === 'bn' ? 'মাসিক order স্লাইডার' : 'Monthly orders slider'
                  }
                  className="w-full h-2.5 cursor-pointer appearance-none rounded-full bg-white/15 accent-[#8CE2BF]"
                />
                <div className="mt-2 flex items-center justify-between font-mono text-[11.5px] text-white/55 tabular-nums">
                  <span>{locale === 'bn' ? '১০০' : '100'}</span>
                  <span>{locale === 'bn' ? '১,০০০' : '1,000'}</span>
                  <span>{locale === 'bn' ? '২,৫০০' : '2,500'}</span>
                  <span>{locale === 'bn' ? '৪,৫০০+' : '4,500+'}</span>
                </div>
              </div>
            </div>

            {/* Instant Recommended Result Box */}
            <div className="lg:col-span-5 rounded-xl border border-[#8CE2BF]/45 bg-[#2A0D35] p-5">
              <div className="text-[12px] font-semibold text-[#8CE2BF]">
                {locale === 'bn'
                  ? 'আপনার হিসাব অনুযায়ী সেরা Pack'
                  : 'Best-value pack for your volume'}
              </div>
              <div className="mt-1.5 flex items-baseline justify-between gap-3">
                <span className="text-[22px] font-bold text-white">
                  {recommended.name}
                </span>
                <span className="font-mono text-[22px] font-bold text-[#8CE2BF] tabular-nums">
                  {formatBdt(recommended.priceBdt, locale)}
                </span>
              </div>
              <p className="mt-2 text-[13.5px] leading-relaxed text-[#DFC8EC]">
                {locale === 'bn'
                  ? `${formatNumber(recommended.points, locale)} point (${recommended.validityLabel.bn}) · order প্রতি ${formatPerOrderCost(recommended, locale)} · Call Center ${recommended.hasCallCenter ? 'আছে' : 'নাই'}`
                  : `${formatNumber(recommended.points, locale)} points (${recommended.validityLabel.en}) · ${formatPerOrderCost(recommended, locale)} per order · Call Center ${recommended.hasCallCenter ? 'included' : 'not included'}`}
              </p>

              <a
                href={ROUTES.register}
                onClick={(e) => {
                  e.preventDefault();
                  onOpenRegister(recommended.id);
                }}
                className="mt-4 inline-flex min-h-11 w-full items-center justify-center gap-2 rounded-xl bg-[#0F8A5F] px-4 py-2.5 text-[14px] font-semibold text-white hover:bg-[#0B6E4B] transition-colors"
              >
                <span>
                  {locale === 'bn'
                    ? `${recommended.name} নিয়ে শুরু করুন`
                    : `Start with ${recommended.name}`}
                </span>
                <ArrowRight className="h-4 w-4 shrink-0" strokeWidth={2} />
              </a>
            </div>
          </div>
        </div>

        {/* Honest Transparent Point Rules Ledger */}
        <div className="mt-10 rounded-2xl border border-[#411550]/16 bg-[#FAF7FC] p-6 sm:p-7">
          <div className="flex items-center gap-2 text-[14px] font-bold text-[#1C0823]">
            <Info className="h-4.5 w-4.5 text-[#411550]" strokeWidth={2} />
            <span>
              {locale === 'bn'
                ? 'Point ও পেমেন্টের সব নিয়ম, কোনো লুকানো শর্ত নাই'
                : 'All Point & Payment Rules, completely upfront'}
            </span>
          </div>

          <div className="mt-4 grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4 text-[13.5px] leading-relaxed text-[#4E3A59]">
            {(locale === 'bn'
              ? [
                  `প্রতিটি নতুন order system-এ ঢুকলেই ${formatNumber(POINTS_PER_ORDER, 'bn')} point কাটে। Order cancel বা return হলেও point ফেরত হয় না।`,
                  'Monthly pack-এর point ৩০ দিন পর reset হয়, বাকি থাকলে জমে না। Yearly wallet-এর point ১২ মাস থাকে।',
                  'Point শেষ হলে dashboard দেখা যায় ও কিছু মুছে যায় না, শুধু top-up না করা পর্যন্ত নতুন order থেমে থাকে। নিজের WooCommerce order কখনো আটকানো হয় না।',
                  ...(ONBOARDING_FEE_BDT > 0 ? [`প্রথমবার এককালীন ${formatBdt(ONBOARDING_FEE_BDT, 'bn')} onboarding fee আছে।`] : []),
                  'Free trial নাই। তবে প্রথম কেনাকাটা কাজে না লাগলে ৭ দিনের মধ্যে refund করা যায়।',
                  'Call Center Growth ও Enterprise pack-এ আছে; call-এর minute ও নিজের নম্বর আলাদা নিতে হয়।',
                ]
              : [
                  `${POINTS_PER_ORDER} ${POINTS_PER_ORDER === 1 ? 'point is' : 'points are'} deducted when a new order enters the system. Points are not refunded on cancellation or return.`,
                  'Monthly pack points reset after 30 days and do not roll over. Yearly wallet points remain valid for 12 months.',
                  'If points reach zero, nothing is deleted and your dashboard stays visible; processing pauses until top-up. Your WooCommerce store orders are never blocked.',
                  ...(ONBOARDING_FEE_BDT > 0 ? [`A one-time onboarding fee of ${formatBdt(ONBOARDING_FEE_BDT, 'en')} applies on your first setup.`] : []),
                  'There is no free trial, but your first purchase can be refunded within 7 days if it does not fit your shop.',
                  'Call Center is included in Growth and Enterprise packs; call minutes and your own number are obtained separately.',
                ]
            ).map((rule) => (
              <div key={rule} className="flex items-start gap-2.5">
                <CheckCircle2 className="h-4 w-4 text-[#411550] shrink-0 mt-0.5" strokeWidth={2} />
                <span>{rule}</span>
              </div>
            ))}
          </div>
        </div>
      </div>
    </section>
  );
}
