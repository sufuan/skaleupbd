import type { Language, PageId, SectionId, SectionTemplateOption } from '../types/store.ts';

export const DEFAULT_SECTION_ORDER: SectionId[] = [
  'intro',
  'banners',
  'categories',
  'specialOffers',
  'exploreProducts',
  'testimonials',
  'offerBanner',
  'recentlyViewed',
  'whyChooseUs',
  'footer',
];

export const SECTION_LABELS: Record<SectionId, Record<Language, string>> = {
  intro: { en: 'Intro Section', bn: 'হিরো / ইন্ট্রো সেকশন' },
  banners: { en: 'Banner Section', bn: 'ব্যানার সেকশন (৩টি)' },
  categories: { en: 'Category Section', bn: 'ক্যাটাগরি সেকশন' },
  specialOffers: { en: 'Special Offers Section', bn: 'বিশেষ অফার সেকশন' },
  exploreProducts: { en: 'Explore Products Section', bn: 'পণ্য দেখুন সেকশন' },
  testimonials: { en: 'Testimonials Section', bn: 'গ্রাহক মতামত' },
  offerBanner: { en: 'Offer Banner Section', bn: 'অফার ব্যানার' },
  recentlyViewed: { en: 'Recently Viewed Section', bn: 'সম্প্রতি দেখা পণ্য' },
  whyChooseUs: { en: 'Why Choose Us', bn: 'কেন আমাদের বেছে নেবেন' },
  footer: { en: 'Footer Section', bn: 'ফুটার সেকশন' },
};

export const PAGE_LABELS: Record<PageId, Record<Language, string>> = {
  about: { en: 'About Us', bn: 'আমাদের সম্পর্কে' },
  privacy: { en: 'Privacy Policy', bn: 'গোপনীয়তা নীতি' },
  refund: { en: 'Refund Policy', bn: 'রিফান্ড নীতি' },
  cancellation: { en: 'Cancellation Policy', bn: 'বাতিলকরণ নীতি' },
  terms: { en: 'Terms & Conditions', bn: 'শর্তাবলী' },
  help: { en: 'Help & Support', bn: 'সহায়তা ও সাপোর্ট' },
};

export const PAGE_ORDER: PageId[] = [
  'about',
  'privacy',
  'refund',
  'cancellation',
  'terms',
  'help',
];

