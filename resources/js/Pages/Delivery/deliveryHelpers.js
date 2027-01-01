export const CANONICAL_COURIERS = [
    { key: 'pathao', type: 'PATHAO', label: 'Pathao', logo: '/images/courier/pathao.webp', color: '#e8332a', monogram: 'PT' },
    { key: 'steadfast', type: 'STEADFAST', label: 'Steadfast', logo: '/images/courier/steadfast.webp', color: '#2fa08c', monogram: 'SF' },
    { key: 'paperfly', type: 'PAPERFLY', label: 'Paperfly', logo: '/images/courier/paperfly.webp', color: '#0284c7', monogram: 'PF' },
    { key: 'carrybee', type: 'CARRYBEE', label: 'Carrybee', logo: '/images/courier/carrybee.webp', color: '#ca8a04', monogram: 'CB' },
    { key: 'redx', type: 'REDX', label: 'RedX', logo: '/images/courier/redx.webp', color: '#ed1c24', monogram: 'RX' },
    { key: 'ecourier', type: 'ECOURIER', label: 'eCourier', logo: '/images/courier/ecourier.webp', color: '#16a34a', monogram: 'EC' },
];

export const CORE_COURIER_KEYS = ['pathao', 'steadfast', 'paperfly', 'carrybee'];

export const AGE_BUCKET_ORDER = ['0–7', '8–15', '16–30', '31+'];

const REQUIRED_CRED_KEYS = {
    PATHAO: ['api_token'], // Pathao API V2.0 (legacy V1 client_id+client_secret+client_email+password also accepted below)
    STEADFAST: ['api_key', 'api_secret'],
    PAPERFLY: ['username', 'password'],
    CARRYBEE: ['client_id', 'client_secret', 'client_context'],
    REDX: ['access_token', 'pickup_store'],
    ECOURIER: ['api_key', 'api_secret', 'user_id'],
    OTHERS: [],
};

const PATHAO_V1_KEYS = ['client_id', 'client_secret', 'client_email', 'password'];

export function normalizeCourierKey(raw) {
    const str = String(raw || '').trim().toLowerCase();
    if (!str) return '';
    if (str.includes('pathao')) return 'pathao';
    if (str.includes('steadfast')) return 'steadfast';
    if (str.includes('paperfly')) return 'paperfly';
    if (str.includes('carrybee')) return 'carrybee';
    if (str.includes('redx')) return 'redx';
    if (str.includes('ecourier')) return 'ecourier';
    if (str === 'manual' || str === 'others' || str.includes('manual')) return 'manual';
    return str.replace(/[^a-z0-9]+/g, '-');
}

export function getCourierBrand(raw) {
    const key = normalizeCourierKey(raw);
    const match = CANONICAL_COURIERS.find((c) => c.key === key);
    if (match) return match;
    const label = String(raw || 'Courier').trim() || 'Courier';
    const monogram = label
        .split(/\s+/)
        .map((w) => w[0] || '')
        .join('')
        .slice(0, 2)
        .toUpperCase() || 'CR';
    return {
        key: key || 'custom',
        type: String(raw || 'OTHERS').toUpperCase(),
        label,
        logo: null,
        color: '#411550',
        monogram,
    };
}

export function isCourierConnected(method) {
    if (!method || typeof method !== 'object') return false;
    if (method.is_active === false || method.connected === false) return false;
    const status = String(method.status || '').trim().toLowerCase();
    if (['off', 'disconnected', 'inactive', 'failed', 'disabled'].includes(status)) return false;
    if (method.connection_failed === true) return false;

    const label = String(method.label || method.name || method.company || method.courier || '').trim();
    const type = String(method.courier_type || method.type || '').trim().toUpperCase();
    if (!label && !type) return false;

    // If credentials map is provided, verify at least required non-optional keys are set or filled
    if (method.credentials && typeof method.credentials === 'object') {
        const hasKey = (k) => {
            const entry = method.credentials[k];
            if (!entry) return false;
            if (typeof entry === 'object') return Boolean(entry.set || String(entry.value || '').trim());
            return Boolean(String(entry).trim());
        };
        if (type === 'PATHAO') {
            const hasV2 = hasKey('api_token') || hasKey('refresh_token');
            const hasV1 = PATHAO_V1_KEYS.every(hasKey);
            if (!hasV2 && !hasV1) return false;
        } else {
            const req = REQUIRED_CRED_KEYS[type] || [];
            if (req.length > 0 && !req.every(hasKey)) return false;
        }
    }

    return true;
}

/**
 * Enforces: a courier row exists only when the connection really succeeds — no Off rows, no duplicates.
 */
