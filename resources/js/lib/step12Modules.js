/**
 * Pure Finance, Reports, and View-as-Seller reconciliation & validation helpers.
 * Zero DOM/React dependencies — unit-tested directly via node:test.
 */

/**
 * Sum balances of active cash/mobile/bank accounts.
 * Inactive accounts are kept out of live operating cash unless explicitly included.
 */
export function sumAccountBalances(accounts = [], { includeInactive = false } = {}) {
    if (!Array.isArray(accounts)) return 0;
    return accounts.reduce((sum, acc) => {
        if (!acc) return sum;
        if (!includeInactive && acc.active === false) return sum;
        return sum + (Number(acc.balance) || 0);
    }, 0);
}

/**
 * Reconcile the Bangladeshi COD Money Bridge:
 * Delivered COD Sales - Courier Charges - Received in Bank/Cash = Still With Courier.
 */
export function reconcileCodBridge(bridge = {}) {
    const sales = Number(bridge?.sales) || 0;
    const charges = Number(bridge?.charges) || 0;
    const received = Number(bridge?.received) || 0;
    const expectedStill = Math.max(0, sales - charges - received);
    const still = bridge?.still != null ? Number(bridge.still) : expectedStill;
    const netReceivable = Math.max(0, sales - charges);
    const receivedPct = netReceivable > 0 ? Math.min(100, Math.round((received / netReceivable) * 100)) : 0;
    const chargePct = sales > 0 ? Math.round((charges / sales) * 1000) / 10 : 0;
    return {
        sales,
        charges,
        received,
        still,
        expectedStill,
        balanced: Math.abs(still - expectedStill) < 0.01,
        receivedPct,
        chargePct,
    };
}

/**
 * Reconcile daily cash flow rows: every row must satisfy in - out === net.
 */
export function reconcileCashFlowDays(days = []) {
    if (!Array.isArray(days)) {
        return { totalIn: 0, totalOut: 0, totalNet: 0, maxBar: 1, allRowsBalanced: true };
    }
    let totalIn = 0;
    let totalOut = 0;
    let totalNet = 0;
    let maxBar = 1;
    let allRowsBalanced = true;

    for (const d of days) {
        const inn = Number(d?.in) || 0;
        const out = Number(d?.out) || 0;
        const net = Number(d?.net) || 0;
        if (Math.abs((inn - out) - net) > 0.01) {
            allRowsBalanced = false;
        }
        totalIn += inn;
        totalOut += out;
        totalNet += net;
        if (inn > maxBar) maxBar = inn;
        if (out > maxBar) maxBar = out;
    }

    return {
        totalIn,
        totalOut,
        totalNet,
        maxBar,
        allRowsBalanced,
        totalsBalanced: Math.abs((totalIn - totalOut) - totalNet) < 0.01,
    };
}

/**
 * Reconcile Profit & Loss statement rows.
 * Separates line items from the `total: true` Net Profit row and verifies the sum.
 */
export function reconcilePlRows(rows = []) {
    if (!Array.isArray(rows)) {
        return {
            lineItems: [],
            totalRow: null,
            inflowSum: 0,
            outflowSum: 0,
            computedNet: 0,
            reportedNet: 0,
            balanced: true,
            maxAbs: 1,
        };
    }

    const lineItems = rows.filter((r) => r && !r.total);
    const totalRow = rows.find((r) => r && r.total) || null;

    let inflowSum = 0;
    let outflowSum = 0;
    let maxAbs = 1;

    for (const r of lineItems) {
        const amt = Number(r.amount) || 0;
        if (amt >= 0) inflowSum += amt;
        else outflowSum += Math.abs(amt);
        if (Math.abs(amt) > maxAbs) maxAbs = Math.abs(amt);
    }

    const computedNet = inflowSum - outflowSum;
    const reportedNet = totalRow ? (Number(totalRow.amount) || 0) : computedNet;
    if (Math.abs(reportedNet) > maxAbs) maxAbs = Math.abs(reportedNet);

    return {
        lineItems,
        totalRow,
        inflowSum,
        outflowSum,
        computedNet,
        reportedNet,
        balanced: Math.abs(computedNet - reportedNet) < 0.01,
        maxAbs,
    };
}

/**
 * Map a P&L line label honestly to its real traceable Laravel route.
 */
