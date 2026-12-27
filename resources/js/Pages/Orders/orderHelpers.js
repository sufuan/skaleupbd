/**
 * Pure domain helpers for the Scalenow Bd Orders module.
 * Zero React or DOM dependencies so every calculation and business rule
 * can be unit-tested directly with node:test.
 */

export const ORDER_STATUS_TABS = [
    'All',
    'Pending',
    'Processing',
    'Ready to Ship',
    'Shipped',
    'Delivered',
    'Returned',
    'Cancelled',
    'Incomplete',
    'Archived',
];

export const CLEAN_ORDER_STATUSES = [
    'Pending',
    'Processing',
    'Ready to Ship',
    'Shipped',
    'Delivered',
    'Returned',
    'Cancelled',
    'Incomplete',
];

export const TERMINAL_COURIER_STATUSES = ['Shipped', 'Delivered', 'Returned', 'Cancelled', 'Lost'];

/**
 * Computes order financial totals safely.
 */
export function calcOrderTotals({ items = [], shipping = 0, discount = 0, advance = 0 } = {}) {
    const safeItems = Array.isArray(items) ? items : [];
    const sub = safeItems.reduce((sum, it) => {
        const qty = Math.max(0, Number(it?.qty) || 0);
        const price = Math.max(0, Number(it?.price) || 0);
        return sum + qty * price;
    }, 0);
    const ship = Math.max(0, Number(shipping) || 0);
    const disc = Math.max(0, Number(discount) || 0);
    const adv = Math.max(0, Number(advance) || 0);
    const grand = Math.max(0, sub + ship - disc);
    const due = Math.max(0, grand - adv);
    const overpaid = Math.max(0, adv - grand);
    return { sub, shipping: ship, discount: disc, advance: adv, grand, due, overpaid };
}

/**
 * Pure merge of a product/variant into an order item list.
 * Increments qty when matching product_id + variant_id already exists.
 */
export function mergeOrderItem(items = [], incoming) {
    if (!incoming || !incoming.name) return Array.isArray(items) ? items : [];
    const list = Array.isArray(items) ? [...items] : [];
    const pid = incoming.product_id ?? null;
    const vid = incoming.variant_id ?? null;
    const addQty = Math.max(1, Number(incoming.qty) || 1);
    const unitPrice = Math.max(0, Number(incoming.price) || 0);

    if (pid !== null) {
        const idx = list.findIndex((i) => i.product_id === pid && (i.variant_id ?? null) === vid);
        if (idx >= 0) {
            list[idx] = { ...list[idx], qty: Math.max(1, (Number(list[idx].qty) || 0) + addQty) };
            return list;
        }
    }

    list.push({
        ...incoming,
        product_id: pid,
        variant_id: vid,
        qty: addQty,
        price: unitPrice,
    });
    return list;
}

/**
 * Determines Send to Courier / Retry / Queued state under Status column.
 * Supports both live controller contract fields (booking_status, tracking_id)
 * and booked_at timestamp.
 */
export function getSendCourierState(order) {
    if (!order) return { visible: false, isRetry: false, queued: false, booked: false };
    const isDispatchable = order.status === 'Processing' || order.status === 'Ready to Ship';
    const failed = order.booking_status === 'failed';
    const queued = order.booking_status === 'queued';
    const booked = !failed && Boolean(
        order.booked_at ||
        order.booking_status === 'booked' ||
        order.tracking_id ||
        order.courier_cn,
    );
    const visible = isDispatchable && !booked && !queued;
    return {
        visible,
        isRetry: visible && failed,
        queued: isDispatchable && !booked && queued,
        booked,
    };
}

/**
 * Evaluates delete / archive rules for an order row.
 */
