import { Component, StrictMode, useCallback, useEffect, useMemo, useState, type ReactNode } from 'react';
import { createRoot } from 'react-dom/client';
import { MessageCircle, Phone } from 'lucide-react';
import './index.css';
import { createInitialStoreConfig } from './data/businessTypes';
import { DEFAULT_SECTION_ORDER } from './data/templates';
import { StorefrontPreview } from './components/StorefrontPreview';
import { LiveCheckout, type CheckoutContext, type CheckoutLine } from './components/LiveCheckout';
import { ProductDetailModal } from './components/ProductDetailModal';
import { OrderTrackModal } from './components/OrderTrackModal';
import { mapHostProducts, type HostProduct } from './bridge';
import type { PageId, ProductItem, SectionId, StoreConfig, ViewportMode } from './types/store';

interface LiveData {
  config: Partial<StoreConfig>;
  products: HostProduct[];
  checkout: CheckoutContext;
}

declare global {
  interface Window {
    __SFX__?: LiveData;
  }
}

function readCookie(name: string): string {
  const m = document.cookie.match(new RegExp('(?:^|; )' + name + '=([^;]*)'));
  if (!m) return '';
  try {
    return decodeURIComponent(m[1].replace(/\+/g, ' '));
  } catch {
    return m[1];
  }
}

function viewportFor(width: number): ViewportMode {
  if (width < 640) return 'mobile';
  if (width < 1024) return 'tablet';
  return 'desktop';
}

function cleanWaNumber(raw: string | undefined): string {
  const digits = (raw || '').replace(/\D+/g, '');
  if (!digits) return '';
  if (digits.startsWith('01') && digits.length === 11) return '88' + digits;
  return digits;
}

/**
 * Normalize a saved/sanitized StoreConfig against a full default config so
 * partial or older published payloads can NEVER crash React mount on live pages.
 */
function normalizeLiveConfig(raw: Partial<StoreConfig> | undefined, products: HostProduct[]): StoreConfig {
  const bizType = raw?.businessType === 'ecommerce' ? 'ecommerce' : 'fashion';
  const base = createInitialStoreConfig(bizType);
  const mapped = mapHostProducts(Array.isArray(products) ? products : []);

  const mergedSections = { ...base.sections };
  if (raw?.sections && typeof raw.sections === 'object') {
    for (const id of DEFAULT_SECTION_ORDER) {
      const incoming = raw.sections[id];
      if (incoming && typeof incoming === 'object') {
        mergedSections[id] = {
          ...base.sections[id],
          ...incoming,
          texts: {
            en: { ...base.sections[id].texts.en, ...(incoming.texts?.en ?? {}) },
            bn: { ...base.sections[id].texts.bn, ...(incoming.texts?.bn ?? {}) },
          },
          image: incoming.image || base.sections[id].image,
        };
      }
    }
  }

  const validOrder = Array.isArray(raw?.sectionOrder)
    ? raw.sectionOrder.filter((id): id is SectionId => DEFAULT_SECTION_ORDER.includes(id as SectionId))
    : [];
  const sectionOrder: SectionId[] =
    validOrder.length > 0
      ? [...validOrder, ...DEFAULT_SECTION_ORDER.filter((id) => !validOrder.includes(id))]
      : base.sectionOrder;

  const mergedPages = { ...base.pages };
  if (raw?.pages && typeof raw.pages === 'object') {
    for (const pid of Object.keys(base.pages) as PageId[]) {
      const inc = raw.pages[pid];
      if (inc && typeof inc === 'object') {
        mergedPages[pid] = {
          ...base.pages[pid],
          ...inc,
          content: {
            en: { ...base.pages[pid].content.en, ...(inc.content?.en ?? {}) },
            bn: { ...base.pages[pid].content.bn, ...(inc.content?.bn ?? {}) },
          },
        };
      }
    }
  }

  const rawBanners = Array.isArray(raw?.banners) && raw.banners.length > 0 ? raw.banners : base.banners;
  const banners = rawBanners.map((b, i) => {
    const fb = base.banners[i % base.banners.length];
    return {
      ...fb,
      ...b,
      kicker: { ...fb.kicker, ...(b?.kicker ?? {}) },
      title: { ...fb.title, ...(b?.title ?? {}) },
      badge: { ...fb.badge, ...(b?.badge ?? {}) },
      image: b?.image || fb.image,
      gradient: b?.gradient || fb.gradient,
    };
  });

  return {
    ...base,
    ...raw,
    businessType: bizType,
    storeLanguage: raw?.storeLanguage === 'en' ? 'en' : 'bn',
    theme: { ...base.theme, ...(raw?.theme ?? {}) },
    header: {
      ...base.header,
      ...(raw?.header ?? {}),
      logoText: { ...base.header.logoText, ...(raw?.header?.logoText ?? {}) },
      location: { ...base.header.location, ...(raw?.header?.location ?? {}) },
    },
    footer: {
      ...base.footer,
      ...(raw?.footer ?? {}),
      tagline: { ...base.footer.tagline, ...(raw?.footer?.tagline ?? {}) },
      address: { ...base.footer.address, ...(raw?.footer?.address ?? {}) },
      copyright: { ...base.footer.copyright, ...(raw?.footer?.copyright ?? {}) },
    },
    domain: { ...base.domain, ...(raw?.domain ?? {}) },
    sectionOrder,
    sections: mergedSections,
    banners,
    testimonials: Array.isArray(raw?.testimonials) && raw.testimonials.length > 0 ? raw.testimonials : base.testimonials,
    whyChooseItems: Array.isArray(raw?.whyChooseItems) && raw.whyChooseItems.length > 0 ? raw.whyChooseItems : base.whyChooseItems,
    stats: Array.isArray(raw?.stats) && raw.stats.length > 0 ? raw.stats : base.stats,
    pages: mergedPages,
    elementStyles: raw?.elementStyles && typeof raw.elementStyles === 'object' ? raw.elementStyles : {},
    products: mapped.products,
    categories: mapped.categories,
  };
}

