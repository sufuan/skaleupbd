export type Locale = 'bn' | 'en';

export interface BilingualText {
  bn: string;
  en: string;
}

export interface PackageFeatureLine {
  label: BilingualText;
  included: boolean;
}

export interface PackagePlan {
  id: string;
  dbId?: number;
  name: string;
  priceBdt: number;
  points: number;
  validityType: 'monthly' | 'yearly' | 'custom';
  validityDays: number;
  validityLabel: BilingualText;
  hasCallCenter: boolean;
  tierGroup: 'startup' | 'growth' | 'enterprise';
  summary: BilingualText;
  /** Admin-panel configurable bullet list rendered directly on each package card */
  adminFeatureList: PackageFeatureLine[];
}

export interface FeatureItem {
  id: string;
  index: string;
  title: BilingualText;
  summary: BilingualText;
  honestNote?: BilingualText;
}

export interface RegisterStepItem {
  step: number;
  title: BilingualText;
  description: BilingualText;
}

export interface FaqItem {
  id: string;
  question: BilingualText;
  answer: BilingualText;
}

export const BRAND_NAME = 'Scalenow Bd';

export let ONBOARDING_FEE_BDT = 1000;
export let POINTS_PER_ORDER = 1;

export const ROUTES = {
  register: '/register',
  pricing: '/pricing',
  login: '/admin/login',
  privacy: '/privacy-policy',
} as const;

export const COURIERS = [
  'Pathao',
  'Steadfast',
  'Paperfly',
  'Carrybee',
  'RedX',
] as const;

export const ORDER_STATUSES = [
  'Pending',
  'Ready to Ship',
  'Shipped',
  'Delivered',
  'Returned',
  'Cancelled',
] as const;

