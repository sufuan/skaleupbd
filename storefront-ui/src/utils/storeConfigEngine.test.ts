import test from 'node:test';
import assert from 'node:assert/strict';
import { BUSINESS_TYPES, createInitialStoreConfig } from '../data/businessTypes';
import {
  applyAiToolCalls,
  applyElementStyle,
  applyFont,
  applySectionReorder,
  applySectionToggle,
  applyTemplateSwitch,
  applyTextUpdate,
  applyTheme,
  createHistory,
  deserializeStoreConfig,
  getElementStyleKey,
  pushHistory,
  redoHistory,
  sanitizeSubdomain,
  serializeStoreConfig,
  suggestSubdomainFromName,
  undoHistory,
  validateSubdomainAvailability,
} from './storeConfigEngine';

test('business types registry is data-driven with Fashion, E-commerce active and Restaurant, Pharmacy coming soon', () => {
  const byId = new Map(BUSINESS_TYPES.map((b) => [b.id, b]));
  assert.equal(byId.get('fashion')?.available, true);
  assert.equal(byId.get('ecommerce')?.available, true);
  assert.equal(byId.get('restaurant')?.available, false);
  assert.equal(byId.get('pharmacy')?.available, false);
});

test('fashion and ecommerce presets have required categories and at least 8 products with Taka prices', () => {
  const fashion = createInitialStoreConfig('fashion');
  assert.equal(fashion.categories.length, 9);
  assert.ok(fashion.products.length >= 8);
  assert.ok(fashion.products.every((p) => p.price > 0 && p.sizes && p.sizes.length > 0 && p.colors && p.colors.length > 0));

  const ecommerce = createInitialStoreConfig('ecommerce');
  assert.equal(ecommerce.categories.length, 6);
  assert.ok(ecommerce.products.length >= 8);
  assert.ok(ecommerce.products.every((p) => p.price > 0 && typeof p.rating === 'number'));
});

test('switching Intro templates preserves vendor texts across Classic, Modern, and Minimal', () => {
  const initial = createInitialStoreConfig('fashion');
  const edited = applyTextUpdate(initial, {
    sectionId: 'intro',
    field: 'title',
    value: 'Dhaka Heritage Studio',
    lang: 'en',
  });
  assert.equal(edited.changed, true);

  const toClassic = applyTemplateSwitch(edited.config, { sectionId: 'intro', template: 'classic' });
  assert.equal(toClassic.changed, true);
  assert.equal(toClassic.config.sections.intro.template, 'classic');
  assert.equal(toClassic.config.sections.intro.texts.en.title, 'Dhaka Heritage Studio');

  const toMinimal = applyTemplateSwitch(toClassic.config, { sectionId: 'intro', template: 'minimal' });
  assert.equal(toMinimal.changed, true);
  assert.equal(toMinimal.config.sections.intro.template, 'minimal');
  assert.equal(toMinimal.config.sections.intro.texts.en.title, 'Dhaka Heritage Studio');
});

test('theme and font validation accept valid hex/Banglish colors and Bangla fonts, reject invalid values', () => {
  const initial = createInitialStoreConfig('ecommerce');

  const redRes = applyTheme(initial, { primaryColor: 'lal' });
  assert.equal(redRes.changed, true);
  assert.equal(redRes.config.theme.primaryColor, '#DC2626');

  const badColor = applyTheme(initial, { primaryColor: 'javascript:alert(1)' });
  assert.equal(badColor.changed, false);
  assert.ok(badColor.error);

  const banglaFont = applyFont(initial, 'Hind Siliguri');
  assert.equal(banglaFont.changed, true);
  assert.equal(banglaFont.config.theme.fontFamily, 'Hind Siliguri');

  const badFont = applyFont(initial, 'Comic Sans Malicious');
  assert.equal(badFont.changed, false);
  assert.ok(badFont.error);
});

test('text update strips HTML tags and enforces character limits (100 subtitle, 20 button)', () => {
  const initial = createInitialStoreConfig('fashion');
  const htmlAttempt = applyTextUpdate(initial, {
    sectionId: 'intro',
    field: 'buttonText',
    value: '<script>alert(1)</script>Buy Now Super Extra Long Button Label',
    lang: 'en',
  });
  assert.equal(htmlAttempt.changed, true);
  assert.equal(htmlAttempt.config.sections.intro.texts.en.buttonText.includes('<script>'), false);
  assert.ok(htmlAttempt.config.sections.intro.texts.en.buttonText.length <= 20);

  const longSub = applyTextUpdate(initial, {
    sectionId: 'intro',
    field: 'subtitle',
    value: 'A'.repeat(160),
    lang: 'en',
  });
  assert.equal(longSub.config.sections.intro.texts.en.subtitle.length, 100);
});

