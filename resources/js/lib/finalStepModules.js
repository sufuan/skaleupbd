/**
 * Pure domain logic helpers for Final Step (Admin remaining, Auth, Purchase audit).
 * Decoupled from React/DOM so every rule is unit-tested via node:test.
 */

export function classifySellerFilterBucket(seller = {}) {
    const approval = String(seller?.approval_status || 'approved').toLowerCase();
    const status = String(seller?.status || '').toLowerCase();

    if (approval === 'pending') return 'pending';
    if (approval === 'rejected' || approval === 'suspended' || status === 'suspended') return 'suspended';
    if (status === 'expired' || status === 'cancelled') return 'expired';
    if (status === 'active') return 'active';
    return 'other';
}

export function countSellerBuckets(sellers = []) {
    const list = Array.isArray(sellers) ? sellers : [];
    const counts = {
        all: list.length,
        pending: 0,
        active: 0,
        expired: 0,
        suspended: 0,
    };
    for (const s of list) {
        const bucket = classifySellerFilterBucket(s);
        if (bucket in counts) counts[bucket] += 1;
    }
    return counts;
}

export function filterPlatformSellers(sellers = [], { filter = 'all', query = '' } = {}) {
    const list = Array.isArray(sellers) ? sellers : [];
    const term = String(query || '').trim().toLowerCase();
    return list.filter((s) => {
        if (filter && filter !== 'all') {
            if (classifySellerFilterBucket(s) !== filter) return false;
        }
        if (!term) return true;
        return [s.name, s.owner_name, s.phone, s.email, s.public_id, s.token_pack]
            .filter(Boolean)
            .some((val) => String(val).toLowerCase().includes(term));
    });
}

/**
 * Determine the registration package points that will be credited on 1-click seller approval.
 */
export function getRegistrationApprovalCredit(seller = {}, packages = []) {
    const list = Array.isArray(packages) ? packages : [];
    const regPackName = String(seller?.registration_package || seller?.token_pack || seller?.package || '').trim();
    const regPackId = seller?.registration_package_id ?? seller?.package_id ?? null;

    let match = null;
    if (regPackId !== null && regPackId !== undefined && regPackId !== '') {
        match = list.find((p) => String(p.id) === String(regPackId)) || null;
    }
    if (!match && regPackName) {
        match = list.find((p) => String(p.name || '').trim().toLowerCase() === regPackName.toLowerCase()) || null;
    }

    const credits = Number(seller?.registration_credits ?? match?.credits ?? 0);
    const validityType = seller?.registration_validity_type || match?.validity_type || 'monthly';
    const price = Number(seller?.registration_price_bdt ?? match?.price ?? match?.price_bdt ?? seller?.package_price ?? 0);
    const packName = match?.name || regPackName || null;

    return {
        hasPackage: Boolean(packName),
        packName,
        credits: Number.isFinite(credits) && credits > 0 ? Math.round(credits) : 0,
        price: Number.isFinite(price) && price > 0 ? Math.round(price) : 0,
        validityType,
    };
}

/**
 * Normalize TrxID for strict duplicate detection (case-insensitive, trim whitespace/spaces).
 */
export function normalizeTrxId(trxId) {
    return String(trxId ?? '')
        .trim()
        .replace(/\s+/g, '')
        .toUpperCase();
}

/**
 * Returns a Map<normalizedTrxId, count> for all TrxIDs occurring more than once
 * (ignoring empty / missing TrxIDs).
 */
export function detectDuplicateTrxIds(claims = []) {
    const list = Array.isArray(claims) ? claims : [];
    const seen = new Map();
    for (const c of list) {
        const key = normalizeTrxId(c?.trx_id);
        if (!key) continue;
        // Count pending_review and approved claims carefully to prevent double-crediting.
        seen.set(key, (seen.get(key) || 0) + 1);
    }
    const dups = new Map();
    for (const [k, count] of seen.entries()) {
        if (count > 1) dups.set(k, count);
    }
    return dups;
}

