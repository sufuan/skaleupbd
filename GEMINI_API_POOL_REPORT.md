# Platform AI Control Center — Dynamic Multi-Gemini API Pool & Automatic Failover Report

**প্রজেক্ট:** Scalenow Bd (Multi-Seller Omnichannel AI Commerce SaaS)  
**প্রোডাকশন URL:** `https://scalenowbd.com/settings?group=platform_ai`  
**প্রোডাকশন পাথ:** `/home/scalenow/skaleupbd`  
**Git Branch:** `ui-redesign` (`origin/ui-redesign`)  
**রিপোর্টের তারিখ:** ১ জানুয়ারি ২০২৭ (Asia/Dhaka)

---

## ১. Production Baseline Audit (পরিবর্তনের আগে বাস্তব অবস্থা)

কোনো কোড পরিবর্তনের আগে সরাসরি লাইভ প্রোডাকশন ডাটাবেস ও কোডবেস অডিট করে নিচের বাস্তব তথ্য পাওয়া যায়:

- **সার্ভার ও অ্যাপ্লিকেশন:** PHP `8.3.38`, Laravel `13.49.0`, MySQL `scalenow_skaleup`, Vite + React/Inertia (`@radix-ui/react-dialog`, `@radix-ui/react-tabs`, `@radix-ui/react-select`, `lucide-react` আগে থেকেই ইনস্টল ছিল)।
- **পূর্বের AI Configuration (`platform_settings.ai_integration`):**
  - `enabled`: `true`, `provider`: `gemini`, একক এনক্রিপ্টেড কী (`gemini_key_enc`) সংরক্ষিত।
  - সক্রিয় মডেল: `gemini-3.5-flash-lite` (Light, Heavy, Vision, Training, Comment সব টাস্কে) এবং `gemini-embedding-001` (Embeddings)।
  - **গুরুত্বপূর্ণ লাইভ আবিষ্কার:** প্রোডাকশনে একটি মাত্র ফ্রি-টিয়ার Google Gemini API কী (`Gemini API 01`, `••••••••VubQ`) থাকার কারণে দৈনিক `500 requests/day` কোটা শেষ হলেই `HTTP 429 (RESOURCE_EXHAUSTED)` এরর আসছিল। ১ জানুয়ারি ২০২৭ সকাল ১১:৪৭-এ লাইভ টেস্টে Google-এর সরাসরি রেসপন্স ছিল:
    > `HTTP 429 (quota_exhausted): Rate limit exceeded for model gemini-3.5-flash-lite (limit: 500 requests per day on Free Tier). Please retry in 2h12m23s`
  - এছাড়া `gemini-2.5-flash` দিয়ে টেস্ট করলে Google `HTTP 404` ফেরত দেয় (`This model models/gemini-2.5-flash is no longer available to new users. Please update your code to use models/gemini-3.5-flash-lite`)। তাই আমরা বর্তমান `gemini-3.5-flash-lite` মডেলকে সঠিকভাবে সংরক্ষণ করেছি এবং কোনো হার্ডকোডেড মডেল চাপিয়ে দিইনি।
- **ঐতিহাসিক লগ:** পরিবর্তনের সময় `ai_usage_logs`-এ `1,427`টি ঐতিহাসিক রেকর্ড ছিল (যার মধ্যে আজকের লগ ছিল `90+`)। কোনো ঐতিহাসিক লগ মুছে ফেলা হয়নি।
- **সেলার প্যানেল:** সব সক্রিয় সেলার (`4`টি সক্রিয় `seller_settings` রেকর্ড) `ai_first` (Unified V2 Pipeline) মোডে ছিল এবং `force_legacy_all = off` ছিল।

---

## ২. V2-Only Architecture ও Legacy Mode UI সম্পূর্ণ অপসারণ

- নতুন **Platform AI Control Center** সম্পূর্ণ **V2-Only** হিসেবে পুনর্গঠন করা হয়েছে।
- ড্যাশবোর্ডের ৫টি ট্যাব ও সব মডাল থেকে নিচের সব Legacy উপাদান সম্পূর্ণ বাদ দেওয়া হয়েছে:
  - `AI Mode vs Legacy Mode` গ্লোবাল সুইচ ও ব্যাজ।
  - `Force Legacy` বাটন/কন্ট্রোল।
  - Per-seller Legacy টগল।
