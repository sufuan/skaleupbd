import { useState } from 'react';
import {
  ArrowRight,
  CheckCircle2,
  Globe,
  Link2,
  ShoppingBag,
  Store,
} from 'lucide-react';
import type { Locale } from '../data/scalenowData';
import { formatBdt, toBengaliDigits } from '../utils/pricing';

interface WebsiteDoorsProps {
  locale: Locale;
}

export function WebsiteDoors({ locale }: WebsiteDoorsProps) {
  const [door, setDoor] = useState<'has_website' | 'no_website'>('has_website');
  const [wooDomain, setWooDomain] = useState('amarshop.com');
  const [syncDays, setSyncDays] = useState<7 | 15 | 30>(15);
  const [wooApproved, setWooApproved] = useState(false);

  const [storeName, setStoreName] = useState('Dhaka Craft');

  return (
    <section
      id="website-doors"
      aria-labelledby="website-doors-heading"
      className="relative bg-[#FAF7FC] py-16 sm:py-22 lg:py-28 border-t border-[#411550]/10"
    >
      <div className="mx-auto max-w-[1360px] px-4 sm:px-6 lg:px-8">
        <div className="max-w-3xl">
          <div className="flex items-center gap-3 text-[13px] font-medium text-[#5A3F68]">
            <span>
              {locale === 'bn'
                ? 'Website: দুই দরজা, দুই সমাধান'
                : 'Website: Two doors, one dashboard'}
            </span>
          </div>
          <h2
            id="website-doors-heading"
            className="mt-4 text-[1.95rem] sm:text-[2.6rem] lg:text-[3rem] font-bold leading-[1.12] tracking-[-0.025em] text-[#1C0823]"
          >
            {locale === 'bn'
              ? 'Website থাকুক বা না থাকুক, দুটোই মিনিটে চালু'
              : 'Already have a site or starting from scratch, both launch in minutes'}
          </h2>
        </div>

        {/* Two Interactive Side-by-Side Door Selector Cards */}
        <div className="mt-10 grid grid-cols-1 md:grid-cols-2 gap-4">
          <button
            type="button"
            onClick={() => setDoor('has_website')}
            aria-pressed={door === 'has_website'}
            className={`group rounded-2xl border p-6 text-left transition-all duration-200 focus-visible:outline-2 focus-visible:outline-[#411550] ${
              door === 'has_website'
                ? 'border-[#411550] bg-[#1C0823] text-white shadow-[0_22px_50px_-24px_rgba(28,8,35,0.55)]'
                : 'border-[#411550]/18 bg-white text-[#1C0823] hover:border-[#411550]/45'
            }`}
          >
            <div className="flex items-center justify-between gap-3">
              <span className="inline-flex items-center gap-2 font-mono text-[12px] font-semibold">
                <Link2
                  className={`h-4 w-4 ${door === 'has_website' ? 'text-[#8CE2BF]' : 'text-[#411550]'}`}
                  strokeWidth={2}
                />
                <span>{locale === 'bn' ? 'দরজা ০১ · WordPress / WooCommerce' : 'Door 01 · WordPress / WooCommerce'}</span>
              </span>
              <span
                className={`text-[12px] font-semibold ${
                  door === 'has_website' ? 'text-[#8CE2BF]' : 'text-[#5B4566]'
                }`}
              >
                {door === 'has_website'
                  ? locale === 'bn'
                    ? 'দেখা হচ্ছে'
                    : 'Active view'
                  : locale === 'bn'
                    ? 'দেখুন'
                    : 'Inspect'}
              </span>
            </div>

            <h3 className="mt-3 text-[1.45rem] font-bold">
              {locale === 'bn' ? 'Website আছে?' : 'Already have a website?'}
            </h3>
            <p
              className={`mt-1.5 text-[14.5px] leading-relaxed ${
                door === 'has_website' ? 'text-[#DFC8EC]' : 'text-[#4E3A59]'
              }`}
            >
              {locale === 'bn'
                ? 'শুধু site-এর link দিন, এক click-এ Approve। কোনো plugin বসাতে হয় না, API key copy করতে হয় না।'
                : 'Just enter your site link and approve in one click. No plugin install, no API key copying.'}
            </p>
          </button>

          <button
            type="button"
            onClick={() => setDoor('no_website')}
            aria-pressed={door === 'no_website'}
            className={`group rounded-2xl border p-6 text-left transition-all duration-200 focus-visible:outline-2 focus-visible:outline-[#411550] ${
              door === 'no_website'
                ? 'border-[#411550] bg-[#1C0823] text-white shadow-[0_22px_50px_-24px_rgba(28,8,35,0.55)]'
                : 'border-[#411550]/18 bg-white text-[#1C0823] hover:border-[#411550]/45'
            }`}
          >
            <div className="flex items-center justify-between gap-3">
              <span className="inline-flex items-center gap-2 font-mono text-[12px] font-semibold">
                <Store
                  className={`h-4 w-4 ${door === 'no_website' ? 'text-[#8CE2BF]' : 'text-[#411550]'}`}
                  strokeWidth={2}
                />
                <span>{locale === 'bn' ? 'দরজা ০২ · Built-in Storefront' : 'Door 02 · Built-in Storefront'}</span>
              </span>
              <span
                className={`text-[12px] font-semibold ${
                  door === 'no_website' ? 'text-[#8CE2BF]' : 'text-[#5B4566]'
                }`}
              >
                {door === 'no_website'
                  ? locale === 'bn'
                    ? 'দেখা হচ্ছে'
                    : 'Active view'
                  : locale === 'bn'
                    ? 'দেখুন'
                    : 'Inspect'}
              </span>
            </div>

            <h3 className="mt-3 text-[1.45rem] font-bold">
              {locale === 'bn' ? 'Website নাই?' : 'No website yet?'}
            </h3>
            <p
              className={`mt-1.5 text-[14.5px] leading-relaxed ${
                door === 'no_website' ? 'text-[#DFC8EC]' : 'text-[#4E3A59]'
              }`}
            >
              {locale === 'bn'
                ? 'এখান থেকেই নিজের linkসহ দোকানের website বানান। Product inventory থেকেই আসে, COD order সরাসরি dashboard-এ।'
                : 'Launch your own shop storefront with your own link right here. Syncs inventory and sends COD orders straight to your dashboard.'}
            </p>
          </button>
        </div>

        {/* Interactive Live Door Stage */}
        <div
          data-testid="website-door-stage"
          data-door={door}
          className="mt-5 rounded-2xl border border-[#411550]/16 bg-white p-5 sm:p-8"
        >
          {door === 'has_website' ? (
            <div key="woo" className="animate-card-in grid grid-cols-1 lg:grid-cols-12 gap-8 items-center">
              {/* Left Interactive WooCommerce Connect Flow (6 cols) */}
              <div className="lg:col-span-6 space-y-5">
                <div>
                  <label
                    htmlFor="woo-domain-preview"
                    className="block text-[13px] font-semibold text-[#1C0823]"
                  >
                    {locale === 'bn' ? '১ · আপনার WordPress / WooCommerce link দিন' : '1 · Paste your WordPress / WooCommerce link'}
                  </label>
                  <div className="mt-2 flex items-center rounded-xl border border-[#411550]/22 bg-[#FAF7FC] px-3.5 py-2.5 focus-within:border-[#411550]">
                    <Globe className="h-4 w-4 text-[#411550]/65 mr-2 shrink-0" strokeWidth={1.9} />
                    <span className="font-mono text-[13px] text-[#6B5478] select-none">https://</span>
                    <input
                      id="woo-domain-preview"
                      type="text"
                      value={wooDomain}
                      onChange={(e) => {
                        setWooDomain(e.target.value);
                        setWooApproved(false);
                      }}
                      className="w-full bg-transparent font-mono text-[13.5px] font-medium text-[#1C0823] focus:outline-none"
                    />
                  </div>
                </div>

                <div>
                  <div className="text-[13px] font-semibold text-[#1C0823]">
                    {locale === 'bn' ? '২ · পুরনো কত দিনের order আনবেন?' : '2 · How many days of past orders to sync?'}
                  </div>
                  <div className="mt-2 inline-flex items-center gap-2">
                    {([7, 15, 30] as const).map((days) => (
                      <button
                        key={days}
                        type="button"
                        onClick={() => setSyncDays(days)}
                        aria-pressed={syncDays === days}
                        className={`min-h-10 rounded-lg border px-4 py-1.5 font-mono text-[13px] font-semibold transition-colors ${
                          syncDays === days
                            ? 'border-[#411550] bg-[#411550] text-white'
                            : 'border-[#411550]/20 bg-white text-[#4E3A59] hover:bg-[#FAF7FC]'
                        }`}
                      >
                        {locale === 'bn' ? `${toBengaliDigits(days)} দিন` : `${days} days`}
                      </button>
                    ))}
                  </div>
                </div>

                <div className="flex flex-wrap items-center gap-3 pt-1">
                  <button
                    type="button"
                    onClick={() => setWooApproved((prev) => !prev)}
                    className={`inline-flex min-h-11 items-center gap-2 rounded-xl px-5 py-2.5 text-[14px] font-semibold transition-colors ${
                      wooApproved
                        ? 'bg-[#0F8A5F] text-white'
                        : 'bg-[#411550] text-white hover:bg-[#571D6B]'
                    }`}
                  >
                    <CheckCircle2 className="h-4 w-4 shrink-0" strokeWidth={2} />
                    <span>
                      {wooApproved
                        ? locale === 'bn'
                          ? 'Approved · সংযুক্ত হয়েছে'
                          : 'Approved · Connected'
                        : locale === 'bn'
                          ? 'এক click-এ Approve দেখুন'
                          : 'Preview 1-Click Approve'}
                    </span>
                  </button>
                  <span className="text-[12.5px] text-[#5B4566]">
                    {locale === 'bn' ? 'কোনো plugin বা key copy লাগে না' : 'Zero plugins · Zero key copying'}
                  </span>
                </div>
              </div>

              {/* Right Custom Status Mapping Preview (6 cols) */}
              <div className="lg:col-span-6 rounded-2xl bg-[#1C0823] p-5 sm:p-6 text-white">
                <div className="flex items-center justify-between border-b border-white/12 pb-3 text-[12px]">
                  <span className="font-semibold text-[#DFC8EC]">
                    {locale === 'bn' ? 'আপনার Custom Status মিলিয়ে নেওয়া' : 'Your Custom Status Mapping'}
                  </span>
                  <span className="font-mono text-[#8CE2BF]">
                    {wooApproved
                      ? locale === 'bn'
                        ? `সংযুক্ত · ${toBengaliDigits(syncDays)} দিন`
                        : `Synced · ${syncDays}d`
                      : 'WooCommerce → Scalenow Bd'}
                  </span>
                </div>

                <div className="mt-4 space-y-2.5 text-[13px]">
                  {[
                    { woo: 'wc-call-confirmed', sn: 'Ready to Ship' },
                    { woo: 'wc-shipping', sn: 'Shipped' },
                    { woo: 'wc-completed', sn: 'Delivered' },
                  ].map((row) => (
                    <div
                      key={row.woo}
                      className="grid grid-cols-[1fr_auto_1fr] items-center gap-2 rounded-xl border border-white/10 bg-[#280D32] px-3.5 py-2.5"
                    >
                      <span className="font-mono text-[12px] text-[#DFC8EC] truncate">{row.woo}</span>
                      <ArrowRight className="h-3.5 w-3.5 text-[#8CE2BF] shrink-0" strokeWidth={2} />
                      <span className="text-right font-semibold text-white whitespace-nowrap">{row.sn}</span>
                    </div>
                  ))}
                </div>

                <p className="mt-4 text-[12px] text-white/65">
                  {locale === 'bn'
                    ? 'Point শেষ হয়ে গেলেও আপনার নিজের WooCommerce site-এর order কখনো আটকানো হয় না।'
                    : 'Even if points run out, orders on your own WooCommerce site are never blocked.'}
                </p>
              </div>
            </div>
          ) : (
            <div key="storefront" className="animate-card-in grid grid-cols-1 lg:grid-cols-12 gap-8 items-center">
              {/* Left Storefront Name Live Customizer (5 cols) */}
              <div className="lg:col-span-5 space-y-4">
                <label
                  htmlFor="storefront-name-preview"
                  className="block text-[13px] font-semibold text-[#1C0823]"
                >
                  {locale === 'bn' ? 'আপনার দোকানের নাম লিখুন ও Storefront প্রিভিউ দেখুন' : 'Type your shop name to preview your storefront'}
                </label>
                <input
                  id="storefront-name-preview"
                  type="text"
                  value={storeName}
                  onChange={(e) => setStoreName(e.target.value)}
                  className="w-full rounded-xl border border-[#411550]/25 bg-[#FAF7FC] px-4 py-3 text-[15px] font-semibold text-[#1C0823] focus:border-[#411550] focus:outline-none"
                />

                <div className="rounded-xl border border-[#411550]/15 bg-[#FAF7FC] p-4 space-y-2 text-[13px] text-[#4E3A59]">
                  <div className="text-[13px] font-semibold text-[#411550]">
                    {locale === 'bn'
                      ? `${storeName.trim() || 'Dhaka Craft'} · নিজস্ব Storefront`
                      : `${storeName.trim() || 'Dhaka Craft'} · Dedicated Storefront`}
                  </div>
                  <p>
                    {locale === 'bn'
                      ? 'Product আলাদা করে তুলতে হয় না, আপনার inventory থেকেই চলে আসে, COD checkout-এ order সরাসরি dashboard-এ ঢোকে।'
                      : 'No duplicate product entry, items sync straight from your inventory and COD checkouts land directly in your dashboard.'}
                  </p>
                </div>
              </div>

              {/* Right Live Storefront Browser Mockup (7 cols) */}
              <div className="lg:col-span-7 rounded-2xl bg-[#1C0823] p-3 text-white">
                <div className="flex items-center justify-between px-2 pb-2.5 text-[11.5px] text-[#DFC8EC]">
                  <span className="truncate font-semibold">
                    {storeName.trim() || 'Dhaka Craft'} · Storefront
                  </span>
                  <span className="font-mono text-[#8CE2BF] shrink-0">COD Checkout</span>
                </div>

                <div className="rounded-xl bg-white p-5 text-[#1C0823]">
                  <div className="flex items-center justify-between border-b border-[#EFE8F4] pb-3">
                    <div className="flex items-center gap-2 font-bold text-[15px]">
                      <ShoppingBag className="h-4.5 w-4.5 text-[#411550]" strokeWidth={2} />
                      <span>{storeName.trim() || 'Dhaka Craft'}</span>
                    </div>
                    <span className="text-[12px] text-[#5B4566]">
                      {locale === 'bn' ? 'Inventory থেকে synced' : 'Synced from inventory'}
                    </span>
                  </div>

                  <div className="mt-4 grid grid-cols-1 sm:grid-cols-2 gap-4 items-center">
                    <div className="rounded-xl bg-[#FAF7FC] border border-[#411550]/12 p-4">
                      <div className="text-[11.5px] font-semibold text-[#411550]">
                        {locale === 'bn' ? 'স্টকে আছে · ১৪ পিস' : 'In stock · 14 pcs'}
                      </div>
                      <div className="mt-1 text-[16px] font-bold">Cotton Panjabi · L</div>
                      <div className="mt-2 font-mono text-[18px] font-bold text-[#1C0823] tabular-nums">
                        {formatBdt(1450, locale)}
                      </div>
                    </div>

                    <div className="space-y-2 text-[12.5px]">
                      <div className="rounded-lg border border-[#411550]/15 px-3 py-2 text-[#4E3A59]">
                        {locale === 'bn' ? 'নাম, মোবাইল নম্বর ও ঠিকানা' : 'Name, mobile number & address'}
                      </div>
                      <div className="rounded-lg bg-[#411550] px-3 py-2.5 text-center font-semibold text-white">
                        {locale === 'bn' ? 'Cash on Delivery অর্ডার করুন' : 'Place Cash on Delivery Order'}
                      </div>
                      <div className="text-[11.5px] text-[#0B6E4B] font-medium">
                        {locale === 'bn' ? '→ অর্ডার সরাসরি Scalenow Bd list-এ' : '→ Lands directly in Scalenow Bd'}
                      </div>
                    </div>
                  </div>
                </div>
              </div>
            </div>
          )}
        </div>
      </div>
    </section>
  );
}