export function dedupeConnectedCouriers(methods = []) {
    if (!Array.isArray(methods)) return [];
    const seen = new Set();
    const out = [];

    for (const m of methods) {
        if (!isCourierConnected(m)) continue;
        const label = String(m.label || m.name || m.company || m.courier || '').trim();
        const typeKey = normalizeCourierKey(m.courier_type || label);
        const dedupeKey = typeKey === 'manual' ? `manual:${normalizeCourierKey(label || m.id)}` : (typeKey || `id:${m.id}`);
        if (seen.has(dedupeKey)) continue;
        seen.add(dedupeKey);
        const brand = getCourierBrand(m.courier_type || label);
        out.push({
            ...m,
            key: brand.key,
            label: label || brand.label,
            name: String(m.name || label || brand.label),
            is_active: true,
        });
    }

    return out;
}

export function validateCourierCredentials(type, creds = {}, existingMethod = null) {
    const upper = String(type || 'STEADFAST').toUpperCase();
    const isFilled = (key) => Boolean(String(creds[key] ?? '').trim()) || Boolean(existingMethod?.credentials?.[key]?.set);
    if (upper === 'PATHAO') {
        const hasV2 = isFilled('api_token') || isFilled('refresh_token');
        const hasV1 = PATHAO_V1_KEYS.every(isFilled);
        if (!hasV2 && !hasV1) {
            return {
                valid: false,
                missing: ['api_token'],
                message: 'Connection failed: please enter your Pathao API V2.0 Token (from Developer API > API V2.0) before saving.',
            };
        }
        return { valid: true, missing: [], message: '' };
    }
    const required = REQUIRED_CRED_KEYS[upper] || [];
    const missing = required.filter((key) => !isFilled(key));
    if (missing.length > 0) {
        return {
            valid: false,
            missing,
            message: 'Connection failed: please enter all required courier API credentials before saving.',
        };
    }
    return { valid: true, missing: [], message: '' };
}

export function resolveEffectiveParcelStatus(parcel = {}) {
    const rawStatus = String(parcel.status || '').trim();
    const rawCourier = String(parcel.courier_status || '').trim();
    const lcCourier = rawCourier.toLowerCase();
    const lcStatus = rawStatus.toLowerCase();

    let effective = rawStatus || 'In Transit';
    let autoResolved = false;

    if (lcCourier === 'delivered' || lcCourier === 'parcel delivered') {
        effective = 'Delivered';
        autoResolved = lcStatus !== 'delivered';
    } else if (lcCourier === 'returned' || lcCourier === 'returned to merchant') {
        effective = 'Returned';
        autoResolved = lcStatus !== 'returned';
    } else if (lcCourier === 'return pending' || lcCourier === 'partial return' || lcCourier === 'return initiated') {
        effective = 'Return Pending';
        autoResolved = lcStatus !== 'return pending' && lcStatus !== 'returned';
    } else if (lcCourier.includes('lost') || lcCourier.includes('damage')) {
        effective = 'Damage & Lost';
        autoResolved = lcStatus !== 'damage & lost' && lcStatus !== 'lost';
    } else if (lcStatus === 'returned' || lcStatus === 'delivered' || lcStatus === 'cancelled') {
        effective = rawStatus;
    } else if (rawCourier) {
        effective = rawCourier;
    }

    const tone = getParcelTone(effective);
    return {
        effectiveStatus: effective,
        rawStatus,
        courierStatus: rawCourier || effective,
        autoResolved,
        tone,
    };
}

export function getParcelTone(status) {
    const s = String(status || '').toLowerCase();
    if (s === 'delivered') return 'ok';
    if (s === 'returned' || s === 'cancelled' || s === 'damage & lost' || s === 'lost') return 'bad';
    if (s === 'return pending' || s === 'pending return' || s === 'pending entry' || s === 'pending') return 'warn';
    if (s === 'assigned for delivery' || s === 'processing') return 'info';
    if (s === 'in transit' || s === 'shipped') return 'plum';
    return 'neutral';
}

export function getParcelBorderStatusSlug(status) {
    const s = String(status || '').toLowerCase();
    if (s === 'delivered') return 'delivered';
    if (s === 'returned') return 'returned';
    if (s === 'cancelled') return 'cancelled';
    if (s === 'damage & lost' || s === 'lost') return 'lost';
    if (s === 'return pending' || s === 'pending return') return 'pending-return';
    if (s === 'assigned for delivery' || s === 'processing') return 'processing';
    if (s === 'in transit' || s === 'shipped') return 'shipped';
    return 'pending';
}

