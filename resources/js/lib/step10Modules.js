/**
 * Pure, DOM-free domain helpers for Step 10 Seller Modules:
 *  1. HR (initials, attendance summaries, payroll month lock, net pay)
 *  2. Customers (segmentation, search/filter, CSV parser & row-by-row validator)
 *  3. Marketing (Bangla/Unicode vs GSM-7 SMS segment & cost calculator, coupon preview, ROI)
 */

/* -------------------------------------------------------------------------- */
/*  Shared: Initials & BD Phone                                               */
/* -------------------------------------------------------------------------- */

const AVATAR_TONES = ['violet', 'teal', 'amber', 'rose', 'indigo', 'emerald'];

export function getInitials(name) {
    const clean = String(name || '').trim();
    if (!clean) return '?';
    const parts = clean.split(/\s+/).filter(Boolean);
    if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
    return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
}

export function getAvatarTone(seed) {
    const str = String(seed || 'a');
    let hash = 0;
    for (let i = 0; i < str.length; i += 1) {
        hash = (hash * 31 + str.charCodeAt(i)) % 997;
    }
    return AVATAR_TONES[Math.abs(hash) % AVATAR_TONES.length];
}

export function normalizeBdPhone(raw) {
    const digits = String(raw || '').replace(/[^\d]/g, '');
    if (digits.startsWith('8801') && digits.length === 13) return '0' + digits.slice(3);
    if (digits.startsWith('1') && digits.length === 10) return '0' + digits;
    return digits;
}

export function isValidBdPhone(raw) {
    const norm = normalizeBdPhone(raw);
    return /^01[3-9]\d{8}$/.test(norm);
}

/* -------------------------------------------------------------------------- */
/*  Module 1: HR (Attendance & Payroll Rules)                                 */
/* -------------------------------------------------------------------------- */

/**
 * Returns YYYY-MM for a Date object (defaults to now).
 */
export function getYearMonth(date = new Date()) {
    const y = date.getFullYear();
    const m = String(date.getMonth() + 1).padStart(2, '0');
    return `${y}-${m}`;
}

/**
 * Core Payroll Policy:
 * Never allow paying the current month or any future month.
 * Only completed past months (ym < currentYm) are payable.
 */
export function evaluatePayrollMonth(ym, nowDate = new Date()) {
    const match = /^(\d{4})-(\d{2})$/.exec(String(ym || '').trim());
    if (!match) {
        return { valid: false, payable: false, relation: 'invalid', currentMonth: getYearMonth(nowDate) };
    }
    const currentMonth = getYearMonth(nowDate);
    if (ym < currentMonth) {
        return { valid: true, payable: true, relation: 'past', currentMonth };
    }
    if (ym === currentMonth) {
        return { valid: true, payable: false, relation: 'current', currentMonth };
    }
    return { valid: true, payable: false, relation: 'future', currentMonth };
}

export function isPayrollMonthPayable(ym, nowDate = new Date()) {
    return evaluatePayrollMonth(ym, nowDate).payable;
}

/**
 * Computes net payable salary for a payroll item.
 * Mirrors backend: net = max(0, basic - absent_cut - advance_cut + other_adjust).
 */
export function computePayrollNet({ basic = 0, absent_cut = 0, advance_cut = 0, other_adjust = 0 }) {
    const raw = (Number(basic) || 0) - (Number(absent_cut) || 0) - (Number(advance_cut) || 0) + (Number(other_adjust) || 0);
    return Math.max(0, Math.round(raw * 100) / 100);
}

/**
 * Summarizes today's attendance rows accurately.
 */
export function summarizeAttendanceToday(rows = []) {
    const summary = { total: 0, present: 0, onTime: 0, grace: 0, late: 0, leave: 0, absent: 0 };
    for (const r of rows) {
        summary.total += 1;
        const k = r?.status_key;
        if (k === 'present') {
            summary.present += 1;
            summary.onTime += 1;
        } else if (k === 'grace') {
            summary.present += 1;
            summary.grace += 1;
        } else if (k === 'late') {
            summary.present += 1;
            summary.late += 1;
        } else if (k === 'leave') {
            summary.leave += 1;
        } else {
            summary.absent += 1;
        }
    }
    return summary;
}

