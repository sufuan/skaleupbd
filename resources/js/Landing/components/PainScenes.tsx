import { useState } from 'react';
import {
  ArrowLeftRight,
  Bot,
  CheckCircle2,
  FileSpreadsheet,
  Layers,
  MessageSquareOff,
  PhoneOff,
  ShieldCheck,
  TrendingUp,
  Wallet,
} from 'lucide-react';
import type { Locale } from '../data/scalenowData';
import { PAIN_SCENES, type PainSceneId } from '../utils/journeyAndStages';

interface PainScenesProps {
  locale: Locale;
}

const SCENE_META: Record<
  PainSceneId,
  {
    lossTag: { bn: string; en: string };
    solvedTag: { bn: string; en: string };
    solvedHeadline: { bn: string; en: string };
    solvedLine: { bn: string; en: string };
  }
> = {
  fake_return: {
    lossTag: { bn: '-৳১৩০ পকেট থেকে', en: '-৳130 out of pocket' },
    solvedTag: { bn: 'পাঠানোর আগেই সতর্কতা', en: 'Flagged before shipping' },
    solvedHeadline: {
      bn: 'নিজের courier data দেখেই fake order আলাদা হয়ে যায়',
      en: 'Spot risky COD orders from your own courier history',
    },
    solvedLine: {
      bn: 'Order ঢোকামাত্র আপনার নিজের courier account-এর success rate সামনে আসে, ঝুঁকি থাকলে Hold বা Auto Call-এ যাচাই।',
      en: 'Your own courier success rate appears right beside every new order, hold or verify with Auto Call before shipping.',
    },
  },
  midnight_inbox: {
    lossTag: { bn: 'Order হাতছাড়া', en: 'Lost buyer by morning' },
    solvedTag: { bn: 'তাৎক্ষণিক আসল উত্তর', en: 'Instant stock-verified reply' },
    solvedHeadline: {
      bn: 'রাত ২টাতেও AI আসল stock দেখে দাম ও delivery জানিয়ে order নেয়',
      en: 'AI replies at 2 AM using your real stock and takes the order',
    },
    solvedLine: {
      bn: 'কিছু বানিয়ে বলে না, আসল stock ও delivery charge গুনে উত্তর দেয়। আপনি চাইলে যেকোনো সময় নিজে ঢুকতে পারবেন।',
      en: 'Never invents stock or prices, checks live inventory and delivery fee, with instant human takeover anytime.',
    },
  },
  sheet_chaos: {
    lossTag: { bn: 'ভুল নম্বর ও ৩ বার এন্ট্রি', en: 'Typos & triple entry' },
    solvedTag: { bn: 'এক list-এ সব Courier', en: 'All couriers in one list' },
    solvedHeadline: {
      bn: 'সব order এক list-এ, সেখান থেকেই Pathao, Steadfast booking ও sticker',
      en: 'Every order in one list, book Pathao or Steadfast and print stickers',
    },
    solvedLine: {
      bn: 'Facebook Page, Storefront, WooCommerce বা POS, কোনো copy-paste নাই, parcel পাঠিয়েই status নিজে থেকে আপডেট হয়।',
      en: 'Facebook Page, Storefront, WooCommerce, or POS, zero copy-paste, and courier status syncs back automatically.',
    },
  },
  profit_blind: {
    lossTag: { bn: 'নিট লাভ অজানা', en: 'Net profit unknown' },
    solvedTag: { bn: 'স্বয়ংক্রিয় লাভ-ক্ষতি', en: 'Auto-reconciled ledger' },
    solvedHeadline: {
      bn: 'Delivered বিক্রি, Meta Ad খরচ ও return বাদে আসল লাভ প্রতিদিন সামনে',
      en: 'Delivered sales, Meta ad spend, and return losses reconciled daily',
    },
    solvedLine: {
      bn: 'মাস শেষে খাতা মেলানোর ঝামেলা নাই, courier-এর পাওনা, stock-এর মূল্য আর নিট লাভ এক ড্যাশবোর্ডেই পরিষ্কার।',
      en: 'No month-end guesswork, courier receivables, stock value, and real net profit stay clear every day.',
    },
  },
};

