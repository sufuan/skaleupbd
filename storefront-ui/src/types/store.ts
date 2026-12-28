export type Language = 'en' | 'bn';

export type ViewportMode = 'desktop' | 'tablet' | 'mobile';

export type BusinessTypeId = 'fashion' | 'ecommerce' | 'restaurant' | 'pharmacy';

export type ActiveBusinessTypeId = 'fashion' | 'ecommerce';

export type SectionId =
  | 'intro'
  | 'banners'
  | 'categories'
  | 'specialOffers'
  | 'exploreProducts'
  | 'testimonials'
  | 'offerBanner'
  | 'recentlyViewed'
  | 'whyChooseUs'
  | 'footer';

export type PageId =
  | 'about'
  | 'privacy'
  | 'refund'
  | 'cancellation'
  | 'terms'
  | 'help';

export type EditorLeftTab = 'design' | 'homepage' | 'pages' | 'settings';

export type InspectorTarget =
  | { kind: 'global' }
  | { kind: 'domain' }
  | { kind: 'positioning' }
  | { kind: 'section'; sectionId: SectionId }
  | { kind: 'page'; pageId: PageId };

export type EditableElementKind =
  | 'section'
  | 'promoTitle'
  | 'title'
  | 'subtitle'
  | 'button';

export interface SelectedElementTarget {
  sectionId: SectionId;
  elementKind: EditableElementKind;
  labelEn: string;
  labelBn: string;
}

export interface ElementStyleOverride {
  backgroundColor?: string;
  textColor?: string;
  borderColor?: string;
  borderRadius?: 'none' | 'sm' | 'md' | 'lg' | 'full';
  fontSize?: 'sm' | 'md' | 'lg' | 'xl';
  fontWeight?: 'normal' | 'medium' | 'semibold' | 'bold' | 'extrabold';
}

export type IntroTemplateId = 'classic' | 'modern' | 'minimal';

export type FontFamilyId =
  | 'Plus Jakarta Sans'
  | 'DM Sans'
  | 'Outfit'
  | 'Playfair Display'
  | 'Hind Siliguri'
  | 'Noto Sans Bengali';

export interface LocalizedSectionText {
  promoTitle: string;
  title: string;
  subtitle: string;
  buttonText: string;
}

export interface SectionConfig {
  id: SectionId;
  visible: boolean;
  showHeader: boolean;
  showButton: boolean;
  template: string;
  texts: Record<Language, LocalizedSectionText>;
  image: string;
  secondaryImages?: string[];
}

export interface CategoryItem {
  id: string;
  name: Record<Language, string>;
  itemCount: number;
  image: string;
  objectPosition?: string;
  accentBg: string;
}

export interface ProductColorOption {
  name: string;
  hex: string;
}

export interface ProductItem {
  id: string;
  name: Record<Language, string>;
  categoryId: string;
  price: number;
  originalPrice?: number;
  discountPercent?: number;
  rating: number;
  reviewsCount: number;
  image: string;
  gallery?: string[];
  objectPosition?: string;
  accentBg: string;
  sizes?: string[];
  colors?: ProductColorOption[];
  variants?: Array<{ id: number; name: string; price: number; available: boolean }>;
  inStock?: boolean;
  description?: string;
  isSpecialOffer?: boolean;
  isRecentlyViewed?: boolean;
}

export interface PromoBannerItem {
  id: string;
  kicker: Record<Language, string>;
  title: Record<Language, string>;
  badge: Record<Language, string>;
  image: string;
  gradient: string;
}

export interface TestimonialItem {
  id: string;
  name: string;
  role: Record<Language, string>;
  city: string;
  rating: number;
  quote: Record<Language, string>;
}

export interface WhyChooseItem {
  id: string;
  icon: 'truck' | 'shield' | 'rotate' | 'headphones';
  title: Record<Language, string>;
  description: Record<Language, string>;
}

export interface LocalizedPageContent {
  title: string;
  subtitle: string;
  body: string;
}

export interface PageConfig {
  id: PageId;
  content: Record<Language, LocalizedPageContent>;
  contactEmail?: string;
  contactPhone?: string;
  contactAddress?: string;
}

export interface StoreTheme {
  primaryColor: string;
  secondaryColor: string;
  fontFamily: FontFamilyId;
}

export interface StoreHeaderConfig {
  logoText: Record<Language, string>;
  logoImage?: string;
  location: Record<Language, string>;
  showSearch: boolean;
  showWishlist: boolean;
  showCart: boolean;
}

export interface StoreFooterConfig {
  tagline: Record<Language, string>;
  email: string;
  phone: string;
  address: Record<Language, string>;
  copyright: Record<Language, string>;
  showNewsletter: boolean;
}

export interface DomainConfig {
  visible: boolean;
  subdomain: string;
  baseDomain: string;
  customDomain: string;
  customDomainVerified: boolean;
}

export interface StoreConfig {
  version: number;
  businessType: ActiveBusinessTypeId;
  storeLanguage: Language;
  theme: StoreTheme;
  header: StoreHeaderConfig;
  footer: StoreFooterConfig;
  sectionOrder: SectionId[];
  sections: Record<SectionId, SectionConfig>;
  banners: PromoBannerItem[];
  categories: CategoryItem[];
  products: ProductItem[];
  testimonials: TestimonialItem[];
  whyChooseItems: WhyChooseItem[];
  pages: Record<PageId, PageConfig>;
  domain: DomainConfig;
  stats: Array<{ value: string; label: Record<Language, string> }>;
  elementStyles?: Record<string, ElementStyleOverride>;
  publishedAt?: string;
}

export interface BusinessTypeDefinition {
  id: BusinessTypeId;
  name: Record<Language, string>;
  tagline: Record<Language, string>;
  description: Record<Language, string>;
  available: boolean;
  previewImage?: string;
  sampleTags: Record<Language, string[]>;
  defaultTheme?: StoreTheme;
  defaultSubdomain?: string;
}

export interface SectionTemplateOption {
  id: string;
  name: string;
  labelBn: string;
  description: string;
  thumbnailKind:
    | 'intro-classic'
    | 'intro-modern'
    | 'intro-minimal'
    | 'grid-3'
    | 'split-wide'
    | 'round-cards'
    | 'square-cards'
    | 'carousel-row'
    | 'tabs-grid'
    | 'minimal-list'
    | 'editorial-cards'
    | 'banner-dark'
    | 'banner-split'
    | 'pillars-4'
    | 'footer-columns'
    | 'footer-compact';
}

export interface AiToolCall {
  name:
    | 'setTheme'
    | 'setFont'
    | 'updateText'
    | 'switchTemplate'
    | 'toggleSection'
    | 'reorderSections'
    | 'styleElement';
  args: Record<string, unknown>;
}

export interface AiAppliedChange {
  tool: AiToolCall['name'];
  summaryEn: string;
  summaryBn: string;
}

export interface AiChatMessage {
  id: string;
  role: 'user' | 'assistant';
  text: string;
  timestamp: string;
  changes?: AiAppliedChange[];
  canUndo?: boolean;
  undone?: boolean;
  previousConfigSnapshot?: StoreConfig;
  error?: boolean;
}