- লাইভ Chrome ব্রাউজারে সম্পূর্ণ DOM স্ক্যানে `legacyMatches: []` (০টি Legacy স্ট্রিং/সুইচ) নিশ্চিত হয়েছে।
- বিদ্যমান Unified V2 AI Brain (`AiPipelineOrchestrator`, `UnderstandingService`, `ReplyGenerator`, `ProductResolver`, `QuantityResolverService`, `RuralAddressParser`, `OrderService` ইত্যাদি) এবং ৪টি চ্যানেল (TikTok, Facebook Messenger, Instagram, WhatsApp) ১০০% অক্ষুণ্ণ রাখা হয়েছে।
- কোনো নিষিদ্ধ প্রোভাইডার (Mistral, Groq, Cloudflare AI, Ollama ইত্যাদি) যুক্ত করা হয়নি।

---

## ৩. Database Schema ও Zero-Downtime Auto-Migration

**মাইগ্রেশন ফাইল:** `database/migrations/2027_01_01_000001_create_gemini_api_pool_tables.php` (লাইভ প্রোডাকশনে `637.64ms`-এ সফলভাবে সম্পন্ন)।

| টেবিল / কলাম | উদ্দেশ্য |
|---|---|
| `ai_api_configurations` | আনলিমিটেড ডাইনামিক Gemini API কনফিগারেশন (কোনো ২/৩/৫ হার্ডকোডেড লিমিট নেই)। `display_name`, `account_label`, `project_identifier`, `encrypted_api_key`, `key_last4`, `api_protocol`, `endpoint_base`, `default_model`, `priority`, `enabled`, `supports_vision`, `health_status`, `cooldown_until`, `daily_platform_cap`, `monthly_platform_cap`, request/error counters, `avg_latency_ms`, `last_tested_at`, `last_test_*`, `last_quota_error_at`, `quota_reset_hint`, এবং `SoftDeletes` (`deleted_at`)। |
| `ai_api_failover_events` | প্রতিটি অটোমেটিক ফেইলওভার ইভেন্টের অডিট ও ট্রেস (`from_api_configuration_id`, `to_api_configuration_id`, `task_type`, `model_identifier`, `trigger_error_type`, `http_status`, `error_summary`, `succeeded`, `is_test`, `latency_ms`)। |
| `ai_usage_logs.api_configuration_id` & `error_type` | প্রতিটি AI কল কোন Gemini API কনফিগারেশন দিয়ে গেছে এবং কী ধরনের এরর হয়েছে তা ট্র্যাক করার জন্য Nullable কলাম (পুরনো লগ অক্ষুণ্ণ)। |
| `seller_settings.ai_api_mode` | ডিফল্ট `'platform_managed'` — প্রতিটি সেলার ডিফল্টভাবে প্ল্যাটফর্মের কেন্দ্রীয় Gemini API Pool ব্যবহার করবে। |

### Zero-Downtime Auto-Migration
- মাইগ্রেশন চলার সময় স্বয়ংক্রিয়ভাবে `platform_settings.ai_integration.gemini_key_enc` থেকে বিদ্যমান লাইভ কী নিয়ে **`Gemini API 01`** (`••••••••VubQ`, `priority = 1`, `enabled = true`, `api_protocol = interactions_v1beta`, `default_model = gemini-3.5-flash-lite`) হিসেবে `ai_api_configurations`-এ সংরক্ষণ করা হয়েছে। অ্যাডমিনকে পুনরায় কী দিতে হয়নি এবং কোনো ডাউনটাইম হয়নি।

---

## ৪. Dynamic Multi-Gemini API Pool Management