export function PainScenes({ locale }: PainScenesProps) {
  const [solvedMap, setSolvedMap] = useState<Record<PainSceneId, boolean>>({
    fake_return: false,
    midnight_inbox: false,
    sheet_chaos: false,
    profit_blind: false,
  });

  const allSolved = Object.values(solvedMap).every(Boolean);

  const setAllMode = (solved: boolean) => {
    setSolvedMap({
      fake_return: solved,
      midnight_inbox: solved,
      sheet_chaos: solved,
      profit_blind: solved,
    });
  };

  const toggleScene = (id: PainSceneId) => {
    setSolvedMap((prev) => ({ ...prev, [id]: !prev[id] }));
  };

  const renderArtifact = (id: PainSceneId, solved: boolean) => {
    switch (id) {
      case 'fake_return':
        if (solved) {
          return (
            <div className="rounded-xl border border-[#0F8A5F]/35 bg-[#14051A] p-4 text-white">
              <div className="flex items-center justify-between gap-2 border-b border-white/12 pb-2.5 text-[11.5px]">
                <span className="inline-flex items-center gap-1.5 font-mono font-semibold text-[#8CE2BF]">
                  <ShieldCheck className="h-4 w-4 shrink-0" strokeWidth={2} />
                  {locale === 'bn' ? 'COURIER SUCCESS RATE CHECK' : 'COURIER SUCCESS RATE CHECK'}
                </span>
                <span className="font-mono text-[#DFC8EC] tabular-nums">
                  {locale === 'bn' ? '১/৬ · ১৭%' : '1/6 · 17%'}
                </span>
              </div>
              <div className="mt-3 flex items-center justify-between gap-3 text-[12.5px]">
                <div>
                  <div className="text-white/65">
                    {locale === 'bn' ? 'সিস্টেম সিদ্ধান্ত' : 'Order desk action'}
                  </div>
                  <div className="mt-0.5 font-semibold text-white">
                    {locale === 'bn' ? 'পাঠানোর আগেই Hold · Call যাচাই' : 'Held before dispatch · Call check'}
                  </div>
                </div>
                <div className="text-right shrink-0">
                  <div className="text-white/65">{locale === 'bn' ? 'ক্ষতি বাঁচলো' : 'Saved'}</div>
                  <div className="mt-0.5 font-mono text-[14.5px] font-bold text-[#8CE2BF] tabular-nums">
                    {locale === 'bn' ? '+৳১৩০ বাঁচলো' : '+৳130 saved'}
                  </div>
                </div>
              </div>
            </div>
          );
        }
        return (
          <div className="rounded-xl border border-[#411550]/16 bg-white p-4">
            <div className="flex items-center justify-between gap-2 border-b border-dashed border-[#411550]/20 pb-2.5">
              <div className="flex items-center gap-1.5 text-[#411550]">
                <PhoneOff className="h-4 w-4 shrink-0" strokeWidth={2} />
                <span className="font-mono text-[11.5px] font-semibold tracking-wide">
                  COURIER RETURN SLIP
                </span>
              </div>
              <span className="font-mono text-[11px] font-semibold text-[#411550] tabular-nums">
                {locale === 'bn' ? '৩ বার কল · ফোন বন্ধ' : '3 calls · Switched off'}
              </span>
            </div>

            <div className="mt-3 grid grid-cols-2 gap-3 text-[12.5px]">
              <div>
                <div className="text-[#6B5478]">
                  {locale === 'bn' ? 'আগের ইতিহাস (অজানা ছিল)' : 'Past history (unseen)'}
                </div>
                <div className="mt-0.5 font-mono font-semibold text-[#1C0823] tabular-nums">
                  {locale === 'bn' ? '৬টি পার্সেলে ৫টি ফেরত' : '5 returned of 6 parcels'}
                </div>
              </div>
              <div className="text-right">
                <div className="text-[#6B5478]">
                  {locale === 'bn' ? 'সরাসরি লোকসান' : 'Direct pocket loss'}
                </div>
                <div className="mt-0.5 font-mono text-[14.5px] font-bold text-[#411550] tabular-nums">
                  {locale === 'bn' ? '-৳১৩০ Delivery Charge' : '-৳130 Delivery Charge'}
                </div>
              </div>
            </div>
          </div>
        );

      case 'midnight_inbox':
        if (solved) {
          return (
            <div className="rounded-xl border border-[#0F8A5F]/35 bg-[#14051A] p-4 text-white space-y-2">
              <div className="flex items-center justify-between text-[11.5px] border-b border-white/12 pb-2">
                <span className="inline-flex items-center gap-1.5 font-semibold text-[#8CE2BF]">
                  <Bot className="h-3.5 w-3.5 shrink-0" strokeWidth={2} />
                  {locale === 'bn' ? 'AI Page Reply · আসল Stock থেকে' : 'AI Page Reply · Live Stock'}
                </span>
                <span className="font-mono text-[#DFC8EC] tabular-nums">01:42 AM</span>
              </div>
              <div className="flex items-baseline justify-between gap-2 rounded-lg bg-white/8 px-3 py-2 text-[12.5px] text-white/90">
                <span>
                  {locale === 'bn'
                    ? '“ভাই এটা M size আছে? কালকেই পাঠাতে পারবেন?”'
                    : '“Is size M in stock? Can you dispatch tomorrow?”'}
                </span>
                <span className="font-mono text-[10.5px] text-white/55 shrink-0">01:42</span>
              </div>
              <div className="flex items-baseline justify-between gap-2 rounded-lg border border-[#0F8A5F]/40 bg-[#0F8A5F]/18 px-3 py-2 text-[12.5px] text-[#E5F6EE]">
                <span>
                  {locale === 'bn'
                    ? '“M size ৮ পিস আছে। ৳১,৪৫০ + ৳৭০ delivery = ৳১,৫২০। ঠিকানা দিলেই order নিচ্ছি।”'
                    : '“8 pcs of M in stock. ৳1,450 + ৳70 delivery = ৳1,520. Share address to confirm.”'}
                </span>
                <span className="font-mono text-[10.5px] text-[#8CE2BF] shrink-0">01:42</span>
              </div>
            </div>
          );
        }
        return (
          <div className="rounded-xl border border-[#411550]/16 bg-white p-4 space-y-2">
            <div className="flex items-center justify-between text-[11.5px] text-[#6B5478] border-b border-[#EFE8F4] pb-2">
              <span className="inline-flex items-center gap-1.5 font-medium text-[#1C0823]">
                <MessageSquareOff className="h-3.5 w-3.5 text-[#411550]" strokeWidth={2} />
                Facebook Page Inbox
              </span>
              <span className="font-mono tabular-nums">01:42 AM → 09:15 AM</span>
            </div>

            <div className="flex items-baseline justify-between gap-2 rounded-lg bg-[#FAF7FC] px-3 py-2 text-[12.5px] text-[#1C0823]">
              <span>
                {locale === 'bn'
                  ? '“ভাই এটা M size আছে? কালকেই পাঠাতে পারবেন?”'
                  : '“Is size M in stock? Can you dispatch tomorrow?”'}
              </span>
              <span className="font-mono text-[10.5px] text-[#7A6487] shrink-0">01:42</span>
            </div>

            <div className="flex items-baseline justify-between gap-2 rounded-lg bg-[#1C0823] px-3 py-2 text-[12.5px] text-white">
              <span>
                {locale === 'bn'
                  ? '“অন্য পেজ থেকে অর্ডার করে দিয়েছি, লাগবে না।”'
                  : '“Ordered from another page already, thanks.”'}
              </span>
              <span className="font-mono text-[10.5px] text-[#C9A6DF] shrink-0">09:15</span>
            </div>
          </div>
        );

      case 'sheet_chaos':
        if (solved) {
          return (
            <div className="rounded-xl border border-[#0F8A5F]/35 bg-[#14051A] p-4 text-white">
              <div className="flex items-center justify-between gap-2 border-b border-white/12 pb-2 text-[11.5px]">
                <span className="inline-flex items-center gap-1.5 font-semibold text-[#8CE2BF]">
                  <Layers className="h-4 w-4 shrink-0" strokeWidth={2} />
                  {locale === 'bn' ? 'এক ড্যাশবোর্ড · শূন্য Copy-Paste' : 'One Order Desk · Zero Copy-Paste'}
                </span>
                <span className="font-mono text-[#DFC8EC]">Pathao · Steadfast</span>
              </div>
              <div className="mt-2.5 divide-y divide-white/10 text-[12px]">
                <div className="flex items-center justify-between py-1.5">
                  <span className="text-white/85">
                    {locale === 'bn' ? 'Facebook + Website + POS' : 'Facebook + Website + POS'}
                  </span>
                  <span className="inline-flex items-center gap-1 font-mono font-semibold text-[#8CE2BF]">
                    <CheckCircle2 className="h-3.5 w-3.5" strokeWidth={2} />
                    {locale === 'bn' ? 'এক list-এ' : 'Unified'}
                  </span>
                </div>
                <div className="flex items-center justify-between py-1.5">
                  <span className="text-white/85">
                    {locale === 'bn' ? 'Courier বুকিং, Sticker ও Status' : 'Courier booking, Sticker & Status'}
                  </span>
                  <span className="font-mono font-semibold text-[#8CE2BF]">
                    {locale === 'bn' ? '১ ক্লিকে চালু' : '1-click sync'}
                  </span>
                </div>
              </div>
            </div>
          );
        }
        return (
          <div className="rounded-xl border border-[#411550]/16 bg-white p-4">
            <div className="flex items-center justify-between gap-2 border-b border-[#EFE8F4] pb-2 text-[11.5px]">
              <span className="inline-flex items-center gap-1.5 font-semibold text-[#1C0823]">
                <FileSpreadsheet className="h-4 w-4 text-[#411550]" strokeWidth={2} />
                orders_final_v3_today.xlsx
              </span>
              <span className="font-mono text-[11px] text-[#6B5478]">
                {locale === 'bn' ? '৪টা আলাদা ট্যাব খোলা' : '4 separate tabs open'}
              </span>
            </div>

            <div className="mt-2.5 divide-y divide-[#F1EAF6] font-mono text-[12px]">
              <div className="flex items-center justify-between gap-2 py-1.5 text-[#1C0823]">
                <span>01718-9942… {locale === 'bn' ? '(১ ডিজিট কম)' : '(missing digit)'}</span>
                <span className="text-[#411550] font-semibold">
                  {locale === 'bn' ? 'ভুল নম্বর' : 'Typo'}
                </span>
              </div>
              <div className="flex items-center justify-between gap-2 py-1.5 text-[#4E3A59]">
                <span>{locale === 'bn' ? 'Pathao / Steadfast / RedX আলাদা panel' : 'Separate courier panels'}</span>
                <span className="text-[#411550] font-semibold">
                  {locale === 'bn' ? 'Status অজানা' : 'Unsynced'}
                </span>
              </div>
            </div>
          </div>
        );

      case 'profit_blind':
        if (solved) {
          return (
            <div className="rounded-xl border border-[#0F8A5F]/35 bg-[#14051A] p-4 text-white">
              <div className="flex items-center justify-between border-b border-white/12 pb-2 text-[11.5px]">
                <span className="inline-flex items-center gap-1.5 font-semibold text-[#8CE2BF]">
                  <TrendingUp className="h-4 w-4 shrink-0" strokeWidth={2} />
                  {locale === 'bn' ? 'দৈনিক লাভ-ক্ষতি খাতা' : 'Live Profit Ledger'}
                </span>
                <span className="font-mono text-[#DFC8EC]">
                  {locale === 'bn' ? 'নমুনা হিসাব' : 'Sample view'}
                </span>
              </div>
              <div className="mt-2.5 space-y-1.5 text-[12.5px]">
                <div className="flex items-center justify-between text-white/80">
                  <span>{locale === 'bn' ? 'Meta Ad খরচ + Courier ও Return' : 'Meta Ad + Courier & Returns'}</span>
                  <span className="font-mono text-[#DFC8EC]">
                    {locale === 'bn' ? 'স্বয়ংক্রিয় সমন্বয়' : 'Auto-deducted'}
                  </span>
                </div>
                <div className="flex items-center justify-between border-t border-white/12 pt-2 font-semibold">
                  <span className="text-white">{locale === 'bn' ? 'আসল নিট লাভ' : 'Real net profit'}</span>
                  <span className="font-mono text-[14.5px] font-bold text-[#8CE2BF]">
                    {locale === 'bn' ? 'প্রতিদিন পরিষ্কার' : 'Clear every day'}
                  </span>
                </div>
              </div>
            </div>
          );
        }
        return (
          <div className="rounded-xl border border-[#411550]/16 bg-white p-4">
            <div className="flex items-center justify-between border-b border-[#EFE8F4] pb-2 text-[11.5px]">
              <span className="inline-flex items-center gap-1.5 font-semibold text-[#1C0823]">
                <Wallet className="h-4 w-4 text-[#411550]" strokeWidth={2} />
                {locale === 'bn' ? 'মাস শেষের খাতা' : 'Month-end notebook'}
              </span>
              <span className="font-mono text-[11px] text-[#6B5478]">
                {locale === 'bn' ? 'হিসাব মেলেনি' : 'Unreconciled'}
              </span>
            </div>

            <div className="mt-2.5 space-y-1.5 text-[12.5px]">
              <div className="flex items-center justify-between text-[#4E3A59]">
                <span>{locale === 'bn' ? 'Meta Ad খরচ বনাম আসল order' : 'Meta Ad spend vs. real orders'}</span>
                <span className="font-mono text-[#1C0823]">???</span>
              </div>
              <div className="flex items-center justify-between border-t border-dashed border-[#411550]/25 pt-2 font-semibold text-[#411550]">
                <span>{locale === 'bn' ? 'এই মাসে নিট লাভ কত হলো?' : 'Actual net profit this month?'}</span>
                <span className="font-mono text-[14px] font-bold">
                  {locale === 'bn' ? 'সঠিক জানা নাই' : 'Unknown'}
                </span>
              </div>
            </div>
          </div>
        );
    }
  };

  return (
    <section
      id="pain-points"
      aria-labelledby="pain-scenes-heading"
      className="relative scroll-mt-20 bg-white py-16 sm:py-22 lg:py-26 border-t border-[#411550]/10"
    >
      <div className="mx-auto max-w-[1360px] px-4 sm:px-6 lg:px-8">
        {/* Header + Unmistakable Reality vs Scalenow Bd Switch */}
        <div className="flex flex-col lg:flex-row lg:items-end justify-between gap-6 pb-9 sm:pb-11">
          <div className="max-w-3xl">
            <div className="flex items-center gap-3 text-[13px] font-medium text-[#5A3F68]">
              <span>
                {locale === 'bn'
                  ? 'প্রতিদিন ৫০ থেকে ৩০০ order সামলানো seller-দের ২৪ ঘণ্টার বাস্তব চিত্র'
                  : '24-hour reality for sellers handling 50 to 300 orders a day'}
              </span>
            </div>
            <h2
              id="pain-scenes-heading"
              className="mt-3.5 text-[1.9rem] sm:text-[2.55rem] lg:text-[2.95rem] font-bold leading-[1.12] tracking-[-0.025em] text-[#1C0823]"
            >
              {locale === 'bn'
                ? 'বিক্রি বাড়ছে, তবু দিনের শেষে টাকা আর সময় দুটোই হারায় কোথায়?'
                : 'Orders keep coming, so where do your time and margin disappear?'}
            </h2>
          </div>

          {/* Clear Global Before / After Mode Switch */}
          <div
            role="group"
            aria-label={locale === 'bn' ? 'বাস্তবতা বনাম সমাধান' : 'Current reality vs Scalenow Bd'}
            className="inline-flex w-full sm:w-auto self-start lg:self-end rounded-xl border border-[#411550]/18 bg-[#FAF7FC] p-1"
          >
            <button
              type="button"
              onClick={() => setAllMode(false)}
              aria-pressed={!allSolved}
              className={`flex-1 sm:flex-initial min-h-10 rounded-lg px-4 py-2 text-[13px] sm:text-[13.5px] font-semibold transition-colors ${
                !allSolved
                  ? 'bg-[#411550] text-white shadow-sm'
                  : 'text-[#4E3A59] hover:text-[#1C0823]'
              }`}
            >
              {locale === 'bn' ? 'এখনকার বাস্তবতা' : 'Today’s Reality'}
            </button>
            <button
              type="button"
              onClick={() => setAllMode(true)}
              aria-pressed={allSolved}
              className={`flex-1 sm:flex-initial min-h-10 rounded-lg px-4 py-2 text-[13px] sm:text-[13.5px] font-semibold transition-colors ${
                allSolved
                  ? 'bg-[#0F8A5F] text-white shadow-sm'
                  : 'text-[#4E3A59] hover:text-[#1C0823]'
              }`}
            >
              {locale === 'bn' ? 'Scalenow Bd-এ একই মুহূর্ত' : 'Same Moment in Scalenow Bd'}
            </button>
          </div>
        </div>

        {/* Always-Visible 4-Scene 24-Hour Reality Grid (Zero Hidden Content, Zero Empty Voids) */}
        <div
          data-testid="pain-scenes-grid"
          className="grid grid-cols-1 lg:grid-cols-2 gap-5 sm:gap-6"
        >
          {PAIN_SCENES.map((scene) => {
            const solved = solvedMap[scene.id];
            const meta = SCENE_META[scene.id];

            return (
              <article
                key={scene.id}
                data-testid={`pain-scene-${scene.id}`}
                data-solved={solved}
                className={`group flex flex-col justify-between rounded-2xl border p-5 sm:p-6 transition-all duration-300 ${
                  solved
                    ? 'border-[#0F8A5F]/45 bg-[#1C0823] text-white shadow-[0_24px_56px_-28px_rgba(28,8,35,0.55)]'
                    : 'border-[#411550]/16 bg-[#FAF7FC] text-[#1C0823] hover:border-[#411550]/35'
                }`}
              >
                <div>
                  {/* Top Time & Impact Strip */}
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="flex items-center gap-2.5">
                      <span
                        className={`inline-flex h-7 w-7 items-center justify-center rounded-lg font-mono text-[12px] font-bold tabular-nums ${
                          solved
                            ? 'bg-[#0F8A5F] text-white'
                            : 'bg-[#411550] text-white'
                        }`}
                      >
                        {scene.index}
                      </span>
                      <span
                        className={`font-mono text-[12.5px] font-semibold tabular-nums ${
                          solved ? 'text-[#DFC8EC]' : 'text-[#411550]'
                        }`}
                      >
                        {scene.clock[locale]}
                      </span>
                      <span
                        aria-hidden="true"
                        className={solved ? 'text-white/25' : 'text-[#411550]/25'}
                      >
                        ·
                      </span>
                      <span
                        className={`text-[12.5px] font-medium ${
                          solved ? 'text-white/80' : 'text-[#5A4566]'
                        }`}
                      >
                        {scene.shortTitle[locale]}
                      </span>
                    </div>

                    <span
                      className={`font-mono text-[11.5px] font-semibold px-2.5 py-1 rounded-md ${
                        solved
                          ? 'bg-[#0F8A5F]/20 text-[#8CE2BF] border border-[#0F8A5F]/35'
                          : 'bg-white text-[#411550] border border-[#411550]/16'
                      }`}
                    >
                      {solved ? meta.solvedTag[locale] : meta.lossTag[locale]}
                    </span>
                  </div>

                  {/* Scene Headline & 1-line Concrete Story */}
                  <h3
                    className={`mt-4 text-[1.22rem] sm:text-[1.35rem] font-bold leading-[1.28] tracking-[-0.015em] ${
                      solved ? 'text-white' : 'text-[#1C0823]'
                    }`}
                  >
                    {solved ? meta.solvedHeadline[locale] : scene.headline[locale]}
                  </h3>

                  <p
                    className={`mt-2 text-[14px] leading-relaxed ${
                      solved ? 'text-[#DFC8EC]' : 'text-[#4E3A59]'
                    }`}
                  >
                    {solved ? meta.solvedLine[locale] : scene.realityLine[locale]}
                  </p>
                </div>

                {/* Dense Real-World Visual Artifact + Clear Individual Flip Bar */}
                <div className="mt-5 space-y-3">
                  {renderArtifact(scene.id, solved)}

                  <button
                    type="button"
                    onClick={() => toggleScene(scene.id)}
                    aria-pressed={solved}
                    className={`flex w-full min-h-10 items-center justify-between gap-2 rounded-xl border px-3.5 py-2 text-[13px] font-semibold transition-colors ${
                      solved
                        ? 'border-white/15 bg-white/8 text-[#8CE2BF] hover:bg-white/14'
                        : 'border-[#411550]/18 bg-white text-[#411550] hover:bg-[#411550] hover:text-white'
                    }`}
                  >
                    <span>
                      {solved
                        ? locale === 'bn'
                          ? 'আগের সমস্যার ছবিটা আবার দেখুন'
                          : 'Switch back to today’s problem'
                        : locale === 'bn'
                          ? 'Scalenow Bd-এ এই মুহূর্তটা কীভাবে বদলায় দেখুন'
                          : 'See how Scalenow Bd fixes this moment'}
                    </span>
                    <ArrowLeftRight className="h-4 w-4 shrink-0" strokeWidth={2} />
                  </button>
                </div>
              </article>
            );
          })}
        </div>
      </div>
    </section>
  );
}