export function resolvePlTraceLink(keyOrLabel = '') {
    const raw = String(keyOrLabel || '').trim().toLowerCase();
    const byKey = {
        revenue: { href: '/orders', label: 'Orders' },
        cogs: { href: '/reports/product', label: 'Product report' },
        courier: { href: '/delivery/ledger', label: 'Courier ledger' },
        rto: { href: '/delivery/ledger', label: 'Courier ledger' },
        ads: { href: '/finance/income-expense?tab=expense', label: 'Expense ledger' },
        salary: { href: '/hrm/payroll', label: 'Payroll' },
        packaging: { href: '/finance/income-expense?tab=expense', label: 'Expense ledger' },
        rent: { href: '/finance/income-expense?tab=expense', label: 'Expense ledger' },
        sms: { href: '/finance/income-expense?tab=expense', label: 'Expense ledger' },
        warranty: { href: '/finance/income-expense?tab=expense', label: 'Expense ledger' },
        damage: { href: '/finance/income-expense?tab=expense', label: 'Expense ledger' },
        platform_bills: { href: '/finance/income-expense?tab=expense', label: 'Expense ledger' },
        other_opex: { href: '/finance/income-expense?tab=expense', label: 'Expense ledger' },
        other_income: { href: '/finance/income-expense?tab=income', label: 'Income ledger' },
    };
    if (byKey[raw]) return byKey[raw];
    if (raw.includes('sale') || raw.includes('revenue')) return { href: '/orders', label: 'Orders' };
    if (raw.includes('product cost') || raw.includes('cogs') || raw.includes('purchase')) return { href: '/reports/product', label: 'Product report' };
    if (raw.includes('courier') || raw.includes('delivery') || raw.includes('return') || raw.includes('rto')) return { href: '/delivery/ledger', label: 'Courier ledger' };
    if (raw.includes('ad') || raw.includes('marketing') || raw.includes('sms')) return { href: '/finance/income-expense?tab=expense', label: 'Expense ledger' };
    if (raw.includes('salary') || raw.includes('payroll') || raw.includes('staff')) return { href: '/hrm/payroll', label: 'Payroll' };
    if (raw.includes('other income')) return { href: '/finance/income-expense?tab=income', label: 'Income ledger' };
    if (raw.includes('expense') || raw.includes('rent') || raw.includes('packaging')) return { href: '/finance/income-expense?tab=expense', label: 'Expense ledger' };
    return { href: '/finance/cash-flow', label: 'Cash flow' };
}

/**
 * Reconcile Order Report rows by channel/source.
 */
export function reconcileOrderRows(rows = []) {
    if (!Array.isArray(rows) || rows.length === 0) {
        return { totalOrders: 0, totalSales: 0, weightedDeliveredPct: 0, weightedReturnedPct: 0, maxSales: 1 };
    }
    let totalOrders = 0;
    let totalSales = 0;
    let deliveredWeighted = 0;
    let returnedWeighted = 0;
    let maxSales = 1;

    for (const r of rows) {
        const orders = Number(r?.orders) || 0;
        const sales = Number(r?.sales) || 0;
        const delPct = Number(r?.delivered_pct) || 0;
        const retPct = Number(r?.returned_pct) || 0;
        totalOrders += orders;
        totalSales += sales;
        deliveredWeighted += orders * delPct;
        returnedWeighted += orders * retPct;
        if (sales > maxSales) maxSales = sales;
    }

    return {
        totalOrders,
        totalSales,
        weightedDeliveredPct: totalOrders > 0 ? Math.round((deliveredWeighted / totalOrders) * 10) / 10 : 0,
        weightedReturnedPct: totalOrders > 0 ? Math.round((returnedWeighted / totalOrders) * 10) / 10 : 0,
        maxSales,
    };
}

/**
 * Reconcile Product Report rows: totals strictly derived from rows.
 */
