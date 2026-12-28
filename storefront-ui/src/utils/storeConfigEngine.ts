import { ALLOWED_FONTS } from '../data/fonts.ts';
import { DEFAULT_SECTION_ORDER, SECTION_LABELS, SECTION_TEMPLATES } from '../data/templates.ts';
import type {
  AiAppliedChange,
  AiToolCall,
  EditableElementKind,
  ElementStyleOverride,
  FontFamilyId,
  Language,
  LocalizedSectionText,
  PageId,
  SectionId,
  StoreConfig,
} from '../types/store.ts';

export const DRAFT_STORAGE_KEY = 'scalenow_store_builder_draft_v1';

const HEX_COLOR_RE = /^#([0-9a-fA-F]{6}|[0-9a-fA-F]{3})$/;

const NAMED_COLORS: Record<string, string> = {
  red: '#DC2626',
  lal: '#DC2626',
  'লাল': '#DC2626',
  crimson: '#BE123C',
  rose: '#E11D48',
  pink: '#DB2777',
  golapi: '#DB2777',
  'গোলাপি': '#DB2777',
  green: '#059669',
  shobuj: '#059669',
  sobuj: '#059669',
  'সবুজ': '#059669',
  emerald: '#0F766E',
  teal: '#0D9488',
  blue: '#2563EB',
  nil: '#2563EB',
  neel: '#2563EB',
  'নীল': '#2563EB',
  indigo: '#4338CA',
  navy: '#1E3A8A',
  orange: '#EA580C',
  komola: '#EA580C',
  'কমলা': '#EA580C',
  amber: '#D97706',
  gold: '#B45309',
  yellow: '#CA8A04',
  holud: '#CA8A04',
  'হলুদ': '#CA8A04',
  purple: '#7C3AED',
  beguni: '#7C3AED',
  'বেগুনি': '#7C3AED',
  black: '#111827',
  kalo: '#111827',
  'কালো': '#111827',
  white: '#FFFFFF',
  sada: '#FFFFFF',
  'সাদা': '#FFFFFF',
  cream: '#FAF7F2',
  'ক্রিম': '#FAF7F2',
  beige: '#F5F0E6',
  light: '#F8FAFC',
  'হালকা': '#F8FAFC',
  gray: '#64748B',
  grey: '#64748B',
  'ধূসর': '#64748B',
  maroon: '#881337',
  'মেরুন': '#881337',
  cyan: '#0891B2',
  slate: '#0F172A',
  charcoal: '#1F2937',
  brown: '#78350F',
};

const VALID_ELEMENT_KINDS = new Set<EditableElementKind>([
  'section',
  'promoTitle',
  'title',
  'subtitle',
  'button',
]);

const ELEMENT_KIND_LABELS: Record<EditableElementKind, Record<Language, string>> = {
  section: { en: 'section', bn: 'সেকশন' },
  promoTitle: { en: 'promo label', bn: 'প্রোমো ব্যাজ' },
  title: { en: 'headline', bn: 'শিরোনাম' },
  subtitle: { en: 'subtitle', bn: 'সাবটাইটেল' },
  button: { en: 'button', bn: 'বাটন' },
};

export function getElementStyleKey(sectionId: SectionId, elementKind: EditableElementKind): string {
  return `${sectionId}.${elementKind}`;
}

function isLightHexColor(hex: string): boolean {
  const clean = hex.replace('#', '');
  if (clean.length !== 6) return false;
  const r = parseInt(clean.slice(0, 2), 16) / 255;
  const g = parseInt(clean.slice(2, 4), 16) / 255;
  const b = parseInt(clean.slice(4, 6), 16) / 255;
  const luminance = 0.2126 * r + 0.7152 * g + 0.0722 * b;
  return luminance > 0.62;
}

function normalizeBorderRadius(input: unknown): ElementStyleOverride['borderRadius'] | null {
  if (typeof input !== 'string') return null;
  const v = input.trim().toLowerCase();
  if (v === 'none' || v === 'square' || v === 'sharp' || v === '0') return 'none';
  if (v === 'sm' || v === 'small') return 'sm';
  if (v === 'md' || v === 'medium') return 'md';
  if (v === 'lg' || v === 'large' || v === 'rounded') return 'lg';
  if (v === 'full' || v === 'pill' || v === 'round' || v === 'circle') return 'full';
  return null;
}

