/**
 * Pure, testable helpers for Step 11 Seller Panel modules:
 * - Billing (points, days left, onboarding fee total, manual TrxID validation, simulation validation)
 * - Work Inbox (task filtering, rule summary counts)
 * - Profile & Account (status normalization, password strength guidance, initials fallback)
 */

const BD_PHONE_RE = /^01[3-9]\d{8}$/;

export function normalizeBdMobile(raw) {
    const digits = String(raw || '').replace(/\D/g, '');
    if (digits.startsWith('880') && digits.length === 13) return '0' + digits.slice(3);
    if (digits.startsWith('88') && digits.length === 13) return digits.slice(2);
    return digits;
}

export function isValidBdMobile(raw) {
    return BD_PHONE_RE.test(normalizeBdMobile(raw));
}

export function computeDaysLeft(dateStr, now = new Date()) {
    if (!dateStr) return null;
    const parsed = new Date(dateStr);
    if (Number.isNaN(parsed.getTime())) return null;
    const msPerDay = 24 * 60 * 60 * 1000;
    const startToday = new Date(now.getFullYear(), now.getMonth(), now.getDate()).getTime();
    const targetDay = new Date(parsed.getFullYear(), parsed.getMonth(), parsed.getDate()).getTime();
    const diff = Math.ceil((targetDay - startToday) / msPerDay);
    return Math.max(0, diff);
}

export function computePackTotal(priceBdt, onboardingFee = 0, firstPurchase = true) {
    const base = Math.max(0, Number(priceBdt) || 0);
    const fee = !firstPurchase ? Math.max(0, Number(onboardingFee) || 0) : 0;
    return {
        packPrice: base,
        onboardingFee: fee,
        total: base + fee,
    };
}

export function validateManualClaimSubmission({ method, sender_number, trx_id }) {
    const errors = {};
    const m = String(method || '').trim();
    if (!m) {
        errors.method = 'Select a payment method.';
    }
    const phone = normalizeBdMobile(sender_number);
    if (!BD_PHONE_RE.test(phone)) {
        errors.sender_number = 'Enter a valid 11-digit BD mobile number (01XXXXXXXXX).';
    }
    const trx = String(trx_id || '').trim();
    if (trx.length < 4) {
        errors.trx_id = 'Enter the Transaction ID (TrxID) from your payment SMS.';
    }
    return {
        ok: Object.keys(errors).length === 0,
        errors,
        normalizedPhone: phone,
        normalizedTrxId: trx.toUpperCase(),
    };
}

export function validatePaySimStep(step, value) {
    const clean = String(value || '').trim();
    if (step === 'number') {
        return BD_PHONE_RE.test(normalizeBdMobile(clean))
            ? { ok: true, error: '' }
            : { ok: false, error: 'Enter a valid bKash account number (01XXXXXXXXX).' };
    }
    if (step === 'otp') {
        return /^\d{6}$/.test(clean)
            ? { ok: true, error: '' }
            : { ok: false, error: 'Enter the 6-digit verification code.' };
    }
    if (step === 'pin') {
        return /^\d{4,5}$/.test(clean)
            ? { ok: true, error: '' }
            : { ok: false, error: 'Enter your bKash PIN (4 or 5 digits).' };
    }
    return { ok: true, error: '' };
}

export function normalizeLedgerKind(kind) {
    const k = String(kind || '').toLowerCase();
    if (k === 'purchase' || k === 'topup') return 'purchase';
    if (k === 'deduct' || k === 'order') return 'deduct';
    if (k === 'reset') return 'reset';
    if (k === 'refund') return 'refund';
    if (k === 'manual_credit') return 'manual_credit';
    return 'adjust';
}

export function filterWorkInboxTasks(tasks = [], { tab = 'open', source = '', due = '', q = '' } = {}) {
    const query = String(q || '').trim().toLowerCase();
    return (Array.isArray(tasks) ? tasks : []).filter((task) => {
        const statusOk =
            tab === 'all'
                ? true
                : tab === 'open'
                    ? task.status === 'open'
                    : tab === 'progress'
                        ? task.status === 'in_progress'
                        : task.status === 'done' || task.status === 'auto_closed';
        if (!statusOk) return false;
        if (source && task.source !== source) return false;
        if (due === 'today' && !(task.due && !task.is_overdue)) return false;
        if (due === 'overdue' && !task.is_overdue) return false;
        if (query) {
            const hay = `${task.title || ''} ${task.detail || ''} ${task.source_label || ''} ${task.assignee_label || ''}`.toLowerCase();
            if (!hay.includes(query)) return false;
        }
        return true;
    });
}

export function summarizeWorkInboxRules(groups = [], rulesMap = {}) {
    let total = 0;
    let enabled = 0;
    const perGroup = {};
    for (const g of Array.isArray(groups) ? groups : []) {
        const list = Array.isArray(g.rules) ? g.rules : [];
        let gOn = 0;
        for (const r of list) {
            total += 1;
            const isOn = rulesMap[r.key] ? Boolean(rulesMap[r.key].enabled) : Boolean(r.enabled);
            if (isOn) {
                enabled += 1;
                gOn += 1;
            }
        }
        perGroup[g.key] = { enabled: gOn, total: list.length };
    }
    return { total, enabled, perGroup };
}

export function normalizeAccountStatus(status) {
    const s = String(status || 'pending').toLowerCase().trim();
    if (s === 'rejected' || s === 'declined') {
        return {
            key: 'rejected',
            tone: 'red',
            canAccessDashboard: false,
            canGoBilling: false,
        };
    }
    if (s === 'suspended' || s === 'blocked' || s === 'banned') {
        return {
            key: 'suspended',
            tone: 'red',
            canAccessDashboard: false,
            canGoBilling: true,
        };
    }
    if (s === 'expired') {
        return {
            key: 'expired',
            tone: 'amber',
            canAccessDashboard: false,
            canGoBilling: true,
        };
    }
    if (s === 'approved' || s === 'active') {
        return {
            key: 'approved',
            tone: 'green',
            canAccessDashboard: true,
            canGoBilling: true,
        };
    }
    return {
        key: 'pending',
        tone: 'blue',
        canAccessDashboard: false,
        canGoBilling: true,
    };
}

export function evaluatePasswordStrength(password) {
    const val = String(password || '');
    if (!val) return { level: 'empty', score: 0, label: '' };
    let score = 0;
    if (val.length >= 8) score += 1;
    if (val.length >= 12) score += 1;
    if (/[A-Z]/.test(val) && /[a-z]/.test(val)) score += 1;
    if (/\d/.test(val)) score += 1;
    if (/[^A-Za-z0-9]/.test(val)) score += 1;

    if (score <= 2) return { level: 'weak', score, label: 'Weak' };
    if (score === 3) return { level: 'fair', score, label: 'Good' };
    return { level: 'strong', score, label: 'Strong' };
}