export function formatMonthLabel(ym, locale = 'en') {
    const match = /^(\d{4})-(\d{2})$/.exec(String(ym || ''));
    if (!match) return String(ym || '');
    const y = Number(match[1]);
    const mIdx = Number(match[2]) - 1;
    const monthsEn = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    const monthsBn = ['জানুয়ারি', 'ফেব্রুয়ারি', 'মার্চ', 'এপ্রিল', 'মে', 'জুন', 'জুলাই', 'আগস্ট', 'সেপ্টেম্বর', 'অক্টোবর', 'নভেম্বর', 'ডিসেম্বর'];
    const label = (locale === 'bn' ? monthsBn : monthsEn)[mIdx] || match[2];
    return `${label} ${y}`;
}

/* -------------------------------------------------------------------------- */
/*  Module 2: Customers (Segmentation & CSV Row-by-Row Validation)            */
/* -------------------------------------------------------------------------- */

/**
 * Classifies a customer purely from real backend fields:
 *  - blocked: blacklisted === true
 *  - risky: orders >= 2 and success_rate !== null and success_rate < 60
 *  - repeat: orders >= 2 and (success_rate === null || success_rate >= 60)
 *  - regular: orders === 1 or 0
 */
export function classifyCustomer(c) {
    if (!c) return 'regular';
    if (c.blacklisted) return 'blocked';
    const orders = Number(c.orders) || 0;
    const rate = c.success_rate === null || c.success_rate === undefined ? null : Number(c.success_rate);
    const returned = c.returned !== undefined ? Number(c.returned) || 0 : Math.max(0, orders - (Number(c.delivered) || 0));
    if (orders >= 2 && ((rate !== null && rate < 60) || (returned >= 2 && rate !== null && rate < 70))) {
        return 'risky';
    }
    if (orders >= 2) {
        return 'repeat';
    }
    return 'regular';
}

export function filterCustomersList(customers = [], { segment = 'all', query = '' } = {}) {
    const q = String(query || '').trim().toLowerCase();
    return customers.filter((c) => {
        if (segment !== 'all') {
            const kind = classifyCustomer(c);
            if (segment === 'blocked' && !c.blacklisted) return false;
            if (segment === 'risky' && kind !== 'risky') return false;
            if (segment === 'repeat' && kind !== 'repeat') return false;
            if (segment === 'due' && !(Number(c.due) > 0)) return false;
        }
        if (!q) return true;
        const hay = `${c.name || ''} ${c.phone || ''} ${c.address || ''} ${c.district || ''}`.toLowerCase();
        return hay.includes(q);
    });
}

export function parseCsvLine(line) {
    const out = [];
    let cur = '';
    let inQuotes = false;
    for (let i = 0; i < line.length; i += 1) {
        const ch = line[i];
        if (ch === '"') {
            if (inQuotes && line[i + 1] === '"') {
                cur += '"';
                i += 1;
            } else {
                inQuotes = !inQuotes;
            }
        } else if (ch === ',' && !inQuotes) {
            out.push(cur.trim());
            cur = '';
        } else {
            cur += ch;
        }
    }
    out.push(cur.trim());
    return out;
}

/**
 * Parses CSV text for bulk customer upload and reports row-by-row errors
 * (missing name, missing phone, invalid BD phone, duplicate phone in file).
 * Never silently swallows invalid rows.
 */