export const SECTION_TEMPLATES: Record<SectionId, SectionTemplateOption[]> = {
  intro: [
    {
      id: 'classic',
      name: 'Classic Intro',
      labelBn: 'ক্লাসিক ইন্ট্রো',
      description: 'Full-width hero photo with dark contrast overlay, centered headline, and search bar.',
      thumbnailKind: 'intro-classic',
    },
    {
      id: 'modern',
      name: 'Modern Intro',
      labelBn: 'মডার্ন ইন্ট্রো',
      description: 'Headline and Shop Now CTA on the left, framed showcase photo with featured card on the right, and three store stats below.',
      thumbnailKind: 'intro-modern',
    },
    {
      id: 'minimal',
      name: 'Minimal Intro',
      labelBn: 'মিনিমাল ইন্ট্রো',
      description: 'Airy light canvas with centered editorial serif headline, subtitle, and clean search bar.',
      thumbnailKind: 'intro-minimal',
    },
  ],
  banners: [
    {
      id: 'grid-3',
      name: 'Three-Column Showcase',
      labelBn: '৩-কলাম ব্যানার',
      description: 'Balanced three-card promotional strip with bold editorial photography.',
      thumbnailKind: 'grid-3',
    },
    {
      id: 'split-wide',
      name: 'Featured Asymmetric Split',
      labelBn: 'অ্যাসিমেট্রিক ব্যানার',
      description: 'One wide lead promotional card paired with two stacked campaign cards.',
      thumbnailKind: 'split-wide',
    },
  ],
  categories: [
    {
      id: 'round-cards',
      name: 'Circular Portraits',
      labelBn: 'গোলাকার ক্যাটাগরি',
      description: 'Clean circular category thumbnails with item counts underneath.',
      thumbnailKind: 'round-cards',
    },
    {
      id: 'square-cards',
      name: 'Editorial Cards',
      labelBn: 'কার্ড ক্যাটাগরি',
      description: 'Structured rectangular category cards with framed imagery.',
      thumbnailKind: 'square-cards',
    },
  ],
  specialOffers: [
    {
      id: 'carousel-row',
      name: 'Deal Showcase Grid',
      labelBn: 'অফার গ্রিড',
      description: 'High-clarity product cards with discount badges, ratings, and quick Add to Cart.',
      thumbnailKind: 'carousel-row',
    },
    {
      id: 'editorial-cards',
      name: 'Spotlight Feature',
      labelBn: 'স্পটলাইট অফার',
      description: 'Compact horizontal deal cards highlighting savings and ratings.',
      thumbnailKind: 'editorial-cards',
    },
  ],
  exploreProducts: [
    {
      id: 'tabs-grid',
      name: 'Category Tabs Grid',
      labelBn: 'ক্যাটাগরি ট্যাব গ্রিড',
      description: 'Interactive category filter tabs above a responsive 4-column product catalog.',
      thumbnailKind: 'tabs-grid',
    },
    {
      id: 'minimal-list',
      name: 'Boutique Split Catalog',
      labelBn: 'বুটিক ক্যাটালগ',
      description: 'Promo highlight panel alongside filtered catalog items.',
      thumbnailKind: 'minimal-list',
    },
  ],
  testimonials: [
    {
      id: 'editorial-cards',
      name: 'Verified Review Cards',
      labelBn: 'গ্রাহক রিভিউ কার্ড',
      description: 'Three-column verified buyer testimonials with ratings and city labels.',
      thumbnailKind: 'editorial-cards',
    },
    {
      id: 'minimal-list',
      name: 'Editorial Quote Strip',
      labelBn: 'মিনিমাল কোট',
      description: 'Clean typographic customer quotes separated by subtle hairline borders.',
      thumbnailKind: 'minimal-list',
    },
  ],
  offerBanner: [
    {
      id: 'banner-dark',
      name: 'Full-Width Dark Feature',
      labelBn: 'ডার্ক অফার ব্যানার',
      description: 'High-contrast full-bleed campaign banner with centered message and action.',
      thumbnailKind: 'banner-dark',
    },
    {
      id: 'banner-split',
      name: 'Editorial Split Promo',
      labelBn: 'স্প্লিট অফার ব্যানার',
      description: 'Two-column promotional highlight with product photo beside campaign copy.',
      thumbnailKind: 'banner-split',
    },
  ],
  recentlyViewed: [
    {
      id: 'carousel-row',
      name: 'Recent Grid Strip',
      labelBn: 'সম্প্রতি দেখা গ্রিড',
      description: 'Compact 4-item shelf reminding shoppers of items they viewed.',
      thumbnailKind: 'carousel-row',
    },
    {
      id: 'minimal-list',
      name: 'Compact Horizontal Row',
      labelBn: 'কম্প্যাক্ট সারি',
      description: 'Sleek horizontal cards with instant Add to Cart buttons.',
      thumbnailKind: 'minimal-list',
    },
  ],
  whyChooseUs: [
    {
      id: 'pillars-4',
      name: 'Four Trust Pillars',
      labelBn: '৪-কলাম ট্রাস্ট ব্যাজ',
      description: 'Clean four-column grid showcasing delivery, authenticity, returns, and support.',
      thumbnailKind: 'pillars-4',
    },
    {
      id: 'minimal-list',
      name: 'Hairline Value Strip',
      labelBn: 'মিনিমাল ভ্যালু স্ট্রিপ',
      description: 'Bordered horizontal trust bar for understated storefronts.',
      thumbnailKind: 'minimal-list',
    },
  ],
  footer: [
    {
      id: 'footer-columns',
      name: 'Multi-Column Store Footer',
      labelBn: 'মাল্টি-কলাম ফুটার',
      description: 'Brand story, quick links to essential pages, contact details, and newsletter signup.',
      thumbnailKind: 'footer-columns',
    },
    {
      id: 'footer-compact',
      name: 'Compact Minimal Footer',
      labelBn: 'কম্প্যাক্ট ফুটার',
      description: 'Single clean horizontal footer bar with essential links and copyright.',
      thumbnailKind: 'footer-compact',
    },
  ],
};

export function getTemplateMeta(sectionId: SectionId, templateId: string): SectionTemplateOption {
  const list = SECTION_TEMPLATES[sectionId];
  return list.find((t) => t.id === templateId) ?? list[0];
}