const DESIGN_PACKAGES: PackagePlan[] = [
  {
    id: 'startup-lite',
    name: 'Startup Lite',
    priceBdt: 500,
    points: 330,
    validityType: 'monthly',
    validityDays: 30,
    validityLabel: { bn: '৩০ দিন', en: '30 days' },
    hasCallCenter: false,
    tierGroup: 'startup',
    summary: {
      bn: 'নতুন বা ছোট F-commerce পেজের দৈনন্দিন order ও courier সামলানোর জন্য।',
      en: 'Built for new F-commerce pages organizing daily COD orders and couriers.',
    },
    adminFeatureList: [
      {
        label: { bn: 'Order Desk, Invoice, Sticker ও Barcode print', en: 'Order Desk, Invoice, Sticker & Barcode print' },
        included: true,
      },
      {
        label: { bn: 'নিজের account থেকে Courier Success Rate চেক', en: 'Own-account Courier Success Rate check' },
        included: true,
      },
      {
        label: { bn: 'Pathao, Steadfast, Paperfly, Carrybee ও RedX সংযোগ', en: 'Pathao, Steadfast, Paperfly, Carrybee & RedX connect' },
        included: true,
      },
      {
        label: { bn: 'নিজের Storefront বা ১ ক্লিকে WooCommerce sync', en: 'Built-in Storefront or 1-click WooCommerce sync' },
        included: true,
      },
      {
        label: { bn: 'Stock, Purchase, POS ও দৈনিক লাভ-ক্ষতির হিসাব', en: 'Stock, Purchase, POS & daily profit ledger' },
        included: true,
      },
      {
        label: { bn: 'Browser Call Center ও Auto Call confirmation', en: 'Browser Call Center & Auto Call confirmation' },
        included: false,
      },
    ],
  },
  {
    id: 'startup-max',
    name: 'Startup Max',
    priceBdt: 2000,
    points: 1330,
    validityType: 'monthly',
    validityDays: 30,
    validityLabel: { bn: '৩০ দিন', en: '30 days' },
    hasCallCenter: false,
    tierGroup: 'startup',
    summary: {
      bn: 'নিয়মিত বিক্রি হওয়া দোকানের জন্য বেশি point, staff কন্ট্রোল ও Meta Ad হিসাব।',
      en: 'Higher monthly volume for steady shops needing staff access and Meta Ad tracking.',
    },
    adminFeatureList: [
      {
        label: { bn: 'Startup Lite-এর সব ফিচারসহ ১,৩৩০টি order point', en: 'All Startup Lite features with 1,330 order points' },
        included: true,
      },
      {
        label: { bn: 'Facebook Page AI Reply (আসল stock ও দাম দেখে)', en: 'Facebook Page AI Reply (live stock & pricing)' },
        included: true,
      },
      {
        label: { bn: 'Meta Ads, Pixel ও Conversions API গাইডসহ হিসাব', en: 'Meta Ads, Pixel & Conversions API tracking' },
        included: true,
      },
      {
        label: { bn: 'Staff আলাদা login ও লাভ-ক্ষতি দেখার permission', en: 'Separate staff logins & profit visibility control' },
        included: true,
      },
      {
        label: { bn: 'Order SMS আপডেট ও দৈনিক-মাসিক রিপোর্ট', en: 'Order SMS alerts & daily/monthly reports' },
        included: true,
      },
      {
        label: { bn: 'Browser Call Center ও Auto Call confirmation', en: 'Browser Call Center & Auto Call confirmation' },
        included: false,
      },
    ],
  },
  {
    id: 'growth-basic',
    name: 'Growth Basic',
    priceBdt: 2500,
    points: 1850,
    validityType: 'monthly',
    validityDays: 30,
    validityLabel: { bn: '৩০ দিন', en: '30 days' },
    hasCallCenter: true,
    tierGroup: 'growth',
    summary: {
      bn: 'দিনে ৫০ থেকে ৬০টি order সামলানো টিমের জন্য Browser Call Center সহ পূর্ণ প্যাক।',
      en: 'Full operational desk with Browser Call Center for teams handling 50 to 60 orders/day.',
    },
    adminFeatureList: [
      {
        label: { bn: 'Browser Call Center, Auto Call (1/2) ও Recording', en: 'Browser Call Center, Auto Call (1/2) & Recordings' },
        included: true,
      },
      {
        label: { bn: 'প্রতি order খরচ কমে ৳১.৩৫ (১,৮৫০ point)', en: 'Lower ৳1.35 per order rate (1,850 points)' },
        included: true,
      },
      {
        label: { bn: 'Facebook Page AI Reply ও নিয়ম approval কন্ট্রোল', en: 'Facebook Page AI Reply with seller rule approval' },
        included: true,
      },
      {
        label: { bn: '৫টি Courier সরাসরি booking ও auto status sync', en: 'Direct booking & auto status sync across 5 couriers' },
        included: true,
      },
      {
        label: { bn: 'Storefront বা WooCommerce, Stock, POS ও Meta Ads', en: 'Storefront or WooCommerce, Stock, POS & Meta Ads' },
        included: true,
      },
      {
        label: { bn: 'টিমের Staff login, permission ও পূর্ণ লাভ-ক্ষতি রিপোর্ট', en: 'Team staff logins, permissions & full profit reports' },
        included: true,
      },
    ],
  },
  {
    id: 'growth-plus',
    name: 'Growth Plus',
    priceBdt: 3500,
    points: 2590,
    validityType: 'monthly',
    validityDays: 30,
    validityLabel: { bn: '৩০ দিন', en: '30 days' },
    hasCallCenter: true,
    tierGroup: 'growth',
    summary: {
      bn: 'বড় ক্যাম্পেইন ও দিনে ৮০+ order সামলানো ব্যবসার জন্য বাড়তি point ও full automation।',
      en: 'Extra monthly volume and full call + AI automation for 80+ orders/day campaigns.',
    },
    adminFeatureList: [
      {
        label: { bn: 'Growth Basic-এর সব ফিচারসহ ২,৫৯০টি order point', en: 'All Growth Basic features with 2,590 order points' },
        included: true,
      },
      {
        label: { bn: 'Browser Call Center, Incoming/Missed ও Callback', en: 'Browser Call Center, Incoming/Missed & Callback' },
        included: true,
      },
      {
        label: { bn: 'AI Inbox + যেকোনো সময় মানুষের সরাসরি হস্তক্ষেপ', en: 'AI Inbox with instant human takeover anytime' },
        included: true,
      },
      {
        label: { bn: 'Multi-courier বুকিং, বাল্ক Invoice ও Sticker print', en: 'Multi-courier booking, bulk Invoice & Sticker print' },
        included: true,
      },
      {
        label: { bn: 'Meta Ad খরচ বনাম Delivered বিক্রি ও নিট লাভ', en: 'Meta Ad spend vs. Delivered sales & net profit' },
        included: true,
      },
      {
        label: { bn: 'Branch অনুযায়ী Stock সতর্কতা ও Staff permission', en: 'Branch stock alerts & granular Staff permissions' },
        included: true,
      },
    ],
  },
  {
    id: 'growth-pro',
    name: 'Growth Pro',
    priceBdt: 4500,
    points: 3330,
    validityType: 'monthly',
    validityDays: 30,
    validityLabel: { bn: '৩০ দিন', en: '30 days' },
    hasCallCenter: true,
    tierGroup: 'growth',
    summary: {
      bn: 'দিনে ১০০+ order চলা ব্যস্ত F-commerce ব্র্যান্ড ও কল-সেন্টার টিমের জন্য।',
      en: 'High-volume monthly capacity for busy 100+ orders/day brands and call teams.',
    },
    adminFeatureList: [
      {
        label: { bn: 'সব প্রিমিয়াম ফিচারসহ ৩,৩৩০টি order point (৩০ দিন)', en: 'All platform features with 3,330 order points (30 days)' },
        included: true,
      },
      {
        label: { bn: 'পূর্ণ Browser Call Center, Auto Call ও কল রেকর্ড', en: 'Full Browser Call Center, Auto Call & recordings' },
        included: true,
      },
      {
        label: { bn: 'Facebook Page AI Reply, Stock guard ও গণনা যাচাই', en: 'Facebook Page AI Reply, stock guard & math check' },
        included: true,
      },
      {
        label: { bn: 'WooCommerce custom status mapping ও পুরনো order sync', en: 'WooCommerce custom status mapping & past order sync' },
        included: true,
      },
      {
        label: { bn: 'Courier প্রাইভেট ডেটা ভল্ট ও Return ক্ষতি হিসাব', en: 'Private courier data vault & return loss tracking' },
        included: true,
      },
      {
        label: { bn: 'সম্পূর্ণ POS, Purchase, SMS ও ম্যানেজমেন্ট রিপোর্ট', en: 'Complete POS, Purchase, SMS & management reports' },
        included: true,
      },
    ],
  },
  {
    id: 'enterprise-entry-wallet',
    name: 'Enterprise Entry Wallet',
    priceBdt: 6000,
    points: 4400,
    validityType: 'yearly',
    validityDays: 365,
    validityLabel: { bn: '১২ মাস', en: '12 months' },
    hasCallCenter: true,
    tierGroup: 'enterprise',
    summary: {
      bn: 'মাসে reset হওয়ার চিন্তা ছাড়াই পুরো ১২ মাস ধরে ব্যবহারযোগ্য ৪,৪০০ point-এর ওয়ালেট।',
      en: 'A 12-month wallet of 4,400 points with zero 30-day reset pressure.',
    },
    adminFeatureList: [
      {
        label: { bn: 'পুরো ১২ মাস মেয়াদ (মাস শেষে point reset হয় না)', en: 'Full 12-month validity (points never reset monthly)' },
        included: true,
      },
      {
        label: { bn: 'Browser Call Center, Auto Call (1/2) ও Recording', en: 'Browser Call Center, Auto Call (1/2) & Recordings' },
        included: true,
      },
      {
        label: { bn: 'Facebook Page AI Reply ও মালিকের approval নিয়ম', en: 'Facebook Page AI Reply with seller approval rules' },
        included: true,
      },
      {
        label: { bn: '৫টি Courier সংযোগ, Storefront, WooCommerce ও POS', en: 'All 5 Couriers, Storefront, WooCommerce & POS' },
        included: true,
      },
      {
        label: { bn: 'Meta Ads, Pixel, Conversions API ও লাভ-ক্ষতি খাতা', en: 'Meta Ads, Pixel, Conversions API & profit ledger' },
        included: true,
      },
      {
        label: { bn: 'আলাদা Staff login, permission ও দৈনিক-মাসিক রিপোর্ট', en: 'Separate Staff logins, permissions & daily/monthly reports' },
        included: true,
      },
    ],
  },
];

