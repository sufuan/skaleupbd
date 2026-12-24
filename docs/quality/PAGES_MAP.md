# Scalenow Bd — Inertia Pages Map (Part 0.5)

- **মোট Inertia পেজ (`resources/js/Pages/**/*.jsx`):** 161
- প্রতিটি পেজের লাইন সংখ্যা, কোন কন্ট্রোলার রেন্ডার করে, কোন মূল কম্পোনেন্ট ও API/fetch endpoint কল করে তার ম্যাপ।

| Page | Lines | Rendered By | API / Route Calls Found |
|---|---:|---|---|
| `Account/Status` | 158 | `app/Http/Controllers/AccountStatusController.php` | `/billing` |
| `Ads/ConnectHelp` | 170 | *(none/partial)* | - |
| `Ads/Dashboard` | 525 | `app/Http/Controllers/MetaAdsController.php` | `/ads`, `/ads/meta`, `/ads/options`, `/ads/record-spend` |
| `Ads/Index` | 103 | *(none/partial)* | `/ads/connect`, `/ads/disconnect` |
| `Ads/Meta` | 273 | `app/Http/Controllers/MetaAdsController.php` | `/ads/ad-profit`, `/ads/meta`, `/ads/record-spend`, `/ads/sync` |
| `Ads/Platform` | 102 | `app/Http/Controllers/MetaAdsController.php` | `/ads/google`, `/ads/record-spend`, `/ads/tiktok` |
| `Ads/Profit` | 249 | `app/Http/Controllers/MetaAdsController.php` | `/ads/ad-profit`, `/ads/record-spend` |
| `Ads/RecordSpend` | 264 | `app/Http/Controllers/MetaAdsController.php` | `/ads/ad-profit`, `/ads/record-spend`, `/ads/spend`, `/finance/income-expense` |
| `Ads/shared` | 282 | *(none/partial)* | `/ads`, `/ads/ad-profit`, `/ads/auto-sync`, `/ads/meta` |
| `Auth/ConfirmPassword` | 59 | `app/Http/Controllers/Auth/ConfirmablePasswordController.php` | - |
| `Auth/ForgotPassword` | 60 | `app/Http/Controllers/Auth/PasswordResetLinkController.php` | - |
| `Auth/Login` | 156 | `app/Http/Controllers/Auth/AuthenticatedSessionController.php` | - |
| `Auth/Register` | 288 | `app/Http/Controllers/Auth/RegisteredUserController.php` | - |
| `Auth/ResetPassword` | 109 | `app/Http/Controllers/Auth/NewPasswordController.php` | - |
| `Auth/TotpChallenge` | 64 | `app/Http/Controllers/Auth/TotpController.php` | - |
| `Auth/TotpSetup` | 154 | `app/Http/Controllers/Auth/TotpController.php` | - |
| `Auth/VerifyEmail` | 46 | `app/Http/Controllers/Auth/EmailVerificationPromptController.php` | - |
| `Auth/VerifyRegistration` | 123 | `app/Http/Controllers/Auth/RegistrationVerificationController.php` | - |
| `Billing/Index` | 1038 | `app/Http/Controllers/BillingController.php` | `/billing`, `/billing/claims` |
| `Billing/PaySimulation` | 259 | `app/Http/Controllers/BillingController.php` | `/billing` |
| `CallCenter/Dashboard` | 176 | `app/Http/Controllers/CallCenterController.php` | `/call-center/missed`, `/call-center/orders`, `/call-center/report`, `/call-center/setup` |
| `CallCenter/History` | 194 | `app/Http/Controllers/CallCenterController.php` | `/call-center/history` |
| `CallCenter/Inactive` | 50 | `app/Http/Middleware/CallCenterSetupGate.php` | `/orders` |
| `CallCenter/Missed` | 195 | `app/Http/Controllers/CallCenterController.php` | - |
| `CallCenter/Orders` | 431 | `app/Http/Controllers/CallCenterController.php` | `/call-center/auto/run`, `/call-center/auto/settings` |
| `CallCenter/Report` | 425 | `app/Http/Controllers/CallCenterController.php` | `/call-center/reviews` |
| `CallCenter/Setup` | 1005 | `app/Http/Controllers/CallCenterController.php` | `/call-center/dashboard`, `/call-center/number/shared`, `/call-center/package-contact`, `/call-center/settings/late-minutes` |
| `Customers/Index` | 400 | `app/Http/Controllers/CustomersController.php` | `/customers`, `/customers/upload` |
| `Customers/Show` | 350 | `app/Http/Controllers/CustomersController.php` | `/customers` |
| `Customers/Upload` | 297 | `app/Http/Controllers/CustomersController.php` | `/customers`, `/customers/sample-csv`, `/customers/upload` |
| `Dashboard` | 2090 | `app/Http/Controllers/DashboardController.php` | `/ads`, `/ads/ad-profit`, `/billing`, `/customers` |
| `Delivery/InvoiceUpload` | 676 | `app/Http/Controllers/CourierLedgerController.php` | `/delivery/invoice/confirm`, `/delivery/invoice/preview`, `/delivery/payments`, `/delivery/payments/propose` |
| `Delivery/Ledger` | 582 | `app/Http/Controllers/CourierLedgerController.php` | `/delivery/invoice` |
| `Delivery/Parcels` | 1191 | `app/Http/Controllers/DeliveryController.php` | `/delivery/entries/export`, `/delivery/parcels`, `/delivery/ready` |
| `Delivery/ReadyToShip` | 471 | `app/Http/Controllers/DeliveryController.php` | `/delivery/ready`, `/delivery/send-bulk`, `/orders` |
| `Delivery/Scan` | 518 | `app/Http/Controllers/DeliveryController.php` | `/delivery/scan` |
| `Finance/Accounts` | 371 | `app/Http/Controllers/FinanceController.php` | `/finance/accounts` |
| `Finance/CashFlow` | 429 | `app/Http/Controllers/FinanceController.php` | `/finance/cash-flow`, `/finance/close-month` |
| `Finance/Dashboard` | 688 | `app/Http/Controllers/FinanceController.php` | `/delivery/ledger`, `/finance`, `/finance/accounts`, `/finance/cash-flow` |
| `Finance/EntrySheet` | 285 | *(none/partial)* | `/finance/transactions` |
| `Finance/IncomeExpense` | 597 | `app/Http/Controllers/FinanceController.php` | `/finance/categories`, `/finance/income-expense`, `/finance/income-expense/export` |
| `Help/FacebookSetup` | 197 | `app/Http/Controllers/ChannelSetupGuideController.php` | `/messages` |
| `Help/TikTokSetup` | 161 | `app/Http/Controllers/ChannelSetupGuideController.php` | - |
| `Help/WhatsAppSetup` | 341 | `app/Http/Controllers/ChannelSetupGuideController.php` | `/messages` |
| `Hrm/Attendance` | 652 | `app/Http/Controllers/HrmController.php` | `/hrm/attendance`, `/hrm/attendance/break`, `/hrm/attendance/check-in`, `/hrm/attendance/check-out` |
| `Hrm/Dashboard` | 112 | `app/Http/Controllers/HrmController.php` | `/hrm/attendance`, `/hrm/departments`, `/hrm/payroll`, `/hrm/settings` |
| `Hrm/Departments` | 445 | `app/Http/Controllers/HrmController.php` | `/hrm/departments`, `/hrm/sops` |
| `Hrm/Payroll` | 561 | `app/Http/Controllers/PayrollController.php` | `/hrm/payroll`, `/hrm/payroll/build` |
| `Hrm/Settings` | 286 | `app/Http/Controllers/HrmController.php` | `/hrm/holidays`, `/hrm/settings` |
| `Hrm/parts` | 386 | *(none/partial)* | - |
| `Inventory/AddProduct` | 84 | `app/Http/Controllers/InventoryController.php` | `/inventory/products` |
| `Inventory/Branches` | 388 | `app/Http/Controllers/InventoryOpsController.php` | `/inventory/branches`, `/inventory/branches/toggle-stock`, `/inventory/transfers` |
| `Inventory/Dashboard` | 630 | `app/Http/Controllers/InventoryController.php` | `/inventory/branches`, `/inventory/products`, `/inventory/products/create`, `/inventory/products/import` |
| `Inventory/Ledger` | 412 | `app/Http/Controllers/InventoryOpsController.php` | `/inventory/dashboard`, `/inventory/ledger` |
| `Inventory/ProductFields` | 595 | *(none/partial)* | `/inventory/categories` |
| `Inventory/ProductPurchaseHistory` | 72 | `app/Http/Controllers/PurchaseController.php` | `/inventory/products`, `/suppliers` |
| `Inventory/Products` | 1268 | `app/Http/Controllers/InventoryController.php` | `/inventory/brands`, `/inventory/categories`, `/inventory/products`, `/inventory/products/create` |
| `Inventory/Warranty` | 424 | `app/Http/Controllers/InventoryOpsController.php` | `/inventory/warranty`, `/inventory/warranty-settings` |
| `Landing` | 117 | `app/Http/Controllers/LandingController.php` | - |
| `Marketing/Automation` | 369 | `app/Http/Controllers/MarketingController.php` | `/marketing/templates` |
| `Marketing/Growth` | 542 | `app/Http/Controllers/GrowthController.php` | `/marketing/growth` |
| `Marketing/Report` | 272 | `app/Http/Controllers/MarketingController.php` | `/marketing/report`, `/marketing/report/window` |
| `Marketing/Sms` | 393 | `app/Http/Controllers/MarketingController.php` | `/marketing/sms/send` |
| `Marketing/parts` | 23 | *(none/partial)* | - |
| `Messages/AiActivity` | 478 | `app/Http/Controllers/MessagesController.php` | `/messages/comments`, `/messages/inbox` |
| `Messages/Comments` | 479 | `app/Http/Controllers/CommentsController.php` | `/messages/activity`, `/messages/inbox` |
| `Messages/Inbox` | 2095 | `app/Http/Controllers/MessagesController.php` | `/messages/activity`, `/messages/inbox`, `/messages/panic`, `/orders/create` |
| `Module/Placeholder` | 59 | `routes/web.php` | - |
| `Orders/AutoCall` | 397 | `app/Http/Controllers/OrderToolsController.php` | `/orders`, `/orders/autocall/log` |
| `Orders/AutoPick` | 141 | `app/Http/Controllers/OrderToolsController.php` | `/orders`, `/orders/autopick/toggle` |
| `Orders/BlockList` | 320 | `app/Http/Controllers/OrderToolsController.php` | `/orders/block-list`, `/orders/block-list/cleanup` |
| `Orders/Create` | 1085 | `app/Http/Controllers/OrderController.php` | `/orders` |
| `Orders/Dashboard` | 280 | `app/Http/Controllers/OrderToolsController.php` | `/orders`, `/orders/dashboard`, `/orders/dashboard/export` |
| `Orders/Index` | 1191 | `app/Http/Controllers/OrderController.php` | `/call-center/setup`, `/orders`, `/orders/bulk-status`, `/orders/create` |
| `Orders/Invoice` | 345 | `app/Http/Controllers/OrderController.php` | `/orders` |
| `Orders/PackingSlip` | 232 | `app/Http/Controllers/DeliveryController.php` | `/delivery/ready` |
| `Orders/PosIndex` | 695 | `app/Http/Controllers/OrderController.php` | `/orders`, `/orders/pos`, `/pos` |
| `Orders/Preorders` | 265 | `app/Http/Controllers/OrderToolsController.php` | `/orders/create`, `/orders/preorders` |
| `Orders/Show` | 2107 | `app/Http/Controllers/OrderController.php` | `/delivery/scan`, `/orders`, `/settings`, `/settings/courier-methods` |
| `Orders/SuperEdit` | 237 | `app/Http/Controllers/OrderToolsController.php` | `/orders`, `/orders/super-edit` |
| `Orders/ui` | 174 | *(none/partial)* | - |
| `Platform/AuditLog` | 287 | `app/Http/Controllers/PlatformController.php` | - |
| `Platform/CallCenter/AdminShell` | 221 | *(none/partial)* | `/admin/call-center`, `/admin/call-center/activity-log`, `/admin/call-center/approvals`, `/admin/call-center/contact-leads` |
| `Platform/CallCenter/Approvals` | 222 | `app/Http/Controllers/CallCenterAdminController.php` | - |
| `Platform/CallCenter/Audit` | 43 | `app/Http/Controllers/CallCenterAdminController.php` | - |
| `Platform/CallCenter/Leads` | 143 | `app/Http/Controllers/CallCenterAdminController.php` | - |
| `Platform/CallCenter/Numbers` | 258 | `app/Http/Controllers/CallCenterAdminController.php` | `/admin/call-center/number-stock` |
| `Platform/CallCenter/Overview` | 215 | `app/Http/Controllers/CallCenterAdminController.php` | `/admin/call-center/approvals`, `/admin/call-center/contact-leads`, `/admin/call-center/number-stock`, `/admin/call-center/sellers` |
| `Platform/CallCenter/Pricing` | 209 | `app/Http/Controllers/CallCenterAdminController.php` | `/admin/call-center/packages-pricing/settings` |
| `Platform/CallCenter/Sellers` | 333 | `app/Http/Controllers/CallCenterAdminController.php` | - |
| `Platform/CallCenter/Usage` | 73 | `app/Http/Controllers/CallCenterAdminController.php` | `/admin/call-center/usage-reports` |
| `Platform/Claims` | 366 | `app/Http/Controllers/PlatformController.php` | - |
| `Platform/Dashboard` | 1079 | `app/Http/Controllers/DashboardController.php`, `app/Http/Controllers/PlatformController.php` | `/admin/claims`, `/admin/sellers` |
| `Platform/SellerDetail` | 801 | `app/Http/Controllers/PlatformController.php` | `/admin/sellers` |
| `Platform/Sellers` | 318 | `app/Http/Controllers/PlatformController.php` | `/admin/sellers` |
| `Platform/Storefronts` | 578 | `app/Http/Controllers/PlatformStorefrontController.php` | - |
| `Pos/Index` | 1827 | `app/Http/Controllers/PosController.php` | `/billing`, `/inventory/products`, `/orders/pos`, `/pos` |
| `Pricing` | 241 | `app/Http/Controllers/PricingController.php` | `/admin/login` |
| `PrivacyPolicy` | 273 | `routes/web.php` | `/admin/login` |
| `Profile/Edit` | 268 | `app/Http/Controllers/ProfileController.php` | `/settings` |
| `Profile/Partials/DeleteUserForm` | 118 | *(none/partial)* | - |
| `Profile/Partials/UpdatePasswordForm` | 161 | *(none/partial)* | - |
| `Profile/Partials/UpdateProfileInformationForm` | 111 | *(none/partial)* | - |
| `Purchase/Create` | 135 | `app/Http/Controllers/PurchaseController.php` | `/purchases` |
| `Purchase/Dashboard` | 246 | `app/Http/Controllers/PurchaseController.php` | `/purchases`, `/purchases/create`, `/suppliers` |
| `Purchase/Index` | 289 | `app/Http/Controllers/PurchaseController.php` | `/purchases`, `/purchases/create`, `/purchases/quick` |
| `Purchase/QuickStock` | 83 | `app/Http/Controllers/PurchaseController.php` | `/purchases`, `/purchases/quick` |
| `Purchase/Receive` | 220 | `app/Http/Controllers/PurchaseController.php` | - |
| `Purchase/Show` | 223 | `app/Http/Controllers/PurchaseController.php` | `/purchases` |
| `Purchase/SupplierShow` | 124 | `app/Http/Controllers/PurchaseController.php` | `/suppliers` |
| `Purchase/Suppliers` | 402 | `app/Http/Controllers/PurchaseController.php` | `/suppliers` |
| `Purchase/Voucher` | 117 | `app/Http/Controllers/PurchaseController.php` | - |
| `Purchase/shared` | 300 | *(none/partial)* | - |
| `Reports/Call` | 132 | `app/Http/Controllers/ReportsController.php` | `/call-center/report`, `/reports/call` |
| `Reports/Courier` | 150 | `app/Http/Controllers/ReportsController.php` | `/delivery/ready`, `/reports/courier` |
| `Reports/Customer` | 156 | `app/Http/Controllers/ReportsController.php` | `/customers`, `/reports/customer` |
| `Reports/Employee` | 148 | `app/Http/Controllers/ReportsController.php` | `/hrm/attendance`, `/reports/employee` |
| `Reports/Limits` | 69 | `app/Http/Controllers/ReportsController.php` | `/billing`, `/marketing/sms`, `/settings` |
| `Reports/Order` | 153 | `app/Http/Controllers/ReportsController.php` | `/reports/order` |
| `Reports/Pl` | 242 | `app/Http/Controllers/ReportsController.php` | `/finance`, `/finance/income-expense`, `/reports`, `/reports/order` |
| `Reports/Product` | 175 | `app/Http/Controllers/ReportsController.php` | `/reports/product` |
| `Reports/parts` | 121 | *(none/partial)* | `/reports`, `/reports/call`, `/reports/courier`, `/reports/customer` |
| `Settings/AdminSellerMenusPanel` | 160 | *(none/partial)* | `/admin/settings/seller-features-menu` |
| `Settings/AdminZernioStatus` | 122 | `app/Http/Controllers/ZernioSettingsController.php` | - |
| `Settings/AdsSettingsPanel` | 570 | *(none/partial)* | `/ads/accounts`, `/ads/connect`, `/ads/disconnect`, `/ads/meta` |
| `Settings/AiSettingsWorkspace` | 1541 | *(none/partial)* | `/settings/ai-behavior`, `/settings/ai-knowledge`, `/settings/ai-negotiation`, `/settings/ai-policies` |
| `Settings/CourierSettings` | 602 | *(none/partial)* | `/settings/courier-rules`, `/settings/couriers` |
| `Settings/FacebookChannelCard` | 333 | *(none/partial)* | `/settings/my-channels`, `/settings/my-channels/check`, `/settings/my-channels/disconnect`, `/settings/my-channels/pages` |
| `Settings/Index` | 3834 | `app/Http/Controllers/SettingsController.php` | `/admin/sellers`, `/billing`, `/call-center/auto/toggle`, `/call-center/dashboard` |
| `Settings/PaymentGatewayForm` | 80 | *(none/partial)* | - |
| `Settings/PixelSettings` | 198 | *(none/partial)* | - |
| `Settings/PlatformAiIntegration` | 695 | *(none/partial)* | `/admin/settings/ai-integration`, `/admin/settings/ai-integration/force-legacy`, `/admin/settings/ai-integration/test`, `/admin/settings/ai-integration/test-message` |
| `Settings/PlatformDynamicSettings` | 939 | *(none/partial)* | `/admin/sellers`, `/admin/settings/ai-limits`, `/admin/settings/branding`, `/admin/settings/call-center-pricing` |
| `Settings/SmsOtpPanel` | 238 | *(none/partial)* | `/marketing/sms`, `/settings/marketing-sms`, `/settings/sms-check`, `/settings/sms-test` |
| `Settings/StaffRoles` | 266 | *(none/partial)* | `/settings/staff`, `/settings/staff-roles` |
| `Settings/TemplatesStudio` | 764 | *(none/partial)* | `/settings/templates` |
| `Settings/ZernioMessengerCard` | 213 | *(none/partial)* | `/settings/channels/messenger/connect`, `/settings/channels/messenger/disconnect` |
| `Settings/ZernioSettingsCard` | 166 | *(none/partial)* | `/admin/settings/zernio`, `/admin/settings/zernio/mapping` |
| `Storefront/Branding` | 242 | *(none/partial)* | `/storefront/branding` |
| `Storefront/Builder` | 420 | *(none/partial)* | `/storefront/builder`, `/storefront/images` |
| `Storefront/Connect` | 523 | `app/Http/Controllers/StorefrontController.php` | `/billing`, `/storefront`, `/storefront/connect/key`, `/storefront/connect/test-order` |
| `Storefront/DomainLocked` | 21 | *(none/partial)* | `/billing` |
| `Storefront/Domains` | 202 | *(none/partial)* | `/storefront/domains`, `/storefront/domains/verify` |
| `Storefront/Editor` | 341 | `app/Http/Controllers/StorefrontController.php` | `/storefront/images`, `/storefront/pages` |
| `Storefront/Overview` | 610 | `app/Http/Controllers/StorefrontController.php` | `/billing`, `/storefront/connect`, `/storefront/pages`, `/storefront/publish` |
| `Storefront/Pages` | 374 | `app/Http/Controllers/StorefrontController.php` | `/storefront/pages`, `/storefront/wizard` |
| `Storefront/Published` | 91 | `app/Http/Controllers/StorefrontController.php` | `/storefront`, `/storefront/pages`, `/storefront/settings` |
| `Storefront/Settings` | 608 | `app/Http/Controllers/StorefrontController.php` | `/storefront/domains`, `/storefront/logo`, `/storefront/settings` |
| `Storefront/Setup` | 1336 | `app/Http/Controllers/StorefrontController.php` | `/billing`, `/call-center/connect`, `/storefront`, `/storefront/connect/key` |
| `Storefront/Subdomain` | 146 | *(none/partial)* | `/storefront/subdomain` |
| `Storefront/Wizard` | 252 | `app/Http/Controllers/StorefrontController.php` | `/storefront/connect`, `/storefront/logo`, `/storefront/onboarding`, `/storefront/settings` |
| `Storefront/partials/ApiKeySection` | 256 | *(none/partial)* | `/storefront/integrations/keys` |
| `Storefront/partials/ConnectionHealthCard` | 204 | *(none/partial)* | - |
| `Storefront/partials/ProductMappingSection` | 243 | *(none/partial)* | `/storefront/integrations/products` |
| `Storefront/partials/WebhookSection` | 348 | *(none/partial)* | `/billing`, `/storefront/integrations/webhook` |
| `Storefront/partials/WooConnectSection` | 604 | *(none/partial)* | `/billing`, `/storefront/integrations/woo` |
| `Storefront/partials/WooStatusMapSection` | 231 | *(none/partial)* | `/storefront/integrations/woo` |
| `WorkInbox/Control` | 447 | `app/Http/Controllers/WorkInboxController.php` | `/work-inbox/control`, `/work-inbox/my`, `/work-inbox/settings` |
| `WorkInbox/MyWork` | 249 | `app/Http/Controllers/WorkInboxController.php` | `/work-inbox/control`, `/work-inbox/settings`, `/work-inbox/tasks/bulk-done` |
| `WorkInbox/Settings` | 342 | `app/Http/Controllers/WorkInboxController.php` | `/work-inbox/control`, `/work-inbox/my`, `/work-inbox/settings` |
| `WorkInbox/parts` | 338 | *(none/partial)* | `/work-inbox/settings`, `/work-inbox/tasks` |

