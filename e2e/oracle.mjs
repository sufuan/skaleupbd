/**
 * Independent Exact-Decimal Oracle for Scalenow Bd E2E Verification.
 *
 * Computes expected Money (Account balances, Cash Flow, P&L, Receivables/Payables),
 * Stock (available + reserved + valuation), and Points strictly from the recorded
 * test actions — never from UI totals.
 *
 * Uses `decimal.js` when installed in `e2e/node_modules`, with a pure exact-integer
 * paisa fallback so `--self-test` works even before `npm install` in `e2e/`.
 */

let DecimalCtor = null;
try {
    const mod = await import('decimal.js');
    DecimalCtor = mod.default || mod.Decimal;
} catch {
    // Fallback exact-cents wrapper (2-decimal HALF_UP) until `cd e2e && npm install` runs.
    class FallbackDecimal {
        constructor(val) {
            if (val instanceof FallbackDecimal) {
                this.cents = val.cents;
            } else {
                const n = Number(val || 0);
                this.cents = Math.round((n + Number.EPSILON) * 100);
            }
        }
        plus(other) { const o = new FallbackDecimal(other); const r = new FallbackDecimal(0); r.cents = this.cents + o.cents; return r; }
        minus(other) { const o = new FallbackDecimal(other); const r = new FallbackDecimal(0); r.cents = this.cents - o.cents; return r; }
        times(other) { return new FallbackDecimal((this.cents / 100) * Number(other instanceof FallbackDecimal ? other.toNumber() : other)); }
        toFixed(dp = 2) { return (this.cents / 100).toFixed(dp); }
        toNumber() { return this.cents / 100; }
        gt(other) { return this.cents > new FallbackDecimal(other).cents; }
        lt(other) { return this.cents < new FallbackDecimal(other).cents; }
    }
    DecimalCtor = FallbackDecimal;
}

export const D = (v = 0) => new DecimalCtor(v);
export const money = (v = 0) => D(v).toFixed(2);

export class ScalenowOracle {
    constructor({ pointsPerOrder = 1 } = {}) {
        this.pointsPerOrder = pointsPerOrder;
        this.accounts = new Map(); // name -> { opening: D, txns: [] }
        this.products = new Map(); // sku -> { qty: number, reserved: number, cost: D, isCombo: boolean }
        this.orders = new Map();   // key -> order state
        this.purchases = new Map();
        this.pointsBalance = 0;
        this.pointLedger = [];
        this.events = [];
        this.courierReceivable = D(0);
        this.supplierPayable = D(0);
        this.posDue = D(0);
        this.pnl = {
            revenue: D(0),
            cogs: D(0),
            courierCost: D(0),
            rtoLoss: D(0),
            otherIncome: D(0),
            opex: D(0),
            damageLoss: D(0),
            smsCost: D(0),
        };
    }

    initAccount(name, opening = 0) {
        this.accounts.set(name, { opening: D(opening), txns: [] });
        this.events.push({ type: 'initAccount', name, opening: money(opening) });
    }

    initProduct(sku, { qty = 0, cost = 0, isCombo = false } = {}) {
        this.products.set(sku, { qty: Number(qty), reserved: 0, cost: D(cost), isCombo });
        this.events.push({ type: 'initProduct', sku, qty, cost: money(cost), isCombo });
    }

    postTxn(id, { account, dir, amount, kind = 'manual', source = 'manual', date = '' }) {
        const acc = this.accounts.get(account);
        if (!acc) throw new Error(`Unknown oracle account: ${account}`);
        const row = { id, dir, amount: D(amount), kind, source, date, voided: false, reversalOf: null };
        acc.txns.push(row);
        return row;
    }

    voidTxn(account, id, voidDate = '') {
        const acc = this.accounts.get(account);
        if (!acc) throw new Error(`Unknown oracle account: ${account}`);
        const orig = acc.txns.find((t) => t.id === id && !t.voided);
        if (!orig) throw new Error(`Txn not found or already voided: ${id}`);
        orig.voided = true;
        acc.txns.push({
            id: `reversal:${id}`,
            dir: orig.dir === 'in' ? 'out' : 'in',
            amount: orig.amount,
            kind: orig.kind,
            source: 'system',
            date: voidDate,
            voided: false,
            reversalOf: id,
        });
        if (orig.kind === 'expense' && orig.source === 'manual') {
            this.pnl.opex = this.pnl.opex.minus(orig.amount);
        } else if (orig.kind === 'income' && orig.source === 'manual') {
            this.pnl.otherIncome = this.pnl.otherIncome.minus(orig.amount);
        }
    }

    packApproved({ credits, validityType = 'monthly', note = '' }) {
        const replace = validityType === 'monthly' || validityType === 'custom';
        this.pointsBalance = replace ? Number(credits) : this.pointsBalance + Number(credits);
        this.pointLedger.push({ kind: 'purchase', credits: Number(credits), balanceAfter: this.pointsBalance, note });
    }

    deductOrderPoint(orderKey) {
        if (this.pointsBalance < this.pointsPerOrder) {
            throw new Error(`Insufficient oracle points for order ${orderKey}`);
        }
        this.pointsBalance -= this.pointsPerOrder;
        this.pointLedger.push({ kind: 'deduct', orderKey, delta: -this.pointsPerOrder, balanceAfter: this.pointsBalance });
    }