function normalizeFontSize(input: unknown): ElementStyleOverride['fontSize'] | null {
  if (typeof input !== 'string') return null;
  const v = input.trim().toLowerCase();
  if (v === 'sm' || v === 'small') return 'sm';
  if (v === 'md' || v === 'medium' || v === 'normal' || v === 'base') return 'md';
  if (v === 'lg' || v === 'large' || v === 'big') return 'lg';
  if (v === 'xl' || v === 'xlarge' || v === 'huge' || v === 'extra-large') return 'xl';
  return null;
}

function normalizeFontWeight(input: unknown): ElementStyleOverride['fontWeight'] | null {
  if (typeof input !== 'string') return null;
  const v = input.trim().toLowerCase();
  if (v === 'normal' || v === 'regular' || v === '400') return 'normal';
  if (v === 'medium' || v === '500') return 'medium';
  if (v === 'semibold' || v === '600') return 'semibold';
  if (v === 'bold' || v === '700') return 'bold';
  if (v === 'extrabold' || v === 'black' || v === '800') return 'extrabold';
  return null;
}

const TEXT_FIELD_LIMITS: Record<keyof LocalizedSectionText, number> = {
  promoTitle: 80,
  title: 80,
  subtitle: 100,
  buttonText: 20,
};

const VALID_SECTION_IDS = new Set<SectionId>(DEFAULT_SECTION_ORDER);

export function normalizeHexColor(input: unknown): string | null {
  if (typeof input !== 'string') return null;
  const trimmed = input.trim();
  if (HEX_COLOR_RE.test(trimmed)) {
    if (trimmed.length === 4) {
      const r = trimmed[1];
      const g = trimmed[2];
      const b = trimmed[3];
      return `#${r}${r}${g}${g}${b}${b}`.toUpperCase();
    }
    return trimmed.toUpperCase();
  }
  const lowered = trimmed.toLowerCase();
  if (NAMED_COLORS[lowered]) {
    return NAMED_COLORS[lowered];
  }
  return null;
}

export function sanitizePlainText(input: unknown, maxLength: number): string {
  if (typeof input !== 'string') return '';
  // Strip any HTML tags to ensure AI or user input never injects raw HTML
  const stripped = input.replace(/<[^>]*>/g, '').replace(/\s+/g, ' ').trim();
  return stripped.slice(0, maxLength);
}

export function normalizeFontFamily(input: unknown): FontFamilyId | null {
  if (typeof input !== 'string') return null;
  const query = input.trim().toLowerCase();
  for (const font of ALLOWED_FONTS) {
    if (font.toLowerCase() === query) return font;
  }
  if (query.includes('siliguri') || query.includes('hind') || query.includes('শিলিগুড়ি')) {
    return 'Hind Siliguri';
  }
  if (query.includes('noto') || query.includes('bengali') || query.includes('bangla') || query.includes('বাংলা')) {
    return 'Noto Sans Bengali';
  }
  if (query.includes('playfair') || query.includes('serif')) {
    return 'Playfair Display';
  }
  if (query.includes('jakarta')) {
    return 'Plus Jakarta Sans';
  }
  if (query.includes('dm')) {
    return 'DM Sans';
  }
  if (query.includes('outfit')) {
    return 'Outfit';
  }
  return null;
}

export function isValidSectionId(input: unknown): input is SectionId {
  return typeof input === 'string' && VALID_SECTION_IDS.has(input as SectionId);
}