export function getClaimDuplicateInfo(claim = {}, claims = []) {
    const key = normalizeTrxId(claim?.trx_id);
    if (!key) return { isDuplicate: false, normalized: '', otherCount: 0, alreadyApproved: false };
    const matches = (Array.isArray(claims) ? claims : []).filter(
        (other) => normalizeTrxId(other?.trx_id) === key && String(other?.id) !== String(claim?.id),
    );
    const alreadyApproved = matches.some((m) => String(m?.status || '').toLowerCase() === 'approved');
    return {
        isDuplicate: matches.length > 0,
        normalized: key,
        otherCount: matches.length,
        alreadyApproved,
        matchedShops: matches.map((m) => m.shop || `#${m.id}`),
    };
}

export function canApproveClaim(claim = {}, claims = []) {
    if (String(claim?.status || '').toLowerCase() !== 'pending_review') {
        return { allowed: false, reason: 'not_pending_review' };
    }
    const dup = getClaimDuplicateInfo(claim, claims);
    if (dup.alreadyApproved) {
        return { allowed: false, reason: 'trx_already_approved' };
    }
    if (dup.isDuplicate) {
        return { allowed: false, reason: 'trx_duplicate_review' };
    }
    return { allowed: true, reason: '' };
}

export function filterPlatformClaims(claims = [], { status = 'all', query = '' } = {}) {
    const list = Array.isArray(claims) ? claims : [];
    const term = String(query || '').trim().toLowerCase();
    const dups = detectDuplicateTrxIds(list);
    return list.filter((c) => {
        if (status === 'duplicate') {
            if (!dups.has(normalizeTrxId(c?.trx_id))) return false;
        } else if (status && status !== 'all') {
            if (String(c?.status || '').toLowerCase() !== status) return false;
        }
        if (!term) return true;
        return [c.shop, c.pack_name, c.trx_id, c.sender_number, c.method]
            .filter(Boolean)
            .some((v) => String(v).toLowerCase().includes(term));
    });
}

export function normalizeAuditAction(action) {
    const key = String(action || '').toLowerCase();
    if (key === 'approved') return { key: 'approved', label: 'Approved', tone: 'green' };
    if (key === 'restored') return { key: 'restored', label: 'Restored', tone: 'green' };
    if (key === 'suspended') return { key: 'suspended', label: 'Suspended', tone: 'red' };
    if (key === 'rejected') return { key: 'rejected', label: 'Rejected', tone: 'red' };
    return { key: key || 'updated', label: action || 'Updated', tone: '' };
}

export function normalizeAuditState(state) {
    const key = String(state || '').toLowerCase();
    if (key === 'open') return { key: 'open', label: 'Still open', tone: 'amber' };
    if (key === 'closed') return { key: 'closed', label: 'Closed', tone: 'green' };
    if (key === 'expired') return { key: 'expired', label: 'Auto-expired', tone: '' };
    if (key === 'replaced') return { key: 'replaced', label: 'Replaced', tone: '' };
    return { key: key || 'closed', label: state || 'Closed', tone: '' };
}

export function formatAuditDuration(value) {
    if (value === null || value === undefined || value === '') return '—';
    if (typeof value === 'string' && /[a-z]/i.test(value)) return value;
    const totalSec = Number(value);
    if (!Number.isFinite(totalSec) || totalSec < 0) return '—';
    const secs = Math.round(totalSec);
    if (secs < 60) return `${secs}s`;
    const mins = Math.floor(secs / 60);
    const rem = secs % 60;
    if (mins < 60) return rem > 0 ? `${mins}m ${rem}s` : `${mins}m`;
    const hrs = Math.floor(mins / 60);
    const rMins = mins % 60;
    return rMins > 0 ? `${hrs}h ${rMins}m` : `${hrs}h`;
}

export function formatAuditTimestamp(value) {
    if (!value) return '—';
    const raw = String(value).trim();
    if (!/^\d{4}-\d{2}-\d{2}T/.test(raw)) return raw;
    const dt = new Date(raw);
    if (Number.isNaN(dt.getTime())) return raw;
    return dt.toLocaleString('en-GB', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
        hour12: true,
        timeZone: 'Asia/Dhaka',
    });
}

export function filterAuditDecisions(decisions = [], { action = 'all', query = '' } = {}) {
    const list = Array.isArray(decisions) ? decisions : [];
    const term = String(query || '').trim().toLowerCase();
    return list.filter((d) => {
        if (action && action !== 'all' && String(d?.action || '').toLowerCase() !== action) return false;
        if (!term) return true;
        return [d.admin_name, d.admin_email, d.shop, d.note, d.action]
            .filter(Boolean)
            .some((v) => String(v).toLowerCase().includes(term));
    });
}

