import test from 'node:test';
import assert from 'node:assert/strict';
import {
    canCompletePosSale,
    classifyPosPaymentStatus,
    computePosPaymentState,
    filterPosProducts,
    suggestPosProducts,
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

test('Note 21: Partially Paid blocks overpay and empty/zero paid amount inline before submit', () => {
    const emptyPartial = computePosPaymentState({
        paymentMode: 'partially_paid',
        grandTotal: 400,
        selectedMethod: 'Cash',
        partialPaidInput: '',
    });
    assert.equal(emptyPartial.valid, false);
    assert.equal(emptyPartial.error, 'partial_requires_amount');

    const overpaid = computePosPaymentState({
        paymentMode: 'partially_paid',
        grandTotal: 400,
        selectedMethod: 'Cash',
        partialPaidInput: '2000',
    });
    assert.equal(overpaid.valid, false);
    assert.equal(overpaid.error, 'payment_overpaid');

    const guardOverpay = canCompletePosSale({
        cart: [{ product_id: 1, qty: 1 }],
        dueAmount: overpaid.remainingDue,
        customerName: 'Rahim',
        customerPhone: '01712345678',
        paymentValid: overpaid.valid,
        paymentError: overpaid.error,
    });
    assert.equal(guardOverpay.ok, false);
    assert.equal(guardOverpay.reason, 'payment_overpaid');
});

test('POS search & suggestions match by name, SKU, barcode, tag/alias, category, brand, and multi-word queries', () => {
    const sample = [
        {
            id: 1,
            name: 'Premium Cotton Panjabi - Navy',
            sku: 'PNJ-NVY-01',
            barcode: '',
            category: 'Panjabi',
            brand: 'Deshi Loom',
            aliases: 'eid panjabi, পাঞ্জাবি, cotton kurta',
            short_description: 'Breathable 100% cotton festive wear',
            featured: true,
            price: 1450,
            available: 12,
            variants: [{ id: 11, name: 'L / 42', sku: 'PNJ-NVY-L', price: 1450, available: 6 }],
        },
        {
            id: 2,
            name: 'Genuine Leather Wallet',
            sku: 'WLT-BRN-02',
            barcode: '8901234567890',
            category: 'Accessories',
            brand: 'Apex Craft',
            aliases: 'moneybag, মানিব্যাগ, gift wallet',
            short_description: 'Slim bifold men wallet',
            featured: false,
            price: 650,
            available: 20,
            variants: [],
        },
        {
            id: 3,
            name: 'Out Of Stock Saree',
            sku: 'SR-00',
            barcode: '',
            category: 'Saree',
            aliases: 'jamdani',
            price: 3500,
            available: 0,
            variants: [],
        },
    ];

    // Empty query suggests in-stock products (featured first), excludes out-of-stock
    const defaults = suggestPosProducts(sample, '', 5);
    assert.equal(defaults.length, 2);
    assert.equal(defaults[0].product.id, 1);

    // Search by Bangla tag/alias without barcode
    assert.equal(filterPosProducts(sample, { query: 'মানিব্যাগ' }).length, 1);
    assert.equal(suggestPosProducts(sample, 'eid পাঞ্জাবি')[0].product.id, 1);

    // Search by SKU & multi-word name + variant
    assert.equal(suggestPosProducts(sample, 'PNJ-NVY-L')[0].variant.id, 11);
    assert.equal(filterPosProducts(sample, { query: 'cotton navy 42' }).length, 1);

    // Search by brand or short description
    assert.equal(filterPosProducts(sample, { query: 'Deshi Loom' }).length, 1);
    assert.equal(filterPosProducts(sample, { query: 'bifold' }).length, 1);

    // Search by exact barcode
    assert.equal(suggestPosProducts(sample, '8901234567890')[0].product.id, 2);
});
