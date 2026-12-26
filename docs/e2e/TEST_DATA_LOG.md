# E2E Test Data Log (`docs/e2e/TEST_DATA_LOG.md`)

সব টেস্ট ডেটার নাম `[E2E-তারিখ]` দিয়ে শুরু হবে এবং প্রতিটি রেকর্ড আইডি এখানে নথিভুক্ত থাকবে।

| তারিখ | ফেজ | ধরন (Business / User / Product / Order / Claim) | নাম / রেফারেন্স | DB ID | নোট |
|---|---|---|---|---|---|
| 2026-12-26 | ধাপ ৩ | Platform Admin (`users`) | `platform@skaleup.test` | `1` | `platform:create-admin` দিয়ে তৈরি |
| 2026-12-26 | ধাপ ৪ | Platform Payment Numbers (`settings`) | `bKash: 01700000111`, `Nagad: 01800000222` | `platform_payment_gateway` | ম্যানুয়াল পেমেন্ট টেস্ট নম্বর ও নির্দেশনা |
| 2026-12-26 | ধাপ ৪ | Point Pack (`point_packs`) | `[E2E-2026-12-26] Starter` | `7` | `৳499.00` / `100` pts / `monthly` / active |
| 2026-12-26 | ধাপ ৪ | Point Pack (`point_packs`) | `[E2E-2026-12-26] Growth` | `8` | `৳1499.00` / `500` pts / `monthly` / active |
| 2026-12-26 | ধাপ ৪ | Point Pack (`point_packs`) | `[E2E-2026-12-26] Yearly Pro` | `9` | `৳4999.00` / `2000` pts / `yearly_wallet` / active |
| 2026-12-26 | ফেজ ১ | Seller A (`users`/`businesses`/`storefronts`/`claims`) | `[E2E-2026-12-26] Shop Alpha` (`e2e-alpha-20261226@scalenowbd.test`, `e2e-alpha-1226`, `E2ETRXA001`) | User `3`, Biz `3`, SF `2` | Approved, `100` pts (Starter #7), storefront `published` |
| 2026-12-26 | ফেজ ১ | Seller B (`users`/`businesses`/`storefronts`/`claims`) | `[E2E-2026-12-26] Shop Beta` (`e2e-beta-20261226@scalenowbd.test`, `e2e-beta-1226`, `E2ETRXB001`) | User `5`, Biz `5`, SF `3` | Approved, `500` pts (Growth #8), storefront `published` |
| 2026-12-26 | ফেজ ১ | Seller C Reject Test (`businesses`) | `[E2E-2026-12-26] Shop RejectTest <script>alert(1)</script>` (`E2ETRXC001`) | Biz `6` | Rejected (XSS নিষ্ক্রিয়, রিজেকশন নোট যাচাইকৃত) |
| 2026-12-26 | ফেজ ২ | Products (`products` / `product_variants`, Biz `3`) | `E2E-PANJ-01` (`৳149.75`, stock `10`), `E2E-POLO-01` (`৳999.99`, Red/M `5`, Blue/L `0`), `E2E-CAP-00` (`৳250`, stock `0`) | Prod `1`, `2`, `3` | Seller A-এর ইনভেন্টরি ও স্টোরফ্রন্ট প্রোডাক্ট |
| 2026-12-26 | ফেজ ২ | Storefront Orders (`orders`, Biz `3`) | `OB1` (Tamper test `৳299.50 + ৳60 = ৳359.50`), `OB2` (XSS + Red/M `৳999.99 + ৳120 = ৳1,119.99`) | Order `1`, `2` | `wallet=98`, `ledger_sum=98`, `Oracle=98` (ঠিক ২ পয়েন্ট কাটা) |
