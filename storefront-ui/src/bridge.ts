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

/** Rows as the dashboard sends them (StorefrontController::builderProducts). */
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
}

const ACCENTS = ['#F1F5F9', '#FEF3C7', '#DCFCE7', '#E0F2FE', '#FCE7F3', '#EDE9FE'];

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
    const image = r.images?.[0] || '';
    if (!catMap.has(catId)) {
      catMap.set(catId, {
        id: catId,
        name: { en: catName, bn: catName },
        itemCount: 0,
        image,
        accentBg: ACCENTS[catMap.size % ACCENTS.length],
      });
    }
    catMap.get(catId)!.itemCount += 1;
    const price = Number(r.discount !== '' && r.discount != null ? r.discount : r.price) || 0;
    const retail = Number(r.retail) || 0;
    const hasOffer = retail > price && price > 0;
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
      accentBg: accent,
      variants: r.variants,
      inStock: r.available !== false,
    };
  });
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
