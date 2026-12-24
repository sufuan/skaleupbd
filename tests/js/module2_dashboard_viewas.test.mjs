import test from 'node:test';
import assert from 'node:assert/strict';
import { isFirstTimeSellerLocked } from '../../resources/js/lib/storefrontOnboarding.js';
import { shouldShowFirstTimeCreateStorefront } from '../../resources/js/lib/step15Modules.js';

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