export function applyTheme(
  config: StoreConfig,
  params: { primaryColor?: unknown; secondaryColor?: unknown }
): { config: StoreConfig; changed: boolean; error?: string; summaryEn?: string; summaryBn?: string } {
  const nextPrimary =
    params.primaryColor !== undefined ? normalizeHexColor(params.primaryColor) : config.theme.primaryColor;
  const nextSecondary =
    params.secondaryColor !== undefined ? normalizeHexColor(params.secondaryColor) : config.theme.secondaryColor;

  if (params.primaryColor !== undefined && !nextPrimary) {
    return { config, changed: false, error: `Invalid primary color: ${String(params.primaryColor)}` };
  }
  if (params.secondaryColor !== undefined && !nextSecondary) {
    return { config, changed: false, error: `Invalid secondary color: ${String(params.secondaryColor)}` };
  }

  const finalPrimary = nextPrimary ?? config.theme.primaryColor;
  const finalSecondary = nextSecondary ?? config.theme.secondaryColor;

  if (finalPrimary === config.theme.primaryColor && finalSecondary === config.theme.secondaryColor) {
    return { config, changed: false };
  }

  const partsEn: string[] = [];
  const partsBn: string[] = [];
  if (finalPrimary !== config.theme.primaryColor) {
    partsEn.push(`primary color to ${finalPrimary}`);
    partsBn.push(`প্রাইমারি রঙ ${finalPrimary}`);
  }
  if (finalSecondary !== config.theme.secondaryColor) {
    partsEn.push(`secondary color to ${finalSecondary}`);
    partsBn.push(`সেকেন্ডারি রঙ ${finalSecondary}`);
  }

  return {
    config: {
      ...config,
      theme: {
        ...config.theme,
        primaryColor: finalPrimary,
        secondaryColor: finalSecondary,
      },
    },
    changed: true,
    summaryEn: `Updated ${partsEn.join(' and ')}`,
    summaryBn: `${partsBn.join(' এবং ')} পরিবর্তন করা হয়েছে`,
  };
}

export function applyFont(
  config: StoreConfig,
  fontFamily: unknown
): { config: StoreConfig; changed: boolean; error?: string; summaryEn?: string; summaryBn?: string } {
  const normalized = normalizeFontFamily(fontFamily);
  if (!normalized) {
    return {
      config,
      changed: false,
      error: `Unsupported font family: ${String(fontFamily)}. Allowed: ${ALLOWED_FONTS.join(', ')}`,
    };
  }
  if (normalized === config.theme.fontFamily) {
    return { config, changed: false };
  }
  return {
    config: {
      ...config,
      theme: {
        ...config.theme,
        fontFamily: normalized,
      },
    },
    changed: true,
    summaryEn: `Changed font family to ${normalized}`,
    summaryBn: `ফন্ট পরিবর্তন করে ${normalized} করা হয়েছে`,
  };
}

export function applyTextUpdate(
  config: StoreConfig,
  params: {
    sectionId: unknown;
    field: unknown;
    value: unknown;
    lang?: unknown;
  }
): { config: StoreConfig; changed: boolean; error?: string; summaryEn?: string; summaryBn?: string } {
  if (!isValidSectionId(params.sectionId)) {
    return { config, changed: false, error: `Unknown section: ${String(params.sectionId)}` };
  }
  const validFields: Array<keyof LocalizedSectionText> = ['promoTitle', 'title', 'subtitle', 'buttonText'];
  if (typeof params.field !== 'string' || !validFields.includes(params.field as keyof LocalizedSectionText)) {
    return { config, changed: false, error: `Invalid text field: ${String(params.field)}` };
  }
  const field = params.field as keyof LocalizedSectionText;
  const lang: Language = params.lang === 'bn' ? 'bn' : params.lang === 'en' ? 'en' : config.storeLanguage;
  const sanitized = sanitizePlainText(params.value, TEXT_FIELD_LIMITS[field]);

  const section = config.sections[params.sectionId];
  const nextSection = {
    ...section,
    texts: {
      ...section.texts,
      [lang]: {
        ...section.texts[lang],
        [field]: sanitized,
      },
    },
  };

  return {
    config: {
      ...config,
      sections: {
        ...config.sections,
        [params.sectionId]: nextSection,
      },
    },
    changed: true,
    summaryEn: `Updated ${SECTION_LABELS[params.sectionId].en} ${field} (${lang.toUpperCase()})`,
    summaryBn: `${SECTION_LABELS[params.sectionId].bn}-এর লেখা আপডেট করা হয়েছে`,
  };
}