test('section toggle and reorder operations work accurately', () => {
  const initial = createInitialStoreConfig('fashion');
  const hidden = applySectionToggle(initial, { sectionId: 'testimonials', visible: false });
  assert.equal(hidden.config.sections.testimonials.visible, false);

  const movedUp = applySectionReorder(hidden.config, { sectionId: 'offerBanner', direction: 'top' });
  assert.equal(movedUp.changed, true);
  assert.equal(movedUp.config.sectionOrder[1], 'offerBanner');
});

test('AI tool call batch applies multiple valid operations and collects errors safely', () => {
  const initial = createInitialStoreConfig('fashion');
  const result = applyAiToolCalls(initial, [
    { name: 'setTheme', args: { primaryColor: '#DC2626' } },
    { name: 'setFont', args: { fontFamily: 'Noto Sans Bengali' } },
    { name: 'reorderSections', args: { sectionId: 'specialOffers', direction: 'top' } },
  ]);
  assert.equal(result.errors.length, 0);
  assert.equal(result.appliedChanges.length, 3);
  assert.equal(result.nextConfig.theme.primaryColor, '#DC2626');
  assert.equal(result.nextConfig.theme.fontFamily, 'Noto Sans Bengali');
  assert.equal(result.nextConfig.sectionOrder[1], 'specialOffers');
});

test('Undo/Redo history and localStorage draft serialization work reliably', () => {
  const initial = createInitialStoreConfig('fashion');
  let history = createHistory(initial);
  const step1 = applyTheme(initial, { primaryColor: '#DC2626' }).config;
  history = pushHistory(history, step1);
  assert.equal(history.present.theme.primaryColor, '#DC2626');

  history = undoHistory(history);
  assert.equal(history.present.theme.primaryColor, initial.theme.primaryColor);

  history = redoHistory(history);
  assert.equal(history.present.theme.primaryColor, '#DC2626');

  const raw = serializeStoreConfig(history.present);
  const restored = deserializeStoreConfig(raw);
  assert.ok(restored);
  assert.equal(restored?.theme.primaryColor, '#DC2626');
  assert.equal(sanitizeSubdomain(' My Cool Shop!! '), 'mycoolshop');
});

test('styleElement applies validated per-element overrides with automatic button text contrast and reset', () => {
  const initial = createInitialStoreConfig('fashion');
  const styled = applyElementStyle(initial, {
    sectionId: 'intro',
    elementKind: 'button',
    backgroundColor: 'কালো',
    borderRadius: 'full',
  });
  assert.equal(styled.changed, true);
  const key = getElementStyleKey('intro', 'button');
  assert.equal(styled.config.elementStyles?.[key]?.backgroundColor, '#111827');
  assert.equal(styled.config.elementStyles?.[key]?.textColor, '#FFFFFF');
  assert.equal(styled.config.elementStyles?.[key]?.borderRadius, 'full');

  const whiteBtn = applyElementStyle(styled.config, {
    sectionId: 'intro',
    elementKind: 'button',
    backgroundColor: 'white',
  });
  assert.equal(whiteBtn.config.elementStyles?.[key]?.backgroundColor, '#FFFFFF');
  assert.equal(whiteBtn.config.elementStyles?.[key]?.textColor, '#0F172A');

  const badColor = applyElementStyle(whiteBtn.config, {
    sectionId: 'intro',
    elementKind: 'button',
    backgroundColor: 'expression(alert(1))',
  });
  assert.equal(badColor.changed, false);
  assert.ok(badColor.error);

  const resetRes = applyElementStyle(whiteBtn.config, {
    sectionId: 'intro',
    elementKind: 'button',
    reset: true,
  });
  assert.equal(resetRes.changed, true);
  assert.equal(resetRes.config.elementStyles?.[key], undefined);
});

test('wizard subdomain suggestion and mocked availability check validate names including Bangla input', () => {
  assert.equal(suggestSubdomainFromName('Noor Loom Boutique'), 'noor-loom-boutique');
  const bnSlug = suggestSubdomainFromName('নূর লুম');
  assert.ok(bnSlug.length >= 3 && /^[a-z0-9-]+$/.test(bnSlug));

  const valid = validateSubdomainAvailability('dhaka-threads');
  assert.equal(valid.status, 'valid');
  assert.equal(valid.normalized, 'dhaka-threads');

  const taken = validateSubdomainAvailability('shop');
  assert.equal(taken.status, 'taken');
  assert.ok(taken.suggestions.length >= 2);

  const tooShort = validateSubdomainAvailability('ab');
  assert.equal(tooShort.status, 'invalid');
});
