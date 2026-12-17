import { useState } from 'react';
import { Lock, RefreshCw, ShieldCheck, Truck } from 'lucide-react';
import { COURIERS, type Locale } from '../data/scalenowData';

interface CourierVaultProps {
  locale: Locale;
}

export function CourierVault({ locale }: CourierVaultProps) {
  const [selectedCourier, setSelectedCourier] = useState<(typeof COURIERS)[number]>('Pathao');

  return (
    <section
      id="couriers"
      aria-labelledby="courier-vault-heading"
      className="relative bg-white py-16 sm:py-22 lg:py-26 border-t border-[#411550]/10"
    >
      <div className="mx-auto max-w-[1360px] px-4 sm:px-6 lg:px-8">
        <div className="grid grid-cols-1 lg:grid-cols-12 gap-10 items-center">
          {/* Left Narrative + 5 Couriers Selector (6 cols) */}
          <div className="lg:col-span-6">
            <div className="flex items-center gap-3 text-[13px] font-medium text-[#5A3F68]">
              <span>
                {locale === 'bn'
                  ? 'Courier ও Success Rate · সম্পূর্ণ ব্যক্তিগত ডেটা'
                  : 'Couriers & Success Rate · Strictly private data'}
              </span>
            </div>

            <h2
              id="courier-vault-heading"
              className="mt-4 text-[1.95rem] sm:text-[2.55rem] lg:text-[2.9rem] font-bold leading-[1.12] tracking-[-0.025em] text-[#1C0823]"
            >
              {locale === 'bn'
                ? 'আপনার নিজের courier account, আপনার data, কারো সঙ্গে শেয়ার হয় না'
                : 'Your own courier account, your own data, never shared with anyone'}
            </h2>

            <p className="mt-4 text-[15.5px] leading-relaxed text-[#4E3A59]">
              {locale === 'bn'
                ? 'দেশের প্রধান ৫টি courier-এ নিজের account connect করুন। Order list থেকেই parcel পাঠান, আর Delivered বা Returned status নিজে থেকেই dashboard-এ চলে আসবে।'
                : 'Connect your own accounts across Bangladesh’s 5 major couriers. Dispatch right from your order list while Delivered and Returned statuses sync automatically.'}
            </p>

            {/* 5 Interactive Courier Buttons */}
            <div
              role="radiogroup"
              aria-label={locale === 'bn' ? 'সমর্থিত Courier তালিকা' : 'Supported couriers'}
              className="mt-6 flex flex-wrap gap-2.5"
            >
              {COURIERS.map((courier) => {
                const active = selectedCourier === courier;
                return (
                  <button
                    key={courier}
                    type="button"
                    role="radio"
                    aria-checked={active}
                    onClick={() => setSelectedCourier(courier)}
                    className={`min-h-11 rounded-xl border px-4 py-2 text-[14.5px] font-bold tracking-tight transition-colors whitespace-nowrap focus-visible:outline-2 focus-visible:outline-[#411550] ${
                      active
                        ? 'border-[#411550] bg-[#411550] text-white'
                        : 'border-[#411550]/18 bg-[#FAF7FC] text-[#1C0823] hover:border-[#411550]/45'
                    }`}
                  >
                    {courier}
                  </button>
                );
              })}
            </div>
          </div>

          {/* Right Isolated Private Vault Diagram (6 cols) */}
          <div className="lg:col-span-6">
            <div
              data-testid="courier-vault-card"
              className="rounded-2xl bg-[#1C0823] p-6 sm:p-7 text-white border border-[#411550]/45"
            >
              <div className="flex items-center justify-between border-b border-white/12 pb-4">
                <div className="flex items-center gap-2.5">
                  <Truck className="h-5 w-5 text-[#8CE2BF]" strokeWidth={1.9} />
                  <span className="text-[16px] font-bold">{selectedCourier}</span>
                  <span aria-hidden="true" className="text-white/30">
                    ·
                  </span>
                  <span className="text-[12.5px] text-[#DFC8EC]">
                    {locale === 'bn' ? 'আপনার Connected Account' : 'Your Connected Account'}
                  </span>
                </div>
                <Lock className="h-4.5 w-4.5 text-[#8CE2BF]" strokeWidth={2} />
              </div>

              <div className="mt-5 grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                <div className="rounded-xl border border-white/12 bg-[#280D32] p-4">
                  <div className="inline-flex items-center gap-1.5 text-[12px] font-semibold text-[#8CE2BF]">
                    <RefreshCw className="h-3.5 w-3.5" strokeWidth={2} />
                    <span>{locale === 'bn' ? 'অটো Status Sync' : 'Auto Status Sync'}</span>
                  </div>
                  <p className="mt-2 text-[13px] leading-relaxed text-white/85">
                    {locale === 'bn'
                      ? `${selectedCourier}-এর আলাদা panel খুলতে হয় না, Delivered ও Returned নিজে থেকে list-এ আপডেট হয়।`
                      : `No switching to the ${selectedCourier} portal, Delivered and Returned sync directly back.`}
                  </p>
                </div>

                <div className="rounded-xl border border-[#8CE2BF]/35 bg-[#0F8A5F]/14 p-4">
                  <div className="inline-flex items-center gap-1.5 text-[12px] font-semibold text-[#8CE2BF]">
                    <ShieldCheck className="h-3.5 w-3.5" strokeWidth={2} />
                    <span>{locale === 'bn' ? 'Zero Data Sharing' : 'Zero Data Sharing'}</span>
                  </div>
                  <p className="mt-2 text-[13px] leading-relaxed text-white/90">
                    {locale === 'bn'
                      ? 'Customer-এর success rate শুধু আপনার নিজের ইতিহাস থেকে আসে। অন্য কোনো seller আপনার data দেখতে পারে না।'
                      : 'Buyer success rates come strictly from your own parcel history, never visible to any other seller.'}
                  </p>
                </div>
              </div>

              <div className="mt-4 border-t border-white/12 pt-3.5 text-[12.5px] text-[#DFC8EC]">
                {locale === 'bn'
                  ? 'Parcel-এর delivery charge সরাসরি আপনার courier account-এর নিয়মে courier-কেই দেওয়া হয়।'
                  : 'Parcel delivery fees are settled directly with your courier through your own account.'}
              </div>
            </div>
          </div>
        </div>
      </div>
    </section>
  );
}
