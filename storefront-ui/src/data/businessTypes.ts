import type {
  ActiveBusinessTypeId,
  BusinessTypeDefinition,
  CategoryItem,
  PageConfig,
  PageId,
  ProductItem,
  PromoBannerItem,
  SectionConfig,
  SectionId,
  StoreConfig,
  TestimonialItem,
  WhyChooseItem,
} from '../types/store';
import { DEFAULT_SECTION_ORDER } from './templates';
import fashionHeroImg from '../assets/images/fashion_hero_banner_1798366458411.jpg';
import fashionShowcaseImg from '../assets/images/fashion_product_showcase_1798366459901.jpg';
import fashionAccessoriesImg from '../assets/images/fashion_promo_accessories_1798366461006.jpg';
import ecomHeroImg from '../assets/images/ecommerce_hero_banner_1798366459296.jpg';
import ecomGadgetsImg from '../assets/images/ecommerce_gadgets_showcase_1798366460102.jpg';
import ecomHomeBeautyImg from '../assets/images/ecommerce_home_beauty_1798366460059.jpg';

const IMAGES = {
  fashionHero: fashionHeroImg,
  fashionShowcase: fashionShowcaseImg,
  fashionAccessories: fashionAccessoriesImg,
  ecomHero: ecomHeroImg,
  ecomGadgets: ecomGadgetsImg,
  ecomHomeBeauty: ecomHomeBeautyImg,
};

export const BUSINESS_TYPES: BusinessTypeDefinition[] = [
  {
    id: 'fashion',
    name: { en: 'Fashion & Clothing', bn: 'ফ্যাশন ও পোশাক' },
    tagline: {
      en: 'Apparel, ethnic wear, footwear & accessories',
      bn: 'পোশাক, পাঞ্জাবি, শাড়ি, জুতা ও এক্সেসরিজ',
    },
    description: {
      en: 'Built for clothing brands and boutiques with size & color selectors, editorial lookbook heroes, and curated seasonal collections.',
      bn: 'ফ্যাশন ব্র্যান্ড ও বুটিকের জন্য তৈরি — সাইজ ও কালার অপশন, লুকবুক ব্যানার এবং কালেকশন শোকেসসহ।',
    },
    available: true,
    previewImage: IMAGES.fashionHero,
    sampleTags: {
      en: ['Panjabi', 'Saree', 'Three-piece', 'T-shirt', 'Shoes'],
      bn: ['পাঞ্জাবি', 'শাড়ি', 'থ্রি-পিস', 'টি-শার্ট', 'জুতা'],
    },
    defaultTheme: {
      primaryColor: '#0F766E',
      secondaryColor: '#0F172A',
      fontFamily: 'Plus Jakarta Sans',
    },
    defaultSubdomain: 'noorloom',
  },
  {
    id: 'ecommerce',
    name: { en: 'General E-commerce', bn: 'জেনারেল ই-কমার্স' },
    tagline: {
      en: 'Electronics, home living, beauty, grocery & gadgets',
      bn: 'ইলেকট্রনিক্স, হোম লিভিং, বিউটি, গ্রোসারি ও গ্যাজেট',
    },
    description: {
      en: 'Designed for multi-category retail shops with fast category filtering, flash offer rows, and clear trust highlights.',
      bn: 'মাল্টি-ক্যাটাগরি অনলাইন শপের জন্য তৈরি — দ্রুত সার্চ, ডিসকাউন্ট অফার ও ক্যাটাগরি ফিল্টারসহ।',
    },
    available: true,
    previewImage: IMAGES.ecomHero,
    sampleTags: {
      en: ['Electronics', 'Home', 'Beauty', 'Grocery', 'Gadgets'],
      bn: ['ইলেকট্রনিক্স', 'হোম', 'বিউটি', 'গ্রোসারি', 'গ্যাজেট'],
    },
    defaultTheme: {
      primaryColor: '#4338CA',
      secondaryColor: '#0F172A',
      fontFamily: 'Plus Jakarta Sans',
    },
    defaultSubdomain: 'karkhanamart',
  },
  {
    id: 'restaurant',
    name: { en: 'Restaurant & Cloud Kitchen', bn: 'রেস্টুরেন্ট ও ক্লাউড কিচেন' },
    tagline: {
      en: 'Menus, combos, table booking & live delivery',
      bn: 'ফুড মেনু, কম্বো অফার ও দ্রুত ডেলিভারি',
    },
    description: {
      en: 'Dedicated menu categories, add-on modifiers, and preparation time indicators for food businesses.',
      bn: 'রেস্টুরেন্ট ও ক্লাউড কিচেনের জন্য বিশেষ মেনু এবং ফুড অর্ডারিং টেমপ্লেট আসছে শীঘ্রই।',
    },
    available: false,
    sampleTags: {
      en: ['Menus', 'Add-ons', 'Express Delivery'],
      bn: ['মেনু', 'অ্যাড-অন', 'দ্রুত ডেলিভারি'],
    },
  },
  {
    id: 'pharmacy',
    name: { en: 'Pharmacy & Healthcare', bn: 'ফার্মেসি ও হেলথকেয়ার' },
    tagline: {
      en: 'Prescription upload, wellness & essentials',
      bn: 'প্রেসক্রিপশন আপলোড, ঔষধ ও হেলথ প্রোডাক্ট',
    },
    description: {
      en: 'Built-in prescription upload flow, generic search, and refill reminders for licensed pharmacies.',
      bn: 'ফার্মেসি ও হেলথকেয়ার শপের জন্য প্রেসক্রিপশন আপলোড ও মেডিসিন ক্যাটালগ আসছে শীঘ্রই।',
    },
    available: false,
    sampleTags: {
      en: ['Prescriptions', 'OTC Care', 'Refills'],
      bn: ['প্রেসক্রিপশন', 'হেলথকেয়ার', 'রিফিল'],
    },
  },
];