export function buildTrackingTimeline(parcel = {}) {
    const { effectiveStatus, autoResolved } = resolveEffectiveParcelStatus(parcel);
    const lc = effectiveStatus.toLowerCase();
    const hasCn = Boolean(parcel.tracking_id || parcel.consignment_id);
    const shippedDate = parcel.shipped_at ? String(parcel.shipped_at).slice(0, 10) : (parcel.date || '');
    const ageLabel = parcel.age_days !== undefined && parcel.age_days !== null ? `${parcel.age_days}d in transit` : '';

    const isDelivered = lc === 'delivered';
    const isReturned = lc === 'returned';
    const isReturnPending = lc === 'return pending' || lc === 'pending return';
    const isCancelledOrLost = lc === 'cancelled' || lc === 'damage & lost' || lc === 'lost';
    const inDelivery = lc === 'assigned for delivery' || isDelivered || isReturned || isReturnPending;
    const inTransit = inDelivery || lc === 'in transit' || lc === 'shipped';

    const steps = [
        {
            key: 'approved',
            title: 'Order Approved & Packed',
            subtitle: `Invoice ${parcel.invoice || '—'} · ${parcel.product_name || 'Parcel items'}`,
            time: shippedDate,
            done: true,
            active: false,
            tone: 'ok',
        },
        {
            key: 'booked',
            title: `Booked with ${parcel.courier_label || parcel.courier || 'Courier'}`,
            subtitle: hasCn
                ? `Tracking: ${parcel.tracking_id || parcel.consignment_id}`
                : 'Awaiting consignment assignment',
            time: shippedDate,
            done: hasCn,
            active: !hasCn,
            tone: hasCn ? 'ok' : 'warn',
        },
        {
            key: 'transit',
            title: 'Picked Up & In Transit',
            subtitle: parcel.district ? `Routing toward ${parcel.district} hub` : 'Courier hub processing',
            time: ageLabel,
            done: inTransit,
            active: !inDelivery && inTransit,
            tone: inTransit ? 'plum' : 'neutral',
        },
        {
            key: 'rider',
            title: 'Assigned for Delivery',
            subtitle: parcel.customer_phone
                ? `Rider outreach to ${parcel.customer_phone}`
                : 'Out with local delivery rider',
            time: parcel.call_status && parcel.call_status !== 'Not called' ? parcel.call_status : '',
            done: isDelivered || isReturned || isReturnPending,
            active: lc === 'assigned for delivery',
            tone: lc === 'assigned for delivery' ? 'info' : (isDelivered || isReturned ? 'ok' : 'neutral'),
        },
    ];

    if (isReturned || isReturnPending) {
        steps.push({
            key: 'outcome',
            title: isReturned ? 'Returned Automatically Synced' : 'Return Pending at Hub',
            subtitle: parcel.return_tag || 'Courier triggered automatic return workflow',
            time: autoResolved ? 'Auto-updated' : shippedDate,
            done: isReturned,
            active: isReturnPending,
            tone: isReturned ? 'bad' : 'warn',
        });
    } else if (isCancelledOrLost) {
        steps.push({
            key: 'outcome',
            title: effectiveStatus,
            subtitle: 'Marked exception by courier tracking',
            time: shippedDate,
            done: true,
            active: false,
            tone: 'bad',
        });
    } else {
        steps.push({
            key: 'outcome',
            title: isDelivered ? 'Delivered & COD Collected' : 'Awaiting Final Delivery',
            subtitle: isDelivered
                ? `Auto-confirmed delivered · COD ৳${Number(parcel.cod || 0).toLocaleString('en-IN')}`
                : `COD to collect: ৳${Number(parcel.cod || 0).toLocaleString('en-IN')}`,
            time: isDelivered && autoResolved ? 'Auto-updated' : '',
            done: isDelivered,
            active: false,
            tone: isDelivered ? 'ok' : 'neutral',
        });
    }

    return steps;
}

export function calcSettlementBreakdown(row = {}) {
    const cod = Number(row.cod ?? row.collected ?? 0) || 0;
    const chargeRaw = row.charges ?? row.committed_charge;
    const expectedRaw = row.expected;
    const charge = chargeRaw !== undefined && chargeRaw !== null
        ? Number(chargeRaw) || 0
        : (expectedRaw !== undefined && expectedRaw !== null ? Math.max(0, cod - (Number(expectedRaw) || 0)) : 0);
    const payable = expectedRaw !== undefined && expectedRaw !== null
        ? Number(expectedRaw) || 0
        : Math.max(0, cod - charge);
    const paid = Number(row.settled ?? row.paid ?? 0) || 0;
    const outstanding = row.still !== undefined && row.still !== null
        ? Math.max(0, Number(row.still) || 0)
        : Math.max(0, payable - paid);

    return { cod, charge, payable, paid, outstanding };
}

