/**
 * Shared JS Money Formatter & Exact Rounding Engine (Owner Decision 9).
 * Mirrors App\Support\DecimalMoney & App\Support\MoneyFormatter identically:
 * - Precision modes: 'whole' (default, round half away from zero) and 'exact' (2 decimals).
 * - Ledger rows in 'whole' mode show exact decimals but hide '.00' for whole amounts.
 * - Lakh/crore Indian grouping (e.g. 12,34,56,789).
 * - Localized Bangla (০-৯) or English (0-9) digits.
 * - Zero float rounding bugs on edge cases (0.5, 1.5, 2.5, -0.5, 99999.995, crore+).
 */

const BN_DIGITS = ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'];
const BN_TO_EN = { '০': '0', '১': '1', '২': '2', '৩': '3', '৪': '4', '৫': '5', '৬': '6', '৭': '7', '৮': '8', '৯': '9' };

export const MONEY_MODE_WHOLE = 'whole';
export const MONEY_MODE_EXACT = 'exact';

export function normalizePrecisionMode(mode) {
    return mode === MONEY_MODE_EXACT ? MONEY_MODE_EXACT : MONEY_MODE_WHOLE;
}

export function toBanglaDigits(str) {
    return String(str ?? '').replace(/\d/g, (ch) => BN_DIGITS[Number(ch)]);
}

function cleanDecimalString(value) {
    if (value === null || value === undefined || value === '') return '0';
    if (typeof value === 'number') {
        if (!Number.isFinite(value)) return '0';
        // Convert JS float safely (avoid scientific notation)
        return value.toFixed(10).replace(/\.?0+$/, '') || '0';
    }
    let str = String(value)
        .replace(/[৳,\s]/g, '')
        .replace(/[০-৯]/g, (ch) => BN_TO_EN[ch] ?? ch)
        .trim();
    if (str.startsWith('+')) str = str.slice(1);
    if (!/^-?\d+(\.\d+)?$/.test(str)) return '0';
    return str;
}

/**
 * Pure string/BigInt round-half-away-from-zero (exact commercial half-up).
 * Handles arbitrary large numbers (crores+) and exact edges like 0.5, 1.5, 2.5, 99999.995.
 */
export function roundHalfUp(value, precision = 0) {
    const raw = cleanDecimalString(value);
    const neg = raw.startsWith('-');
    const abs = neg ? raw.slice(1) : raw;
    const [intRaw, decRaw = ''] = abs.split('.');
    const intPart = intRaw.replace(/^0+(?=\d)/, '') || '0';

    const scale = Math.max(0, Math.floor(precision));
    const paddedDec = decRaw.padEnd(scale + 1, '0');
    const keptDec = paddedDec.slice(0, scale);
    const nextDigit = Number(paddedDec[scale] || '0');

    let scaled = BigInt(intPart + keptDec);
    if (nextDigit >= 5) {
        scaled += 1n;
    }

    if (scaled === 0n) {
        return scale > 0 ? `0.${'0'.repeat(scale)}` : '0';
    }

    const s = scaled.toString();
    let out;
    if (scale === 0) {
        out = s;
    } else if (s.length <= scale) {
        out = `0.${s.padStart(scale, '0')}`;
    } else {
        out = `${s.slice(0, s.length - scale)}.${s.slice(s.length - scale)}`;
    }

    return neg ? `-${out}` : out;
}

export function groupLakhCrore(digits) {
    const clean = String(digits || '0').replace(/^0+(?=\d)/, '') || '0';
    if (clean.length <= 3) return clean;
    const last3 = clean.slice(-3);
    const rest = clean.slice(0, -3).replace(/\B(?=(\d{2})+(?!\d))/g, ',');
    return `${rest},${last3}`;
}

export function formatMoney(amount, options = {}) {
    const mode = normalizePrecisionMode(options.mode ?? MONEY_MODE_WHOLE);
    const locale = options.locale === 'bn' ? 'bn' : 'en';
    const currency = options.currency ?? true;
    const ledger = Boolean(options.ledger);
    const signed = Boolean(options.signed);

    let numStr;
    if (mode === MONEY_MODE_EXACT) {
        numStr = roundHalfUp(amount, 2);
    } else if (ledger) {
        numStr = roundHalfUp(amount, 2);
        if (numStr.endsWith('.00')) {
            numStr = numStr.slice(0, -3);
        }
    } else {
        numStr = roundHalfUp(amount, 0);
    }

    const neg = numStr.startsWith('-');
    const abs = neg ? numStr.slice(1) : numStr;
    const isZero = /^0(\.0+)?$/.test(abs);

    const [intPart, decPart] = abs.includes('.') ? abs.split('.') : [abs, null];
    const grouped = groupLakhCrore(intPart);
    const formatted = decPart !== null ? `${grouped}.${decPart}` : grouped;

    let prefix = '';
    if (!isZero) {
        if (neg) prefix = '-';
        else if (signed) prefix = '+';
    }

    const out = `${prefix}${currency ? '৳' : ''}${formatted}`;
    return locale === 'bn' ? toBanglaDigits(out) : out;
}

/** Exact tooltip string (always 2 decimals) for rounded amounts in whole mode. */
export function formatExactTooltip(amount, locale = 'bn', signed = false) {
    return formatMoney(amount, { mode: MONEY_MODE_EXACT, locale, currency: true, signed });
}

/** True when rounded whole total differs from sum of rounded whole visible rows. */
export function hasRoundingDifference(exactTotal, visibleRows = [], mode = MONEY_MODE_WHOLE) {
    if (normalizePrecisionMode(mode) !== MONEY_MODE_WHOLE) return false;
    const roundedTotal = BigInt(roundHalfUp(exactTotal, 0));
    let sumRows = 0n;
    for (const row of visibleRows) {
        sumRows += BigInt(roundHalfUp(row, 0));
    }
    return roundedTotal !== sumRows;
}
