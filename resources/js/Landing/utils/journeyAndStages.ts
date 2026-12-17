import type { BilingualText } from '../data/scalenowData';

/* -------------------------------------------------------------------------- */
/* Section 3: Pain Scenes (Seller's Real 24-Hour F-Commerce Struggles)        */
/* -------------------------------------------------------------------------- */

export type PainSceneId = 'fake_return' | 'midnight_inbox' | 'sheet_chaos' | 'profit_blind';

export interface PainScene {
  id: PainSceneId;
  index: string;
  clock: BilingualText;
  shortTitle: BilingualText;
  headline: BilingualText;
  realityLine: BilingualText;
}

export const PAIN_SCENES: PainScene[] = [
  {
    id: 'fake_return',
    index: '01',
    clock: { bn: 'দুপুর ২:১৫', en: '2:15 PM' },
    shortTitle: { bn: 'Fake Order ও Return', en: 'Fake Orders & Returns' },
    headline: {
      bn: 'Customer phone ধরে না, delivery charge নিজের পকেট থেকে যায়',
      en: 'Customer ignores the call, delivery fee comes out of your pocket',
    },
    realityLine: {
      bn: 'Order আসার সময় বোঝা যায় না কে আসল ক্রেতা, আর কে আগেও ৫ বার parcel ফেরত দিয়েছে।',
      en: 'When an order lands, you cannot tell a real buyer from someone who returned 5 parcels before.',
    },
  },
  {
    id: 'midnight_inbox',
    index: '02',
    clock: { bn: 'রাত ১:৪২', en: '1:42 AM' },
    shortTitle: { bn: 'রাতের Message', en: 'Midnight Messages' },
    headline: {
      bn: 'রাতে reply দিতে দেরি হলেই সকাল হওয়ার আগে customer অন্য দোকানে',
      en: 'Slow replies at night send ready buyers straight to another page',
    },
    realityLine: {
      bn: 'সারাদিন parcel সামলে রাত ২টায় জেগে দাম আর stock জানানো সম্ভব না, order হাতছাড়া হয়।',
      en: 'After packing parcels all day, replying with prices and stock at 2 AM is impossible.',
    },
  },
  {
    id: 'sheet_chaos',
    index: '03',
    clock: { bn: 'সন্ধ্যা ৭:৩০', en: '7:30 PM' },
    shortTitle: { bn: 'খাতা, Excel ও Panel', en: 'Notebook, Excel & Panels' },
    headline: {
      bn: 'Messenger থেকে Excel, সেখান থেকে courier panel, এক order তিনবার লেখা',
      en: 'Copy from Messenger to Excel to courier panel, typing every order three times',
    },
    realityLine: {
      bn: 'ভুল ফোন নম্বর, হারানো address আর আলাদা courier panel-এ status খুঁজতেই অর্ধেক দিন শেষ।',
      en: 'Wrong phone digits, missed addresses, and checking multiple courier panels eat half the day.',
    },
  },
  {
    id: 'profit_blind',
    index: '04',
    clock: { bn: 'মাসের ৩০ তারিখ', en: 'Day 30 of Month' },
    shortTitle: { bn: 'মাস শেষে লাভ অজানা', en: 'Month-End Profit Blindspot' },
    headline: {
      bn: 'বিক্রি হয়েছে ঠিকই, কিন্তু ad খরচ আর return বাদে আসল লাভ কত, জানা নাই',
      en: 'Sales look busy, yet real profit after ad spend and returns stays unknown',
    },
    realityLine: {
      bn: 'Meta ad-এ কত গেল, courier-এ কত আটকা আর কত return কাটলো, হিসাব মেলে না।',
      en: 'Meta ad spend, pending courier cash, and return losses never add up cleanly in one place.',
    },
  },
];

/* -------------------------------------------------------------------------- */
/* Section 4: Scrollytelling: Journey of One Order (01 -> 06)                */
/* -------------------------------------------------------------------------- */

export type JourneyStepId =
  | 'arrived'
  | 'success_rate'
  | 'call_confirmed'
  | 'courier_booked'
  | 'delivered'
  | 'settled';

export interface JourneyStep {
  id: JourneyStepId;
  index: string;
  stageTag: BilingualText;
  title: BilingualText;
  body: BilingualText;
  statusBadge: string;
}

