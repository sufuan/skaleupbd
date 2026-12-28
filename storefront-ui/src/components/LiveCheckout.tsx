import { useEffect, useMemo, useState } from 'react';
import { CheckCircle2, Info, Minus, PackageSearch, Plus, ShieldCheck, Trash2, UserCheck, UserRound, X } from 'lucide-react';
import type { Language, ProductItem } from '../types/store';

export interface CheckoutContext {
  csrf: string;
  idem: string;
  pageId: number | null;
  districts: string[];
  deliveryInside: number;
  deliveryOutside: number;
  phone?: string;
  whatsapp?: string;
}

export interface CheckoutLine {
  key: string;
  product: ProductItem;
  variantId?: number;
  size?: string;
  color?: string;
  qty: number;
}

interface Props {
  initialLines: CheckoutLine[];
  ctx: CheckoutContext;
  lang: Language;
  primary: string;
  onClose: () => void;
  onTrackOrder?: () => void;
  previewMode?: boolean;
}

interface SavedShopperProfile {
  name: string;
  phone: string;
  district: string;
  address: string;
}

const SHOPPER_PROFILE_KEY = 'scalenow_shopper_profile_v1';
const POPULAR_DISTRICTS = ['Dhaka', 'Chattogram', 'Sylhet', 'Gazipur', 'Narayanganj'];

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

function normalizeBdPhone(raw: string): string {
  const digits = toEnDigits(raw).replace(/\D+/g, '');
  if (digits.startsWith('8801') && digits.length === 13) return digits.slice(2);
  if (digits.startsWith('01') && digits.length === 11) return digits;
  return digits;
}

function isValidBdPhone(raw: string): boolean {
  return /^01[3-9]\d{8}$/.test(normalizeBdPhone(raw));
}

function readSavedProfile(): SavedShopperProfile | null {
  try {
    const raw = window.localStorage.getItem(SHOPPER_PROFILE_KEY);
    if (!raw) return null;
    const p = JSON.parse(raw) as Partial<SavedShopperProfile>;
    if (!p || (!p.name && !p.phone && !p.address)) return null;
    return {
      name: String(p.name || ''),
      phone: String(p.phone || ''),
      district: String(p.district || ''),
      address: String(p.address || ''),
    };
  } catch {
    return null;
  }
}

function utm(name: string): string {
  try {
    return new URLSearchParams(window.location.search).get(name) || '';
  } catch {
    return '';
  }
}

/**
 * Production multi-item Cash-on-Delivery checkout.
 * Supports Guest Checkout (default) & Returning Customer quick-fill,
 * full Order fields (name, BD phone, 64 districts, full address, delivery note),
 * and posts items[i][product_id|variant_id|qty] directly to /order so DB price,
 * stock, variant/combo checks, points, honeypot, rate limits, idempotency lock,
 * and Pixel/CAPI dedupe remain 100% server-authoritative.
 */