export const FEATURES: FeatureItem[] = [
  {
    id: 'orders',
    index: '01',
    title: { bn: 'Order এক জায়গায়', en: 'All orders in one list' },
    summary: {
      bn: 'Facebook Page, নিজের website, হাতে লেখা order, দোকানের POS, সব order এক list-এ। Status list থেকেই বদলানো যায়: Pending, Ready to Ship, Shipped, Delivered, Returned, Cancelled। Invoice আর sticker print, barcode।',
      en: 'Facebook Page, your own website, manual entries, and shop POS, every order lands in one list. Change status directly (Pending, Ready to Ship, Shipped, Delivered, Returned, Cancelled) and print invoices, stickers, and barcodes.',
    },
  },
  {
    id: 'success-rate',
    index: '02',
    title: { bn: 'Fake order ধরার ব্যবস্থা (Success Rate)', en: 'Fake order check (Success Rate)' },
    summary: {
      bn: 'Order এলেই customer-এর নম্বর ধরে seller-এর নিজের courier account-এ দেখা হয় সে আগে কয়টা parcel নিয়েছে আর কয়টা ফেরত দিয়েছে। Order-এর পাশেই success rate দেখা যায়। ভালো rate হলে order নিজে থেকে Ready to Ship হয়ে যেতে পারে।',
      en: 'As soon as an order arrives, the customer phone is checked against your own courier account history to show delivered vs. returned parcels right next to the order. High-rate orders can automatically move to Ready to Ship.',
    },
    honestNote: {
      bn: 'এটা seller-এর নিজের courier account-এর data, অন্য কারো data শেয়ার হয় না।',
      en: 'Uses only your own courier account data, never shared with any other seller.',
    },
  },
  {
    id: 'courier',
    index: '03',
    title: { bn: 'Courier dashboard থেকেই', en: 'Courier booking from dashboard' },
    summary: {
      bn: 'Pathao, Steadfast, Paperfly, Carrybee, RedX: seller নিজের account connect করে, order list থেকেই parcel পাঠায়। Delivered/Returned status নিজে থেকে আসে, panel-এ গিয়ে দেখতে হয় না।',
      en: 'Connect your own Pathao, Steadfast, Paperfly, Carrybee, or RedX account and dispatch directly from the order list. Delivered and Returned statuses sync back automatically.',
    },
  },
  {
    id: 'call-center',
    index: '04',
    title: { bn: 'Call Center', en: 'Browser Call Center' },
    summary: {
      bn: 'Browser থেকেই customer-কে call, আলাদা phone লাগে না। Call-এর সময় customer-এর order, ঠিকানা, আগের ইতিহাস সামনে খুলে যায়। Incoming call browser-এ বাজে, না ধরলে Missed Calls-এ থাকে। Auto call: order এলে customer-এর কাছে call যায়, 1 চাপলে confirm, 2 চাপলে cancel। প্রতিটা call-এর record আর recording থাকে। Timer শুধু customer ধরার পর চলে।',
      en: 'Call customers straight from your browser without a separate phone. Their order, address, and history open automatically. Incoming calls ring in browser, missed calls are logged, and auto-call lets customers press 1 to confirm or 2 to cancel. Every call is recorded and timer starts only after pickup.',
    },
    honestNote: {
      bn: 'Call Center Growth আর Enterprise pack-এ আছে, call-এর minute আর নিজের নম্বর আলাদা করে নিতে হয়।',
      en: 'Call Center is included in Growth and Enterprise packs; call minutes and your own number are billed separately.',
    },
  },
  {
    id: 'ai-reply',
    index: '05',
    title: { bn: 'AI message reply', en: 'AI message & comment reply' },
    summary: {
      bn: 'Facebook Page-এর message আর comment এক inbox-এ। দাম, delivery charge, stock আছে কিনা, AI আসল inventory দেখে উত্তর দেয়, বানিয়ে বলে না। Stock শেষ হলে order নেয় না। টাকার হিসাব পাঠানোর আগে আবার মিলিয়ে দেখে। Seller নিজের দোকানের নিয়ম শিখিয়ে দিতে পারে, আগের chat পড়ে AI নিয়ম সাজেশন দেয়, কিন্তু seller approve না করলে কিছুই চালু হয় না। মানুষ যেকোনো সময় মাঝখানে ঢুকতে পারে।',
      en: 'Facebook Page messages and comments in one inbox. AI checks real inventory for price, delivery charge, and stock, never invents answers, refuses orders when out of stock, and double-checks totals before sending. You teach your shop rules and approve every suggestion; a human can step in anytime.',
    },
  },
  {
    id: 'storefront',
    index: '06',
    title: { bn: 'নিজের website (Storefront)', en: 'Your own website (Storefront)' },
    summary: {
      bn: 'Website না থাকলে এখান থেকেই দোকানের website বানানো যায়, নিজের linkসহ। Product inventory থেকেই আসে, COD checkout, order সরাসরি dashboard-এ।',
      en: 'No website yet? Launch your own shop storefront with your own link right from Scalenow Bd. Products sync from inventory with COD checkout straight into your dashboard.',
    },
  },
  {
    id: 'woocommerce',
    index: '07',
    title: { bn: 'WordPress/WooCommerce connect', en: 'WordPress / WooCommerce connect' },
    summary: {
      bn: 'Website থাকলে শুধু site-এর link দিলেই হয়, এক click-এ Approve। কোনো plugin বসাতে হয় না, key copy করতে হয় না। পুরনো order কত দিনের আনবে সেটা জিজ্ঞেস করে নেয়। Seller-এর নিজের custom status (যেমন Call Confirmed, Shipping) আমাদের সঙ্গে মিলিয়ে দেওয়া যায়।',
      en: 'Already have a WooCommerce site? Just paste your site link and approve in one click, no plugin install, no API key copying. Choose how many days of past orders to sync and map your custom order statuses.',
    },
  },
  {
    id: 'ads',
    index: '08',
    title: { bn: 'Ads-এর হিসাব', en: 'Meta Ads tracking' },
    summary: {
      bn: 'Meta ad account connect করলে কত টাকা খরচ, কত order, কত লাভ, সব এক জায়গায়। Pixel আর Conversions API বসানোর জায়গা আছে, ধাপে ধাপে linkসহ নির্দেশনা page-এর ভিতরেই।',
      en: 'Connect your Meta ad account to see ad spend, orders, and actual profit together. Built-in Pixel and Conversions API setup with step-by-step guided instructions.',
    },
  },
  {
    id: 'accounts',
    index: '09',
    title: { bn: 'টাকার হিসাব', en: 'Profit & accounting' },
    summary: {
      bn: 'লাভ-ক্ষতি, খরচ, courier-এর টাকা, return-এর ক্ষতি, stock-এর দাম, মাস শেষে হিসাব মেলাতে বসতে হয় না।',
      en: 'Profit and loss, expenses, courier receivables, return losses, and inventory value, always tallied without month-end guesswork.',
    },
  },
  {
    id: 'stock-staff',
    index: '10',
    title: { bn: 'Stock আর staff', en: 'Stock & staff control' },
    summary: {
      bn: 'Product, variant, branch অনুযায়ী stock, কমে গেলে সতর্কবার্তা, purchase। Staff-এর আলাদা login, কে কি দেখতে পারবে সেটা মালিক ঠিক করে দেয়।',
      en: 'Track stock by product, variant, and branch with low-stock alerts and purchase records. Separate staff logins with owner-controlled permissions.',
    },
  },
];