- সম্পূর্ণ ডাটাবেস-চালিত ডাইনামিক পুল (`App\Models\AiApiConfiguration`) — ১টি, ৫টি, ১০টি বা ৫০+ যেকোনো সংখ্যক Gemini API কী যোগ করা যাবে।
- নতুন অ্যাডমিন API এন্ডপয়েন্ট (সবগুলো `PlatformSettingsController`-এ এবং `routes/web.php` + `RouteRegistry.php`-এ রেজিস্টার্ড):
  - `GET /admin/settings/ai-integration/pool` — ড্যাশবোর্ড পুল ও ফিল্টারড অ্যানালিটিক্স ডেটা।
  - `POST /admin/settings/ai-integration/pool` — নতুন Gemini API যোগ করা (অন্য কোনো কী ওভাররাইট হয় না)।
  - `PUT /admin/settings/ai-integration/pool/{apiConfig}` — এডিট করা (খালি `api_key` পাঠালে বিদ্যমান এনক্রিপ্টেড কী অক্ষুণ্ণ থাকে)।
  - `DELETE /admin/settings/ai-integration/pool/{apiConfig}` — Soft Delete (ঐতিহাসিক `ai_usage_logs` অক্ষুণ্ণ থাকে)।
  - `POST /admin/settings/ai-integration/pool/{apiConfig}/toggle` — Enable / Disable টগল।
  - `POST /admin/settings/ai-integration/pool/{apiConfig}/primary` — Primary (`priority = 1`) নির্ধারণ ও বাকিগুলোর প্রাইওরিটি সুন্দরভাবে পুনর্বিন্যাস।
  - `POST /admin/settings/ai-integration/pool/{apiConfig}/test` — সেভ করা API লাইভ টেস্ট।
  - `POST /admin/settings/ai-integration/pool/test-raw` — সেভ করার আগে মডালের ভেতর থেকে কাঁচা কী টেস্ট।
  - `POST /admin/settings/ai-integration/pool/test-pool` — Controlled Full API Pool & Failover টেস্ট।
  - `GET /admin/settings/ai-integration/pool/{apiConfig}/usage` — নির্দিষ্ট API-এর বিস্তারিত ব্যবহার ও ফেইলওভার ইতিহাস।

---

## ৫. Centralized Gemini API Router, Failover & Project Quota Grouping

**সার্ভিস:** `App\Services\Ai\GeminiApiPoolRouter` এবং `App\Services\Ai\Clients\GeminiClient`

- সব AI টাস্ক (`generate`, `multimodal` Vision, `embed`) এখন কেন্দ্রীয়ভাবে `GeminiApiPoolRouter::executeWithFailover()` হয়ে চলে। কোনো চ্যানেল বা সেলারের জন্য আলাদা রাউটার নেই।
- **Rotation Policy:**
  - `priority_failover` (ডিফল্ট): সবচেয়ে উচ্চ প্রাইওরিটির সুস্থ API প্রথমে বেছে নেয়; ফেইল করলে পরের সুস্থ API-তে চলে যায়।
  - `round_robin`: সুস্থ API-গুলোর মধ্যে সুষমভাবে রিকোয়েস্ট বণ্টন করে।
- **Smart Error Classification:**

| Error Type | HTTP / প্যাটার্ন | Health Status | Failover? | Cooldown |
|---|---|---|---|---|
| `auth_failed` | `401`, `403`, `400` + `API_KEY_INVALID` / `API key not valid` | `auth_failed` | হ্যাঁ | স্থায়ী (কী ঠিক না করা পর্যন্ত) |
| `invalid_model` | `404`, `model not found` | অপরিবর্তিত | না (অযথা ১০ কী ঘুরাবে না) | নেই |
| `malformed_request` | `400` (অন্যান্য) | অপরিবর্তিত | না | নেই |
| `quota_exhausted` | `429` + daily/per day/hours reset | `quota_exhausted` | হ্যাঁ | ১৮০০ সেকেন্ড (৩০ মি. safe recheck) |
| `rate_limited` | `429` (RPM limit) | `rate_limited` | হ্যাঁ | ৬০ সেকেন্ড |
| `temporary_failure` / `timeout` | `5xx`, timeout, network error | `degraded` | হ্যাঁ | ৪৫–৯০ সেকেন্ড |

- **Google Project-Level Quota Grouping:**
  - একই `project_identifier`-এর একাধিক API কী থাকলে, একটি কী `429` পেলে **একই রিকোয়েস্টের ভেতর** (`$exhaustedProjectsInCall`) এবং **পরবর্তী রিকোয়েস্টে** (`selectEligibleConfigs()`) ভিন্ন Google Project-এর কী-গুলোকে অগ্রাধিকার দিয়ে আগে ব্যবহার করা হয়।
