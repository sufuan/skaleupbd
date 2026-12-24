import test from 'node:test';
import assert from 'node:assert/strict';
import { isFirstTimeSellerLocked } from '../../resources/js/lib/storefrontOnboarding.js';
import { pickChartDateTicks, shouldShowFirstTimeCreateStorefront } from '../../resources/js/lib/step15Modules.js';

test('Q7-003: Platform admin in view-as-seller is NEVER locked to Create Storefront sidebar', () => {
    const locked = isFirstTimeSellerLocked({
        shellContext: 'shop',
        storeSetup: null,
        sfMenu: { hasStore: false },
        isPlatformAdmin: true,
        viewAs: { business_id: 1, shop_name: 'Demo Shop' },
    });
    assert.equal(locked, false);
});

test('Q7-003: Platform admin in view-as-seller NEVER sees FirstTimeNoStoreView on /dashboard', () => {
    const show = shouldShowFirstTimeCreateStorefront({
        sfMenu: { hasStore: false },
        storeSetup: null,
        isPlatformAdmin: true,
        viewAs: { business_id: 1, shop_name: 'Demo Shop' },
    });
    assert.equal(show, false);
});

test('Q7-003: Regular first-time seller with incomplete store setup stays locked as intended', () => {
    assert.equal(
        isFirstTimeSellerLocked({
            shellContext: 'shop',
            storeSetup: { complete: false },
            sfMenu: { hasStore: false },
            isPlatformAdmin: false,
            viewAs: null,
        }),
        true,
    );
    assert.equal(
        shouldShowFirstTimeCreateStorefront({
            sfMenu: { hasStore: false },
            storeSetup: { complete: false },
            isPlatformAdmin: false,
            viewAs: null,
        }),
        true,
    );
});

test('Q5-004: pickChartDateTicks produces at most 5 non-overlapping ticks keeping first and last date', () => {
    const thirtyDays = Array.from({ length: 30 }, (_, i) => ({ date: `Day ${i + 1}`, created: i, sent: 0 }));
    const ticks30 = pickChartDateTicks(thirtyDays, 5);
    assert.equal(ticks30.length, 5);
    assert.equal(ticks30[0], 'Day 1');
    assert.equal(ticks30[ticks30.length - 1], 'Day 30');

    const oneDay = [{ date: 'Dec 24', created: 5, sent: 3 }];
    assert.deepEqual(pickChartDateTicks(oneDay, 5), ['Dec 24']);
    assert.deepEqual(pickChartDateTicks([], 5), []);
});
