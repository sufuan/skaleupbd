import test from 'node:test';
import assert from 'node:assert/strict';
import { evaluateSuccessRate } from '../../resources/js/Pages/Orders/orderHelpers.js';

test('Note 16: null fraud returns Not checked with neutral tier', () => {
    const res = evaluateSuccessRate(null);
    assert.equal(res.hasData, false);
    assert.equal(res.pct, null);
    assert.equal(res.tier, 'none');
    assert.equal(res.verdictKey, 'Not checked');
});

test('Note 16: not_checked with orders > 0 never fabricates 0% or High risk', () => {
    const res = evaluateSuccessRate({ orders: 2, delivered: 0, rate: null, verdict: 'not_checked' });
    assert.equal(res.hasData, false);
    assert.equal(res.pct, null);
    assert.equal(res.tier, 'none');
    assert.equal(res.verdictKey, 'Not checked');
});

test('Note 16: not_checked with 0 orders returns New customer in neutral tier', () => {
    const res = evaluateSuccessRate({ orders: 0, delivered: 0, rate: null, verdict: 'not_checked' });
    assert.equal(res.hasData, false);
    assert.equal(res.pct, null);
    assert.equal(res.tier, 'none');
    assert.equal(res.verdictKey, 'New customer');
});

test('Note 16: low_sample returns amber Low sample, never red High risk', () => {
    const res = evaluateSuccessRate({ orders: 1, delivered: 0, rate: 0, verdict: 'low_sample' });
    assert.equal(res.hasData, true);
    assert.equal(res.pct, 0);
    assert.equal(res.tier, 'mid');
    assert.equal(res.verdictKey, 'Low sample');
});

test('Note 16: deliberate risky verdict stays red High risk', () => {
    const res = evaluateSuccessRate({ orders: 4, delivered: 1, rate: 25, verdict: 'risky' });
    assert.equal(res.hasData, true);
    assert.equal(res.pct, 25);
    assert.equal(res.tier, 'bad');
    assert.equal(res.verdictKey, 'High risk');
});

test('Note 16: high rate safe customer is green Reliable', () => {
    const res = evaluateSuccessRate({ orders: 5, delivered: 5, rate: 100, verdict: 'safe' });
    assert.equal(res.hasData, true);
    assert.equal(res.pct, 100);
    assert.equal(res.tier, 'good');
    assert.equal(res.verdictKey, 'Reliable');
});
