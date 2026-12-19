/**
 * Pure domain logic for Scalenow Bd Call Center (Browser Phone, Seller & Admin).
 * Decoupled from React/DOM/Axios so it is unit-tested via node:test.
 */

const BN_DIGIT_MAP = {
    '০': '0', '১': '1', '২': '2', '৩': '3', '৪': '4',
    '৫': '5', '৬': '6', '৭': '7', '৮': '8', '৯': '9',
};

export function normalizeBdPhone(raw) {
    let clean = String(raw || '')
        .trim()
        .replace(/[০-৯]/g, (ch) => BN_DIGIT_MAP[ch] ?? ch)
        .replace(/[-\s()]/g, '');
    if (clean.startsWith('+8801') && clean.length === 14) {
        clean = clean.slice(3);
    } else if (clean.startsWith('8801') && clean.length === 13) {
        clean = clean.slice(2);
    }
    return clean;
}

export function isValidBdPhone(raw) {
    return /^01\d{9}$/.test(normalizeBdPhone(raw));
}

export function isValidTollNumber096(raw) {
    const clean = normalizeBdPhone(raw);
    return /^096\d{8}$/.test(clean);
}

export function isValidSipExtension(ext) {
    return /^[a-zA-Z0-9_-]{3,20}$/.test(String(ext || '').trim());
}

/** Format milliseconds/seconds into m:ss. Strictly returns '0:00' if answeredAt is falsy. */
export function formatSecondsClock(totalSeconds) {
    const s = Math.max(0, Math.floor(Number(totalSeconds) || 0));
    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
}

export function computeCallTimerText({ answeredAt, now = Date.now() }) {
    if (!answeredAt) return '0:00';
    const elapsedSec = Math.max(0, Math.floor((now - answeredAt) / 1000));
    return formatSecondsClock(elapsedSec);
}

/**
 * Determine browser phone FAB visibility, outgoing call gate, and incoming call gate.
 * Rules:
 * - No active package -> FAB is hidden (`showFab: false`), both out & in blocked.
 * - Suspended or setup incomplete -> FAB visible with status banner, calls blocked.
 * - Fee overdue or 0 minutes -> outgoing blocked, incoming calls remain free.
 * - <= 15 minutes remaining -> outgoing allowed with `low_minutes` warning.
 */
export function computeCallDialGate({
    hasPackage = true,
    setupDone = true,
    feeOverdue = false,
    minutesLeft = 0,
    suspended = false,
} = {}) {
    if (!hasPackage) {
        return { showFab: false, canOutgoing: false, canIncoming: false, reason: 'no_package' };
    }
    if (suspended) {
        return { showFab: true, canOutgoing: false, canIncoming: false, reason: 'suspended' };
    }
    if (!setupDone) {
        return { showFab: true, canOutgoing: false, canIncoming: false, reason: 'setup_incomplete' };
    }
    if (feeOverdue) {
        return { showFab: true, canOutgoing: false, canIncoming: true, reason: 'fee_overdue' };
    }
    const mins = Number(minutesLeft) || 0;
    if (mins <= 0) {
        return { showFab: true, canOutgoing: false, canIncoming: true, reason: 'no_minutes' };
    }
    if (mins <= 15) {
        return { showFab: true, canOutgoing: true, canIncoming: true, reason: 'low_minutes' };
    }
    return { showFab: true, canOutgoing: true, canIncoming: true, reason: null };
}

export const DELIVERY_AREA_CHARGES = {
    'Inside Dhaka': 60,
    'Outside Dhaka': 120,
};

export function calcOrderPopupTotals(items = [], deliveryArea = 'Inside Dhaka', overrideCharge = null) {
    const subtotal = (items || []).reduce((sum, it) => {
        const qty = Math.max(1, Number(it.qty) || 1);
        const price = Math.max(0, Number(it.price) || 0);
        return sum + qty * price;
    }, 0);
    const defaultCharge = DELIVERY_AREA_CHARGES[deliveryArea] ?? 120;
    const deliveryCharge = overrideCharge !== null && overrideCharge !== undefined
        ? Math.max(0, Number(overrideCharge) || 0)
        : defaultCharge;
    return {
        subtotal,
        deliveryCharge,
        total: subtotal + deliveryCharge,
    };
}

export function findDuplicateTrxIds(payments = []) {
    const counts = {};
    for (const p of payments) {
        const tx = String(p?.trxId || p?.trx || '').trim().toUpperCase();
        if (!tx || tx === '—' || tx === '-') continue;
        counts[tx] = (counts[tx] || 0) + 1;
    }
    return Object.keys(counts).filter((tx) => counts[tx] > 1);
}

export function hasAmountMismatch(payment) {
    if (!payment) return false;
    const paid = Number(payment.paid ?? payment.amount);
    const expected = Number(payment.expected);
    if (Number.isNaN(paid) || Number.isNaN(expected)) return false;
    return Math.abs(paid - expected) > 0.01;
}

export function validateMinuteAdjustment(currentMinutes, delta) {
    const cur = Number(currentMinutes) || 0;
    const d = Number(delta);
    if (!Number.isFinite(d) || d === 0) {
        return { ok: false, nextMinutes: cur, reason: 'Enter a non-zero adjustment' };
    }
    const next = cur + d;
    if (next < 0) {
        return { ok: false, nextMinutes: cur, reason: 'Resulting minutes cannot be negative' };
    }
    return { ok: true, nextMinutes: next, reason: null };
}

export function validatePackageChangeStaffLimit(activeStaffCount, newPackageLimit) {
    const active = Math.max(0, Number(activeStaffCount) || 0);
    const limit = Math.max(0, Number(newPackageLimit) || 0);
    return {
        ok: active <= limit,
        activeStaffCount: active,
        newPackageLimit: limit,
        overflow: Math.max(0, active - limit),
    };
}

export function computeSellerStatus(seller = {}) {
    if (seller.suspended) return 'Suspended';
    if (seller.feeOverdue || seller.fee_overdue) return 'Fee overdue';
    if (seller.setup === false || seller.setup_done === false) return 'Setup pending';
    const mins = Number(seller.mins ?? seller.minutes_left ?? 0);
    if (mins <= 0) return 'Zero min';
    if (mins <= 15) return 'Low min';
    return 'Active';
}