export const REGISTER_STEPS: RegisterStepItem[] = [
  {
    step: 1,
    title: { bn: 'Pack বাছাই', en: 'Choose a pack' },
    description: {
      bn: 'কোন pack নেবেন সেটা বেছে নিন। তখনই টাকা দিতে হয় না।',
      en: 'Pick the point pack that fits your monthly orders. No payment needed yet.',
    },
  },
  {
    step: 2,
    title: { bn: 'Account খোলা', en: 'Create account' },
    description: {
      bn: 'নাম, দোকানের নাম, email, mobile নম্বর আর password দিয়ে account খুলুন।',
      en: 'Register with your name, shop name, email, mobile number, and password.',
    },
  },
  {
    step: 3,
    title: { bn: 'আমাদের টিম approve করে', en: 'Team verification' },
    description: {
      bn: 'Account খুললেই সব চালু হয় না, আসল দোকান কিনা দেখে আমাদের টিম approve করে।',
      en: 'Every shop is reviewed by our team before activation so the platform stays trusted.',
    },
  },
  {
    step: 4,
    title: { bn: 'টাকা দেওয়া', en: 'Pay via bKash or Nagad' },
    description: {
      bn: 'bKash বা Nagad-এ পাঠিয়ে TrxID দিলেই হয়, card লাগে না। Approve হলেই point জমা হয়।',
      en: 'Send via bKash or Nagad and submit your TrxID, no card required. Points credit upon approval.',
    },
  },
  {
    step: 5,
    title: { bn: 'দোকান সাজানো', en: 'Connect & start' },
    description: {
      bn: 'Website থাকলে connect করুন, না থাকলে এখান থেকেই বানান। তারপর courier connect করে কাজ শুরু।',
      en: 'Connect your WooCommerce site or build your storefront here, link your courier, and go live.',
    },
  },
];