export function summarizeLedger(rows = [], totalProp = null) {
    if (!Array.isArray(rows) || rows.length === 0) {
        if (totalProp && (totalProp.collected || totalProp.settled || totalProp.charges || totalProp.still)) {
            const b = calcSettlementBreakdown(totalProp);
            return { ...b, delivered: 0 };
        }
        return { cod: 0, charge: 0, payable: 0, paid: 0, outstanding: 0, delivered: 0 };
    }

    return rows.reduce(
        (acc, r) => {
            const b = calcSettlementBreakdown(r);
            acc.cod += b.cod;
            acc.charge += b.charge;
            acc.payable += b.payable;
            acc.paid += b.paid;
            acc.outstanding += b.outstanding;
            acc.delivered += Number(r.delivered || 0);
            return acc;
        },
        { cod: 0, charge: 0, payable: 0, paid: 0, outstanding: 0, delivered: 0 },
    );
}

export function filterAgeBuckets(buckets = {}) {
    if (!buckets || typeof buckets !== 'object') return [];
    const out = [];
    for (const key of AGE_BUCKET_ORDER) {
        if (Object.prototype.hasOwnProperty.call(buckets, key)) {
            out.push([key, Number(buckets[key] || 0)]);
        }
    }
    return out;
}

/**
 * Per-seller, per-connected-courier-only success & return analytics.
 * Deduplicates by canonical courier key so duplicate/Off courier rows never appear.
 */
export function computeConnectedCourierPerformance({
    analysis = [],
    parcels = [],
    reportRows = [],
    connectedCouriers = [],
} = {}) {
    const activeConnected = dedupeConnectedCouriers(connectedCouriers);
    const allowedKeys = new Set(activeConnected.map((c) => c.key));
    const restrictToConnected = allowedKeys.size > 0;

    const map = new Map();
    const ensureEntry = (rawName) => {
        const brand = getCourierBrand(rawName);
        if (restrictToConnected && !allowedKeys.has(brand.key)) return null;
        if (!map.has(brand.key)) {
            const conn = activeConnected.find((c) => c.key === brand.key);
            map.set(brand.key, {
                key: brand.key,
                courier: conn?.label || brand.label,
                brand,
                delivered: 0,
                returned: 0,
                inTransit: 0,
                sent: 0,
                avgDays: null,
            });
        }
        return map.get(brand.key);
    };

    for (const c of activeConnected) {
        ensureEntry(c.label || c.courier_type);
    }

    for (const row of Array.isArray(analysis) ? analysis : []) {
        const entry = ensureEntry(row.courier);
        if (!entry) continue;
        // Take canonical first aggregate if duplicates exist in legacy payload
        if (entry.delivered === 0 && entry.returned === 0) {
            entry.delivered = Number(row.delivered || 0);
            entry.returned = Number(row.returned || 0);
        }
    }

    for (const row of Array.isArray(reportRows) ? reportRows : []) {
        const entry = ensureEntry(row.courier);
        if (!entry) continue;
        if (entry.sent === 0) {
            const sent = Number(row.sent || 0);
            entry.sent = sent;
            entry.avgDays = row.avg_days !== null && row.avg_days !== undefined ? Number(row.avg_days) : entry.avgDays;
            if (entry.delivered === 0 && entry.returned === 0 && sent > 0) {
                const delPct = Number(row.delivered_pct || 0);
                const retPct = Number(row.return_pct || 0);
                entry.delivered = Math.round((sent * delPct) / 100);
                entry.returned = Math.round((sent * retPct) / 100);
            }
        }
    }

    if (Array.isArray(parcels) && parcels.length > 0 && map.size === 0) {
        for (const p of parcels) {
            const entry = ensureEntry(p.courier_label || p.courier);
            if (!entry) continue;
            const { effectiveStatus } = resolveEffectiveParcelStatus(p);
            const lc = effectiveStatus.toLowerCase();
            entry.sent += 1;
            if (lc === 'delivered') entry.delivered += 1;
            else if (lc === 'returned' || lc === 'return pending') entry.returned += 1;
            else entry.inTransit += 1;
        }
    }

    const rows = Array.from(map.values()).map((e) => {
        const resolvedTotal = e.delivered + e.returned;
        const sent = e.sent > 0 ? e.sent : resolvedTotal + e.inTransit;
        const successRate = resolvedTotal > 0
            ? Math.round((e.delivered / resolvedTotal) * 1000) / 10
            : 0;
        const returnRate = resolvedTotal > 0
            ? Math.round((e.returned / resolvedTotal) * 1000) / 10
            : 0;
        return {
            ...e,
            sent,
            resolvedTotal,
            successRate,
            returnRate,
        };
    });

    const ranked = [...rows]
        .filter((r) => r.resolvedTotal > 0 || r.sent > 0)
        .sort((a, b) => (b.successRate - a.successRate) || ((a.avgDays ?? 99) - (b.avgDays ?? 99)));

    return {
        rows,
        bestCourier: ranked[0]?.courier || null,
    };
}