export const ORDER_JOURNEY_STEPS: JourneyStep[] = [
  {
    id: 'arrived',
    index: '01',
    stageTag: { bn: 'ধাপ ০১ · Order এলো', en: 'Stage 01 · Order Arrives' },
    title: {
      bn: 'যেখান থেকেই order আসুক, সরাসরি এক list-এ',
      en: 'Every channel lands in one single order list',
    },
    body: {
      bn: 'Facebook Page, নিজের website, WooCommerce বা দোকানের POS, নতুন order #SN-5104 সাথে সাথে dashboard-এ ঢুকে পড়ে, হাতে copy-paste লাগে না।',
      en: 'Whether from Facebook Page, your storefront, WooCommerce, or shop POS, #SN-5104 lands directly in your order list with zero copy-pasting.',
    },
    statusBadge: 'Pending',
  },
  {
    id: 'success_rate',
    index: '02',
    stageTag: { bn: 'ধাপ ০২ · Success Rate', en: 'Stage 02 · Success Rate' },
    title: {
      bn: 'নিজের courier account-এর ইতিহাস সাথে সাথেই সামনে',
      en: 'Instant buyer history from your own courier account',
    },
    body: {
      bn: 'Customer-এর নম্বর ধরে আপনার নিজের courier account-এ দেখা যায় আগে কয়টা parcel নিয়েছে আর কয়টা ফেরত দিয়েছে। অন্য কোনো seller-এর data শেয়ার হয় না।',
      en: 'Checks how many parcels this customer accepted vs. returned strictly in your own courier account, never shared with any other seller.',
    },
    statusBadge: '10/11 · 91%',
  },
  {
    id: 'call_confirmed',
    index: '03',
    stageTag: { bn: 'ধাপ ০৩ · Call-এ Confirm', en: 'Stage 03 · Call Confirmed' },
    title: {
      bn: 'Browser বা Auto Call: 1 চাপলেই Ready to Ship',
      en: 'Browser call or auto-call: press 1 for Ready to Ship',
    },
    body: {
      bn: 'ভালো rate থাকলে নিজে থেকেই Ready to Ship হতে পারে, অথবা auto call গিয়ে customer 1 চাপলেই confirm হয়ে যায়। Call-এর record আর recording জমা থাকে।',
      en: 'High-rate orders can auto-advance, or an automated call lets the buyer press 1 to confirm, with every call logged and recorded.',
    },
    statusBadge: 'Ready to Ship',
  },
  {
    id: 'courier_booked',
    index: '04',
    stageTag: { bn: 'ধাপ ০৪ · Courier বুকিং', en: 'Stage 04 · Courier Dispatched' },
    title: {
      bn: 'List থেকেই Pathao বা Steadfast-এ parcel, sticker print',
      en: 'Dispatch to Pathao or Steadfast right from the list',
    },
    body: {
      bn: 'আলাদা courier panel খুলতে হয় না। নিজের connected account-এ parcel পাঠিয়ে সাথে সাথেই barcode sticker আর invoice print করে নিন।',
      en: 'No jumping into separate courier portals. Book directly through your connected courier account and print thermal barcode stickers and invoices.',
    },
    statusBadge: 'Shipped',
  },
  {
    id: 'delivered',
    index: '05',
    stageTag: { bn: 'ধাপ ০৫ · Delivered', en: 'Stage 05 · Delivered' },
    title: {
      bn: 'Delivery হয়ে গেলে status নিজে থেকেই বদলে যায়',
      en: 'Delivery status syncs back automatically',
    },
    body: {
      bn: 'Parcel customer-এর হাতে পৌঁছালে বা ফেরত এলে courier থেকে status সরাসরি dashboard-এ চলে আসে, বারবার tracking link খুলতে হয় না।',
      en: 'Once handed over or returned, the courier status updates straight back to your dashboard automatically.',
    },
    statusBadge: 'Delivered',
  },
  {
    id: 'settled',
    index: '06',
    stageTag: { bn: 'ধাপ ০৬ · টাকার হিসাব', en: 'Stage 06 · Profit Settled' },
    title: {
      bn: 'লাভ-ক্ষতি, courier টাকা আর খরচ, নিজে থেকেই মিলে যায়',
      en: 'Courier cash, product cost & net profit tallied automatically',
    },
    body: {
      bn: 'COD টাকা, product-এর কেনা দাম, courier খরচ আর return-এর ক্ষতি, সব হিসাব আলাদা করে বসে যায়, মাস শেষে খাতা মেলাতে হয় না।',
      en: 'COD collected, product cost, courier fee, and return losses settle automatically so month-end accounting is already done.',
    },
    statusBadge: 'Settled',
  },
];

export interface OrderSettlement {
  codCollected: number;
  productCost: number;
  courierCharge: number;
  netProfit: number;
}

export function computeOrderSettlement(
  codCollected: number,
  productCost: number,
  courierCharge: number,
): OrderSettlement {
  const netProfit = codCollected - productCost - courierCharge;
  return {
    codCollected,
    productCost,
    courierCharge,
    netProfit,
  };
}

/* -------------------------------------------------------------------------- */
/* Section 5: Call Center Pure Helpers                                        */
/* -------------------------------------------------------------------------- */

export type CallConsoleMode = 'auto_call' | 'incoming' | 'recordings';

export function formatCallTimer(seconds: number): string {
  const safe = Math.max(0, Math.floor(seconds));
  const mins = Math.floor(safe / 60);
  const secs = safe % 60;
  return `${String(mins).padStart(2, '0')}:${String(secs).padStart(2, '0')}`;
}

/* -------------------------------------------------------------------------- */
/* Section 6: AI Reply Pure Inventory & Approval Logic                        */
/* -------------------------------------------------------------------------- */

export type AiScenarioId = 'in_stock_order' | 'out_of_stock_guard' | 'rule_approval';

export interface InventorySku {
  size: 'M' | 'L' | 'XL';
  stock: number;
  priceBdt: number;
}

export const AI_SAMPLE_INVENTORY: InventorySku[] = [
  { size: 'M', stock: 9, priceBdt: 1450 },
  { size: 'L', stock: 14, priceBdt: 1450 },
  { size: 'XL', stock: 0, priceBdt: 1450 },
];

export function canAiAcceptOrder(stockCount: number): boolean {
  return stockCount > 0;
}

export function verifyCodTotal(itemPriceBdt: number, deliveryChargeBdt: number): number {
  return Math.max(0, itemPriceBdt) + Math.max(0, deliveryChargeBdt);
}

export type RuleApprovalStatus = 'pending' | 'approved' | 'dismissed';

export function transitionRuleApproval(
  current: RuleApprovalStatus,
  action: 'approve' | 'dismiss' | 'reset',
): RuleApprovalStatus {
  if (action === 'approve') return 'approved';
  if (action === 'dismiss') return 'dismissed';
  return current === 'pending' ? 'pending' : 'pending';
}
