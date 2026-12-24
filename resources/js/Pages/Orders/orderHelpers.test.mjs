import test from 'node:test';
import assert from 'node:assert/strict';
import {
    calcOrderTotals,
    mergeOrderItem,
    getSendCourierState,
    getOrderActionRules,
    formatWaUrl,
    evaluateSuccessRate,
    formatDeliveryAddress,
} from './orderHelpers.js';

test('calcOrderTotals computes subtotal, grand total, due, and overpaid accurately', () => {
    const res = calcOrderTotals({
        items: [
            { name: 'Cotton Three Piece', qty: 2, price: 1450 },
            { name: 'Silk Panjabi', qty: 1, price: 2100 },
        ],
        shipping: 80,
        discount: 100,
        advance: 500,
    });
    assert.equal(res.sub, 5000);
    assert.equal(res.grand, 4980);
    assert.equal(res.due, 4480);
    assert.equal(res.overpaid, 0);

    const over = calcOrderTotals({
        items: [{ name: 'Item', qty: 1, price: 400 }],
        shipping: 60,
        discount: 0,
        advance: 600,
    });
    assert.equal(over.grand, 460);
    assert.equal(over.due, 0);
    assert.equal(over.overpaid, 140);
});

test('mergeOrderItem increments matching product+variant and keeps distinct variants separate', () => {
    let list = mergeOrderItem([], { product_id: 10, variant_id: 1, name: 'Kurti (M)', qty: 1, price: 950 });
    list = mergeOrderItem(list, { product_id: 10, variant_id: 1, name: 'Kurti (M)', qty: 2, price: 950 });
    list = mergeOrderItem(list, { product_id: 10, variant_id: 2, name: 'Kurti (L)', qty: 1, price: 950 });
    list = mergeOrderItem(list, { product_id: null, variant_id: null, name: 'Custom Gift Wrap', qty: 1, price: 120 });

    assert.equal(list.length, 3);
    assert.equal(list[0].qty, 3);
    assert.equal(list[1].qty, 1);
    assert.equal(list[2].name, 'Custom Gift Wrap');
});

test('getSendCourierState shows Send/Retry strictly on unbooked Processing orders', () => {
    assert.deepEqual(getSendCourierState({ status: 'Processing', booked_at: null, booking_status: null }), {
        visible: true, isRetry: false, queued: false, booked: false,
    });
    assert.deepEqual(getSendCourierState({ status: 'Processing', booked_at: null, booking_status: 'failed' }), {
        visible: true, isRetry: true, queued: false, booked: false,
    });
    assert.deepEqual(getSendCourierState({ status: 'Processing', booked_at: null, booking_status: 'queued' }), {
        visible: false, isRetry: false, queued: true, booked: false,
    });
    assert.deepEqual(getSendCourierState({ status: 'Processing', booked_at: '18 Dec 2026', booking_status: 'booked' }), {
        visible: false, isRetry: false, queued: false, booked: true,
    });
    assert.deepEqual(getSendCourierState({ status: 'Pending', booked_at: null, booking_status: null }), {
        visible: false, isRetry: false, queued: false, booked: false,
    });
});

test('getOrderActionRules respects archive and delete eligibility', () => {
    assert.deepEqual(getOrderActionRules({ status: 'Pending', archived: false, can_archive: true, can_delete: true }), {
        canArchive: true, canUnarchive: false, canDelete: true,
    });
    assert.deepEqual(getOrderActionRules({ status: 'Shipped', archived: false, booked_at: '18 Dec', can_archive: true, can_delete: false }), {
        canArchive: true, canUnarchive: false, canDelete: false,
    });
    assert.deepEqual(getOrderActionRules({ status: 'Delivered', archived: true, can_archive: false, can_delete: false }), {
        canArchive: false, canUnarchive: true, canDelete: false,
    });
});

test('formatWaUrl normalizes Bangladesh phone formats', () => {
    assert.equal(formatWaUrl('01711-223344'), 'https://wa.me/8801711223344');
    assert.equal(formatWaUrl('+880 1812 998877'), 'https://wa.me/8801812998877');
    assert.equal(formatWaUrl(''), '');
});

test('evaluateSuccessRate clamps delivered <= orders and classifies risk tiers', () => {
    const good = evaluateSuccessRate({ rate: 92, delivered: 11, orders: 12 });
    assert.equal(good.tier, 'good');
    assert.equal(good.pct, 92);

    const mid = evaluateSuccessRate({ rate: 64, delivered: 7, orders: 11 });
    assert.equal(mid.tier, 'mid');

    const bad = evaluateSuccessRate({ rate: 30, delivered: 3, orders: 10 });
    assert.equal(bad.tier, 'bad');

    // Note 16: null rate never fabricates a percentage or High risk; delivered still clamps <= orders.
    const unchecked = evaluateSuccessRate({ rate: null, delivered: 14, orders: 6 });
    assert.equal(unchecked.delivered, 6);
    assert.equal(unchecked.pct, null);
    assert.equal(unchecked.hasData, false);
    assert.equal(unchecked.tier, 'none');

    // Numeric rate > 100 clamps to 100 and delivered clamps to orders.
    const clamped = evaluateSuccessRate({ rate: 140, delivered: 14, orders: 6 });
    assert.equal(clamped.delivered, 6);
    assert.equal(clamped.pct, 100);
    assert.equal(clamped.tier, 'good');

    const fresh = evaluateSuccessRate({ rate: null, delivered: 0, orders: 0 });
    assert.equal(fresh.hasData, false);
});

test('formatDeliveryAddress avoids duplicating area or zone already present in address', () => {
    assert.equal(
        formatDeliveryAddress('House 14, Road 6, Mirpur 10, Dhaka', 'Dhaka', 'Mirpur 10'),
        'House 14, Road 6, Mirpur 10, Dhaka',
    );
    assert.equal(
        formatDeliveryAddress('House 14, Road 6', 'Dhaka', 'Mirpur 10'),
        'House 14, Road 6, Mirpur 10, Dhaka',
    );
});
