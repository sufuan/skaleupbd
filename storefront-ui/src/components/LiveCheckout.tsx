import { useEffect, useMemo, useState } from 'react';
import { X } from 'lucide-react';
import type { Language, ProductItem } from '../types/store';

export interface CheckoutContext {
  csrf: string;
  idem: string;
  pageId: number | null;
  districts: string[];
  deliveryInside: number;
  deliveryOutside: number;
}

interface Props {
  product: ProductItem;
  ctx: CheckoutContext;
  lang: Language;
  primary: string;
  onClose: () => void;
}

const fmt = (n: number) => `৳${Math.round(n).toLocaleString('en-US')}`;

type Tracker = {
  sfEventId?: () => string;
  sfTrack?: (ev: string, params?: Record<string, unknown>, eventID?: string) => void;
};
const tracker = (): Tracker => window as unknown as Tracker;
const newEventId = () =>
  tracker().sfEventId?.() ?? `sf.${Date.now()}.${Math.random().toString(36).slice(2, 12)}`;

const BN_DIGITS = '০১২৩৪৫৬৭৮৯';
const toEnDigits = (s: string) => s.replace(/[০-৯]/g, (d) => String(BN_DIGITS.indexOf(d)));

function utm(name: string): string {
  try {
    return new URLSearchParams(window.location.search).get(name) || '';
  } catch {
    return '';
  }
}

/**
 * Real Cash-on-Delivery checkout. It is a plain HTML form posting to the
 * existing /order endpoint, so price, stock, variant, points, honeypot,
 * rate-limit, idempotency and tracking rules stay exactly as before: the
 * server recomputes everything and this form only collects the details.
 */
