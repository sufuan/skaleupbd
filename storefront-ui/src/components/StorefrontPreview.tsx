import { useEffect, useMemo, useRef, useState } from 'react';
import {
  ArrowLeft,
  ArrowRight,
  Check,
  Headphones,
  Heart,
  Home,
  LayoutGrid,
  Lock,
  Mail,
  MapPin,
  Minus,
  PackageSearch,
  Phone,
  Plus,
  RotateCcw,
  Search,
  ShieldCheck,
  ShoppingBag,
  Sparkles,
  Star,
  Truck,
  User,
  X,
} from 'lucide-react';
import { getFontCssStack } from '../data/fonts';
import { PAGE_LABELS, PAGE_ORDER, SECTION_LABELS } from '../data/templates';
import { getElementStyleKey } from '../utils/storeConfigEngine';
import { isEmbedded } from '../bridge';
import { LiveCheckout, type CheckoutContext } from './LiveCheckout';
import type {
  EditableElementKind,
  ElementStyleOverride,
  Language,
  PageId,
  ProductItem,
  SectionId,
  SelectedElementTarget,
  StoreConfig,
  ViewportMode,
} from '../types/store';

interface CartEntry {
  key: string;
  product: ProductItem;
  variantId?: number;
  size?: string;
  color?: string;
  qty: number;
}

const PREVIEW_CHECKOUT_CTX: CheckoutContext = {
  csrf: '',
  idem: 'preview',
  pageId: null,
  districts: ['Dhaka', 'Chattogram', 'Sylhet', 'Rajshahi', 'Khulna', 'Barishal', 'Rangpur', 'Mymensingh', 'Gazipur', 'Narayanganj', 'Comilla'],
  deliveryInside: 60,
  deliveryOutside: 120,
};

interface StorefrontPreviewProps {
  config: StoreConfig;
  viewport: ViewportMode;
  selectedSectionId?: SectionId | null;
  selectedElement?: SelectedElementTarget | null;
  activePageId?: PageId | null;
  onSelectSection?: (sectionId: SectionId) => void;
  onSelectElement?: (target: SelectedElementTarget) => void;
  onOpenAiForTarget?: (target: SelectedElementTarget) => void;
  onSelectPage?: (pageId: PageId | null) => void;
  onClickHeader?: () => void;
  scrollRequest?: { sectionId: SectionId; seq: number } | null;
  interactiveStandalone?: boolean;
  refreshKey?: number;
  onCheckoutCart?: (items: CartEntry[]) => void;
  onViewProduct?: (product: ProductItem) => void;
  onTrackOrder?: () => void;
  externalCartAdd?: { product: ProductItem; variantId?: number; size?: string; nonce: number } | null;
}

function formatTaka(amount: number): string {
  return `৳${amount.toLocaleString('en-US')}`;
}

