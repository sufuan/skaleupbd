/**
 * Pure domain helpers for Inventory & Purchase weighted-average costing,
 * margin evaluation, stock health badges, barcode normalization, and receiving math.
 *
 * Weighted average cost and margin are NEVER fabricated: missing or zero costs
 * remain null so the UI renders '—' rather than guessing numbers.
 */

const round2 = (n) => Math.round((Number(n) + Number.EPSILON) * 100) / 100;
const round1 = (n) => Math.round((Number(n) + Number.EPSILON) * 10) / 10;

export function parsePositiveNum(value) {
    if (value === null || value === undefined || value === '') return null;
    const num = Number(value);
    if (!Number.isFinite(num) || num < 0) return null;
    return num;
}

/**
 * Exact weighted average cost calculation when receiving stock:
 * - If incomingQty <= 0 or incomingUnitCost is missing/negative: returns currentCost (or null).
 * - If currentStock <= 0 or currentCost is unset: the incoming batch sets the new cost directly.
 * - Otherwise: ((currentStock * currentCost) + (incomingQty * incomingUnitCost)) / (currentStock + incomingQty)
 */
export function calcWeightedAverageCost(currentStock, currentCost, incomingQty, incomingUnitCost) {
    const qtyIn = Number(incomingQty);
    const costIn = parsePositiveNum(incomingUnitCost);
    const baseCost = parsePositiveNum(currentCost);
    const cleanBaseCost = baseCost !== null && baseCost > 0 ? baseCost : null;

    if (!Number.isFinite(qtyIn) || qtyIn <= 0 || costIn === null) {
        return cleanBaseCost;
    }

    const baseStock = Math.max(0, Number(currentStock) || 0);
    if (baseStock === 0 || cleanBaseCost === null) {
        return round2(costIn);
    }

    const totalUnits = baseStock + qtyIn;
    if (totalUnits <= 0) return cleanBaseCost;
    return round2(((baseStock * cleanBaseCost) + (qtyIn * costIn)) / totalUnits);
}

/**
 * Real profit and margin evaluation. Never assumes cost = 0 to show a fake 100% margin.
 */
export function calcMarginSummary(price, cost) {
    const sell = parsePositiveNum(price);
    const realCost = parsePositiveNum(cost);

    if (realCost === null || realCost <= 0 || sell === null || sell <= 0) {
        return {
            costKnown: realCost !== null && realCost > 0,
            profit: null,
            marginPct: null,
            markupPct: null,
        };
    }

    const profit = round2(sell - realCost);
    return {
        costKnown: true,
        profit,
        marginPct: round1((profit / sell) * 100),
        markupPct: round1((profit / realCost) * 100),
    };
}

/**
 * Evaluates a product or variant's real stock state for badges & card accents.
 */
export function getStockHealth(item) {
    if (!item) {
        return {
            state: 'out',
            label: 'Out of Stock',
            tone: 'bad',
            stripeClass: 'is-st-returned',
            available: 0,
            stockQty: 0,
            reservedQty: 0,
            alertQty: 5,
        };
    }

    const stockQty = Number(item.stock_qty ?? item.stock ?? 0) || 0;
    const reservedQty = Number(item.reserved_qty ?? 0) || 0;
    const available = item.available !== undefined && item.available !== null
        ? Number(item.available)
        : (stockQty - reservedQty);
    const alertQty = Math.max(0, Number(item.alert_qty ?? 5) || 0);
    const manageStock = item.manage_stock !== false;

    if (!manageStock) {
        return {
            state: 'untracked',
            label: 'Untracked',
            tone: 'neutral',
            stripeClass: 'is-st-cancelled',
            available,
            stockQty,
            reservedQty,
            alertQty,
        };
    }

    if (available < 0) {
        return {
            state: 'negative',
            label: 'Negative Stock',
            tone: 'bad',
            stripeClass: 'is-st-returned',
            available,
            stockQty,
            reservedQty,
            alertQty,
        };
    }

    if (available === 0) {
        return {
            state: 'out',
            label: 'Out of Stock',
            tone: 'bad',
            stripeClass: 'is-st-returned',
            available,
            stockQty,
            reservedQty,
            alertQty,
        };
    }

    const criticalCutoff = alertQty > 0 ? Math.max(1, Math.min(alertQty, Math.max(2, Math.floor(alertQty / 2)))) : 0;
    if (alertQty > 0 && available <= criticalCutoff) {
        return {
            state: 'critical',
            label: 'Critical Stock',
            tone: 'warn',
            stripeClass: 'is-st-pending-return',
            available,
            stockQty,
            reservedQty,
            alertQty,
        };
    }

    if (alertQty > 0 && available <= alertQty) {
        return {
            state: 'low',
            label: 'Low Stock',
            tone: 'warn',
            stripeClass: 'is-st-pending',
            available,
            stockQty,
            reservedQty,
            alertQty,
        };
    }

    return {
        state: 'healthy',
        label: 'In Stock',
        tone: 'ok',
        stripeClass: 'is-st-delivered',
        available,
        stockQty,
        reservedQty,
        alertQty,
    };
}