export function applyTemplateSwitch(
  config: StoreConfig,
  params: { sectionId: unknown; template: unknown }
): { config: StoreConfig; changed: boolean; error?: string; summaryEn?: string; summaryBn?: string } {
  if (!isValidSectionId(params.sectionId)) {
    return { config, changed: false, error: `Unknown section: ${String(params.sectionId)}` };
  }
  if (typeof params.template !== 'string') {
    return { config, changed: false, error: 'Template name is required' };
  }
  const options = SECTION_TEMPLATES[params.sectionId];
  const target = params.template.trim().toLowerCase();
  const matched = options.find(
    (opt) => opt.id.toLowerCase() === target || opt.name.toLowerCase().includes(target)
  );
  if (!matched) {
    return {
      config,
      changed: false,
      error: `Invalid template "${params.template}" for ${params.sectionId}. Available: ${options
        .map((o) => o.id)
        .join(', ')}`,
    };
  }

  const current = config.sections[params.sectionId];
  if (current.template === matched.id) {
    return { config, changed: false };
  }

  // Preserves all vendor texts, visibility, and uploaded images
  return {
    config: {
      ...config,
      sections: {
        ...config.sections,
        [params.sectionId]: {
          ...current,
          template: matched.id,
        },
      },
    },
    changed: true,
    summaryEn: `Switched ${SECTION_LABELS[params.sectionId].en} to ${matched.name}`,
    summaryBn: `${SECTION_LABELS[params.sectionId].bn}-এর টেমপ্লেট ${matched.labelBn} করা হয়েছে`,
  };
}

export function applySectionToggle(
  config: StoreConfig,
  params: { sectionId: unknown; visible: unknown }
): { config: StoreConfig; changed: boolean; error?: string; summaryEn?: string; summaryBn?: string } {
  if (!isValidSectionId(params.sectionId)) {
    return { config, changed: false, error: `Unknown section: ${String(params.sectionId)}` };
  }
  if (typeof params.visible !== 'boolean') {
    return { config, changed: false, error: 'visible must be a boolean' };
  }
  const current = config.sections[params.sectionId];
  if (current.visible === params.visible) {
    return { config, changed: false };
  }

  return {
    config: {
      ...config,
      sections: {
        ...config.sections,
        [params.sectionId]: {
          ...current,
          visible: params.visible,
        },
      },
    },
    changed: true,
    summaryEn: `${params.visible ? 'Shown' : 'Hidden'} ${SECTION_LABELS[params.sectionId].en}`,
    summaryBn: `${SECTION_LABELS[params.sectionId].bn} ${params.visible ? 'দৃশ্যমান' : 'লুকানো'} করা হয়েছে`,
  };
}

export function applySectionReorder(
  config: StoreConfig,
  params: {
    sectionId?: unknown;
    direction?: unknown;
    targetIndex?: unknown;
    beforeSectionId?: unknown;
    newOrder?: unknown;
  }
): { config: StoreConfig; changed: boolean; error?: string; summaryEn?: string; summaryBn?: string } {
  const currentOrder = [...config.sectionOrder];

  if (Array.isArray(params.newOrder)) {
    const valid =
      params.newOrder.length === currentOrder.length &&
      params.newOrder.every((id) => isValidSectionId(id)) &&
      new Set(params.newOrder).size === currentOrder.length;
    if (!valid) {
      return { config, changed: false, error: 'newOrder must contain each valid section ID exactly once' };
    }
    return {
      config: { ...config, sectionOrder: params.newOrder as SectionId[] },
      changed: true,
      summaryEn: 'Reordered homepage sections',
      summaryBn: 'হোম পেজ সেকশনের ক্রম পরিবর্তন করা হয়েছে',
    };
  }

  if (!isValidSectionId(params.sectionId)) {
    return { config, changed: false, error: `Unknown section: ${String(params.sectionId)}` };
  }

  const fromIdx = currentOrder.indexOf(params.sectionId);
  if (fromIdx === -1) {
    return { config, changed: false, error: `Section not in order list: ${params.sectionId}` };
  }

  let toIdx = fromIdx;

  if (typeof params.targetIndex === 'number' && Number.isFinite(params.targetIndex)) {
    toIdx = Math.max(0, Math.min(currentOrder.length - 1, Math.round(params.targetIndex)));
  } else if (isValidSectionId(params.beforeSectionId)) {
    const targetPos = currentOrder.indexOf(params.beforeSectionId);
    if (targetPos !== -1) {
      toIdx = targetPos > fromIdx ? targetPos - 1 : targetPos;
    }
  } else if (typeof params.direction === 'string') {
    const dir = params.direction.toLowerCase();
    if (dir === 'up') {
      toIdx = Math.max(0, fromIdx - 1);
    } else if (dir === 'down') {
      toIdx = Math.min(currentOrder.length - 1, fromIdx + 1);
    } else if (dir === 'top') {
      // Place directly after intro (index 1) unless moving intro itself
      toIdx = params.sectionId === 'intro' ? 0 : 1;
    } else if (dir === 'bottom') {
      // Place directly before footer unless moving footer itself
      toIdx = params.sectionId === 'footer' ? currentOrder.length - 1 : Math.max(0, currentOrder.length - 2);
    } else {
      return { config, changed: false, error: `Invalid direction: ${params.direction}` };
    }
  } else {
    return { config, changed: false, error: 'Provide direction (up/down/top/bottom), targetIndex, or newOrder' };
  }

  if (toIdx === fromIdx) {
    return { config, changed: false };
  }

  const nextOrder = [...currentOrder];
  const [moved] = nextOrder.splice(fromIdx, 1);
  nextOrder.splice(toIdx, 0, moved);

  return {
    config: { ...config, sectionOrder: nextOrder },
    changed: true,
    summaryEn: `Moved ${SECTION_LABELS[params.sectionId].en} to position ${toIdx + 1}`,
    summaryBn: `${SECTION_LABELS[params.sectionId].bn}-কে ${toIdx + 1} নম্বর অবস্থানে নেওয়া হয়েছে`,
  };
}