export function LiveCheckout({ product, ctx, lang, primary, onClose }: Props) {
  const isBn = lang === 'bn';
  const variants = product.variants ?? [];
  const firstAvailable = variants.find((v) => v.available)?.id ?? '';
  const [variantId, setVariantId] = useState<string>(String(firstAvailable));
  const [qty, setQty] = useState(1);
  const [district, setDistrict] = useState('');
  const [busy, setBusy] = useState(false);
  const [icId] = useState(newEventId);
  const [peId] = useState(newEventId);

  // Pixel/GA4: the product was added for ordering (browser event; the
  // server-side InitiateCheckout/Purchase share ids with the browser below).
  useEffect(() => {
    tracker().sfTrack?.('AddToCart', {
      currency: 'BDT',
      value: product.price,
      content_ids: [String(product.id)],
      content_type: 'product',
    });
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => e.key === 'Escape' && onClose();
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [onClose]);

  const unit = useMemo(() => {
    const v = variants.find((x) => String(x.id) === variantId);
    return v && v.price > 0 ? v.price : product.price;
  }, [variants, variantId, product.price]);

  const delivery = district
    ? district === 'Dhaka' || district === 'ঢাকা'
      ? ctx.deliveryInside
      : ctx.deliveryOutside
    : 0;
  const soldOut = product.inStock === false;
  const label = 'block text-xs font-semibold text-slate-700 mb-1';
  const input =
    'w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900 outline-none focus:border-slate-900';

  return (
    <div
      className="fixed inset-0 z-[100] bg-slate-950/50 flex items-end sm:items-center justify-center p-0 sm:p-4"
      role="dialog"
      aria-modal="true"
      onClick={onClose}
    >
      <form
        method="POST"
        action="/order"
        onSubmit={(e) => {
          const form = e.currentTarget;
          const phone = form.elements.namedItem('customer_phone') as HTMLInputElement | null;
          if (phone) phone.value = toEnDigits(phone.value).replace(/[\s-]/g, '');
          tracker().sfTrack?.(
            'InitiateCheckout',
            {
              currency: 'BDT',
              value: unit * qty,
              content_ids: [String(product.id)],
              content_type: 'product',
            },
            icId
          );
          setBusy(true);
        }}
        onClick={(e) => e.stopPropagation()}
        className="w-full sm:max-w-md bg-white rounded-t-2xl sm:rounded-2xl max-h-[92vh] overflow-y-auto shadow-2xl"
      >
        <input type="hidden" name="_token" value={ctx.csrf} />
        <input type="hidden" name="idem" value={ctx.idem} />
        <input type="hidden" name="product_id" value={product.id} />
        {ctx.pageId ? <input type="hidden" name="page_id" value={ctx.pageId} /> : null}
        <input type="hidden" name="utm_source" value={utm('utm_source')} />
        <input type="hidden" name="utm_medium" value={utm('utm_medium')} />
        <input type="hidden" name="utm_campaign" value={utm('utm_campaign')} />
        <input type="hidden" name="fbclid" value={utm('fbclid')} />
        <input type="hidden" name="ic_event_id" value={icId} />
        <input type="hidden" name="purchase_event_id" value={peId} />
        {/* Honeypot: real customers never see or fill this. */}
        <input
          type="text"
          name="website"
          tabIndex={-1}
          autoComplete="off"
          aria-hidden="true"
          className="absolute -left-[9999px] h-0 w-0 opacity-0"
        />

        <div className="px-5 py-4 border-b border-slate-200 flex items-center justify-between">
          <h2 className="text-sm font-bold text-slate-900">
            {isBn ? 'ক্যাশ অন ডেলিভারি অর্ডার' : 'Cash on delivery order'}
          </h2>
          <button type="button" onClick={onClose} aria-label="Close" className="w-7 h-7 rounded-lg inline-flex items-center justify-center text-slate-500 hover:bg-slate-100">
            <X className="w-4 h-4" />
          </button>
        </div>

        <div className="p-5 space-y-4">
          <div className="flex items-center gap-3 rounded-xl border border-slate-200 p-2.5">
            {product.image ? (
              <img src={product.image} alt="" className="w-14 h-14 rounded-lg object-cover shrink-0" />
            ) : null}
            <div className="min-w-0 flex-1">
              <p className="text-sm font-semibold text-slate-900 truncate">{product.name[lang]}</p>
              <p className="text-sm font-bold tabular-nums" style={{ color: primary }}>
                {fmt(unit)}
              </p>
            </div>
          </div>

          {soldOut && (
            <p className="rounded-lg bg-red-50 text-red-700 text-xs font-semibold px-3 py-2">
              {isBn ? 'এই পণ্যটি এখন স্টকে নেই।' : 'This product is out of stock.'}
            </p>
          )}

          {variants.length > 0 && (
            <div>
              <label className={label} htmlFor="sf-variant">
                {isBn ? 'সাইজ / ভ্যারিয়েন্ট' : 'Size / variant'}
              </label>
              <select
                id="sf-variant"
                name="variant_id"
                required
                value={variantId}
                onChange={(e) => setVariantId(e.target.value)}
                className={input}
              >
                {variants.map((v) => (
                  <option key={v.id} value={v.id} disabled={!v.available}>
                    {v.name}
                    {v.available ? '' : isBn ? ' (স্টক শেষ)' : ' (sold out)'}
                  </option>
                ))}
              </select>
            </div>
          )}

          <div>
            <label className={label} htmlFor="sf-qty">
              {isBn ? 'পরিমাণ' : 'Quantity'}
            </label>
            <input
              id="sf-qty"
              name="qty"
              type="number"
              min={1}
              max={20}
              value={qty}
              onChange={(e) => setQty(Math.min(20, Math.max(1, Number(e.target.value) || 1)))}
              className={input}
            />
          </div>

          <div>
            <label className={label} htmlFor="sf-name">
              {isBn ? 'আপনার নাম' : 'Your name'}
            </label>
            <input id="sf-name" name="customer_name" required maxLength={120} autoComplete="name" className={input} />
          </div>
          <div>
            <label className={label} htmlFor="sf-phone">
              {isBn ? 'মোবাইল নম্বর' : 'Mobile number'}
            </label>
            <input
              id="sf-phone"
              name="customer_phone"
              type="tel"
              inputMode="tel"
              required
              maxLength={20}
              placeholder="01XXXXXXXXX"
              autoComplete="tel"
              className={input}
            />
          </div>
          <div>
            <label className={label} htmlFor="sf-district">
              {isBn ? 'জেলা' : 'District'}
            </label>
            <select
              id="sf-district"
              name="district"
              required
              value={district}
              onChange={(e) => setDistrict(e.target.value)}
              className={input}
            >
              <option value="">{isBn ? 'জেলা বাছাই করুন' : 'Select district'}</option>
              {ctx.districts.map((d) => (
                <option key={d} value={d}>
                  {d}
                </option>
              ))}
            </select>
          </div>
          <div>
            <label className={label} htmlFor="sf-address">
              {isBn ? 'সম্পূর্ণ ঠিকানা' : 'Full address'}
            </label>
            <textarea
              id="sf-address"
              name="customer_address"
              required
              minLength={5}
              maxLength={500}
              rows={2}
              autoComplete="street-address"
              className={input}
            />
          </div>

          <div className="rounded-xl bg-slate-50 p-3 text-xs space-y-1 tabular-nums">
            <div className="flex justify-between text-slate-600">
              <span>{isBn ? 'পণ্যের দাম' : 'Items'}</span>
              <span>{fmt(unit * qty)}</span>
            </div>
            <div className="flex justify-between text-slate-600">
              <span>{isBn ? 'ডেলিভারি চার্জ' : 'Delivery'}</span>
              <span>{district ? fmt(delivery) : isBn ? 'জেলা অনুযায়ী' : 'by district'}</span>
            </div>
            <div className="flex justify-between font-bold text-slate-900 text-sm pt-1 border-t border-slate-200">
              <span>{isBn ? 'মোট (ক্যাশ অন ডেলিভারি)' : 'Total (pay on delivery)'}</span>
              <span>{fmt(unit * qty + delivery)}</span>
            </div>
          </div>

          <button
            type="submit"
            disabled={busy || soldOut}
            className="w-full py-3 rounded-xl text-sm font-bold text-white disabled:opacity-60"
            style={{ backgroundColor: primary }}
          >
            {busy ? (isBn ? 'অর্ডার হচ্ছে…' : 'Placing order…') : isBn ? 'অর্ডার কনফার্ম করুন' : 'Confirm order'}
          </button>
        </div>
      </form>
    </div>
  );
}