export const FAQS: FaqItem[] = [
  {
    id: 'point-deduct',
    question: { bn: 'Point কখন কাটে?', en: 'When is a point deducted?' },
    answer: {
      bn: 'এটা মাসের ভাড়া না, point-এর pack। একটা নতুন order system-এ ঢুকলেই ১ point কাটে।',
      en: 'This is a point pack, not a flat monthly rent. Exactly 1 point is deducted when a new order enters the system.',
    },
  },
  {
    id: 'cancel-return',
    question: { bn: 'Order cancel বা return হলে point কি ফেরত পাওয়া যায়?', en: 'Are points refunded if an order is cancelled or returned?' },
    answer: {
      bn: 'না, order cancel বা return হলেও point ফেরত হয় না। আমরা বিষয়টা শুরু থেকেই পরিষ্কার করে বলে রাখি।',
      en: 'No. Points are not refunded if an order is cancelled or returned. We keep this rule transparent upfront.',
    },
  },
  {
    id: 'monthly-yearly',
    question: { bn: 'Monthly আর yearly pack-এর তফাত কি?', en: 'What is the difference between Monthly and Yearly packs?' },
    answer: {
      bn: 'Monthly pack-এর point ৩০ দিন পর reset হয়, বাকি থাকলে পরের মাসে জমে না। আর Enterprise Entry Wallet-এর point পুরো ১২ মাস থাকে।',
      en: 'Monthly pack points reset after 30 days and do not roll over. Enterprise Entry Wallet points remain valid for 12 full months.',
    },
  },
  {
    id: 'points-zero',
    question: { bn: 'Point শেষ হয়ে গেলে কি হয়?', en: 'What happens when points run out?' },
    answer: {
      bn: 'Point শেষ হলেও dashboard দেখা যায় এবং কিছুই মুছে যায় না। শুধু top-up না করা পর্যন্ত নতুন order আর কাজ থেমে থাকে। আপনার নিজের WooCommerce site-এর order কখনো আটকানো হয় না।',
      en: 'You can still view your dashboard and nothing is ever deleted. New order processing pauses until top-up, and orders on your own WooCommerce site are never blocked.',
    },
  },
  {
    id: 'free-trial',
    question: { bn: 'Free trial কি আছে?', en: 'Is there a free trial?' },
    answer: {
      bn: 'Free trial নাই। তবে প্রথম কেনাকাটা ৭ দিনের মধ্যে refund করা যায় যদি কাজে না লাগে।',
      en: 'There is no free trial, but your first purchase is eligible for a refund within 7 days if it does not work for your shop.',
    },
  },
  {
    id: 'onboarding-fee',
    question: { bn: 'Onboarding fee কি?', en: 'What is the onboarding fee?' },
    answer: {
      bn: 'প্রথমবার শুরু করার সময় এককালীন ৳১,০০০ one-time onboarding fee আছে।',
      en: 'There is a one-time onboarding fee of ৳1,000 when getting started for the first time.',
    },
  },
  {
    id: 'no-website',
    question: { bn: 'আমার নিজের website না থাকলে কি হবে?', en: 'What if I do not have a website?' },
    answer: {
      bn: 'সমস্যা নাই। Scalenow Bd থেকেই নিজের linkসহ দোকানের website (Storefront) বানানো যায়। Product inventory থেকেই আসবে এবং COD order সরাসরি dashboard-এ ঢুকবে।',
      en: 'No problem. You can build your own storefront with your own link right inside Scalenow Bd. Products sync from inventory and COD orders arrive directly in your dashboard.',
    },
  },
  {
    id: 'wordpress-plugin',
    question: { bn: 'WordPress/WooCommerce থাকলে কি plugin বসাতে হবে?', en: 'Do I need to install a plugin for WordPress/WooCommerce?' },
    answer: {
      bn: 'না, কোনো plugin বসাতে হয় না এবং কোনো key copy করতে হয় না। শুধু আপনার site-এর link দিলেই এক click-এ Approve করে connect করা যায়।',
      en: 'No plugin installation and no API key copying required. Just enter your site link and approve in one click.',
    },
  },
  {
    id: 'courier-payment',
    question: { bn: 'Courier-এর delivery charge কে দেয়?', en: 'Who pays the courier delivery charges?' },
    answer: {
      bn: 'Seller-এর নিজের courier account (Pathao, Steadfast, Paperfly, Carrybee, RedX) connect করা থাকে, তাই parcel-এর charge সরাসরি courier-কেই দিতে হয়।',
      en: 'You connect your own courier account (Pathao, Steadfast, Paperfly, Carrybee, RedX), so parcel delivery charges are settled directly with your courier.',
    },
  },
  {
    id: 'call-center-pack',
    question: { bn: 'Call Center কোন কোন pack-এ আছে?', en: 'Which packs include Call Center?' },
    answer: {
      bn: 'Call Center Growth (Basic, Plus, Pro) আর Enterprise Entry Wallet pack-এ আছে। Call-এর minute আর নিজের নম্বর আলাদা করে নিতে হয়।',
      en: 'Call Center is available on Growth (Basic, Plus, Pro) and Enterprise Entry Wallet packs. Call minutes and your own number are obtained separately.',
    },
  },
  {
    id: 'payment-method',
    question: { bn: 'টাকা কিভাবে দেবো? Card কি লাগবে?', en: 'How do I pay? Do I need a bank card?' },
    answer: {
      bn: 'Card লাগে না। bKash বা Nagad-এ টাকা পাঠিয়ে TrxID দিলেই হয়, approve হলেই point জমা হয়ে যায়।',
      en: 'No card needed. Simply pay via bKash or Nagad and submit the TrxID, and points are added once approved.',
    },
  },
  {
    id: 'data-privacy',
    question: { bn: 'আমার customer বা courier data কি অন্য seller দেখতে পারবে?', en: 'Can any other seller see my customer or courier data?' },
    answer: {
      bn: 'একদম না। Success rate বা order-এর সব তথ্য আপনার নিজের account-এর data, অন্য কারো সঙ্গে কখনো শেয়ার হয় না।',
      en: 'Never. Customer success rates and order records come strictly from your own account and are never shared with any other seller.',
    },
  },
];

