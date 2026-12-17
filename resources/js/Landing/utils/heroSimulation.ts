import type { BilingualText } from '../data/scalenowData';

export type HeroBeatId = 'new_order' | 'success_rate' | 'call_center' | 'ai_reply';

export interface HeroBeatDefinition {
  id: HeroBeatId;
  index: string;
  label: BilingualText;
  caption: BilingualText;
  eventBanner: BilingualText;
  spotlightOrderId: string;
}

export interface SimulatedOrder {
  id: string;
  customer: BilingualText;
  area: BilingualText;
  channel: 'Facebook Page' | 'Storefront' | 'WooCommerce';
  item: string;
  amountBdt: number;
  deliveredCount: number;
  totalParcels: number;
  courier: 'Pathao' | 'Steadfast' | 'RedX' | 'Carrybee';
  baseStatus: 'Pending' | 'Ready to Ship' | 'Shipped' | 'Delivered' | 'Hold';
}

export const HERO_BEATS: HeroBeatDefinition[] = [
  {
    id: 'new_order',
    index: '01',
    label: { bn: 'নতুন Order', en: 'New Order' },
    caption: {
      bn: 'Facebook ও website থেকে COD order সরাসরি list-এ',
      en: 'Facebook & website COD orders land straight in one list',
    },
    eventBanner: {
      bn: 'নতুন order #SN-4821: Facebook Page থেকে যোগ হলো',
      en: 'New order #SN-4821 arrived from Facebook Page',
    },
    spotlightOrderId: '#SN-4821',
  },
  {
    id: 'success_rate',
    index: '02',
    label: { bn: 'Success Rate', en: 'Success Rate' },
    caption: {
      bn: 'নিজের courier data দেখে আসল ও ঝুঁকিপূর্ণ order আলাদা',
      en: 'Checks your own courier history to flag risky COD orders',
    },
    eventBanner: {
      bn: 'নিজের courier হিসাব: #SN-4821 (১৪/১৫ · ৯৩%) · #SN-4819 (১/৬ · ১৭%)',
      en: 'Own courier check: #SN-4821 (14/15 · 93%) · #SN-4819 (1/6 · 17%)',
    },
    spotlightOrderId: '#SN-4819',
  },
  {
    id: 'call_center',
    index: '03',
    label: { bn: 'Call Center', en: 'Call Center' },
    caption: {
      bn: 'Browser-এ auto call: customer 1 চাপলেই confirm',
      en: 'Browser auto-call: customer presses 1 to confirm',
    },
    eventBanner: {
      bn: 'Auto call সম্পন্ন: customer 1 চেপে #SN-4821 confirm করেছেন',
      en: 'Auto-call complete: customer pressed 1 to confirm #SN-4821',
    },
    spotlightOrderId: '#SN-4821',
  },
  {
    id: 'ai_reply',
    index: '04',
    label: { bn: 'AI Reply', en: 'AI Reply' },
    caption: {
      bn: 'আসল stock দেখে দাম, delivery charge আর order নেওয়া',
      en: 'Checks live inventory before replying price & taking COD order',
    },
    eventBanner: {
      bn: 'AI stock যাচাই করে (১৪ পিস আছে) customer-কে ঠিক হিসাব পাঠিয়েছে',
      en: 'AI verified live stock (14 pcs left) and sent exact COD total',
    },
    spotlightOrderId: '#SN-4820',
  },
];

export const SIMULATED_ORDERS: SimulatedOrder[] = [
  {
    id: '#SN-4821',
    customer: { bn: 'আরিফুর রহমান', en: 'Arifur Rahman' },
    area: { bn: 'ধানমন্ডি, ঢাকা', en: 'Dhanmondi, Dhaka' },
    channel: 'Facebook Page',
    item: 'Cotton Panjabi · L',
    amountBdt: 1450,
    deliveredCount: 14,
    totalParcels: 15,
    courier: 'Pathao',
    baseStatus: 'Pending',
  },
  {
    id: '#SN-4820',
    customer: { bn: 'তানিয়া আক্তার', en: 'Tania Akter' },
    area: { bn: 'উত্তরা সেক্টর ৭', en: 'Uttara Sector 7' },
    channel: 'Storefront',
    item: 'Half Silk Sharee',
    amountBdt: 2850,
    deliveredCount: 9,
    totalParcels: 9,
    courier: 'Steadfast',
    baseStatus: 'Shipped',
  },
  {
    id: '#SN-4819',
    customer: { bn: 'মাহমুদুল হাসান', en: 'Mahmudul Hasan' },
    area: { bn: 'আগ্রাবাদ, চট্টগ্রাম', en: 'Agrabad, Chattogram' },
    channel: 'WooCommerce',
    item: 'Leather Wallet · Tan',
    amountBdt: 890,
    deliveredCount: 1,
    totalParcels: 6,
    courier: 'Carrybee',
    baseStatus: 'Hold',
  },
  {
    id: '#SN-4818',
    customer: { bn: 'নুসরাত জাহান', en: 'Nusrat Jahan' },
    area: { bn: 'মিরপুর ১০, ঢাকা', en: 'Mirpur 10, Dhaka' },
    channel: 'Facebook Page',
    item: 'Katan Three-Piece',
    amountBdt: 2100,
    deliveredCount: 7,
    totalParcels: 8,
    courier: 'RedX',
    baseStatus: 'Delivered',
  },
];

export function getNextBeat(current: HeroBeatId): HeroBeatId {
  const idx = HERO_BEATS.findIndex((b) => b.id === current);
  const nextIdx = (idx + 1) % HERO_BEATS.length;
  return HERO_BEATS[nextIdx].id;
}

export function getSuccessRatePercent(delivered: number, total: number): number {
  if (total <= 0) {
    return 0;
  }
  return Math.round((delivered / total) * 100);
}

export type CallKeyChoice = '1' | '2' | null;

/**
 * Derives dynamic status of the spotlighted incoming order across the 4-beat cycle
 * and optional interactive auto-call keypress (1 = Ready to Ship, 2 = Cancelled).
 */
export function deriveOrderStatus(
  order: SimulatedOrder,
  activeBeat: HeroBeatId,
  manualCallKey: CallKeyChoice = null,
): SimulatedOrder['baseStatus'] | 'Cancelled' {
  if (order.id === '#SN-4821') {
    if (manualCallKey === '2') {
      return 'Cancelled';
    }
    if (manualCallKey === '1') {
      return 'Ready to Ship';
    }
    if (activeBeat === 'call_center' || activeBeat === 'ai_reply') {
      return 'Ready to Ship';
    }
    return 'Pending';
  }
  return order.baseStatus;
}

export interface CallModuleState {
  phase: 'standby' | 'ringing' | 'confirmed' | 'cancelled';
  timerText: string;
  keyPressed: CallKeyChoice;
}

export function deriveCallModuleState(
  activeBeat: HeroBeatId,
  manualCallKey: CallKeyChoice = null,
): CallModuleState {
  if (manualCallKey === '2') {
    return {
      phase: 'cancelled',
      timerText: '00:09',
      keyPressed: '2',
    };
  }
  if (manualCallKey === '1' || activeBeat === 'call_center') {
    return {
      phase: 'confirmed',
      timerText: '00:14',
      keyPressed: '1',
    };
  }
  if (activeBeat === 'success_rate') {
    return {
      phase: 'ringing',
      timerText: '00:00',
      keyPressed: null,
    };
  }
  return {
    phase: 'standby',
    timerText: '00:00',
    keyPressed: null,
  };
}
