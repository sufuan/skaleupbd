import { StrictMode, useCallback, useEffect, useMemo, useState } from 'react';
import { createRoot } from 'react-dom/client';
import './index.css';
import { StorefrontPreview } from './components/StorefrontPreview';
import { LiveCheckout, type CheckoutContext } from './components/LiveCheckout';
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

function LiveApp({ data }: { data: LiveData }) {
  const [viewport, setViewport] = useState<ViewportMode>(() => viewportFor(window.innerWidth));
  const [activePage, setActivePage] = useState<PageId | null>(null);
  const [orderProduct, setOrderProduct] = useState<ProductItem | null>(null);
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

  const onOrder = useCallback((p: ProductItem) => setOrderProduct(p), []);

  return (
    <div className="h-[100dvh] w-full bg-white">
      {flashError && (
        <div
          role="alert"
          className="fixed top-0 inset-x-0 z-[110] bg-red-600 text-white text-sm font-semibold px-4 py-2 text-center"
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
        onOrderProduct={onOrder}
        hideCart
      />
      {orderProduct && (
        <LiveCheckout
          product={orderProduct}
          ctx={data.checkout}
          lang={config.storeLanguage}
          primary={config.theme.primaryColor}
          onClose={() => setOrderProduct(null)}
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