export function filterAuditViews(rows = [], { state = 'all', query = '' } = {}) {
    const list = Array.isArray(rows) ? rows : [];
    const term = String(query || '').trim().toLowerCase();
    return list.filter((r) => {
        if (state && state !== 'all' && String(r?.state || '').toLowerCase() !== state) return false;
        if (!term) return true;
        return [r.admin_name, r.admin_email, r.shop, r.state]
            .filter(Boolean)
            .some((v) => String(v).toLowerCase().includes(term));
    });
}

/**
 * Auth OTP normalization and digit slot rendering.
 */
export function normalizeOtpCode(raw, length = 6) {
    return String(raw ?? '')
        .replace(/\D/g, '')
        .slice(0, Math.max(1, Number(length) || 6));
}

export function getOtpSlots(code, length = 6) {
    const clean = normalizeOtpCode(code, length);
    return Array.from({ length }, (_, idx) => clean[idx] || '');
}

/**
 * Map auth edge/error conditions to actionable next-step guidance (never a dead end).
 */
export function resolveAuthEdgeState({
    authState = '',
    maintenance = false,
    registrationOpen = true,
    errors = {},
} = {}) {
    const rawState = String(authState || '').toLowerCase();
    const errText = [errors?.email, errors?.password, errors?.account, errors?.message]
        .filter(Boolean)
        .join(' ')
        .toLowerCase();

    if (maintenance || rawState === 'maintenance' || /maintenan/.test(errText)) {
        return {
            kind: 'maintenance',
            tone: 'warn',
            title: 'System maintenance in progress',
            body: 'We are applying a brief update to keep your shop fast and safe. Your orders and data are untouched.',
            actionLabel: 'Check back in a few minutes',
            actionHref: null,
            secondaryLabel: 'Go to login',
            secondaryHref: '/admin/login',
        };
    }

    if (rawState === 'suspended' || /suspend|closed|deactivat|reject/.test(errText)) {
        return {
            kind: 'suspended',
            tone: 'bad',
            title: 'Account suspended or closed',
            body: 'Access to this shop is paused right now. Reach out to Scalenow Bd support with your shop name and registered mobile number to review and restore access.',
            actionLabel: 'Reset password',
            actionHref: '/forgot-password',
            secondaryLabel: 'Create a new shop',
            secondaryHref: '/register',
        };
    }

    if (!registrationOpen || rawState === 'registration_closed') {
        return {
            kind: 'registration_closed',
            tone: 'warn',
            title: 'New registrations are paused',
            body: 'We are temporarily onboarding shops in batches. Existing sellers can continue logging in normally.',
            actionLabel: 'Log in to existing shop',
            actionHref: '/admin/login',
            secondaryLabel: null,
            secondaryHref: null,
        };
    }

    if (
        rawState === 'wrong_password'
        || /password|credential|do not match|invalid|incorrect/.test(errText)
    ) {
        return {
            kind: 'wrong_password',
            tone: 'bad',
            title: 'Incorrect email or password',
            body: 'Double-check your email spelling and password caps lock. If you forgot your password, send yourself a reset link right away.',
            actionLabel: 'Reset password',
            actionHref: '/forgot-password',
            secondaryLabel: 'Create an account',
            secondaryHref: '/register',
        };
    }

    return null;
}

/**
 * Pure landed cost allocation preview (client-side helper for Purchase verification).
 */
export function allocateExtraCostPerUnit(lines = [], extraCost = 0) {
    const cleanExtra = Math.max(0, Number(extraCost) || 0);
    const totalQty = (Array.isArray(lines) ? lines : []).reduce(
        (sum, l) => sum + Math.max(0, Number(l?.qty) || 0),
        0,
    );
    const perUnit = totalQty > 0 ? Math.round((cleanExtra / totalQty) * 100) / 100 : 0;
    return {
        totalQty,
        extraCost: cleanExtra,
        extraPerUnit: perUnit,
        lines: (Array.isArray(lines) ? lines : []).map((l) => {
            const unitCost = Math.max(0, Number(l?.unit_cost) || 0);
            const effectiveUnitCost = Math.round((unitCost + perUnit) * 100) / 100;
            return { ...l, extraPerUnit: perUnit, effectiveUnitCost };
        }),
    };
}