export function parseCustomerCsvPreview(csvText) {
    const rawLines = String(csvText || '')
        .replace(/^\uFEFF/, '')
        .split(/\r?\n/)
        .map((l) => l.trim())
        .filter((l) => l.length > 0);

    if (rawLines.length === 0) {
        return { rows: [], validCount: 0, errorCount: 0, duplicateCount: 0, headerDetected: false };
    }

    const firstCols = parseCsvLine(rawLines[0]).map((c) => c.toLowerCase());
    const hasHeader =
        firstCols.some((c) => c.includes('name') || c.includes('নাম')) &&
        firstCols.some((c) => c.includes('phone') || c.includes('mobile') || c.includes('ফোন'));

    let nameIdx = 0;
    let phoneIdx = 1;
    let addressIdx = 2;
    let districtIdx = 3;

    if (hasHeader) {
        const findCol = (preds, fallback) => {
            const idx = firstCols.findIndex((c) => preds.some((p) => c.includes(p)));
            return idx >= 0 ? idx : fallback;
        };
        nameIdx = findCol(['name', 'customer', 'নাম'], 0);
        phoneIdx = findCol(['phone', 'mobile', 'ফোন', 'মোবাইল'], 1);
        addressIdx = findCol(['address', 'ঠিকানা'], 2);
        districtIdx = findCol(['district', 'city', 'জেলা'], 3);
    }

    const dataLines = hasHeader ? rawLines.slice(1) : rawLines;
    const seenPhones = new Map();
    const rows = [];
    let validCount = 0;
    let errorCount = 0;
    let duplicateCount = 0;

    dataLines.forEach((line, idx) => {
        const rowNumber = hasHeader ? idx + 2 : idx + 1;
        const cols = parseCsvLine(line);
        const name = (cols[nameIdx] || '').trim();
        const phoneRaw = (cols[phoneIdx] || '').trim();
        const address = (cols[addressIdx] || '').trim();
        const district = (cols[districtIdx] || '').trim();
        const phoneNorm = normalizeBdPhone(phoneRaw);

        const errors = [];
        let status = 'valid';

        if (!name) {
            errors.push('Missing customer name');
        }
        if (!phoneRaw) {
            errors.push('Missing phone number');
        } else if (!isValidBdPhone(phoneRaw)) {
            errors.push('Invalid BD phone (expected 013-019, 11 digits)');
        } else if (seenPhones.has(phoneNorm)) {
            errors.push(`Duplicate phone (already in row ${seenPhones.get(phoneNorm)})`);
            status = 'duplicate';
        }

        if (errors.length > 0 && status !== 'duplicate') {
            status = 'error';
        }

        if (status === 'valid') {
            seenPhones.set(phoneNorm, rowNumber);
            validCount += 1;
        } else if (status === 'duplicate') {
            duplicateCount += 1;
        } else {
            errorCount += 1;
        }

        rows.push({
            rowNumber,
            name,
            phone: phoneRaw,
            normalizedPhone: phoneNorm,
            address,
            district,
            status,
            errors,
        });
    });

    return {
        rows,
        validCount,
        errorCount,
        duplicateCount,
        headerDetected: hasHeader,
    };
}

/* -------------------------------------------------------------------------- */
/*  Module 3: Marketing (Bangla/Unicode vs GSM-7 SMS Segment & Cost Engine)   */
/* -------------------------------------------------------------------------- */

const COUPON_DISCOUNTS = {
    FEST10: '10%',
    RETURN50: '৳50',
};

/**
 * Mirrors MarketingController::sendCampaign / AutomationService::fill preview.
 */
export function buildSmsPreview(message = '', coupon = '') {
    let body = String(message || '');
    if (coupon) {
        const discount = COUPON_DISCOUNTS[coupon];
        body = body.split('{coupon}').join(coupon);
        if (discount) body = body.split('{discount}').join(discount);
        if (!body.includes(coupon)) body += (body ? ' ' : '') + 'Code: ' + coupon;
    }
    return body;
}

/**
 * Accurate SMS encoding, character count, segment (part) count, and cost calculation.
 * Mirrors SmsService::parts:
 *  - GSM-7 (ASCII printable + newline): 160 chars for 1 part, 153 chars/part for multi-part
 *  - Unicode (Bangla / emoji / non-ASCII): 70 chars for 1 part, 67 chars/part for multi-part
 */
export function calculateSmsMetrics(text = '', rate = 0.4, recipients = 0, balance = 0) {
    const body = String(text || '');
    const chars = [...body].length;
    const isUnicode = /[^\x20-\x7E\r\n]/.test(body);
    const singleLimit = isUnicode ? 70 : 160;
    const multiLimit = isUnicode ? 67 : 153;

    let parts = 1;
    if (chars === 0) {
        parts = 1;
    } else if (chars <= singleLimit) {
        parts = 1;
    } else {
        parts = Math.ceil(chars / multiLimit);
    }

    const currentPartLimit = parts === 1 ? singleLimit : parts * multiLimit;
    const remainingInPart = Math.max(0, currentPartLimit - chars);

    const safeRate = Math.max(0, Number(rate) || 0);
    const safeRecipients = Math.max(0, Number(recipients) || 0);
    const safeBalance = Math.max(0, Number(balance) || 0);

    const costPerRecipient = Math.round(parts * safeRate * 10000) / 10000;
    const totalCost = Math.round(safeRecipients * parts * safeRate * 100) / 100;
    const balanceAfterRaw = Math.round((safeBalance - totalCost) * 100) / 100;
    const insufficientBalance = balanceAfterRaw < 0;
    const balanceAfter = Math.max(0, balanceAfterRaw);
    const shortfall = insufficientBalance ? Math.round(Math.abs(balanceAfterRaw) * 100) / 100 : 0;

    return {
        chars,
        isUnicode,
        encoding: isUnicode ? 'unicode' : 'gsm',
        singleLimit,
        multiLimit,
        parts,
        currentPartLimit,
        remainingInPart,
        costPerRecipient,
        totalCost,
        balanceAfter,
        balanceAfterRaw,
        insufficientBalance,
        shortfall,
    };
}