function buildEssentialPages(
  storeNameEn: string,
  storeNameBn: string,
  email: string,
  phone: string,
  addressEn: string,
  addressBn: string,
  categoryDescEn: string,
  categoryDescBn: string
): Record<PageId, PageConfig> {
  return {
    about: {
      id: 'about',
      content: {
        en: {
          title: `About ${storeNameEn}`,
          subtitle: `Crafted quality and everyday reliability for shoppers across Bangladesh.`,
          body: `${storeNameEn} was founded in Dhaka with a straightforward mission: bring thoughtfully curated ${categoryDescEn} directly to your doorstep without inflated middleman markups.\n\nEvery item in our catalog is inspected before dispatch. We partner with verified local artisans and trusted distributors so you receive genuine products with clear pricing in Bangladeshi Taka (৳).\n\nWhether you are ordering from Dhaka Metro or outside Dhaka, our fulfillment team packs every order with care and keeps you informed from confirmation to delivery.`,
        },
        bn: {
          title: `${storeNameBn} সম্পর্কে`,
          subtitle: `সারাদেশে মানসম্মত পণ্য ও নির্ভরযোগ্য অনলাইন শপিং অভিজ্ঞতা।`,
          body: `${storeNameBn} ঢাকায় প্রতিষ্ঠিত একটি আধুনিক অনলাইন স্টোর, যার মূল লক্ষ্য হলো ন্যায্য মূল্যে খাঁটি ও মানসম্মত ${categoryDescBn} সরাসরি আপনার দোরগোড়ায় পৌঁছে দেওয়া।\n\nআমাদের প্রতিটি পণ্য ডেলিভারির আগে মান যাচাই করা হয়। দেশীয় কারিগর ও বিশ্বস্ত সরবরাহকারীদের সাথে কাজ করে আমরা নিশ্চিত করি প্রতিটি পণ্যের আসল মান।\n\nঢাকা কিংবা ঢাকার বাইরে — যেকোনো প্রান্ত থেকে অর্ডার করুন নিশ্চিন্তে, ক্যাশ অন ডেলিভারি ও দ্রুত কুরিয়ার সুবিধাসহ।`,
        },
      },
    },
    privacy: {
      id: 'privacy',
      content: {
        en: {
          title: 'Privacy Policy',
          subtitle: 'How we collect, protect, and use your order information.',
          body: `At ${storeNameEn}, we respect your privacy and collect only the details needed to process and deliver your orders safely.\n\nInformation We Collect:\n• Contact details such as your name, mobile number, email, and delivery address.\n• Order history and preferred items to help improve your shopping experience.\n\nHow We Use Your Information:\n• Confirming orders, coordinating courier deliveries, and sending SMS or email updates.\n• Providing responsive customer support for returns, exchanges, or sizing help.\n\nWe never sell or rent your personal data to third-party marketers.`,
        },
        bn: {
          title: 'গোপনীয়তা নীতি',
          subtitle: 'আমরা কীভাবে আপনার ব্যক্তিগত তথ্য সুরক্ষিত ও ব্যবহার করি।',
          body: `${storeNameBn} আপনার ব্যক্তিগত তথ্যের গোপনীয়তাকে সর্বোচ্চ গুরুত্ব দেয়। শুধুমাত্র অর্ডার প্রক্রিয়াকরণ ও ডেলিভারির জন্য প্রয়োজনীয় তথ্য সংগ্রহ করা হয়।\n\nআমরা যে তথ্য সংগ্রহ করি:\n• আপনার নাম, মোবাইল নম্বর, ইমেইল এবং ডেলিভারি ঠিকানা।\n• অর্ডারের বিবরণ যাতে দ্রুত সাপোর্ট ও সঠিক পণ্য পৌঁছে দেওয়া যায়।\n\nতথ্যের ব্যবহার:\n• অর্ডার কনফার্মেশন, কুরিয়ার ডেলিভারি ও গ্রাহক সেবার জন্য।\n• আমরা কখনোই আপনার তথ্য তৃতীয় পক্ষের কাছে বিক্রি বা শেয়ার করি না।`,
        },
      },
    },
    refund: {
      id: 'refund',
      content: {
        en: {
          title: 'Refund Policy',
          subtitle: 'Clear, hassle-free 7-day return and refund guarantee.',
          body: `If an item arrives damaged, defective, or different from what you ordered, you are eligible for a full refund or free replacement within 7 days of delivery.\n\nEligibility:\n• Items must be unused, unwashed, and in original packaging with tags intact.\n• Share a quick photo of the issue with our support team within 48 hours of receiving the parcel.\n\nRefund Timeline:\n• Mobile wallet (bKash / Nagad) refunds are processed within 2–3 business days after inspection.\n• Bank or card refunds take 5–7 working days depending on your issuer.`,
        },
        bn: {
          title: 'রিফান্ড নীতি',
          subtitle: '৭ দিনের মধ্যে সহজ রিটার্ন ও রিফান্ড সুবিধা।',
          body: `পণ্যটি যদি ক্ষতিগ্রস্ত, ত্রুটিপূর্ণ বা অর্ডারকৃত পণ্যের সাথে অমিল হয়, তবে ডেলিভারির ৭ দিনের মধ্যে আপনি সম্পূর্ণ রিফান্ড বা ফ্রি এক্সচেঞ্জ পাবেন।\n\nশর্তাবলী:\n• পণ্যটি অব্যবহৃত এবং মূল প্যাকেজিং ও ট্যাগসহ থাকতে হবে।\n• পার্সেল পাওয়ার ৪৮ ঘণ্টার মধ্যে আমাদের সাপোর্ট টিমকে জানাতে হবে।\n\nরিফান্ডের সময়সীমা:\n• বিকাশ বা নগদের মাধ্যমে ২–৩ কর্মদিবসের মধ্যে রিফান্ড সম্পন্ন হয়।\n• ব্যাংক বা কার্ড রিফান্ডে ৫–৭ কর্মদিবস সময় লাগতে পারে।`,
        },
      },
    },
    cancellation: {
      id: 'cancellation',
      content: {
        en: {
          title: 'Cancellation Policy',
          subtitle: 'Flexible order cancellation before courier dispatch.',
          body: `You may cancel your order free of charge at any time before it is handed over to our delivery partner.\n\nHow to Cancel:\n• Message our support team or call ${phone} with your Order ID.\n• Orders canceled prior to dispatch are refunded in full if prepaid.\n\nOnce an order is out for delivery, standard return guidelines apply upon receipt.`,
        },
        bn: {
          title: 'বাতিলকরণ নীতি',
          subtitle: 'ডেলিভারির আগে সহজেই অর্ডার বাতিল করার সুবিধা।',
          body: `পণ্যটি কুরিয়ারে হস্তান্তর করার আগে যেকোনো সময় কোনো চার্জ ছাড়াই আপনি আপনার অর্ডার বাতিল করতে পারবেন।\n\nবাতিল করার নিয়ম:\n• আপনার অর্ডার আইডি সহ আমাদের সাপোর্টে মেসেজ করুন অথবা ${phone} নম্বরে কল করুন।\n• অগ্রিম পেমেন্ট করা থাকলে ডিসপ্যাচের আগে বাতিল হলে সম্পূর্ণ টাকা ফেরত দেওয়া হবে।`,
        },
      },
    },
    terms: {
      id: 'terms',
      content: {
        en: {
          title: 'Terms & Conditions',
          subtitle: 'Clear terms governing orders, pricing, and delivery.',
          body: `By placing an order on ${storeNameEn}, you agree to the following terms:\n\n1. Pricing & Availability: All prices are listed in Bangladeshi Taka (৳) and include applicable VAT unless stated otherwise.\n2. Delivery Timeframes: Inside Dhaka deliveries typically arrive within 24–48 hours; outside Dhaka deliveries arrive within 3–5 business days.\n3. Product Accuracy: We photograph and describe every product honestly; minor color variations may occur due to screen settings.`,
        },
        bn: {
          title: 'শর্তাবলী',
          subtitle: 'অর্ডার, মূল্য এবং ডেলিভারি সংক্রান্ত নিয়মাবলী।',
          body: `${storeNameBn} থেকে অর্ডার করার মাধ্যমে আপনি নিচের শর্তগুলোতে সম্মত হচ্ছেন:\n\n১. মূল্য ও স্টক: সকল পণ্যের দাম বাংলাদেশী টাকায় (৳) প্রদর্শিত।\n২. ডেলিভারি সময়: ঢাকার ভেতরে ২৪–৪৮ ঘণ্টা এবং ঢাকার বাইরে ৩–৫ কর্মদিবসের মধ্যে ডেলিভারি সম্পন্ন হয়।\n৩. পণ্যের বিবরণ: স্ক্রিনের আলোর পার্থক্যের কারণে রঙের সামান্য তারতম্য হতে পারে।`,
        },
      },
    },
    help: {
      id: 'help',
      content: {
        en: {
          title: 'Help & Support',
          subtitle: 'Our Dhaka customer care team is here 7 days a week, 9 AM – 10 PM.',
          body: `Have a question about sizing, delivery tracking, bulk orders, or returns? Reach out to our team directly using the contact details below and we will respond within 2 hours during business hours.`,
        },
        bn: {
          title: 'সহায়তা ও সাপোর্ট',
          subtitle: 'সপ্তাহে ৭ দিন সকাল ৯টা থেকে রাত ১০টা পর্যন্ত আমাদের সাপোর্ট টিম আপনার পাশে।',
          body: `পণ্য, সাইজ, ডেলিভারি ট্র্যাকিং বা রিটার্ন সম্পর্কে কোনো প্রশ্ন আছে? নিচের মাধ্যমগুলোতে আমাদের সাথে যোগাযোগ করুন — আমরা দ্রুত সমাধান দিতে প্রস্তুত।`,
        },
      },
      contactEmail: email,
      contactPhone: phone,
      contactAddress: addressEn,
    },
  };
}

