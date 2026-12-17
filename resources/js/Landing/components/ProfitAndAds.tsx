import { useState } from 'react';
import { BarChart3, CheckCircle2, Code2, TrendingUp } from 'lucide-react';
import type { Locale } from '../data/scalenowData';
import {
  LEDGER_WINDOWS,
  summarizeLedgerWindow,
} from '../utils/registerFlow';
import { formatBdt, formatNumber } from '../utils/pricing';

interface ProfitAndAdsProps {
  locale: Locale;
}

export function ProfitAndAds({ locale }: ProfitAndAdsProps) {
  const [windowKey, setWindowKey] = useState<'7d' | '30d'>('7d');
  const [showPixelGuide, setShowPixelGuide] = useState(false);

  const series = LEDGER_WINDOWS[windowKey];
  const summary = summarizeLedgerWindow(series);
  const maxRevenue = Math.max(...series.map((d) => d.deliveredRevenue), 1);

  return (
    <section
      id="profit-ads"
      aria-labelledby="profit-ads-heading"
      className="relative bg-[#FAF7FC] py-16 sm:py-22 lg:py-28 border-t border-[#411550]/10"
    >
      <div className="mx-auto max-w-[1360px] px-4 sm:px-6 lg:px-8">
        <div className="grid grid-cols-1 lg:grid-cols-12 items-end gap-8 pb-10">
          <div className="lg:col-span-7">
            <div className="flex items-center gap-3 text-[13px] font-medium text-[#5A3F68]">
              <span>
                {locale === 'bn'
                  ? 'টাকার হিসাব ও Meta Ads · এক জায়গায় পরিষ্কার ছবি'
                  : 'Profit Accounting & Meta Ads · One unified ledger'}
              </span>
            </div>
            <h2
              id="profit-ads-heading"
              className="mt-4 text-[1.95rem] sm:text-[2.6rem] lg:text-[3rem] font-bold leading-[1.12] tracking-[-0.025em] text-[#1C0823]"
            >
              {locale === 'bn'
                ? 'Ad-এ কত গেল, কত order এলো, আর আসল লাভ কত, মাস শেষে মেলাতে হয় না'
                : 'See ad spend, real orders, and actual net profit without month-end guesswork'}
            </h2>
          </div>

          <div className="lg:col-span-5 flex lg:justify-end">
            <div
              role="group"
              aria-label={locale === 'bn' ? 'হিসাবের সময়কাল' : 'Ledger window'}
              className="inline-flex items-center gap-1 rounded-xl border border-[#411550]/16 bg-white p-1"
            >
              <button
                type="button"
                onClick={() => setWindowKey('7d')}
                aria-pressed={windowKey === '7d'}
                className={`min-h-10 rounded-lg px-4 py-1.5 text-[13.5px] font-semibold transition-colors ${
                  windowKey === '7d'
                    ? 'bg-[#411550] text-white'
                    : 'text-[#4E3A59] hover:text-[#1C0823]'
                }`}
              >
                {locale === 'bn' ? '৭ দিনের নমুনা' : '7-day sample'}
              </button>
              <button
                type="button"
                onClick={() => setWindowKey('30d')}
                aria-pressed={windowKey === '30d'}
                className={`min-h-10 rounded-lg px-4 py-1.5 text-[13.5px] font-semibold transition-colors ${
                  windowKey === '30d'
                    ? 'bg-[#411550] text-white'
                    : 'text-[#4E3A59] hover:text-[#1C0823]'
                }`}
              >
                {locale === 'bn' ? '৩০ দিনের নমুনা' : '30-day sample'}
              </button>
            </div>
          </div>
        </div>

        {/* Main Profit + Ads Board */}
        <div className="grid grid-cols-1 lg:grid-cols-12 gap-6 items-stretch">
          {/* Left Interactive Bar Visualization (8 cols) */}
          <div className="lg:col-span-8 rounded-2xl border border-[#411550]/16 bg-white p-5 sm:p-7 flex flex-col justify-between">
            {/* Top 4 Summary Figures */}
            <div className="grid grid-cols-2 sm:grid-cols-4 gap-4 border-b border-[#EFE8F4] pb-5">
              <div>
                <div className="text-[12px] text-[#6B5478]">
                  {locale === 'bn' ? 'Meta Ad খরচ' : 'Meta Ad Spend'}
                </div>
                <div className="mt-1 font-mono text-[20px] font-bold text-[#411550] tabular-nums">
                  {formatBdt(summary.adSpend, locale)}
                </div>
              </div>
              <div>
                <div className="text-[12px] text-[#6B5478]">
                  {locale === 'bn' ? 'মোট Order' : 'Total Orders'}
                </div>
                <div className="mt-1 font-mono text-[20px] font-bold text-[#1C0823] tabular-nums">
                  {formatNumber(summary.orders, locale)}
                </div>
              </div>
              <div>
                <div className="text-[12px] text-[#6B5478]">
                  {locale === 'bn' ? 'Delivered বিক্রি' : 'Delivered Sales'}
                </div>
                <div className="mt-1 font-mono text-[20px] font-bold text-[#1C0823] tabular-nums">
                  {formatBdt(summary.deliveredRevenue, locale)}
                </div>
              </div>
              <div>
                <div className="text-[12px] text-[#0B6E4B] font-semibold">
                  {locale === 'bn' ? 'নিট লাভ' : 'Net Profit'}
                </div>
                <div className="mt-1 font-mono text-[20px] font-bold text-[#0B6E4B] tabular-nums">
                  +{formatBdt(summary.netProfit, locale)}
                </div>
              </div>
            </div>

            {/* Crisp Dual-Bar SVG/Flex Visual Chart */}
            <div className="mt-6">
              <div className="flex flex-wrap items-center justify-between gap-2 text-[12px] text-[#5B4566]">
                <span className="inline-flex items-center gap-1.5 font-semibold text-[#1C0823]">
                  <BarChart3 className="h-4 w-4 text-[#411550]" strokeWidth={2} />
                  {locale === 'bn'
                    ? 'Delivered বিক্রি বনাম নিট লাভ বনাম Ad খরচ (ড্যাশবোর্ড প্রিভিউ)'
                    : 'Delivered Sales vs. Net Profit vs. Ad Spend (Dashboard Preview)'}
                </span>
                <div className="flex items-center gap-4">
                  <span className="inline-flex items-center gap-1.5">
                    <span className="h-2.5 w-2.5 rounded-sm bg-[#E5D7EE]" />
                    {locale === 'bn' ? 'বিক্রি' : 'Sales'}
                  </span>
                  <span className="inline-flex items-center gap-1.5">
                    <span className="h-2.5 w-2.5 rounded-sm bg-[#0F8A5F]" />
                    {locale === 'bn' ? 'লাভ' : 'Profit'}
                  </span>
                  <span className="inline-flex items-center gap-1.5">
                    <span className="h-2.5 w-2.5 rounded-sm bg-[#411550]" />
                    {locale === 'bn' ? 'Ad খরচ' : 'Ad Spend'}
                  </span>
                </div>
              </div>

              <div
                key={windowKey}
                className="mt-5 grid gap-3 items-end h-[210px] pt-4 animate-card-in"
                style={{ gridTemplateColumns: `repeat(${series.length}, minmax(0, 1fr))` }}
              >
                {series.map((pt) => {
                  const revH = Math.max(14, Math.round((pt.deliveredRevenue / maxRevenue) * 165));
                  const profH = Math.max(10, Math.round((pt.netProfit / maxRevenue) * 165));
                  const adH = Math.max(8, Math.round((pt.adSpend / maxRevenue) * 165));
                  return (
                    <div key={pt.labelEn} className="flex flex-col items-center gap-2">
                      <div className="flex w-full max-w-[66px] items-end justify-center gap-1 h-[170px]">
                        <div
                          className="w-1/3 rounded-t-md bg-[#E5D7EE] transition-all duration-500"
                          style={{ height: `${revH}px` }}
                          title={`${pt.labelEn}: ${pt.deliveredRevenue}`}
                        />
                        <div
                          className="w-1/3 rounded-t-md bg-[#0F8A5F] transition-all duration-500"
                          style={{ height: `${profH}px` }}
                          title={`${pt.labelEn}: ${pt.netProfit}`}
                        />
                        <div
                          className="w-1/3 rounded-t-md bg-[#411550] transition-all duration-500"
                          style={{ height: `${adH}px` }}
                          title={`${pt.labelEn}: ${pt.adSpend}`}
                        />
                      </div>
                      <span className="text-[12px] font-medium text-[#5B4566]">
                        {locale === 'bn' ? pt.labelBn : pt.labelEn}
                      </span>
                    </div>
                  );
                })}
              </div>
            </div>
          </div>

          {/* Right Accounting & Meta Pixel/CAPI Card (4 cols) */}
          <div className="lg:col-span-4 rounded-2xl bg-[#1C0823] p-6 text-white flex flex-col justify-between">
            <div>
              <div className="inline-flex items-center gap-2 text-[12.5px] font-semibold text-[#8CE2BF]">
                <TrendingUp className="h-4 w-4" strokeWidth={2} />
                <span>{locale === 'bn' ? 'এক নজরে সব হিসাব' : 'Every Rupee Tracked'}</span>
              </div>

              <ul className="mt-4 space-y-3 text-[14px] text-white/90">
                {(locale === 'bn'
                  ? [
                      'লাভ-ক্ষতি ও দৈনিক খরচ',
                      'Courier-এর পাওনা ও return-এর ক্ষতি',
                      'বর্তমান stock-এর মোট মূল্য',
                      'Meta Ad খরচ বনাম আসল order',
                    ]
                  : [
                      'Daily profit, loss & expenses',
                      'Courier receivables & return losses',
                      'Current inventory valuation',
                      'Meta Ad spend vs. real orders',
                    ]
                ).map((line) => (
                  <li key={line} className="flex items-start gap-2.5">
                    <CheckCircle2 className="h-4 w-4 text-[#8CE2BF] shrink-0 mt-0.5" strokeWidth={2} />
                    <span>{line}</span>
                  </li>
                ))}
              </ul>

              {/* Interactive Meta Pixel & CAPI Guide Toggle */}
              <div className="mt-6 rounded-xl border border-white/14 bg-[#280D32] p-4">
                <div className="flex items-center justify-between gap-2">
                  <span className="inline-flex items-center gap-2 text-[13px] font-semibold text-white">
                    <Code2 className="h-4 w-4 text-[#C9A6DF]" strokeWidth={2} />
                    <span>Pixel & Conversions API</span>
                  </span>
                  <button
                    type="button"
                    onClick={() => setShowPixelGuide((v) => !v)}
                    aria-expanded={showPixelGuide}
                    className="text-[12px] font-semibold text-[#8CE2BF] hover:underline"
                  >
                    {showPixelGuide
                      ? locale === 'bn'
                        ? 'বন্ধ করুন'
                        : 'Hide steps'
                      : locale === 'bn'
                        ? 'ধাপ দেখুন'
                        : 'View steps'}
                  </button>
                </div>

                {showPixelGuide ? (
                  <ol className="mt-3 space-y-1.5 text-[12px] text-[#DFC8EC] animate-card-in">
                    <li>
                      {locale === 'bn'
                        ? '১. Meta Events Manager থেকে Pixel ID কপি করুন'
                        : '1. Copy Pixel ID from Meta Events Manager'}
                    </li>
                    <li>
                      {locale === 'bn'
                        ? '২. Conversions API Access Token বসান'
                        : '2. Paste Conversions API Access Token'}
                    </li>
                    <li>
                      {locale === 'bn'
                        ? '৩. ধাপে ধাপে linkসহ গাইড dashboard-এর ভিতরেই আছে'
                        : '3. Guided setup with direct links sits inside the dashboard'}
                    </li>
                  </ol>
                ) : (
                  <p className="mt-2 text-[12.5px] text-[#DFC8EC]">
                    {locale === 'bn'
                      ? 'Pixel আর CAPI বসানোর ধাপে ধাপে নির্দেশনা সরাসরি dashboard-এর ভিতরেই।'
                      : 'Step-by-step Pixel and CAPI instructions with links live right inside the dashboard.'}
                  </p>
                )}
              </div>
            </div>

            <div className="mt-5 border-t border-white/12 pt-3.5 text-[11.5px] text-white/60">
              {locale === 'bn'
                ? 'উপরের সংখ্যাগুলো কেবল dashboard-এর হিসাব বোঝানোর নমুনা।'
                : 'Chart numbers are illustrative sample shop figures showing how the ledger works.'}
            </div>
          </div>
        </div>
      </div>
    </section>
  );
}
