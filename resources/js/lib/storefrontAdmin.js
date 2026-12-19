/**
 * Pure domain helpers for Storefront Admin Oversight and Seller Storefront rules.
 * Zero React/DOM dependencies so it can be unit-tested directly under node:test.
 */

export const BUILDER_THEMES = [
    {
        id: 'noksha',
        name: 'Noksha',
        label: 'Noksha (Editorial)',
        desc: 'Clean Bangladeshi fashion & boutique storefront with rich typography.',
    },
    {
        id: 'focus',
        name: 'Focus',
        label: 'Focus (Gadget & Tech)',
        desc: 'High-contrast dark hero with spec rows for electronics and gadgets.',
    },
    {
        id: 'shohoj',
        name: 'Shohoj',
        label: 'Shohoj (Direct Bazaar)',
        desc: 'Ultra-fast minimal catalog built for quick COD mobile orders.',
    },
];

/**
 * Compute custom domain capacity state against platform cap & warning threshold.
 */
export function computeDomainCapacity(activeDomains = 0, domainCap = 50, domainWarnAt = 40) {
    const active = Math.max(0, Number(activeDomains) || 0);
    const cap = Math.max(1, Number(domainCap) || 50);
    const warnAt = Math.max(1, Number(domainWarnAt) || Math.floor(cap * 0.8));
    const pct = Math.min(100, Math.round((active / cap) * 100));
    const remaining = Math.max(0, cap - active);
    const level = active >= cap ? 'full' : active >= warnAt ? 'warn' : 'ok';
    return { active, cap, warnAt, pct, remaining, level };
}

/**
 * Normalize a storefront row status for consistent badge & filter matching.
 */
export function classifyStorefrontStatus(row = {}) {
    const raw = String(row.status || 'draft').toLowerCase();
    if (raw === 'taken_down' || raw === 'suspended') return 'taken_down';
    if (raw === 'expired' || raw === 'lapsed' || row.planLapsed || row.unpublishedReason === 'plan_lapsed') {
        return 'lapsed';
    }
    if (raw === 'published' || raw === 'live' || raw === 'active') return 'published';
    return 'draft';
}

/**
 * Filter admin storefront rows by search query and tab.
 */
export function filterAdminStorefronts(storefronts = [], { query = '', tab = 'all' } = {}) {
    const q = String(query || '').trim().toLowerCase();
    return (Array.isArray(storefronts) ? storefronts : []).filter((s) => {
        const cls = classifyStorefrontStatus(s);
        if (tab === 'published' && cls !== 'published') return false;
        if (tab === 'draft' && cls !== 'draft') return false;
        if (tab === 'taken_down' && cls !== 'taken_down') return false;
        if (tab === 'lapsed' && cls !== 'lapsed') return false;
        if (tab === 'domain_pending' && !['pending', 'verified'].includes(String(s.domainStatus || '').toLowerCase())) {
            return false;
        }
        if (tab === 'reported' && !(Number(s.openReports) > 0)) return false;
        if (!q) return true;
        const hay = [
            s.shop,
            s.sellerName,
            s.subdomain,
            s.customDomain,
            s.subdomainUrl,
            s.adminNote,
        ]
            .filter(Boolean)
            .join(' ')
            .toLowerCase();
        return hay.includes(q);
    });
}

/**
 * Compute aggregate oversight metrics for Platform/Storefronts KPI strip.
 */
export function summarizeAdminStorefronts(storefronts = [], reports = []) {
    const list = Array.isArray(storefronts) ? storefronts : [];
    const reps = Array.isArray(reports) ? reports : [];
    let live = 0;
    let draft = 0;
    let takenDown = 0;
    let lapsed = 0;
    let domainPending = 0;
    let totalOrders = 0;
    for (const s of list) {
        const cls = classifyStorefrontStatus(s);
        if (cls === 'published') live += 1;
        else if (cls === 'taken_down') takenDown += 1;
        else if (cls === 'lapsed') lapsed += 1;
        else draft += 1;
        if (['pending', 'verified'].includes(String(s.domainStatus || '').toLowerCase())) {
            domainPending += 1;
        }
        totalOrders += Number(s.orders) || 0;
    }
    const openReports = reps.filter((r) => String(r.status || '').toLowerCase() === 'open').length;
    return {
        total: list.length,
        live,
        draft,
        takenDown,
        lapsed,
        domainPending,
        totalOrders,
        openReports,
    };
}

/**
 * Filter admin storefront report queue by status tab.
 */
export function filterStorefrontReports(reports = [], statusFilter = 'all') {
    const list = Array.isArray(reports) ? reports : [];
    if (!statusFilter || statusFilter === 'all') return list;
    return list.filter((r) => String(r.status || '').toLowerCase() === statusFilter);
}

/**
 * Validate subdomain slug per Scalenow Bd rules.
 */
export function isValidSubdomainSlug(slug) {
    const clean = String(slug || '').trim().toLowerCase();
    const reserved = new Set(['admin', 'www', 'api', 'dashboard', 'scalenow', 'app', 'mail', 'pos', 'billing']);
    return /^[a-z0-9][a-z0-9-]{1,38}[a-z0-9]$/.test(clean) && !reserved.has(clean);
}
