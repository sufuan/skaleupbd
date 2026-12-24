# Scalenow Bd — Settings Map (Part 0.6)

`resources/js/Pages/Settings/Index.jsx` (3,834 লাইন) এবং `app/Http/Controllers/SettingsController.php` (2,440 লাইন) + `PlatformSettingsController.php` (499 লাইন) + `PlatformDynamicSettings.php` (359 লাইন)-এর ম্যাপ।

## ১. Seller Settings (দোকানদারের সেটিংস)

| গ্রুপ (`gid`) | ট্যাব / কার্ড | UI কম্পোনেন্ট | ব্যাকএন্ড স্টোর / টেবিল | লাইভ ইঞ্জিন পড়ে? | নোট |
|---|---|---|---|---|---|
| `api` | Courier | `CourierSettings.jsx` | `courier_methods`, `courier_assignment_rules`, `settings` | হ্যাঁ (`BookingService`) | ৬টি কুরিয়ার ড্রাইভার |
| `api` | Messaging (Meta / Zernio / WhatsApp / TikTok) | `FacebookChannelCard.jsx`, `ZernioMessengerCard.jsx`, `WhatsAppConnectCard.jsx`, `WhatsAppTemplatesPanel.jsx`, `TikTokChannelCard.jsx` | `channel_connections`, `whatsapp_accounts`, `whatsapp_templates`, `seller_settings` | হ্যাঁ | `WhatsAppTemplatesPanel` শুধু enabled+account থাকলে দেখায় |
| `api` | Website (WooCommerce & API) | `Storefront/partials/*` + `Settings/Index.jsx` | `integration_connections`, `api_keys`, `webhook_deliveries` | হ্যাঁ | **WooCommerce HIGH risk** |
| `api` | Ads & Pixel | `AdsSettingsPanel.jsx`, `PixelSettings.jsx` | `ad_campaigns`, `settings` (`pixel.*`) | হ্যাঁ (`MetaAdsService`, `PixelService`) | |
| `api` | SMS and OTP | `SmsOtpPanel.jsx` | `settings` (`sms.*`) | হ্যাঁ (`SmsService`) | API key এনক্রিপ্টেড |
| `gateway` | Payment Gateway & Payout Rules | `PaymentGatewayForm.jsx` | `settings` (`payment.*`) | হ্যাঁ | |
| `pbx` | PBX & Auto Call | `Settings/Index.jsx` | `call_accounts`, `pbx_seats`, `settings` (`pbx.*`) | হ্যাঁ (`CallService`, `AutoCallService`) | |
| `business` | Business Profile, Orders & Inventory | `Settings/Index.jsx` | `businesses`, `order_sources`, `settings` (`business.{id}.*`) | হ্যাঁ | **কিন্তু `invoice_seq` গ্লোবাল!** (`OrderService.php:38`) |
| `business` | Merchant Profile & Personal 2FA | `Settings/Index.jsx` | `users` (`totp_secret`), `user_devices`, `settings` | হ্যাঁ | `totp_secret` hidden |
| `calls` | Templates & Invoice SKU | `TemplatesStudio.jsx` | `settings` (`templates.*`), `message_templates` | হ্যাঁ | প্রিন্ট ও SKU সেটিংস |
| `ai` | Training, Rule Brain, AI Reply, Negotiation, Knowledge & Policies, Post Mapping | `AiSettingsWorkspace.jsx` (1,541 লাইন) | `ai_rules`, `knowledge_entries`, `policies`, `seller_settings`, `settings` (`ai.*`) | হ্যাঁ (দুটি ইঞ্জিন: Legacy `RuleBrainService` + নতুন AI Pipeline) | |
| `staff` | Staff & Roles | `StaffRoles.jsx` | `users`, `roles`, `role_change_logs` | হ্যাঁ | |

## ২. Platform Admin Settings (সুপার অ্যাডমিন — Stored-only ফ্ল্যাগসহ)

| গ্রুপ (`gid`) | সেকশন / ফর্ম | ব্যাকএন্ড স্টোর | লাইভ ইঞ্জিন পড়ে? | সমস্যা / স্ট্যাটাস |
|---|---|---|---|---|
| `home` → `branding` | Brand, Logo & Access | `platform_settings` (`branding`) | **আংশিক** (`maintenance_mode`, `registration_open` → `PlatformDynamicGate`) | ঠিক আছে |
| `home` → `landing` | Dynamic Landing Page | `platform_settings` (`landing`) | শুধু props হিসেবে পাঠায় (ডিফল্ট ফাঁকা হলে হার্ডকোড কনটেন্ট) | **Stored/Partial** |
| `platform_services` | SMS / OTP (Platform) | `platform_settings` (`sms_otp`) | **না (Stored-only)** (`PlatformDynamicSettings.php:26-31`) | বিভ্রান্তিকর! |
| `platform_services` | Courier Platform | `platform_settings` (`courier_platform`) | **না (Stored-only)** | বিভ্রান্তিকর! |
| `platform_services` | Call Center Pricing | `platform_settings` (`call_center_pricing`) | **না (Stored-only)** — আসল টেবিল `call_packages` / `call_minute_packs` | ডুপ্লিকেট/বিভ্রান্তিকর! |
| `platform_services` | **Platform AI Quota (`ai_limits`)** | `platform_settings` (`ai_limits`) | **না (Stored-only)** (`PlatformDynamicSettings.php:122-128`) — কোডবেসে কোথাও পড়া হয় না! | **Confirmed P1** |
| `platform_ai` | AI Integration & Pipeline Controls | `platform_settings` (`ai_integration`) + `ai_seller_limits` | **হ্যাঁ** (`RoutedLLMClient`, `SellerAiSettingsService`) | ঠিক আছে |
| `api` → `channels` | Zernio Messenger Transport | `settings` (`zernio.*_enc`), `channel_connections` | **হ্যাঁ** (`ZernioService`, `ZernioClient`) | ঠিক আছে (admin-only) |
| `packages` | Seller Packages & Pricing | `point_packs`, `packages`, `settings` (`pricing.*`) | **হ্যাঁ** (`TokenService`) | প্রোডাকশন-ক্রিটিক্যাল |
| `platform_features` | Features & Menu (Per Seller) | `settings` (`business.{id}.hidden_menus`) | **হ্যাঁ** (`HandleInertiaRequests`) | ঠিক আছে |

## ৩. ডুপ্লিকেট / ড্রিফট হওয়া সেটিংস ক্যাটালগ
- `resources/js/Pages/Settings/Index.jsx:199-231` (`SELLER_CATALOG` ও `PLATFORM_CATALOG`) — পুরনো লেবেলসহ (`API Connection`, `Calls & Orders`, `Security & Records`) ডুপ্লিকেট হয়ে পড়ে আছে, যদিও মূল সার্চ চলে `resources/js/Pages/Settings/settingsSearch.js` দিয়ে!
