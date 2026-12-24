# Scalenow Bd — Routes & Permissions Matrix (Part 0.4)

- **মোট রাউট:** 626
- **No-Auth রাউট:** 40
- **API/Webhook রাউট (Throttle ছাড়া):** 16
- **উৎস:** `php artisan route:list --json` + `app/Support/RouteRegistry.php`

## API / Webhook রাউট যেগুলোতে Throttle নেই (গুরুত্বপূর্ণ)

| Method | URI | Name | Action |
|---|---|---|---|
| `POST` | `/api/webhooks/carrybee/dm/{method}` | `api.webhooks.carrybee` | `App\Http\Controllers\WebhookController@carrybee` |
| `POST` | `/api/webhooks/ecourier/dm/{method}` | `api.webhooks.ecourier` | `App\Http\Controllers\WebhookController@ecourier` |
| `POST` | `/api/webhooks/paperfly/dm/{method}` | `api.webhooks.paperfly` | `App\Http\Controllers\WebhookController@paperfly` |
| `POST` | `/api/webhooks/pathao/dm/{method}` | `api.webhooks.pathao` | `App\Http\Controllers\WebhookController@pathao` |
| `POST` | `/api/webhooks/redx/dm/{method}` | `api.webhooks.redx` | `App\Http\Controllers\WebhookController@redx` |
| `POST` | `/api/webhooks/sms/nishchit` | `api.webhooks.sms.nishchit` | `App\Http\Controllers\SmsWebhookController@nishchit` |
| `POST` | `/api/webhooks/steadfast/dm/{method}` | `api.webhooks.steadfast` | `App\Http\Controllers\WebhookController@steadfast` |
| `POST` | `/api/webhooks/woo-auth` | `api.webhooks.woo-auth` | `App\Http\Controllers\Integrations\WooAuthCallbackController@receive` |
| `POST` | `/api/webhooks/woo/{token}/{type}/{event}` | `api.webhooks.woocommerce` | `App\Http\Controllers\Integrations\WooWebhookController@receive` |
| `POST` | `/storefront/connect/webhook` | `storefront.connect.webhook` | `App\Http\Controllers\StorefrontController@connectWebhook` |
| `GET|HEAD` | `/storefront/integrations/webhook` | `integrations.webhook-settings.show` | `App\Http\Controllers\Integrations\WebhookSettingsController@show` |
| `PUT` | `/storefront/integrations/webhook` | `integrations.webhook-settings.update` | `App\Http\Controllers\Integrations\WebhookSettingsController@save` |
| `POST` | `/storefront/integrations/webhook/disable` | `integrations.webhook-settings.disable` | `App\Http\Controllers\Integrations\WebhookSettingsController@disable` |
| `POST` | `/storefront/integrations/webhook/enable` | `integrations.webhook-settings.enable` | `App\Http\Controllers\Integrations\WebhookSettingsController@enable` |
| `POST` | `/storefront/integrations/webhook/secret` | `integrations.webhook-settings.secret` | `App\Http\Controllers\Integrations\WebhookSettingsController@rotateSecret` |
| `POST` | `/storefront/integrations/webhook/test` | `integrations.webhook-settings.test` | `App\Http\Controllers\Integrations\WebhookSettingsController@test` |

## সম্পূর্ণ রাউট তালিকা (626টি)