function buildFashionPreset(): StoreConfig {
  const categories: CategoryItem[] = [
    { id: 'men', name: { en: 'Men', bn: 'মেনস' }, itemCount: 24, image: IMAGES.fashionShowcase, objectPosition: 'left center', accentBg: '#F1F5F9' },
    { id: 'women', name: { en: 'Women', bn: 'উইমেন' }, itemCount: 38, image: IMAGES.fashionHero, objectPosition: 'right center', accentBg: '#FEF3C7' },
    { id: 'kids', name: { en: 'Kids', bn: 'কিডস' }, itemCount: 16, image: IMAGES.fashionHero, objectPosition: 'left top', accentBg: '#E0F2FE' },
    { id: 'panjabi', name: { en: 'Panjabi', bn: 'পাঞ্জাবি' }, itemCount: 22, image: IMAGES.fashionShowcase, objectPosition: '20% center', accentBg: '#F3F4F6' },
    { id: 'saree', name: { en: 'Saree', bn: 'শাড়ি' }, itemCount: 29, image: IMAGES.fashionHero, objectPosition: '75% center', accentBg: '#CCFBF1' },
    { id: 'three-piece', name: { en: 'Three-piece', bn: 'থ্রি-পিস' }, itemCount: 19, image: IMAGES.fashionHero, objectPosition: '25% center', accentBg: '#FCE7F3' },
    { id: 't-shirt', name: { en: 'T-shirt', bn: 'টি-শার্ট' }, itemCount: 31, image: IMAGES.fashionAccessories, objectPosition: 'right center', accentBg: '#E2E8F0' },
    { id: 'shoes', name: { en: 'Shoes', bn: 'জুতা' }, itemCount: 14, image: IMAGES.fashionShowcase, objectPosition: 'right center', accentBg: '#FFEDD5' },
    { id: 'accessories', name: { en: 'Accessories', bn: 'এক্সেসরিজ' }, itemCount: 27, image: IMAGES.fashionAccessories, objectPosition: 'left center', accentBg: '#FEF9C3' },
  ];

  const products: ProductItem[] = [
    {
      id: 'f-1',
      name: { en: 'Handloom Muslin Panjabi', bn: 'হ্যান্ডলুম মসলিন পাঞ্জাবি' },
      categoryId: 'panjabi',
      price: 2450,
      originalPrice: 2950,
      discountPercent: 17,
      rating: 4.9,
      reviewsCount: 142,
      image: IMAGES.fashionShowcase,
      objectPosition: '15% center',
      accentBg: '#F8FAFC',
      sizes: ['M', 'L', 'XL', 'XXL'],
      colors: [
        { name: 'Ivory', hex: '#F3EFE6' },
        { name: 'Midnight', hex: '#1E293B' },
        { name: 'Olive', hex: '#4D7C0F' },
      ],
      isSpecialOffer: true,
      isRecentlyViewed: true,
    },
    {
      id: 'f-2',
      name: { en: 'Emerald Zari Silk Saree', bn: 'এমেরাল্ড জরি সিল্ক শাড়ি' },
      categoryId: 'saree',
      price: 5800,
      originalPrice: 7200,
      discountPercent: 19,
      rating: 4.9,
      reviewsCount: 98,
      image: IMAGES.fashionHero,
      objectPosition: '76% center',
      accentBg: '#F0FDFA',
      sizes: ['Free'],
      colors: [
        { name: 'Teal', hex: '#0F766E' },
        { name: 'Maroon', hex: '#881337' },
        { name: 'Gold', hex: '#B45309' },
      ],
      isSpecialOffer: true,
      isRecentlyViewed: true,
    },
    {
      id: 'f-3',
      name: { en: 'Artisan Block-Print Three-Piece', bn: 'ব্লক-প্রিন্ট কটন থ্রি-পিস' },
      categoryId: 'three-piece',
      price: 3150,
      originalPrice: 3750,
      discountPercent: 16,
      rating: 4.8,
      reviewsCount: 74,
      image: IMAGES.fashionHero,
      objectPosition: '22% center',
      accentBg: '#FFFBEB',
      sizes: ['S', 'M', 'L', 'XL'],
      colors: [
        { name: 'Cream', hex: '#F5EFE0' },
        { name: 'Rust', hex: '#9A3412' },
        { name: 'Sage', hex: '#4B6B50' },
      ],
      isSpecialOffer: true,
    },
    {
      id: 'f-4',
      name: { en: 'Handcrafted Leather Tassel Loafers', bn: 'হ্যান্ডক্রাফটেড লেদার লোফার' },
      categoryId: 'shoes',
      price: 3600,
      originalPrice: 4400,
      discountPercent: 18,
      rating: 4.8,
      reviewsCount: 61,
      image: IMAGES.fashionShowcase,
      objectPosition: '88% center',
      accentBg: '#FFF7ED',
      sizes: ['40', '41', '42', '43', '44'],
      colors: [
        { name: 'Cognac', hex: '#92400E' },
        { name: 'Espresso', hex: '#3B2314' },
        { name: 'Black', hex: '#18181B' },
      ],
      isSpecialOffer: true,
      isRecentlyViewed: true,
    },
    {
      id: 'f-5',
      name: { en: 'Structured Saddle Leather Tote', bn: 'স্ট্রাকচার্ড লেদার হ্যান্ডব্যাগ' },
      categoryId: 'accessories',
      price: 4250,
      originalPrice: 5100,
      discountPercent: 17,
      rating: 4.9,
      reviewsCount: 53,
      image: IMAGES.fashionAccessories,
      objectPosition: '32% center',
      accentBg: '#FEFCE8',
      sizes: ['One Size'],
      colors: [
        { name: 'Tan', hex: '#B4723C' },
        { name: 'Obsidian', hex: '#1C1917' },
      ],
      isRecentlyViewed: true,
    },
    {
      id: 'f-6',
      name: { en: 'Heavyweight Indigo Denim Overshirt', bn: 'ইন্ডিগো ডেনিম ওভারশার্ট' },
      categoryId: 'men',
      price: 2190,
      originalPrice: 2690,
      discountPercent: 19,
      rating: 4.7,
      reviewsCount: 84,
      image: IMAGES.fashionAccessories,
      objectPosition: '85% center',
      accentBg: '#EFF6FF',
      sizes: ['S', 'M', 'L', 'XL'],
      colors: [
        { name: 'Indigo', hex: '#1E3A5F' },
        { name: 'Washed Slate', hex: '#475569' },
      ],
    },
    {
      id: 'f-7',
      name: { en: 'Combed Cotton Relaxed Tee', bn: 'কম্বড কটন রিল্যাক্সড টি-শার্ট' },
      categoryId: 't-shirt',
      price: 890,
      originalPrice: 1150,
      discountPercent: 23,
      rating: 4.7,
      reviewsCount: 215,
      image: IMAGES.fashionHero,
      objectPosition: '42% center',
      accentBg: '#F1F5F9',
      sizes: ['S', 'M', 'L', 'XL'],
      colors: [
        { name: 'Navy', hex: '#1E3A8A' },
        { name: 'Terracotta', hex: '#9A3412' },
        { name: 'Sand', hex: '#D6CFC2' },
      ],
    },
    {
      id: 'f-8',
      name: { en: 'Mustard Woven Jamdani Drape', bn: 'মাস্টার্ড জামদানি শাড়ি' },
      categoryId: 'women',
      price: 6400,
      originalPrice: 7500,
      discountPercent: 15,
      rating: 5.0,
      reviewsCount: 47,
      image: IMAGES.fashionShowcase,
      objectPosition: '50% center',
      accentBg: '#FEF3C7',
      sizes: ['Free'],
      colors: [
        { name: 'Ochre', hex: '#A16207' },
        { name: 'Teal', hex: '#115E59' },
      ],
    },
    {
      id: 'f-9',
      name: { en: 'Junior Festive Embroidered Kurta', bn: 'কিডস ফেস্টিভ এমব্রয়ডারি কুর্তা' },
      categoryId: 'kids',
      price: 1450,
      originalPrice: 1800,
      discountPercent: 19,
      rating: 4.8,
      reviewsCount: 39,
      image: IMAGES.fashionHero,
      objectPosition: '32% center',
      accentBg: '#F0F9FF',
      sizes: ['4-5Y', '6-7Y', '8-9Y', '10-11Y'],
      colors: [
        { name: 'Cream', hex: '#F3EFE6' },
        { name: 'Navy', hex: '#1E3A8A' },
      ],
    },
    {
      id: 'f-10',
      name: { en: 'Silk Printed Neckerchief & Shades Set', bn: 'সিল্ক স্কার্ফ ও সানগ্লাস সেট' },
      categoryId: 'accessories',
      price: 1650,
      originalPrice: 2100,
      discountPercent: 21,
      rating: 4.6,
      reviewsCount: 31,
      image: IMAGES.fashionAccessories,
      objectPosition: '58% bottom',
      accentBg: '#FAF5FF',
      sizes: ['One Size'],
      colors: [
        { name: 'Amber Navy', hex: '#C2410C' },
        { name: 'Classic Gold', hex: '#A16207' },
      ],
    },
  ];

  const banners: PromoBannerItem[] = [
    {
      id: 'b-1',
      kicker: { en: 'Festive Edit', bn: 'উৎসব কালেকশন' },
      title: { en: 'Handloom Panjabi & Silk Sarees', bn: 'হ্যান্ডলুম পাঞ্জাবি ও সিল্ক শাড়ি' },
      badge: { en: 'Up to 25% Off', bn: '২৫% পর্যন্ত ছাড়' },
      image: IMAGES.fashionHero,
      gradient: 'from-slate-900/80 via-slate-900/40 to-transparent',
    },
    {
      id: 'b-2',
      kicker: { en: 'Artisan Footwear', bn: 'হ্যান্ডক্রাফটেড জুতা' },
      title: { en: 'Full-Grain Leather Loafers', bn: 'প্রিমিয়াম লেদার লোফার কালেকশন' },
      badge: { en: 'New Arrivals', bn: 'নতুন আগমন' },
      image: IMAGES.fashionShowcase,
      gradient: 'from-stone-900/80 via-stone-900/35 to-transparent',
    },
    {
      id: 'b-3',
      kicker: { en: 'Everyday Carry', bn: 'স্টাইলিশ এক্সেসরিজ' },
      title: { en: 'Bags, Scarves & Denim Layers', bn: 'ব্যাগ, স্কার্ফ ও ডেনিম জ্যাকেট' },
      badge: { en: 'Flat ৳500 Off', bn: 'ফ্ল্যাট ৳৫০০ ছাড়' },
      image: IMAGES.fashionAccessories,
      gradient: 'from-zinc-900/80 via-zinc-900/35 to-transparent',
    },
  ];

  const testimonials: TestimonialItem[] = [
    {
      id: 't-1',
      name: 'Farhana Rahman',
      role: { en: 'Verified Buyer · Silk Saree', bn: 'যাচাইকৃত ক্রেতা · সিল্ক শাড়ি' },
      city: 'Dhanmondi, Dhaka',
      rating: 5,
      quote: {
        en: 'The emerald zari drape matched the studio photos down to the weave texture. Arrived in 24 hours neatly boxed.',
        bn: 'ছবির সাথে শাড়ির রঙ আর বুনন হুবহু মিলেছে। ২৪ ঘণ্টার মধ্যেই সুন্দর প্যাকেজিংয়ে হাতে পেয়েছি।',
      },
    },
    {
      id: 't-2',
      name: 'Tanvir Ahmed',
      role: { en: 'Verified Buyer · Muslin Panjabi', bn: 'যাচাইকৃত ক্রেতা · মসলিন পাঞ্জাবি' },
      city: 'Uttara, Dhaka',
      rating: 5,
      quote: {
        en: 'Breathable handloom fabric and accurate chest sizing. Easily my go-to store for festive wear.',
        bn: 'কাপড়টা খুবই আরামদায়ক এবং সাইজ একদম পারফেক্ট হয়েছে। উৎসবের পোশাকের জন্য সেরা পছন্দ।',
      },
    },
    {
      id: 't-3',
      name: 'Nusrat Jahan',
      role: { en: 'Verified Buyer · Three-Piece', bn: 'যাচাইকৃত ক্রেতা · থ্রি-পিস' },
      city: 'Agrabad, Chattogram',
      rating: 5,
      quote: {
        en: 'Fast delivery to Chattogram with cash on delivery. The color did not bleed after the first wash.',
        bn: 'চট্টগ্রামে খুব দ্রুত ক্যাশ অন ডেলিভারিতে পেয়েছি। ধোয়ার পরও রঙ একদম অটুট আছে।',
      },
    },
  ];

  const whyChooseItems: WhyChooseItem[] = [
    {
      id: 'w-1',
      icon: 'truck',
      title: { en: 'Express Dhaka Delivery', bn: 'দ্রুত হোম ডেলিভারি' },
      description: {
        en: '24–48h inside Dhaka Metro and 3-day nationwide courier delivery.',
        bn: 'ঢাকায় ২৪–৪৮ ঘণ্টা এবং সারাদেশে ৩ কর্মদিবসে ডেলিভারি।',
      },
    },
    {
      id: 'w-2',
      icon: 'shield',
      title: { en: 'Authentic Handloom Quality', bn: 'খাঁটি ও আসল কাপড়' },
      description: {
        en: 'Every stitch and fabric lot is checked by our in-house atelier.',
        bn: 'প্রতিটি পোশাক ডেলিভারির আগে আমাদের টিম দ্বারা যাচাইকৃত।',
      },
    },
    {
      id: 'w-3',
      icon: 'rotate',
      title: { en: '7-Day Size Exchange', bn: '৭ দিনে সহজ সাইজ পরিবর্তন' },
      description: {
        en: 'Need a different fit? Quick doorstep exchange with zero fuss.',
        bn: 'সাইজে সমস্যা হলে ৭ দিনের মধ্যে সহজেই এক্সচেঞ্জ করুন।',
      },
    },
    {
      id: 'w-4',
      icon: 'headphones',
      title: { en: 'bKash, Nagad & COD', bn: 'বিকাশ, নগদ ও ক্যাশ অন ডেলিভারি' },
      description: {
        en: 'Pay online or inspect your parcel first with Cash on Delivery.',
        bn: 'অনলাইন পেমেন্ট অথবা পণ্য হাতে পেয়ে মূল্য পরিশোধের সুবিধা।',
      },
    },
  ];

  const sections: Record<SectionId, SectionConfig> = {
    intro: {
      id: 'intro',
      visible: true,
      showHeader: true,
      showButton: true,
      template: 'modern',
      image: IMAGES.fashionHero,
      texts: {
        en: {
          promoTitle: 'New Season Edit · Up to 25% off your first order',
          title: 'Style Crafted for Every Moment',
          subtitle: 'Handloom panjabis, woven silk sarees, and modern essentials delivered across Bangladesh.',
          buttonText: 'Shop Collection',
        },
        bn: {
          promoTitle: 'নতুন সিজন কালেকশন · প্রথম অর্ডারে ২৫% পর্যন্ত ছাড়',
          title: 'প্রতিটি মুহূর্তের জন্য আধুনিক ফ্যাশন',
          subtitle: 'হ্যান্ডলুম পাঞ্জাবি, সিল্ক শাড়ি এবং প্রাত্যহিক পোশাক এখন সরাসরি আপনার ঠিকানায়।',
          buttonText: 'কালেকশন দেখুন',
        },
      },
    },
    banners: {
      id: 'banners',
      visible: true,
      showHeader: false,
      showButton: false,
      template: 'grid-3',
      image: IMAGES.fashionShowcase,
      texts: {
        en: {
          promoTitle: 'Featured Campaigns',
          title: 'Seasonal Highlights',
          subtitle: 'Curated looks from our latest Dhaka atelier release.',
          buttonText: 'Explore All',
        },
        bn: {
          promoTitle: 'বিশেষ ক্যাম্পেইন',
          title: 'সিজনের সেরা কালেকশন',
          subtitle: 'আমাদের নতুন স্টুডিও কালেকশনের নির্বাচিত লুক।',
          buttonText: 'সব দেখুন',
        },
      },
    },
    categories: {
      id: 'categories',
      visible: true,
      showHeader: true,
      showButton: true,
      template: 'round-cards',
      image: IMAGES.fashionShowcase,
      texts: {
        en: {
          promoTitle: 'Browse by Style',
          title: 'Shop by Category',
          subtitle: 'Explore tailored collections for Men, Women, Kids, and festive occasions.',
          buttonText: 'View All',
        },
        bn: {
          promoTitle: 'পছন্দের ধরন',
          title: 'ক্যাটাগরি অনুযায়ী খুঁজুন',
          subtitle: 'মেনস, উইমেন, কিডস, পাঞ্জাবি, শাড়ি এবং আরও অনেক কালেকশন।',
          buttonText: 'সব দেখুন',
        },
      },
    },
    specialOffers: {
      id: 'specialOffers',
      visible: true,
      showHeader: true,
      showButton: true,
      template: 'carousel-row',
      image: IMAGES.fashionShowcase,
      texts: {
        en: {
          promoTitle: 'Limited Savings',
          title: 'Special Offers',
          subtitle: 'Save up to 25% on our most-loved handloom pieces and leather footwear.',
          buttonText: 'See All Deals',
        },
        bn: {
          promoTitle: 'সীমিত সময়ের অফার',
          title: 'বিশেষ ছাড়ের পোশাক',
          subtitle: 'আমাদের জনপ্রিয় পাঞ্জাবি, শাড়ি ও জুতার ওপর ২৫% পর্যন্ত ছাড়।',
          buttonText: 'সব অফার দেখুন',
        },
      },
    },
    exploreProducts: {
      id: 'exploreProducts',
      visible: true,
      showHeader: true,
      showButton: true,
      template: 'tabs-grid',
      image: IMAGES.fashionAccessories,
      texts: {
        en: {
          promoTitle: 'Full Catalog',
          title: 'Explore Products',
          subtitle: 'Pick your size and color directly from each card and add to bag in one tap.',
          buttonText: 'Load More',
        },
        bn: {
          promoTitle: 'সম্পূর্ণ ক্যাটালগ',
          title: 'পণ্যসমূহ দেখুন',
          subtitle: 'কার্ড থেকেই পছন্দের সাইজ ও কালার বেছে নিয়ে অর্ডার করুন।',
          buttonText: 'আরও দেখুন',
        },
      },
    },
    testimonials: {
      id: 'testimonials',
      visible: true,
      showHeader: true,
      showButton: false,
      template: 'editorial-cards',
      image: IMAGES.fashionHero,
      texts: {
        en: {
          promoTitle: 'Customer Stories',
          title: 'Loved by Shoppers Across Bangladesh',
          subtitle: 'Real reviews from verified customers who wear Noor Loom every season.',
          buttonText: 'Read Reviews',
        },
        bn: {
          promoTitle: 'গ্রাহকদের অভিজ্ঞতা',
          title: 'সারাদেশের ক্রেতাদের আস্থা',
          subtitle: 'আমাদের নিয়মিত ও যাচাইকৃত ক্রেতাদের প্রকৃত মতামত।',
          buttonText: 'সব রিভিউ',
        },
      },
    },
    offerBanner: {
      id: 'offerBanner',
      visible: true,
      showHeader: true,
      showButton: true,
      template: 'banner-dark',
      image: IMAGES.fashionAccessories,
      texts: {
        en: {
          promoTitle: 'Weekend Atelier Event',
          title: 'Flat ৳500 Off Orders Above ৳3,500',
          subtitle: 'Use code LOOM500 at checkout. Valid on sarees, panjabis, and leather goods.',
          buttonText: 'Claim Offer',
        },
        bn: {
          promoTitle: 'সপ্তাহান্তের বিশেষ অফার',
          title: '৳৩,৫০০+ অর্ডারে ফ্ল্যাট ৳৫০০ ছাড়',
          subtitle: 'চেকআউটে কোড LOOM500 ব্যবহার করুন। শাড়ি, পাঞ্জাবি ও ব্যাগে প্রযোজ্য।',
          buttonText: 'অফার নিন',
        },
      },
    },
    recentlyViewed: {
      id: 'recentlyViewed',
      visible: true,
      showHeader: true,
      showButton: false,
      template: 'carousel-row',
      image: IMAGES.fashionShowcase,
      texts: {
        en: {
          promoTitle: 'Pick Up Where You Left Off',
          title: 'Recently Viewed',
          subtitle: 'Styles you checked out earlier are still available in your size.',
          buttonText: 'View History',
        },
        bn: {
          promoTitle: 'আপনার পছন্দের তালিকা',
          title: 'সম্প্রতি দেখা পোশাক',
          subtitle: 'আগে দেখা পোশাকগুলো এখনো আপনার সাইজে স্টকে আছে।',
          buttonText: 'সব দেখুন',
        },
      },
    },
    whyChooseUs: {
      id: 'whyChooseUs',
      visible: true,
      showHeader: true,
      showButton: false,
      template: 'pillars-4',
      image: IMAGES.fashionHero,
      texts: {
        en: {
          promoTitle: 'Our Promise',
          title: 'Why Choose Noor Loom',
          subtitle: 'Reliable fulfillment, genuine fabrics, and effortless exchanges.',
          buttonText: 'Learn More',
        },
        bn: {
          promoTitle: 'আমাদের প্রতিশ্রুতি',
          title: 'কেন নূর লুম বেছে নেবেন',
          subtitle: 'দ্রুত ডেলিভারি, আসল কাপড় এবং সহজ এক্সচেঞ্জ গ্যারান্টি।',
          buttonText: 'বিস্তারিত',
        },
      },
    },
    footer: {
      id: 'footer',
      visible: true,
      showHeader: true,
      showButton: true,
      template: 'footer-columns',
      image: IMAGES.fashionHero,
      texts: {
        en: {
          promoTitle: 'Stay in Touch',
          title: 'Noor Loom Atelier',
          subtitle: 'Contemporary Bangladeshi craft, delivered nationwide.',
          buttonText: 'Subscribe',
        },
        bn: {
          promoTitle: 'যুক্ত থাকুন',
          title: 'নূর লুম অ্যাটেলিয়ার',
          subtitle: 'বাংলাদেশী কারুশিল্প ও আধুনিক ফ্যাশনের বিশ্বস্ত ঠিকানা।',
          buttonText: 'সাবস্ক্রাইব',
        },
      },
    },
  };

  return {
    version: 1,
    businessType: 'fashion',
    storeLanguage: 'en',
    theme: {
      primaryColor: '#0F766E',
      secondaryColor: '#0F172A',
      fontFamily: 'Plus Jakarta Sans',
    },
    header: {
      logoText: { en: 'Noor Loom', bn: 'নূর লুম' },
      location: { en: 'Banani, Dhaka 1213', bn: 'বনানী, ঢাকা ১২১৩' },
      showSearch: true,
      showWishlist: true,
      showCart: true,
    },
    footer: {
      tagline: {
        en: 'Handloom panjabis, woven sarees, and modern silhouettes tailored in Dhaka.',
        bn: 'ঢাকায় তৈরি হ্যান্ডলুম পাঞ্জাবি, সিল্ক শাড়ি ও আধুনিক পোশাকের সম্ভার।',
      },
      email: 'care@noorloom.scalenow.example',
      phone: '+880 1711-004820',
      address: {
        en: 'House 24, Road 11, Banani, Dhaka 1213',
        bn: 'বাড়ি ২৪, রোড ১১, বনানী, ঢাকা ১২১৩',
      },
      copyright: {
        en: '© 2026 Noor Loom Atelier. Powered by Scalenow.',
        bn: '© ২০২৬ নূর লুম অ্যাটেলিয়ার। স্কেলনাউ দ্বারা পরিচালিত।',
      },
      showNewsletter: true,
    },
    sectionOrder: [...DEFAULT_SECTION_ORDER],
    sections,
    banners,
    categories,
    products,
    testimonials,
    whyChooseItems,
    pages: buildEssentialPages(
      'Noor Loom',
      'নূর লুম',
      'care@noorloom.scalenow.example',
      '+880 1711-004820',
      'House 24, Road 11, Banani, Dhaka 1213',
      'বাড়ি ২৪, রোড ১১, বনানী, ঢাকা ১২১৩',
      'handloom panjabis, woven sarees, footwear, and modern apparel',
      'হ্যান্ডলুম পাঞ্জাবি, শাড়ি, থ্রি-পিস, জুতা ও আধুনিক পোশাক'
    ),
    domain: {
      visible: true,
      subdomain: 'noorloom',
      baseDomain: 'scalenow.example',
      customDomain: '',
      customDomainVerified: false,
    },
    stats: [
      { value: '45+', label: { en: 'Style Collections', bn: 'স্টাইল কালেকশন' } },
      { value: '220+', label: { en: 'Ready-to-Ship Items', bn: 'রেডি স্টক পণ্য' } },
      { value: '4,800+', label: { en: 'Happy Shoppers', bn: 'সন্তুষ্ট ক্রেতা' } },
    ],
  };
}