- **Honest Quota Reporting:**
  - Google API-তে অফিসিয়াল বাকি কোটা দেখার এন্ডপয়েন্ট না থাকায় কখনোই ভুয়া কোটা তৈরি করা হয়নি।
  - প্রতিটি API-তে স্পষ্টভাবে দেখানো হয়: `Official quota: Not available through API` + প্ল্যাটফর্মের বাস্তব ব্যবহার (`today` / `month`) + অ্যাডমিনের ঐচ্ছিক `Daily/Monthly Platform Safety Cap` + Google-এর ৪২৯ রেসপন্স থেকে পাওয়া আসল `reset_hint` (যেমন `Retry in 2h12m23s`)।

---

## ৬. নিরাপত্তা, এনক্রিপশন ও Multi-Seller Isolation

- **Encryption:** প্রতিটি API কী Laravel `Crypt::encryptString()` দিয়ে এনক্রিপ্ট হয়ে `encrypted_api_key`-এ থাকে; মডেল থেকে `$hidden = ['encrypted_api_key']` করা আছে।
- **Zero Secret Leakage:** কোনো JSON রেসপন্স, Inertia প্রপ, এরর মেসেজ বা অডিট লগে কখনো আসল API কী যায় না—শুধু মাস্কড ফরম্যাট (`••••••••VubQ`) দেখানো হয়।
- **Strict Authorization:** সব ১০টি পুল এন্ডপয়েন্টে ৩ স্তরের সুরক্ষা আছে—`auth`, `PermissionGate` (`RouteRegistry.php`), এবং কন্ট্রোলারে `abort_unless((bool) $request->user()?->is_platform_admin, 403)`।
- **Seller Isolation:** নন-অ্যাডমিন সেলার `GET /admin/settings/ai-integration/pool`-এ `403 Forbidden` পায় এবং `/settings?group=platform_ai` ভিজিট করলে কোনো `aiPoolData` বা API কী পায় না।
- **Audit Trail:** API যোগ, এডিট, ডিলিট, টগল, প্রাইমারি পরিবর্তন—সবকিছু `ai_audit_logs`-এ লিপিবদ্ধ হয়।

---

## ৭. প্রোডাকশনে বাস্তব Acceptance Test ও Chrome Browser QA ফলাফল

সব টেস্ট সরাসরি লাইভ প্রোডাকশন সার্ভার (`/home/scalenow/skaleupbd`) ও লাইভ ওয়েবসাইটে (`https://scalenowbd.com`) চালানো হয়েছে। কোনো বাস্তব কাস্টমার বা Sitara Fashion (`Business #9`)-এর ডেটা স্পর্শ করা হয়নি; অস্থায়ী QA টেস্ট রেকর্ডগুলো টেস্ট শেষে সম্পূর্ণ পরিষ্কার করা হয়েছে।