| Method | URI | Name | Middleware | RouteRegistry Entry | Action |
|---|---|---|---|---|---|
| `GET|HEAD` | `//` | `landing` | `web` | `'public'` | `Closure` |
| `GET|HEAD|POST|PUT|PATCH|DELETE|OPTIONS|QUERY` | `/account` | `account.redirect` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'account', null, 'view'` | `Illuminate\Routing\RedirectController` |
| `GET|HEAD` | `/account/status` | `account.status` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'account', null, 'view'` | `AccountStatusController@index` |
| `GET|HEAD` | `/admin` | `platform.dashboard` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'view'` | `PlatformController@dashboard` |
| `GET|HEAD` | `/admin/ai-integration` | `platform.aiIntegration` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', 'settings', 'view'` | `PlatformSettingsController@aiIntegrationPage` |
| `GET|HEAD` | `/admin/audit-log` | `platform.auditLog` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'view'` | `PlatformController@auditLog` |
| `GET|HEAD` | `/admin/call-center` | `platform.callCenter.overview` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'view'` | `CallCenterAdminController@overview` |
| `GET|HEAD` | `/admin/call-center/activity-log` | `platform.callCenter.audit` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'view'` | `CallCenterAdminController@audit` |
| `GET|HEAD` | `/admin/call-center/approvals` | `platform.callCenter.approvals` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'view'` | `CallCenterAdminController@approvals` |
| `POST` | `/admin/call-center/approvals/{payment}/approve` | `platform.callCenter.approve` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `CallCenterAdminController@approve` |
| `POST` | `/admin/call-center/approvals/{payment}/reject` | `platform.callCenter.reject` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `CallCenterAdminController@reject` |
| `GET|HEAD` | `/admin/call-center/contact-leads` | `platform.callCenter.leads` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'view'` | `CallCenterAdminController@leads` |
| `PUT` | `/admin/call-center/contact-leads/{lead}/note` | `platform.callCenter.leads.note` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `CallCenterAdminController@leadNote` |
| `POST` | `/admin/call-center/contact-leads/{lead}/status` | `platform.callCenter.leads.status` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `CallCenterAdminController@leadStatus` |
| `GET|HEAD` | `/admin/call-center/number-stock` | `platform.callCenter.numbers` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'view'` | `CallCenterAdminController@numbers` |
| `POST` | `/admin/call-center/number-stock` | `platform.callCenter.numbers.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `CallCenterAdminController@storeNumber` |
| `DELETE` | `/admin/call-center/number-stock/{number}` | `platform.callCenter.numbers.destroy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'delete'` | `CallCenterAdminController@destroyNumber` |
| `PUT` | `/admin/call-center/number-stock/{number}` | `platform.callCenter.numbers.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `CallCenterAdminController@updateNumber` |
| `GET|HEAD` | `/admin/call-center/packages-pricing` | `platform.callCenter.pricing` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'view'` | `CallCenterAdminController@pricing` |
| `PUT` | `/admin/call-center/packages-pricing/packages/{package}` | `platform.callCenter.packages.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `CallCenterAdminController@updatePackage` |
| `PUT` | `/admin/call-center/packages-pricing/packs/{pack}` | `platform.callCenter.packs.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `CallCenterAdminController@updatePack` |
| `PUT` | `/admin/call-center/packages-pricing/settings` | `platform.callCenter.settings.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `CallCenterAdminController@updateSettings` |
| `GET|HEAD` | `/admin/call-center/sellers` | `platform.callCenter.sellers` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'view'` | `CallCenterAdminController@sellers` |
| `POST` | `/admin/call-center/sellers/{business}/activate` | `platform.callCenter.activate` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `CallCenterAdminController@activate` |
| `POST` | `/admin/call-center/sellers/{business}/adjust-minutes` | `platform.callCenter.adjustMinutes` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `CallCenterAdminController@adjustMinutes` |
| `POST` | `/admin/call-center/sellers/{business}/change-package` | `platform.callCenter.changePackage` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `CallCenterAdminController@changePackage` |
| `POST` | `/admin/call-center/sellers/{business}/fee-due` | `platform.callCenter.feeDue` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `CallCenterAdminController@feeDue` |
| `POST` | `/admin/call-center/sellers/{business}/fee-paid` | `platform.callCenter.feePaid` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `CallCenterAdminController@feePaid` |
| `POST` | `/admin/call-center/sellers/{business}/release-number` | `platform.callCenter.releaseNumber` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `CallCenterAdminController@releaseNumber` |
| `POST` | `/admin/call-center/sellers/{business}/suspend` | `platform.callCenter.suspend` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `CallCenterAdminController@suspend` |
| `GET|HEAD` | `/admin/call-center/usage-reports` | `platform.callCenter.usage` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'view'` | `CallCenterAdminController@usage` |
| `GET|HEAD` | `/admin/claims` | `platform.claims` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'view'` | `PlatformController@claims` |
| `POST` | `/admin/claims/{claim}/approve` | `platform.claims.approve` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `PlatformController@approveClaim` |
| `POST` | `/admin/claims/{claim}/reject` | `platform.claims.reject` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `PlatformController@rejectClaim` |
| `GET|HEAD` | `/admin/login` | `login` | `web, RedirectIfAuthenticated` | `'public'` | `Auth\AuthenticatedSessionController@create` |
| `POST` | `/admin/login` | `login.store` | `web, RedirectIfAuthenticated` | `'public'` | `Auth\AuthenticatedSessionController@store` |
| `GET|HEAD` | `/admin/packages` | `platform.packages` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'view'` | `PlatformController@packages` |
| `GET|HEAD` | `/admin/sellers` | `platform.sellers` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'view'` | `PlatformController@sellers` |
| `GET|HEAD` | `/admin/sellers/{business}` | `platform.seller` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'view'` | `PlatformController@sellerShow` |
| `PATCH` | `/admin/sellers/{business}` | `platform.seller.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `PlatformController@updateSeller` |
| `POST` | `/admin/sellers/{business}/approve` | `platform.seller.approve` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `PlatformController@approveSeller` |
| `POST` | `/admin/sellers/{business}/payments` | `platform.seller.payment` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `PlatformController@storePayment` |
| `POST` | `/admin/sellers/{business}/points` | `platform.seller.points` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `PlatformController@addPoints` |
| `POST` | `/admin/sellers/{business}/refund-first-purchase` | `platform.seller.refund` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `PlatformController@refundFirstPurchase` |
| `POST` | `/admin/sellers/{business}/reject` | `platform.seller.reject` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `PlatformController@rejectSeller` |
| `POST` | `/admin/sellers/{business}/reset-data` | `platform.seller.resetData` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `PlatformController@resetShopData` |
| `POST` | `/admin/sellers/{business}/subscribe` | `platform.seller.subscribe` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `PlatformController@subscribe` |
| `POST` | `/admin/sellers/{business}/tiktok` | `platform.settings.tiktok.seller` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:3` | `'platform', 'settings', 'edit'` | `TikTokChannelController@adminToggle` |
| `POST` | `/admin/sellers/{business}/view` | `platform.viewAs.enter` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `ViewAsController@enter` |
| `POST` | `/admin/sellers/{business}/whatsapp-direct` | `platform.settings.whatsapp.seller` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:3` | `'platform', 'settings', 'edit'` | `WhatsAppSettingsController@adminToggleDirect` |
| `POST` | `/admin/settings/ai-integration` | `platform.settings.aiIntegration` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:3` | `'platform', 'settings', 'edit'` | `PlatformSettingsController@aiIntegration` |
| `POST` | `/admin/settings/ai-integration/force-legacy` | `platform.settings.aiIntegration.forceLegacy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:3` | `'platform', 'settings', 'edit'` | `PlatformSettingsController@aiForceLegacy` |
| `POST` | `/admin/settings/ai-integration/seller/{business}` | `platform.settings.aiIntegration.seller` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:3` | `'platform', 'settings', 'edit'` | `PlatformSettingsController@aiIntegrationSeller` |
| `POST` | `/admin/settings/ai-integration/seller/{business}/controls` | `platform.settings.aiIntegration.sellerControls` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:3` | `'platform', 'settings', 'edit'` | `PlatformSettingsController@aiSellerControls` |
| `POST` | `/admin/settings/ai-integration/seller/{business}/pipeline-mode` | `platform.settings.aiIntegration.pipelineMode` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:3` | `'platform', 'settings', 'edit'` | `PlatformSettingsController@aiPipelineMode` |
| `POST` | `/admin/settings/ai-integration/test` | `platform.settings.aiIntegration.test` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:a` | `'platform', 'settings', 'edit'` | `PlatformSettingsController@aiIntegrationTest` |
| `POST` | `/admin/settings/ai-integration/test-message` | `platform.settings.aiIntegration.testMessage` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:a` | `'platform', 'settings', 'edit'` | `PlatformSettingsController@aiIntegrationTestMessage` |
| `POST` | `/admin/settings/ai-limits` | `platform.settings.aiLimits` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', 'settings', 'edit'` | `PlatformSettingsController@aiLimits` |
| `POST` | `/admin/settings/branding` | `platform.settings.branding` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', 'settings', 'edit'` | `PlatformSettingsController@branding` |
| `POST` | `/admin/settings/call-center-pricing` | `platform.settings.callCenterPricing` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', 'settings', 'edit'` | `PlatformSettingsController@callCenterPricing` |
| `POST` | `/admin/settings/courier-platform` | `platform.settings.courierPlatform` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', 'settings', 'edit'` | `PlatformSettingsController@courierPlatform` |
| `POST` | `/admin/settings/landing` | `platform.settings.landing` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', 'settings', 'edit'` | `PlatformSettingsController@landing` |
| `POST` | `/admin/settings/seller-features-menu` | `platform.settings.sellerFeaturesMenu` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', 'settings', 'edit'` | `SettingsController@updateSellerFeaturesMenu` |
| `POST` | `/admin/settings/sms-otp` | `platform.settings.smsOtp` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', 'settings', 'edit'` | `PlatformSettingsController@smsOtp` |
| `GET|HEAD` | `/admin/settings/whatsapp/usage` | `platform.settings.whatsapp.usage` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:3` | `'platform', 'settings', 'view'` | `WhatsAppSettingsController@adminUsage` |
| `POST` | `/admin/settings/zernio` | `platform.settings.zernio` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:3` | `'platform', 'settings', 'edit'` | `ZernioSettingsController@save` |
| `POST` | `/admin/settings/zernio/mapping` | `platform.settings.zernio.mapping` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:3` | `'platform', 'settings', 'edit'` | `ZernioSettingsController@mapping` |
| `POST` | `/admin/settings/zernio/seller/{business}` | `platform.settings.zernio.seller` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:3` | `'platform', 'settings', 'edit'` | `ZernioSettingsController@toggleSeller` |
| `GET|HEAD` | `/admin/settings/zernio/status` | `platform.settings.zernio.status` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:3` | `'platform', 'settings', 'view'` | `ZernioSettingsController@status` |
| `GET|HEAD` | `/admin/storefronts` | `platform.storefronts` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'view'` | `PlatformStorefrontController@index` |
| `POST` | `/admin/storefronts/reports/{report}/resolve` | `platform.storefronts.reports.resolve` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `PlatformStorefrontController@resolveReport` |
| `POST` | `/admin/storefronts/{storefront}/domain-added` | `platform.storefronts.domainAdded` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `PlatformStorefrontController@markDomainAdded` |
| `POST` | `/admin/storefronts/{storefront}/restore` | `platform.storefronts.restore` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `PlatformStorefrontController@restore` |
| `POST` | `/admin/storefronts/{storefront}/takedown` | `platform.storefronts.takedown` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `PlatformStorefrontController@takedown` |
| `POST` | `/admin/view-as/exit` | `platform.viewAs.exit` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', null, 'edit'` | `ViewAsController@exit` |
| `GET|HEAD` | `/ads` | `ads.index` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'ads', 'view'` | `MetaAdsController@index` |
| `POST` | `/ads/accounts` | `ads.accounts` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:2` | `'shop', 'ads', 'edit'` | `MetaAdsController@accounts` |
| `GET|HEAD` | `/ads/ad-profit` | `ads.profit` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'ads', 'view'` | `MetaAdsController@profit` |
| `POST` | `/ads/auto-sync` | `ads.autoSync` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:3` | `'shop', 'ads', 'view'` | `MetaAdsController@autoSync` |
| `POST` | `/ads/connect` | `ads.connect` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'ads', 'edit'` | `MetaAdsController@connect` |
| `POST` | `/ads/disconnect` | `ads.disconnect` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'ads', 'edit'` | `MetaAdsController@disconnect` |
| `GET|HEAD` | `/ads/google` | `ads.google` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'ads', 'view'` | `Closure` |
| `GET|HEAD` | `/ads/meta` | `ads.meta` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'ads', 'view'` | `MetaAdsController@meta` |
| `POST` | `/ads/options` | `ads.options` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'ads', 'edit'` | `MetaAdsController@options` |
| `POST` | `/ads/platform/{platform}/connect` | `ads.platform.connect` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'ads', 'edit'` | `MetaAdsController@platformConnect` |
| `POST` | `/ads/platform/{platform}/disconnect` | `ads.platform.disconnect` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'ads', 'edit'` | `MetaAdsController@platformDisconnect` |
| `GET|HEAD` | `/ads/record-spend` | `ads.record` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'ads', 'view'` | `MetaAdsController@record` |
| `POST` | `/ads/spend` | `ads.spend.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'ads', 'edit'` | `MetaAdsController@storeSpend` |
| `DELETE` | `/ads/spend/{id}` | `ads.spend.destroy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'ads', 'delete'` | `MetaAdsController@destroySpend` |
| `POST` | `/ads/sync` | `ads.sync` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'ads', 'edit'` | `MetaAdsController@sync` |
| `POST` | `/ads/sync-all` | `ads.syncAll` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'ads', 'edit'` | `MetaAdsController@sync` |
| `POST` | `/ads/test-connection` | `ads.testConnection` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'ads', 'edit'` | `MetaAdsController@testConnection` |
| `GET|HEAD` | `/ads/tiktok` | `ads.tiktok` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'ads', 'view'` | `Closure` |
| `POST` | `/api/external/v1/orders` | `api.external.orders` | `web, ThrottleRequests:external-api` | `'public'` | `ExternalOrderController@store` |
| `GET|HEAD` | `/api/external/v1/orders/{externalRef}` | `api.external.orders.show` | `web, ThrottleRequests:external-api` | `'public'` | `ExternalOrderController@status` |
| `POST` | `/api/external/v1/products` | `api.external.products` | `web, AuthenticateApiKey, ThrottleRequests:external-api` | `'public'` | `Integrations\ExternalProductController@upsert` |
| `POST` | `/api/external/v1/stock/check` | `api.external.stock.check` | `web, AuthenticateApiKey, ThrottleRequests:external-api` | `'public'` | `Integrations\ExternalProductController@stockCheck` |
| `POST` | `/api/meta/data-deletion` | `api.meta.dataDeletion` | `web, ThrottleRequests:webhooks-meta` | `'public'` | `MetaComplianceController@dataDeletion` |
| `POST` | `/api/meta/deauthorize` | `api.meta.deauthorize` | `web, ThrottleRequests:webhooks-meta` | `'public'` | `MetaComplianceController@deauthorize` |
| `POST` | `/api/pbx/authorize` | `api.pbx.authorize` | `web, VerifyPbxSecret, ThrottleRequests:300,1` | `'public'` | `PbxApiController@authorize` |
| `POST` | `/api/pbx/events` | `api.pbx.events` | `web, VerifyPbxSecret, ThrottleRequests:300,1` | `'public'` | `PbxApiController@events` |
| `POST` | `/api/pbx/incoming` | `api.pbx.incoming` | `web, VerifyPbxSecret, ThrottleRequests:300,1` | `'public'` | `PbxApiController@incoming` |
| `POST` | `/api/webhooks/carrybee/dm/{method}` | `api.webhooks.carrybee` | `web` | `'public'` | `WebhookController@carrybee` |
| `POST` | `/api/webhooks/ecourier/dm/{method}` | `api.webhooks.ecourier` | `web` | `'public'` | `WebhookController@ecourier` |
| `GET|HEAD` | `/api/webhooks/meta` | `api.webhooks.meta.verify` | `web, ThrottleRequests:webhooks-meta` | `'public'` | `MetaWebhookController@verify` |
| `POST` | `/api/webhooks/meta` | `api.webhooks.meta` | `web, ThrottleRequests:webhooks-meta` | `'public'` | `MetaWebhookController@receive` |
| `POST` | `/api/webhooks/paperfly/dm/{method}` | `api.webhooks.paperfly` | `web` | `'public'` | `WebhookController@paperfly` |
| `POST` | `/api/webhooks/pathao/dm/{method}` | `api.webhooks.pathao` | `web` | `'public'` | `WebhookController@pathao` |
| `POST` | `/api/webhooks/redx/dm/{method}` | `api.webhooks.redx` | `web` | `'public'` | `WebhookController@redx` |
| `POST` | `/api/webhooks/sms/amarsms` | `api.webhooks.sms.amarsms` | `web, ThrottleRequests:60,1` | `'public'` | `SmsWebhookController@amarsms` |
| `POST` | `/api/webhooks/sms/nishchit` | `api.webhooks.sms.nishchit` | `web` | `'public'` | `SmsWebhookController@nishchit` |
| `POST` | `/api/webhooks/steadfast/dm/{method}` | `api.webhooks.steadfast` | `web` | `'public'` | `WebhookController@steadfast` |
| `GET|HEAD` | `/api/webhooks/whatsapp/{webhookKey}` | `api.webhooks.whatsapp.verify` | `web, ThrottleRequests:600,1` | `-` | `WhatsAppWebhookController@verify` |
| `POST` | `/api/webhooks/whatsapp/{webhookKey}` | `api.webhooks.whatsapp` | `web, ThrottleRequests:600,1` | `-` | `WhatsAppWebhookController@receive` |
| `POST` | `/api/webhooks/woo-auth` | `api.webhooks.woo-auth` | `web` | `'public'` | `Integrations\WooAuthCallbackController@receive` |
| `POST` | `/api/webhooks/woo/{token}/{type}/{event}` | `api.webhooks.woocommerce` | `web` | `'public'` | `Integrations\WooWebhookController@receive` |
| `POST` | `/api/webhooks/zernio` | `api.webhooks.zernio` | `web, ThrottleRequests:webhooks-zernio` | `'public'` | `ZernioWebhookController@receive` |
| `GET|HEAD` | `/billing` | `billing` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'billing', 'view'` | `BillingController@index` |
| `POST` | `/billing/claims` | `billing.claims.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'billing', 'edit'` | `BillingController@storeClaim` |
| `POST` | `/billing/claims/{claim}/submit` | `billing.claims.submit` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'billing', 'edit'` | `BillingController@submitClaim` |
| `GET|HEAD` | `/billing/pay/{claim}` | `billing.pay` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'billing', 'view'` | `BillingController@payPage` |
| `POST` | `/billing/pay/{claim}/complete` | `billing.pay.complete` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'billing', 'edit'` | `BillingController@payComplete` |
| `GET|HEAD|POST|PUT|PATCH|DELETE|OPTIONS|QUERY` | `/call-center/agents` | `callcenter.agents` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, CallCenterSetupGat` | `'shop', 'callcenter', 'view'` | `Illuminate\Routing\RedirectController` |
| `GET|HEAD` | `/call-center/ai-review` | `callcenter.aiReview` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, CallCenterSetupGat` | `'shop', 'callcenter', 'view'` | `CallCenterController@aiReview` |
| `GET|HEAD` | `/call-center/auto` | `callcenter.auto` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, CallCenterSetupGat` | `'shop', 'callcenter', 'view'` | `CallCenterController@auto` |
| `POST` | `/call-center/auto/run` | `callcenter.auto.run` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, CallCenterSetupGat` | `'shop', 'callcenter', 'edit'` | `CallCenterController@runAutoBatch` |
| `POST` | `/call-center/auto/settings` | `callcenter.auto.settings` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, CallCenterSetupGat` | `'shop', 'callcenter', 'edit'` | `CallCenterController@saveAutoSettings` |
| `POST` | `/call-center/auto/start` | `callcenter.auto.start` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'callcenter', 'edit'` | `CallCenterController@autoStart` |
| `POST` | `/call-center/auto/toggle` | `callcenter.auto.toggle` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'callcenter', 'edit'` | `CallCenterController@autoToggle` |
| `POST` | `/call-center/buy-minutes` | `callcenter.buyMinutes` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'callcenter', 'edit'` | `CallCenterController@buyMinutes` |
| `POST` | `/call-center/buy-minutes/{claim}/submit` | `callcenter.buyMinutes.submit` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'callcenter', 'edit'` | `CallCenterController@submitMinutesPayment` |
| `POST` | `/call-center/call/start` | `callcenter.call.start` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'callcenter', 'edit'` | `CallCenterController@startCall` |
| `POST` | `/call-center/call/{id}/hangup` | `callcenter.call.hangup` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'callcenter', 'edit'` | `CallCenterController@hangup` |
| `GET|HEAD` | `/call-center/call/{id}/recording` | `callcenter.recording` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'callcenter', 'view'` | `CallCenterController@recording` |
| `GET|HEAD` | `/call-center/call/{id}/status` | `callcenter.call.status` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'callcenter', 'view'` | `CallCenterController@callStatus` |
| `POST` | `/call-center/connect` | `callcenter.connect` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'callcenter', 'edit'` | `CallCenterController@connect` |
| `GET|HEAD` | `/call-center/dashboard` | `callcenter.dashboard` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, CallCenterSetupGat` | `'shop', 'callcenter', 'view'` | `CallCenterController@dashboard` |
| `GET|HEAD` | `/call-center/history` | `callcenter.history` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, CallCenterSetupGat` | `'shop', 'callcenter', 'view'` | `CallCenterController@history` |
| `GET|HEAD` | `/call-center/incoming` | `callcenter.incoming` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'callcenter', 'view'` | `CallCenterController@incomingLookup` |
| `GET|HEAD` | `/call-center/incoming/pending` | `callcenter.incoming.pending` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'callcenter', 'view'` | `CallCenterController@pendingIncoming` |
| `POST` | `/call-center/log` | `callcenter.log` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'callcenter', 'edit'` | `CallCenterController@log` |
| `GET|HEAD` | `/call-center/missed` | `callcenter.missed` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, CallCenterSetupGat` | `'shop', 'callcenter', 'view'` | `CallCenterController@missed` |
| `POST` | `/call-center/missed/{callback}/result` | `callcenter.missed.result` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, CallCenterSetupGat` | `'shop', 'callcenter', 'edit'` | `CallCenterController@saveMissedResult` |
| `POST` | `/call-center/number/shared` | `callcenter.number.shared` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, CallCenterSetupGat` | `'shop', 'callcenter', 'edit'` | `CallCenterController@useSharedNumber` |
| `GET|HEAD` | `/call-center/orders` | `callcenter.orders` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, CallCenterSetupGat` | `'shop', 'callcenter', 'view'` | `CallCenterController@orders` |
| `POST` | `/call-center/orders/{order}/result` | `callcenter.orders.result` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, CallCenterSetupGat` | `'shop', 'callcenter', 'edit'` | `CallCenterController@saveOrderResult` |
| `POST` | `/call-center/package-contact` | `callcenter.package.contact` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, CallCenterSetupGat` | `'shop', 'callcenter', 'edit'` | `CallCenterController@contactPackage` |
| `POST` | `/call-center/payments` | `callcenter.payments.submit` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, CallCenterSetupGat` | `'shop', 'callcenter', 'edit'` | `CallCenterController@submitPayment` |
| `GET|HEAD` | `/call-center/phone-config` | `callcenter.phoneConfig` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'callcenter', 'view'` | `CallCenterController@phoneConfig` |
| `GET|HEAD` | `/call-center/recent` | `callcenter.recent` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'callcenter', 'view'` | `CallCenterController@recentCalls` |
| `GET|HEAD` | `/call-center/report` | `callcenter.report` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, CallCenterSetupGat` | `'shop', 'callcenter', 'view'` | `CallCenterController@report` |
| `POST` | `/call-center/report/scoring-rules` | `callcenter.report.scoringRules` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, CallCenterSetupGat` | `'shop', 'callcenter', 'edit'` | `CallCenterController@saveScoringRules` |
| `POST` | `/call-center/request-number` | `callcenter.requestNumber` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, CallCenterSetupGat` | `'shop', 'callcenter', 'edit'` | `CallCenterController@requestNumber` |
| `POST` | `/call-center/reviews` | `callcenter.reviews.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, CallCenterSetupGat` | `'shop', 'callcenter', 'edit'` | `CallCenterController@saveReview` |
| `POST` | `/call-center/rules` | `callcenter.rules` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'callcenter', 'edit'` | `CallCenterController@saveRules` |
| `POST` | `/call-center/session/start` | `callcenter.session.start` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, CallCenterSetupGat` | `'shop', 'callcenter', 'edit'` | `CallCenterController@startSessionCall` |
| `POST` | `/call-center/session/{id}/answered` | `callcenter.session.answered` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, CallCenterSetupGat` | `'shop', 'callcenter', 'edit'` | `CallCenterController@markSessionAnswered` |
| `POST` | `/call-center/session/{id}/hangup` | `callcenter.session.hangup` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, CallCenterSetupGat` | `'shop', 'callcenter', 'edit'` | `CallCenterController@endSessionCall` |
| `POST` | `/call-center/settings/late-minutes` | `callcenter.settings.late` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, CallCenterSetupGat` | `'shop', 'callcenter', 'edit'` | `CallCenterController@saveLateMinutes` |
| `GET|HEAD` | `/call-center/setup` | `callcenter.setup` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, CallCenterSetupGat` | `'shop', 'callcenter', 'view'` | `CallCenterController@setup` |
| `POST` | `/call-center/setup` | `callcenter.setup.save` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, CallCenterSetupGat` | `'shop', 'callcenter', 'edit'` | `CallCenterController@saveSetup` |
| `POST` | `/call-center/staff` | `callcenter.staff.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, CallCenterSetupGat` | `'shop', 'callcenter', 'edit'` | `CallCenterController@addStaff` |
| `DELETE` | `/call-center/staff/{staff}` | `callcenter.staff.destroy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, CallCenterSetupGat` | `'shop', 'callcenter', 'delete'` | `CallCenterController@removeStaff` |
| `GET|HEAD` | `/call-center/team` | `callcenter.team` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, CallCenterSetupGat` | `'shop', 'callcenter', 'view'` | `CallCenterController@team` |
| `POST` | `/call-center/test-call` | `callcenter.testCall` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, CallCenterSetupGat` | `'shop', 'callcenter', 'edit'` | `CallCenterController@testCall` |
| `POST` | `/comments/{comment}/tiktok-moderate` | `comments.tiktok.moderate` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:3` | `'shop', 'messages', 'edit'` | `TikTokChannelController@moderateComment` |
| `GET|HEAD` | `/confirm-password` | `password.confirm` | `web, Authenticate` | `'account', null, 'view'` | `Auth\ConfirmablePasswordController@show` |
| `POST` | `/confirm-password` | `password.confirm.store` | `web, Authenticate` | `'account', null, 'edit'` | `Auth\ConfirmablePasswordController@store` |
| `GET|HEAD` | `/customers` | `customers.index` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'customers', 'view'` | `CustomersController@index` |
| `POST` | `/customers` | `customers.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'customers', 'edit'` | `CustomersController@store` |
| `GET|HEAD` | `/customers/sample-csv` | `customers.sample` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'customers', 'export'` | `CustomersController@sampleCsv` |
| `GET|HEAD` | `/customers/upload` | `customers.upload` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'customers', 'view'` | `CustomersController@upload` |
| `POST` | `/customers/upload` | `customers.upload.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'customers', 'edit'` | `CustomersController@uploadStore` |
| `DELETE` | `/customers/{customer}` | `customers.destroy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'customers', 'delete'` | `CustomersController@destroy` |
| `GET|HEAD` | `/customers/{customer}` | `customers.show` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'customers', 'view'` | `CustomersController@show` |
| `PATCH` | `/customers/{customer}` | `customers.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'customers', 'edit'` | `CustomersController@update` |
| `POST` | `/customers/{customer}/blacklist` | `customers.blacklist` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'customers', 'edit'` | `CustomersController@toggleBlacklist` |
| `GET|HEAD` | `/dashboard` | `dashboard` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'dashboard', 'view'` | `DashboardController@index` |
| `GET|HEAD` | `/dashboard/earnings` | `dashboard.earnings` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'dashboard', 'view'` | `DashboardController@earnings` |
| `POST` | `/delivery/allocations/{allocation}/dispute` | `delivery.allocations.dispute` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'delivery', 'edit'` | `CourierLedgerController@markDisputed` |
| `GET|HEAD` | `/delivery/entries/export` | `delivery.entries.export` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'delivery', 'export'` | `DeliveryController@entriesExport` |
| `GET|HEAD` | `/delivery/invoice` | `delivery.invoice` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'delivery', 'view'` | `CourierLedgerController@workbench` |
| `POST` | `/delivery/invoice/confirm` | `delivery.invoice.confirm` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'delivery', 'edit'` | `CourierLedgerController@uploadConfirm` |
| `POST` | `/delivery/invoice/preview` | `delivery.invoice.preview` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'delivery', 'edit'` | `CourierLedgerController@uploadPreview` |
| `GET|HEAD` | `/delivery/ledger` | `delivery.ledger` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'delivery', 'view'` | `CourierLedgerController@ledger` |
| `GET|HEAD` | `/delivery/parcels` | `delivery.parcels` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'delivery', 'view'` | `DeliveryController@parcels` |
| `PATCH` | `/delivery/parcels/{order}` | `delivery.parcel.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'delivery', 'edit'` | `DeliveryController@updateParcel` |
| `POST` | `/delivery/payments` | `delivery.payments.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'delivery', 'edit'` | `CourierLedgerController@storePayment` |
| `POST` | `/delivery/payments/propose` | `delivery.payments.propose` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'delivery', 'edit'` | `CourierLedgerController@proposePayment` |
| `POST` | `/delivery/pull` | `delivery.pull` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'delivery', 'edit'` | `CourierLedgerController@pull` |
| `GET|HEAD` | `/delivery/ready` | `delivery.ready` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'delivery', 'view'` | `DeliveryController@ready` |
| `GET|HEAD` | `/delivery/scan` | `delivery.scan` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'delivery', 'view'` | `DeliveryController@scanPage` |
| `POST` | `/delivery/scan` | `delivery.scan.apply` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'delivery', 'edit'` | `DeliveryController@scan` |
| `POST` | `/delivery/send` | `delivery.send` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'delivery', 'edit'` | `DeliveryController@send` |
| `POST` | `/delivery/send-bulk` | `delivery.sendBulk` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'delivery', 'edit'` | `DeliveryController@sendBulk` |
| `POST` | `/delivery/{order}/cancel-booking` | `delivery.cancelBooking` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'delivery', 'edit'` | `DeliveryController@cancelBooking` |
| `POST` | `/delivery/{order}/change-courier` | `delivery.changeCourier` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'delivery', 'edit'` | `DeliveryController@changeCourier` |
| `POST` | `/delivery/{order}/force-check` | `delivery.forceCheck` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'delivery', 'edit'` | `DeliveryController@forceCheck` |
| `POST` | `/delivery/{order}/retry` | `delivery.retry` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'delivery', 'edit'` | `DeliveryController@retry` |
| `POST` | `/delivery/{order}/send` | `delivery.sendOne` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'delivery', 'edit'` | `DeliveryController@sendOne` |
| `GET|HEAD` | `/dev-login/{role}` | `dev-login` | `web` | `'public'` | `Closure` |
| `POST` | `/email/verification-notification` | `verification.send` | `web, Authenticate, ThrottleRequests:6,1` | `'account', null, 'edit'` | `Auth\EmailVerificationNotificationController@store` |
| `GET|HEAD` | `/finance` | `finance.dashboard` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'finance', 'view'` | `FinanceController@dashboard` |
| `GET|HEAD` | `/finance/accounts` | `finance.accounts` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'finance', 'view'` | `FinanceController@accounts` |
| `POST` | `/finance/accounts` | `finance.accounts.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'finance', 'edit'` | `FinanceController@storeAccount` |
| `PATCH` | `/finance/accounts/{account}` | `finance.accounts.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'finance', 'edit'` | `FinanceController@updateAccount` |
| `GET|HEAD` | `/finance/cash-flow` | `finance.cashflow` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'finance', 'view'` | `FinanceController@cashflow` |
| `POST` | `/finance/categories` | `finance.categories.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'finance', 'edit'` | `FinanceController@storeCategory` |
| `DELETE` | `/finance/categories/{category}` | `finance.categories.delete` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'finance', 'delete'` | `FinanceController@deleteCategory` |
| `PATCH` | `/finance/categories/{category}` | `finance.categories.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'finance', 'edit'` | `FinanceController@updateCategory` |
| `POST` | `/finance/close-month` | `finance.closeMonth` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'finance', 'edit'` | `FinanceController@closeMonth` |
| `POST` | `/finance/daily-close` | `finance.dailyClose` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'finance', 'edit'` | `FinanceController@dailyClose` |
| `GET|HEAD` | `/finance/income-expense` | `finance.ie` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'finance', 'view'` | `FinanceController@incomeExpense` |
| `GET|HEAD` | `/finance/income-expense/export` | `finance.ie.export` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'finance', 'export'` | `FinanceController@exportCsv` |
| `POST` | `/finance/payout-task` | `finance.payoutTask` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'finance', 'edit'` | `FinanceController@raisePayoutTask` |
| `POST` | `/finance/transactions` | `finance.transactions.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'finance', 'edit'` | `FinanceController@storeTransaction` |
| `PATCH` | `/finance/transactions/{transaction}` | `finance.transactions.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'finance', 'edit'` | `FinanceController@updateTransaction` |
| `POST` | `/finance/transactions/{transaction}/void` | `finance.transactions.void` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'finance', 'edit'` | `FinanceController@voidTransaction` |
| `GET|HEAD` | `/forgot-password` | `password.request` | `web, RedirectIfAuthenticated` | `'public'` | `Auth\PasswordResetLinkController@create` |
| `POST` | `/forgot-password` | `password.email` | `web, RedirectIfAuthenticated` | `'public'` | `Auth\PasswordResetLinkController@store` |
| `GET|HEAD` | `/help/facebook-setup` | `help.facebook.setup` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'view'` | `ChannelSetupGuideController@facebook` |
| `GET|HEAD` | `/help/tiktok-setup` | `help.tiktok.setup` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'view'` | `ChannelSetupGuideController@tiktok` |
| `GET|HEAD` | `/help/whatsapp-setup` | `help.whatsapp.setup` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'view'` | `ChannelSetupGuideController@whatsapp` |
| `GET|HEAD` | `/hrm` | `hrm.dashboard` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'hrm', 'view'` | `HrmController@dashboard` |
| `GET|HEAD` | `/hrm/attendance` | `hrm.attendance` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'hrm', 'view', ['selfService'` | `HrmController@attendance` |
| `POST` | `/hrm/attendance/break` | `hrm.break` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'hrm', 'edit', ['selfService'` | `HrmController@breakToggle` |
| `POST` | `/hrm/attendance/check-in` | `hrm.checkin` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'hrm', 'edit', ['selfService'` | `HrmController@checkIn` |
| `POST` | `/hrm/attendance/check-out` | `hrm.checkout` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'hrm', 'edit', ['selfService'` | `HrmController@checkOut` |
| `GET|HEAD` | `/hrm/attendance/export` | `hrm.attendance.export` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'hrm', 'export'` | `HrmController@exportReport` |
| `GET|HEAD` | `/hrm/departments` | `hrm.departments` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'hrm', 'view'` | `HrmController@departments` |
| `POST` | `/hrm/departments` | `hrm.departments.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'hrm', 'edit'` | `HrmController@storeDepartment` |
| `DELETE` | `/hrm/departments/{department}` | `hrm.departments.destroy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'hrm', 'delete'` | `HrmController@destroyDepartment` |
| `PATCH` | `/hrm/departments/{department}` | `hrm.departments.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'hrm', 'edit'` | `HrmController@updateDepartment` |
| `POST` | `/hrm/holidays` | `hrm.holidays.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'hrm', 'edit'` | `HrmController@storeHoliday` |
| `DELETE` | `/hrm/holidays/{holiday}` | `hrm.holidays.destroy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'hrm', 'delete'` | `HrmController@destroyHoliday` |
| `POST` | `/hrm/leaves` | `hrm.leaves.apply` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'hrm', 'edit', ['selfService'` | `HrmController@applyLeave` |
| `POST` | `/hrm/leaves/{leave}/decide` | `hrm.leaves.decide` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'hrm', 'edit'` | `HrmController@decideLeave` |
| `GET|HEAD` | `/hrm/payroll` | `hrm.payroll` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'hrm', 'view'` | `PayrollController@index` |
| `POST` | `/hrm/payroll/build` | `hrm.payroll.build` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'hrm', 'edit'` | `PayrollController@build` |
| `PATCH` | `/hrm/payroll/items/{item}` | `hrm.payroll.items.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'hrm', 'edit'` | `PayrollController@updateItem` |
| `POST` | `/hrm/payroll/{run}/pay` | `hrm.payroll.pay` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'hrm', 'edit'` | `PayrollController@pay` |
| `GET|HEAD` | `/hrm/settings` | `hrm.settings` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'hrm', 'view'` | `HrmController@settings` |
| `POST` | `/hrm/settings` | `hrm.settings.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'hrm', 'edit'` | `HrmController@updateSettings` |
| `POST` | `/hrm/shifts` | `hrm.shifts.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'hrm', 'edit'` | `HrmController@storeShift` |
| `DELETE` | `/hrm/shifts/{shift}` | `hrm.shifts.destroy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'hrm', 'delete'` | `HrmController@destroyShift` |
| `PATCH` | `/hrm/shifts/{shift}` | `hrm.shifts.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'hrm', 'edit'` | `HrmController@updateShift` |
| `POST` | `/hrm/shifts/{shift}/assign` | `hrm.shifts.assign` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'hrm', 'edit'` | `HrmController@assignShift` |
| `POST` | `/hrm/sops` | `hrm.sops.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'hrm', 'edit'` | `HrmController@storeSop` |
| `DELETE` | `/hrm/sops/{sop}` | `hrm.sops.destroy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'hrm', 'delete'` | `HrmController@destroySop` |
| `PATCH` | `/hrm/sops/{sop}` | `hrm.sops.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'hrm', 'edit'` | `HrmController@updateSop` |
| `GET|HEAD` | `/images/courier/{courier}.webp` | `courier.logo` | `web` | `'public'` | `DeliveryController@courierLogo` |
| `GET|HEAD|POST|PUT|PATCH|DELETE|OPTIONS|QUERY` | `/inventory` | `inventory.redirect` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'view'` | `Illuminate\Routing\RedirectController` |
| `GET|HEAD` | `/inventory/branches` | `inventory.branches` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'view'` | `InventoryOpsController@branches` |
| `POST` | `/inventory/branches` | `inventory.branches.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'edit'` | `InventoryOpsController@storeBranch` |
| `POST` | `/inventory/branches/toggle-stock` | `inventory.branches.toggleStock` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'edit'` | `InventoryOpsController@toggleBranchStock` |
| `DELETE` | `/inventory/branches/{branch}` | `inventory.branches.destroy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'delete'` | `InventoryOpsController@destroyBranch` |
| `PATCH` | `/inventory/branches/{branch}` | `inventory.branches.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'edit'` | `InventoryOpsController@updateBranch` |
| `POST` | `/inventory/brands` | `inventory.brands.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'edit'` | `InventoryController@storeBrand` |
| `DELETE` | `/inventory/brands/{brand}` | `inventory.brands.destroy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'delete'` | `InventoryController@destroyBrand` |
| `POST` | `/inventory/categories` | `inventory.categories.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'edit'` | `InventoryController@storeCategory` |
| `DELETE` | `/inventory/categories/{category}` | `inventory.categories.destroy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'delete'` | `InventoryController@destroyCategory` |
| `GET|HEAD` | `/inventory/dashboard` | `inventory.dashboard` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'view'` | `InventoryController@dashboard` |
| `GET|HEAD` | `/inventory/ledger` | `inventory.ledger` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'view'` | `InventoryOpsController@ledger` |
| `GET|HEAD` | `/inventory/products` | `inventory.products` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'view'` | `InventoryController@products` |
| `POST` | `/inventory/products` | `inventory.products.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'edit'` | `InventoryController@storeProduct` |
| `GET|HEAD` | `/inventory/products/create` | `inventory.products.create` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'edit'` | `InventoryController@createProduct` |
| `GET|HEAD` | `/inventory/products/export` | `inventory.products.export` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'export'` | `InventoryController@exportProducts` |
| `POST` | `/inventory/products/import` | `inventory.products.import` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'edit'` | `InventoryController@importProducts` |
| `GET|HEAD` | `/inventory/products/template` | `inventory.products.template` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'export'` | `InventoryController@templateProducts` |
| `DELETE` | `/inventory/products/{product}` | `inventory.products.destroy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'delete'` | `InventoryController@destroyProduct` |
| `PATCH` | `/inventory/products/{product}` | `inventory.products.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'edit'` | `InventoryController@updateProduct` |
| `POST` | `/inventory/products/{product}/adjust` | `inventory.products.adjust` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'edit'` | `InventoryController@adjustStock` |
| `POST` | `/inventory/products/{product}/copy` | `inventory.products.copy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'edit'` | `InventoryController@copyProduct` |
| `GET|HEAD` | `/inventory/products/{product}/purchase-history` | `inventory.products.purchase-history` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'view'` | `PurchaseController@productHistory` |
| `POST` | `/inventory/products/{product}/toggle` | `inventory.products.toggle` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'edit'` | `InventoryController@toggleProduct` |
| `POST` | `/inventory/products/{product}/variants` | `inventory.variants.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'edit'` | `InventoryController@storeVariant` |
| `POST` | `/inventory/reconcile` | `inventory.reconcile` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'edit'` | `InventoryOpsController@reconcile` |
| `POST` | `/inventory/transfers` | `inventory.transfers.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'edit'` | `InventoryOpsController@storeTransfer` |
| `PATCH` | `/inventory/transfers/{transfer}` | `inventory.transfers.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'edit'` | `InventoryOpsController@updateTransfer` |
| `DELETE` | `/inventory/variants/{variant}` | `inventory.variants.destroy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'delete'` | `InventoryController@destroyVariant` |
| `PATCH` | `/inventory/variants/{variant}` | `inventory.variants.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'edit'` | `InventoryController@updateVariant` |
| `GET|HEAD` | `/inventory/warranty` | `inventory.warranty` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'view'` | `InventoryOpsController@warranty` |
| `POST` | `/inventory/warranty` | `inventory.warranty.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'edit'` | `InventoryOpsController@storeClaim` |
| `POST` | `/inventory/warranty-settings` | `inventory.warranty.settings` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'edit'` | `InventoryOpsController@saveWarrantySettings` |
| `PATCH` | `/inventory/warranty/{claim}` | `inventory.warranty.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'inventory', 'edit'` | `InventoryOpsController@updateClaim` |
| `POST` | `/locale/{locale}` | `locale.switch` | `web` | `'public'` | `LocaleController@switch` |
| `GET|HEAD|POST|PUT|PATCH|DELETE|OPTIONS|QUERY` | `/login` | `login.redirect` | `web` | `'public'` | `Illuminate\Routing\RedirectController` |
| `POST` | `/logout` | `logout` | `web, Authenticate` | `'account', null, 'edit'` | `Auth\AuthenticatedSessionController@destroy` |
| `GET|HEAD` | `/marketing` | `marketing.automation` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'marketing', 'view'` | `MarketingController@automation` |
| `POST` | `/marketing/flows/{key}` | `marketing.flows.save` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'marketing', 'edit'` | `MarketingController@saveFlow` |
| `GET|HEAD` | `/marketing/growth` | `marketing.growth` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'marketing', 'view'` | `GrowthController@index` |
| `GET|HEAD` | `/marketing/growth/conversations/{conversation}/why` | `marketing.growth.why` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'marketing', 'view'` | `GrowthController@why` |
| `GET|HEAD` | `/marketing/growth/summary` | `marketing.growth.summary` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'marketing', 'view'` | `GrowthController@summary` |
| `GET|HEAD` | `/marketing/growth/tasks` | `marketing.growth.tasks` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'marketing', 'view'` | `GrowthController@tasks` |
| `POST` | `/marketing/growth/tasks/{task}/calls` | `marketing.growth.tasks.calls` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'marketing', 'edit'` | `GrowthController@taskCalls` |
| `GET|HEAD` | `/marketing/growth/tasks/{task}/customers` | `marketing.growth.tasks.customers` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'marketing', 'view'` | `GrowthController@taskCustomers` |
| `POST` | `/marketing/growth/tasks/{task}/drafts` | `marketing.growth.tasks.drafts` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'marketing', 'edit'` | `GrowthController@taskDrafts` |
| `POST` | `/marketing/growth/tasks/{task}/status` | `marketing.growth.tasks.status` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'marketing', 'edit'` | `GrowthController@taskStatus` |
| `GET|HEAD` | `/marketing/report` | `marketing.report` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'marketing', 'view'` | `MarketingController@report` |
| `POST` | `/marketing/report/window` | `marketing.report.window` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'marketing', 'edit'` | `MarketingController@saveWindow` |
| `GET|HEAD` | `/marketing/sms` | `marketing.sms` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'marketing', 'view'` | `MarketingController@sms` |
| `POST` | `/marketing/sms/send` | `marketing.sms.send` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'marketing', 'edit'` | `MarketingController@sendCampaign` |
| `POST` | `/marketing/templates` | `marketing.templates.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'marketing', 'edit'` | `MarketingController@storeTemplate` |
| `DELETE` | `/marketing/templates/{template}` | `marketing.templates.delete` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'marketing', 'delete'` | `MarketingController@deleteTemplate` |
| `PATCH` | `/marketing/templates/{template}` | `marketing.templates.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'marketing', 'edit'` | `MarketingController@updateTemplate` |
| `GET|HEAD|POST|PUT|PATCH|DELETE|OPTIONS|QUERY` | `/messages` | `messages.redirect` | `web` | `'public'` | `Illuminate\Routing\RedirectController` |
| `GET|HEAD` | `/messages/activity` | `messages.activity` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'messages', 'view'` | `MessagesController@activity` |
| `POST` | `/messages/activity/{activity}/correct` | `messages.activity.correct` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:a` | `'shop', 'messages', 'edit'` | `MessagesController@correctActivity` |
| `POST` | `/messages/comment-replies/{reply}/approve` | `messages.commentReplies.approve` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'messages', 'edit'` | `CommentsController@approveReply` |
| `POST` | `/messages/comment-replies/{reply}/reject` | `messages.commentReplies.reject` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'messages', 'edit'` | `CommentsController@rejectReply` |
| `GET|HEAD` | `/messages/comments` | `messages.comments` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'messages', 'view'` | `CommentsController@index` |
| `DELETE` | `/messages/comments/{comment}` | `messages.comments.destroy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'messages', 'delete'` | `CommentsController@destroy` |
| `POST` | `/messages/comments/{comment}/ai-draft` | `messages.comments.aiDraft` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:a` | `'shop', 'messages', 'edit'` | `CommentsController@aiDraft` |
| `POST` | `/messages/comments/{comment}/done` | `messages.comments.done` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'messages', 'edit'` | `CommentsController@done` |
| `POST` | `/messages/comments/{comment}/hide` | `messages.comments.hide` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'messages', 'edit'` | `CommentsController@hide` |
| `POST` | `/messages/comments/{comment}/like` | `messages.comments.like` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'messages', 'edit'` | `CommentsController@like` |
| `POST` | `/messages/comments/{comment}/private-reply` | `messages.comments.private` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'messages', 'edit'` | `CommentsController@privateReply` |
| `POST` | `/messages/comments/{comment}/reply` | `messages.comments.reply` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'messages', 'edit'` | `CommentsController@reply` |
| `POST` | `/messages/conversations/{conversation}/ai-mode` | `messages.conversations.aiMode` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'messages', 'edit'` | `MessagesController@updateAiMode` |
| `POST` | `/messages/conversations/{conversation}/assign` | `messages.conversations.assign` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'messages', 'edit'` | `MessagesController@assignStaff` |
| `POST` | `/messages/conversations/{conversation}/block` | `messages.conversations.block` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'messages', 'edit'` | `MessagesController@toggleBlock` |
| `POST` | `/messages/conversations/{conversation}/delete-contact-data` | `messages.conversations.deleteContact` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:1` | `'shop', 'messages', 'delete'` | `MessagesController@deleteContactData` |
| `POST` | `/messages/conversations/{conversation}/note` | `messages.conversations.note` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'messages', 'edit'` | `MessagesController@saveNote` |
| `POST` | `/messages/conversations/{conversation}/product` | `messages.conversations.product` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'messages', 'edit'` | `MessagesController@setProduct` |
| `POST` | `/messages/conversations/{conversation}/read` | `messages.conversations.read` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'messages', 'view'` | `MessagesController@markRead` |
| `POST` | `/messages/conversations/{conversation}/reply` | `messages.reply` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'messages', 'edit'` | `MessagesController@reply` |
| `POST` | `/messages/conversations/{conversation}/send-product` | `messages.conversations.sendProduct` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:3` | `'shop', 'messages', 'edit'` | `MessagesController@sendProduct` |
| `POST` | `/messages/conversations/{conversation}/summary` | `messages.conversations.summary` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'messages', 'edit'` | `MessagesController@updateSummary` |
| `POST` | `/messages/conversations/{conversation}/summary/regenerate` | `messages.conversations.summaryRegenerate` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:1` | `'shop', 'messages', 'edit'` | `MessagesController@regenerateSummary` |
| `POST` | `/messages/conversations/{conversation}/toggle-ai` | `messages.toggleAi` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'messages', 'edit'` | `MessagesController@toggleAi` |
| `POST` | `/messages/drafts/{message}/approve` | `messages.drafts.approve` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'messages', 'edit'` | `MessagesController@approveDraft` |
| `POST` | `/messages/drafts/{message}/reject` | `messages.drafts.reject` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'messages', 'edit'` | `MessagesController@rejectDraft` |
| `GET|HEAD` | `/messages/handoffs` | `messages.handoffs` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'messages', 'view'` | `MessagesController@handoffs` |
| `POST` | `/messages/handoffs/{handoff}/claim` | `messages.handoffs.claim` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'messages', 'edit'` | `MessagesController@claimHandoff` |
| `POST` | `/messages/handoffs/{handoff}/resolve` | `messages.handoffs.resolve` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'messages', 'edit'` | `MessagesController@resolveHandoff` |
| `GET|HEAD` | `/messages/inbox` | `messages.inbox` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'messages', 'view'` | `MessagesController@inbox` |
| `GET|HEAD` | `/messages/inbox/poll` | `messages.inbox.poll` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:1` | `'shop', 'messages', 'view'` | `MessagesController@poll` |
| `POST` | `/messages/panic` | `messages.panic` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', 'messages', 'edit'` | `MessagesController@panic` |
| `GET|HEAD` | `/messages/products/search` | `messages.products.search` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:6` | `'shop', 'messages', 'view'` | `MessagesController@searchProducts` |
| `GET|HEAD` | `/meta/data-deletion/{code}` | `meta.dataDeletion.status` | `web, ThrottleRequests:60,1` | `'public'` | `MetaComplianceController@status` |
| `GET|HEAD` | `/module/{slug}` | `module` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'account', null, 'view'` | `Closure` |
| `POST` | `/notifications/read-all` | `notifications.readAll` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'account', null, 'edit'` | `NotificationController@markAllRead` |
| `POST` | `/notifications/{notification}/read` | `notifications.read` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'account', null, 'edit'` | `NotificationController@markRead` |
| `POST` | `/order` | `sf.order` | `web` | `'public'` | `StorefrontPublicController@order` |
| `GET|HEAD` | `/order-success/{invoice}` | `sf.success` | `web` | `'public'` | `StorefrontPublicController@success` |
| `GET|HEAD` | `/orders` | `orders.index` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'view'` | `OrderController@index` |
| `POST` | `/orders` | `orders.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'edit'` | `OrderController@store` |
| `GET|HEAD` | `/orders/autocall` | `orders.autocall` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'callcenter', 'view'` | `OrderToolsController@autocall` |
| `POST` | `/orders/autocall/log` | `orders.autocall.log` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'callcenter', 'edit'` | `OrderToolsController@autocallLog` |
| `GET|HEAD` | `/orders/autopick` | `orders.autopick` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'view'` | `OrderToolsController@autopick` |
| `POST` | `/orders/autopick/toggle` | `orders.autopick.toggle` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'edit'` | `OrderToolsController@autopickToggle` |
| `GET|HEAD` | `/orders/autopick/{status}/next` | `orders.autopick.next` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'view'` | `OrderToolsController@autopickNext` |
| `GET|HEAD` | `/orders/block-list` | `orders.blocklist` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'view'` | `OrderToolsController@blocklist` |
| `POST` | `/orders/block-list` | `orders.blocklist.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'edit'` | `OrderToolsController@blockStore` |
| `POST` | `/orders/block-list/cleanup` | `orders.blocklist.cleanup` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'edit'` | `OrderToolsController@blockCleanup` |
| `DELETE` | `/orders/block-list/{block}` | `orders.blocklist.destroy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'delete'` | `OrderToolsController@blockDestroy` |
| `POST` | `/orders/bulk-status` | `orders.bulkStatus` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'edit'` | `OrderController@bulkStatus` |
| `GET|HEAD` | `/orders/create` | `orders.create` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'edit'` | `OrderController@create` |
| `GET|HEAD` | `/orders/dashboard` | `orders.dashboard` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'view'` | `OrderToolsController@dashboard` |
| `GET|HEAD` | `/orders/dashboard/export` | `orders.dashboard.export` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'export'` | `OrderToolsController@dashboardExport` |
| `GET|HEAD` | `/orders/export` | `orders.export` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'export'` | `OrderController@export` |
| `GET|HEAD` | `/orders/next` | `orders.next` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'view'` | `OrderController@next` |
| `GET|HEAD` | `/orders/pos` | `orders.pos` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'view'` | `OrderController@posOrders` |
| `GET|HEAD` | `/orders/preorders` | `orders.preorders` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'view'` | `OrderToolsController@preorders` |
| `POST` | `/orders/preorders/{order}/notify` | `orders.preorders.notify` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'edit'` | `OrderToolsController@preorderNotify` |
| `GET|HEAD` | `/orders/super-edit` | `orders.superedit` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'edit', ['ownerOnly'` | `OrderToolsController@superEdit` |
| `POST` | `/orders/super-edit/{order}` | `orders.superedit.save` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'edit', ['ownerOnly'` | `OrderToolsController@superEditSave` |
| `DELETE` | `/orders/{order}` | `orders.destroy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'delete'` | `OrderController@destroy` |
| `GET|HEAD` | `/orders/{order}` | `orders.show` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'view'` | `OrderController@show` |
| `PATCH` | `/orders/{order}` | `orders.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'edit'` | `OrderController@update` |
| `POST` | `/orders/{order}` | `orders.callUpdate` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'edit'` | `OrderController@callPanelUpdate` |
| `POST` | `/orders/{order}/approve` | `orders.approve` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'edit'` | `OrderController@approve` |
| `POST` | `/orders/{order}/archive` | `orders.archive` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'edit'` | `OrderController@archive` |
| `POST` | `/orders/{order}/block` | `orders.block` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'edit'` | `OrderController@block` |
| `GET|HEAD` | `/orders/{order}/invoice` | `orders.invoice` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'view'` | `OrderController@invoice` |
| `POST` | `/orders/{order}/items` | `orders.items.add` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'edit'` | `OrderController@addItem` |
| `DELETE` | `/orders/{order}/items/{item}` | `orders.items.destroy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'delete'` | `OrderController@destroyItem` |
| `PATCH` | `/orders/{order}/items/{item}` | `orders.items.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'edit'` | `OrderController@updateItem` |
| `GET|HEAD` | `/orders/{order}/packing-slip` | `orders.packingSlip` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'view'` | `DeliveryController@packingSlip` |
| `POST` | `/orders/{order}/refund-advance` | `orders.refundAdvance` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'edit'` | `OrderController@refundAdvance` |
| `POST` | `/orders/{order}/sms` | `orders.sms` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'edit'` | `OrderController@sendSms` |
| `POST` | `/orders/{order}/unarchive` | `orders.unarchive` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'edit'` | `OrderController@unarchive` |
| `GET|HEAD` | `/p/{product}` | `sf.product` | `web` | `'public'` | `StorefrontPublicController@product` |
| `PUT` | `/password` | `password.update` | `web, Authenticate` | `'account', null, 'edit'` | `Auth\PasswordController@update` |
| `GET|HEAD` | `/pos` | `pos.index` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'view'` | `PosController@index` |
| `POST` | `/pos` | `pos.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'edit'` | `PosController@store` |
| `GET|HEAD` | `/pos/customer` | `pos.customer` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'view'` | `PosController@customer` |
| `GET|HEAD` | `/pos/lookup` | `pos.lookup` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'view'` | `PosController@lookup` |
| `POST` | `/pos/orders/{order}/payments` | `pos.orders.payments` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'edit'` | `PosController@collectDue` |
| `POST` | `/pos/orders/{order}/return` | `pos.orders.return` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'orders', 'edit'` | `PosController@returnSale` |
| `GET|HEAD` | `/pricing` | `pricing` | `web` | `'public'` | `PricingController@index` |
| `GET|HEAD` | `/privacy-policy` | `privacy-policy` | `web` | `'public'` | `Closure` |
| `DELETE` | `/profile` | `profile.destroy` | `web, Authenticate` | `'account', null, 'delete'` | `ProfileController@destroy` |
| `GET|HEAD` | `/profile` | `profile.edit` | `web, Authenticate` | `'account', null, 'view'` | `ProfileController@edit` |
| `PATCH` | `/profile` | `profile.update` | `web, Authenticate` | `'account', null, 'edit'` | `ProfileController@update` |
| `GET|HEAD` | `/purchase` | `purchase.dashboard` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'purchase', 'view'` | `PurchaseController@dashboard` |
| `GET|HEAD` | `/purchases` | `purchases.index` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'purchase', 'view'` | `PurchaseController@index` |
| `POST` | `/purchases` | `purchases.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'purchase', 'edit'` | `PurchaseController@store` |
| `GET|HEAD` | `/purchases/create` | `purchases.create` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'purchase', 'edit'` | `PurchaseController@create` |
| `GET|HEAD` | `/purchases/quick` | `purchases.quick` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'purchase', 'view'` | `PurchaseController@quickForm` |
| `POST` | `/purchases/quick` | `purchases.quick.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'purchase', 'edit'` | `PurchaseController@storeQuick` |
| `DELETE` | `/purchases/{purchase}` | `purchases.destroy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'purchase', 'delete'` | `PurchaseController@destroy` |
| `GET|HEAD` | `/purchases/{purchase}` | `purchases.show` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'purchase', 'view'` | `PurchaseController@show` |
| `POST` | `/purchases/{purchase}/pay` | `purchases.pay` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'purchase', 'edit'` | `PurchaseController@payPurchase` |
| `GET|HEAD` | `/purchases/{purchase}/receive` | `purchases.receive` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'purchase', 'view'` | `PurchaseController@receiveForm` |
| `POST` | `/purchases/{purchase}/receive` | `purchases.receive.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'purchase', 'edit'` | `PurchaseController@storeReceive` |
| `GET|HEAD` | `/purchases/{purchase}/voucher` | `purchases.voucher` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'purchase', 'view'` | `PurchaseController@voucher` |
| `GET|HEAD` | `/push/public-key` | `push.publicKey` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'account', null, 'view'` | `PushSubscriptionController@publicKey` |
| `POST` | `/push/subscribe` | `push.subscribe` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'account', null, 'edit'` | `PushSubscriptionController@subscribe` |
| `POST` | `/push/unsubscribe` | `push.unsubscribe` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'account', null, 'edit'` | `PushSubscriptionController@unsubscribe` |
| `GET|HEAD` | `/register` | `register` | `web, RedirectIfAuthenticated` | `'public'` | `Auth\RegisteredUserController@create` |
| `POST` | `/register` | `register.store` | `web, RedirectIfAuthenticated, ThrottleRequests:6,1` | `'public'` | `Auth\RegisteredUserController@store` |
| `GET|HEAD` | `/register/verify` | `registration.verify` | `web, Authenticate` | `'account', null, 'view'` | `Auth\RegistrationVerificationController@show` |
| `POST` | `/register/verify` | `registration.verify.store` | `web, Authenticate` | `'account', null, 'edit'` | `Auth\RegistrationVerificationController@store` |
| `POST` | `/register/verify/resend` | `registration.verify.resend` | `web, Authenticate` | `'account', null, 'edit'` | `Auth\RegistrationVerificationController@resend` |
| `GET|HEAD` | `/report` | `sf.report` | `web` | `'public'` | `StorefrontPublicController@reportForm` |
| `POST` | `/report` | `sf.report.store` | `web, ThrottleRequests:5,1` | `'public'` | `StorefrontPublicController@reportStore` |
| `GET|HEAD` | `/reports` | `reports.pl` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'reports', 'view'` | `ReportsController@pl` |
| `GET|HEAD` | `/reports/call` | `reports.call` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'reports', 'view', ['callCenterPack'` | `ReportsController@call` |
| `GET|HEAD` | `/reports/courier` | `reports.courier` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'reports', 'view'` | `ReportsController@courier` |
| `GET|HEAD` | `/reports/customer` | `reports.customer` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'reports', 'view'` | `ReportsController@customer` |
| `GET|HEAD` | `/reports/employee` | `reports.employee` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'reports', 'view'` | `ReportsController@employee` |
| `GET|HEAD` | `/reports/limits` | `reports.limits` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'reports', 'view'` | `ReportsController@limits` |
| `GET|HEAD` | `/reports/order` | `reports.order` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'reports', 'view'` | `ReportsController@order` |
| `POST` | `/reports/pl/estimate` | `reports.pl.estimate` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'reports', 'edit'` | `ReportsController@saveEstimate` |
| `GET|HEAD` | `/reports/product` | `reports.product` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'reports', 'view'` | `ReportsController@product` |
| `GET|HEAD` | `/reports/{key}/export` | `reports.export` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'reports', 'export'` | `ReportsController@export` |
| `POST` | `/reset-password` | `password.store` | `web, RedirectIfAuthenticated` | `'public'` | `Auth\NewPasswordController@store` |
| `GET|HEAD` | `/reset-password/{token}` | `password.reset` | `web, RedirectIfAuthenticated` | `'public'` | `Auth\NewPasswordController@create` |
| `GET|HEAD` | `/sanctum/csrf-cookie` | `sanctum.csrf-cookie` | `web` | `-` | `Laravel\Sanctum\Http\Controllers\CsrfCookieController@show` |
| `GET|HEAD` | `/settings` | `settings` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'view'` | `SettingsController@index` |
| `POST` | `/settings/advanced` | `settings.advanced` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@updateAdvanced` |
| `POST` | `/settings/ai-behavior` | `settings.aiBehavior` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@updateAiBehavior` |
| `POST` | `/settings/ai-knowledge` | `settings.aiKnowledge.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@storeKnowledge` |
| `DELETE` | `/settings/ai-knowledge/{entry}` | `settings.aiKnowledge.destroy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'delete'` | `SettingsController@deleteKnowledge` |
| `PATCH` | `/settings/ai-knowledge/{entry}` | `settings.aiKnowledge.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@updateKnowledge` |
| `POST` | `/settings/ai-negotiation` | `settings.aiNegotiation` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@updateAiNegotiation` |
| `POST` | `/settings/ai-policies` | `settings.aiPolicies.save` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@savePolicy` |
| `POST` | `/settings/ai-post-mappings` | `settings.aiPostMappings.save` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@savePostMapping` |
| `POST` | `/settings/ai-proposals/{proposal}/approve` | `settings.aiProposals.approve` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@approveProposal` |
| `POST` | `/settings/ai-proposals/{proposal}/dismiss` | `settings.aiProposals.dismiss` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@dismissProposal` |
| `POST` | `/settings/ai-proposals/{proposal}/reject` | `settings.aiProposals.reject` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@rejectProposal` |
| `POST` | `/settings/ai-reply` | `settings.aiReply` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@updateAiReply` |
| `POST` | `/settings/ai-rules` | `settings.aiRules.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@storeAiRule` |
| `POST` | `/settings/ai-rules/test` | `settings.aiRules.test` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@testAiRule` |
| `DELETE` | `/settings/ai-rules/{rule}` | `settings.aiRules.destroy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'delete'` | `SettingsController@deleteAiRule` |
| `PATCH` | `/settings/ai-rules/{rule}` | `settings.aiRules.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@updateAiRule` |
| `POST` | `/settings/ai-talker` | `settings.aiTalker` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', 'settings', 'edit'` | `SettingsController@updateAiTalker` |
| `POST` | `/settings/ai-talker/test` | `settings.aiTalker.test` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:a` | `'shop', 'settings', 'edit'` | `SettingsController@testAiTalker` |
| `POST` | `/settings/ai-training/learn` | `settings.aiTraining.learn` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:a` | `'shop', 'settings', 'edit'` | `SettingsController@learnFromChats` |
| `POST` | `/settings/ai-training/profile` | `settings.aiTraining.profile` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@updateTrainingProfile` |
| `POST` | `/settings/ai-training/rules` | `settings.aiTraining.rules.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@storeShopRule` |
| `DELETE` | `/settings/ai-training/rules/{index}` | `settings.aiTraining.rules.destroy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@deleteShopRule` |
| `POST` | `/settings/ai-training/suggestions/{index}/approve` | `settings.aiTraining.suggestions.approve` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@approveSuggestion` |
| `POST` | `/settings/ai-training/suggestions/{index}/reject` | `settings.aiTraining.suggestions.reject` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@rejectSuggestion` |
| `POST` | `/settings/ai-training/teach` | `settings.aiTraining.teach` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@teachTraining` |
| `POST` | `/settings/ai-training/test` | `settings.aiTraining.test` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:a` | `'shop', 'settings', 'edit'` | `SettingsController@testTraining` |
| `POST` | `/settings/auto-approve` | `settings.autoApprove` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@updateAutoApprove` |
| `POST` | `/settings/business` | `settings.business` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@updateBusiness` |
| `POST` | `/settings/cache-clear` | `settings.cacheClear` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@clearCache` |
| `POST` | `/settings/channels` | `settings.channels` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', 'settings', 'edit'` | `SettingsController@updateChannels` |
| `POST` | `/settings/channels/check` | `settings.channels.check` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', 'settings', 'edit'` | `SettingsController@checkChannel` |
| `POST` | `/settings/channels/messenger/connect` | `settings.channels.messenger.connect` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:z` | `'shop', 'settings', 'edit', ['ownerOnly'` | `ZernioConnectController@start` |
| `POST` | `/settings/channels/messenger/disconnect` | `settings.channels.messenger.disconnect` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:z` | `'shop', 'settings', 'edit', ['ownerOnly'` | `ZernioConnectController@disconnect` |
| `POST` | `/settings/channels/tiktok/disconnect` | `settings.channels.tiktok.disconnect` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:2` | `'shop', 'settings', 'edit', ['ownerOnly'` | `TikTokChannelController@disconnect` |
| `POST` | `/settings/channels/tiktok/preferences` | `settings.channels.tiktok.preferences` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:3` | `'shop', 'settings', 'edit', ['ownerOnly'` | `TikTokChannelController@updatePreferences` |
| `POST` | `/settings/courier-methods` | `settings.courierMethods` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@addCourierMethod` |
| `POST` | `/settings/courier-rules` | `settings.courierRules.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `CourierSettingsController@storeRule` |
| `DELETE` | `/settings/courier-rules/{rule}` | `settings.courierRules.destroy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'delete'` | `CourierSettingsController@destroyRule` |
| `POST` | `/settings/couriers` | `settings.couriers.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `CourierSettingsController@store` |
| `DELETE` | `/settings/couriers/{courier}` | `settings.couriers.destroy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'delete'` | `CourierSettingsController@destroy` |
| `PATCH` | `/settings/couriers/{courier}` | `settings.couriers.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `CourierSettingsController@update` |
| `POST` | `/settings/couriers/{courier}/default` | `settings.couriers.default` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `CourierSettingsController@setDefault` |
| `POST` | `/settings/couriers/{courier}/preferred` | `settings.couriers.preferred` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `CourierSettingsController@setPreferred` |
| `POST` | `/settings/couriers/{courier}/sync-stores` | `settings.couriers.syncStores` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `CourierSettingsController@syncStores` |
| `POST` | `/settings/couriers/{courier}/test` | `settings.couriers.test` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `CourierSettingsController@testConnection` |
| `POST` | `/settings/couriers/{courier}/toggle` | `settings.couriers.toggle` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `CourierSettingsController@toggle` |
| `POST` | `/settings/deletion-logs/{log}/restore` | `settings.deletionLogs.restore` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@restoreDeletion` |
| `POST` | `/settings/devices/toggle` | `settings.devices.toggle` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit', ['ownerOnly'` | `SettingsController@updateDeviceApproval` |
| `POST` | `/settings/devices/{device}/approve` | `settings.devices.approve` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit', ['ownerOnly'` | `SettingsController@approveDevice` |
| `POST` | `/settings/devices/{device}/reject` | `settings.devices.reject` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit', ['ownerOnly'` | `SettingsController@rejectDevice` |
| `POST` | `/settings/devices/{device}/revoke` | `settings.devices.revoke` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit', ['ownerOnly'` | `SettingsController@revokeDevice` |
| `POST` | `/settings/features-menu` | `settings.featuresMenu` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@updateFeaturesMenu` |
| `POST` | `/settings/finance` | `settings.finance` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@updateFinance` |
| `POST` | `/settings/inventory` | `settings.inventory` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@updateInventory` |
| `POST` | `/settings/maintenance/rederive-stock` | `settings.maintenance.rederiveStock` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@rederiveStock` |
| `POST` | `/settings/marketing-sms` | `settings.marketingSms` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@updateMarketingSms` |
| `POST` | `/settings/merchant` | `settings.merchant` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@updateMerchant` |
| `POST` | `/settings/meta-app` | `settings.metaApp` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@updateSharedMetaApp` |
| `POST` | `/settings/my-channels` | `settings.myChannels.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit', ['ownerOnly'` | `ChannelConnectionsController@store` |
| `POST` | `/settings/my-channels/check` | `settings.myChannels.check` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit', ['ownerOnly'` | `ChannelConnectionsController@check` |
| `POST` | `/settings/my-channels/disconnect` | `settings.myChannels.disconnect` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit', ['ownerOnly'` | `ChannelConnectionsController@disconnect` |
| `POST` | `/settings/my-channels/pages` | `settings.myChannels.pages` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:2` | `'shop', 'settings', 'edit', ['ownerOnly'` | `ChannelConnectionsController@pages` |
| `POST` | `/settings/order-archive` | `settings.orderArchive` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@updateOrderArchive` |
| `POST` | `/settings/order-toggles` | `settings.orderToggles` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@updateOrderToggles` |
| `POST` | `/settings/packages` | `settings.packages.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', 'settings', 'edit'` | `SettingsController@storePackage` |
| `DELETE` | `/settings/packages/{package}` | `settings.packages.destroy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', 'settings', 'delete'` | `SettingsController@deletePackage` |
| `PATCH` | `/settings/packages/{package}` | `settings.packages.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', 'settings', 'edit'` | `SettingsController@updatePackage` |
| `POST` | `/settings/payment-gateway` | `settings.paymentGateway` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `PaymentGatewayController@updateSeller` |
| `POST` | `/settings/payment-gateway/platform` | `settings.paymentGateway.platform` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', 'settings', 'edit'` | `PaymentGatewayController@updatePlatform` |
| `POST` | `/settings/pixel/{provider}` | `settings.pixel.save` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `MetaAdsController@pixelSave` |
| `POST` | `/settings/pixel/{provider}/test` | `settings.pixel.test` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `MetaAdsController@pixelTest` |
| `POST` | `/settings/pricing` | `settings.pricing` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', 'settings', 'edit'` | `SettingsController@updatePricing` |
| `POST` | `/settings/registration` | `settings.registration` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', 'settings', 'edit'` | `SettingsController@updateRegistration` |
| `POST` | `/settings/sms-check` | `settings.smsCheck` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@checkSmsConnection` |
| `POST` | `/settings/sms-test` | `settings.smsTest` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@sendTestSms` |
| `POST` | `/settings/sources` | `settings.sources` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@updateSources` |
| `POST` | `/settings/sources/add` | `settings.sources.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@storeSource` |
| `POST` | `/settings/sources/reset` | `settings.sources.reset` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@resetSources` |
| `DELETE` | `/settings/sources/{source}` | `settings.sources.destroy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'delete'` | `SettingsController@destroySource` |
| `PATCH` | `/settings/sources/{source}` | `settings.sources.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@updateSource` |
| `POST` | `/settings/staff` | `settings.staff.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit', ['ownerOnly'` | `StaffRolesController@storeStaff` |
| `POST` | `/settings/staff-roles` | `settings.staffRoles.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit', ['ownerOnly'` | `StaffRolesController@storeRole` |
| `DELETE` | `/settings/staff-roles/{role}` | `settings.staffRoles.destroy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'delete', ['ownerOnly'` | `StaffRolesController@destroyRole` |
| `PATCH` | `/settings/staff-roles/{role}` | `settings.staffRoles.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit', ['ownerOnly'` | `StaffRolesController@updateRole` |
| `PATCH` | `/settings/staff/{user}` | `settings.staff.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit', ['ownerOnly'` | `StaffRolesController@updateStaff` |
| `POST` | `/settings/templates` | `settings.templates` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `SettingsController@updateTemplates` |
| `POST` | `/settings/totp` | `settings.totp` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'platform', 'settings', 'edit'` | `SettingsController@updateTotp` |
| `DELETE` | `/settings/whatsapp` | `settings.whatsapp.disconnect` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:2` | `'shop', 'settings', 'edit', ['ownerOnly'` | `WhatsAppSettingsController@disconnect` |
| `POST` | `/settings/whatsapp/connect` | `settings.whatsapp.connect` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:3` | `'shop', 'settings', 'edit', ['ownerOnly'` | `WhatsAppSettingsController@connect` |
| `POST` | `/settings/whatsapp/reconnect` | `settings.whatsapp.reconnect` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:3` | `'shop', 'settings', 'edit', ['ownerOnly'` | `WhatsAppSettingsController@reconnect` |
| `POST` | `/settings/whatsapp/subscribe` | `settings.whatsapp.subscribe` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:2` | `'shop', 'settings', 'edit', ['ownerOnly'` | `WhatsAppSettingsController@subscribe` |
| `GET|HEAD` | `/settings/whatsapp/templates` | `settings.whatsapp.templates` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:6` | `'shop', 'settings', 'view'` | `WhatsAppSettingsController@templates` |
| `POST` | `/settings/whatsapp/templates/sync` | `settings.whatsapp.templates.sync` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:2` | `'shop', 'settings', 'edit', ['ownerOnly'` | `WhatsAppSettingsController@syncTemplates` |
| `POST` | `/settings/whatsapp/templates/{template}/purpose` | `settings.whatsapp.templates.purpose` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:3` | `'shop', 'settings', 'edit', ['ownerOnly'` | `WhatsAppSettingsController@mapTemplatePurpose` |
| `POST` | `/settings/whatsapp/test` | `settings.whatsapp.test` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:2` | `'shop', 'settings', 'edit', ['ownerOnly'` | `WhatsAppSettingsController@test` |
| `GET|HEAD` | `/settings/zernio/callback` | `settings.zernio.callback` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:z` | `'shop', 'settings', 'edit', ['ownerOnly'` | `ZernioConnectController@callback` |
| `POST` | `/settings/zernio/connect` | `settings.zernio.connect` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:z` | `'shop', 'settings', 'edit', ['ownerOnly'` | `ZernioConnectController@start` |
| `POST` | `/settings/zernio/disconnect` | `settings.zernio.disconnect` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:z` | `'shop', 'settings', 'edit', ['ownerOnly'` | `ZernioConnectController@disconnect` |
| `GET|HEAD` | `/settings/zernio/status` | `settings.zernio.status` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified, ThrottleRequests:z` | `'platform', 'settings', 'view'` | `ZernioConnectController@status` |
| `GET|HEAD` | `/sidebar-counts` | `sidebar.counts` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'account', null, 'view'` | `Closure` |
| `POST` | `/sidebar-counts/seen` | `sidebar.counts.seen` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'account', null, 'edit'` | `Closure` |
| `GET|HEAD` | `/storage/{path}` | `storage.local` | `` | `-` | `Closure` |
| `PUT` | `/storage/{path}` | `storage.local.upload` | `` | `-` | `Closure` |
| `GET|HEAD` | `/storefront` | `storefront.overview` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'view'` | `StorefrontController@overview` |
| `GET|HEAD` | `/storefront/availability` | `storefront.availability` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'view'` | `StorefrontController@availability` |
| `GET|HEAD` | `/storefront/branding` | `storefront.branding.page` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'view'` | `Closure` |
| `POST` | `/storefront/branding` | `storefront.branding.save` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit'` | `StorefrontController@saveBranding` |
| `GET|HEAD` | `/storefront/builder` | `storefront.builder.page` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'view'` | `Closure` |
| `POST` | `/storefront/builder` | `storefront.builder.save` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit'` | `StorefrontController@saveBlocks` |
| `GET|HEAD` | `/storefront/connect` | `storefront.connect` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'view'` | `StorefrontController@connect` |
| `POST` | `/storefront/connect/key` | `storefront.connect.key` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `StorefrontController@connectKey` |
| `POST` | `/storefront/connect/test-order` | `storefront.connect.test` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `StorefrontController@connectTestOrder` |
| `POST` | `/storefront/connect/webhook` | `storefront.connect.webhook` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `StorefrontController@connectWebhook` |
| `DELETE` | `/storefront/domains` | `storefront.domains.removePrimary` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'delete'` | `StorefrontController@removePrimaryDomain` |
| `GET|HEAD` | `/storefront/domains` | `storefront.domains.page` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'view'` | `Closure` |
| `POST` | `/storefront/domains` | `storefront.domains.request` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit'` | `StorefrontController@requestDomain` |
| `POST` | `/storefront/domains/verify` | `storefront.domains.verifyPrimary` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit'` | `StorefrontController@verifyPrimaryDomain` |
| `DELETE` | `/storefront/domains/{domain}` | `storefront.domains.remove` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'delete'` | `StorefrontController@removeDomain` |
| `POST` | `/storefront/domains/{domain}/primary` | `storefront.domains.primary` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit'` | `StorefrontController@primaryDomain` |
| `POST` | `/storefront/domains/{domain}/verify` | `storefront.domains.verify` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit'` | `StorefrontController@verifyDomain` |
| `GET|HEAD` | `/storefront/edit` | `storefront.edit` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'view'` | `StorefrontController@editStore` |
| `POST` | `/storefront/images` | `storefront.images` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit'` | `StorefrontController@uploadImage` |
| `GET|HEAD` | `/storefront/integrations/connections/{connection}/health` | `integrations.connections.health` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'view'` | `Integrations\ConnectionHealthController@show` |
| `GET|HEAD` | `/storefront/integrations/keys` | `integrations.api-keys.index` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'view'` | `Integrations\ApiKeyController@index` |
| `POST` | `/storefront/integrations/keys` | `integrations.api-keys.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit', ['ownerOnly'` | `Integrations\ApiKeyController@store` |
| `DELETE` | `/storefront/integrations/keys/{id}` | `integrations.api-keys.destroy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'delete', ['ownerOnly'` | `Integrations\ApiKeyController@revoke` |
| `POST` | `/storefront/integrations/products/auto-match` | `integrations.product-mapping.auto-match` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit'` | `Integrations\ProductMappingController@autoMatch` |
| `GET|HEAD` | `/storefront/integrations/products/local` | `integrations.product-mapping.search` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'view'` | `Integrations\ProductMappingController@localSearch` |
| `POST` | `/storefront/integrations/products/match` | `integrations.product-mapping.match` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit'` | `Integrations\ProductMappingController@match` |
| `GET|HEAD` | `/storefront/integrations/products/summary` | `integrations.product-mapping.summary` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'view'` | `Integrations\ProductMappingController@summary` |
| `GET|HEAD` | `/storefront/integrations/products/unmatched` | `integrations.product-mapping.index` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'view'` | `Integrations\ProductMappingController@unmatched` |
| `GET|HEAD` | `/storefront/integrations/webhook` | `integrations.webhook-settings.show` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'view'` | `Integrations\WebhookSettingsController@show` |
| `PUT` | `/storefront/integrations/webhook` | `integrations.webhook-settings.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit', ['ownerOnly'` | `Integrations\WebhookSettingsController@save` |
| `POST` | `/storefront/integrations/webhook/disable` | `integrations.webhook-settings.disable` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit'` | `Integrations\WebhookSettingsController@disable` |
| `POST` | `/storefront/integrations/webhook/enable` | `integrations.webhook-settings.enable` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit'` | `Integrations\WebhookSettingsController@enable` |
| `POST` | `/storefront/integrations/webhook/secret` | `integrations.webhook-settings.secret` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit', ['ownerOnly'` | `Integrations\WebhookSettingsController@rotateSecret` |
| `POST` | `/storefront/integrations/webhook/test` | `integrations.webhook-settings.test` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit'` | `Integrations\WebhookSettingsController@test` |
| `DELETE` | `/storefront/integrations/woo` | `integrations.woo.destroy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'delete', ['ownerOnly'` | `Integrations\WooConnectController@destroy` |
| `GET|HEAD` | `/storefront/integrations/woo` | `integrations.woo.show` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'view'` | `Integrations\WooConnectController@show` |
| `POST` | `/storefront/integrations/woo` | `integrations.woo.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit', ['ownerOnly'` | `Integrations\WooConnectController@store` |
| `POST` | `/storefront/integrations/woo/auth-start` | `integrations.woo.auth-start` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit', ['ownerOnly'` | `Integrations\WooConnectController@authStart` |
| `GET|HEAD` | `/storefront/integrations/woo/events` | `integrations.woo.events` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'view'` | `Integrations\WooConnectController@events` |
| `POST` | `/storefront/integrations/woo/import-history` | `integrations.woo.import-history` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit', ['ownerOnly'` | `Integrations\WooConnectController@importHistory` |
| `GET|HEAD` | `/storefront/integrations/woo/status-map` | `integrations.woo.status-map.show` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'view'` | `Integrations\WooStatusMapController@show` |
| `PUT` | `/storefront/integrations/woo/status-map` | `integrations.woo.status-map.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'settings', 'edit'` | `Integrations\WooStatusMapController@update` |
| `POST` | `/storefront/logo` | `storefront.logo` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit'` | `StorefrontController@uploadLogo` |
| `POST` | `/storefront/onboarding` | `storefront.onboarding.save` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit'` | `StorefrontController@saveOnboarding` |
| `GET|HEAD` | `/storefront/pages` | `storefront.pages` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'view'` | `StorefrontController@pages` |
| `POST` | `/storefront/pages` | `storefront.pages.create` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit'` | `StorefrontController@createPage` |
| `DELETE` | `/storefront/pages/{page}` | `storefront.pages.delete` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'delete'` | `StorefrontController@deletePage` |
| `POST` | `/storefront/pages/{page}/draft` | `storefront.pages.draft` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit'` | `StorefrontController@saveDraft` |
| `POST` | `/storefront/pages/{page}/duplicate` | `storefront.pages.duplicate` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit'` | `StorefrontController@duplicatePage` |
| `GET|HEAD` | `/storefront/pages/{page}/edit` | `storefront.pages.edit` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'view'` | `StorefrontController@editPage` |
| `POST` | `/storefront/pages/{page}/pause` | `storefront.pages.pause` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit'` | `StorefrontController@pausePage` |
| `GET|HEAD` | `/storefront/pages/{page}/preview` | `storefront.pages.preview` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'view'` | `StorefrontController@previewPage` |
| `POST` | `/storefront/pages/{page}/publish` | `storefront.pages.publish` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit'` | `StorefrontController@publishPage` |
| `POST` | `/storefront/pages/{page}/restore/{version}` | `storefront.pages.restore` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit'` | `StorefrontController@restorePage` |
| `POST` | `/storefront/pages/{page}/resume` | `storefront.pages.resume` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit'` | `StorefrontController@resumePage` |
| `POST` | `/storefront/publish` | `storefront.publish` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit'` | `StorefrontController@publish` |
| `GET|HEAD` | `/storefront/published` | `storefront.published` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'view'` | `StorefrontController@wizardDone` |
| `GET|HEAD` | `/storefront/settings` | `storefront.settings` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'view'` | `StorefrontController@settingsPage` |
| `POST` | `/storefront/settings` | `storefront.settings.save` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit'` | `StorefrontController@saveSettings` |
| `GET|HEAD` | `/storefront/setup` | `storefront.setup` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'view'` | `StorefrontController@setup` |
| `GET|HEAD` | `/storefront/state` | `storefront.state` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'view'` | `StorefrontController@state` |
| `GET|HEAD` | `/storefront/subdomain` | `storefront.subdomain.page` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'view'` | `Closure` |
| `POST` | `/storefront/subdomain` | `storefront.subdomain.save` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit'` | `StorefrontController@saveSubdomain` |
| `POST` | `/storefront/unpublish` | `storefront.unpublish` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit'` | `StorefrontController@unpublish` |
| `GET|HEAD` | `/storefront/wizard` | `storefront.wizard` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'view'` | `StorefrontController@wizard` |
| `POST` | `/storefront/wizard/publish` | `storefront.wizard.publish` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'storefront', 'edit'` | `StorefrontController@wizardPublish` |
| `GET|HEAD` | `/suppliers` | `suppliers.index` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'purchase', 'view'` | `PurchaseController@suppliers` |
| `POST` | `/suppliers` | `suppliers.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'purchase', 'edit'` | `PurchaseController@storeSupplier` |
| `DELETE` | `/suppliers/{supplier}` | `suppliers.destroy` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'purchase', 'delete'` | `PurchaseController@destroySupplier` |
| `GET|HEAD` | `/suppliers/{supplier}` | `suppliers.show` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'purchase', 'view'` | `PurchaseController@supplierShow` |
| `PATCH` | `/suppliers/{supplier}` | `suppliers.update` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'purchase', 'edit'` | `PurchaseController@updateSupplier` |
| `POST` | `/suppliers/{supplier}/pay` | `suppliers.pay` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'purchase', 'edit'` | `PurchaseController@paySupplier` |
| `GET|HEAD|POST|PUT|PATCH|DELETE|OPTIONS|QUERY` | `/support` | `support.redirect` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'account', null, 'view'` | `Illuminate\Routing\RedirectController` |
| `GET|HEAD` | `/totp/challenge` | `totp.challenge` | `web, Authenticate` | `'account', null, 'view'` | `Auth\TotpController@challenge` |
| `POST` | `/totp/challenge` | `totp.challenge.verify` | `web, Authenticate, ThrottleRequests:6,1` | `'account', null, 'edit'` | `Auth\TotpController@verifyChallenge` |
| `POST` | `/totp/disable` | `totp.disable` | `web, Authenticate` | `'account', null, 'edit'` | `Auth\TotpController@disable` |
| `GET|HEAD` | `/totp/setup` | `totp.setup` | `web, Authenticate` | `'account', null, 'view'` | `Auth\TotpController@setup` |
| `POST` | `/totp/setup` | `totp.setup.confirm` | `web, Authenticate, ThrottleRequests:6,1` | `'account', null, 'edit'` | `Auth\TotpController@confirmSetup` |
| `GET|HEAD` | `/up` | `-` | `` | `-` | `Illuminate\Foundation\Http\HealthCheck` |
| `GET|HEAD` | `/verify-email` | `verification.notice` | `web, Authenticate` | `'account', null, 'view'` | `Auth\EmailVerificationPromptController` |
| `GET|HEAD` | `/verify-email/{id}/{hash}` | `verification.verify` | `web, Authenticate, ValidateSignature, ThrottleRequests:6,1` | `'account', null, 'view'` | `Auth\VerifyEmailController` |
| `GET|HEAD` | `/work-inbox` | `workinbox.home` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'workinbox', 'view'` | `Closure` |
| `GET|HEAD` | `/work-inbox/control` | `workinbox.control` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'workinbox', 'view'` | `WorkInboxController@control` |
| `GET|HEAD` | `/work-inbox/my` | `workinbox.my` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'workinbox', 'view'` | `WorkInboxController@my` |
| `GET|HEAD` | `/work-inbox/settings` | `workinbox.settings` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'workinbox', 'view'` | `WorkInboxController@settings` |
| `POST` | `/work-inbox/settings` | `workinbox.settings.save` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'workinbox', 'edit'` | `WorkInboxController@saveSettings` |
| `POST` | `/work-inbox/tasks` | `workinbox.tasks.store` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'workinbox', 'edit'` | `WorkInboxController@store` |
| `POST` | `/work-inbox/tasks/bulk-done` | `workinbox.tasks.bulkDone` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'workinbox', 'edit'` | `WorkInboxController@bulkDone` |
| `POST` | `/work-inbox/tasks/{task}/done` | `workinbox.tasks.done` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'workinbox', 'edit'` | `WorkInboxController@done` |
| `POST` | `/work-inbox/tasks/{task}/reassign` | `workinbox.tasks.reassign` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'workinbox', 'edit'` | `WorkInboxController@reassign` |
| `POST` | `/work-inbox/tasks/{task}/start` | `workinbox.tasks.start` | `web, Authenticate, EnsureEmailIsVerified, EnsureTotpVerified` | `'shop', 'workinbox', 'edit'` | `WorkInboxController@start` |
| `GET|HEAD` | `/{sfPageSlug}` | `sf.page` | `web` | `'public'` | `Closure` |