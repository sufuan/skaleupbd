import { useState } from 'react';
import {
  Barcode,
  Boxes,
  FileBarChart2,
  MessageSquareText,
  ScanLine,
  Users,
} from 'lucide-react';
import type { Locale } from '../data/scalenowData';

interface AllFeaturesGridProps {
  locale: Locale;
}

export function AllFeaturesGrid({ locale }: AllFeaturesGridProps) {
  const [staffCanViewProfit, setStaffCanViewProfit] = useState(false);

  const items = [
    {
      id: 'stock',
      icon: Boxes,
      title: { bn: 'Stock ও Purchase', en: 'Stock & Purchase' },
      desc: {
        bn: 'Product, variant ও branch অনুযায়ী stock হিসাব, কমে গেলে সতর্কবার্তা আর purchase এন্ট্রি।',
        en: 'Track stock by product, variant, and branch with low-stock alerts and purchase records.',
      },
    },
    {
      id: 'pos',
      icon: ScanLine,
      title: { bn: 'দোকানের POS', en: 'In-Shop POS' },
      desc: {
        bn: 'অনলাইনের পাশাপাশি ফিজিক্যাল দোকানের বিক্রিও একই stock আর order list-এ যোগ হয়।',
        en: 'Record walk-in shop sales alongside online orders with shared live inventory.',
      },
    },
    {
      id: 'invoice',
      icon: Barcode,
      title: { bn: 'Invoice, Sticker ও Barcode', en: 'Invoice, Sticker & Barcode' },
      desc: {
        bn: 'Order list থেকেই এক ক্লিকে invoice, courier sticker ও barcode print।',
        en: 'Print invoices, courier shipping stickers, and barcodes straight from your order list.',
      },
    },
    {
      id: 'sms',
      icon: MessageSquareText,
      title: { bn: 'Order SMS', en: 'Order SMS' },
      desc: {
        bn: 'Order confirm বা parcel পাঠানোর আপডেট customer-কে SMS-এ জানানো যায়।',
        en: 'Send order confirmation and dispatch status updates directly via SMS.',
      },
    },
    {
      id: 'report',
      icon: FileBarChart2,
      title: { bn: 'দৈনিক ও মাসিক Report', en: 'Daily & Monthly Reports' },
      desc: {
        bn: 'কোন পণ্য বেশি চলছে, কোথায় return বেশি, লাভ-ক্ষতির পরিষ্কার রিপোর্ট।',
        en: 'Clear reports on top products, return rates, and profit-loss breakdowns.',
      },
    },
  ];

  return (
    <section
      id="all-features"
      aria-labelledby="all-features-heading"
      className="relative bg-white py-16 sm:py-20 lg:py-24 border-t border-[#411550]/10"
    >
      <div className="mx-auto max-w-[1360px] px-4 sm:px-6 lg:px-8">
        <div className="max-w-2xl">
          <div className="flex items-center gap-3 text-[13px] font-medium text-[#5A3F68]">
            <span>{locale === 'bn' ? 'বাকি সব এক নজরে' : 'Everything else at a glance'}</span>
          </div>
          <h2
            id="all-features-heading"
            className="mt-4 text-[1.85rem] sm:text-[2.4rem] font-bold leading-[1.15] tracking-[-0.025em] text-[#1C0823]"
          >
            {locale === 'bn'
              ? 'দোকান চালানোর প্রতিদিনের দরকারি টুলগুলো একই ছাদের নিচে'
              : 'Every daily shop tool built into the same roof'}
          </h2>
        </div>

        <div className="mt-9 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
          {items.map((item) => {
            const Icon = item.icon;
            return (
              <div
                key={item.id}
                className="rounded-2xl border border-[#411550]/14 bg-[#FAF7FC] p-5 sm:p-6 hover:border-[#411550]/35 hover:-translate-y-0.5 transition-all duration-200"
              >
                <div className="flex h-10 w-10 items-center justify-center rounded-xl bg-white border border-[#411550]/14 text-[#411550]">
                  <Icon className="h-5 w-5" strokeWidth={1.9} />
                </div>
                <h3 className="mt-4 text-[17px] font-bold text-[#1C0823]">
                  {item.title[locale]}
                </h3>
                <p className="mt-1.5 text-[14px] leading-relaxed text-[#4E3A59]">
                  {item.desc[locale]}
                </p>
              </div>
            );
          })}

          {/* Interactive 6th Bento Cell: Staff Login & Permission Control */}
          <div className="rounded-2xl border border-[#411550]/30 bg-[#1C0823] p-5 sm:p-6 text-white flex flex-col justify-between">
            <div>
              <div className="flex items-center justify-between gap-2">
                <div className="flex h-10 w-10 items-center justify-center rounded-xl bg-[#411550] text-white">
                  <Users className="h-5 w-5" strokeWidth={1.9} />
                </div>
                <span className="font-mono text-[11px] text-[#8CE2BF]">
                  {locale === 'bn' ? 'মালিকের নিয়ন্ত্রণ' : 'Owner Control'}
                </span>
              </div>
              <h3 className="mt-4 text-[17px] font-bold">
                {locale === 'bn' ? 'Staff Login ও Permission' : 'Staff Logins & Permissions'}
              </h3>
              <p className="mt-1.5 text-[13.5px] leading-relaxed text-[#DFC8EC]">
                {locale === 'bn'
                  ? 'প্রতিটা staff-এর আলাদা login। কে order দেখবে আর কে লাভ-ক্ষতি দেখতে পারবে, আপনি ঠিক করে দিন।'
                  : 'Separate login for every staff member. You decide who sees orders and who sees profit.'}
              </p>
            </div>

            <div className="mt-4 flex items-center justify-between gap-2 rounded-xl border border-white/12 bg-[#2A0D35] px-3.5 py-2.5 text-[12.5px]">
              <span>
                {locale === 'bn' ? 'Staff লাভ-ক্ষতি দেখতে পারবে?' : 'Allow staff to view profit?'}
              </span>
              <button
                type="button"
                role="switch"
                aria-checked={staffCanViewProfit}
                onClick={() => setStaffCanViewProfit((v) => !v)}
                className={`rounded-md px-2.5 py-1 text-[11.5px] font-semibold transition-colors ${
                  staffCanViewProfit
                    ? 'bg-[#0F8A5F] text-white'
                    : 'bg-white/12 text-[#DFC8EC]'
                }`}
              >
                {staffCanViewProfit
                  ? locale === 'bn'
                    ? 'চালু'
                    : 'Allowed'
                  : locale === 'bn'
                    ? 'বন্ধ'
                    : 'Hidden'}
              </button>
            </div>
          </div>
        </div>
      </div>
    </section>
  );
}
