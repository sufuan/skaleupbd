import { PACKAGES, type Locale, type PackagePlan } from '../data/scalenowData';

const BN_DIGITS = ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'] as const;

export function toBengaliDigits(value: string | number): string {
  return String(value).replace(/\d/g, (digit) => BN_DIGITS[Number(digit)]);
}

export function formatNumber(value: number, locale: Locale): string {
  const formatted = new Intl.NumberFormat('en-IN').format(value);
  return locale === 'bn' ? toBengaliDigits(formatted) : formatted;
}

export function formatBdt(amount: number, locale: Locale): string {
  return `৳${formatNumber(amount, locale)}`;
}

export function getPerOrderCost(pack: Pick<PackagePlan, 'priceBdt' | 'points'>): number {
  if (pack.points <= 0) {
    return 0;
  }
  return Number((pack.priceBdt / pack.points).toFixed(2));
}

export function formatPerOrderCost(
  pack: Pick<PackagePlan, 'priceBdt' | 'points'>,
  locale: Locale,
): string {
  const cost = getPerOrderCost(pack).toFixed(2);
  return `৳${locale === 'bn' ? toBengaliDigits(cost) : cost}`;
}

/**
 * Returns the lowest-cost pack whose points cover the requested order volume.
 * If the requested order count exceeds every single pack, returns the largest wallet pack.
 */
export function recommendPack(
  monthlyOrders: number,
  plans: PackagePlan[] = PACKAGES,
): PackagePlan {
  const safeOrders = Math.max(1, Math.floor(Number.isFinite(monthlyOrders) ? monthlyOrders : 1));
  const sortedByPrice = [...plans].sort((a, b) => a.priceBdt - b.priceBdt);
  const matching = sortedByPrice.find((pack) => pack.points >= safeOrders);
  return matching ?? sortedByPrice[sortedByPrice.length - 1];
}
