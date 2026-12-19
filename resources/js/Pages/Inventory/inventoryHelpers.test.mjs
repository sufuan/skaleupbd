import test from 'node:test';
import assert from 'node:assert/strict';
import {
    calcWeightedAverageCost,
    calcMarginSummary,
    getStockHealth,
    normalizeBarcodeValue,
    generateEan13Candidate,
    calcPurchaseSummary,
    calcReceivePreview,
    calcPurchaseMoneyStrip,
    calcSupplierLedgerSummary,
} from './inventoryHelpers.js';

test('calcWeightedAverageCost blends current stock & cost with incoming batch accurately', () => {
    // 10 units @ 500 + 10 units @ 700 = 20 units @ 600
    assert.equal(calcWeightedAverageCost(10, 500, 10, 700), 600);
    // 30 units @ 420 + 20 units @ 480 = (12600 + 9600) / 50 = 444
    assert.equal(calcWeightedAverageCost(30, 420, 20, 480), 444);
    // Fractional rounding to 2 decimals: (7*100 + 3*125)/10 = 107.5
    assert.equal(calcWeightedAverageCost(7, 100, 3, 125), 107.5);
});

test('calcWeightedAverageCost never fakes cost when unset or zero stock', () => {
    // Out of stock (0 units) -> new batch cost becomes exact weighted avg cost
    assert.equal(calcWeightedAverageCost(0, 500, 15, 650), 650);
    // Negative stock treated as 0 basis for new stock cost
    assert.equal(calcWeightedAverageCost(-3, 400, 10, 550), 550);
    // Current cost unknown (null/0) -> new batch cost sets average
    assert.equal(calcWeightedAverageCost(20, null, 10, 300), 300);
    // No incoming qty and no existing cost -> remains null (never faked)
    assert.equal(calcWeightedAverageCost(0, null, 0, null), null);
    assert.equal(calcWeightedAverageCost(12, 0, 0, ''), null);
    // Zero incoming qty preserves existing cost
    assert.equal(calcWeightedAverageCost(12, 450, 0, 999), 450);
});

test('calcMarginSummary refuses to fabricate profit when cost is missing', () => {
    assert.deepEqual(calcMarginSummary(1250, null), {
        costKnown: false,
        profit: null,
        marginPct: null,
        markupPct: null,
    });
    assert.deepEqual(calcMarginSummary(1250, 0), {
        costKnown: false,
        profit: null,
        marginPct: null,
        markupPct: null,
    });

    const known = calcMarginSummary(1000, 750);
    assert.equal(known.costKnown, true);
    assert.equal(known.profit, 250);
    assert.equal(known.marginPct, 25);
    assert.equal(known.markupPct, 33.3);
});

test('getStockHealth highlights stock 0, negative, critical, low, healthy, and untracked', () => {
    assert.equal(getStockHealth({ stock_qty: 0, reserved_qty: 0, alert_qty: 5 }).state, 'out');
    assert.equal(getStockHealth({ stock_qty: 3, reserved_qty: 3, alert_qty: 5 }).state, 'out');
    assert.equal(getStockHealth({ stock_qty: -2, reserved_qty: 0, alert_qty: 5 }).state, 'negative');
    assert.equal(getStockHealth({ stock_qty: 2, reserved_qty: 0, alert_qty: 10 }).state, 'critical');
    assert.equal(getStockHealth({ stock_qty: 6, reserved_qty: 0, alert_qty: 10 }).state, 'low');
    assert.equal(getStockHealth({ stock_qty: 25, reserved_qty: 2, alert_qty: 10 }).state, 'healthy');
    assert.equal(getStockHealth({ stock_qty: 0, manage_stock: false }).state, 'untracked');
});

test('barcode normalization and EAN-13 check digit generation', () => {
    assert.equal(normalizeBarcodeValue('8940001234567', 'SKU-101'), '8940001234567');
    assert.equal(normalizeBarcodeValue('', 'SKU-101'), 'SKU-101');
    const code = generateEan13Candidate(42);
    assert.equal(code.length, 13);
    assert.match(code, /^\d{13}$/);
});

test('calcPurchaseSummary & calcReceivePreview keep damaged units out of stock & cost calc', () => {
    const summary = calcPurchaseSummary([
        { qty: 10, unit_cost: 500 },
        { qty: 5, unit_cost: 320 },
    ]);
    assert.deepEqual(summary, { lineCount: 2, totalQty: 15, totalAmount: 6600 });

    const preview = calcReceivePreview({
        currentStock: 10,
        currentCost: 500,
        ordered: 20,
        alreadyReceived: 0,
        alreadyDamaged: 0,
        receiveNow: 10,
        damageNow: 2,
        unitCost: 600,
    });
    assert.equal(preview.goodQty, 10);
    assert.equal(preview.badQty, 2);
    assert.equal(preview.leftAfter, 8);
    assert.equal(preview.projectedStock, 20);
    assert.equal(preview.projectedAvgCost, 550);
});

test('supplier & purchase money strip totals match bills cleanly', () => {
    assert.deepEqual(calcPurchaseMoneyStrip({ total: 45000, paid: 30000, due: 15000, overdue: 5000 }), {
        purchased: 45000,
        paid: 30000,
        due: 15000,
        overdue: 5000,
    });

    const ledger = calcSupplierLedgerSummary([
        { total_purchased: 80000, due: 25000, credit: 0, overdue: 10000 },
        { total_purchased: 40000, due: 0, credit: 3000, overdue: 0 },
    ]);
    assert.deepEqual(ledger, {
        totalPurchased: 120000,
        totalDue: 25000,
        totalCredit: 3000,
        totalOverdue: 10000,
        dueSuppliers: 1,
        overdueSuppliers: 1,
    });
});
