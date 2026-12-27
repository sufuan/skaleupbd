import { StrictMode, useCallback, useEffect, useMemo, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { MessageCircle, Phone } from 'lucide-react';
import './index.css';
import { StorefrontPreview } from './components/StorefrontPreview';
import { LiveCheckout, type CheckoutContext, type CheckoutLine } from './components/LiveCheckout';
import { ProductDetailModal } from './components/ProductDetailModal';
import { OrderTrackModal } from './components/OrderTrackModal';
import { mapHostProducts, type HostProduct } from './bridge';
import type { PageId, ProductItem, StoreConfig, ViewportMode } from './types/store';

interface LiveData {
  config: StoreConfig;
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

  const config = useMemo<StoreConfig>(() => {
    const mapped = mapHostProducts(data.products);
    return { ...data.config, products: mapped.products, categories: mapped.categories };
  }, [data]);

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
    <div className="h-[100dvh] w-full bg-white relative">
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
      <LiveApp data={data} />
    </StrictMode>
  );
}
