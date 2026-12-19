import { getLocale } from './i18n';

const BN_DIGITS = ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'];

export const toLocaleDigits = (val) => {
    const str = String(val ?? '');
    return getLocale() === 'bn'
        ? str.replace(/\d/g, (ch) => BN_DIGITS[Number(ch)])
        : str;
};

// The one taka formatter for every page: ৳ + en-IN digit grouping, localized digits in Bangla.
export const tk = (n) => toLocaleDigits(`৳${Number(n || 0).toLocaleString('en-IN')}`);