export function applyElementStyle(
  config: StoreConfig,
  params: {
    sectionId: unknown;
    elementKind: unknown;
    backgroundColor?: unknown;
    textColor?: unknown;
    borderColor?: unknown;
    borderRadius?: unknown;
    fontSize?: unknown;
    fontWeight?: unknown;
    reset?: unknown;
  }
): { config: StoreConfig; changed: boolean; error?: string; summaryEn?: string; summaryBn?: string } {
  if (!isValidSectionId(params.sectionId)) {
    return { config, changed: false, error: `Unknown section: ${String(params.sectionId)}` };
  }
  if (
    typeof params.elementKind !== 'string' ||
    !VALID_ELEMENT_KINDS.has(params.elementKind as EditableElementKind)
  ) {
    return {
      config,
      changed: false,
      error: `Invalid elementKind: ${String(params.elementKind)}. Allowed: section, promoTitle, title, subtitle, button`,
    };
  }

  const sectionId = params.sectionId;
  const elementKind = params.elementKind as EditableElementKind;
  const key = getElementStyleKey(sectionId, elementKind);
  const existingStyles = config.elementStyles ?? {};

  if (params.reset === true) {
    if (!existingStyles[key]) {
      return { config, changed: false };
    }
    const nextStyles = { ...existingStyles };
    delete nextStyles[key];
    return {
      config: { ...config, elementStyles: nextStyles },
      changed: true,
      summaryEn: `Reset style for ${SECTION_LABELS[sectionId].en} ${ELEMENT_KIND_LABELS[elementKind].en}`,
      summaryBn: `${SECTION_LABELS[sectionId].bn}-এর ${ELEMENT_KIND_LABELS[elementKind].bn} স্টাইল রিসেট করা হয়েছে`,
    };
  }

  const patch: ElementStyleOverride = {};
  const detailsEn: string[] = [];
  const detailsBn: string[] = [];

  if (params.backgroundColor !== undefined && params.backgroundColor !== '') {
    const normalized = normalizeHexColor(params.backgroundColor);
    if (!normalized) {
      return {
        config,
        changed: false,
        error: `Invalid backgroundColor: ${String(params.backgroundColor)}`,
      };
    }
    patch.backgroundColor = normalized;
    detailsEn.push(`background ${normalized}`);
    detailsBn.push(`ব্যাকগ্রাউন্ড ${normalized}`);

    // Preserve legible contrast on buttons when backgroundColor changes without explicit textColor
    if (elementKind === 'button' && (params.textColor === undefined || params.textColor === '')) {
      patch.textColor = isLightHexColor(normalized) ? '#0F172A' : '#FFFFFF';
    }
  }

  if (params.textColor !== undefined && params.textColor !== '') {
    const normalized = normalizeHexColor(params.textColor);
    if (!normalized) {
      return { config, changed: false, error: `Invalid textColor: ${String(params.textColor)}` };
    }
    patch.textColor = normalized;
    detailsEn.push(`text color ${normalized}`);
    detailsBn.push(`টেক্সট রঙ ${normalized}`);
  }

  if (params.borderColor !== undefined && params.borderColor !== '') {
    const normalized = normalizeHexColor(params.borderColor);
    if (!normalized) {
      return {
        config,
        changed: false,
        error: `Invalid borderColor: ${String(params.borderColor)}`,
      };
    }
    patch.borderColor = normalized;
    detailsEn.push(`border ${normalized}`);
    detailsBn.push(`বর্ডার ${normalized}`);
  }

  if (params.borderRadius !== undefined && params.borderRadius !== '') {
    const normalized = normalizeBorderRadius(params.borderRadius);
    if (!normalized) {
      return {
        config,
        changed: false,
        error: `Invalid borderRadius: ${String(params.borderRadius)}. Use none, sm, md, lg, or full.`,
      };
    }
    patch.borderRadius = normalized;
    detailsEn.push(`radius ${normalized}`);
    detailsBn.push(`কর্নার ${normalized}`);
  }

  if (params.fontSize !== undefined && params.fontSize !== '') {
    const normalized = normalizeFontSize(params.fontSize);
    if (!normalized) {
      return {
        config,
        changed: false,
        error: `Invalid fontSize: ${String(params.fontSize)}. Use sm, md, lg, or xl.`,
      };
    }
    patch.fontSize = normalized;
    detailsEn.push(`size ${normalized}`);
    detailsBn.push(`সাইজ ${normalized}`);
  }

  if (params.fontWeight !== undefined && params.fontWeight !== '') {
    const normalized = normalizeFontWeight(params.fontWeight);
    if (!normalized) {
      return {
        config,
        changed: false,
        error: `Invalid fontWeight: ${String(params.fontWeight)}`,
      };
    }
    patch.fontWeight = normalized;
    detailsEn.push(`weight ${normalized}`);
    detailsBn.push(`বোল্ডনেস ${normalized}`);
  }

  if (Object.keys(patch).length === 0) {
    return { config, changed: false };
  }

  const nextOverride: ElementStyleOverride = {
    ...(existingStyles[key] ?? {}),
    ...patch,
  };

  return {
    config: {
      ...config,
      elementStyles: {
        ...existingStyles,
        [key]: nextOverride,
      },
    },
    changed: true,
    summaryEn: `Styled ${SECTION_LABELS[sectionId].en} ${ELEMENT_KIND_LABELS[elementKind].en} (${detailsEn.join(', ')})`,
    summaryBn: `${SECTION_LABELS[sectionId].bn}-এর ${ELEMENT_KIND_LABELS[elementKind].bn} আপডেট হয়েছে (${detailsBn.join(', ')})`,
  };
}

