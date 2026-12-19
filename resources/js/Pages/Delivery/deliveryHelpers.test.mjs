import test from 'node:test';
import assert from 'node:assert/strict';
import {
    buildTrackingTimeline,
    calcSettlementBreakdown,
    computeConnectedCourierPerformance,
    dedupeConnectedCouriers,
    filterAgeBuckets,
    resolveEffectiveParcelStatus,
    summarizeLedger,
    validateCourierCredentials,
} from './deliveryHelpers.js';

test('dedupeConnectedCouriers removes Off rows, failed connections, and duplicates', () => {
    const input = [
        { id: 1, name: 'Pathao', label: 'Pathao', courier_type: 'PATHAO', is_active: true },
        { id: 2, name: 'Pathao Backup', label: 'Pathao', courier_type: 'PATHAO', is_active: true },
        { id: 3, name: 'Steadfast', label: 'Steadfast', courier_type: 'STEADFAST', is_active: false },
        { id: 4, name: 'Paperfly', label: 'Paperfly', courier_type: 'PAPERFLY', is_active: true, status: 'off' },
        { id: 5, name: 'Carrybee', label: 'Carrybee', courier_type: 'CARRYBEE', is_active: true },
        { id: 6, name: 'Broken Pathao', label: 'RedX', courier_type: 'REDX', is_active: true, credentials: { access_token: { set: false, value: '' } } },
    ];
    const out = dedupeConnectedCouriers(input);
    assert.equal(out.length, 2);
    assert.deepEqual(out.map((c) => c.key), ['pathao', 'carrybee']);
});

test('validateCourierCredentials blocks incomplete credentials and accepts valid or already-saved ones', () => {
    const bad = validateCourierCredentials('STEADFAST', { api_key: 'abc', api_secret: '' });
    assert.equal(bad.valid, false);
    assert.deepEqual(bad.missing, ['api_secret']);

    const okNew = validateCourierCredentials('STEADFAST', { api_key: 'abc', api_secret: 'xyz' });
    assert.equal(okNew.valid, true);

    const okSaved = validateCourierCredentials('STEADFAST', { api_key: '', api_secret: '' }, {
        credentials: { api_key: { set: true }, api_secret: { set: true } },
    });
    assert.equal(okSaved.valid, true);
});

test('resolveEffectiveParcelStatus automatically syncs Delivered and Returned states', () => {
    const d = resolveEffectiveParcelStatus({ status: 'Cancelled', courier_status: 'Delivered' });
    assert.equal(d.effectiveStatus, 'Delivered');
    assert.equal(d.autoResolved, true);
    assert.equal(d.tone, 'ok');

    const r = resolveEffectiveParcelStatus({ status: 'Delivered', courier_status: 'Return Pending' });
    assert.equal(r.effectiveStatus, 'Return Pending');
    assert.equal(r.autoResolved, true);
    assert.equal(r.tone, 'warn');

    const clean = resolveEffectiveParcelStatus({ status: 'Delivered', courier_status: 'Delivered' });
    assert.equal(clean.effectiveStatus, 'Delivered');
    assert.equal(clean.autoResolved, false);
});

test('buildTrackingTimeline generates ordered shipment milestones ending in outcome', () => {
    const steps = buildTrackingTimeline({
        invoice: 'INV-26068',
        product_name: 'Jamdani Saree',
        courier: 'Pathao',
        tracking_id: 'PTH8841748',
        shipped_at: '2026-12-13T14:52:00+06:00',
        district: 'Sylhet',
        status: 'Delivered',
        courier_status: 'Delivered',
        cod: 2330,
    });
    assert.equal(steps.length, 5);
    assert.equal(steps[0].done, true);
    assert.equal(steps[4].key, 'outcome');
    assert.equal(steps[4].done, true);
    assert.match(steps[4].title, /Delivered/);
});

test('settlement helpers compute COD, Charge, Payable, Paid and filter valid age buckets', () => {
    const b = calcSettlementBreakdown({ collected: 218400, charges: 10650, settled: 192600 });
    assert.equal(b.cod, 218400);
    assert.equal(b.charge, 10650);
    assert.equal(b.payable, 207750);
    assert.equal(b.paid, 192600);
    assert.equal(b.outstanding, 15150);

    const sum = summarizeLedger([
        { collected: 1000, charges: 60, settled: 900, delivered: 1 },
        { collected: 2000, charges: 120, settled: 1500, delivered: 2 },
    ]);
    assert.equal(sum.cod, 3000);
    assert.equal(sum.charge, 180);
    assert.equal(sum.payable, 2820);
    assert.equal(sum.paid, 2400);
    assert.equal(sum.outstanding, 420);
    assert.equal(sum.delivered, 3);

    const buckets = filterAgeBuckets({ Pending: 86, '0–7': 14200, '8–15': 8900, '16–30': 4080, '31+': 0 });
    assert.deepEqual(buckets, [['0–7', 14200], ['8–15', 8900], ['16–30', 4080], ['31+', 0]]);
});

test('computeConnectedCourierPerformance scopes strictly to connected couriers with no duplicates', () => {
    const connected = [
        { id: 1, label: 'Pathao', courier_type: 'PATHAO', is_active: true },
        { id: 2, label: 'Steadfast', courier_type: 'STEADFAST', is_active: true },
        { id: 3, label: 'RedX', courier_type: 'REDX', is_active: false },
    ];
    const analysis = [
        { courier: 'Pathao', delivered: 90, returned: 10 },
        { courier: 'Pathao', delivered: 50, returned: 50 }, // duplicate row must be ignored
        { courier: 'Steadfast', delivered: 80, returned: 20 },
        { courier: 'RedX', delivered: 10, returned: 10 }, // disconnected courier must be excluded
    ];
    const perf = computeConnectedCourierPerformance({ analysis, connectedCouriers: connected });
    assert.equal(perf.rows.length, 2);
    assert.equal(perf.rows[0].successRate, 90);
    assert.equal(perf.rows[1].successRate, 80);
    assert.equal(perf.bestCourier, 'Pathao');

    const empty = computeConnectedCourierPerformance({ analysis: [], parcels: [], connectedCouriers: [] });
    assert.equal(empty.rows.length, 0);
    assert.equal(empty.bestCourier, null);
});
