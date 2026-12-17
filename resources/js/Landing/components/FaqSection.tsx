import { useState } from 'react';
import { Minus, Plus } from 'lucide-react';
import { FAQS, type Locale } from '../data/scalenowData';

interface FaqSectionProps {
  locale: Locale;
}

type FaqCategory = 'all' | 'pricing' | 'setup' | 'privacy';

const CATEGORY_MAP: Record<string, Exclude<FaqCategory, 'all'>> = {
  'point-deduct': 'pricing',
  'cancel-return': 'pricing',
  'monthly-yearly': 'pricing',
  'points-zero': 'pricing',
  'free-trial': 'pricing',
  'onboarding-fee': 'pricing',
  'payment-method': 'pricing',
  'no-website': 'setup',
  'wordpress-plugin': 'setup',
  'courier-payment': 'setup',
  'call-center-pack': 'privacy',
  'data-privacy': 'privacy',
};

export function FaqSection({ locale }: FaqSectionProps) {
  const [category, setCategory] = useState<FaqCategory>('all');
  const [openId, setOpenId] = useState<string>(FAQS[0].id);

  const visibleFaqs =
    category === 'all'
      ? FAQS
      : FAQS.filter((item) => CATEGORY_MAP[item.id] === category);

  return (
    <section
      id="faq"
      aria-labelledby="faq-heading"
      className="relative bg-[#FAF7FC] py-16 sm:py-22 lg:py-28 border-t border-[#411550]/10"
    >
      <div className="mx-auto max-w-[1140px] px-4 sm:px-6 lg:px-8">
        <div className="grid grid-cols-1 lg:grid-cols-12 gap-10 items-start">
          {/* Left Sticky Header + Category Filter (4 cols) */}
          <div className="lg:col-span-4 lg:sticky lg:top-24">
            <div className="flex items-center gap-3 text-[13px] font-medium text-[#5A3F68]">
              <span>{locale === 'bn' ? 'প্রশ্নোত্তর' : 'Questions & Answers'}</span>
            </div>
            <h2
              id="faq-heading"
              className="mt-4 text-[1.95rem] sm:text-[2.45rem] font-bold leading-[1.14] tracking-[-0.025em] text-[#1C0823]"
            >
              {locale === 'bn'
                ? 'শুরু করার আগে যে প্রশ্নগুলো মনে আসে'
                : 'Straight answers before you open your shop'}
            </h2>

            <div
              role="group"
              aria-label={locale === 'bn' ? 'প্রশ্নের বিভাগ' : 'FAQ categories'}
              className="mt-6 flex flex-wrap gap-2"
            >
              {(
                [
                  { id: 'all', bn: 'সব প্রশ্ন', en: 'All' },
                  { id: 'pricing', bn: 'Point ও টাকা', en: 'Points & Billing' },
                  { id: 'setup', bn: 'Website ও Courier', en: 'Website & Courier' },
                  { id: 'privacy', bn: 'Call Center ও Data', en: 'Call Center & Data' },
                ] as const
              ).map((tab) => (
                <button
                  key={tab.id}
                  type="button"
                  onClick={() => {
                    setCategory(tab.id);
                    const first =
                      tab.id === 'all'
                        ? FAQS[0]
                        : FAQS.find((f) => CATEGORY_MAP[f.id] === tab.id);
                    if (first) setOpenId(first.id);
                  }}
                  aria-pressed={category === tab.id}
                  className={`min-h-9 rounded-lg border px-3 py-1.5 text-[13px] font-semibold transition-colors ${
                    category === tab.id
                      ? 'border-[#411550] bg-[#411550] text-white'
                      : 'border-[#411550]/18 bg-white text-[#4E3A59] hover:border-[#411550]/45'
                  }`}
                >
                  {locale === 'bn' ? tab.bn : tab.en}
                </button>
              ))}
            </div>
          </div>

          {/* Right Accordion List (8 cols) */}
          <div className="lg:col-span-8 divide-y divide-[#411550]/12 rounded-2xl border border-[#411550]/14 bg-white overflow-hidden">
            {visibleFaqs.map((faq) => {
              const isOpen = openId === faq.id;
              return (
                <div key={faq.id}>
                  <button
                    type="button"
                    onClick={() => setOpenId(isOpen ? '' : faq.id)}
                    aria-expanded={isOpen}
                    className="flex w-full items-center justify-between gap-4 px-5 sm:px-6 py-4.5 text-left hover:bg-[#FAF7FC] transition-colors focus-visible:outline-2 focus-visible:outline-inset focus-visible:outline-[#411550]"
                  >
                    <span className="text-[15.5px] sm:text-[16.5px] font-semibold text-[#1C0823]">
                      {faq.question[locale]}
                    </span>
                    <span className="flex h-7 w-7 items-center justify-center rounded-md border border-[#411550]/16 bg-[#FAF7FC] text-[#411550] shrink-0">
                      {isOpen ? (
                        <Minus className="h-4 w-4" strokeWidth={2} />
                      ) : (
                        <Plus className="h-4 w-4" strokeWidth={2} />
                      )}
                    </span>
                  </button>
                  {isOpen && (
                    <div className="px-5 sm:px-6 pb-5 pt-0.5 text-[14.5px] leading-relaxed text-[#4E3A59] animate-card-in">
                      {faq.answer[locale]}
                    </div>
                  )}
                </div>
              );
            })}
          </div>
        </div>
      </div>
    </section>
  );
}