function buildEcommercePreset(): StoreConfig {
  const categories: CategoryItem[] = [
    { id: 'electronics', name: { en: 'Electronics', bn: 'ইলেকট্রনিক্স' }, itemCount: 34, image: IMAGES.ecomHero, objectPosition: '30% center', accentBg: '#EEF2FF' },
    { id: 'home', name: { en: 'Home', bn: 'হোম লিভিং' }, itemCount: 28, image: IMAGES.ecomHomeBeauty, objectPosition: '50% center', accentBg: '#FEF3C7' },
    { id: 'beauty', name: { en: 'Beauty', bn: 'বিউটি ও কেয়ার' }, itemCount: 26, image: IMAGES.ecomHomeBeauty, objectPosition: '28% center', accentBg: '#FCE7F3' },
    { id: 'grocery', name: { en: 'Grocery', bn: 'গ্রোসারি' }, itemCount: 42, image: IMAGES.ecomHero, objectPosition: '76% center', accentBg: '#DCFCE7' },
    { id: 'toys', name: { en: 'Toys', bn: 'খেলনা' }, itemCount: 18, image: IMAGES.ecomGadgets, objectPosition: '50% center', accentBg: '#E0F2FE' },
    { id: 'gadgets', name: { en: 'Gadgets', bn: 'গ্যাজেট' }, itemCount: 39, image: IMAGES.ecomGadgets, objectPosition: '22% center', accentBg: '#F1F5F9' },
  ];

  const products: ProductItem[] = [
    {
      id: 'e-1',
      name: { en: 'Studio ANC Wireless Headphones', bn: 'স্টুডিও এএনসি ওয়্যারলেস হেডফোন' },
      categoryId: 'electronics',
      price: 6850,
      originalPrice: 8200,
      discountPercent: 16,
      rating: 4.9,
      reviewsCount: 164,
      image: IMAGES.ecomHero,
      objectPosition: '30% 70%',
      accentBg: '#F8FAFC',
      isSpecialOffer: true,
      isRecentlyViewed: true,
    },
    {
      id: 'e-2',
      name: { en: 'Pocket Bass Bluetooth Speaker', bn: 'পকেট বাস ব্লুটুথ স্পিকার' },
      categoryId: 'gadgets',
      price: 2950,
      originalPrice: 3600,
      discountPercent: 18,
      rating: 4.8,
      reviewsCount: 112,
      image: IMAGES.ecomGadgets,
      objectPosition: '48% center',
      accentBg: '#F1F5F9',
      isSpecialOffer: true,
      isRecentlyViewed: true,
    },
    {
      id: 'e-3',
      name: { en: 'Botanical Glow Vitamin C Serum', bn: 'বোটানিক্যাল ভিটামিন-সি সিরাম' },
      categoryId: 'beauty',
      price: 1490,
      originalPrice: 1850,
      discountPercent: 19,
      rating: 4.9,
      reviewsCount: 89,
      image: IMAGES.ecomHomeBeauty,
      objectPosition: '32% 65%',
      accentBg: '#FFFBEB',
      isSpecialOffer: true,
      isRecentlyViewed: true,
    },
    {
      id: 'e-4',
      name: { en: 'Matte Pro Noise-Cancel Earbuds', bn: 'ম্যাট প্রো ইয়ারবাডস' },
      categoryId: 'gadgets',
      price: 3450,
      originalPrice: 4200,
      discountPercent: 18,
      rating: 4.8,
      reviewsCount: 138,
      image: IMAGES.ecomGadgets,
      objectPosition: '24% 58%',
      accentBg: '#EEF2FF',
      isSpecialOffer: true,
    },
    {
      id: 'e-5',
      name: { en: 'Nordic Brushed Aluminum Desk Lamp', bn: 'অ্যালুমিনিয়াম ডেস্ক ল্যাম্প' },
      categoryId: 'home',
      price: 4100,
      originalPrice: 4950,
      discountPercent: 17,
      rating: 4.8,
      reviewsCount: 63,
      image: IMAGES.ecomHero,
      objectPosition: '76% 35%',
      accentBg: '#F5F5F4',
      isRecentlyViewed: true,
    },
    {
      id: 'e-6',
      name: { en: 'Amber Cedarwood Soy Candle', bn: 'অ্যাম্বার সয় সেন্টেড ক্যান্ডেল' },
      categoryId: 'home',
      price: 1150,
      originalPrice: 1450,
      discountPercent: 21,
      rating: 4.7,
      reviewsCount: 54,
      image: IMAGES.ecomHomeBeauty,
      objectPosition: '72% 68%',
      accentBg: '#FEF3C7',
    },
    {
      id: 'e-7',
      name: { en: 'Smart Fitness Watch Series 4', bn: 'স্মার্ট ফিটনেস ওয়াচ সিরিজ ৪' },
      categoryId: 'electronics',
      price: 5400,
      originalPrice: 6500,
      discountPercent: 17,
      rating: 4.9,
      reviewsCount: 97,
      image: IMAGES.ecomHero,
      objectPosition: '60% 78%',
      accentBg: '#F1F5F9',
    },
    {
      id: 'e-8',
      name: { en: 'Single-Origin Sylhet Coffee Roast (250g)', bn: 'সিলেট সিঙ্গেল-অরিজিন কফি (২৫০ গ্রাম)' },
      categoryId: 'grocery',
      price: 890,
      originalPrice: 1050,
      discountPercent: 15,
      rating: 4.9,
      reviewsCount: 77,
      image: IMAGES.ecomHero,
      objectPosition: '74% 68%',
      accentBg: '#ECFDF5',
    },
    {
      id: 'e-9',
      name: { en: 'Smart Home Wi-Fi Mesh Hub', bn: 'স্মার্ট হোম ওয়াই-ফাই হাব' },
      categoryId: 'electronics',
      price: 4750,
      originalPrice: 5600,
      discountPercent: 15,
      rating: 4.7,
      reviewsCount: 41,
      image: IMAGES.ecomGadgets,
      objectPosition: '78% 58%',
      accentBg: '#F8FAFC',
    },
    {
      id: 'e-10',
      name: { en: 'STEM Magnetic Builder Kit (64 pcs)', bn: 'স্টেম ম্যাগনেটিক বিল্ডার কিট (৬৪ পিস)' },
      categoryId: 'toys',
      price: 1850,
      originalPrice: 2300,
      discountPercent: 20,
      rating: 4.8,
      reviewsCount: 68,
      image: IMAGES.ecomHomeBeauty,
      objectPosition: '50% 60%',
      accentBg: '#E0F2FE',
    },
  ];

  const banners: PromoBannerItem[] = [
    {
      id: 'eb-1',
      kicker: { en: 'Audio & Desk', bn: 'অডিও ও ডেস্ক' },
      title: { en: 'Upgrade Your Everyday Workspace', bn: 'স্মার্ট ওয়ার্কস্পেস ও অডিও কালেকশন' },
      badge: { en: 'Save 20%', bn: '২০% পর্যন্ত ছাড়' },
      image: IMAGES.ecomHero,
      gradient: 'from-slate-900/80 via-slate-900/40 to-transparent',
    },
    {
      id: 'eb-2',
      kicker: { en: 'Smart Gadgets', bn: 'স্মার্ট গ্যাজেট' },
      title: { en: 'Portable Sound & Connected Home', bn: 'পোর্টেবল স্পিকার ও স্মার্ট হাব' },
      badge: { en: '1-Year Warranty', bn: '১ বছরের ওয়ারেন্টি' },
      image: IMAGES.ecomGadgets,
      gradient: 'from-indigo-950/80 via-indigo-950/35 to-transparent',
    },
    {
      id: 'eb-3',
      kicker: { en: 'Home & Beauty', bn: 'হোম ও বিউটি' },
      title: { en: 'Botanical Skincare & Ceramic Living', bn: 'বোটানিক্যাল স্কিনকেয়ার ও হোম ডেকোর' },
      badge: { en: 'Fresh Stock', bn: 'নতুন স্টক' },
      image: IMAGES.ecomHomeBeauty,
      gradient: 'from-stone-900/80 via-stone-900/35 to-transparent',
    },
  ];

  const testimonials: TestimonialItem[] = [
    {
      id: 'et-1',
      name: 'Mahmudul Hasan',
      role: { en: 'Verified Buyer · ANC Headphones', bn: 'যাচাইকৃত ক্রেতা · এএনসি হেডফোন' },
      city: 'Mirpur, Dhaka',
      rating: 5,
      quote: {
        en: 'Official sealed box with warranty card inside. Delivered the next afternoon right to my office.',
        bn: 'অফিশিয়াল সিল করা বক্স আর ওয়ারেন্টি কার্ডসহ পরের দিনই অফিসে ডেলিভারি পেয়েছি।',
      },
    },
    {
      id: 'et-2',
      name: 'Samira Chowdhury',
      role: { en: 'Verified Buyer · Skincare & Home', bn: 'যাচাইকৃত ক্রেতা · স্কিনকেয়ার' },
      city: 'Gulshan, Dhaka',
      rating: 5,
      quote: {
        en: 'Glass bottles arrived bubble-wrapped and intact. Authentic skincare without worrying about counterfeits.',
        bn: 'কাঁচের বোতল খুব নিরাপদে প্যাক করা ছিল। খাঁটি স্কিনকেয়ার পণ্যের জন্য নির্ভরযোগ্য শপ।',
      },
    },
    {
      id: 'et-3',
      name: 'Rafiqul Islam',
      role: { en: 'Verified Buyer · Smart Hub', bn: 'যাচাইকৃত ক্রেতা · স্মার্ট হাব' },
      city: 'Zindabazar, Sylhet',
      rating: 5,
      quote: {
        en: 'Clear pricing in Taka, quick customer support on setup, and super smooth checkout.',
        bn: 'দাম একদম স্বচ্ছ, সেটআপে সাপোর্ট টিম দ্রুত সাহায্য করেছে। অসাধারণ সার্ভিস।',
      },
    },
  ];

  const whyChooseItems: WhyChooseItem[] = [
    {
      id: 'ew-1',
      icon: 'truck',
      title: { en: 'Same-Day Dhaka Dispatch', bn: 'দ্রুত কুরিয়ার ডিসপ্যাচ' },
      description: {
        en: 'Orders placed before 3 PM ship the very same day across Bangladesh.',
        bn: 'বিকেল ৩টার আগে অর্ডার করলে একই দিনে কুরিয়ারে পাঠানো হয়।',
      },
    },
    {
      id: 'ew-2',
      icon: 'shield',
      title: { en: '100% Genuine Warranty', bn: '১০০% আসল পণ্যের গ্যারান্টি' },
      description: {
        en: 'Authorized brand stock with verified serial numbers and warranty support.',
        bn: 'অথরাইজড ব্র্যান্ড প্রোডাক্ট ও অফিশিয়াল ওয়ারেন্টি সুবিধা।',
      },
    },
    {
      id: 'ew-3',
      icon: 'rotate',
      title: { en: '7-Day Easy Replacement', bn: '৭ দিনে সহজ রিপ্লেসমেন্ট' },
      description: {
        en: 'Instant replacement or refund if an item arrives damaged or faulty.',
        bn: 'ত্রুটিপূর্ণ পণ্য পেলে ৭ দিনের মধ্যে ঝামেলাহীন রিপ্লেসমেন্ট।',
      },
    },
    {
      id: 'ew-4',
      icon: 'headphones',
      title: { en: 'Dedicated Tech & Order Care', bn: 'সাপোর্ট টিম সবসময় পাশে' },
      description: {
        en: 'Real product specialists available via phone and chat 7 days a week.',
        bn: 'ফোন ও চ্যাটে সপ্তাহে ৭ দিন সরাসরি সাপোর্ট।',
      },
    },
  ];

  const sections: Record<SectionId, SectionConfig> = {
    intro: {
      id: 'intro',
      visible: true,
      showHeader: true,
      showButton: true,
      template: 'modern',
      image: IMAGES.ecomHero,
      texts: {
        en: {
          promoTitle: 'Weekend Tech & Home Sale · Save up to 20%',
          title: 'Smart Essentials, Delivered Fast',
          subtitle: 'Curated electronics, home living, beauty, and everyday goods backed by real warranty.',
          buttonText: 'Shop Now',
        },
        bn: {
          promoTitle: 'সপ্তাহান্তের টেক ও হোম সেল · ২০% পর্যন্ত ছাড়',
          title: 'আধুনিক জীবনের প্রয়োজনীয় সব পণ্য',
          subtitle: 'ইলেকট্রনিক্স, হোম ডেকোর, বিউটি ও দৈনন্দিন পণ্য — আসল ওয়ারেন্টিসহ দ্রুত ডেলিভারি।',
          buttonText: 'শপিং করুন',
        },
      },
    },
    banners: {
      id: 'banners',
      visible: true,
      showHeader: false,
      showButton: false,
      template: 'grid-3',
      image: IMAGES.ecomGadgets,
      texts: {
        en: {
          promoTitle: 'Top Campaigns',
          title: 'Curated Collections',
          subtitle: 'Hand-picked bundles across audio, living, and personal care.',
          buttonText: 'Browse Deals',
        },
        bn: {
          promoTitle: 'শীর্ষ ক্যাম্পেইন',
          title: 'নির্বাচিত কালেকশন',
          subtitle: 'অডিও, হোম লিভিং ও বিউটির সেরা অফারসমূহ।',
          buttonText: 'অফার দেখুন',
        },
      },
    },
    categories: {
      id: 'categories',
      visible: true,
      showHeader: true,
      showButton: true,
      template: 'round-cards',
      image: IMAGES.ecomGadgets,
      texts: {
        en: {
          promoTitle: 'Departments',
          title: 'Shop by Category',
          subtitle: 'Jump straight into Electronics, Home, Beauty, Grocery, Toys, and Gadgets.',
          buttonText: 'View All',
        },
        bn: {
          promoTitle: 'সকল বিভাগ',
          title: 'ক্যাটাগরি অনুযায়ী কিনুন',
          subtitle: 'ইলেকট্রনিক্স, হোম, বিউটি, গ্রোসারি, খেলনা ও গ্যাজেট এক জায়গায়।',
          buttonText: 'সব দেখুন',
        },
      },
    },
    specialOffers: {
      id: 'specialOffers',
      visible: true,
      showHeader: true,
      showButton: true,
      template: 'carousel-row',
      image: IMAGES.ecomGadgets,
      texts: {
        en: {
          promoTitle: 'Weekly Price Drops',
          title: 'Special Offers',
          subtitle: 'Verified discounts on best-selling audio, gadgets, and skincare.',
          buttonText: 'All Offers',
        },
        bn: {
          promoTitle: 'সাপ্তাহিক ডিসকাউন্ট',
          title: 'বিশেষ অফারসমূহ',
          subtitle: 'জনপ্রিয় গ্যাজেট, হেডফোন ও স্কিনকেয়ার পণ্যে বিশেষ ছাড়।',
          buttonText: 'সব অফার',
        },
      },
    },
    exploreProducts: {
      id: 'exploreProducts',
      visible: true,
      showHeader: true,
      showButton: true,
      template: 'tabs-grid',
      image: IMAGES.ecomHomeBeauty,
      texts: {
        en: {
          promoTitle: 'Store Catalog',
          title: 'Explore Products',
          subtitle: 'Filter by category and add verified items directly to your shopping bag.',
          buttonText: 'View Catalog',
        },
        bn: {
          promoTitle: 'স্টোর ক্যাটালগ',
          title: 'সকল পণ্য দেখুন',
          subtitle: 'ক্যাটাগরি অনুযায়ী বাছাই করে এক ক্লিকে কার্টে যোগ করুন।',
          buttonText: 'সব পণ্য',
        },
      },
    },
    testimonials: {
      id: 'testimonials',
      visible: true,
      showHeader: true,
      showButton: false,
      template: 'editorial-cards',
      image: IMAGES.ecomHero,
      texts: {
        en: {
          promoTitle: 'Verified Feedback',
          title: 'Trusted by Everyday Shoppers',
          subtitle: 'Rated 4.9/5 across thousands of fulfilled orders in Dhaka and nationwide.',
          buttonText: 'All Reviews',
        },
        bn: {
          promoTitle: 'ক্রেতাদের মতামত',
          title: 'হাজারো ক্রেতার বিশ্বস্ত শপ',
          subtitle: 'ঢাকা ও সারাদেশের যাচাইকৃত গ্রাহকদের রিভিউ।',
          buttonText: 'সব রিভিউ',
        },
      },
    },
    offerBanner: {
      id: 'offerBanner',
      visible: true,
      showHeader: true,
      showButton: true,
      template: 'banner-dark',
      image: IMAGES.ecomGadgets,
      texts: {
        en: {
          promoTitle: 'Free Express Shipping',
          title: 'Free Delivery on Orders Over ৳2,500',
          subtitle: 'Order electronics, skincare, and daily essentials together and save on courier fees.',
          buttonText: 'Start Shopping',
        },
        bn: {
          promoTitle: 'ফ্রি এক্সপ্রেস ডেলিভারি',
          title: '৳২,৫০০+ অর্ডারে সম্পূর্ণ ফ্রি ডেলিভারি',
          subtitle: 'গ্যাজেট, বিউটি ও হোম প্রোডাক্ট একসাথে অর্ডার করে ডেলিভারি চার্জ বাঁচান।',
          buttonText: 'অর্ডার করুন',
        },
      },
    },
    recentlyViewed: {
      id: 'recentlyViewed',
      visible: true,
      showHeader: true,
      showButton: false,
      template: 'carousel-row',
      image: IMAGES.ecomHomeBeauty,
      texts: {
        en: {
          promoTitle: 'Continue Browsing',
          title: 'Recently Viewed',
          subtitle: 'Quickly jump back to products you compared earlier.',
          buttonText: 'See More',
        },
        bn: {
          promoTitle: 'আগে দেখা পণ্য',
          title: 'সম্প্রতি দেখা হয়েছে',
          subtitle: 'আগে দেখা পণ্যগুলো থেকে সহজেই অর্ডার সম্পূর্ণ করুন।',
          buttonText: 'আরও দেখুন',
        },
      },
    },
    whyChooseUs: {
      id: 'whyChooseUs',
      visible: true,
      showHeader: true,
      showButton: false,
      template: 'pillars-4',
      image: IMAGES.ecomHero,
      texts: {
        en: {
          promoTitle: 'Store Guarantee',
          title: 'Why Shop at Karkhana Mart',
          subtitle: 'Official warranty, careful packaging, and honest Taka pricing.',
          buttonText: 'Our Standards',
        },
        bn: {
          promoTitle: 'আমাদের নিশ্চয়তা',
          title: 'কেন কারখানা মার্ট বেছে নেবেন',
          subtitle: 'অফিশিয়াল ওয়ারেন্টি, নিরাপদ প্যাকেজিং ও ন্যায্য মূল্য।',
          buttonText: 'বিস্তারিত',
        },
      },
    },
    footer: {
      id: 'footer',
      visible: true,
      showHeader: true,
      showButton: true,
      template: 'footer-columns',
      image: IMAGES.ecomHero,
      texts: {
        en: {
          promoTitle: 'Updates',
          title: 'Karkhana Mart',
          subtitle: 'Curated tech, home living, and daily essentials across Bangladesh.',
          buttonText: 'Join List',
        },
        bn: {
          promoTitle: 'আপডেট পান',
          title: 'কারখানা মার্ট',
          subtitle: 'ইলেকট্রনিক্স, হোম ও দৈনন্দিন পণ্যের আধুনিক অনলাইন স্টোর।',
          buttonText: 'যুক্ত হোন',
        },
      },
    },
  };

  return {
    version: 1,
    businessType: 'ecommerce',
    storeLanguage: 'en',
    theme: {
      primaryColor: '#4338CA',
      secondaryColor: '#0F172A',
      fontFamily: 'Plus Jakarta Sans',
    },
    header: {
      logoText: { en: 'Karkhana Mart', bn: 'কারখানা মার্ট' },
      location: { en: 'Gulshan 1, Dhaka 1212', bn: 'গুলশান ১, ঢাকা ১২১২' },
      showSearch: true,
      showWishlist: true,
      showCart: true,
    },
    footer: {
      tagline: {
        en: 'Modern electronics, home design, skincare, and everyday goods delivered nationwide.',
        bn: 'আধুনিক ইলেকট্রনিক্স, হোম লিভিং, স্কিনকেয়ার ও প্রয়োজনীয় পণ্যের বিশ্বস্ত স্টোর।',
      },
      email: 'support@karkhanamart.scalenow.example',
      phone: '+880 1819-002940',
      address: {
        en: 'Level 4, Gulshan Avenue, Dhaka 1212',
        bn: 'লেভেল ৪, গুলশান এভিনিউ, ঢাকা ১২১২',
      },
      copyright: {
        en: '© 2026 Karkhana Mart. Powered by Scalenow.',
        bn: '© ২০২৬ কারখানা মার্ট। স্কেলনাউ দ্বারা পরিচালিত।',
      },
      showNewsletter: true,
    },
    sectionOrder: [...DEFAULT_SECTION_ORDER],
    sections,
    banners,
    categories,
    products,
    testimonials,
    whyChooseItems,
    pages: buildEssentialPages(
      'Karkhana Mart',
      'কারখানা মার্ট',
      'support@karkhanamart.scalenow.example',
      '+880 1819-002940',
      'Level 4, Gulshan Avenue, Dhaka 1212',
      'লেভেল ৪, গুলশান এভিনিউ, ঢাকা ১২১২',
      'electronics, smart gadgets, home goods, skincare, and groceries',
      'ইলেকট্রনিক্স, গ্যাজেট, হোম লিভিং, বিউটি ও গ্রোসারি পণ্য'
    ),
    domain: {
      visible: true,
      subdomain: 'karkhanamart',
      baseDomain: 'scalenow.example',
      customDomain: '',
      customDomainVerified: false,
    },
    stats: [
      { value: '60+', label: { en: 'Verified Brands', bn: 'অথরাইজড ব্র্যান্ড' } },
      { value: '340+', label: { en: 'In-Stock Products', bn: 'স্টকে থাকা পণ্য' } },
      { value: '6,100+', label: { en: 'Orders Delivered', bn: 'সফল ডেলিভারি' } },
    ],
  };
}

const PRESET_FACTORIES: Record<ActiveBusinessTypeId, () => StoreConfig> = {
  fashion: buildFashionPreset,
  ecommerce: buildEcommercePreset,
};

export function createInitialStoreConfig(businessType: ActiveBusinessTypeId): StoreConfig {
  const factory = PRESET_FACTORIES[businessType] ?? buildFashionPreset;
  return factory();
}