export const LEGAL_FOOTER = {
  brand: 'Scalenow Bd',
  address:
    'Ward No-07, Pekherchar, Barurbat, Post Office: Pekherchar, Narsingdi Sadar, Narsingdi 1600, Bangladesh',
  phone: 'Phone: +8801410033782',
  copyright: '© 2026 Scalenow Bd',
} as const;

export const NAV_ITEMS = [
  { id: 'features', href: '#features', label: { bn: 'Feature', en: 'Features' } },
  { id: 'how-it-works', href: '#how-it-works', label: { bn: 'কিভাবে কাজ করে', en: 'How it works' } },
  { id: 'packages', href: '#packages', label: { bn: 'Package', en: 'Packages' } },
  { id: 'faq', href: '#faq', label: { bn: 'প্রশ্নোত্তর', en: 'FAQ' } },
] as const;

export const HEADER_COPY = {
  login: { bn: 'Log in', en: 'Log in' },
  openShop: { bn: 'দোকান খুলুন', en: 'Open your shop' },
  menuOpen: { bn: 'মেনু খুলুন', en: 'Open menu' },
  menuClose: { bn: 'মেনু বন্ধ করুন', en: 'Close menu' },
} as const;

export const HERO_COPY = {
  kicker: {
    bn: 'বাংলাদেশের F-commerce seller-দের operational dashboard',
    en: 'Operational dashboard for F-commerce sellers in Bangladesh',
  },
  headlineTop: {
    bn: 'Order, call, courier আর হিসাব,',
    en: 'Orders, calls, couriers & profit,',
  },
  headlineAccent: {
    bn: 'পুরো ব্যবসা এক dashboard-এ',
    en: 'your whole shop in one dashboard',
  },
  subline: {
    bn: 'Facebook Page আর নিজের website-এর সব COD order সামলান, নিজের courier data দেখে fake order চিনুন, browser থেকেই call আর AI reply চালান।',
    en: 'Manage every Facebook Page and website COD order, spot fake orders from your own courier history, and run browser calls and inventory-aware AI replies.',
  },
  primaryCta: { bn: 'দোকান খুলুন', en: 'Open your shop' },
  secondaryCta: { bn: 'Package দেখুন', en: 'See packages' },
  honestLine: {
    bn: ['Card লাগে না', 'bKash বা Nagad-এ পরিশোধ', '৭ দিনের মধ্যে প্রথম purchase refund'],
    en: ['No card needed', 'Pay with bKash or Nagad', '7-day first-purchase refund'],
  },
  liveControlHint: {
    bn: 'নিচের যেকোনো ধাপে click করে dashboard-এ দেখুন',
    en: 'Click any stage to inspect it live on the desk',
  },
} as const;