    createOrder(key, { items, deliveryCharge = 0, discount = 0, advance = 0, advanceAccount = 'Cash', isPos = false, courier = null }) {
        let subtotal = D(0);
        let cogs = D(0);
        for (const it of items) {
            const p = this.products.get(it.sku);
            if (!p) throw new Error(`Unknown SKU: ${it.sku}`);
            subtotal = subtotal.plus(D(it.price).times(it.qty));
            cogs = cogs.plus(p.cost.times(it.qty));
        }
        const grandTotal = subtotal.minus(D(discount)).plus(D(deliveryCharge));
        const adv = D(advance);
        const cod = grandTotal.minus(adv);

        this.deductOrderPoint(key);
        if (!isPos && adv.gt(0)) {
            this.postTxn(`adv:${key}`, { account: advanceAccount, dir: 'in', amount: adv, kind: 'advance', source: 'order' });
        }
        const state = { key, items, subtotal, discount: D(discount), deliveryCharge: D(deliveryCharge), grandTotal, advance: adv, cod, cogs, isPos, courier, status: isPos ? 'Delivered' : 'Pending' };
        this.orders.set(key, state);
        return state;
    }

    approveOrder(key) {
        const o = this.orders.get(key);
        o.status = 'Processing';
        for (const it of o.items) {
            this.products.get(it.sku).reserved += it.qty;
        }
    }

    deliverOrder(key, { handCashAccount = 'Cash', committedCourierCharge = 0 } = {}) {
        const o = this.orders.get(key);
        for (const it of o.items) {
            const p = this.products.get(it.sku);
            p.qty -= it.qty;
            p.reserved = Math.max(0, p.reserved - it.qty);
        }
        o.status = 'Delivered';
        this.pnl.revenue = this.pnl.revenue.plus(o.grandTotal);
        this.pnl.cogs = this.pnl.cogs.plus(o.cogs);
        if (!o.isPos) {
            if (o.courier) {
                const charge = D(committedCourierCharge);
                this.pnl.courierCost = this.pnl.courierCost.plus(charge);
                this.courierReceivable = this.courierReceivable.plus(o.cod.minus(charge));
            } else if (o.cod.gt(0)) {
                this.postTxn(`cod:${key}`, { account: handCashAccount, dir: 'in', amount: o.cod, kind: 'cod_received', source: 'order' });
            }
        }
    }

    posSale(key, { items, discount = 0, payments = [], due = 0 }) {
        const o = this.createOrder(key, { items, discount, isPos: true });
        this.deliverOrder(key);
        for (let i = 0; i < payments.length; i++) {
            const leg = payments[i];
            if (leg.method !== 'Credit' && D(leg.amount).gt(0)) {
                this.postTxn(`pos:${key}:${i}`, { account: leg.account, dir: 'in', amount: leg.amount, kind: 'pos_sale', source: 'pos' });
            }
        }
        if (D(due).gt(0)) {
            this.posDue = this.posDue.plus(D(due));
        }
        return o;
    }

    accountBalance(name) {
        const acc = this.accounts.get(name);
        let bal = acc.opening;
        for (const t of acc.txns) {
            bal = t.dir === 'in' ? bal.plus(t.amount) : bal.minus(t.amount);
        }
        return bal;
    }

    inventoryValuation() {
        let total = D(0);
        for (const p of this.products.values()) {
            if (p.isCombo || p.qty <= 0) continue;
            total = total.plus(p.cost.times(p.qty));
        }
        return total;
    }

    snapshot() {
        const balances = {};
        for (const name of this.accounts.keys()) {
            balances[name] = money(this.accountBalance(name));
        }
        const stock = {};
        for (const [sku, p] of this.products.entries()) {
            stock[sku] = { qty: p.qty, reserved: p.reserved, cost: money(p.cost) };
        }
        const grossProfit = this.pnl.revenue.minus(this.pnl.cogs);
        const contribution = grossProfit.minus(this.pnl.courierCost).minus(this.pnl.rtoLoss);
        const netProfit = contribution.plus(this.pnl.otherIncome).minus(this.pnl.opex).minus(this.pnl.damageLoss).minus(this.pnl.smsCost);
        return {
            pointsBalance: this.pointsBalance,
            balances,
            stock,
            inventoryValuation: money(this.inventoryValuation()),
            courierReceivable: money(this.courierReceivable),
            supplierPayable: money(this.supplierPayable),
            posDue: money(this.posDue),
            pnl: {
                revenue: money(this.pnl.revenue),
                cogs: money(this.pnl.cogs),
                grossProfit: money(grossProfit),
                courierCost: money(this.pnl.courierCost),
                rtoLoss: money(this.pnl.rtoLoss),
                contribution: money(contribution),
                otherIncome: money(this.pnl.otherIncome),
                opex: money(this.pnl.opex),
                netProfit: money(netProfit),
            },
        };
    }
}

if (process.argv.includes('--self-test')) {
    const o = new ScalenowOracle({ pointsPerOrder: 1 });
    o.initAccount('Cash', 10000);
    o.initAccount('bKash', 2500);
    o.initProduct('SKU-1', { qty: 10, cost: 83.33 });
    o.packApproved({ credits: 100, validityType: 'monthly' });
    o.createOrder('ORD-1', { items: [{ sku: 'SKU-1', qty: 3, price: 149.75 }], deliveryCharge: 60.5, discount: 59.89, advance: 100, advanceAccount: 'bKash' });
    o.approveOrder('ORD-1');
    o.deliverOrder('ORD-1', { handCashAccount: 'Cash' });
    o.postTxn('exp-1', { account: 'Cash', dir: 'out', amount: 500, kind: 'expense', source: 'manual' });
    o.pnl.opex = o.pnl.opex.plus(D(500));
    o.voidTxn('Cash', 'exp-1');
    const snap = o.snapshot();
    if (snap.pointsBalance !== 99 || snap.balances.Cash !== '10349.86' || snap.balances.bKash !== '2600.00' || snap.stock['SKU-1'].qty !== 7) {
        console.error('Oracle self-test FAILED:', snap);
        process.exit(1);
    }
    console.log('Oracle self-test PASSED:', JSON.stringify(snap));
}
