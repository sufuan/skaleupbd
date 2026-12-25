import test from 'node:test';
import assert from 'node:assert/strict';
import {
    formatMoney,
    formatExactTooltip,
    hasRoundingDifference,
    roundHalfUp,
    groupLakhCrore,
} from './moneyFormat.js';
import { dhakaDate } from './dhakaDate.js';

test('roundHalfUp handles 0.5, 1.5, 2.5, negatives, zero, and 99999.995 edges', () => {
    assert.equal(roundHalfUp('0.5', 0), '1');
    assert.equal(roundHalfUp('1.5', 0), '2');
    assert.equal(roundHalfUp('2.5', 0), '3');
    assert.equal(roundHalfUp('-0.5', 0), '-1');
    assert.equal(roundHalfUp('-1.5', 0), '-2');
    assert.equal(roundHalfUp('99999.995', 0), '100000');
    assert.equal(roundHalfUp('99999.995', 2), '100000.00');
    assert.equal(roundHalfUp('-0.004', 0), '0');
    assert.equal(roundHalfUp('-0.004', 2), '0.00');
    assert.equal(roundHalfUp('125000000.50', 0), '125000001');
});

test('groupLakhCrore formats Bangladesh lakh and crore grouping', () => {
    assert.equal(groupLakhCrore('999'), '999');
    assert.equal(groupLakhCrore('1000'), '1,000');
    assert.equal(groupLakhCrore('100000'), '1,00,000');
    assert.equal(groupLakhCrore('12500000'), '1,25,00,000');
    assert.equal(groupLakhCrore('1234567890'), '1,23,45,67,890');
});

test('formatMoney supports whole, exact, ledger, Bangla & English digits, and signed mode', () => {
    assert.equal(formatMoney('12500000.50', { mode: 'whole', locale: 'en' }), '৳1,25,00,001');
    assert.equal(formatMoney('12500000.50', { mode: 'whole', locale: 'bn' }), '৳১,২৫,০০,০০১');
    assert.equal(formatMoney('12500000.50', { mode: 'exact', locale: 'bn' }), '৳১,২৫,০০,০০০.৫০');
    assert.equal(formatMoney('500', { mode: 'exact', locale: 'en' }), '৳500.00');
    assert.equal(formatMoney('1250.00', { mode: 'whole', locale: 'en', ledger: true }), '৳1,250');
    assert.equal(formatMoney('1250.50', { mode: 'whole', locale: 'en', ledger: true }), '৳1,250.50');
    assert.equal(formatMoney('1250.50', { mode: 'whole', locale: 'bn', ledger: true }), '৳১,২৫০.৫০');
    assert.equal(formatMoney('500', { mode: 'whole', locale: 'en', signed: true }), '+৳500');
    assert.equal(formatMoney('-500', { mode: 'whole', locale: 'bn', signed: true }), '-৳৫০০');
    assert.equal(formatMoney('0', { mode: 'whole', locale: 'bn', signed: true }), '৳০');
    assert.equal(formatExactTooltip('1250.5', 'bn'), '৳১,২৫০.৫০');
});

test('hasRoundingDifference detects when exact rounded total differs from sum of rounded rows', () => {
    assert.equal(hasRoundingDifference('0.80', ['0.40', '0.40'], 'whole'), true);
    assert.equal(hasRoundingDifference('0.80', ['0.40', '0.40'], 'exact'), false);
    assert.equal(hasRoundingDifference('100.00', ['40.00', '60.00'], 'whole'), false);
});

test('dhakaDate resolves UTC midnight-to-6am instants to the Dhaka calendar date', () => {
    // 2026-12-25T19:30:00Z is 2026-12-26 01:30:00 Asia/Dhaka
    assert.equal(dhakaDate(new Date('2026-12-25T19:30:00Z')), '2026-12-26');
    // 2026-12-25T17:59:59Z is 2026-12-25 23:59:59 Asia/Dhaka
    assert.equal(dhakaDate(new Date('2026-12-25T17:59:59Z')), '2026-12-25');
});
