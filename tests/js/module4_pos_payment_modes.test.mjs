import test from 'node:test';
import assert from 'node:assert/strict';
import {
    canCompletePosSale,
    classifyPosPaymentStatus,
    computePosPaymentState,
} from '../../resources/js/Pages/Pos/posHelpers.js';

test('POS payment modes: Full Paid requires full amount and computes change', () => {
    const exact = computePosPaymentState({
        paymentMode: 'full_paid',
        grandTotal: 1200,
        selectedMethod: 'Cash',
        isCashMethod: true,
        cashInfo: { hasInput: true, received: 1500 },
    });
    assert.equal(exact.valid, true);
    assert.equal(exact.remainingDue, 0);
    assert.equal(exact.changeDue, 300);
    assert.equal(exact.primaryMethod, 'Cash');
});

test('POS payment modes: Partially Paid records partial payment and tracks remaining due', () => {
    const partial = computePosPaymentState({
        paymentMode: 'partially_paid',
        grandTotal: 1200,
        selectedMethod: 'bKash',
        singleRef: 'TRX998',
        partialPaidInput: '500',
    });
    assert.equal(partial.valid, true);
    assert.equal(partial.totalPaid, 500);
    assert.equal(partial.remainingDue, 700);
    assert.equal(partial.primaryMethod, 'bKash');
    assert.equal(partial.activeLines.length, 1);

    // Due > 0 requires customer name & mobile number
    const blocked = canCompletePosSale({
        cart: [{ product_id: 1, qty: 1 }],
        dueAmount: partial.remainingDue,
        customerName: '',
        customerPhone: '',
        paymentValid: partial.valid,
    });
    assert.equal(blocked.ok, false);
    assert.equal(blocked.reason, 'due_requires_customer');

    const allowed = canCompletePosSale({
        cart: [{ product_id: 1, qty: 1 }],
        dueAmount: partial.remainingDue,
        customerName: 'Rahim',
        customerPhone: '01712345678',
        paymentValid: partial.valid,
    });
    assert.equal(allowed.ok, true);
});

test('POS payment modes: Unpaid sets paid=0, primaryMethod=Due, and 100% remaining due', () => {
    const unpaid = computePosPaymentState({
        paymentMode: 'unpaid',
        grandTotal: 1850,
        selectedMethod: 'Cash',
    });
    assert.equal(unpaid.valid, true);
    assert.equal(unpaid.totalPaid, 0);
    assert.equal(unpaid.remainingDue, 1850);
    assert.equal(unpaid.primaryMethod, 'Due');
    assert.deepEqual(unpaid.activeLines, []);
});

test('classifyPosPaymentStatus accurately labels full_paid, partially_paid, and unpaid', () => {
    assert.equal(classifyPosPaymentStatus(1000, 1000), 'full_paid');
    assert.equal(classifyPosPaymentStatus(1000, 400), 'partially_paid');
    assert.equal(classifyPosPaymentStatus(1000, 0), 'unpaid');
});
