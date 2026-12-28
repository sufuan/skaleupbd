import type { CategoryItem, ProductItem, StoreConfig } from './types/store';

/**
 * Bridge between the isolated storefront UI bundle and the Laravel/Inertia
 * seller dashboard that embeds it in an iframe (same origin). The protocol
 * is the same `scalenow:*` postMessage protocol the dashboard already speaks.
 */
export const isEmbedded: boolean =
  typeof window !== 'undefined' &&
  new URLSearchParams(window.location.search).get('embedded') === '1';

let csrfToken = '';

export function setCsrf(token: string | undefined) {
  if (token) csrfToken = token;
}

export function getCsrf(): string {
  if (csrfToken) return csrfToken;
  try {
    return (
      (window.parent.document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement | null)
        ?.content || ''
    );
  } catch {
    return '';
  }
}

export function emit(event: string, payload: Record<string, unknown> = {}) {
  if (!isEmbedded || window.parent === window) return;
  window.parent.postMessage({ type: 'scalenow:event', event, payload }, '*');
}

/** Rows as the dashboard sends them (StorefrontController::builderProducts / sfxData). */
export interface HostProduct {
  id: number | string;
  name: string;
  category?: string;
  price: number | string;
  retail?: number | string;
  discount?: number | string;
  images?: string[];
  variants?: Array<{ id: number; name: string; price: number; available: boolean }>;
  available?: boolean;
  featured?: boolean;
  description?: string;
  descriptionHtml?: string;
}

export interface HydratePayload {
  storeName?: string;
  slug?: string;
  themeColor?: string;
  products?: HostProduct[];
  sfx?: StoreConfig | null;
  platformDomain?: string;
  csrf?: string;
  fullScreen?: boolean;
  screen?: 'wizard' | 'editor';
  hasStore?: boolean;
  pageStatus?: string;
  allPages?: Array<{ id: number; name: string; isRoot: boolean }>;
  currentPageId?: number;
  versionsCount?: number;
  backLabel?: string;
  storeUrl?: string;
}

const ACCENTS = ['#F1F5F9', '#FEF3C7', '#DCFCE7', '#E0F2FE', '#FCE7F3', '#EDE9FE'];

/** Clean in-memory SVG placeholder when a product has no uploaded photo (never persisted). */
const PLACEHOLDER_IMG =
  'data:image/svg+xml;utf8,' +
  encodeURIComponent(
    '<svg xmlns="http://www.w3.org/2000/svg" width="400" height="300" viewBox="0 0 400 300">' +
      '<rect width="400" height="300" fill="#F1F5F9"/>' +
      '<g fill="#94A3B8" transform="translate(170,115)">' +
      '<rect x="4" y="10" width="52" height="40" rx="6" fill="none" stroke="#94A3B8" stroke-width="3"/>' +
      '<circle cx="20" cy="24" r="4"/>' +
      '<path d="M8 44l14-14 10 10 8-8 12 12" fill="none" stroke="#94A3B8" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>' +
      '</g></svg>'
  );

function slugify(s: string): string {
  return (
    s
      .toLowerCase()
      .replace(/[^a-z0-9\u0980-\u09FF]+/g, '-')
      .replace(/^-+|-+$/g, '') || 'general'
  );
}

/** Real catalogue -> preview product/category shapes (same shape live uses). */
export function mapHostProducts(rows: HostProduct[]): {
  products: ProductItem[];
  categories: CategoryItem[];
} {
  const catMap = new Map<string, CategoryItem>();
  const products: ProductItem[] = rows.map((r, i) => {
    const catName = (r.category || '').trim() || 'General';
    const catId = slugify(catName);
    const accent = ACCENTS[i % ACCENTS.length];
    const gallery = Array.isArray(r.images) ? r.images.filter(Boolean) : [];
    const image = gallery[0] || PLACEHOLDER_IMG;
    if (!catMap.has(catId)) {
      catMap.set(catId, {
        id: catId,
        name: { en: catName, bn: catName },
        itemCount: 0,
        image,
        accentBg: ACCENTS[catMap.size % ACCENTS.length],
      });
    } else if (catMap.get(catId)!.image === PLACEHOLDER_IMG && gallery[0]) {
      catMap.get(catId)!.image = gallery[0];
    }
    catMap.get(catId)!.itemCount += 1;
    const price = Number(r.discount !== '' && r.discount != null ? r.discount : r.price) || 0;
    const retail = Number(r.retail) || 0;
    const hasOffer = retail > price && price > 0;
    const variants = Array.isArray(r.variants) ? r.variants : [];
    const sizes = variants.length > 0 ? variants.map((v) => v.name).filter(Boolean) : undefined;
    const plainDesc = (r.description || r.descriptionHtml || '').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim();
    return {
      id: String(r.id),
      name: { en: r.name, bn: r.name },
      categoryId: catId,
      price,
      originalPrice: hasOffer ? retail : undefined,
      discountPercent: hasOffer ? Math.round(((retail - price) / retail) * 100) : undefined,
      rating: 0,
      reviewsCount: 0,
      image,
      gallery,
      accentBg: accent,
      sizes,
      variants: variants.length > 0 ? variants : undefined,
      inStock: r.available !== false,
      isSpecialOffer: hasOffer || Boolean(r.featured),
      isRecentlyViewed: i < 4,
      description: plainDesc || undefined,
    };
  });

  // If no product is explicitly discounted/featured, show the first 4 in Special Offers so the section is never blank.
  if (products.length > 0 && !products.some((p) => p.isSpecialOffer)) {
    products.slice(0, 4).forEach((p) => {
      p.isSpecialOffer = true;
    });
  }

  return { products, categories: Array.from(catMap.values()) };
}

/** What is persisted: real products are never frozen into the design. */
export function stripForSave(config: StoreConfig): StoreConfig {
  return { ...config, products: [], categories: config.categories };
}

/** Upload an image to the seller's storefront storage; resolves to its public URL. */
export async function uploadImage(file: File): Promise<string> {
  const fd = new FormData();
  fd.append('image', file);
  const res = await fetch('/storefront/images', {
    method: 'POST',
    headers: { 'X-CSRF-TOKEN': getCsrf(), Accept: 'application/json' },
    body: fd,
  });
  if (!res.ok) throw new Error('upload failed');
  const json = (await res.json()) as { url?: string };
  if (!json.url) throw new Error('upload failed');
  return json.url;
}