export function resetElementStyle(
  config: StoreConfig,
  sectionId: SectionId,
  elementKind: EditableElementKind
): StoreConfig {
  return applyElementStyle(config, { sectionId, elementKind, reset: true }).config;
}

export function applyAiToolCalls(
  config: StoreConfig,
  calls: AiToolCall[]
): {
  nextConfig: StoreConfig;
  appliedChanges: AiAppliedChange[];
  errors: string[];
} {
  let working = config;
  const appliedChanges: AiAppliedChange[] = [];
  const errors: string[] = [];

  for (const call of calls) {
    let result: {
      config: StoreConfig;
      changed: boolean;
      error?: string;
      summaryEn?: string;
      summaryBn?: string;
    };

    switch (call.name) {
      case 'setTheme':
        result = applyTheme(working, {
          primaryColor: call.args.primaryColor,
          secondaryColor: call.args.secondaryColor,
        });
        break;
      case 'setFont':
        result = applyFont(working, call.args.fontFamily);
        break;
      case 'updateText':
        result = applyTextUpdate(working, {
          sectionId: call.args.sectionId,
          field: call.args.field,
          value: call.args.value,
          lang: call.args.lang,
        });
        break;
      case 'switchTemplate':
        result = applyTemplateSwitch(working, {
          sectionId: call.args.sectionId,
          template: call.args.template,
        });
        break;
      case 'toggleSection':
        result = applySectionToggle(working, {
          sectionId: call.args.sectionId,
          visible: call.args.visible,
        });
        break;
      case 'reorderSections':
        result = applySectionReorder(working, {
          sectionId: call.args.sectionId,
          direction: call.args.direction,
          targetIndex: call.args.targetIndex,
          beforeSectionId: call.args.beforeSectionId,
          newOrder: call.args.newOrder,
        });
        break;
      case 'styleElement':
        result = applyElementStyle(working, {
          sectionId: call.args.sectionId,
          elementKind: call.args.elementKind,
          backgroundColor: call.args.backgroundColor,
          textColor: call.args.textColor,
          borderColor: call.args.borderColor,
          borderRadius: call.args.borderRadius,
          fontSize: call.args.fontSize,
          fontWeight: call.args.fontWeight,
          reset: call.args.reset,
        });
        break;
      default:
        result = { config: working, changed: false, error: `Unsupported tool: ${String((call as { name: string }).name)}` };
    }

    if (result.error) {
      errors.push(result.error);
    } else if (result.changed) {
      working = result.config;
      appliedChanges.push({
        tool: call.name,
        summaryEn: result.summaryEn ?? 'Updated store configuration',
        summaryBn: result.summaryBn ?? 'স্টোর কনফিগারেশন আপডেট হয়েছে',
      });
    }
  }

  return { nextConfig: working, appliedChanges, errors };
}