export function normalizeBarcodeValue(barcode, sku) {
    const b = String(barcode ?? '').trim();
    if (b) return b;
    return String(sku ?? '').trim();
}

export function generateEan13Candidate(seedId = 1000) {
    const baseNum = 894100000000 + Math.abs(Number(seedId) || Math.floor(1000 + Math.random() * 8999));
    const digits = String(baseNum).slice(0, 12).split('').map(Number);
    let sum = 0;
    for (let i = 0; i < 12; i++) {
        sum += digits[i] * (i % 2 === 0 ? 1 : 3);
    }
    const check = (10 - (sum % 10)) % 10;
    return digits.join('') + String(check);
}

export function calcPurchaseSummary(lines = []) {
    return lines.reduce((acc, line) => {
        const qty = Math.max(0, Number(line?.qty) || 0);
        const unitCost = Math.max(0, Number(line?.unit_cost) || 0);
        acc.lineCount += 1;
        acc.totalQty += qty;
        acc.totalAmount = round2(acc.totalAmount + qty * unitCost);
        return acc;
    }, { lineCount: 0, totalQty: 0, totalAmount: 0 });
}

/**
 * Preview stock and weighted average cost impact when receiving purchase lines.
 */
export function calcReceivePreview({
    currentStock = 0,
    currentCost = null,
    ordered = 0,
    alreadyReceived = 0,
    alreadyDamaged = 0,
    receiveNow = 0,
    damageNow = 0,
    unitCost = null,
}) {
    const leftBefore = Math.max(0, (Number(ordered) || 0) - (Number(alreadyReceived) || 0) - (Number(alreadyDamaged) || 0));
    const goodQty = Math.max(0, Math.min(leftBefore, Math.floor(Number(receiveNow) || 0)));
    const badQty = Math.max(0, Math.min(leftBefore - goodQty, Math.floor(Number(damageNow) || 0)));
    const leftAfter = Math.max(0, leftBefore - goodQty - badQty);
    const projectedStock = (Number(currentStock) || 0) + goodQty;
    const projectedAvgCost = calcWeightedAverageCost(currentStock, currentCost, goodQty, unitCost);

    return {
        leftBefore,
        goodQty,
        badQty,
        leftAfter,
        projectedStock,
        projectedAvgCost,
    };
}

/**
 * Clear 4-block financial summary for Purchase / Supplier views.
 */
export function calcPurchaseMoneyStrip(purchase) {
    const total = Number(purchase?.total ?? purchase?.amount ?? 0) || 0;
    const paid = Number(purchase?.paid ?? 0) || 0;
    const due = Math.max(0, Number(purchase?.due ?? (total - paid)) || 0);
    const overdue = Number(purchase?.overdue ?? 0) || 0;
    return {
        purchased: round2(total),
        paid: round2(paid),
        due: round2(due),
        overdue: round2(overdue),
    };
}

export function calcSupplierLedgerSummary(rows = []) {
    return rows.reduce((acc, r) => {
        acc.totalPurchased = round2(acc.totalPurchased + (Number(r.total_purchased ?? r.purchased ?? 0) || 0));
        acc.totalDue = round2(acc.totalDue + (Number(r.due ?? 0) || 0));
        acc.totalCredit = round2(acc.totalCredit + (Number(r.credit ?? 0) || 0));
        acc.totalOverdue = round2(acc.totalOverdue + (Number(r.overdue ?? 0) || 0));
        if ((Number(r.due) || 0) > 0) acc.dueSuppliers += 1;
        if ((Number(r.overdue) || 0) > 0) acc.overdueSuppliers += 1;
        return acc;
    }, {
        totalPurchased: 0,
        totalDue: 0,
        totalCredit: 0,
        totalOverdue: 0,
        dueSuppliers: 0,
        overdueSuppliers: 0,
    });
}