## Direct-render রেফারেন্স নেই (সম্ভবত Partial / Child Component): 40টি

- `Ads/ConnectHelp`
- `Ads/Index`
- `Ads/shared`
- `Finance/EntrySheet`
- `Hrm/parts`
- `Inventory/ProductFields`
- `Marketing/parts`
- `Orders/ui`
- `Platform/CallCenter/AdminShell`
- `Profile/Partials/DeleteUserForm`
- `Profile/Partials/UpdatePasswordForm`
- `Profile/Partials/UpdateProfileInformationForm`
- `Purchase/shared`
- `Reports/parts`
- `Settings/AdminSellerMenusPanel`
- `Settings/AdsSettingsPanel`
- `Settings/AiSettingsWorkspace`
- `Settings/CourierSettings`
- `Settings/FacebookChannelCard`
- `Settings/PaymentGatewayForm`
- `Settings/PixelSettings`
- `Settings/PlatformAiIntegration`
- `Settings/PlatformDynamicSettings`
- `Settings/SmsOtpPanel`
- `Settings/StaffRoles`
- `Settings/TemplatesStudio`
- `Settings/ZernioMessengerCard`
- `Settings/ZernioSettingsCard`
- `Storefront/Branding`
- `Storefront/Builder`
- `Storefront/DomainLocked`
- `Storefront/Domains`
- `Storefront/Subdomain`
- `Storefront/partials/ApiKeySection`
- `Storefront/partials/ConnectionHealthCard`
- `Storefront/partials/ProductMappingSection`
- `Storefront/partials/WebhookSection`
- `Storefront/partials/WooConnectSection`
- `Storefront/partials/WooStatusMapSection`
- `WorkInbox/parts`