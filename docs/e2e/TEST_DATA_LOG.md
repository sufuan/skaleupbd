# E2E Test Data Log (`docs/e2e/TEST_DATA_LOG.md`)

সব টেস্ট ডেটার নাম `[E2E-তারিখ]` দিয়ে শুরু হবে এবং প্রতিটি রেকর্ড আইডি এখানে নথিভুক্ত থাকবে।

| তারিখ | ফেজ | ধরন (Business / User / Product / Order / Claim) | নাম / রেফারেন্স | DB ID | নোট |
|---|---|---|---|---|---|
| 2026-12-26 | ধাপ ৩ | Platform Admin (`users`) | `platform@skaleup.test` | `1` | `platform:create-admin` দিয়ে তৈরি |
| 2026-12-26 | ধাপ ৪ | Platform Payment Numbers (`settings`) | `bKash: 01700000111`, `Nagad: 01800000222` | `platform_payment_gateway` | ম্যানুয়াল পেমেন্ট টেস্ট নম্বর ও নির্দেশনা |
| 2026-12-26 | ধাপ ৪ | Point Pack (`point_packs`) | `[E2E-2026-12-26] Starter` | `7` | `৳499.00` / `100` pts / `monthly` / active |
| 2026-12-26 | ধাপ ৪ | Point Pack (`point_packs`) | `[E2E-2026-12-26] Growth` | `8` | `৳1499.00` / `500` pts / `monthly` / active |
| 2026-12-26 | ধাপ ৪ | Point Pack (`point_packs`) | `[E2E-2026-12-26] Yearly Pro` | `9` | `৳4999.00` / `2000` pts / `yearly_wallet` / active |
