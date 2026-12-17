import { useState } from 'react';
import {
  Calculator,
  Check,
  CheckCircle2,
  Database,
  MessageSquare,
  PackageX,
  ShieldCheck,
  UserCheck,
  X,
} from 'lucide-react';
import type { Locale } from '../data/scalenowData';
import {
  AI_SAMPLE_INVENTORY,
  canAiAcceptOrder,
  transitionRuleApproval,
  verifyCodTotal,
  type AiScenarioId,
  type RuleApprovalStatus,
} from '../utils/journeyAndStages';
import { formatBdt, toBengaliDigits } from '../utils/pricing';

interface AiReplyStageProps {
  locale: Locale;
}

export function AiReplyStage({ locale }: AiReplyStageProps) {
  const [scenario, setScenario] = useState<AiScenarioId>('in_stock_order');
  const [humanTakeover, setHumanTakeover] = useState(false);
  const [ruleStatus, setRuleStatus] = useState<RuleApprovalStatus>('pending');

  const checkedSku =
    scenario === 'out_of_stock_guard'
      ? AI_SAMPLE_INVENTORY.find((s) => s.size === 'XL')!
      : AI_SAMPLE_INVENTORY.find((s) => s.size === 'L')!;

  const canOrder = canAiAcceptOrder(checkedSku.stock);
  const verifiedTotal = verifyCodTotal(checkedSku.priceBdt, 70);

  return (
    <section
      id="ai-reply"
      aria-labelledby="ai-reply-heading"
      className="relative bg-white py-16 sm:py-22 lg:py-28 border-t border-[#411550]/10"
    >
      <div className="mx-auto max-w-[1360px] px-4 sm:px-6 lg:px-8">
        {/* Editorial Heading */}
        <div className="grid grid-cols-1 lg:grid-cols-12 items-end gap-8 pb-10">
          <div className="lg:col-span-7">
            <div className="flex items-center gap-3 text-[13px] font-medium text-[#5A3F68]">
              <span>
                {locale === 'bn'
                  ? 'Facebook Page Message ও Comment এক Inbox-এ'
                  : 'Facebook Page Messages & Comments in One Inbox'}
              </span>
            </div>
            <h2
              id="ai-reply-heading"
              className="mt-4 text-[1.95rem] sm:text-[2.6rem] lg:text-[3rem] font-bold leading-[1.12] tracking-[-0.025em] text-[#1C0823]"
            >
              {locale === 'bn'
                ? 'AI উত্তর দেবে আপনার আসল stock দেখে, আন্দাজে কিছু বানিয়ে না'
                : 'AI replies from your real inventory, never making up answers'}
            </h2>
          </div>

          <div className="lg:col-span-5">
            <p className="text-[15.5px] leading-relaxed text-[#4E3A59]">
              {locale === 'bn'
                ? 'Stock শেষ হলে order নেয় না, টাকার হিসাব পাঠানোর আগে আবার মিলিয়ে দেখে। আর আপনার approve ছাড়া কোনো নিয়ম চালু হয় না।'
                : 'Refuses orders when stock hits zero, double-checks totals before replying, and activates zero rules without your explicit approval.'}
            </p>
          </div>
        </div>

        {/* Interactive 3-Scenario Glass-Box Switcher */}
        <div
          role="tablist"
          aria-label={locale === 'bn' ? 'AI উত্তর পরীক্ষা' : 'AI reply test scenarios'}
          className="inline-flex flex-wrap items-center gap-2 rounded-xl border border-[#411550]/14 bg-[#FAF7FC] p-1.5"
        >
          {(
            [
              {
                id: 'in_stock_order',
                bn: '০১ · Stock আছে → Order',
                en: '01 · In Stock → Order',
              },
              {
                id: 'out_of_stock_guard',
                bn: '০২ · Stock শেষ (Order নেয় না)',
                en: '02 · Out of Stock Guard',
              },
              {
                id: 'rule_approval',
                bn: '০৩ · নিয়ম সাজেশন ও Approve',
                en: '03 · Rule Approval Gate',
              },
            ] as const
          ).map((tab) => {
            const active = scenario === tab.id;
            return (
              <button
                key={tab.id}
                type="button"
                role="tab"
                aria-selected={active}
                onClick={() => {
                  setScenario(tab.id);
                  setHumanTakeover(false);
                }}
                className={`min-h-10 rounded-lg px-4 py-2 text-[13.5px] font-semibold transition-colors whitespace-nowrap focus-visible:outline-2 focus-visible:outline-[#411550] ${
                  active
                    ? 'bg-[#411550] text-white'
                    : 'text-[#4E3A59] hover:text-[#1C0823] hover:bg-white'
                }`}
              >
                {locale === 'bn' ? tab.bn : tab.en}
              </button>
            );
          })}
        </div>

        {/* Split Glass-Box Stage: Left Customer Chat + Right Behind-the-Curtain Truth */}
        <div
          data-testid="ai-reply-stage"
          data-scenario={scenario}
          className="mt-6 grid grid-cols-1 lg:grid-cols-12 gap-6 items-stretch"
        >
          {/* Left: Live Facebook Page Inbox Conversation (7 cols) */}
          <div className="lg:col-span-7 flex flex-col justify-between rounded-2xl border border-[#411550]/16 bg-[#FAF7FC] p-5 sm:p-6">
            <div>
              {/* Inbox Top Bar with Live Human Takeover Button */}
              <div className="flex flex-wrap items-center justify-between gap-3 border-b border-[#411550]/12 pb-4">
                <div className="flex items-center gap-2.5">
                  <div className="flex h-9 w-9 items-center justify-center rounded-xl bg-[#411550] text-white shrink-0">
                    <MessageSquare className="h-4.5 w-4.5" strokeWidth={1.9} />
                  </div>
                  <div>
                    <div className="text-[14.5px] font-bold text-[#1C0823]">
                      {locale === 'bn' ? 'সাদিয়া ইসলাম · Facebook Page' : 'Sadia Islam · Facebook Page'}
                    </div>
                    <div className="text-[12px] text-[#5B4566]">
                      {humanTakeover
                        ? locale === 'bn'
                          ? 'মানুষ মাঝখানে ঢুকেছে, AI এখন থামানো'
                          : 'Human agent stepped in, AI paused'
                        : locale === 'bn'
                          ? 'AI আসল inventory দেখে উত্তর দিচ্ছে'
                          : 'AI replying with live inventory check'}
                    </div>
                  </div>
                </div>

                <button
                  type="button"
                  onClick={() => setHumanTakeover((prev) => !prev)}
                  aria-pressed={humanTakeover}
                  className={`inline-flex min-h-10 items-center gap-1.5 rounded-lg border px-3.5 py-2 text-[12.5px] font-semibold transition-colors whitespace-nowrap ${
                    humanTakeover
                      ? 'border-[#0F8A5F] bg-[#E5F6EE] text-[#0B6E4B]'
                      : 'border-[#411550]/25 bg-white text-[#411550] hover:bg-[#F4EEF8]'
                  }`}
                >
                  <UserCheck className="h-4 w-4 shrink-0" strokeWidth={2} />
                  <span>
                    {humanTakeover
                      ? locale === 'bn'
                        ? 'AI আবার চালু করুন'
                        : 'Resume AI'
                      : locale === 'bn'
                        ? 'মাঝখানে নিজে ঢুকুন'
                        : 'Step in manually'}
                  </span>
                </button>
              </div>

              {/* Conversation Transcript */}
              <div key={`${scenario}-${humanTakeover}`} className="mt-5 space-y-3.5 animate-card-in">
                {scenario === 'in_stock_order' && (
                  <>
                    <div className="max-w-[85%] rounded-2xl rounded-tl-sm border border-[#411550]/10 bg-white px-4 py-3 text-[14px] text-[#1C0823]">
                      {locale === 'bn'
                        ? 'ভাই Cotton Panjabi L size আছে? দাম আর ঢাকায় delivery charge কত?'
                        : 'Hi, is Cotton Panjabi size L in stock? What is the price and Dhaka delivery charge?'}
                    </div>

                    <div className="ml-auto max-w-[88%] rounded-2xl rounded-tr-sm bg-[#411550] px-4 py-3 text-[14px] text-white">
                      {locale === 'bn'
                        ? 'জ্বি, Cotton Panjabi (L size) ১৪ পিস stock-এ আছে। দাম ৳১,৪৫০ + ঢাকায় delivery ৳৭০ = মোট ৳১,৫২০। আপনার নাম, নম্বর আর ঠিকানা দিলে order confirm করে দিচ্ছি।'
                        : 'Yes, 14 pcs of Cotton Panjabi (size L) are in stock. Price ৳1,450 + Dhaka delivery ৳70 = total ৳1,520. Share your name, phone, and address to confirm.'}
                    </div>

                    <div className="max-w-[85%] rounded-2xl rounded-tl-sm border border-[#411550]/10 bg-white px-4 py-3 text-[14px] text-[#1C0823]">
                      {locale === 'bn'
                        ? 'সাদিয়া ইসলাম, ০১৭১২-XXXXXX, বাসা ১২, রোড ৫, ধানমন্ডি।'
                        : 'Sadia Islam, 01712-XXXXXX, House 12, Road 5, Dhanmondi.'}
                    </div>

                    <div className="ml-auto max-w-[88%] rounded-2xl rounded-tr-sm border border-[#0F8A5F]/35 bg-[#E5F6EE] px-4 py-3 text-[14px] text-[#0B6E4B] font-medium">
                      <span className="inline-flex items-center gap-1.5">
                        <CheckCircle2 className="h-4 w-4 shrink-0" strokeWidth={2} />
                        <span>
                          {locale === 'bn'
                            ? 'ধন্যবাদ! Order #SN-5109 (৳১,৫২০ COD) তৈরি হয়েছে এবং dashboard-এ যুক্ত হয়েছে।'
                            : 'Thank you! Order #SN-5109 (৳1,520 COD) is created and logged to your dashboard.'}
                        </span>
                      </span>
                    </div>
                  </>
                )}

                {scenario === 'out_of_stock_guard' && (
                  <>
                    <div className="max-w-[85%] rounded-2xl rounded-tl-sm border border-[#411550]/10 bg-white px-4 py-3 text-[14px] text-[#1C0823]">
                      {locale === 'bn'
                        ? 'Cotton Panjabi XL size একটা order নেন, উত্তরা পাঠাতে হবে।'
                        : 'Please place an order for 1 Cotton Panjabi size XL to Uttara.'}
                    </div>

                    <div className="ml-auto max-w-[88%] rounded-2xl rounded-tr-sm bg-[#1C0823] px-4 py-3 text-[14px] text-white">
                      <div className="mb-1.5 inline-flex items-center gap-1.5 text-[11.5px] font-semibold text-[#DFC8EC]">
                        <PackageX className="h-3.5 w-3.5" strokeWidth={2} />
                        <span>
                          {locale === 'bn' ? 'Stock 0: Order নেওয়া বন্ধ' : 'Stock 0: Order Blocked'}
                        </span>
                      </div>
                      <p>
                        {locale === 'bn'
                          ? 'দুঃখিত, এই মুহূর্তে Cotton Panjabi XL size stock শেষ। তাই XL-এর order নিচ্ছি না। তবে M (৯ পিস) আর L (১৪ পিস) আছে, দেখতে চাইলে জানাবেন।'
                          : 'Sorry, Cotton Panjabi size XL is currently out of stock, so I cannot place an order for XL. Sizes M (9 pcs) and L (14 pcs) are available if you would like one.'}
                      </p>
                    </div>
                  </>
                )}

                {scenario === 'rule_approval' && (
                  <>
                    <div className="rounded-xl border border-[#411550]/16 bg-white p-4">
                      <div className="text-[12px] font-semibold text-[#411550]">
                        {locale === 'bn'
                          ? 'আগের chat থেকে AI এই নিয়মটা খুঁজে পেয়েছে'
                          : 'AI drafted this rule from your past replies'}
                      </div>
                      <p className="mt-2 text-[15px] font-semibold text-[#1C0823]">
                        {locale === 'bn'
                          ? '“ঢাকার বাইরে delivery charge ৳১৩০। কোনো advance টাকা লাগে না, পুরোটা Cash on Delivery।”'
                          : '“Outside Dhaka delivery fee is ৳130. No advance payment required, full Cash on Delivery.”'}
                      </p>
                      <div className="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-[#EFE8F4] pt-3.5">
                        <span
                          className={`text-[12.5px] font-semibold ${
                            ruleStatus === 'approved'
                              ? 'text-[#0B6E4B]'
                              : ruleStatus === 'dismissed'
                                ? 'text-[#6B5478]'
                                : 'text-[#411550]'
                          }`}
                        >
                          {ruleStatus === 'approved'
                            ? locale === 'bn'
                              ? 'চালু হয়েছে, আপনার approval-এ যুক্ত'
                              : 'Active, enabled by seller approval'
                            : ruleStatus === 'dismissed'
                              ? locale === 'bn'
                                ? 'বাতিল করা হয়েছে, AI এটি ব্যবহার করবে না'
                                : 'Dismissed, AI will not use this rule'
                              : locale === 'bn'
                                ? 'অপেক্ষমাণ, Approve না করলে চালু হবে না'
                                : 'Pending, inactive until you approve'}
                        </span>

                        <div className="flex items-center gap-2">
                          <button
                            type="button"
                            onClick={() =>
                              setRuleStatus((s) => transitionRuleApproval(s, 'approve'))
                            }
                            className="inline-flex min-h-10 items-center gap-1.5 rounded-lg bg-[#0F8A5F] px-3.5 py-2 text-[13px] font-semibold text-white hover:bg-[#0B6E4B] transition-colors whitespace-nowrap"
                          >
                            <Check className="h-4 w-4" strokeWidth={2.2} />
                            <span>{locale === 'bn' ? 'Approve ও চালু করুন' : 'Approve & enable'}</span>
                          </button>

                          <button
                            type="button"
                            onClick={() =>
                              setRuleStatus((s) => transitionRuleApproval(s, 'dismiss'))
                            }
                            className="inline-flex min-h-10 items-center gap-1.5 rounded-lg border border-[#411550]/20 bg-[#FAF7FC] px-3 py-2 text-[13px] font-semibold text-[#411550] hover:bg-[#F4EEF8] transition-colors whitespace-nowrap"
                          >
                            <X className="h-4 w-4" strokeWidth={2} />
                            <span>{locale === 'bn' ? 'বাতিল' : 'Dismiss'}</span>
                          </button>
                        </div>
                      </div>
                    </div>
                  </>
                )}

                {humanTakeover && (
                  <div className="rounded-xl border border-[#0F8A5F]/40 bg-[#E5F6EE] px-4 py-3 text-[13.5px] font-medium text-[#0B6E4B]">
                    {locale === 'bn'
                      ? 'আপনি এখন সরাসরি এই inbox-এ লিখছেন। চাইলে যেকোনো সময় AI আবার চালু করতে পারবেন।'
                      : 'You are now replying directly in this thread. Resume AI whenever you want.'}
                  </div>
                )}
              </div>
            </div>

            <div className="mt-5 border-t border-[#411550]/10 pt-3.5 text-[12.5px] text-[#5B4566]">
              {locale === 'bn'
                ? 'Page-এর comment আর message দুটোই এই এক inbox-এ আসে।'
                : 'Both Facebook Page comments and inbox messages arrive in this single inbox.'}
            </div>
          </div>

          {/* Right: Behind-the-Curtain Glass-Box Verification Engine (5 cols) */}
          <div className="lg:col-span-5 flex flex-col justify-between rounded-2xl bg-[#1C0823] p-5 sm:p-6 text-white">
            <div className="space-y-5">
              {/* 1. Live Inventory Lookup */}
              <div>
                <div className="flex items-center justify-between text-[12px] font-semibold text-[#DFC8EC]">
                  <span className="inline-flex items-center gap-2">
                    <Database className="h-4 w-4 text-[#8CE2BF]" strokeWidth={2} />
                    {locale === 'bn' ? '১ · আসল Inventory যাচাই' : '1 · Live Inventory Check'}
                  </span>
                  <span className="font-mono text-[11px] text-white/60">Cotton Panjabi</span>
                </div>

                <div className="mt-3 divide-y divide-white/10 rounded-xl border border-white/12 bg-[#260B30]">
                  {AI_SAMPLE_INVENTORY.map((sku) => {
                    const isChecked = sku.size === checkedSku.size;
                    const available = canAiAcceptOrder(sku.stock);
                    return (
                      <div
                        key={sku.size}
                        className={`flex items-center justify-between px-3.5 py-2.5 text-[13px] ${
                          isChecked ? 'bg-[#411550]/80' : ''
                        }`}
                      >
                        <div className="flex items-center gap-2">
                          <span className="font-mono font-bold text-white">Size {sku.size}</span>
                          {isChecked && (
                            <span className="text-[11px] text-[#DFC8EC]">
                              · {locale === 'bn' ? 'এখন যাচাই হলো' : 'checked now'}
                            </span>
                          )}
                        </div>
                        <div className="flex items-center gap-3 font-mono tabular-nums">
                          <span className="text-white/75">{formatBdt(sku.priceBdt, locale)}</span>
                          <span
                            className={`font-semibold ${
                              available ? 'text-[#8CE2BF]' : 'text-[#DFC8EC]'
                            }`}
                          >
                            {available
                              ? locale === 'bn'
                                ? `${toBengaliDigits(sku.stock)} পিস`
                                : `${sku.stock} pcs`
                              : locale === 'bn'
                                ? '০ (শেষ)'
                                : '0 (Out)'}
                          </span>
                        </div>
                      </div>
                    );
                  })}
                </div>
              </div>

              {/* 2. Pre-send Math Double-Check */}
              <div className="rounded-xl border border-white/12 bg-[#260B30] p-4">
                <div className="flex items-center gap-2 text-[12px] font-semibold text-[#DFC8EC]">
                  <Calculator className="h-4 w-4 text-[#8CE2BF]" strokeWidth={2} />
                  <span>
                    {locale === 'bn' ? '২ · পাঠানোর আগে টাকার হিসাব যাচাই' : '2 · Pre-Send Total Double-Check'}
                  </span>
                </div>

                {canOrder ? (
                  <div className="mt-2.5 flex items-baseline justify-between font-mono text-[13.5px] tabular-nums">
                    <span className="text-white/80">
                      {formatBdt(checkedSku.priceBdt, locale)} + {formatBdt(70, locale)}
                    </span>
                    <span className="font-bold text-[#8CE2BF]">
                      = {formatBdt(verifiedTotal, locale)} ✓
                    </span>
                  </div>
                ) : (
                  <div className="mt-2.5 text-[13px] font-medium text-[#DFC8EC]">
                    {locale === 'bn'
                      ? 'Stock ০ হওয়ায় checkout ও হিসাব বন্ধ রাখা হয়েছে।'
                      : 'Stock is 0, checkout and total generation blocked.'}
                  </div>
                )}
              </div>
            </div>

            {/* 3. Seller Control Guarantee */}
            <div className="mt-5 border-t border-white/12 pt-4 flex items-start gap-2.5 text-[12.5px] text-[#DFC8EC]">
              <ShieldCheck className="h-4.5 w-4.5 text-[#8CE2BF] shrink-0 mt-0.5" strokeWidth={2} />
              <span>
                {locale === 'bn'
                  ? 'নিয়ম আপনি শেখাবেন, AI সাজেশন দেবে, কিন্তু আপনার approve ছাড়া কিছুই চালু হয় না।'
                  : 'You teach your shop rules and AI suggests improvements, nothing turns on until you approve.'}
              </span>
            </div>
          </div>
        </div>
      </div>
    </section>
  );
}