export function reconcileProductRows(rows = []) {
    if (!Array.isArray(rows) || rows.length === 0) {
        return { totalQty: 0, totalRevenue: 0, totalProfit: 0, blendedMarginPct: 0, maxProfit: 1, worstRow: null };
    }
    let totalQty = 0;
    let totalRevenue = 0;
    let totalProfit = 0;
    let maxProfit = 1;
    let worstRow = null;

    for (const r of rows) {
        const qty = Number(r?.qty) || 0;
        const revenue = Number(r?.revenue) || 0;
        const profit = Number(r?.profit) || 0;
        totalQty += qty;
        totalRevenue += revenue;
        totalProfit += profit;
        if (Math.abs(profit) > maxProfit) maxProfit = Math.abs(profit);
        if (!worstRow || (Number(r?.margin) || 0) < (Number(worstRow.margin) || 0)) {
            worstRow = r;
        }
    }

    const blendedMarginPct = totalRevenue > 0 ? Math.round((totalProfit / totalRevenue) * 1000) / 10 : 0;

    return {
        totalQty,
        totalRevenue,
        totalProfit,
        blendedMarginPct,
        maxProfit,
        worstRow,
    };
}

/**
 * Reconcile Employee Report rows: totals strictly derived from rows.
 */
export function reconcileEmployeeRows(rows = []) {
    if (!Array.isArray(rows) || rows.length === 0) {
        return { totalProcessed: 0, avgDeliveredPct: 0, avgReturnPct: 0, maxProcessed: 1 };
    }
    let totalProcessed = 0;
    let delWeighted = 0;
    let retWeighted = 0;
    let maxProcessed = 1;

    for (const r of rows) {
        const processed = Number(r?.processed) || 0;
        const del = Number(r?.delivered_pct) || 0;
        const ret = Number(r?.return_pct) || 0;
        totalProcessed += processed;
        delWeighted += processed * del;
        retWeighted += processed * ret;
        if (processed > maxProcessed) maxProcessed = processed;
    }

    return {
        totalProcessed,
        avgDeliveredPct: totalProcessed > 0 ? Math.round((delWeighted / totalProcessed) * 10) / 10 : 0,
        avgReturnPct: totalProcessed > 0 ? Math.round((retWeighted / totalProcessed) * 10) / 10 : 0,
        maxProcessed,
    };
}

/**
 * Reconcile Income/Expense category breakdown rows.
 */
export function reconcileCategoryBreakdown(byCategory = []) {
    if (!Array.isArray(byCategory)) {
        return { incomeTotal: 0, expenseTotal: 0, netTotal: 0, maxAmount: 1 };
    }
    let incomeTotal = 0;
    let expenseTotal = 0;
    let maxAmount = 1;

    for (const c of byCategory) {
        const amt = Number(c?.total) || 0;
        if (c?.kind === 'income') incomeTotal += amt;
        else expenseTotal += amt;
        if (amt > maxAmount) maxAmount = amt;
    }

    return {
        incomeTotal,
        expenseTotal,
        netTotal: incomeTotal - expenseTotal,
        maxAmount,
    };
}

/**
 * Normalize Laravel pagination or plain array lists cleanly.
 */
export function normalizeTransactionList(list) {
    if (Array.isArray(list)) return list;
    if (list && Array.isArray(list.data)) return list.data;
    return [];
}

/**
 * Client-side validation for Finance EntrySheet before submitting to POST /finance/transactions.
 */
export function validateFinanceEntry({ kind, amount, account_id, to_account_id, category_id }) {
    const numAmount = Number(amount);
    if (!Number.isFinite(numAmount) || numAmount <= 0) {
        return { valid: false, error: 'Enter a valid amount greater than 0.' };
    }
    if (!account_id) {
        return { valid: false, error: 'Select an account.' };
    }
    const isTransfer = ['transfer', 'deposit', 'withdrawal'].includes(kind);
    if (isTransfer) {
        if (!to_account_id) {
            return { valid: false, error: 'Select the destination account.' };
        }
        if (String(account_id) === String(to_account_id)) {
            return { valid: false, error: 'Source and destination accounts must be different.' };
        }
    }
    const needsCategory = kind === 'expense' || kind === 'income';
    if (needsCategory && !category_id) {
        return { valid: false, error: 'Select a category.' };
    }
    return { valid: true, error: null };
}

/**
 * Convert viewAs.seconds_left into a clean remaining-minutes integer (minimum 1 when active).
 */
export function computeViewAsMinutesLeft(secondsLeft) {
    const secs = Number(secondsLeft);
    if (!Number.isFinite(secs) || secs <= 0) return 0;
    return Math.max(1, Math.ceil(secs / 60));
}