export function StorefrontPreview({
  config,
  viewport,
  selectedSectionId = null,
  selectedElement = null,
  activePageId = null,
  onSelectSection,
  onSelectElement,
  onOpenAiForTarget,
  onSelectPage,
  onClickHeader,
  scrollRequest = null,
  interactiveStandalone = false,
  refreshKey = 0,
  onCheckoutCart,
  onViewProduct,
  onTrackOrder,
  externalCartAdd = null,
}: StorefrontPreviewProps) {
  const previewRootRef = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (!scrollRequest || interactiveStandalone) return;
    const el = previewRootRef.current?.querySelector(
      `[data-section-id="${scrollRequest.sectionId}"]`
    );
    if (el && typeof el.scrollIntoView === 'function') {
      el.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }
  }, [scrollRequest, interactiveStandalone]);
  const lang: Language = config.storeLanguage;
  const isBn = lang === 'bn';
  const isMobile = viewport === 'mobile';
  const isTablet = viewport === 'tablet';

  const [searchQuery, setSearchQuery] = useState('');
  const [searchOpen, setSearchOpen] = useState(false);
  const [selectedCategoryId, setSelectedCategoryId] = useState<string>('all');
  const [activeCategoryId, setActiveCategoryId] = useState<string | null>(null);
  const [categorySort, setCategorySort] = useState<'default' | 'price-asc' | 'price-desc'>('default');
  const [wishlistIds, setWishlistIds] = useState<string[]>([]);
  const [cart, setCart] = useState<CartEntry[]>([]);
  const [cartOpen, setCartOpen] = useState(false);
  const [cartBump, setCartBump] = useState(false);
  const [previewCheckoutOpen, setPreviewCheckoutOpen] = useState(false);
  const [mobileTab, setMobileTab] = useState<'home' | 'categories' | 'wishlist' | 'profile'>('home');
  const [selectedVariants, setSelectedVariants] = useState<
    Record<string, { size?: string; color?: string }>
  >({});
  const [addedToast, setAddedToast] = useState<string | null>(null);

  const fontCss = getFontCssStack(config.theme.fontFamily);
  const primary = config.theme.primaryColor;
  const secondary = config.theme.secondaryColor;

  const cartCount = useMemo(
    () => cart.reduce((acc, item) => acc + item.qty, 0),
    [cart]
  );
  const cartSubtotal = useMemo(
    () => cart.reduce((acc, item) => acc + item.product.price * item.qty, 0),
    [cart]
  );

  const filteredProducts = useMemo(() => {
    const q = searchQuery.trim().toLowerCase();
    return config.products.filter((p) => {
      const catMatch = selectedCategoryId === 'all' || p.categoryId === selectedCategoryId;
      const textMatch =
        !q ||
        p.name.en.toLowerCase().includes(q) ||
        p.name.bn.toLowerCase().includes(q) ||
        p.categoryId.toLowerCase().includes(q);
      return catMatch && textMatch;
    });
  }, [config.products, selectedCategoryId, searchQuery]);

  const specialOfferProducts = useMemo(
    () => config.products.filter((p) => p.isSpecialOffer),
    [config.products]
  );

  const recentlyViewedProducts = useMemo(
    () => config.products.filter((p) => p.isRecentlyViewed),
    [config.products]
  );

  const toggleWishlist = (productId: string) => {
    setWishlistIds((prev) =>
      prev.includes(productId) ? prev.filter((id) => id !== productId) : [...prev, productId]
    );
  };

  const addToCart = (product: ProductItem, explicitVariantId?: number, explicitSize?: string) => {
    if (product.inStock === false) return;
    const variant = selectedVariants[product.id];
    const size = explicitSize ?? variant?.size ?? product.sizes?.[0];
    const color = variant?.color ?? product.colors?.[0]?.name;
    let variantId = explicitVariantId;
    if (!variantId && product.variants && product.variants.length > 0) {
      const matched = size
        ? product.variants.find((v) => v.name === size && v.available)
        : undefined;
      variantId = matched?.id ?? product.variants.find((v) => v.available)?.id;
    }
    const key = `${product.id}-${variantId ?? size ?? 'default'}-${color ?? 'default'}`;

    setCart((prev) => {
      const existing = prev.find((item) => item.key === key);
      if (existing) {
        return prev.map((item) =>
          item.key === key ? { ...item, qty: item.qty + 1 } : item
        );
      }
      return [...prev, { key, product, variantId, size, color, qty: 1 }];
    });
    setAddedToast(product.name[lang]);
    setCartBump(true);
    window.setTimeout(() => setCartBump(false), 450);
    window.setTimeout(() => setAddedToast(null), 1800);
  };

  useEffect(() => {
    if (externalCartAdd?.product) {
      // Silently add to cart and highlight badge — NEVER auto-open the cart sidebar drawer.
      addToCart(externalCartAdd.product, externalCartAdd.variantId, externalCartAdd.size);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [externalCartAdd?.nonce]);

  const openCategoryPage = (categoryId: string) => {
    onSelectPage?.(null);
    setActiveCategoryId(categoryId);
    setSelectedCategoryId(categoryId);
    setCategorySort('default');
    if (interactiveStandalone) {
      window.scrollTo({ top: 0, behavior: 'smooth' });
    } else {
      const scroller = previewRootRef.current?.querySelector('[data-storefront-scroll]');
      if (scroller) scroller.scrollTo({ top: 0, behavior: 'smooth' });
    }
  };

  const scrollToSection = (sectionId: SectionId) => {
    onSelectPage?.(null);
    setActiveCategoryId(null);
    window.setTimeout(() => {
      const el = previewRootRef.current?.querySelector(`[data-section-id="${sectionId}"]`);
      if (el && typeof el.scrollIntoView === 'function') {
        el.scrollIntoView({ behavior: 'smooth', block: 'start' });
      }
    }, 30);
  };

  const updateCartQty = (key: string, delta: number) => {
    setCart((prev) =>
      prev
        .map((item) => (item.key === key ? { ...item, qty: item.qty + delta } : item))
        .filter((item) => item.qty > 0)
    );
  };

  const getStyleOverride = (
    sectionId: SectionId,
    kind: EditableElementKind
  ): ElementStyleOverride | undefined => {
    return config.elementStyles?.[getElementStyleKey(sectionId, kind)];
  };

  const getRadiusStyle = (override?: ElementStyleOverride): string | undefined => {
    switch (override?.borderRadius) {
      case 'none':
        return '0px';
      case 'sm':
        return '6px';
      case 'md':
        return '10px';
      case 'lg':
        return '16px';
      case 'full':
        return '9999px';
      default:
        return undefined;
    }
  };

  const getWeightStyle = (override?: ElementStyleOverride): number | undefined => {
    switch (override?.fontWeight) {
      case 'normal':
        return 400;
      case 'medium':
        return 500;
      case 'semibold':
        return 600;
      case 'bold':
        return 700;
      case 'extrabold':
        return 800;
      default:
        return undefined;
    }
  };

  const getSizeStyle = (
    kind: EditableElementKind,
    override?: ElementStyleOverride
  ): string | undefined => {
    if (!override?.fontSize) return undefined;
    if (kind === 'title') {
      const map = { sm: '1.35rem', md: '1.85rem', lg: '2.45rem', xl: '3rem' };
      return map[override.fontSize];
    }
    if (kind === 'button') {
      const map = { sm: '0.72rem', md: '0.85rem', lg: '0.96rem', xl: '1.08rem' };
      return map[override.fontSize];
    }
    const map = { sm: '0.75rem', md: '0.9rem', lg: '1.05rem', xl: '1.2rem' };
    return map[override.fontSize];
  };

  const wrapElement = (
    params: {
      sectionId: SectionId;
      elementKind: Exclude<EditableElementKind, 'section'>;
      labelEn: string;
      labelBn: string;
      inline?: boolean;
      className?: string;
    },
    children: React.ReactNode
  ) => {
    if (interactiveStandalone) {
      return children;
    }

    const { sectionId, elementKind, labelEn, labelBn, inline = false, className = '' } = params;
    const isElSelected =
      selectedElement?.sectionId === sectionId && selectedElement?.elementKind === elementKind;
    const targetPayload: SelectedElementTarget = {
      sectionId,
      elementKind,
      labelEn,
      labelBn,
    };

    return (
      <div
        data-editable-element={`${sectionId}.${elementKind}`}
        onClick={(e) => {
          e.stopPropagation();
          onSelectElement?.(targetPayload);
        }}
        className={`group/el relative ${inline ? 'inline-block' : 'block'} rounded-xl transition-all cursor-pointer ${
          isElSelected
            ? 'ring-2 ring-teal-500 ring-offset-2 ring-offset-white/90 z-20'
            : 'hover:ring-1 hover:ring-dashed hover:ring-teal-500/75 hover:ring-offset-2 hover:ring-offset-transparent'
        } ${className}`}
      >
        {isElSelected && (
          <div className="ai-pop-in absolute -top-7 left-0 z-30 flex items-center gap-1">
            <span className="px-2 py-0.5 rounded-full bg-slate-900/95 text-white text-[10px] font-semibold shadow-sm whitespace-nowrap border border-slate-700/80">
              {isBn ? labelBn : labelEn}
            </span>
            <button
              type="button"
              data-testid="selected-element-ai-btn"
              aria-label={isBn ? 'AI দিয়ে এডিট করুন' : `Edit ${labelEn} with AI`}
              title={isBn ? 'AI দিয়ে এডিট করুন' : 'Edit with AI'}
              onClick={(e) => {
                e.stopPropagation();
                onOpenAiForTarget?.(targetPayload);
              }}
              className="inline-flex items-center justify-center gap-1 h-6 px-2 rounded-full bg-gradient-to-r from-teal-600 to-emerald-500 hover:from-teal-500 hover:to-emerald-400 text-white text-[10px] font-bold shadow-md ring-2 ring-white transition-transform hover:scale-105"
            >
              <Sparkles className="w-3 h-3" />
              <span>AI</span>
            </button>
          </div>
        )}
        {children}
      </div>
    );
  };

  const wrapSection = (sectionId: SectionId, children: React.ReactNode) => {
    if (!config.sections[sectionId].visible) return null;
    const secOverride = getStyleOverride(sectionId, 'section');
    const sectionBgStyle: React.CSSProperties | undefined = secOverride?.backgroundColor
      ? { backgroundColor: secOverride.backgroundColor }
      : undefined;

    if (interactiveStandalone) {
      return (
        <div key={sectionId} data-section-id={sectionId} style={sectionBgStyle}>
          {children}
        </div>
      );
    }

    const isSelected = selectedSectionId === sectionId;
    const isWholeSectionSelected =
      isSelected && (!selectedElement || selectedElement.elementKind === 'section');

    const sectionTarget: SelectedElementTarget = {
      sectionId,
      elementKind: 'section',
      labelEn: SECTION_LABELS[sectionId].en,
      labelBn: SECTION_LABELS[sectionId].bn,
    };

    return (
      <div
        key={sectionId}
        data-section-id={sectionId}
        style={sectionBgStyle}
        onClick={(e) => {
          const targetEl = e.target as HTMLElement;
          if (targetEl.closest('input, a, select, [data-editable-element]')) return;
          onSelectElement?.(sectionTarget);
          onSelectSection?.(sectionId);
        }}
        className={`group/sec relative transition-all ${
          isWholeSectionSelected
            ? 'ring-2 ring-inset ring-teal-600'
            : isSelected
            ? 'ring-1 ring-inset ring-teal-500/50'
            : 'hover:ring-2 hover:ring-inset hover:ring-teal-500/40'
        }`}
      >
        <div
          className={`absolute top-2 right-2 z-20 flex items-center gap-1 transition-opacity ${
            isSelected
              ? 'opacity-100'
              : 'opacity-0 group-hover/sec:opacity-100 focus-within:opacity-100'
          }`}
        >
          <button
            type="button"
            onClick={(e) => {
              e.stopPropagation();
              onSelectElement?.(sectionTarget);
              onSelectSection?.(sectionId);
            }}
            className={`px-2.5 py-1 rounded-md text-[11px] font-semibold shadow-xs transition-colors ${
              isSelected
                ? 'bg-slate-900 text-white'
                : 'bg-slate-900/85 text-white hover:bg-slate-900'
            }`}
          >
            {SECTION_LABELS[sectionId][lang]}
          </button>
          <button
            type="button"
            data-testid={`section-ai-btn-${sectionId}`}
            aria-label={
              isBn
                ? `${SECTION_LABELS[sectionId].bn} AI দিয়ে এডিট করুন`
                : `Edit ${SECTION_LABELS[sectionId].en} with AI`
            }
            title={isBn ? 'AI দিয়ে এডিট করুন' : 'Edit section with AI'}
            onClick={(e) => {
              e.stopPropagation();
              onOpenAiForTarget?.(sectionTarget);
            }}
            className="inline-flex items-center gap-1 px-2 py-1 rounded-md bg-gradient-to-r from-teal-600 to-emerald-500 hover:from-teal-500 hover:to-emerald-400 text-white text-[11px] font-bold shadow-sm transition-transform hover:scale-105"
          >
            <Sparkles className="w-3 h-3" />
            <span>AI</span>
          </button>
        </div>
        {children}
      </div>
    );
  };

  const renderProductCard = (product: ProductItem) => {
    const isWished = wishlistIds.includes(product.id);
    const chosenSize = selectedVariants[product.id]?.size ?? product.sizes?.[0];
    const chosenColor = selectedVariants[product.id]?.color ?? product.colors?.[0]?.name;

    return (
      <article
        key={product.id}
        className="group bg-white rounded-xl border border-slate-200/90 overflow-hidden flex flex-col justify-between transition-all hover:shadow-md hover:-translate-y-0.5"
      >
        <div>
          <div
            className="relative aspect-[4/3] w-full overflow-hidden"
            style={{ backgroundColor: product.accentBg }}
          >
            <img
              src={product.image}
              alt={product.name[lang]}
              referrerPolicy="no-referrer"
              onClick={onViewProduct ? () => onViewProduct(product) : undefined}
              className={`w-full h-full object-cover transition-transform duration-300 group-hover:scale-105 ${
                onViewProduct ? 'cursor-pointer' : ''
              }`}
              style={{ objectPosition: product.objectPosition ?? 'center' }}
            />
            {product.inStock === false && (
              <span className="absolute bottom-2.5 left-2.5 px-2 py-0.5 rounded-md text-[10px] font-bold bg-slate-900/90 text-white">
                {isBn ? 'স্টক শেষ' : 'Out of Stock'}
              </span>
            )}
            {product.discountPercent && (
              <span
                className="absolute top-2.5 left-2.5 px-2 py-0.5 rounded-md text-[11px] font-bold text-white tabular-nums"
                style={{ backgroundColor: primary }}
              >
                -{product.discountPercent}%
              </span>
            )}
            <button
              type="button"
              onClick={() => toggleWishlist(product.id)}
              aria-label={`Wishlist ${product.name.en}`}
              className="absolute top-2.5 right-2.5 w-7 h-7 rounded-full bg-white/95 border border-slate-200/80 inline-flex items-center justify-center text-slate-600 hover:text-rose-600 transition-colors"
            >
              <Heart
                className={`w-3.5 h-3.5 ${isWished ? 'fill-rose-500 text-rose-500' : ''}`}
              />
            </button>
          </div>

          <div className="p-3.5 space-y-2">
            <div className="flex items-center justify-between gap-2 text-[11px] text-slate-500">
              <span className="truncate capitalize">
                {config.categories.find((c) => c.id === product.categoryId)?.name[lang] ??
                  product.categoryId}
              </span>
              {product.rating > 0 && (
                <span className="inline-flex items-center gap-0.5 font-semibold text-slate-700 tabular-nums shrink-0">
                  <Star className="w-3 h-3 fill-amber-400 text-amber-400" />
                  <span>{product.rating.toFixed(1)}</span>
                </span>
              )}
            </div>

            <h3
              onClick={onViewProduct ? () => onViewProduct(product) : undefined}
              className={`text-sm font-semibold text-slate-900 leading-snug line-clamp-2 min-h-[2.4rem] ${
                onViewProduct ? 'cursor-pointer hover:underline' : ''
              }`}
            >
              {product.name[lang]}
            </h3>

            {/* Fashion size & color options */}
            {product.sizes && product.sizes.length > 0 && (
              <div className="flex flex-wrap items-center gap-1 pt-0.5">
                {product.sizes.slice(0, 4).map((size) => (
                  <button
                    key={size}
                    type="button"
                    onClick={() =>
                      setSelectedVariants((prev) => ({
                        ...prev,
                        [product.id]: { ...prev[product.id], size },
                      }))
                    }
                    className={`px-1.5 py-0.5 rounded text-[10px] font-semibold border transition-colors ${
                      chosenSize === size
                        ? 'border-slate-900 bg-slate-900 text-white'
                        : 'border-slate-200 bg-slate-50 text-slate-600 hover:border-slate-400'
                    }`}
                  >
                    {size}
                  </button>
                ))}
              </div>
            )}

            {product.colors && product.colors.length > 0 && (
              <div className="flex items-center gap-1.5 pt-0.5">
                {product.colors.map((c) => (
                  <button
                    key={c.name}
                    type="button"
                    title={c.name}
                    aria-label={`${product.name.en} color ${c.name}`}
                    onClick={() =>
                      setSelectedVariants((prev) => ({
                        ...prev,
                        [product.id]: { ...prev[product.id], color: c.name },
                      }))
                    }
                    className={`w-4 h-4 rounded-full border transition-transform ${
                      chosenColor === c.name
                        ? 'ring-2 ring-slate-900 ring-offset-1 scale-105 border-white'
                        : 'border-slate-300'
                    }`}
                    style={{ backgroundColor: c.hex }}
                  />
                ))}
                {chosenColor && (
                  <span className="text-[10px] text-slate-500 ml-0.5 truncate">{chosenColor}</span>
                )}
              </div>
            )}
          </div>
        </div>

        <div className="px-3.5 pb-3.5 pt-1 flex items-center justify-between gap-2">
          <div className="flex items-baseline gap-1.5 tabular-nums">
            <span className="text-sm font-bold text-slate-900">
              {formatTaka(product.price)}
            </span>
            {product.originalPrice && (
              <span className="text-xs text-slate-400 line-through">
                {formatTaka(product.originalPrice)}
              </span>
            )}
          </div>

          <button
            type="button"
            disabled={product.inStock === false}
            onClick={() => addToCart(product)}
            className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-xs font-semibold text-white transition-opacity hover:opacity-90 disabled:opacity-45 disabled:cursor-not-allowed shrink-0"
            style={{ backgroundColor: primary }}
          >
            <Plus className="w-3.5 h-3.5" />
            <span>
              {product.inStock === false
                ? isBn
                  ? 'স্টক শেষ'
                  : 'Sold Out'
                : isBn
                ? 'যোগ করুন'
                : 'Add'}
            </span>
          </button>
        </div>
      </article>
    );
  };

  const renderIntroSection = () => {
    const sec = config.sections.intro;
    const text = sec.texts[lang];
    const featuredProduct = config.products[0];

    const secOverride = getStyleOverride('intro', 'section');
    const promoOverride = getStyleOverride('intro', 'promoTitle');
    const titleOverride = getStyleOverride('intro', 'title');
    const subOverride = getStyleOverride('intro', 'subtitle');
    const btnOverride = getStyleOverride('intro', 'button');

    const btnLabel = text.buttonText || (isBn ? 'শপিং করুন' : 'Shop Now');
    const btnTargetMeta = {
      sectionId: 'intro' as const,
      elementKind: 'button' as const,
      labelEn: `"${btnLabel}" Button`,
      labelBn: `"${btnLabel}" বাটন`,
      inline: true,
    };

    if (sec.template === 'classic') {
      return (
        <section className="px-4 sm:px-6 pt-5 pb-4">
          <div className="relative rounded-2xl overflow-hidden min-h-[350px] sm:min-h-[400px] flex items-center justify-center text-center p-6 sm:p-10 bg-slate-900 shadow-sm">
            <img
              src={sec.image}
              alt={text.title}
              referrerPolicy="no-referrer"
              className="absolute inset-0 w-full h-full object-cover"
            />
            <div className="absolute inset-0 bg-gradient-to-t from-slate-950/85 via-slate-950/55 to-slate-950/40" />

            <div className="relative z-10 max-w-2xl mx-auto space-y-4">
              {text.promoTitle &&
                wrapElement(
                  {
                    sectionId: 'intro',
                    elementKind: 'promoTitle',
                    labelEn: 'Promo Badge',
                    labelBn: 'প্রোমো ব্যাজ',
                    inline: true,
                  },
                  <p
                    className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-white/15 backdrop-blur-xs border border-white/20 text-xs font-semibold tracking-wide text-white"
                    style={{
                      backgroundColor: promoOverride?.backgroundColor,
                      color: promoOverride?.textColor,
                      borderRadius: getRadiusStyle(promoOverride),
                    }}
                  >
                    {text.promoTitle}
                  </p>
                )}

              {wrapElement(
                {
                  sectionId: 'intro',
                  elementKind: 'title',
                  labelEn: 'Intro Headline',
                  labelBn: 'ইন্ট্রো শিরোনাম',
                },
                <h1
                  className={`${
                    isMobile ? 'text-2xl' : 'text-3xl sm:text-4xl'
                  } font-bold text-white tracking-tight leading-tight`}
                  style={{
                    textWrap: 'balance',
                    color: titleOverride?.textColor,
                    fontSize: getSizeStyle('title', titleOverride),
                    fontWeight: getWeightStyle(titleOverride),
                  }}
                >
                  {text.title}
                </h1>
              )}

              {text.subtitle &&
                wrapElement(
                  {
                    sectionId: 'intro',
                    elementKind: 'subtitle',
                    labelEn: 'Intro Subtitle',
                    labelBn: 'ইন্ট্রো সাবটাইটেল',
                  },
                  <p
                    className="text-sm text-white/85 max-w-xl mx-auto leading-relaxed"
                    style={{
                      color: subOverride?.textColor,
                      fontSize: getSizeStyle('subtitle', subOverride),
                    }}
                  >
                    {text.subtitle}
                  </p>
                )}

              <div className="pt-2 max-w-md mx-auto">
                <div
                  className={`flex items-center bg-white rounded-full shadow-lg ${
                    isMobile ? 'p-1 pl-3' : 'p-1.5 pl-4'
                  }`}
                >
                  <Search className="w-4 h-4 text-slate-400 shrink-0 mr-2" />
                  <input
                    type="text"
                    value={searchQuery}
                    onChange={(e) => setSearchQuery(e.target.value)}
                    placeholder={
                      isMobile
                        ? isBn
                          ? 'পণ্য খুঁজুন...'
                          : 'Search products...'
                        : isBn
                        ? 'পণ্য বা ক্যাটাগরি খুঁজুন...'
                        : 'Search for products, categories...'
                    }
                    className="flex-1 text-xs sm:text-sm text-slate-900 bg-transparent focus:outline-none min-w-0"
                  />
                  {sec.showButton &&
                    wrapElement(
                      btnTargetMeta,
                      <button
                        type="button"
                        onClick={() => {
                          if (!interactiveStandalone) return;
                          const el = document.querySelector('[data-section-id="exploreProducts"]');
                          el?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                        }}
                        className={`rounded-full font-semibold whitespace-nowrap shrink-0 transition-opacity hover:opacity-90 ${
                          isMobile ? 'px-3 py-1.5 text-[11px]' : 'px-4 py-2 text-xs'
                        }`}
                        style={{
                          backgroundColor: btnOverride?.backgroundColor ?? primary,
                          color: btnOverride?.textColor ?? '#FFFFFF',
                          borderColor: btnOverride?.borderColor,
                          borderWidth: btnOverride?.borderColor ? '1.5px' : undefined,
                          borderRadius: getRadiusStyle(btnOverride),
                          fontSize: getSizeStyle('button', btnOverride),
                          fontWeight: getWeightStyle(btnOverride),
                        }}
                      >
                        {btnLabel}
                      </button>
                    )}
                </div>
              </div>
            </div>
          </div>
        </section>
      );
    }

    if (sec.template === 'minimal') {
      return (
        <section
          className="px-4 sm:px-6 pt-9 pb-9 bg-slate-50/70 border-b border-slate-200/70"
          style={secOverride?.backgroundColor ? { backgroundColor: secOverride.backgroundColor } : undefined}
        >
          <div className="max-w-2xl mx-auto text-center space-y-4">
            {text.promoTitle &&
              wrapElement(
                {
                  sectionId: 'intro',
                  elementKind: 'promoTitle',
                  labelEn: 'Promo Badge',
                  labelBn: 'প্রোমো ব্যাজ',
                  inline: true,
                },
                <p
                  className="text-xs font-semibold tracking-wide text-slate-500 px-2.5 py-0.5 rounded-full"
                  style={{
                    backgroundColor: promoOverride?.backgroundColor,
                    color: promoOverride?.textColor,
                  }}
                >
                  {text.promoTitle}
                </p>
              )}

            {wrapElement(
              {
                sectionId: 'intro',
                elementKind: 'title',
                labelEn: 'Intro Headline',
                labelBn: 'ইন্ট্রো শিরোনাম',
              },
              <h1
                className={`${
                  isMobile ? 'text-3xl' : 'text-4xl sm:text-5xl'
                } font-semibold text-slate-900 tracking-tight leading-tight`}
                style={{
                  fontFamily: "'Playfair Display', 'Noto Sans Bengali', Georgia, serif",
                  textWrap: 'balance',
                  color: titleOverride?.textColor,
                  fontSize: getSizeStyle('title', titleOverride),
                  fontWeight: getWeightStyle(titleOverride),
                }}
              >
                {text.title}
              </h1>
            )}

            {text.subtitle &&
              wrapElement(
                {
                  sectionId: 'intro',
                  elementKind: 'subtitle',
                  labelEn: 'Intro Subtitle',
                  labelBn: 'ইন্ট্রো সাবটাইটেল',
                },
                <p
                  className="text-sm sm:text-base text-slate-600 max-w-xl mx-auto leading-relaxed"
                  style={{
                    color: subOverride?.textColor,
                    fontSize: getSizeStyle('subtitle', subOverride),
                  }}
                >
                  {text.subtitle}
                </p>
              )}

            <div className="pt-2 max-w-md mx-auto">
              <div
                className={`flex items-center bg-white rounded-xl border border-slate-300 focus-within:border-slate-500 shadow-xs ${
                  isMobile ? 'p-1 pl-3' : 'p-1.5 pl-3.5'
                }`}
              >
                <Search className="w-4 h-4 text-slate-400 shrink-0 mr-2" />
                <input
                  type="text"
                  value={searchQuery}
                  onChange={(e) => setSearchQuery(e.target.value)}
                  placeholder={isBn ? 'পণ্য খুঁজুন...' : 'Search catalog...'}
                  className="flex-1 text-xs sm:text-sm text-slate-900 bg-transparent focus:outline-none min-w-0"
                />
                {sec.showButton &&
                  wrapElement(
                    btnTargetMeta,
                    <button
                      type="button"
                      onClick={() => {
                        if (!interactiveStandalone) return;
                        const el = document.querySelector('[data-section-id="exploreProducts"]');
                        el?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                      }}
                      className={`rounded-lg font-semibold whitespace-nowrap shrink-0 transition-opacity hover:opacity-90 ${
                        isMobile ? 'px-3 py-1.5 text-[11px]' : 'px-4 py-2 text-xs'
                      }`}
                      style={{
                        backgroundColor: btnOverride?.backgroundColor ?? primary,
                        color: btnOverride?.textColor ?? '#FFFFFF',
                        borderColor: btnOverride?.borderColor,
                        borderWidth: btnOverride?.borderColor ? '1.5px' : undefined,
                        borderRadius: getRadiusStyle(btnOverride),
                        fontSize: getSizeStyle('button', btnOverride),
                        fontWeight: getWeightStyle(btnOverride),
                      }}
                    >
                      {btnLabel}
                    </button>
                  )}
              </div>
            </div>
          </div>
        </section>
      );
    }

    // Default: Modern Intro template
    const words = text.title.trim().split(' ');
    const splitPoint = Math.max(1, Math.ceil(words.length / 2));
    const headFirst = words.slice(0, splitPoint).join(' ');
    const headAccent = words.slice(splitPoint).join(' ');

    return (
      <section
        className="px-4 sm:px-7 py-7 sm:py-9 bg-gradient-to-b from-slate-50/90 to-white border-b border-slate-100"
        style={secOverride?.backgroundColor ? { background: secOverride.backgroundColor } : undefined}
      >
        <div
          className={`grid gap-7 items-stretch ${
            isMobile ? 'grid-cols-1' : 'grid-cols-12'
          }`}
        >
          <div
            className={`${
              isMobile ? '' : 'col-span-6'
            } flex flex-col justify-center space-y-4`}
          >
            {text.promoTitle && (
              <div>
                {wrapElement(
                  {
                    sectionId: 'intro',
                    elementKind: 'promoTitle',
                    labelEn: 'Promo Badge',
                    labelBn: 'প্রোমো ব্যাজ',
                    inline: true,
                  },
                  <p
                    className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-semibold border"
                    style={{
                      color: promoOverride?.textColor ?? primary,
                      backgroundColor: promoOverride?.backgroundColor ?? `${primary}12`,
                      borderColor: promoOverride?.borderColor ?? `${primary}28`,
                      borderRadius: getRadiusStyle(promoOverride),
                    }}
                  >
                    <span
                      className="w-1.5 h-1.5 rounded-full shrink-0"
                      style={{ backgroundColor: promoOverride?.textColor ?? primary }}
                    />
                    <span>{text.promoTitle}</span>
                  </p>
                )}
              </div>
            )}

            {wrapElement(
              {
                sectionId: 'intro',
                elementKind: 'title',
                labelEn: 'Intro Headline',
                labelBn: 'ইন্ট্রো শিরোনাম',
              },
              <h1
                className={`${
                  isMobile ? 'text-2xl' : 'text-3xl lg:text-[2.35rem]'
                } font-extrabold tracking-tight text-slate-900 leading-[1.12]`}
                style={{
                  textWrap: 'balance',
                  color: titleOverride?.textColor,
                  fontSize: getSizeStyle('title', titleOverride),
                  fontWeight: getWeightStyle(titleOverride),
                }}
              >
                <span>{headFirst} </span>
                {headAccent && (
                  <span style={{ color: titleOverride?.textColor ?? primary }}>{headAccent}</span>
                )}
              </h1>
            )}

            {text.subtitle &&
              wrapElement(
                {
                  sectionId: 'intro',
                  elementKind: 'subtitle',
                  labelEn: 'Intro Subtitle',
                  labelBn: 'ইন্ট্রো সাবটাইটেল',
                },
                <p
                  className="text-sm text-slate-600 leading-relaxed max-w-lg"
                  style={{
                    color: subOverride?.textColor,
                    fontSize: getSizeStyle('subtitle', subOverride),
                  }}
                >
                  {text.subtitle}
                </p>
              )}

            {sec.showButton && (
              <div className="pt-1">
                {wrapElement(
                  btnTargetMeta,
                  <button
                    type="button"
                    data-testid="intro-primary-cta"
                    onClick={() => {
                      if (!interactiveStandalone) return;
                      const el = document.querySelector('[data-section-id="exploreProducts"]');
                      el?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    }}
                    className="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl text-xs sm:text-sm font-semibold shadow-sm transition-all hover:opacity-95"
                    style={{
                      backgroundColor: btnOverride?.backgroundColor ?? primary,
                      color: btnOverride?.textColor ?? '#FFFFFF',
                      borderColor: btnOverride?.borderColor,
                      borderWidth: btnOverride?.borderColor ? '1.5px' : undefined,
                      borderRadius: getRadiusStyle(btnOverride),
                      fontSize: getSizeStyle('button', btnOverride),
                      fontWeight: getWeightStyle(btnOverride),
                    }}
                  >
                    <span>{btnLabel}</span>
                    <ArrowRight className="w-4 h-4" />
                  </button>
                )}
              </div>
            )}

            <div className="grid grid-cols-3 gap-4 pt-4 border-t border-slate-200/80">
              {(interactiveStandalone || isEmbedded
                ? [
                    {
                      value: `${config.products.length}`,
                      label: { en: 'Live Products', bn: 'লাইভ পণ্য' },
                    },
                    {
                      value: `${config.categories.length}`,
                      label: { en: 'Categories', bn: 'ক্যাটাগরি' },
                    },
                    {
                      value: '100%',
                      label: { en: 'Cash on Delivery', bn: 'ক্যাশ অন ডেলিভারি' },
                    },
                  ]
                : config.stats
              ).map((stat) => (
                <div key={stat.label.en}>
                  <p className="text-lg sm:text-xl font-extrabold text-slate-900 tabular-nums tracking-tight">
                    {stat.value}
                  </p>
                  <p className="text-[11px] font-medium text-slate-500 mt-0.5">
                    {stat.label[lang]}
                  </p>
                </div>
              ))}
            </div>
          </div>

          <div className={`${isMobile ? '' : 'col-span-6'} relative`}>
            <div className="relative h-64 sm:h-full min-h-[280px] rounded-2xl overflow-hidden bg-slate-200 shadow-md ring-1 ring-slate-900/5">
              <img
                src={sec.image}
                alt={text.title}
                referrerPolicy="no-referrer"
                className="w-full h-full object-cover"
              />
              {featuredProduct && (
                <div className="absolute bottom-3.5 right-3.5 left-3.5 sm:left-auto sm:w-60 bg-white/95 backdrop-blur-md rounded-xl p-3 border border-white/80 shadow-lg flex items-center gap-3">
                  <img
                    src={featuredProduct.image}
                    alt={featuredProduct.name[lang]}
                    referrerPolicy="no-referrer"
                    className="w-12 h-12 rounded-lg object-cover shrink-0 ring-1 ring-slate-200"
                  />
                  <div className="min-w-0 flex-1">
                    <p className="text-[10px] font-semibold uppercase tracking-wide text-slate-400">
                      {isBn ? 'ফিচার্ড পণ্য' : 'Featured Pick'}
                    </p>
                    <p className="text-xs font-bold text-slate-900 truncate">
                      {featuredProduct.name[lang]}
                    </p>
                    <div className="flex items-center justify-between text-[11px] mt-0.5 tabular-nums">
                      <span className="font-bold" style={{ color: primary }}>
                        {formatTaka(featuredProduct.price)}
                      </span>
                      {featuredProduct.rating > 0 && (
                        <span className="inline-flex items-center gap-0.5 text-slate-600 font-semibold">
                          <Star className="w-3 h-3 fill-amber-400 text-amber-400" />
                          {featuredProduct.rating}
                        </span>
                      )}
                    </div>
                  </div>
                </div>
              )}
            </div>
          </div>
        </div>
      </section>
    );
  };

  const renderBannersSection = () => {
    const sec = config.sections.banners;
    const isSplit = sec.template === 'split-wide' && !isMobile;
    const isRealStoreEmpty = (interactiveStandalone || isEmbedded) && config.products.length === 0;
    const storeTitle = config.header.logoText[lang] || (isBn ? 'আমাদের স্টোর' : 'Our Store');
    const DEFAULT_BANNER_SIGNATURES = ['Handloom Panjabi', 'Full-Grain Leather', 'Bags, Scarves', 'Flagship Smartphones', 'Smart Appliances'];

    const displayBanners = config.banners.map((banner, idx) => {
      const isUntouchedSample = DEFAULT_BANNER_SIGNATURES.some((sig) =>
        (banner.title.en || '').includes(sig)
      );
      if (isRealStoreEmpty && isUntouchedSample) {
        const neutralCopy = [
          {
            kicker: { en: 'Welcome', bn: 'স্বাগতম' },
            badge: { en: 'New Arrivals', bn: 'নতুন কালেকশন' },
            title: { en: `${storeTitle} Featured Collection`, bn: `${storeTitle} নতুন কালেকশন` },
          },
          {
            kicker: { en: 'Nationwide', bn: 'সারা দেশে' },
            badge: { en: 'Cash on Delivery', bn: 'ক্যাশ অন ডেলিভারি' },
            title: { en: 'Fast & Reliable Home Delivery', bn: 'দ্রুত ও নির্ভরযোগ্য হোম ডেলিভারি' },
          },
          {
            kicker: { en: 'Quality Promise', bn: 'মানের নিশ্চয়তা' },
            badge: { en: '100% Authentic', bn: '১০০% আসল পণ্য' },
            title: { en: 'Shop Direct With Confidence', bn: 'নিশ্চিন্তে সরাসরি অনলাইনে অর্ডার করুন' },
          },
        ][idx % 3];
        return { ...banner, ...neutralCopy };
      }
      return banner;
    });

    return (
      <section className="px-4 sm:px-6 py-5">
        <div
          className={`grid gap-3.5 ${
            isMobile ? 'grid-cols-1' : isSplit ? 'grid-cols-12' : 'grid-cols-3'
          }`}
        >
          {displayBanners.map((banner, idx) => (
            <div
              key={banner.id}
              className={`relative rounded-xl overflow-hidden bg-slate-900 ${
                isSplit
                  ? idx === 0
                    ? 'col-span-6 min-h-[190px]'
                    : 'col-span-3 min-h-[190px]'
                  : 'h-36 sm:h-40'
              }`}
            >
              <img
                src={banner.image}
                alt={banner.title[lang]}
                referrerPolicy="no-referrer"
                className="absolute inset-0 w-full h-full object-cover"
              />
              <div className={`absolute inset-0 bg-gradient-to-r ${banner.gradient}`} />
              <div className="relative z-10 h-full p-4 flex flex-col justify-between text-white">
                <span className="text-[11px] font-semibold text-white/85">
                  {banner.kicker[lang]} · {banner.badge[lang]}
                </span>
                <h3 className="text-sm sm:text-base font-bold leading-snug max-w-[18ch]">
                  {banner.title[lang]}
                </h3>
              </div>
            </div>
          ))}
        </div>
      </section>
    );
  };

  const renderCategoriesSection = () => {
    const sec = config.sections.categories;
    const text = sec.texts[lang];
    const isSquare = sec.template === 'square-cards';
    const titleOverride = getStyleOverride('categories', 'title');
    const btnOverride = getStyleOverride('categories', 'button');

    return (
      <section className="px-4 sm:px-6 py-4">
        {sec.showHeader && (
          <div className="flex items-end justify-between gap-3 mb-3">
            <div>
              {wrapElement(
                {
                  sectionId: 'categories',
                  elementKind: 'title',
                  labelEn: 'Category Title',
                  labelBn: 'ক্যাটাগরি শিরোনাম',
                  inline: true,
                },
                <h2
                  className="text-lg sm:text-xl font-bold text-slate-900"
                  style={{
                    color: titleOverride?.textColor,
                    fontSize: getSizeStyle('title', titleOverride),
                    fontWeight: getWeightStyle(titleOverride),
                  }}
                >
                  {text.title}
                </h2>
              )}
              {text.subtitle && (
                <p className="text-xs text-slate-500 mt-0.5">{text.subtitle}</p>
              )}
            </div>
            {sec.showButton &&
              wrapElement(
                {
                  sectionId: 'categories',
                  elementKind: 'button',
                  labelEn: `"${text.buttonText}" Button`,
                  labelBn: `"${text.buttonText}" বাটন`,
                  inline: true,
                },
                <button
                  type="button"
                  onClick={() => {
                    if (!interactiveStandalone) return;
                    setSelectedCategoryId('all');
                  }}
                  className="text-xs font-semibold inline-flex items-center gap-1 whitespace-nowrap shrink-0 hover:underline px-2 py-1 rounded-lg"
                  style={{
                    backgroundColor: btnOverride?.backgroundColor,
                    color: btnOverride?.textColor ?? primary,
                    borderRadius: getRadiusStyle(btnOverride),
                  }}
                >
                  <span>{text.buttonText}</span>
                  <ArrowRight className="w-3.5 h-3.5" />
                </button>
              )}
          </div>
        )}

        {config.categories.length === 0 ? (
          <div className="rounded-xl border border-dashed border-slate-200 bg-slate-50/70 p-6 text-center text-xs text-slate-500">
            {isBn
              ? 'ইনভেন্টরিতে ক্যাটাগরিসহ পণ্য যোগ করলেই এখানে অটোমেটিক ক্যাটাগরি দেখাবে।'
              : 'Categories sync automatically as soon as you add products with categories in Inventory.'}
          </div>
        ) : (
        <div
          className={`grid gap-2 ${
            isMobile
              ? 'grid-cols-3'
              : isTablet
              ? 'grid-cols-4'
              : config.categories.length <= 4
              ? 'grid-cols-4'
              : 'grid-cols-6'
          }`}
        >
          {config.categories.map((cat) => {
            const active = selectedCategoryId === cat.id;
            return (
              <button
                key={cat.id}
                type="button"
                data-category-card={cat.id}
                onClick={() => openCategoryPage(cat.id)}
                className={`group flex flex-col items-center text-center p-1.5 rounded-xl border transition-all ${
                  active
                    ? 'bg-slate-50 border-slate-300 shadow-2xs'
                    : 'border-transparent hover:bg-slate-50 hover:border-slate-200'
                }`}
              >
                <div
                  className={`overflow-hidden border transition-transform group-hover:scale-105 ${
                    isSquare ? 'w-full aspect-square rounded-lg' : 'w-14 h-14 rounded-full'
                  } ${active ? 'border-slate-900' : 'border-slate-200'}`}
                  style={{ backgroundColor: cat.accentBg }}
                >
                  <img
                    src={cat.image}
                    alt={cat.name[lang]}
                    referrerPolicy="no-referrer"
                    className="w-full h-full object-cover"
                    style={{ objectPosition: cat.objectPosition ?? 'center' }}
                  />
                </div>
                <span className="mt-1.5 text-xs font-semibold text-slate-800 truncate w-full">
                  {cat.name[lang]}
                </span>
                <span className="text-[10px] text-slate-400 tabular-nums leading-tight">
                  {cat.itemCount} {isBn ? 'টি' : 'items'}
                </span>
              </button>
            );
          })}
        </div>
        )}
      </section>
    );
  };

  const renderSpecialOffersSection = () => {
    const sec = config.sections.specialOffers;
    const text = sec.texts[lang];
    const titleOverride = getStyleOverride('specialOffers', 'title');
    const btnOverride = getStyleOverride('specialOffers', 'button');

    return (
      <section className="px-4 sm:px-6 py-6 bg-slate-50/70">
        {sec.showHeader && (
          <div className="flex items-end justify-between gap-4 mb-5">
            <div>
              {text.promoTitle && (
                <p className="text-xs font-semibold mb-0.5" style={{ color: primary }}>
                  {text.promoTitle}
                </p>
              )}
              {wrapElement(
                {
                  sectionId: 'specialOffers',
                  elementKind: 'title',
                  labelEn: 'Special Offers Title',
                  labelBn: 'স্পেশাল অফার শিরোনাম',
                  inline: true,
                },
                <h2
                  className="text-lg sm:text-xl font-bold text-slate-900"
                  style={{
                    color: titleOverride?.textColor,
                    fontSize: getSizeStyle('title', titleOverride),
                    fontWeight: getWeightStyle(titleOverride),
                  }}
                >
                  {text.title}
                </h2>
              )}
              {text.subtitle && (
                <p className="text-xs text-slate-500 mt-0.5">{text.subtitle}</p>
              )}
            </div>
            {sec.showButton &&
              wrapElement(
                {
                  sectionId: 'specialOffers',
                  elementKind: 'button',
                  labelEn: `"${text.buttonText}" Button`,
                  labelBn: `"${text.buttonText}" বাটন`,
                  inline: true,
                },
                <button
                  type="button"
                  onClick={() => {
                    if (!interactiveStandalone) return;
                    setSelectedCategoryId('all');
                  }}
                  className="text-xs font-semibold whitespace-nowrap shrink-0 hover:underline px-2 py-1 rounded-lg"
                  style={{
                    backgroundColor: btnOverride?.backgroundColor,
                    color: btnOverride?.textColor ?? primary,
                    borderRadius: getRadiusStyle(btnOverride),
                  }}
                >
                  {text.buttonText}
                </button>
              )}
          </div>
        )}

        {specialOfferProducts.length === 0 ? (
          interactiveStandalone ? null : (
            <div className="rounded-xl border border-dashed border-slate-200 bg-white p-6 text-center text-xs text-slate-500">
              {isBn
                ? 'ইনভেন্টরিতে কোনো পণ্যে অফার প্রাইস দিলে বা স্টোরফ্রন্ট প্রোডাক্টস থেকে Featured করলে এখানে অটোমেটিক দেখাবে।'
                : 'Products with an Offer Price in Inventory or marked Featured in Storefront -> Products appear here automatically.'}
            </div>
          )
        ) : (
        <div
          className={`grid gap-4 ${
            isMobile ? 'grid-cols-1' : isTablet ? 'grid-cols-2' : 'grid-cols-4'
          }`}
        >
          {specialOfferProducts.slice(0, 4).map(renderProductCard)}
        </div>
        )}
      </section>
    );
  };

  const renderExploreProductsSection = () => {
    const sec = config.sections.exploreProducts;
    const text = sec.texts[lang];
    const titleOverride = getStyleOverride('exploreProducts', 'title');

    return (
      <section className="px-4 sm:px-6 py-7">
        {sec.showHeader && (
          <div className="text-center max-w-xl mx-auto mb-5">
            {wrapElement(
              {
                sectionId: 'exploreProducts',
                elementKind: 'title',
                labelEn: 'Explore Products Title',
                labelBn: 'পণ্য তালিকা শিরোনাম',
                inline: true,
              },
              <h2
                className="text-lg sm:text-xl font-bold text-slate-900"
                style={{
                  color: titleOverride?.textColor,
                  fontSize: getSizeStyle('title', titleOverride),
                  fontWeight: getWeightStyle(titleOverride),
                }}
              >
                {text.title}
              </h2>
            )}
            {text.subtitle && (
              <p className="text-xs text-slate-500 mt-1">{text.subtitle}</p>
            )}
          </div>
        )}

        {/* Interactive Category Tabs */}
        <div className="flex items-center justify-center flex-wrap gap-1.5 mb-6">
          <button
            type="button"
            onClick={() => setSelectedCategoryId('all')}
            className={`px-3 py-1.5 rounded-lg text-xs font-semibold transition-colors whitespace-nowrap ${
              selectedCategoryId === 'all'
                ? 'text-white'
                : 'bg-slate-100 text-slate-600 hover:text-slate-900'
            }`}
            style={selectedCategoryId === 'all' ? { backgroundColor: primary } : undefined}
          >
            {isBn ? 'সব পণ্য' : 'All'} ({config.products.length})
          </button>
          {config.categories.slice(0, 7).map((cat) => {
            const active = selectedCategoryId === cat.id;
            return (
              <button
                key={cat.id}
                type="button"
                onClick={() => setSelectedCategoryId(cat.id)}
                className={`px-3 py-1.5 rounded-lg text-xs font-semibold transition-colors whitespace-nowrap ${
                  active
                    ? 'text-white'
                    : 'bg-slate-100 text-slate-600 hover:text-slate-900'
                }`}
                style={active ? { backgroundColor: primary } : undefined}
              >
                {cat.name[lang]}
              </button>
            );
          })}
        </div>

        {filteredProducts.length === 0 ? (
          <div className="py-10 text-center rounded-xl border border-dashed border-slate-300 bg-slate-50">
            <p className="text-sm font-semibold text-slate-700">
              {isBn ? 'কোনো পণ্য পাওয়া যায়নি' : 'No matching products found'}
            </p>
            <button
              type="button"
              onClick={() => {
                setSelectedCategoryId('all');
                setSearchQuery('');
              }}
              className="mt-3 px-3.5 py-1.5 rounded-lg text-xs font-semibold text-white"
              style={{ backgroundColor: primary }}
            >
              {isBn ? 'ফিল্টার রিসেট করুন' : 'Reset filters'}
            </button>
          </div>
        ) : (
          <div
            className={`grid gap-4 ${
              isMobile ? 'grid-cols-1' : isTablet ? 'grid-cols-2' : 'grid-cols-4'
            }`}
          >
            {filteredProducts.map(renderProductCard)}
          </div>
        )}
      </section>
    );
  };

  const renderTestimonialsSection = () => {
    const sec = config.sections.testimonials;
    const text = sec.texts[lang];

    return (
      <section className="px-4 sm:px-6 py-7 bg-slate-50/70">
        {sec.showHeader && (
          <div className="text-center max-w-xl mx-auto mb-6">
            <h2 className="text-lg sm:text-xl font-bold text-slate-900">{text.title}</h2>
            {text.subtitle && (
              <p className="text-xs text-slate-500 mt-1">{text.subtitle}</p>
            )}
          </div>
        )}

        <div className={`grid gap-4 ${isMobile ? 'grid-cols-1' : 'grid-cols-3'}`}>
          {config.testimonials.map((item) => (
            <div
              key={item.id}
              className="bg-white rounded-xl border border-slate-200/90 p-5 flex flex-col justify-between gap-4"
            >
              <div className="space-y-2.5">
                <div className="flex items-center gap-0.5 text-amber-400">
                  {Array.from({ length: item.rating }).map((_, i) => (
                    <Star key={i} className="w-3.5 h-3.5 fill-amber-400" />
                  ))}
                </div>
                <p className="text-xs sm:text-sm text-slate-700 leading-relaxed">
                  “{item.quote[lang]}”
                </p>
              </div>

              <div className="pt-3 border-t border-slate-100">
                <p className="text-xs font-bold text-slate-900">{item.name}</p>
                <p className="text-[11px] text-slate-500">
                  {item.role[lang]} · {item.city}
                </p>
              </div>
            </div>
          ))}
        </div>
      </section>
    );
  };

  const renderOfferBannerSection = () => {
    const sec = config.sections.offerBanner;
    const text = sec.texts[lang];
    const isSplit = sec.template === 'banner-split' && !isMobile;
    const titleOverride = getStyleOverride('offerBanner', 'title');
    const btnOverride = getStyleOverride('offerBanner', 'button');

    if (isSplit) {
      return (
        <section className="px-4 sm:px-6 py-6">
          <div className="rounded-2xl overflow-hidden border border-slate-200 bg-white grid grid-cols-12 items-stretch shadow-xs">
            <div className="col-span-7 p-6 sm:p-8 flex flex-col justify-center space-y-3">
              {text.promoTitle && (
                <p className="text-xs font-semibold" style={{ color: primary }}>
                  {text.promoTitle}
                </p>
              )}
              {wrapElement(
                {
                  sectionId: 'offerBanner',
                  elementKind: 'title',
                  labelEn: 'Offer Headline',
                  labelBn: 'অফার শিরোনাম',
                },
                <h2
                  className="text-xl sm:text-2xl font-bold text-slate-900"
                  style={{
                    color: titleOverride?.textColor,
                    fontSize: getSizeStyle('title', titleOverride),
                  }}
                >
                  {text.title}
                </h2>
              )}
              <p className="text-xs sm:text-sm text-slate-600 leading-relaxed">{text.subtitle}</p>
              {sec.showButton && (
                <div className="pt-1">
                  {wrapElement(
                    {
                      sectionId: 'offerBanner',
                      elementKind: 'button',
                      labelEn: `"${text.buttonText}" Button`,
                      labelBn: `"${text.buttonText}" বাটন`,
                      inline: true,
                    },
                    <button
                      type="button"
                      onClick={() => {
                        if (!interactiveStandalone) return;
                        setSelectedCategoryId('all');
                      }}
                      className="px-4 py-2 rounded-lg text-xs font-semibold"
                      style={{
                        backgroundColor: btnOverride?.backgroundColor ?? primary,
                        color: btnOverride?.textColor ?? '#FFFFFF',
                        borderRadius: getRadiusStyle(btnOverride),
                      }}
                    >
                      {text.buttonText}
                    </button>
                  )}
                </div>
              )}
            </div>
            <div className="col-span-5 relative min-h-[180px]">
              <img
                src={sec.image}
                alt={text.title}
                referrerPolicy="no-referrer"
                className="w-full h-full object-cover"
              />
            </div>
          </div>
        </section>
      );
    }

    return (
      <section className="px-4 sm:px-6 py-6">
        <div
          className="relative rounded-2xl overflow-hidden px-6 py-9 sm:px-10 sm:py-11 text-center text-white shadow-sm"
          style={{ backgroundColor: secondary }}
        >
          <img
            src={sec.image}
            alt={text.title}
            referrerPolicy="no-referrer"
            className="absolute inset-0 w-full h-full object-cover opacity-30"
          />
          <div className="relative z-10 max-w-xl mx-auto space-y-3">
            {text.promoTitle && (
              <p className="text-xs font-semibold text-white/80">{text.promoTitle}</p>
            )}
            {wrapElement(
              {
                sectionId: 'offerBanner',
                elementKind: 'title',
                labelEn: 'Offer Headline',
                labelBn: 'অফার শিরোনাম',
              },
              <h2
                className="text-xl sm:text-2xl font-bold tracking-tight"
                style={{
                  color: titleOverride?.textColor,
                  fontSize: getSizeStyle('title', titleOverride),
                }}
              >
                {text.title}
              </h2>
            )}
            {text.subtitle && (
              <p className="text-xs sm:text-sm text-white/85 leading-relaxed">{text.subtitle}</p>
            )}
            {sec.showButton && (
              <div className="pt-2">
                {wrapElement(
                  {
                    sectionId: 'offerBanner',
                    elementKind: 'button',
                    labelEn: `"${text.buttonText}" Button`,
                    labelBn: `"${text.buttonText}" বাটন`,
                    inline: true,
                  },
                  <button
                    type="button"
                    onClick={() => {
                      if (!interactiveStandalone) return;
                      setSelectedCategoryId('all');
                    }}
                    className="px-5 py-2.5 rounded-xl text-xs font-semibold transition-opacity hover:opacity-90"
                    style={{
                      backgroundColor: btnOverride?.backgroundColor ?? primary,
                      color: btnOverride?.textColor ?? '#FFFFFF',
                      borderRadius: getRadiusStyle(btnOverride),
                    }}
                  >
                    {text.buttonText}
                  </button>
                )}
              </div>
            )}
          </div>
        </div>
      </section>
    );
  };

  const renderRecentlyViewedSection = () => {
    const sec = config.sections.recentlyViewed;
    const text = sec.texts[lang];

    return (
      <section className="px-4 sm:px-6 py-6">
        {sec.showHeader && (
          <div className="mb-4">
            <h2 className="text-lg font-bold text-slate-900">{text.title}</h2>
            {text.subtitle && (
              <p className="text-xs text-slate-500 mt-0.5">{text.subtitle}</p>
            )}
          </div>
        )}

        <div
          className={`grid gap-4 ${
            isMobile ? 'grid-cols-1' : isTablet ? 'grid-cols-2' : 'grid-cols-4'
          }`}
        >
          {recentlyViewedProducts.slice(0, 4).map(renderProductCard)}
        </div>
      </section>
    );
  };

  const renderWhyChooseUsSection = () => {
    const sec = config.sections.whyChooseUs;
    const text = sec.texts[lang];

    const getIcon = (icon: StoreConfig['whyChooseItems'][number]['icon']) => {
      switch (icon) {
        case 'truck':
          return Truck;
        case 'shield':
          return ShieldCheck;
        case 'rotate':
          return RotateCcw;
        case 'headphones':
          return Headphones;
      }
    };

    return (
      <section className="px-4 sm:px-6 py-7 bg-slate-50/70 border-t border-slate-200/70">
        {sec.showHeader && (
          <div className="text-center max-w-xl mx-auto mb-6">
            <h2 className="text-lg sm:text-xl font-bold text-slate-900">{text.title}</h2>
            {text.subtitle && (
              <p className="text-xs text-slate-500 mt-1">{text.subtitle}</p>
            )}
          </div>
        )}

        <div
          className={`grid gap-4 ${
            isMobile ? 'grid-cols-1' : isTablet ? 'grid-cols-2' : 'grid-cols-4'
          }`}
        >
          {config.whyChooseItems.map((item) => {
            const Icon = getIcon(item.icon);
            return (
              <div
                key={item.id}
                className="bg-white rounded-xl border border-slate-200/80 p-4 space-y-2.5"
              >
                <div
                  className="w-9 h-9 rounded-lg inline-flex items-center justify-center text-white"
                  style={{ backgroundColor: primary }}
                >
                  <Icon className="w-4 h-4" />
                </div>
                <h3 className="text-sm font-bold text-slate-900">{item.title[lang]}</h3>
                <p className="text-xs text-slate-600 leading-relaxed">
                  {item.description[lang]}
                </p>
              </div>
            );
          })}
        </div>
      </section>
    );
  };

  const renderFooterSection = () => {
    const sec = config.sections.footer;
    const isCompact = sec.template === 'footer-compact';

    if (isCompact) {
      return (
        <footer
          className="px-4 sm:px-6 py-6 text-white/90"
          style={{ backgroundColor: secondary }}
        >
          <div className="flex flex-col sm:flex-row items-center justify-between gap-4 text-xs">
            <span className="font-bold text-white text-sm">{config.header.logoText[lang]}</span>
            <div className="flex flex-wrap items-center justify-center gap-4 text-white/75">
              {PAGE_ORDER.map((pid) => (
                <button
                  key={pid}
                  type="button"
                  onClick={() => onSelectPage?.(pid)}
                  className="hover:text-white transition-colors"
                >
                  {PAGE_LABELS[pid][lang]}
                </button>
              ))}
            </div>
            <span className="text-white/60">{config.footer.copyright[lang]}</span>
          </div>
        </footer>
      );
    }

    return (
      <footer
        className="px-4 sm:px-6 pt-9 pb-6 text-white/90"
        style={{ backgroundColor: secondary }}
      >
        <div
          className={`grid gap-8 pb-7 border-b border-white/10 ${
            isMobile ? 'grid-cols-1' : 'grid-cols-12'
          }`}
        >
          <div className={isMobile ? '' : 'col-span-4 space-y-2.5'}>
            <p className="text-base font-bold text-white">{config.header.logoText[lang]}</p>
            <p className="text-xs text-white/70 leading-relaxed">
              {config.footer.tagline[lang]}
            </p>
            <p className="text-xs text-white/60 pt-1">{config.footer.address[lang]}</p>
          </div>

          <div className={isMobile ? '' : 'col-span-4'}>
            <p className="text-xs font-bold text-white mb-3">
              {isBn ? 'প্রয়োজনীয় পেজ' : 'Essential Pages'}
            </p>
            <div className="grid grid-cols-2 gap-y-2 gap-x-4 text-xs text-white/75">
              {PAGE_ORDER.map((pid) => (
                <button
                  key={pid}
                  type="button"
                  onClick={() => onSelectPage?.(pid)}
                  className="text-left hover:text-white transition-colors"
                >
                  {PAGE_LABELS[pid][lang]}
                </button>
              ))}
            </div>
          </div>

          <div className={isMobile ? '' : 'col-span-4 space-y-2.5'}>
            <p className="text-xs font-bold text-white">
              {isBn ? 'যোগাযোগ ও আপডেট' : 'Contact & Updates'}
            </p>
            <p className="text-xs text-white/75">{config.footer.email}</p>
            <p className="text-xs text-white/75 tabular-nums">{config.footer.phone}</p>
            {config.footer.showNewsletter && (
              <div className="flex gap-1.5 pt-1">
                <input
                  type="email"
                  placeholder={isBn ? 'আপনার ইমেইল' : 'Your email'}
                  className="flex-1 px-2.5 py-1.5 rounded-lg bg-white/10 border border-white/15 text-xs text-white placeholder:text-white/50 focus:outline-none min-w-0"
                />
                <button
                  type="button"
                  className="px-3 py-1.5 rounded-lg text-xs font-semibold text-white shrink-0"
                  style={{ backgroundColor: primary }}
                >
                  {sec.texts[lang].buttonText || (isBn ? 'যুক্ত হোন' : 'Join')}
                </button>
              </div>
            )}
          </div>
        </div>

        <div className="pt-4 flex flex-col sm:flex-row items-center justify-between gap-2 text-[11px] text-white/60">
          <span>{config.footer.copyright[lang]}</span>
          <span className="font-mono">
            {config.domain.subdomain}.{config.domain.baseDomain}
          </span>
        </div>
      </footer>
    );
  };

  const renderSectionById = (sectionId: SectionId) => {
    switch (sectionId) {
      case 'intro':
        return wrapSection('intro', renderIntroSection());
      case 'banners':
        return wrapSection('banners', renderBannersSection());
      case 'categories':
        return wrapSection('categories', renderCategoriesSection());
      case 'specialOffers':
        return wrapSection('specialOffers', renderSpecialOffersSection());
      case 'exploreProducts':
        return wrapSection('exploreProducts', renderExploreProductsSection());
      case 'testimonials':
        return wrapSection('testimonials', renderTestimonialsSection());
      case 'offerBanner':
        return wrapSection('offerBanner', renderOfferBannerSection());
      case 'recentlyViewed':
        return wrapSection('recentlyViewed', renderRecentlyViewedSection());
      case 'whyChooseUs':
        return wrapSection('whyChooseUs', renderWhyChooseUsSection());
      case 'footer':
        return wrapSection('footer', renderFooterSection());
    }
  };

  const renderEssentialPage = (pageId: PageId) => {
    const page = config.pages[pageId];
    const pageContent = page.content[lang];
    const paragraphs = pageContent.body.split('\n\n').filter(Boolean);

    return (
      <div className="min-h-[540px] flex flex-col">
        <div
          className="px-6 py-10 text-center text-white"
          style={{ backgroundColor: secondary }}
        >
          <p className="text-xs font-medium text-white/75 mb-1.5">
            {config.header.logoText[lang]}
          </p>
          <h1 className="text-2xl sm:text-3xl font-bold">{pageContent.title}</h1>
          <p className="text-xs sm:text-sm text-white/80 mt-2 max-w-xl mx-auto">
            {pageContent.subtitle}
          </p>
        </div>

        <div className="flex-1 max-w-3xl w-full mx-auto px-6 py-8 space-y-5">
          {pageId === 'help' && (
            <div className={`grid gap-3.5 pb-3 ${isMobile ? 'grid-cols-1' : 'grid-cols-3'}`}>
              <div className="rounded-xl border border-slate-200 bg-slate-50 p-4 space-y-1">
                <MapPin className="w-4 h-4 text-slate-600" />
                <p className="text-xs font-bold text-slate-900">
                  {isBn ? 'ঠিকানা' : 'Location'}
                </p>
                <p className="text-xs text-slate-600">{page.contactAddress}</p>
              </div>
              <div className="rounded-xl border border-slate-200 bg-slate-50 p-4 space-y-1">
                <Mail className="w-4 h-4 text-slate-600" />
                <p className="text-xs font-bold text-slate-900">
                  {isBn ? 'ইমেইল' : 'Email Us'}
                </p>
                <p className="text-xs text-slate-600 break-all">{page.contactEmail}</p>
              </div>
              <div className="rounded-xl border border-slate-200 bg-slate-50 p-4 space-y-1">
                <Phone className="w-4 h-4 text-slate-600" />
                <p className="text-xs font-bold text-slate-900">
                  {isBn ? 'হটলাইন' : 'Phone'}
                </p>
                <p className="text-xs text-slate-600 tabular-nums">{page.contactPhone}</p>
              </div>
            </div>
          )}

          <div className="space-y-4 text-sm text-slate-700 leading-relaxed whitespace-pre-line">
            {paragraphs.map((p, idx) => (
              <p key={idx}>{p}</p>
            ))}
          </div>

          {interactiveStandalone && (
            <div className="pt-4">
              <button
                type="button"
                onClick={() => onSelectPage?.(null)}
                className="text-xs font-semibold underline"
                style={{ color: primary }}
              >
                {isBn ? '← হোম পেজে ফিরে যান' : '← Back to Storefront Home'}
              </button>
            </div>
          )}
        </div>

        {renderFooterSection()}
      </div>
    );
  };

  const browserUrl = `${config.domain.subdomain}.${config.domain.baseDomain}${
    activePageId ? `/${activePageId}` : ''
  }`;

  const frameWidthClass =
    viewport === 'mobile'
      ? 'w-[390px] max-w-full'
      : viewport === 'tablet'
      ? 'w-[768px] max-w-full'
      : 'w-full max-w-[1160px]';

  return (
    <div
      key={refreshKey}
      className={`w-full flex flex-col items-center ${
        interactiveStandalone ? 'min-h-[100dvh] bg-white' : 'h-full overflow-hidden studio-canvas p-3 sm:p-5'
      }`}
    >
      <div
        ref={previewRootRef}
        className={`${
          interactiveStandalone
            ? 'w-full min-h-[100dvh]'
            : `${frameWidthClass} h-full rounded-2xl border border-slate-300/80 shadow-[0_14px_40px_-14px_rgba(15,23,42,0.16)] overflow-hidden`
        } bg-white flex flex-col transition-all duration-200`}
        style={{ fontFamily: fontCss }}
      >
        {/* Browser Chrome Bar (Builder mode only) */}
        {!interactiveStandalone && (
          <div className="h-10 bg-slate-50/95 border-b border-slate-200/90 px-3.5 flex items-center justify-between gap-3 shrink-0">
            <div className="flex items-center gap-1.5 shrink-0" aria-hidden="true">
              <span className="w-2.5 h-2.5 rounded-full bg-rose-400/90" />
              <span className="w-2.5 h-2.5 rounded-full bg-amber-400/90" />
              <span className="w-2.5 h-2.5 rounded-full bg-emerald-400/90" />
            </div>
            <div className="flex-1 max-w-md mx-auto bg-white border border-slate-200/90 rounded-lg px-3 py-1 flex items-center justify-center gap-1.5 text-[11px] font-mono text-slate-600 truncate shadow-[0_1px_2px_rgba(15,23,42,0.03)]">
              <Lock className="w-3 h-3 text-emerald-600 shrink-0" />
              <span className="truncate">{browserUrl}</span>
            </div>
            <div className="flex items-center gap-2 shrink-0">
              {!isMobile && (
                <span className="hidden xl:inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-teal-50 text-teal-700 border border-teal-200/80 text-[10px] font-semibold">
                  <Sparkles className="w-2.5 h-2.5" />
                  <span>{isBn ? 'যেকোনো অংশে ক্লিক করে AI এডিট করুন' : 'Click any element for AI edit'}</span>
                </span>
              )}
              <span className="inline-flex items-center gap-1 text-[11px] font-semibold text-slate-500 whitespace-nowrap">
                <span
                  className={`w-1.5 h-1.5 rounded-full ${
                    config.domain.visible ? 'bg-emerald-500' : 'bg-slate-400'
                  }`}
                />
                <span>{config.domain.visible ? (isBn ? 'লাইভ' : 'Live') : isBn ? 'ড্রাফট' : 'Draft'}</span>
              </span>
            </div>
          </div>
        )}

        {/* Storefront Sticky Header */}
        <header
          onClick={(e) => {
            if (interactiveStandalone) return;
            const el = e.target as HTMLElement;
            if (el.closest('input, button, a, nav')) return;
            onClickHeader?.();
          }}
          className={`${interactiveStandalone ? 'sticky top-0' : 'relative'} bg-white/95 backdrop-blur border-b border-slate-200 px-4 sm:px-6 shrink-0 z-30 ${
            !interactiveStandalone && onClickHeader
              ? 'cursor-pointer hover:bg-slate-50/70 transition-colors'
              : ''
          }`}
        >
          <div className="h-14 flex items-center justify-between gap-2 max-w-7xl mx-auto">
            <div className="flex items-center gap-2 min-w-0">
              <button
                type="button"
                onClick={() => {
                  onSelectPage?.(null);
                  setActiveCategoryId(null);
                  if (!interactiveStandalone) onClickHeader?.();
                  else window.scrollTo({ top: 0, behavior: 'smooth' });
                }}
                className="inline-flex items-center gap-2 whitespace-nowrap shrink-0"
              >
                {config.header.logoImage ? (
                  <img
                    src={config.header.logoImage}
                    alt={config.header.logoText[lang]}
                    className="w-8 h-8 rounded-lg object-cover border border-slate-200 shrink-0"
                  />
                ) : (
                  <span
                    className="w-8 h-8 rounded-lg text-white text-xs font-extrabold inline-flex items-center justify-center shrink-0"
                    style={{ backgroundColor: primary }}
                  >
                    {config.header.logoText[lang].slice(0, 2).toUpperCase()}
                  </span>
                )}
                <span className="text-sm font-bold text-slate-900 truncate max-w-[125px]">
                  {config.header.logoText[lang]}
                </span>
              </button>

              {/* Standard E-Commerce Desktop Navigation (never collides with search in Editor mode) */}
              {!isMobile && !isTablet && (
                <nav
                  aria-label={isBn ? 'প্রধান মেনু' : 'Store navigation'}
                  className="hidden md:flex items-center gap-0.5 ml-1 shrink-0"
                >
                  <button
                    type="button"
                    onClick={() => {
                      onSelectPage?.(null);
                      setActiveCategoryId(null);
                      if (interactiveStandalone) window.scrollTo({ top: 0, behavior: 'smooth' });
                    }}
                    className="px-2 py-1.5 rounded-lg text-xs font-semibold text-slate-700 hover:text-slate-950 hover:bg-slate-100 transition-colors whitespace-nowrap shrink-0"
                  >
                    {isBn ? 'হোম' : 'Home'}
                  </button>
                  {config.sections.categories?.visible && (
                    <button
                      type="button"
                      onClick={() => scrollToSection('categories')}
                      className="px-2 py-1.5 rounded-lg text-xs font-semibold text-slate-700 hover:text-slate-950 hover:bg-slate-100 transition-colors whitespace-nowrap shrink-0"
                    >
                      {isBn ? 'ক্যাটাগরি' : 'Categories'}
                    </button>
                  )}
                  {config.sections.exploreProducts?.visible && (
                    <button
                      type="button"
                      onClick={() => scrollToSection('exploreProducts')}
                      className="px-2 py-1.5 rounded-lg text-xs font-semibold text-slate-700 hover:text-slate-950 hover:bg-slate-100 transition-colors whitespace-nowrap shrink-0"
                    >
                      {isBn ? 'পণ্যসমূহ' : 'Products'}
                    </button>
                  )}
                  {config.sections.specialOffers?.visible && (
                    <button
                      type="button"
                      onClick={() => scrollToSection('specialOffers')}
                      className="px-2 py-1.5 rounded-lg text-xs font-semibold text-slate-700 hover:text-slate-950 hover:bg-slate-100 transition-colors whitespace-nowrap shrink-0"
                    >
                      {isBn ? 'অফার' : 'Offers'}
                    </button>
                  )}
                  <button
                    type="button"
                    onClick={() => (onTrackOrder ? onTrackOrder() : onSelectPage?.('help'))}
                    className="px-2 py-1.5 rounded-lg text-xs font-semibold text-slate-700 hover:text-slate-950 hover:bg-slate-100 transition-colors inline-flex items-center gap-1 whitespace-nowrap shrink-0"
                  >
                    <PackageSearch className="w-3.5 h-3.5 shrink-0" style={{ color: primary }} />
                    <span>{isBn ? 'ট্র্যাক অর্ডার' : 'Track Order'}</span>
                  </button>
                </nav>
              )}
            </div>

            {config.header.showSearch && !isMobile && interactiveStandalone && (
              <div className="flex-1 max-w-[220px] mx-2 hidden lg:block">
                <div className="flex items-center rounded-lg bg-slate-100 border border-slate-200/80 px-2.5 py-1.5">
                  <Search className="w-3.5 h-3.5 text-slate-400 mr-2 shrink-0" />
                  <input
                    type="text"
                    value={searchQuery}
                    onChange={(e) => setSearchQuery(e.target.value)}
                    placeholder={isBn ? 'পণ্য খুঁজুন...' : 'Search products...'}
                    aria-label="Search storefront products"
                    className="flex-1 bg-transparent text-xs text-slate-900 focus:outline-none min-w-0"
                  />
                </div>
              </div>
            )}

            <div className="flex items-center gap-1.5 shrink-0">
              {config.header.showSearch && !isMobile && !interactiveStandalone && (
                <button
                  type="button"
                  aria-label="Toggle product search"
                  onClick={() => setSearchOpen((v) => !v)}
                  className={`w-8 h-8 rounded-lg inline-flex items-center justify-center transition-colors ${
                    searchOpen ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100'
                  }`}
                >
                  <Search className="w-4 h-4" />
                </button>
              )}
              {config.header.showWishlist && (
                <button
                  type="button"
                  aria-label="Storefront wishlist"
                  onClick={() => setMobileTab('wishlist')}
                  className="relative w-8 h-8 rounded-lg inline-flex items-center justify-center text-slate-600 hover:bg-slate-100"
                >
                  <Heart className="w-4 h-4" />
                  {wishlistIds.length > 0 && (
                    <span
                      className="absolute -top-0.5 -right-0.5 min-w-4 h-4 px-1 rounded-full text-[10px] font-bold text-white inline-flex items-center justify-center tabular-nums"
                      style={{ backgroundColor: primary }}
                    >
                      {wishlistIds.length}
                    </span>
                  )}
                </button>
              )}

              {config.header.showCart && (
                <button
                  type="button"
                  aria-label="Open shopping cart"
                  onClick={() => setCartOpen(true)}
                  className={`relative h-8 px-2.5 rounded-lg inline-flex items-center gap-1.5 text-xs font-semibold text-slate-700 bg-slate-100 hover:bg-slate-200/80 transition-all ${
                    cartBump ? 'ring-2 ring-offset-1 scale-105 bg-slate-200' : ''
                  }`}
                  style={cartBump ? { boxShadow: `0 0 0 2px ${primary}` } : undefined}
                >
                  <ShoppingBag className="w-4 h-4" />
                  {!isMobile && <span>{isBn ? 'ব্যাগ' : 'Cart'}</span>}
                  {cartCount > 0 && (
                    <span
                      data-testid="cart-badge-count"
                      className={`min-w-4 h-4 px-1 rounded-full text-[10px] font-bold text-white inline-flex items-center justify-center tabular-nums transition-transform ${
                        cartBump ? 'scale-125' : ''
                      }`}
                      style={{ backgroundColor: primary }}
                    >
                      {cartCount}
                    </span>
                  )}
                </button>
              )}

              {onTrackOrder && (isMobile || isTablet) && (
                <button
                  type="button"
                  aria-label={isBn ? 'অর্ডার ট্র্যাক করুন' : 'Track order'}
                  onClick={onTrackOrder}
                  className="w-8 h-8 rounded-lg bg-slate-100 text-slate-700 inline-flex items-center justify-center hover:bg-slate-200/70"
                >
                  <PackageSearch className="w-4 h-4" />
                </button>
              )}
            </div>
          </div>
          {searchOpen && !interactiveStandalone && !isMobile && (
            <div className="pb-2.5 max-w-7xl mx-auto">
              <div className="flex items-center rounded-lg bg-slate-100 border border-slate-200 px-3 py-1.5 max-w-sm ml-auto">
                <Search className="w-3.5 h-3.5 text-slate-400 mr-2 shrink-0" />
                <input
                  type="text"
                  value={searchQuery}
                  onChange={(e) => setSearchQuery(e.target.value)}
                  placeholder={isBn ? 'পণ্য খুঁজুন...' : 'Search products...'}
                  className="flex-1 bg-transparent text-xs text-slate-900 focus:outline-none min-w-0"
                  autoFocus
                />
                {searchQuery && (
                  <button
                    type="button"
                    onClick={() => setSearchQuery('')}
                    className="text-slate-400 hover:text-slate-700"
                  >
                    <X className="w-3.5 h-3.5" />
                  </button>
                )}
              </div>
            </div>
          )}
        </header>

        {/* Scrollable Storefront Body */}
        <div
          data-storefront-scroll
          className={`relative flex-1 bg-white ${
            interactiveStandalone ? '' : 'overflow-y-auto builder-scroll'
          }`}
        >
          {addedToast && (
            <div className="sticky top-2 z-30 flex justify-center pointer-events-none px-4">
              <div className="bg-slate-900 text-white text-xs font-semibold px-3.5 py-2 rounded-lg shadow-md inline-flex items-center gap-1.5">
                <Check className="w-3.5 h-3.5 text-emerald-400" />
                <span>
                  {isBn ? `কার্টে যোগ হয়েছে: ${addedToast}` : `Added to cart: ${addedToast}`}
                </span>
              </div>
            </div>
          )}

          {activePageId ? (
            renderEssentialPage(activePageId)
          ) : activeCategoryId ? (
            (() => {
              const activeCat = config.categories.find((c) => c.id === activeCategoryId);
              const catItemsRaw = config.products.filter((p) => {
                const matchCat = activeCategoryId === 'all' || p.categoryId === activeCategoryId;
                const q = searchQuery.trim().toLowerCase();
                const matchQ = !q || p.name.en.toLowerCase().includes(q) || p.name.bn.toLowerCase().includes(q);
                return matchCat && matchQ;
              });
              const catItems = [...catItemsRaw].sort((a, b) =>
                categorySort === 'price-asc'
                  ? a.price - b.price
                  : categorySort === 'price-desc'
                  ? b.price - a.price
                  : 0
              );
              return (
                <div data-testid="category-page-view" className="min-h-[70vh] flex flex-col">
                  <div className="bg-slate-50 border-b border-slate-200/80 px-4 sm:px-6 py-5">
                    <div className="max-w-7xl mx-auto space-y-3">
                      <div className="flex items-center justify-between gap-3 flex-wrap">
                        <button
                          type="button"
                          onClick={() => setActiveCategoryId(null)}
                          className="inline-flex items-center gap-1.5 text-xs font-semibold text-slate-600 hover:text-slate-950 transition-colors"
                        >
                          <ArrowLeft className="w-3.5 h-3.5" />
                          <span>{isBn ? 'হোম পেজে ফিরে যান' : 'Back to Home'}</span>
                        </button>
                        <div className="flex items-center gap-2">
                          <label htmlFor="sf-cat-sort" className="text-[11px] font-semibold text-slate-500">
                            {isBn ? 'সাজান:' : 'Sort:'}
                          </label>
                          <select
                            id="sf-cat-sort"
                            value={categorySort}
                            onChange={(e) => setCategorySort(e.target.value as 'default' | 'price-asc' | 'price-desc')}
                            className="rounded-lg border border-slate-300 bg-white px-2.5 py-1 text-xs font-semibold text-slate-800 outline-none"
                          >
                            <option value="default">{isBn ? 'ডিফল্ট' : 'Featured'}</option>
                            <option value="price-asc">{isBn ? 'দাম: কম থেকে বেশি' : 'Price: Low to High'}</option>
                            <option value="price-desc">{isBn ? 'দাম: বেশি থেকে কম' : 'Price: High to Low'}</option>
                          </select>
                        </div>
                      </div>

                      <div className="flex items-center gap-3.5">
                        {activeCat?.image && (
                          <img
                            src={activeCat.image}
                            alt={activeCat.name[lang]}
                            className="w-12 h-12 rounded-xl object-cover border border-slate-200 shrink-0"
                          />
                        )}
                        <div>
                          <h1 className="text-xl sm:text-2xl font-extrabold text-slate-900">
                            {activeCat ? activeCat.name[lang] : isBn ? 'সকল পণ্য' : 'All Products'}
                          </h1>
                          <p className="text-xs text-slate-500 mt-0.5 tabular-nums">
                            {catItems.length} {isBn ? 'টি পণ্য পাওয়া গেছে' : 'products available'}
                          </p>
                        </div>
                      </div>

                      <div className="flex items-center gap-1.5 overflow-x-auto pb-1">
                        <button
                          type="button"
                          onClick={() => setActiveCategoryId('all')}
                          className={`px-3 py-1.5 rounded-full text-xs font-semibold whitespace-nowrap border transition-colors ${
                            activeCategoryId === 'all'
                              ? 'text-white border-transparent'
                              : 'bg-white border-slate-200 text-slate-700 hover:border-slate-400'
                          }`}
                          style={activeCategoryId === 'all' ? { backgroundColor: primary } : undefined}
                        >
                          {isBn ? `সকল (${config.products.length})` : `All (${config.products.length})`}
                        </button>
                        {config.categories.map((cat) => (
                          <button
                            key={cat.id}
                            type="button"
                            onClick={() => setActiveCategoryId(cat.id)}
                            className={`px-3 py-1.5 rounded-full text-xs font-semibold whitespace-nowrap border transition-colors ${
                              activeCategoryId === cat.id
                                ? 'text-white border-transparent'
                                : 'bg-white border-slate-200 text-slate-700 hover:border-slate-400'
                            }`}
                            style={activeCategoryId === cat.id ? { backgroundColor: primary } : undefined}
                          >
                            {cat.name[lang]} ({cat.itemCount})
                          </button>
                        ))}
                      </div>
                    </div>
                  </div>

                  <div className="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 py-6">
                    {catItems.length === 0 ? (
                      <div className="rounded-2xl border border-dashed border-slate-200 bg-slate-50 p-10 text-center space-y-2">
                        <p className="text-sm font-semibold text-slate-700">
                          {isBn ? 'এই ক্যাটাগরিতে এখনো কোনো পণ্য নেই।' : 'No products found in this category.'}
                        </p>
                        <button
                          type="button"
                          onClick={() => setActiveCategoryId('all')}
                          className="text-xs font-bold underline"
                          style={{ color: primary }}
                        >
                          {isBn ? 'সব পণ্য দেখুন' : 'View all products'}
                        </button>
                      </div>
                    ) : (
                      <div
                        className={`grid gap-4 ${
                          isMobile ? 'grid-cols-1' : isTablet ? 'grid-cols-2' : 'grid-cols-4'
                        }`}
                      >
                        {catItems.map(renderProductCard)}
                      </div>
                    )}
                  </div>

                  {renderFooterSection()}
                </div>
              );
            })()
          ) : (
            <div>
              {config.sectionOrder.map((sectionId) => renderSectionById(sectionId))}
            </div>
          )}

          {/* Storefront Cart Slide-over */}
          {cartOpen && (
            <div className="fixed inset-0 z-50 bg-slate-950/35 flex justify-end">
              <div className="w-full max-w-sm bg-white h-full shadow-2xl flex flex-col">
                <div className="px-5 py-4 border-b border-slate-200 flex items-center justify-between">
                  <h2 className="text-sm font-bold text-slate-900">
                    {isBn ? 'আপনার শপিং ব্যাগ' : 'Shopping Cart'} ({cartCount})
                  </h2>
                  <button
                    type="button"
                    aria-label="Close cart"
                    onClick={() => setCartOpen(false)}
                    className="w-7 h-7 rounded-lg inline-flex items-center justify-center text-slate-500 hover:bg-slate-100"
                  >
                    <X className="w-4 h-4" />
                  </button>
                </div>

                <div className="flex-1 overflow-y-auto p-5 space-y-3">
                  {cart.length === 0 ? (
                    <p className="text-xs text-slate-500 text-center py-12">
                      {isBn
                        ? 'আপনার ব্যাগ খালি। যেকোনো পণ্যে "যোগ করুন" চাপুন।'
                        : 'Your cart is empty. Click Add on any product card to start ordering.'}
                    </p>
                  ) : (
                    cart.map((entry) => (
                      <div
                        key={entry.key}
                        className="flex items-center gap-3 p-2.5 rounded-xl border border-slate-200"
                      >
                        <img
                          src={entry.product.image}
                          alt={entry.product.name[lang]}
                          referrerPolicy="no-referrer"
                          className="w-12 h-12 rounded-lg object-cover shrink-0"
                        />
                        <div className="flex-1 min-w-0">
                          <p className="text-xs font-semibold text-slate-900 truncate">
                            {entry.product.name[lang]}
                          </p>
                          {(entry.size || entry.color) && (
                            <p className="text-[11px] text-slate-500">
                              {[entry.size, entry.color].filter(Boolean).join(' · ')}
                            </p>
                          )}
                          <p className="text-xs font-bold text-slate-900 mt-0.5 tabular-nums">
                            {formatTaka(entry.product.price * entry.qty)}
                          </p>
                        </div>
                        <div className="flex items-center gap-1">
                          <button
                            type="button"
                            aria-label="Decrease quantity"
                            onClick={() => updateCartQty(entry.key, -1)}
                            className="w-6 h-6 rounded border border-slate-200 inline-flex items-center justify-center text-slate-600 hover:bg-slate-50"
                          >
                            <Minus className="w-3 h-3" />
                          </button>
                          <span className="w-5 text-center text-xs font-semibold tabular-nums">
                            {entry.qty}
                          </span>
                          <button
                            type="button"
                            aria-label="Increase quantity"
                            onClick={() => updateCartQty(entry.key, 1)}
                            className="w-6 h-6 rounded border border-slate-200 inline-flex items-center justify-center text-slate-600 hover:bg-slate-50"
                          >
                            <Plus className="w-3 h-3" />
                          </button>
                        </div>
                      </div>
                    ))
                  )}
                </div>

                {cart.length > 0 && (
                  <div className="p-5 border-t border-slate-200 space-y-3">
                    <div className="flex items-center justify-between text-sm font-bold text-slate-900 tabular-nums">
                      <span>{isBn ? 'মোট' : 'Subtotal'}</span>
                      <span>{formatTaka(cartSubtotal)}</span>
                    </div>
                    <button
                      type="button"
                      onClick={() => {
                        setCartOpen(false);
                        if (onCheckoutCart) {
                          onCheckoutCart(cart);
                        } else {
                          setPreviewCheckoutOpen(true);
                        }
                      }}
                      className="w-full py-2.5 rounded-xl text-xs font-bold text-white transition-opacity hover:opacity-95"
                      style={{ backgroundColor: primary }}
                    >
                      {isBn ? 'চেকআউট করুন (ক্যাশ অন ডেলিভারি)' : 'Proceed to Checkout (COD)'}
                    </button>
                  </div>
                )}
              </div>
            </div>
          )}

          {/* Builder / Visit Preview Checkout Form (no fake demo confirmation) */}
          {previewCheckoutOpen && cart.length > 0 && (
            <LiveCheckout
              initialLines={cart}
              ctx={PREVIEW_CHECKOUT_CTX}
              lang={lang}
              primary={primary}
              previewMode
              onClose={() => setPreviewCheckoutOpen(false)}
            />
          )}
        </div>

        {/* Mobile Bottom Navigation Bar */}
        {isMobile && (
          <nav
            aria-label="Mobile storefront navigation"
            className={`${interactiveStandalone ? 'sticky bottom-0 z-30' : ''} h-14 bg-white border-t border-slate-200 px-2 grid grid-cols-4 items-center shrink-0`}
          >
            {(
              [
                { id: 'home', label: isBn ? 'হোম' : 'Home', icon: Home },
                { id: 'categories', label: isBn ? 'ক্যাটাগরি' : 'Categories', icon: LayoutGrid },
                { id: 'wishlist', label: isBn ? 'ট্র্যাক' : 'Track', icon: PackageSearch },
                { id: 'profile', label: isBn ? 'ব্যাগ' : 'Cart', icon: ShoppingBag },
              ] as const
            ).map((tab) => {
              const Icon = tab.icon;
              const active = mobileTab === tab.id;
              return (
                <button
                  key={tab.id}
                  type="button"
                  onClick={() => {
                    setMobileTab(tab.id);
                    if (tab.id === 'home') {
                      onSelectPage?.(null);
                      if (interactiveStandalone) window.scrollTo({ top: 0, behavior: 'smooth' });
                    } else if (tab.id === 'categories') {
                      scrollToSection('categories');
                    } else if (tab.id === 'wishlist') {
                      if (onTrackOrder) onTrackOrder();
                      else onSelectPage?.('help');
                    } else if (tab.id === 'profile') {
                      setCartOpen(true);
                    }
                  }}
                  className="flex flex-col items-center justify-center gap-0.5 py-1 text-[10px] font-semibold transition-colors"
                  style={{ color: active ? primary : '#64748B' }}
                >
                  <Icon className="w-4 h-4" />
                  <span>{tab.label}</span>
                </button>
              );
            })}
          </nav>
        )}
      </div>
    </div>
  );
}
