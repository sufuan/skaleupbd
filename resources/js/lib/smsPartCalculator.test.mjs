import assert from 'node:assert/strict';
import test from 'node:test';
import { calculateSmsParts } from './smsPartCalculator.js';

test('GSM-7 uses exact 145 chars per part (145/146/290/291 boundaries)', () => {
    assert.deepEqual(calculateSmsParts(''), {
        encoding: 'gsm7', isUnicode: false, units: 0, chars: 0, parts: 0, limitPerPart: 145, remaining: 145,
    });
    assert.equal(calculateSmsParts('a'.repeat(145)).parts, 1);
    assert.equal(calculateSmsParts('a'.repeat(145)).remaining, 0);
    assert.equal(calculateSmsParts('a'.repeat(146)).parts, 2);
    assert.equal(calculateSmsParts('a'.repeat(290)).parts, 2);
    assert.equal(calculateSmsParts('a'.repeat(291)).parts, 3);
});

test('GSM-7 extended characters (^ { } [ ] ~ | \\ €) count as 2 units each', () => {
    // 144 normal chars + 1 extended char '^' = 146 units -> 2 parts!
    const r = calculateSmsParts('a'.repeat(144) + '^');
    assert.equal(r.encoding, 'gsm7');
    assert.equal(r.units, 146);
    assert.equal(r.parts, 2);

    const ext = calculateSmsParts('^{}[]~|\\€');
    assert.equal(ext.encoding, 'gsm7');
    assert.equal(ext.units, 18); // 9 chars * 2 units
    assert.equal(ext.parts, 1);
});

test('Bangla / Unicode uses exact 70 single / 67 multi boundaries (70/71/134/135)', () => {
    assert.equal(calculateSmsParts('অ'.repeat(70)).parts, 1);
    assert.equal(calculateSmsParts('অ'.repeat(70)).encoding, 'unicode');
    assert.equal(calculateSmsParts('অ'.repeat(71)).parts, 2);
    assert.equal(calculateSmsParts('অ'.repeat(134)).parts, 2);
    assert.equal(calculateSmsParts('অ'.repeat(135)).parts, 3);
});

test('Single ৳ or emoji forces Unicode and emoji counts as 2+ UTF-16 units', () => {
    const taka = calculateSmsParts('Price 500 ৳');
    assert.equal(taka.encoding, 'unicode');
    assert.equal(taka.parts, 1);

    // 69 ASCII chars + 1 surrogate-pair emoji (😀 = 2 UTF-16 units) = 71 units -> 2 parts!
    const em = calculateSmsParts('a'.repeat(69) + '😀');
    assert.equal(em.encoding, 'unicode');
    assert.equal(em.units, 71);
    assert.equal(em.parts, 2);
});
