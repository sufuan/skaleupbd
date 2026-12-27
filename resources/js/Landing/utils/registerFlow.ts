import { ONBOARDING_FEE_BDT } from '../data/scalenowData';

export interface RegisterFormState {
  packId: string;
  ownerName: string;
  shopName: string;
  email: string;
  phone: string;
  password: string;
  passwordConfirmation: string;
  websiteMode: 'has_website' | 'need_storefront';
  websiteUrl: string;
  couriers: string[];
  paymentMethod: string;
  senderNumber: string;
  trxId: string;
}

export interface RegisterValidationErrors {
  ownerName?: string;
  shopName?: string;
  email?: string;
  phone?: string;
  password?: string;
  passwordConfirmation?: string;
  paymentMethod?: string;
  senderNumber?: string;
  trxId?: string;
}

export function normalizeBdPhone(raw: string): string {
  const digits = raw.replace(/[^\d+]/g, '');
  if (digits.startsWith('+880')) {
    return `0${digits.slice(4)}`;
  }
  if (digits.startsWith('880') && digits.length === 13) {
    return `0${digits.slice(3)}`;
  }
  return digits.replace(/^\+/, '');
}

export function isValidBangladeshPhone(raw: string): boolean {
  const normalized = normalizeBdPhone(raw.trim());
  return /^01[3-9]\d{8}$/.test(normalized);
}

export function isValidEmail(raw: string): boolean {
  return /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(raw.trim());
}

export function validateRegisterAccount(
  input: Pick<RegisterFormState, 'ownerName' | 'shopName' | 'email' | 'phone' | 'password' | 'passwordConfirmation'>,
): RegisterValidationErrors {
  const errors: RegisterValidationErrors = {};

  if (input.ownerName.trim().length < 2) {
    errors.ownerName = 'ownerName';
  }
  if (input.shopName.trim().length < 2) {
    errors.shopName = 'shopName';
  }
  if (!isValidEmail(input.email)) {
    errors.email = 'email';
  }
  if (!isValidBangladeshPhone(input.phone)) {
    errors.phone = 'phone';
  }
  if (input.password.length < 8) {
    errors.password = 'password';
  }

  if (input.passwordConfirmation !== input.password) errors.passwordConfirmation='passwordConfirmation';
  return errors;
}

export function slugifyShopSubdomain(shopName: string): string {
  const cleaned = shopName
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, 28);
  return cleaned || 'my-shop';
}

export function computeFirstPaymentTotal(
  packPriceBdt: number,
  onboardingFeeBdt: number = ONBOARDING_FEE_BDT,
): number {
  return Math.max(0, packPriceBdt) + Math.max(0, onboardingFeeBdt);
}

/* Section 9: Illustrative shop ledger window data for interactive graph */
export interface DailyLedgerPoint {
  labelBn: string;
  labelEn: string;
  adSpend: number;
  deliveredRevenue: number;
  netProfit: number;
  orders: number;
}

export const LEDGER_WINDOWS: Record<'7d' | '30d', DailyLedgerPoint[]> = {
  '7d': [
    { labelBn: 'শনি', labelEn: 'Sat', adSpend: 3200, deliveredRevenue: 24500, netProfit: 6100, orders: 18 },
    { labelBn: 'রবি', labelEn: 'Sun', adSpend: 3800, deliveredRevenue: 29800, netProfit: 7400, orders: 22 },
    { labelBn: 'সোম', labelEn: 'Mon', adSpend: 3500, deliveredRevenue: 27400, netProfit: 6850, orders: 20 },
    { labelBn: 'মঙ্গল', labelEn: 'Tue', adSpend: 4200, deliveredRevenue: 34200, netProfit: 8600, orders: 25 },
    { labelBn: 'বুধ', labelEn: 'Wed', adSpend: 3900, deliveredRevenue: 31600, netProfit: 7900, orders: 23 },
    { labelBn: 'বৃহঃ', labelEn: 'Thu', adSpend: 4600, deliveredRevenue: 38900, netProfit: 9850, orders: 29 },
    { labelBn: 'শুক্র', labelEn: 'Fri', adSpend: 5100, deliveredRevenue: 43200, netProfit: 11200, orders: 32 },
  ],
  '30d': [
    { labelBn: 'সপ্তাহ ১', labelEn: 'Wk 1', adSpend: 24500, deliveredRevenue: 192000, netProfit: 47200, orders: 142 },
    { labelBn: 'সপ্তাহ ২', labelEn: 'Wk 2', adSpend: 27800, deliveredRevenue: 224000, netProfit: 56100, orders: 165 },
    { labelBn: 'সপ্তাহ ৩', labelEn: 'Wk 3', adSpend: 29200, deliveredRevenue: 241000, netProfit: 61400, orders: 178 },
    { labelBn: 'সপ্তাহ ৪', labelEn: 'Wk 4', adSpend: 33400, deliveredRevenue: 279000, netProfit: 72800, orders: 206 },
  ],
};

export function summarizeLedgerWindow(points: DailyLedgerPoint[]) {
  return points.reduce(
    (acc, item) => ({
      adSpend: acc.adSpend + item.adSpend,
      deliveredRevenue: acc.deliveredRevenue + item.deliveredRevenue,
      netProfit: acc.netProfit + item.netProfit,
      orders: acc.orders + item.orders,
    }),
    { adSpend: 0, deliveredRevenue: 0, netProfit: 0, orders: 0 },
  );
}
