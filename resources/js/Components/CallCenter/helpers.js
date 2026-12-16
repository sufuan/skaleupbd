import { getLocale, t } from '@/lib/i18n';

const BN_DIGITS = ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'];

export const isBn = () => getLocale() === 'bn';

/** Format digits in Bengali when active header locale is বাংলা, else standard ASCII digits. */
export function d(val) {
    const str = String(val ?? 0);
    return isBn() ? str.replace(/\d/g, (x) => BN_DIGITS[Number(x)]) : str;
}

/** Money formatter matching prototype: '৳' + comma-grouped digits (or Bengali digits when bn? Prototype uses '৳'+Number(n).toLocaleString('en-US')). */
export function money(val) {
    return '৳' + Math.round(Number(val) || 0).toLocaleString('en-US');
}

export function hrs(minutes) {
    const h = (Number(minutes) || 0) / 60;
    const rounded = h < 10 ? Math.round(h * 10) / 10 : Math.round(h);
    return d(rounded);
}

/** Human relative time from minutes ago, matching `ago(m)` in call-center-seller.html. */
export function ago(mins) {
    const m = Math.max(0, Math.round(Number(mins) || 0));
    const bn = isBn();
    if (m < 1) return bn ? 'এইমাত্র' : 'just now';
    if (m < 60) return `${d(m)}${bn ? ' মিনিট আগে' : ' min ago'}`;
    if (m < 1440) return `${d(Math.round(m / 60))}${bn ? ' ঘণ্টা আগে' : ' h ago'}`;
    if (m < 10080) return `${d(Math.round(m / 1440))}${bn ? ' দিন আগে' : ' d ago'}`;
    return `${d(Math.round(m / 10080))}${bn ? ' সপ্তাহ আগে' : ' wk ago'}`;
}

/** Duration formatter matching `dur(s)` in call-center-seller.html. */
export function dur(seconds) {
    const s = Number(seconds) || 0;
    if (!s) return '—';
    if (s < 60) return `${d(s)}${isBn() ? ' সেকেন্ড' : ' sec'}`;
    return `${d(Math.round(s / 60))}${isBn() ? ' মিনিট' : ' min'}`;
}

export function fmtTimer(sec) {
    const s = Math.max(0, Math.floor(Number(sec) || 0));
    return `${String(Math.floor(s / 60)).padStart(2, '0')}:${String(s % 60).padStart(2, '0')}`;
}

export function normalizeBdPhone(raw) {
    return String(raw || '')
        .trim()
        .replace(/[০-৯]/g, (ch) => String('০১২৩৪৫৬৭৮৯'.indexOf(ch)))
        .replace(/[-\s]/g, '');
}

export function isValidBdPhone(raw) {
    return /^01\d{9}$/.test(normalizeBdPhone(raw));
}

/** Translate known Bengali prototype feature/package names when English locale is selected. */
const DYNAMIC_EN = {
    'স্মল': 'Small',
    'মিডিয়াম': 'Medium',
    'আরও বেশি স্টাফ': 'More staff',
    '৩ জন স্টাফ পর্যন্ত': 'Up to 3 staff',
    '১০ জন স্টাফ পর্যন্ত': 'Up to 10 staff',
    '১০ জনের বেশি স্টাফ': 'More than 10 staff',
    'অর্ডার কল ও কলব্যাক': 'Order calls & callbacks',
    'স্টাফ ও মালিকের রিপোর্ট': 'Staff & owner reports',
    'আপনার প্রয়োজন অনুযায়ী প্যাকেজ': 'Custom package for your needs',
    'প্যাকেজ ঠিকমতো সামলেছে': 'Handled package properly',
    'কথার সুর': 'Tone of voice',
    'উন্নতি দরকার': 'Needs improvement',
    'দোষ কুরিয়ারের': 'Courier fault',
};

export function trDynamic(label) {
    if (!label) return '';
    if (isBn()) return label;
    return DYNAMIC_EN[label] || t(label);
}