export function sanitizeSubdomain(raw: string): string {
  return raw
    .toLowerCase()
    .trim()
    .replace(/[^a-z0-9-]/g, '')
    .replace(/^-+|-+$/g, '')
    .slice(0, 32);
}

const BANGLA_TRANSLIT_MAP: Record<string, string> = {
  'অ': 'o', 'আ': 'a', 'ই': 'i', 'ঈ': 'i', 'উ': 'u', 'ঊ': 'u', 'এ': 'e', 'ঐ': 'oi', 'ও': 'o', 'ঔ': 'ou',
  'ক': 'k', 'খ': 'kh', 'গ': 'g', 'ঘ': 'gh', 'ঙ': 'ng',
  'চ': 'ch', 'ছ': 'ch', 'জ': 'j', 'ঝ': 'jh', 'ট': 't', 'ঠ': 'th', 'ড': 'd', 'ঢ': 'dh', 'ণ': 'n',
  'ত': 't', 'থ': 'th', 'দ': 'd', 'ধ': 'dh', 'ন': 'n',
  'প': 'p', 'ফ': 'f', 'ব': 'b', 'ভ': 'bh', 'ম': 'm',
  'য': 'j', 'র': 'r', 'ল': 'l', 'শ': 'sh', 'ষ': 'sh', 'স': 's', 'হ': 'h',
  'ড়': 'r', 'ঢ়': 'rh', 'য়': 'y', 'ং': 'ng', 'ঃ': 'h',
  'া': 'a', 'ি': 'i', 'ী': 'i', 'ু': 'u', 'ূ': 'u', 'ে': 'e', 'ৈ': 'oi', 'ো': 'o', 'ৌ': 'ou', '্': '',
  '০': '0', '১': '1', '২': '2', '৩': '3', '৪': '4', '৫': '5', '৬': '6', '৭': '7', '৮': '8', '৯': '9',
};

const RESERVED_TAKEN_SUBDOMAINS = new Set([
  'shop',
  'store',
  'admin',
  'fashion',
  'demo',
  'market',
  'scalenow',
  'test',
  'www',
  'app',
  'sale',
]);

export function suggestSubdomainFromName(storeName: string, fallback = 'myshop'): string {
  const trimmed = storeName.trim();
  if (!trimmed) return sanitizeSubdomain(fallback) || 'myshop';

  let transliterated = '';
  for (const ch of trimmed) {
    if (BANGLA_TRANSLIT_MAP[ch] !== undefined) {
      transliterated += BANGLA_TRANSLIT_MAP[ch];
    } else if (/[a-zA-Z0-9]/.test(ch)) {
      transliterated += ch.toLowerCase();
    } else if (/[\s_-]/.test(ch)) {
      transliterated += '-';
    }
  }

  const collapsed = transliterated
    .replace(/-+/g, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, 32);

  if (collapsed.length >= 3) {
    return collapsed;
  }
  const fb = sanitizeSubdomain(fallback) || 'myshop';
  return collapsed ? sanitizeSubdomain(`${collapsed}-shop`) || fb : fb;
}