| টেস্ট আইডি | পরীক্ষার বিষয় | স্ট্যাটাস | বাস্তব প্রমাণ (Live Production Evidence) |
|---|---|---|---|
| **Test A & B** | Dynamic Multi-API CRUD, Persistence, No Hardcoded Cap & Secret Protection | **PASS** | ৪টি অতিরিক্ত API যোগ করে মোট ৫টি API সংরক্ষণ প্রমাণিত; `Gemini API 01` অক্ষুণ্ণ; খালি কী দিয়ে এডিটে এনক্রিপ্টেড কী সংরক্ষিত; টগল (Disable/Enable), Usage এন্ডপয়েন্ট, Soft Delete সফল; JSON-এ `secret_leaked_in_json: false`। |
| **Test C** | Individual API Testing (Invalid Key, Invalid Model, Real Primary Key) | **PASS** | ভুয়া কী -> `HTTP 400 (auth_failed): API key not valid`; ভুয়া মডেল (`gemini-nonexistent-model-qa-999`) -> `HTTP 404 (invalid_model)`; আসল `Gemini API 01` (`gemini-3.5-flash-lite`) -> বাস্তব Google রেসপন্স `HTTP 429 (quota_exhausted, Retry in 2h12m23s)` এবং `reset_hint` স্বয়ংক্রিয়ভাবে ক্যাপচার্ড। |
| **Test D & D2** | Multi-Hop Automatic Failover (`429 -> Project-Skip -> 503 -> 200 OK`) & Full Pool Test | **PASS** | `executeWithFailover()`-এ `QA Hop 1 (hop-proj-A)` `429` পেয়ে `quota_exhausted` -> একই প্রজেক্টের `QA Hop 2 (hop-proj-A)` স্বয়ংক্রিয়ভাবে স্কিপ (`skipped_same_project_quota`) -> `QA Hop 3 (hop-proj-B)` `503` পেয়ে `degraded` -> `QA Hop 4 (hop-proj-C)` `200 OK` দিয়ে সফল (`failover_attempts: 2`, `failover_events_logged: 2`)। `POST .../test-pool` -> `ok: true`। |
| **Test E & E2** | Real Usage Analytics, Honest Quota & Project Quota Grouping | **PASS** | সব API-তে `official_quota: "Not available through API"`, আজকের রিয়েল রিকোয়েস্ট (`125`), `daily_series` (৭ দিন), এবং `qa-proj-alpha` প্রজেক্টে ২টি API একত্রে গ্রুপ হয়ে `is_shared_project: true` দেখিয়েছে। |
| **Test F** | Unified V2 Pipeline Regression (`Business #12` Dry-Run) | **PARTIAL (Quota-Limited)** | `Gemini API 01` লাইভ ফ্রি-টিয়ার `500 RPD` কোটা শেষ থাকায় (এবং প্রোডাকশনে ২য় কী এখনো যোগ না করায়) V2 অর্কেস্ট্রেটর ক্র্যাশ না করে নিরাপদ ফলব্যাক উত্তর (`"Ektu opekkha korun, amader protinidhi shighroi janaben."`) দিয়েছে। ২য় সুস্থ Gemini কী যোগ করার সাথে সাথে এটি পূর্ণ LLM উত্তরে চলে যাবে। |
| **Test G** | Non-Admin Seller Authorization & Isolation | **PASS** | নন-অ্যাডমিন সেলার (`User #8`, `Business #6`): `GET /admin/settings/ai-integration/pool` -> **`403 Forbidden`**, `POST .../test-pool` -> **`419`** (CSRF + 403 protected), `seller_settings_contains_aiPoolData: false`; প্ল্যাটফর্ম অ্যাডমিন `GET .../pool` -> **`200 OK`**, `secret_leaked: false`। |
| **Test H** | Live Site Health & Queue Integrity | **PASS** | `https://scalenowbd.com` -> **`HTTP 200`**, `failed_jobs = 0`, `post_cleanup_total_apis = 1` (শুধু আসল `Gemini API 01`)। |
| **Browser QA (1–9)** | Live Chrome Inspection on `https://scalenowbd.com/settings?group=platform_ai` | **PASS (9/9)** | `HTTP 200`, **০টি JS কনসোল এরর**, **০টি 403/404/500 নেটওয়ার্ক এরর** (৩৮২+ রিকোয়েস্ট), **০টি Legacy Mode UI**, ৫টি ট্যাব (`Overview`, `API Management`, `Model Routing`, `Analytics`, `Testing & Logs`) ও `+ Add New Gemini API` মডাল নিখুঁতভাবে রেন্ডার ও কাজ করেছে। |

---

## ৮. লাইভ ভেরিফিকেশনের সময় পাওয়া বাগ ও তাৎক্ষণিক ফিক্স

১. **Pool Cooldown Bypass Guard (`GeminiApiPoolRouter.php`):** আগে সব কনফিগার করা API কুলডাউন বা ডিজেবল থাকলে `$configs === []` অবস্থায় পুরনো `rawStoredGeminiKey()` ফলব্যাক চলার ঝুঁকি ছিল। এখন `ai_api_configurations` টেবিলে কোনো Gemini রো থাকলে আর কখনোই কুলডাউন বা অ্যাডমিন-ডিজেবল বাইপাস হবে না।  
২. **Nested Google Auth Error Extraction (`GeminiApiPoolRouter.php`):** Google-এর নেস্টেড JSON এরর স্ট্রাকচার থেকে `API_KEY_INVALID` / `API key not valid` সঠিকভাবে পার্স করে `auth_failed` হিসেবে চিহ্নিত করা হয়েছে (আগে `400 malformed_request` আসছিল)।  
৩. **Mid-Request Same-Project Skip (`GeminiApiPoolRouter.php`):** একই রিকোয়েস্টের ফেইলওভার লুপে একটি প্রজেক্ট `429` পেলে সেই একই প্রজেক্টের বাকি কী-গুলোকে সাথে সাথে স্কিপ করে ভিন্ন প্রজেক্টে যাওয়ার লজিক যুক্ত করা হয়েছে।  
৪. **Live Chrome UI Polish (`PlatformAiIntegration.jsx`):** API Management ট্যাবের বাটনে ডুপ্লিকেট `+` চিহ্ন (`+ + Add New Gemini API`) ঠিক করে `Add New Gemini API` করা হয়েছে এবং মডালের `API Protocol` ড্রপডাউনে `pr-8` যোগ করে শেভরন ওভারল্যাপ দূর করা হয়েছে।

