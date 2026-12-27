import type { FontFamilyId } from '../types/store';

export interface FontOption {
  id: FontFamilyId;
  label: string;
  scriptTag: string;
  cssFamily: string;
  sampleEn: string;
  sampleBn: string;
}

export const FONT_OPTIONS: FontOption[] = [
  {
    id: 'Plus Jakarta Sans',
    label: 'Plus Jakarta Sans',
    scriptTag: 'Modern Sans · EN',
    cssFamily: "'Plus Jakarta Sans', 'Hind Siliguri', sans-serif",
    sampleEn: 'Clean modern storefront',
    sampleBn: 'আধুনিক স্টোরফ্রন্ট',
  },
  {
    id: 'Hind Siliguri',
    label: 'Hind Siliguri (হিন্দ শিলিগুড়ি)',
    scriptTag: 'Bangla + EN · Clean',
    cssFamily: "'Hind Siliguri', 'Plus Jakarta Sans', sans-serif",
    sampleEn: 'Crisp Bangla & English',
    sampleBn: 'সুন্দর বাংলা ও ইংরেজি ফন্ট',
  },
  {
    id: 'Noto Sans Bengali',
    label: 'Noto Sans Bengali (নোটো সান্স বাংলা)',
    scriptTag: 'Bangla + EN · Editorial',
    cssFamily: "'Noto Sans Bengali', 'DM Sans', sans-serif",
    sampleEn: 'Balanced Bangla readability',
    sampleBn: 'স্পষ্ট ও মসৃণ বাংলা অক্ষর',
  },
  {
    id: 'DM Sans',
    label: 'DM Sans',
    scriptTag: 'Geometric Sans · EN',
    cssFamily: "'DM Sans', 'Hind Siliguri', sans-serif",
    sampleEn: 'Refined geometric clarity',
    sampleBn: 'জ্যামিতিক ডিজাইন',
  },
  {
    id: 'Outfit',
    label: 'Outfit',
    scriptTag: 'Contemporary Display · EN',
    cssFamily: "'Outfit', 'Hind Siliguri', sans-serif",
    sampleEn: 'Bold retail headlines',
    sampleBn: 'আকর্ষণীয় হেডলাইন',
  },
  {
    id: 'Playfair Display',
    label: 'Playfair Display',
    scriptTag: 'Editorial Serif · Luxury',
    cssFamily: "'Playfair Display', 'Noto Sans Bengali', Georgia, serif",
    sampleEn: 'Boutique editorial serif',
    sampleBn: 'আভিজাত্যপূর্ণ শিরোনাম',
  },
];

export const ALLOWED_FONTS: FontFamilyId[] = FONT_OPTIONS.map((f) => f.id);

export function getFontCssStack(fontFamily: FontFamilyId): string {
  const match = FONT_OPTIONS.find((f) => f.id === fontFamily);
  return match ? match.cssFamily : FONT_OPTIONS[0].cssFamily;
}

export const PRIMARY_COLOR_PRESETS = [
  { name: 'Emerald', hex: '#0F766E' },
  { name: 'Crimson', hex: '#DC2626' },
  { name: 'Indigo', hex: '#4338CA' },
  { name: 'Terracotta', hex: '#C2410C' },
  { name: 'Charcoal', hex: '#18181B' },
  { name: 'Rose', hex: '#BE123C' },
  { name: 'Cobalt', hex: '#1D4ED8' },
  { name: 'Forest', hex: '#15803D' },
];

export const SECONDARY_COLOR_PRESETS = [
  { name: 'Slate', hex: '#0F172A' },
  { name: 'Warm Sand', hex: '#B45309' },
  { name: 'Teal', hex: '#0D9488' },
  { name: 'Plum', hex: '#6D28D9' },
  { name: 'Stone', hex: '#44403C' },
  { name: 'Ocean', hex: '#0369A1' },
];