export interface SubdomainCheckResult {
  normalized: string;
  status: 'valid' | 'invalid' | 'taken';
  messageEn: string;
  messageBn: string;
  suggestions: string[];
}

export function validateSubdomainAvailability(raw: string): SubdomainCheckResult {
  const normalized = sanitizeSubdomain(raw.replace(/\s+/g, '-'));
  if (!normalized || normalized.length < 3) {
    return {
      normalized,
      status: 'invalid',
      messageEn: 'Use at least 3 English letters or numbers (e.g. noorloom).',
      messageBn: 'কমপক্ষে ৩টি ইংরেজি অক্ষর বা সংখ্যা দিন (যেমন: noorloom)।',
      suggestions: [],
    };
  }
  if (RESERVED_TAKEN_SUBDOMAINS.has(normalized)) {
    const suggestions = [`${normalized}-bd`, `${normalized}-shop`, `my-${normalized}`]
      .map((s) => sanitizeSubdomain(s))
      .filter((s) => s.length >= 3 && !RESERVED_TAKEN_SUBDOMAINS.has(s));
    return {
      normalized,
      status: 'taken',
      messageEn: `"${normalized}" is already taken. Try one of these:`,
      messageBn: `"${normalized}" ইতিমধ্যে নেওয়া হয়েছে। নিচের যেকোনোটি বেছে নিন:`,
      suggestions,
    };
  }
  return {
    normalized,
    status: 'valid',
    messageEn: 'Great! This store link is available.',
    messageBn: 'চমৎকার! এই ওয়েবসাইট লিংকটি খালি আছে।',
    suggestions: [],
  };
}

export function updatePageField(
  config: StoreConfig,
  pageId: PageId,
  lang: Language,
  field: 'title' | 'subtitle' | 'body',
  value: string
): StoreConfig {
  const page = config.pages[pageId];
  return {
    ...config,
    pages: {
      ...config.pages,
      [pageId]: {
        ...page,
        content: {
          ...page.content,
          [lang]: {
            ...page.content[lang],
            [field]: value,
          },
        },
      },
    },
  };
}

export interface HistoryState<T> {
  past: T[];
  present: T;
  future: T[];
}

const MAX_HISTORY = 40;

export function createHistory<T>(initial: T): HistoryState<T> {
  return { past: [], present: initial, future: [] };
}

export function pushHistory<T>(state: HistoryState<T>, next: T): HistoryState<T> {
  if (state.present === next) return state;
  const past = [...state.past, state.present].slice(-MAX_HISTORY);
  return { past, present: next, future: [] };
}

export function undoHistory<T>(state: HistoryState<T>): HistoryState<T> {
  if (state.past.length === 0) return state;
  const previous = state.past[state.past.length - 1];
  return {
    past: state.past.slice(0, -1),
    present: previous,
    future: [state.present, ...state.future].slice(0, MAX_HISTORY),
  };
}

export function redoHistory<T>(state: HistoryState<T>): HistoryState<T> {
  if (state.future.length === 0) return state;
  const next = state.future[0];
  return {
    past: [...state.past, state.present].slice(-MAX_HISTORY),
    present: next,
    future: state.future.slice(1),
  };
}

export function serializeStoreConfig(config: StoreConfig): string {
  return JSON.stringify(config);
}

export function deserializeStoreConfig(raw: string | null): StoreConfig | null {
  if (!raw) return null;
  try {
    const parsed = JSON.parse(raw) as Partial<StoreConfig>;
    if (
      !parsed ||
      typeof parsed !== 'object' ||
      !Array.isArray(parsed.sectionOrder) ||
      !parsed.sections ||
      !parsed.theme
    ) {
      return null;
    }
    const businessType = parsed.businessType === 'ecommerce' ? 'ecommerce' : 'fashion';
    return {
      ...parsed,
      businessType,
      storeLanguage: parsed.storeLanguage === 'en' ? 'en' : 'bn',
      domain: parsed.domain ?? {
        visible: true,
        subdomain: '',
        baseDomain: 'scalenowbd.com',
        customDomain: '',
        customDomainVerified: false,
      },
      products: Array.isArray(parsed.products) ? parsed.products : [],
      categories: Array.isArray(parsed.categories) ? parsed.categories : [],
    } as StoreConfig;
  } catch {
    return null;
  }
}