---

## ৯. পরিবর্তিত ও নতুন ফাইল এবং Git Commits

**গিটহাব ব্রাঞ্চ:** `ui-redesign` (`https://github.com/sufuan/skaleupbd.git`)  
**ডিপ্লয়েড কমিটসমূহ:**
- `9a4bd22` — `feat(platform-ai): rebuild Platform AI Control Center with dynamic multi-Gemini API pool and automatic failover` (২৪টি ফাইল)
- `87582a9` — `fix(platform-ai): respect pool cooldowns, extract nested Gemini auth errors, and skip exhausted projects mid-failover`
- পরবর্তী কমিট — ছোট ২টি UI পলিশ ও এই চূড়ান্ত রিপোর্ট (`GEMINI_API_POOL_REPORT.md`)

**মূল ফাইল তালিকা:**
- `database/migrations/2027_01_01_000001_create_gemini_api_pool_tables.php` *(নতুন)*
- `app/Models/AiApiConfiguration.php` *(নতুন)*
- `app/Models/AiApiFailoverEvent.php` *(নতুন)*
- `app/Services/Ai/GeminiApiPoolRouter.php` *(নতুন)*
- `app/Services/Ai/GeminiPoolAnalyticsService.php` *(নতুন)*
- `app/Services/Ai/Clients/GeminiClient.php`, `RoutedLLMClient.php`, `AiConfigService.php`, `UsageMeterService.php`
- `app/Services/Ai/DTO/LLMResponse.php`, `EmbeddingResponse.php`
- `app/Services/Ai/Pipeline/UnderstandingService.php`, `ReplyGenerator.php`, `SummaryUpdater.php`, `MessageNormalizer.php`, `HybridRetriever.php`, `KnowledgeIndexer.php`
- `app/Http/Controllers/PlatformSettingsController.php`, `SettingsController.php`
- `app/Services/PlatformDynamicSettings.php`, `app/Support/RouteRegistry.php`, `routes/web.php`
- `resources/js/Pages/Settings/PlatformAiIntegration.jsx`, `resources/js/Pages/Settings/Index.jsx`

---

## ১০. বর্তমান সীমাবদ্ধতা ও পরবর্তী করণীয় (Operational Recommendations)

1. **বহু Google Project-এর Gemini API কী যোগ করা (সবচেয়ে জরুরি):** বর্তমানে প্রোডাকশনে শুধু ১টি ফ্রি-টিয়ার কী (`Gemini API 01`) আছে, যার `500 RPD` কোটা আজ শেষ হয়ে গেছে। এখন `https://scalenowbd.com/settings?group=platform_ai` -> **API Management** -> **`+ Add New Gemini API`** থেকে ভিন্ন ভিন্ন Google Cloud Project-এর ২য়, ৩য়, ৪র্থ Gemini API কী (প্রতিটির জন্য আলাদা `Google Project Identifier` দিয়ে) যোগ করে **Test API** -> **Save API** করুন। এরপর একটি কী ৪২৯ পেলেই স্বয়ংক্রিয়ভাবে পরের প্রজেক্টের কী দিয়ে লাইভ কাস্টমার রিপ্লাই চলতে থাকবে।
2. **Rollback পরিকল্পনা:** কোনো জরুরি প্রয়োজনে `git checkout 2719501` দিয়ে আগের ভার্সনে ফেরা সম্ভব; নতুন টেবিলগুলো সম্পূর্ণ additive হওয়ায় আগের কোনো টেবিল বা ডেটা নষ্ট হয়নি।