class LiveErrorBoundary extends Component<{ children: ReactNode }, { hasError: boolean }> {
  state = { hasError: false };
  static getDerivedStateFromError() {
    return { hasError: true };
  }
  render() {
    if (this.state.hasError) {
      return (
        <div className="min-h-screen flex items-center justify-center bg-slate-50 p-6">
          <div className="max-w-md w-full rounded-2xl border border-slate-200 bg-white p-6 text-center space-y-3 shadow-sm">
            <h1 className="text-lg font-bold text-slate-900">স্টোর লোড করতে সমস্যা হয়েছে</h1>
            <p className="text-sm text-slate-600">অনুগ্রহ করে পেজটি রিলোড করুন।</p>
            <button
              type="button"
              onClick={() => window.location.reload()}
              className="px-4 py-2 rounded-xl bg-slate-900 text-white text-xs font-bold"
            >
              পেজ রিলোড করুন
            </button>
          </div>
        </div>
      );
    }
    return this.props.children;
  }
}

function LiveApp({ data }: { data: LiveData }) {
  const [viewport, setViewport] = useState<ViewportMode>(() => viewportFor(window.innerWidth));
  const [activePage, setActivePage] = useState<PageId | null>(null);
  const [checkoutLines, setCheckoutLines] = useState<CheckoutLine[] | null>(null);
  const [viewProduct, setViewProduct] = useState<ProductItem | null>(null);
  const [trackOpen, setTrackOpen] = useState(false);
  const [externalCartAdd, setExternalCartAdd] = useState<{
    product: ProductItem;
    variantId?: number;
    size?: string;
    nonce: number;
  } | null>(null);
  const [flashError, setFlashError] = useState('');

  useEffect(() => {
    const onResize = () => setViewport(viewportFor(window.innerWidth));
    window.addEventListener('resize', onResize);
    return () => window.removeEventListener('resize', onResize);
  }, []);

  // Checkout errors ride a one-shot cookie set by the /order endpoint.
  useEffect(() => {
    const msg = readCookie('sf_err');
    if (msg) {
      setFlashError(msg);
      document.cookie = 'sf_err=; Max-Age=0; path=/';
    }
  }, []);

  const config = useMemo<StoreConfig>(
    () => normalizeLiveConfig(data.config, data.products),
    [data]
  );

  const handleCheckoutCart = useCallback((lines: CheckoutLine[]) => {
    if (lines.length > 0) setCheckoutLines(lines);
  }, []);

  const handleBuyNow = useCallback(
    (product: ProductItem, variantId?: number, size?: string) => {
      setCheckoutLines([
        { key: `${product.id}-${variantId ?? size ?? 'default'}`, product, variantId, size, qty: 1 },
      ]);
    },
    []
  );

  const handleAddToCartFromModal = useCallback(
    (product: ProductItem, variantId?: number, size?: string) => {
      setExternalCartAdd({ product, variantId, size, nonce: Date.now() });
    },
    []
  );

  const waDigits = cleanWaNumber(data.checkout.whatsapp);
  const telPhone = (data.checkout.phone || config.footer.phone || '').trim();

  return (
    <div className="min-h-[100dvh] w-full bg-white relative">
      {flashError && (
        <div
          role="alert"
          className="fixed top-0 inset-x-0 z-[110] bg-red-600 text-white text-sm font-semibold px-4 py-2 text-center cursor-pointer"
          onClick={() => setFlashError('')}
        >
          {flashError}
        </div>
      )}

      <StorefrontPreview
        config={config}
        viewport={viewport}
        interactiveStandalone
        activePageId={activePage}
        onSelectPage={setActivePage}
        onCheckoutCart={handleCheckoutCart}
        onViewProduct={setViewProduct}
        onTrackOrder={() => setTrackOpen(true)}
        externalCartAdd={externalCartAdd}
      />

      {/* Floating WhatsApp / Call buttons for BD shoppers */}
      {(waDigits || telPhone) && (
        <div className="fixed bottom-16 sm:bottom-5 right-4 z-40 flex flex-col gap-2">
          {waDigits && (
            <a
              href={`https://wa.me/${waDigits}`}
              target="_blank"
              rel="noreferrer"
              aria-label="WhatsApp"
              className="w-11 h-11 rounded-full bg-emerald-500 text-white shadow-lg inline-flex items-center justify-center hover:bg-emerald-600 transition-transform hover:scale-105"
            >
              <MessageCircle className="w-5 h-5" />
            </a>
          )}
          {telPhone && (
            <a
              href={`tel:${telPhone}`}
              aria-label="Call store"
              className="w-11 h-11 rounded-full bg-slate-900 text-white shadow-lg inline-flex items-center justify-center hover:bg-slate-800 transition-transform hover:scale-105"
            >
              <Phone className="w-4 h-4" />
            </a>
          )}
        </div>
      )}

      {viewProduct && (
        <ProductDetailModal
          product={viewProduct}
          lang={config.storeLanguage}
          primary={config.theme.primaryColor}
          onClose={() => setViewProduct(null)}
          onAddToCart={handleAddToCartFromModal}
          onBuyNow={handleBuyNow}
        />
      )}

      {checkoutLines && (
        <LiveCheckout
          initialLines={checkoutLines}
          ctx={data.checkout}
          lang={config.storeLanguage}
          primary={config.theme.primaryColor}
          onClose={() => setCheckoutLines(null)}
          onTrackOrder={() => {
            setCheckoutLines(null);
            setTrackOpen(true);
          }}
        />
      )}

      {trackOpen && (
        <OrderTrackModal
          csrf={data.checkout.csrf}
          lang={config.storeLanguage}
          primary={config.theme.primaryColor}
          onClose={() => setTrackOpen(false)}
        />
      )}
    </div>
  );
}

const data = window.__SFX__;
const rootEl = document.getElementById('root');
if (data && rootEl) {
  createRoot(rootEl).render(
    <StrictMode>
      <LiveErrorBoundary>
        <LiveApp data={data} />
      </LiveErrorBoundary>
    </StrictMode>
  );
}
