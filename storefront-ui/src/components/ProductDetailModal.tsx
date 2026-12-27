import { useEffect, useState } from 'react';
import { ExternalLink, ShoppingBag, X } from 'lucide-react';
import type { Language, ProductItem } from '../types/store';

interface Props {
  product: ProductItem;
  lang: Language;
  primary: string;
  onClose: () => void;
  onAddToCart: (product: ProductItem, variantId?: number, size?: string) => void;
  onBuyNow: (product: ProductItem, variantId?: number, size?: string) => void;
}

const fmt = (n: number) => `৳${Math.round(n).toLocaleString('en-US')}`;

export function ProductDetailModal({
  product,
  lang,
  primary,
  onClose,
  onAddToCart,
  onBuyNow,
}: Props) {
  const isBn = lang === 'bn';
  const images = (product.gallery && product.gallery.length > 0 ? product.gallery : [product.image]).filter(Boolean);
  const [activeImg, setActiveImg] = useState(images[0] || product.image);
  const variants = product.variants ?? [];
  const [selectedVid, setSelectedVid] = useState<number | undefined>(
    () => variants.find((v) => v.available)?.id
  );

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => e.key === 'Escape' && onClose();
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [onClose]);

  const activeVariant = variants.find((v) => v.id === selectedVid);
  const displayPrice = activeVariant && activeVariant.price > 0 ? activeVariant.price : product.price;
  const soldOut =
    product.inStock === false || (variants.length > 0 && (!activeVariant || !activeVariant.available));

  return (
    <div
      className="fixed inset-0 z-[95] bg-slate-950/50 flex items-end sm:items-center justify-center p-0 sm:p-4"
      role="dialog"
      aria-modal="true"
      onClick={onClose}
    >
      <div
        onClick={(e) => e.stopPropagation()}
        className="w-full sm:max-w-2xl bg-white rounded-t-2xl sm:rounded-2xl max-h-[92vh] overflow-y-auto shadow-2xl"
      >
        <div className="px-5 py-3.5 border-b border-slate-200 flex items-center justify-between sticky top-0 bg-white z-10">
          <h2 className="text-sm font-bold text-slate-900 truncate pr-4">{product.name[lang]}</h2>
          <div className="flex items-center gap-1.5 shrink-0">
            <a
              href={`/p/${product.id}`}
              className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg text-[11px] font-semibold text-slate-600 hover:bg-slate-100"
            >
              <ExternalLink className="w-3.5 h-3.5" />
              <span>{isBn ? 'লিংক' : 'Page'}</span>
            </a>
            <button
              type="button"
              onClick={onClose}
              aria-label="Close"
              className="w-7 h-7 rounded-lg inline-flex items-center justify-center text-slate-500 hover:bg-slate-100"
            >
              <X className="w-4 h-4" />
            </button>
          </div>
        </div>

        <div className="p-5 grid grid-cols-1 sm:grid-cols-2 gap-5">
          <div className="space-y-2.5">
            <div className="aspect-square rounded-xl overflow-hidden bg-slate-100 border border-slate-200">
              <img src={activeImg} alt={product.name[lang]} className="w-full h-full object-cover" />
            </div>
            {images.length > 1 && (
              <div className="flex items-center gap-2 overflow-x-auto pb-1">
                {images.map((src, i) => (
                  <button
                    key={src + i}
                    type="button"
                    onClick={() => setActiveImg(src)}
                    className={`w-14 h-14 rounded-lg overflow-hidden border-2 shrink-0 ${
                      activeImg === src ? 'border-slate-900' : 'border-slate-200'
                    }`}
                  >
                    <img src={src} alt="" className="w-full h-full object-cover" />
                  </button>
                ))}
              </div>
            )}
          </div>

          <div className="flex flex-col justify-between space-y-4">
            <div className="space-y-3">
              <div className="flex items-baseline gap-2 tabular-nums">
                <span className="text-2xl font-extrabold text-slate-900">{fmt(displayPrice)}</span>
                {product.originalPrice && (
                  <span className="text-sm text-slate-400 line-through">
                    {fmt(product.originalPrice)}
                  </span>
                )}
                {product.discountPercent && (
                  <span
                    className="px-2 py-0.5 rounded-md text-[11px] font-bold text-white"
                    style={{ backgroundColor: primary }}
                  >
                    -{product.discountPercent}%
                  </span>
                )}
              </div>

              <span
                className={`inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-semibold ${
                  soldOut ? 'bg-rose-50 text-rose-700' : 'bg-emerald-50 text-emerald-700'
                }`}
              >
                {soldOut ? (isBn ? 'স্টক শেষ' : 'Out of stock') : isBn ? 'স্টকে আছে' : 'In stock'}
              </span>

              {variants.length > 0 && (
                <div className="space-y-1.5 pt-1">
                  <p className="text-xs font-semibold text-slate-700">
                    {isBn ? 'ভ্যারিয়েন্ট বাছাই করুন' : 'Choose variant'}
                  </p>
                  <div className="flex flex-wrap gap-1.5">
                    {variants.map((v) => {
                      const active = selectedVid === v.id;
                      return (
                        <button
                          key={v.id}
                          type="button"
                          disabled={!v.available}
                          onClick={() => setSelectedVid(v.id)}
                          className={`px-3 py-1.5 rounded-lg text-xs font-semibold border transition-colors ${
                            !v.available
                              ? 'border-slate-200 bg-slate-100 text-slate-400 line-through cursor-not-allowed'
                              : active
                              ? 'border-slate-900 bg-slate-900 text-white'
                              : 'border-slate-200 bg-white text-slate-700 hover:border-slate-400'
                          }`}
                        >
                          {v.name}
                        </button>
                      );
                    })}
                  </div>
                </div>
              )}

              {product.description && (
                <p className="text-xs text-slate-600 leading-relaxed whitespace-pre-line pt-1">
                  {product.description}
                </p>
              )}
            </div>

            <div className="grid grid-cols-2 gap-2.5 pt-2">
              <button
                type="button"
                disabled={soldOut}
                onClick={() => {
                  onAddToCart(product, activeVariant?.id, activeVariant?.name);
                  onClose();
                }}
                className="py-2.5 px-3 rounded-xl text-xs font-bold border border-slate-300 text-slate-900 hover:bg-slate-50 inline-flex items-center justify-center gap-1.5 disabled:opacity-50"
              >
                <ShoppingBag className="w-3.5 h-3.5" />
                <span>{isBn ? 'ব্যাগে যোগ করুন' : 'Add to Cart'}</span>
              </button>
              <button
                type="button"
                disabled={soldOut}
                onClick={() => {
                  onBuyNow(product, activeVariant?.id, activeVariant?.name);
                  onClose();
                }}
                className="py-2.5 px-3 rounded-xl text-xs font-bold text-white disabled:opacity-50"
                style={{ backgroundColor: primary }}
              >
                {isBn ? 'এখনই অর্ডার করুন' : 'Order Now (COD)'}
              </button>
            </div>
          </div>
        </div>
      </div>
    </div>
  );
}