export function getOrderActionRules(order) {
    if (!order) return { canArchive: false, canUnarchive: false, canDelete: false };
    const archived = Boolean(order.archived);
    const canArchive = order.can_archive !== undefined ? Boolean(order.can_archive) : !archived;
    const isBooked = Boolean(
        order.booked_at ||
        order.tracking_id ||
        order.courier_cn ||
        order.booking_status === 'booked',
    );
    const canDelete = order.can_delete !== undefined
        ? Boolean(order.can_delete)
        : !isBooked && ['Pending', 'Incomplete', 'Cancelled'].includes(order.status);
    return {
        canArchive: !archived && canArchive,
        canUnarchive: archived,
        canDelete: !archived && canDelete,
    };
}

/**
 * Normalizes Bangladesh phone numbers into a valid wa.me link.
 */
export function formatWaUrl(phone) {
    const digits = String(phone || '').replace(/\D/g, '');
    if (!digits) return '';
    if (digits.startsWith('880')) return `https://wa.me/${digits}`;
    if (digits.startsWith('0')) return `https://wa.me/880${digits.slice(1)}`;
    return `https://wa.me/880${digits}`;
}

/**
 * Normalizes customer fraud/success stats and returns tier + verdict key.
 * Never fabricates a red "High risk" / 0% score when courier data is missing
 * (verdict === 'not_checked' or rate === null) or sample is too small ('low_sample').
 */
export function evaluateSuccessRate(fraud) {
    if (!fraud) {
        return { hasData: false, pct: null, delivered: 0, orders: 0, tier: 'none', verdictKey: 'Not checked' };
    }
    const orders = Math.max(0, Number(fraud.orders) || 0);
    const rawDelivered = Math.max(0, Number(fraud.delivered) || 0);
    const delivered = orders > 0 ? Math.min(rawDelivered, orders) : 0;
    const verdict = String(fraud.verdict || '').toLowerCase();
    const hasRate = fraud.rate !== null && fraud.rate !== undefined && Number.isFinite(Number(fraud.rate));

    // Deliberate blocklist / risky override stays High risk regardless of sample size
    if (verdict === 'risky' && !hasRate) {
        return { hasData: true, pct: 0, delivered, orders, tier: 'bad', verdictKey: 'High risk' };
    }

    // No courier data / no completed delivery outcomes yet -> Not checked (never red High risk!)
    if (verdict === 'not_checked' || !hasRate) {
        return {
            hasData: false,
            pct: null,
            delivered,
            orders,
            tier: 'none',
            verdictKey: orders === 0 ? 'New customer' : 'Not checked',
        };
    }

    const pct = Math.max(0, Math.min(100, Math.round(Number(fraud.rate))));
    if (verdict === 'low_sample') {
        return { hasData: true, pct, delivered, orders, tier: 'mid', verdictKey: 'Low sample' };
    }
    const tier = verdict === 'risky' ? 'bad' : pct >= 80 ? 'good' : pct >= 50 ? 'mid' : 'bad';
    const verdictKey = verdict === 'risky' ? 'High risk' : pct >= 80 ? 'Reliable' : pct >= 50 ? 'Medium risk' : 'High risk';
    return { hasData: true, pct, delivered, orders, tier, verdictKey };
}

/**
 * Deduplicates zone/area tokens when assembling a full shipping address
 * for packing slips and invoices.
 */
export function formatDeliveryAddress(address, zone, area) {
    const base = String(address || '').trim();
    const lower = base.toLowerCase();
    const parts = [];
    if (base) parts.push(base);
    if (area && !lower.includes(String(area).trim().toLowerCase())) {
        parts.push(String(area).trim());
    }
    if (zone && !lower.includes(String(zone).trim().toLowerCase())) {
        const z = String(zone).trim();
        if (!parts.some((p) => p.toLowerCase().includes(z.toLowerCase()))) {
            parts.push(z);
        }
    }
    return parts.join(', ');
}

/**
 * Formats an invoice number or phone cleanly for clipboard copy.
 */
export function formatCopyText(value) {
    return String(value ?? '').trim();
}