// Live admin data replaces price/points/validity/features; design copy above is only presentation.
export let PACKAGES: PackagePlan[] = DESIGN_PACKAGES;
export function configureLandingData(serverPacks:any[]=[], onboardingFee?:number, pointsPerOrder?:number){ if(pointsPerOrder) POINTS_PER_ORDER=pointsPerOrder;
 if(typeof onboardingFee==='number'){ONBOARDING_FEE_BDT=onboardingFee;
  const faq=FAQS.find(f=>f.id==='onboarding-fee'); if(faq){faq.answer.bn=faq.answer.bn.replace(/৳[০-৯,]+/,'৳'+String(onboardingFee.toLocaleString('en-US')).replace(/\d/g,d=>'০১২৩৪৫৬৭৮৯'[+d]));faq.answer.en=faq.answer.en.replace(/৳[0-9,]+/,'৳'+onboardingFee.toLocaleString('en-US'));}}
 if(!serverPacks?.length) return;
 const slug=(n:string)=>n.toLowerCase().trim().replace(/[^a-z0-9]+/g,'-').replace(/^-|-$/g,'');
 PACKAGES=serverPacks.map((sp:any)=>{
  const d=DESIGN_PACKAGES.find(x=>x.id===slug(sp.name)||x.name.toLowerCase()===String(sp.name).toLowerCase());
  // A custom-days pack is a cycle pack (points reset after its own
  // days, TokenService::purchase), never a yearly wallet - only
  // yearly_wallet is yearly. Call Center comes from the pack's real
  // has_call_center, the same value RegisterStudio shows.
  const yearly=sp.validity_type==='yearly_wallet'; const custom=sp.validity_type==='custom'; const has=!!sp.has_call_center;
  const days=Number(sp.validity_days)>0?Number(sp.validity_days):(yearly?365:30);
  const vType=yearly?'yearly':custom?'custom':'monthly';
  const vLabel=custom?{bn:'Custom · '+String(days).replace(/\d/g,c=>'০১২৩৪৫৬৭৮৯'[+c])+' দিন',en:'Custom · '+days+' days'}:yearly?{bn:'১২ মাস',en:'12 months'}:{bn:'৩০ দিন',en:'30 days'};
  const base:PackagePlan=d?{...d,adminFeatureList:d.adminFeatureList.map(f=>/Call Center/i.test(f.label.en)?{...f,included:has}:f)}:{
   id:slug(sp.name)||String(sp.id),name:sp.name,priceBdt:0,points:0,validityType:vType,validityDays:days,
   validityLabel:vLabel,hasCallCenter:has,tierGroup:yearly?'enterprise':'growth',
   summary:{bn:sp.name,en:sp.name},adminFeatureList:(sp.feature_labels||[]).map((x:string)=>({label:{bn:x,en:x},included:true}))};
  if(d){ const bn=(n:number)=>String(n.toLocaleString('en-US')).replace(/\d/g,c=>'০১২৩৪৫৬৭৮৯'[+c]);
   const fix=(t:string,bangla:boolean)=>t.split(bangla?bn(d.points):d.points.toLocaleString('en-US')).join(bangla?bn(Number(sp.credits)):Number(sp.credits).toLocaleString('en-US'))
     .replace(bangla?/৳[০-৯]+\.[০-৯]+/g:/৳[0-9]+\.[0-9]+/g,(bangla?'৳'+bn(Math.floor(Number(sp.price_bdt)/Math.max(1,Number(sp.credits))))+'.'+bn(Math.round((Number(sp.price_bdt)/Math.max(1,Number(sp.credits))%1)*100)).padStart(2,'০'):'৳'+(Number(sp.price_bdt)/Math.max(1,Number(sp.credits))).toFixed(2)));
   base.summary={bn:fix(base.summary.bn,true),en:fix(base.summary.en,false)};
   base.adminFeatureList=base.adminFeatureList.map(f=>({...f,label:{bn:fix(f.label.bn,true),en:fix(f.label.en,false)}})); }
  if(Array.isArray(sp.custom_features) && sp.custom_features.length > 0){
   const extras = sp.custom_features.filter((x:any)=>typeof x==='string' && x.trim()!=='').map((x:string)=>({label:{bn:x.trim(),en:x.trim()},included:true}));
   if(extras.length>0){
    const existing = new Set(base.adminFeatureList.map(f=>f.label.en.toLowerCase()));
    base.adminFeatureList = [...base.adminFeatureList, ...extras.filter(e=>!existing.has(e.label.en.toLowerCase()))];
   }
  }
  return {...base,dbId:sp.id,name:sp.name,priceBdt:Number(sp.price_bdt),points:Number(sp.credits),validityType:vType,validityDays:days,
   validityLabel:vLabel,hasCallCenter:has};
 });
}