export function LiveCheckout({
  initialLines,
  ctx,
  lang,
  primary,
  onClose,
  onTrackOrder,
  previewMode = false,
}: Props) {
  const isBn = lang === 'bn';
  const [savedProfile] = useState<SavedShopperProfile | null>(() => readSavedProfile());
  const [checkoutMode, setCheckoutMode] = useState<'guest' | 'returning'>(() =>
    savedProfile ? 'returning' : 'guest'
  );
  const [lines, setLines] = useState<CheckoutLine[]>(() =>
    initialLines.map((l) => {
      const variants = l.product.variants ?? [];
      let variantId = l.variantId;
      if (!variantId && variants.length > 0) {
        const matched = l.size ? variants.find((v) => v.name === l.size && v.available) : undefined;
        variantId = matched?.id ?? variants.find((v) => v.available)?.id;
      }
      return { ...l, variantId };
    })
  );
  const [customerName, setCustomerName] = useState(() => (savedProfile ? savedProfile.name : ''));
  const [customerPhone, setCustomerPhone] = useState(() => (savedProfile ? savedProfile.phone : ''));
  const [district, setDistrict] = useState(() => (savedProfile ? savedProfile.district : ''));
  const [customerAddress, setCustomerAddress] = useState(() =>
    savedProfile ? savedProfile.address : ''
  );
  const [deliveryNote, setDeliveryNote] = useState('');
  const [rememberDetails, setRememberDetails] = useState(true);
  const [districtQuery, setDistrictQuery] = useState('');
  const [formError, setFormError] = useState('');
  const [busy, setBusy] = useState(false);
  const [icId] = useState(newEventId);
  const [peId] = useState(newEventId);

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => e.key === 'Escape' && onClose();
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [onClose]);

  const switchMode = (mode: 'guest' | 'returning') => {
    setCheckoutMode(mode);
    setFormError('');
    if (mode === 'returning' && savedProfile) {
      setCustomerName(savedProfile.name);
      setCustomerPhone(savedProfile.phone);
      setDistrict(savedProfile.district);
      setCustomerAddress(savedProfile.address);
    }
  };

  const filteredDistricts = useMemo(() => {
    const q = districtQuery.trim().toLowerCase();
    if (!q) return ctx.districts;
    return ctx.districts.filter((d) => d.toLowerCase().includes(q));
  }, [ctx.districts, districtQuery]);

  const lineUnit = (l: CheckoutLine) => {
    const v = (l.product.variants ?? []).find((x) => x.id === l.variantId);
    return v && v.price > 0 ? v.price : l.product.price;
  };

  const subtotal = useMemo(
    () => lines.reduce((sum, l) => sum + lineUnit(l) * l.qty, 0),
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [lines]
  );

  const delivery = district
    ? district === 'Dhaka' || district === 'ঢাকা'
      ? ctx.deliveryInside
      : ctx.deliveryOutside
    : 0;

  const hasSoldOut = lines.some((l) => {
    if (l.product.inStock === false) return true;
    const variants = l.product.variants ?? [];
    if (variants.length > 0) {
      const v = variants.find((x) => x.id === l.variantId);
      return !v || !v.available;
    }
    return false;
  });

  const updateQty = (idx: number, delta: number) => {
    setLines((prev) =>
      prev.map((l, i) =>
        i === idx ? { ...l, qty: Math.min(20, Math.max(1, l.qty + delta)) } : l
      )
    );
  };

  const removeLine = (idx: number) => {
    setLines((prev) => prev.filter((_, i) => i !== idx));
  };

  const setVariant = (idx: number, vid: number) => {
    setLines((prev) => prev.map((l, i) => (i === idx ? { ...l, variantId: vid } : l)));
  };

  const label = 'block text-xs font-semibold text-slate-700 mb-1';
  const input =
    'w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900 outline-none focus:border-slate-900 bg-white';

  return (
    <div
      className="fixed inset-0 z-[100] bg-slate-950/55 flex items-end sm:items-center justify-center p-0 sm:p-4"
      role="dialog"
      aria-modal="true"
      aria-label={isBn ? 'ক্যাশ অন ডেলিভারি চেকআউট' : 'Cash on Delivery Checkout'}
      onClick={onClose}
    >
      <form
        method="POST"
        action={previewMode ? undefined : '/order'}
        onSubmit={(e) => {
          if (previewMode) {
            e.preventDefault();
            setFormError(
              isBn
                ? 'এটি বিল্ডার প্রিভিউ। স্টোর পাবলিশ করার পর লাইভ ওয়েবসাইট থেকে এখান দিয়েই আসল অর্ডার আপনার ড্যাশবোর্ডে যাবে।'
                : 'Builder preview mode: publish your store to accept real customer orders straight into your Scalenow Bd dashboard.'
            );
            return;
          }
          if (lines.length === 0 || hasSoldOut) {
            e.preventDefault();
            return;
          }
          const normalizedPhone = normalizeBdPhone(customerPhone);
          if (!isValidBdPhone(normalizedPhone)) {
            e.preventDefault();
            setFormError(
              isBn
                ? 'অনুগ্রহ করে সঠিক ১১ ডিজিটের বাংলাদেশি মোবাইল নম্বর দিন (যেমন: 01712345678)।'
                : 'Please enter a valid 11-digit BD mobile number (e.g. 01712345678).'
            );
            return;
          }
          if (customerAddress.trim().length < 5) {
            e.preventDefault();
            setFormError(
              isBn
                ? 'অনুগ্রহ করে বাসা, রোড ও এলাকাসহ সম্পূর্ণ ডেলিভারি ঠিকানা লিখুন।'
                : 'Please enter your complete delivery address (house, road, area).'
            );
            return;
          }
          setFormError('');
          const form = e.currentTarget;
          const phoneEl = form.elements.namedItem('customer_phone') as HTMLInputElement | null;
          if (phoneEl) phoneEl.value = normalizedPhone;
          if (rememberDetails) {
            try {
              window.localStorage.setItem(
                SHOPPER_PROFILE_KEY,
                JSON.stringify({
                  name: customerName.trim(),
                  phone: normalizedPhone,
                  district,
                  address: customerAddress.trim(),
                })
              );
            } catch {
              // ignore storage errors
            }
          }
          tracker().sfTrack?.(
            'InitiateCheckout',
            {
              currency: 'BDT',
              value: subtotal,
              content_ids: lines.map((l) => String(l.product.id)),
              content_type: 'product',
            },
            icId
          );
          setBusy(true);
        }}
        onClick={(e) => e.stopPropagation()}
        className="w-full sm:max-w-lg bg-white rounded-t-2xl sm:rounded-2xl max-h-[92vh] overflow-y-auto shadow-2xl"
      >
        <input type="hidden" name="_token" value={ctx.csrf} />
        <input type="hidden" name="idem" value={ctx.idem} />
        {ctx.pageId ? <input type="hidden" name="page_id" value={ctx.pageId} /> : null}
        <input type="hidden" name="utm_source" value={utm('utm_source')} />
        <input type="hidden" name="utm_medium" value={utm('utm_medium')} />
        <input type="hidden" name="utm_campaign" value={utm('utm_campaign')} />
        <input type="hidden" name="fbclid" value={utm('fbclid')} />
        <input type="hidden" name="ic_event_id" value={icId} />
        <input type="hidden" name="purchase_event_id" value={peId} />
        {lines.map((l, idx) => (
          <span key={l.key + idx}>
            <input type="hidden" name={`items[${idx}][product_id]`} value={l.product.id} />
            {l.variantId ? (
              <input type="hidden" name={`items[${idx}][variant_id]`} value={l.variantId} />
            ) : null}
            <input type="hidden" name={`items[${idx}][qty]`} value={l.qty} />
          </span>
        ))}
        {/* Honeypot: real customers never see or fill this. */}
        <input
          type="text"
          name="website"
          tabIndex={-1}
          autoComplete="off"
          aria-hidden="true"
          className="absolute -left-[9999px] h-0 w-0 opacity-0"
        />

        <div className="px-5 py-4 border-b border-slate-200 flex items-center justify-between sticky top-0 bg-white z-10">
          <div>
            <h2 className="text-sm font-bold text-slate-900">
              {isBn ? 'অর্ডার কনফার্ম করুন (ক্যাশ অন ডেলিভারি)' : 'Complete Your Order (COD)'}
            </h2>
            <p className="text-[11px] text-slate-500 flex items-center gap-1 mt-0.5">
              <ShieldCheck className="w-3.5 h-3.5 text-emerald-600 shrink-0" />
              <span>
                {isBn ? 'পণ্য হাতে পেয়ে টাকা পরিশোধ করুন' : 'Pay cash upon delivery at your doorstep'}
              </span>
            </p>
          </div>
          <button
            type="button"
            onClick={onClose}
            aria-label="Close"
            className="w-7 h-7 rounded-lg inline-flex items-center justify-center text-slate-500 hover:bg-slate-100"
          >
            <X className="w-4 h-4" />
          </button>
        </div>

        <div className="p-5 space-y-4">
          {previewMode && (
            <div className="rounded-xl bg-amber-50 border border-amber-200 px-3.5 py-2.5 flex items-start gap-2 text-xs text-amber-900">
              <Info className="w-4 h-4 text-amber-600 shrink-0 mt-0.5" />
              <p className="leading-relaxed">
                {isBn
                  ? 'এটি প্রোডাকশন চেকআউট ফর্মের প্রিভিউ। লাইভ ওয়েবসাইটে ক্রেতা এখান থেকেই আসল অর্ডার করবেন।'
                  : 'Production checkout preview. On your published storefront, customers place real orders straight to your Orders dashboard from here.'}
              </p>
            </div>
          )}

          {/* Guest vs Returning Customer Mode */}
          <div className="grid grid-cols-2 gap-1.5 p-1 rounded-xl bg-slate-100 border border-slate-200/80">
            <button
              type="button"
              onClick={() => switchMode('guest')}
              className={`py-2 px-2.5 rounded-lg text-xs font-semibold inline-flex items-center justify-center gap-1.5 transition-all ${
                checkoutMode === 'guest'
                  ? 'bg-white text-slate-900 shadow-xs'
                  : 'text-slate-600 hover:text-slate-900'
              }`}
            >
              <UserRound className="w-3.5 h-3.5" />
              <span>{isBn ? 'গেস্ট অর্ডার' : 'Guest Checkout'}</span>
            </button>
            <button
              type="button"
              onClick={() => switchMode('returning')}
              className={`py-2 px-2.5 rounded-lg text-xs font-semibold inline-flex items-center justify-center gap-1.5 transition-all ${
                checkoutMode === 'returning'
                  ? 'bg-white text-slate-900 shadow-xs'
                  : 'text-slate-600 hover:text-slate-900'
              }`}
            >
              <UserCheck className="w-3.5 h-3.5" />
              <span>{isBn ? 'পুরনো ক্রেতা' : 'Returning Buyer'}</span>
            </button>
          </div>

          {checkoutMode === 'returning' && (
            <div className="rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-2.5 flex items-center justify-between gap-2 text-xs">
              {savedProfile ? (
                <div className="flex items-center gap-2 text-emerald-700 font-medium min-w-0">
                  <CheckCircle2 className="w-4 h-4 shrink-0" />
                  <span className="truncate">
                    {isBn
                      ? `আগের সংরক্ষিত তথ্য অটো-ফিল হয়েছে (${savedProfile.phone})`
                      : `Saved checkout details auto-filled (${savedProfile.phone})`}
                  </span>
                </div>
              ) : (
                <span className="text-slate-600">
                  {isBn
                    ? 'এই ব্রাউজারে আগের তথ্য পাওয়া যায়নি। নিচে একবার তথ্য দিলে পরের বার অটো বসবে।'
                    : 'No saved profile on this device yet. Fill once below to auto-fill next time.'}
                </span>
              )}
              {onTrackOrder && !previewMode && (
                <button
                  type="button"
                  onClick={onTrackOrder}
                  className="inline-flex items-center gap-1 text-[11px] font-bold underline whitespace-nowrap shrink-0"
                  style={{ color: primary }}
                >
                  <PackageSearch className="w-3.5 h-3.5" />
                  <span>{isBn ? 'অর্ডার ট্র্যাক' : 'Track order'}</span>
                </button>
              )}
            </div>
          )}

          {lines.length === 0 ? (
            <p className="text-sm text-slate-500 text-center py-6">
              {isBn ? 'আপনার ব্যাগে কোনো পণ্য নেই।' : 'Your order list is empty.'}
            </p>
          ) : (
            <div className="space-y-2.5">
              {lines.map((l, idx) => {
                const variants = l.product.variants ?? [];
                const unit = lineUnit(l);
                return (
                  <div
                    key={l.key + idx}
                    className="rounded-xl border border-slate-200 p-2.5 space-y-2"
                  >
                    <div className="flex items-center gap-3">
                      <img
                        src={l.product.image}
                        alt=""
                        className="w-12 h-12 rounded-lg object-cover shrink-0 bg-slate-100"
                      />
                      <div className="min-w-0 flex-1">
                        <p className="text-xs font-semibold text-slate-900 truncate">
                          {l.product.name[lang]}
                        </p>
                        <p className="text-xs font-bold tabular-nums" style={{ color: primary }}>
                          {fmt(unit * l.qty)}
                        </p>
                      </div>
                      <div className="flex items-center gap-1 shrink-0">
                        <button
                          type="button"
                          onClick={() => updateQty(idx, -1)}
                          aria-label="Decrease"
                          className="w-6 h-6 rounded border border-slate-200 inline-flex items-center justify-center text-slate-600 hover:bg-slate-50"
                        >
                          <Minus className="w-3 h-3" />
                        </button>
                        <span className="w-6 text-center text-xs font-semibold tabular-nums">
                          {l.qty}
                        </span>
                        <button
                          type="button"
                          onClick={() => updateQty(idx, 1)}
                          aria-label="Increase"
                          className="w-6 h-6 rounded border border-slate-200 inline-flex items-center justify-center text-slate-600 hover:bg-slate-50"
                        >
                          <Plus className="w-3 h-3" />
                        </button>
                        {lines.length > 1 && (
                          <button
                            type="button"
                            onClick={() => removeLine(idx)}
                            aria-label="Remove item"
                            className="w-6 h-6 rounded text-slate-400 hover:text-rose-600 inline-flex items-center justify-center ml-0.5"
                          >
                            <Trash2 className="w-3.5 h-3.5" />
                          </button>
                        )}
                      </div>
                    </div>

                    {variants.length > 0 && (
                      <div className="flex flex-wrap gap-1.5 pt-0.5">
                        {variants.map((v) => {
                          const active = l.variantId === v.id;
                          return (
                            <button
                              key={v.id}
                              type="button"
                              disabled={!v.available}
                              onClick={() => setVariant(idx, v.id)}
                              className={`px-2 py-1 rounded-md text-[11px] font-semibold border transition-colors ${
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
                    )}
                  </div>
                );
              })}
            </div>
          )}

          {hasSoldOut && (
            <p className="rounded-lg bg-red-50 text-red-700 text-xs font-semibold px-3 py-2">
              {isBn
                ? 'তালিকার একটি পণ্য বা ভ্যারিয়েন্ট এখন স্টকে নেই।'
                : 'One of the selected items or variants is currently out of stock.'}
            </p>
          )}

          {formError && (
            <p role="alert" className="rounded-lg bg-rose-50 border border-rose-200 text-rose-700 text-xs font-semibold px-3 py-2">
              {formError}
            </p>
          )}

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <label className={label} htmlFor="sf-name">
                {isBn ? 'আপনার নাম *' : 'Full Name *'}
              </label>
              <input
                id="sf-name"
                name="customer_name"
                value={customerName}
                onChange={(e) => setCustomerName(e.target.value)}
                required
                maxLength={120}
                autoComplete="name"
                placeholder={isBn ? 'সম্পূর্ণ নাম লিখুন' : 'Your full name'}
                className={input}
              />
            </div>
            <div>
              <label className={label} htmlFor="sf-phone">
                {isBn ? 'মোবাইল নম্বর *' : 'Mobile Number *'}
              </label>
              <input
                id="sf-phone"
                name="customer_phone"
                type="tel"
                inputMode="tel"
                value={customerPhone}
                onChange={(e) => setCustomerPhone(e.target.value)}
                required
                maxLength={20}
                placeholder="01XXXXXXXXX"
                autoComplete="tel"
                className={input}
              />
            </div>
          </div>

          <div>
            <div className="flex items-center justify-between gap-2 mb-1">
              <label className="text-xs font-semibold text-slate-700" htmlFor="sf-district">
                {isBn ? 'জেলা বাছাই করুন *' : 'Delivery District *'}
              </label>
              <span className="text-[11px] text-slate-500">
                {isBn
                  ? `ঢাকা ${fmt(ctx.deliveryInside)} · বাইরে ${fmt(ctx.deliveryOutside)}`
                  : `Dhaka ${fmt(ctx.deliveryInside)} · Outside ${fmt(ctx.deliveryOutside)}`}
              </span>
            </div>
            <div className="flex flex-wrap gap-1.5 mb-2">
              {POPULAR_DISTRICTS.filter((d) => ctx.districts.includes(d)).map((d) => (
                <button
                  key={d}
                  type="button"
                  onClick={() => {
                    setDistrict(d);
                    setDistrictQuery('');
                  }}
                  className={`px-2.5 py-1 rounded-full text-[11px] font-semibold border transition-colors ${
                    district === d
                      ? 'text-white border-transparent'
                      : 'border-slate-200 bg-slate-50 text-slate-700 hover:border-slate-400'
                  }`}
                  style={district === d ? { backgroundColor: primary } : undefined}
                >
                  {d}
                </button>
              ))}
            </div>
            <input
              type="text"
              value={districtQuery}
              onChange={(e) => setDistrictQuery(e.target.value)}
              placeholder={isBn ? '৬৪ জেলার মধ্যে খুঁজুন (যেমন: Dhaka, Sylhet)...' : 'Search 64 districts...'}
              className="w-full rounded-t-lg border border-b-0 border-slate-300 px-3 py-1.5 text-xs text-slate-700 bg-slate-50 outline-none"
            />
            <select
              id="sf-district"
              name="district"
              required
              value={district}
              onChange={(e) => setDistrict(e.target.value)}
              className="w-full rounded-b-lg border border-slate-300 px-3 py-2 text-sm text-slate-900 outline-none focus:border-slate-900 bg-white"
            >
              <option value="">{isBn ? 'জেলা বাছাই করুন' : 'Select district'}</option>
              {filteredDistricts.map((d) => (
                <option key={d} value={d}>
                  {d}
                </option>
              ))}
            </select>
          </div>

          <div>
            <label className={label} htmlFor="sf-address">
              {isBn ? 'সম্পূর্ণ ডেলিভারি ঠিকানা *' : 'Full Delivery Address *'}
            </label>
            <textarea
              id="sf-address"
              name="customer_address"
              value={customerAddress}
              onChange={(e) => setCustomerAddress(e.target.value)}
              required
              minLength={5}
              maxLength={500}
              rows={2}
              placeholder={isBn ? 'বাসা নং, রোড, এলাকা, থানা...' : 'House, road, area, thana...'}
              autoComplete="street-address"
              className={input}
            />
          </div>

          <div>
            <label className={label} htmlFor="sf-note">
              {isBn ? 'ডেলিভারি নোট (ঐচ্ছিক)' : 'Delivery Note (Optional)'}
            </label>
            <input
              id="sf-note"
              name="delivery_note"
              value={deliveryNote}
              onChange={(e) => setDeliveryNote(e.target.value)}
              maxLength={300}
              placeholder={
                isBn
                  ? 'যেমন: বিকাল ৫টার পর কল করবেন / অফিস গেটে দিন'
                  : 'e.g. Call after 5 PM / Leave at reception'
              }
              className={input}
            />
          </div>

          {!previewMode && (
            <label className="flex items-center gap-2 text-xs text-slate-600 cursor-pointer select-none">
              <input
                type="checkbox"
                checked={rememberDetails}
                onChange={(e) => setRememberDetails(e.target.checked)}
                className="rounded border-slate-300"
              />
              <span>
                {isBn
                  ? 'পরবর্তী অর্ডারের জন্য আমার নাম ও ঠিকানা এই ব্রাউজারে মনে রাখুন'
                  : 'Remember my delivery details on this device for faster checkout'}
              </span>
            </label>
          )}

          <div className="rounded-xl bg-slate-50 border border-slate-200/80 p-3.5 text-xs space-y-1.5 tabular-nums">
            <div className="flex justify-between text-slate-600">
              <span>{isBn ? 'পণ্যের মোট দাম' : 'Items subtotal'}</span>
              <span>{fmt(subtotal)}</span>
            </div>
            <div className="flex justify-between text-slate-600">
              <span>{isBn ? 'ডেলিভারি চার্জ' : 'Delivery charge'}</span>
              <span>{district ? fmt(delivery) : isBn ? 'জেলা অনুযায়ী' : 'Select district'}</span>
            </div>
            <div className="flex justify-between font-bold text-slate-900 text-sm pt-1.5 border-t border-slate-200">
              <span>{isBn ? 'সর্বমোট (ক্যাশ অন ডেলিভারি)' : 'Total (Cash on Delivery)'}</span>
              <span>{fmt(subtotal + delivery)}</span>
            </div>
          </div>

          <button
            type="submit"
            disabled={busy || hasSoldOut || lines.length === 0}
            className="w-full py-3 rounded-xl text-sm font-bold text-white disabled:opacity-60 transition-opacity hover:opacity-95"
            style={{ backgroundColor: primary }}
          >
            {busy
              ? isBn
                ? 'অর্ডার পাঠানো হচ্ছে…'
                : 'Placing order…'
              : isBn
              ? `অর্ডার কনফার্ম করুন · ${fmt(subtotal + delivery)}`
              : `Confirm COD Order · ${fmt(subtotal + delivery)}`}
          </button>
        </div>
      </form>
    </div>
  );
}
