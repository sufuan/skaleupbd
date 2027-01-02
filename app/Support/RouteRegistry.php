<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Schema;

/**
 * The single permission registry (ধাপ ২).
 *
 * Every named route in the app is declared here, once, by route name:
 * which context it lives in, which module key it needs, and which of
 * the four ticks (view / edit / delete / export, RolePermissions)
 * using it requires. The PermissionGate middleware enforces this map
 * with default-deny; the sidebar menu, the Quick Search index and the
 * topbar actions are built from the same rows (menuFor), so what a
 * user cannot open is never offered to them either.
 *
 * Contexts:
 *  - public:   no sign-in at all (guest pages, tenant storefront,
 *              machine endpoints with their own credential checks).
 *  - account:  any signed-in user; identity-level routes (profile,
 *              password, TOTP, logout, shell data). No module key.
 *  - platform: platform admins only. A key is carried only where the
 *              surface genuinely is that module's platform scope
 *              (platform Settings writes, the messages panic switch).
 *  - shop:     a business user; the module key + tick are checked
 *              against RolePermissions::ticksFor(). Business-less
 *              non-platform users are denied (gap G-E).
 *
 * Flags:
 *  - ownerOnly:  the shop's owner-level users only (Staff & Roles,
 *              Super Edit). Not a tick — the controller keeps its own
 *              finer rules beside this backstop.
 *  - selfService: any staff member of the shop, whatever their ticks
 *              (own attendance / leave — the old ModuleAccess
 *              SELF_SERVICE list, carried over by route name).
 *
 * Owner-only module keys (billing, settings — RolePermissions::
 * OWNER_ONLY) are satisfied ONLY by owner-level users and platform
 * admins, whatever a stored legacy permission list says (note N2).
 *
 * Entry shape: 'route.name' => [context, key|null, tick|null, flags?]
 */
class RouteRegistry
{
    private const MAP = [
        // ------------------------------------------------ public
        'landing' => ['public'],
        'locale.switch' => ['public'],
        'login.redirect' => ['public'],
        // Local-only dev login; the route itself 404s off localhost.
        'dev-login' => ['public'],
        'messages.redirect' => ['public'],
        'pricing' => ['public'],
        'privacy-policy' => ['public'],
        'courier.logo' => ['public'],
        'register' => ['public'],
        'register.store' => ['public'],
        'login' => ['public'],
        'login.store' => ['public'],
        'password.request' => ['public'],
        'password.email' => ['public'],
        'password.reset' => ['public'],
        'password.store' => ['public'],
        // Tenant storefront (public shop space on tenant hosts).
        'sf.product' => ['public'],
        'sf.order' => ['public'],
        'sf.success' => ['public'],
        'sf.invoice' => ['public'],
        'sf.track' => ['public'],
        'sf.track.lookup' => ['public'],
        'sf.report' => ['public'],
        'sf.report.store' => ['public'],
        'sf.page' => ['public'],
        'simulation.shop' => ['public'],
        // Machine endpoints (API key / provider signature checked in
        // the controllers; no session permission applies).
        'api.external.orders' => ['public'],
        'api.external.orders.show' => ['public'],
        'api.external.products' => ['public'],
        'api.external.stock.check' => ['public'],
        'api.webhooks.woocommerce' => ['public'],
        'api.webhooks.woo-auth' => ['public'],
        'api.webhooks.meta.verify' => ['public'],
        'api.webhooks.meta' => ['public'],
        'api.meta.dataDeletion' => ['public'],
        'api.meta.deauthorize' => ['public'],
        'meta.dataDeletion.status' => ['public'],
        'api.webhooks.zernio' => ['public'],
        'api.webhooks.steadfast' => ['public'],
        'api.webhooks.pathao' => ['public'],
        'api.webhooks.carrybee' => ['public'],
        'api.webhooks.paperfly' => ['public'],
        'api.webhooks.redx' => ['public'],
        'api.webhooks.ecourier' => ['public'],
        'api.webhooks.sms.amarsms' => ['public'],
        'api.webhooks.sms.nishchit' => ['public'],
        'api.pbx.events' => ['public'],
        'api.pbx.authorize' => ['public'],
        'api.pbx.incoming' => ['public'],

        // ------------------------------------------------ account
        'registration.verify' => ['account', null, 'view'],
        'registration.verify.store' => ['account', null, 'edit'],
        'registration.verify.resend' => ['account', null, 'edit'],
        'totp.setup' => ['account', null, 'view'],
        'totp.setup.confirm' => ['account', null, 'edit'],
        'totp.challenge' => ['account', null, 'view'],
        'totp.challenge.verify' => ['account', null, 'edit'],
        'totp.disable' => ['account', null, 'edit'],
        'verification.notice' => ['account', null, 'view'],
        'verification.verify' => ['account', null, 'view'],
        'verification.send' => ['account', null, 'edit'],
        'password.confirm' => ['account', null, 'view'],
        'password.confirm.store' => ['account', null, 'edit'],
        'password.update' => ['account', null, 'edit'],
        'logout' => ['account', null, 'edit'],
        'profile.edit' => ['account', null, 'view'],
        'profile.update' => ['account', null, 'edit'],
        'profile.destroy' => ['account', null, 'delete'],
        'sidebar.counts' => ['account', null, 'view'],
        'sidebar.counts.seen' => ['account', null, 'edit'],
        'assistant.ask' => ['account', null, 'view'],
        'notifications.readAll' => ['account', null, 'edit'],
        'notifications.read' => ['account', null, 'edit'],
        'push.publicKey' => ['account', null, 'view'],
        'push.subscribe' => ['account', null, 'edit'],
        'push.unsubscribe' => ['account', null, 'edit'],
        'account.status' => ['account', null, 'view'],
        // Placeholder shells for the deferred modules (Task & Follow-up,
        // Call Center, Ads, Support). One route serves every slug, so
        // the registry can only say "signed in"; the route itself
        // whitelists the slugs AND gates each one by its module view
        // tick via canViewModule() (Round 3 fix 3). Support has no
        // module key and stays shell chrome.
        'module' => ['account', null, 'view'],
        'support.redirect' => ['account', null, 'view'],
        'account.redirect' => ['account', null, 'view'],

        // ------------------------------------------------ platform
        'platform.dashboard' => ['platform', null, 'view'],
        'platform.sellers' => ['platform', null, 'view'],
        'platform.seller' => ['platform', null, 'view'],
        'platform.seller.update' => ['platform', null, 'edit'],
        'platform.seller.subscribe' => ['platform', null, 'edit'],
        'platform.seller.refund' => ['platform', null, 'edit'],
        'platform.seller.payment' => ['platform', null, 'edit'],
        'platform.seller.points' => ['platform', null, 'edit'],
        'platform.seller.smsCredit' => ['platform', null, 'edit'],
        'platform.seller.approve' => ['platform', null, 'edit'],
        'platform.seller.reject' => ['platform', null, 'edit'],
        'platform.seller.resetData' => ['platform', null, 'edit'],
        'platform.seller.resetPassword' => ['platform', null, 'edit'],
        // View-as-seller (ধাপ ৩): enter/exit are platform actions;
        // inside the view the admin has full power (owner rule
        // 2026-12-10) - ViewAsReadOnly only guards session hygiene.
        'platform.viewAs.enter' => ['platform', null, 'edit'],
        'platform.viewAs.exit' => ['platform', null, 'edit'],
        'platform.packages' => ['platform', null, 'view'],
        'platform.auditLog' => ['platform', null, 'view'],
        'platform.claims' => ['platform', null, 'view'],
        'platform.claims.approve' => ['platform', null, 'edit'],
        'platform.claims.reject' => ['platform', null, 'edit'],
        'platform.callCenter.overview' => ['platform', null, 'view'],
        'platform.callCenter.approvals' => ['platform', null, 'view'],
        'platform.callCenter.approve' => ['platform', null, 'edit'],
        'platform.callCenter.reject' => ['platform', null, 'edit'],
        'platform.callCenter.sellers' => ['platform', null, 'view'],
        'platform.callCenter.adjustMinutes' => ['platform', null, 'edit'],
        'platform.callCenter.feeDue' => ['platform', null, 'edit'],
        'platform.callCenter.feePaid' => ['platform', null, 'edit'],
        'platform.callCenter.suspend' => ['platform', null, 'edit'],
        'platform.callCenter.activate' => ['platform', null, 'edit'],
        'platform.callCenter.releaseNumber' => ['platform', null, 'edit'],
        'platform.callCenter.changePackage' => ['platform', null, 'edit'],
        'platform.callCenter.numbers' => ['platform', null, 'view'],
        'platform.callCenter.numbers.store' => ['platform', null, 'edit'],
        'platform.callCenter.numbers.update' => ['platform', null, 'edit'],
        'platform.callCenter.numbers.destroy' => ['platform', null, 'delete'],
        'platform.callCenter.pricing' => ['platform', null, 'view'],
        'platform.callCenter.settings.update' => ['platform', null, 'edit'],
        'platform.callCenter.packages.update' => ['platform', null, 'edit'],
        'platform.callCenter.packs.update' => ['platform', null, 'edit'],
        'platform.callCenter.usage' => ['platform', null, 'view'],
        'platform.callCenter.leads' => ['platform', null, 'view'],
        'platform.callCenter.leads.status' => ['platform', null, 'edit'],
        'platform.callCenter.leads.note' => ['platform', null, 'edit'],
        'platform.callCenter.audit' => ['platform', null, 'view'],
        'platform.storefronts' => ['platform', null, 'view'],
        'platform.storefronts.takedown' => ['platform', null, 'edit'],
        'platform.storefronts.restore' => ['platform', null, 'edit'],
        'platform.storefronts.domainAdded' => ['platform', null, 'edit'],
        'platform.storefronts.reports.resolve' => ['platform', null, 'edit'],
        // Platform-scope Settings surfaces (same URLs as the shop
        // Settings page, platform-global writes).
        'settings.totp' => ['platform', 'settings', 'edit'],
        'settings.channels' => ['platform', 'settings', 'edit'],
        'settings.channels.check' => ['platform', 'settings', 'edit'],
        'settings.packages.store' => ['platform', 'settings', 'edit'],
        'settings.packages.update' => ['platform', 'settings', 'edit'],
        'settings.packages.destroy' => ['platform', 'settings', 'delete'],
        'settings.pricing' => ['platform', 'settings', 'edit'],
        'settings.registration' => ['platform', 'settings', 'edit'],
        'settings.paymentGateway.platform' => ['platform', 'settings', 'edit'],
        // Platform-dynamic Settings sections (2026-12-19): platform
        // admins only; the controller checks is_platform_admin too.
        'platform.settings.branding' => ['platform', 'settings', 'edit'],
        'platform.settings.landing' => ['platform', 'settings', 'edit'],
        'platform.settings.smsOtp' => ['platform', 'settings', 'edit'],
        'platform.settings.courierPlatform' => ['platform', 'settings', 'edit'],
        'platform.settings.courierPlatform.testFraud' => ['platform', 'settings', 'edit'],
        'platform.settings.callCenterPricing' => ['platform', 'settings', 'edit'],
        'platform.settings.aiLimits' => ['platform', 'settings', 'edit'],
        'platform.settings.sellerFeaturesMenu' => ['platform', 'settings', 'edit'],
        'platform.aiIntegration' => ['platform', 'settings', 'view'],
        'platform.settings.aiIntegration' => ['platform', 'settings', 'edit'],
        'platform.settings.aiIntegration.test' => ['platform', 'settings', 'edit'],
        'platform.settings.aiIntegration.seller' => ['platform', 'settings', 'edit'],
        'platform.settings.aiIntegration.pipelineMode' => ['platform', 'settings', 'edit'],
        'platform.settings.aiIntegration.sellerControls' => ['platform', 'settings', 'edit'],
        'platform.settings.aiIntegration.forceLegacy' => ['platform', 'settings', 'edit'],
        'platform.settings.aiIntegration.testMessage' => ['platform', 'settings', 'edit'],
        'platform.settings.aiIntegration.poolIndex' => ['platform', 'settings', 'view'],
        'platform.settings.aiIntegration.poolStore' => ['platform', 'settings', 'edit'],
        'platform.settings.aiIntegration.poolUpdate' => ['platform', 'settings', 'edit'],
        'platform.settings.aiIntegration.poolDestroy' => ['platform', 'settings', 'delete'],
        'platform.settings.aiIntegration.poolToggle' => ['platform', 'settings', 'edit'],
        'platform.settings.aiIntegration.poolPrimary' => ['platform', 'settings', 'edit'],
        'platform.settings.aiIntegration.poolTestOne' => ['platform', 'settings', 'edit'],
        'platform.settings.aiIntegration.poolTestRaw' => ['platform', 'settings', 'edit'],
        'platform.settings.aiIntegration.poolTestFull' => ['platform', 'settings', 'edit'],
        'platform.settings.aiIntegration.poolUsage' => ['platform', 'settings', 'view'],
        'platform.settings.zernio.status' => ['platform', 'settings', 'view'],
        'platform.settings.zernio.accounts' => ['platform', 'settings', 'view'],
        'platform.settings.zernio.webhookStatus' => ['platform', 'settings', 'view'],
        'platform.settings.zernio.webhookFix' => ['platform', 'settings', 'edit'],
        'platform.settings.zernio' => ['platform', 'settings', 'edit'],
        'platform.settings.zernio.mapping' => ['platform', 'settings', 'edit'],
        'platform.settings.zernio.unmap' => ['platform', 'settings', 'delete'],
        'platform.settings.zernio.seller' => ['platform', 'settings', 'edit'],
        'platform.settings.whatsapp.seller' => ['platform', 'settings', 'edit'],
        'platform.settings.whatsapp.usage' => ['platform', 'settings', 'view'],
        'platform.settings.tiktok.seller' => ['platform', 'settings', 'edit'],
        // AI behaviour (reply levels, negotiation, behaviour, and the
        // read-only provider check) is each shop's own: shop context,
        // owner-only via the settings key. A platform admin passes the
        // shop context too and edits the platform defaults instead.
        // The provider SAVE (settings.aiTalker - model + API keys)
        // stays platform-only: the keys are the platform's.
        'settings.aiReply' => ['shop', 'settings', 'edit'],
        'settings.aiTalker' => ['platform', 'settings', 'edit'],
        'settings.aiTalker.test' => ['shop', 'settings', 'edit'],
        'settings.aiNegotiation' => ['shop', 'settings', 'edit'],
        'settings.aiNegotiation.products' => ['shop', 'settings', 'edit'],
        'settings.aiBehavior' => ['shop', 'settings', 'edit'],
        'settings.aiTraining.rules.store' => ['shop', 'settings', 'edit'],
        'settings.aiTraining.rules.destroy' => ['shop', 'settings', 'edit'],
        'settings.aiTraining.profile' => ['shop', 'settings', 'edit'],
        'settings.aiTraining.test' => ['shop', 'settings', 'edit'],
        'settings.aiTraining.teach' => ['shop', 'settings', 'edit'],
        'settings.aiTraining.learn' => ['shop', 'settings', 'edit'],
        'settings.aiTraining.suggestions.approve' => ['shop', 'settings', 'edit'],
        'settings.aiTraining.suggestions.reject' => ['shop', 'settings', 'edit'],
        // Pause all AI: platform admin toggles platform-wide; sellers toggle their own shop only.
        'messages.panic' => ['shop', 'messages', 'edit'],

        // ------------------------------------------------ shop: dashboard
        'dashboard' => ['shop', 'dashboard', 'view'],
        'dashboard.earnings' => ['shop', 'dashboard', 'view'],
        'dashboard.stock' => ['shop', 'dashboard', 'view'],
        'dashboard.ledger' => ['shop', 'dashboard', 'view'],

        // ------------------------------------------------ shop: settings
        'settings' => ['shop', 'settings', 'view'],
        'settings.business' => ['shop', 'settings', 'edit'],
        'settings.metaApp' => ['shop', 'settings', 'edit'],
        // Locked to platform admins so sellers cannot self-override Admin's Seller Menu Access.
        'settings.featuresMenu' => ['platform', 'settings', 'edit'],
        'settings.merchant' => ['shop', 'settings', 'edit'],
        'settings.sources' => ['shop', 'settings', 'edit'],
        'settings.sources.reset' => ['shop', 'settings', 'edit'],
        'settings.sources.store' => ['shop', 'settings', 'edit'],
        'settings.sources.update' => ['shop', 'settings', 'edit'],
        'settings.sources.destroy' => ['shop', 'settings', 'delete'],
        'settings.advanced' => ['shop', 'settings', 'edit'],
        'settings.cacheClear' => ['shop', 'settings', 'edit'],
        'settings.maintenance.rederiveStock' => ['shop', 'settings', 'edit'],
        'settings.deletionLogs.restore' => ['shop', 'settings', 'edit'],
        'settings.templates' => ['shop', 'settings', 'edit'],
        'settings.orderToggles' => ['shop', 'settings', 'edit'],
        'settings.autoApprove' => ['shop', 'settings', 'edit'],
        'settings.orderArchive' => ['shop', 'settings', 'edit'],
        'settings.inventory' => ['shop', 'settings', 'edit'],
        'settings.finance' => ['shop', 'settings', 'edit'],
        'settings.marketingSms' => ['shop', 'settings', 'edit'],
        'settings.smsCheck' => ['shop', 'settings', 'edit'],
        'settings.smsTest' => ['shop', 'settings', 'edit'],
        'settings.paymentGateway' => ['shop', 'settings', 'edit'],
        // ধাপ ৫: a seller's OWN channel connections. API Connection
        // keys sit in the owner's non-delegable set, so these carry
        // the ownerOnly flag like Staff & Roles.
        'settings.myChannels.store' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.myChannels.check' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.myChannels.pages' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.myChannels.disconnect' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.zernio.status' => ['platform', 'settings', 'view'],
        'settings.zernio.connect' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.zernio.callback' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.zernio.disconnect' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.channels.messenger.connect' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.channels.messenger.disconnect' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.whatsapp.status' => ['shop', 'settings', 'view', ['ownerOnly']],
        'settings.whatsapp.connect' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.whatsapp.reconnect' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.whatsapp.test' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.whatsapp.subscribe' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.whatsapp.templates' => ['shop', 'settings', 'view'],
        'settings.whatsapp.templates.sync' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'help.whatsapp.setup' => ['shop', 'settings', 'view'],
        'help.facebook.setup' => ['shop', 'settings', 'view'],
        'help.tiktok.setup' => ['shop', 'settings', 'view'],
        'settings.channels.tiktok.connect' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.channels.tiktok.callback' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.channels.tiktok.preferences' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.channels.tiktok.disconnect' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.channels.instagram.status' => ['shop', 'settings', 'view', ['ownerOnly']],
        'settings.channels.instagram.connect' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.channels.instagram.callback' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.channels.instagram.disconnect' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.aiFollowups.index' => ['shop', 'settings', 'view', ['ownerOnly']],
        'settings.aiFollowups.settings' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.aiFollowups.cancel' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.aiFollowups.pauseConversation' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'comments.tiktok.moderate' => ['shop', 'messages', 'edit'],
        'settings.whatsapp.templates.purpose' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.whatsapp.disconnect' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.courierMethods' => ['shop', 'settings', 'edit'],
        'settings.couriers.store' => ['shop', 'settings', 'edit'],
        'settings.couriers.update' => ['shop', 'settings', 'edit'],
        'settings.couriers.toggle' => ['shop', 'settings', 'edit'],
        'settings.couriers.sharedFraud' => ['shop', 'settings', 'edit'],
        'settings.couriers.default' => ['shop', 'settings', 'edit'],
        'settings.couriers.preferred' => ['shop', 'settings', 'edit'],
        'settings.couriers.test' => ['shop', 'settings', 'edit'],
        'settings.couriers.syncStores' => ['shop', 'settings', 'edit'],
        'settings.couriers.destroy' => ['shop', 'settings', 'delete'],
        'settings.courierRules.store' => ['shop', 'settings', 'edit'],
        'settings.courierRules.destroy' => ['shop', 'settings', 'delete'],
        'settings.aiRules.store' => ['shop', 'settings', 'edit'],
        'settings.aiRules.update' => ['shop', 'settings', 'edit'],
        'settings.aiRules.destroy' => ['shop', 'settings', 'delete'],
        'settings.aiRules.test' => ['shop', 'settings', 'edit'],
        'settings.aiKnowledge.store' => ['shop', 'settings', 'edit'],
        'settings.aiKnowledge.update' => ['shop', 'settings', 'edit'],
        'settings.aiKnowledge.destroy' => ['shop', 'settings', 'delete'],
        'settings.aiProposals.approve' => ['shop', 'settings', 'edit'],
        'settings.aiProposals.reject' => ['shop', 'settings', 'edit'],
        'settings.aiProposals.dismiss' => ['shop', 'settings', 'edit'],
        'settings.aiPolicies.save' => ['shop', 'settings', 'edit'],
        'settings.aiPostMappings.save' => ['shop', 'settings', 'edit'],
        // Staff & Roles (ধাপ ৪): owner-level only, on top of the
        // settings key — management is not a grantable tick.
        'settings.staffRoles.store' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.staffRoles.update' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.staffRoles.destroy' => ['shop', 'settings', 'delete', ['ownerOnly']],
        'settings.staff.store' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.staff.update' => ['shop', 'settings', 'edit', ['ownerOnly']],
        // Device Approvals: owner-level only, like Staff & Roles -
        // staff must never approve their own new device.
        'settings.devices.toggle' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.devices.approve' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.devices.reject' => ['shop', 'settings', 'edit', ['ownerOnly']],
        'settings.devices.revoke' => ['shop', 'settings', 'edit', ['ownerOnly']],

        // ------------------------------------------------ shop: orders
        'pos.index' => ['shop', 'orders', 'view'],
        'pos.store' => ['shop', 'orders', 'edit'],
        'pos.customer' => ['shop', 'orders', 'view'],
        'pos.lookup' => ['shop', 'orders', 'view'],
        'pos.orders.payments' => ['shop', 'orders', 'edit'],
        'pos.orders.return' => ['shop', 'orders', 'edit'],
        'pos.orders.dueSms' => ['shop', 'orders', 'edit'],
        'pos.orders.dueSmsBulk' => ['shop', 'orders', 'edit'],
        'orders.index' => ['shop', 'orders', 'view'],
        'orders.pos' => ['shop', 'orders', 'view'],
        'orders.create' => ['shop', 'orders', 'edit'],
        'orders.store' => ['shop', 'orders', 'edit'],
        'orders.bulkStatus' => ['shop', 'orders', 'edit'],
        'orders.export' => ['shop', 'orders', 'export'],
        'orders.next' => ['shop', 'orders', 'view'],
        'orders.autopick' => ['shop', 'orders', 'view'],
        'orders.autopick.next' => ['shop', 'orders', 'view'],
        'orders.autopick.toggle' => ['shop', 'orders', 'edit'],
        'orders.autocall' => ['shop', 'callcenter', 'view'],
        'orders.autocall.log' => ['shop', 'callcenter', 'edit'],
        'orders.blocklist' => ['shop', 'orders', 'view'],
        'orders.blocklist.store' => ['shop', 'orders', 'edit'],
        'orders.blocklist.cleanup' => ['shop', 'orders', 'edit'],
        'orders.blocklist.destroy' => ['shop', 'orders', 'delete'],
        'orders.preorders' => ['shop', 'orders', 'view'],
        'orders.preorders.notify' => ['shop', 'orders', 'edit'],
        'orders.dashboard' => ['shop', 'orders', 'view'],
        'orders.dashboard.export' => ['shop', 'orders', 'export'],
        // Super Edit stays the shop owner's tool (the ধাপ ১ seam in
        // OrderToolsController keeps its own stricter gate beside).
        'orders.superedit' => ['shop', 'orders', 'edit', ['ownerOnly']],
        'orders.superedit.save' => ['shop', 'orders', 'edit', ['ownerOnly']],
        'orders.show' => ['shop', 'orders', 'view'],
        'orders.fraudCheck' => ['shop', 'orders', 'view'],
        'orders.packingSlip' => ['shop', 'orders', 'view'],
        'orders.update' => ['shop', 'orders', 'edit'],
        'orders.callUpdate' => ['shop', 'orders', 'edit'],
        'orders.items.add' => ['shop', 'orders', 'edit'],
        'orders.items.update' => ['shop', 'orders', 'edit'],
        'orders.items.destroy' => ['shop', 'orders', 'delete'],
        'orders.approve' => ['shop', 'orders', 'edit'],
        'orders.sms' => ['shop', 'orders', 'edit'],
        'orders.block' => ['shop', 'orders', 'edit'],
        'orders.refundAdvance' => ['shop', 'orders', 'edit'],
        'orders.archive' => ['shop', 'orders', 'edit'],
        'orders.unarchive' => ['shop', 'orders', 'edit'],
        'orders.destroy' => ['shop', 'orders', 'delete'],
        'orders.invoice' => ['shop', 'orders', 'view'],
        // ------------------------------------------------ shop: call center (M8)
        'callcenter.dashboard' => ['shop', 'callcenter', 'view'],
        'callcenter.orders' => ['shop', 'callcenter', 'view'],
        'callcenter.report' => ['shop', 'callcenter', 'view'],
        'callcenter.agents' => ['shop', 'callcenter', 'view'],
        'callcenter.report.scoringRules' => ['shop', 'callcenter', 'edit'],
        'callcenter.auto' => ['shop', 'callcenter', 'view'],
        'callcenter.missed' => ['shop', 'callcenter', 'view'],
        'callcenter.history' => ['shop', 'callcenter', 'view'],
        'callcenter.aiReview' => ['shop', 'callcenter', 'view'],
        'callcenter.team' => ['shop', 'callcenter', 'view'],
        'callcenter.setup' => ['shop', 'callcenter', 'view'],
        'callcenter.setup.save' => ['shop', 'callcenter', 'edit'],
        'callcenter.requestNumber' => ['shop', 'callcenter', 'edit'],
        'callcenter.buyMinutes' => ['shop', 'callcenter', 'edit'],
        'callcenter.buyMinutes.submit' => ['shop', 'callcenter', 'edit'],
        'callcenter.payments.submit' => ['shop', 'callcenter', 'edit'],
        'callcenter.package.contact' => ['shop', 'callcenter', 'edit'],
        'callcenter.number.shared' => ['shop', 'callcenter', 'edit'],
        'callcenter.staff.store' => ['shop', 'callcenter', 'edit'],
        'callcenter.staff.destroy' => ['shop', 'callcenter', 'delete'],
        'callcenter.settings.late' => ['shop', 'callcenter', 'edit'],
        'callcenter.testCall' => ['shop', 'callcenter', 'edit'],
        'callcenter.auto.settings' => ['shop', 'callcenter', 'edit'],
        'callcenter.auto.run' => ['shop', 'callcenter', 'edit'],
        'callcenter.session.start' => ['shop', 'callcenter', 'edit'],
        'callcenter.session.answered' => ['shop', 'callcenter', 'edit'],
        'callcenter.session.hangup' => ['shop', 'callcenter', 'edit'],
        'callcenter.orders.result' => ['shop', 'callcenter', 'edit'],
        'callcenter.missed.result' => ['shop', 'callcenter', 'edit'],
        'callcenter.reviews.store' => ['shop', 'callcenter', 'edit'],
        'ads.index' => ['shop', 'ads', 'view'],
        'ads.meta' => ['shop', 'ads', 'view'],
        'ads.record' => ['shop', 'ads', 'view'],
        'ads.profit' => ['shop', 'ads', 'view'],
        'ads.tiktok' => ['shop', 'ads', 'view'],
        'ads.google' => ['shop', 'ads', 'view'],
        'ads.connect' => ['shop', 'ads', 'edit'],
        'ads.accounts' => ['shop', 'ads', 'edit'],
        'ads.autoSync' => ['shop', 'ads', 'view'],
        'ads.disconnect' => ['shop', 'ads', 'edit'],
        'ads.sync' => ['shop', 'ads', 'edit'],
        'ads.syncAll' => ['shop', 'ads', 'edit'],
        'ads.options' => ['shop', 'ads', 'edit'],
        'ads.testConnection' => ['shop', 'ads', 'edit'],
        'ads.spend.store' => ['shop', 'ads', 'edit'],
        'ads.spend.destroy' => ['shop', 'ads', 'delete'],
        'ads.platform.connect' => ['shop', 'ads', 'edit'],
        'ads.platform.disconnect' => ['shop', 'ads', 'edit'],
        'settings.pixel.save' => ['shop', 'settings', 'edit'],
        'settings.pixel.test' => ['shop', 'settings', 'edit'],
        'callcenter.connect' => ['shop', 'callcenter', 'edit'],
        'callcenter.rules' => ['shop', 'callcenter', 'edit'],
        'callcenter.log' => ['shop', 'callcenter', 'edit'],
        'callcenter.phoneConfig' => ['shop', 'callcenter', 'view'],
        'callcenter.call.start' => ['shop', 'callcenter', 'edit'],
        'callcenter.call.status' => ['shop', 'callcenter', 'view'],
        'callcenter.call.hangup' => ['shop', 'callcenter', 'edit'],
        'callcenter.incoming' => ['shop', 'callcenter', 'view'],
        'callcenter.incoming.pending' => ['shop', 'callcenter', 'view'],
        'callcenter.recent' => ['shop', 'callcenter', 'view'],
        'callcenter.recording' => ['shop', 'callcenter', 'view'],
        'callcenter.auto.toggle' => ['shop', 'callcenter', 'edit'],
        'callcenter.auto.start' => ['shop', 'callcenter', 'edit'],

        // ------------------------------------------------ shop: delivery
        'delivery.ready' => ['shop', 'delivery', 'view'],
        'delivery.send' => ['shop', 'delivery', 'edit'],
        'delivery.sendBulk' => ['shop', 'delivery', 'edit'],
        'delivery.sendOne' => ['shop', 'delivery', 'edit'],
        'delivery.retry' => ['shop', 'delivery', 'edit'],
        'delivery.changeCourier' => ['shop', 'delivery', 'edit'],
        'delivery.cancelBooking' => ['shop', 'delivery', 'edit'],
        'delivery.forceCheck' => ['shop', 'delivery', 'edit'],
        'delivery.parcel.update' => ['shop', 'delivery', 'edit'],
        'delivery.parcels' => ['shop', 'delivery', 'view'],
        'delivery.entries.export' => ['shop', 'delivery', 'export'],
        'delivery.scan' => ['shop', 'delivery', 'view'],
        'delivery.scan.apply' => ['shop', 'delivery', 'edit'],
        'delivery.ledger' => ['shop', 'delivery', 'view'],
        'delivery.invoice' => ['shop', 'delivery', 'view'],
        'delivery.invoice.preview' => ['shop', 'delivery', 'edit'],
        'delivery.invoice.confirm' => ['shop', 'delivery', 'edit'],
        'delivery.payments.propose' => ['shop', 'delivery', 'edit'],
        'delivery.payments.store' => ['shop', 'delivery', 'edit'],
        'delivery.pull' => ['shop', 'delivery', 'edit'],
        'delivery.allocations.dispute' => ['shop', 'delivery', 'edit'],

        // ------------------------------------------------ shop: finance
        'finance.dashboard' => ['shop', 'finance', 'view'],
        'finance.accounts' => ['shop', 'finance', 'view'],
        'finance.accounts.store' => ['shop', 'finance', 'edit'],
        'finance.accounts.update' => ['shop', 'finance', 'edit'],
        'finance.accounts.destroy' => ['shop', 'finance', 'delete'],
        'finance.preferences.precision' => ['shop', 'finance', 'view'],
        'finance.wizard.dismiss' => ['shop', 'finance', 'edit'],
        'finance.transactions.store' => ['shop', 'finance', 'edit'],
        'finance.transactions.void' => ['shop', 'finance', 'edit'],
        'finance.transactions.update' => ['shop', 'finance', 'edit'],
        'finance.ie' => ['shop', 'finance', 'view'],
        'finance.ie.export' => ['shop', 'finance', 'export'],
        'finance.categories.store' => ['shop', 'finance', 'edit'],
        'finance.categories.update' => ['shop', 'finance', 'edit'],
        'finance.categories.delete' => ['shop', 'finance', 'delete'],
        'finance.cashflow' => ['shop', 'finance', 'view'],
        'finance.closeMonth' => ['shop', 'finance', 'edit'],
        'finance.dailyClose' => ['shop', 'finance', 'edit'],
        'finance.payoutTask' => ['shop', 'finance', 'edit'],

        // ------------------------------------------------ shop: purchase
        'purchase.dashboard' => ['shop', 'purchase', 'view'],
        'purchases.index' => ['shop', 'purchase', 'view'],
        'purchases.create' => ['shop', 'purchase', 'edit'], // create form rides edit tick, like orders/products
        'purchases.store' => ['shop', 'purchase', 'edit'],
        'purchases.quick' => ['shop', 'purchase', 'view'],
        'purchases.quick.store' => ['shop', 'purchase', 'edit'],
        'purchases.receive' => ['shop', 'purchase', 'view'],
        'purchases.receive.store' => ['shop', 'purchase', 'edit'],
        'purchases.pay' => ['shop', 'purchase', 'edit'],
        'purchases.show' => ['shop', 'purchase', 'view'],
        'purchases.voucher' => ['shop', 'purchase', 'view'],
        'purchases.destroy' => ['shop', 'purchase', 'delete'],
        'suppliers.index' => ['shop', 'purchase', 'view'],
        'suppliers.show' => ['shop', 'purchase', 'view'],
        'suppliers.store' => ['shop', 'purchase', 'edit'],
        'suppliers.update' => ['shop', 'purchase', 'edit'],
        'suppliers.destroy' => ['shop', 'purchase', 'delete'],
        'suppliers.pay' => ['shop', 'purchase', 'edit'],

        // ------------------------------------------------ shop: hrm
        'hrm.dashboard' => ['shop', 'hrm', 'view'],
        // Own attendance and leave stay open to every staff member of
        // the shop (selfService), exactly as the old SELF_SERVICE list.
        'hrm.attendance' => ['shop', 'hrm', 'view', ['selfService']],
        'hrm.attendance.export' => ['shop', 'hrm', 'export'],
        'hrm.checkin' => ['shop', 'hrm', 'edit', ['selfService']],
        'hrm.checkout' => ['shop', 'hrm', 'edit', ['selfService']],
        'hrm.break' => ['shop', 'hrm', 'edit', ['selfService']],
        'hrm.leaves.apply' => ['shop', 'hrm', 'edit', ['selfService']],
        'hrm.leaves.decide' => ['shop', 'hrm', 'edit'],
        'hrm.departments' => ['shop', 'hrm', 'view'],
        'hrm.departments.store' => ['shop', 'hrm', 'edit'],
        'hrm.departments.update' => ['shop', 'hrm', 'edit'],
        'hrm.departments.destroy' => ['shop', 'hrm', 'delete'],
        'hrm.sops.store' => ['shop', 'hrm', 'edit'],
        'hrm.sops.update' => ['shop', 'hrm', 'edit'],
        'hrm.sops.destroy' => ['shop', 'hrm', 'delete'],
        'hrm.shifts.store' => ['shop', 'hrm', 'edit'],
        'hrm.shifts.update' => ['shop', 'hrm', 'edit'],
        'hrm.shifts.destroy' => ['shop', 'hrm', 'delete'],
        'hrm.shifts.assign' => ['shop', 'hrm', 'edit'],
        'hrm.settings' => ['shop', 'hrm', 'view'],
        'hrm.settings.update' => ['shop', 'hrm', 'edit'],
        'hrm.holidays.store' => ['shop', 'hrm', 'edit'],
        'hrm.holidays.destroy' => ['shop', 'hrm', 'delete'],
        'hrm.payroll' => ['shop', 'hrm', 'view'],
        'hrm.payroll.build' => ['shop', 'hrm', 'edit'],
        'hrm.payroll.items.update' => ['shop', 'hrm', 'edit'],
        'hrm.payroll.pay' => ['shop', 'hrm', 'edit'],
        'hrm.payroll.void' => ['shop', 'hrm', 'edit'],

        // ------------------------------------------------ shop: marketing + growth
        'marketing.overview' => ['shop', 'marketing', 'view'],
        'marketing.customers' => ['shop', 'marketing', 'view'],
        'marketing.optOut.store' => ['shop', 'marketing', 'edit'],
        'marketing.optOut.destroy' => ['shop', 'marketing', 'delete'],
        'marketing.coupons' => ['shop', 'marketing', 'view'],
        'marketing.coupons.store' => ['shop', 'marketing', 'edit'],
        'marketing.coupons.update' => ['shop', 'marketing', 'edit'],
        'marketing.coupons.destroy' => ['shop', 'marketing', 'delete'],
        'marketing.audiences.store' => ['shop', 'marketing', 'edit'],
        'marketing.audiences.destroy' => ['shop', 'marketing', 'delete'],
        'marketing.report.export' => ['shop', 'marketing', 'view'],
        'marketing.growth.audits.store' => ['shop', 'marketing', 'edit'],
        'marketing.automation' => ['shop', 'marketing', 'view'],
        'marketing.flows.save' => ['shop', 'marketing', 'edit'],
        'marketing.templates.store' => ['shop', 'marketing', 'edit'],
        'marketing.templates.update' => ['shop', 'marketing', 'edit'],
        'marketing.templates.delete' => ['shop', 'marketing', 'delete'],
        'marketing.sms' => ['shop', 'marketing', 'view'],
        'marketing.sms.estimate' => ['shop', 'marketing', 'view'],
        'marketing.sms.suggestCopy' => ['shop', 'marketing', 'view'],
        'marketing.sms.festivalDrafts' => ['shop', 'marketing', 'edit'],
        'marketing.sms.send' => ['shop', 'marketing', 'edit'],
        'marketing.campaigns.pause' => ['shop', 'marketing', 'edit'],
        'marketing.campaigns.resume' => ['shop', 'marketing', 'edit'],
        'marketing.campaigns.cancel' => ['shop', 'marketing', 'edit'],
        'marketing.campaigns.show' => ['shop', 'marketing', 'view'],
        'marketing.campaigns.reasons' => ['shop', 'marketing', 'edit'],
        'marketing.campaigns.reasons.suggest' => ['shop', 'marketing', 'view'],
        'marketing.campaigns.followUp' => ['shop', 'marketing', 'edit'],
        'marketing.report' => ['shop', 'marketing', 'view'],
        'marketing.report.window' => ['shop', 'marketing', 'edit'],
        'marketing.growth' => ['shop', 'marketing', 'view'],
        'marketing.growth.summary' => ['shop', 'marketing', 'view'],
        'marketing.growth.tasks' => ['shop', 'marketing', 'view'],
        'marketing.growth.tasks.status' => ['shop', 'marketing', 'edit'],
        'marketing.growth.tasks.customers' => ['shop', 'marketing', 'view'],
        'marketing.growth.tasks.drafts' => ['shop', 'marketing', 'edit'],
        'marketing.growth.tasks.calls' => ['shop', 'marketing', 'edit'],
        'marketing.growth.why' => ['shop', 'marketing', 'view'],

        // ------------------------------------------------ shop: work inbox
        'workinbox.home' => ['shop', 'workinbox', 'view'],
        'workinbox.control' => ['shop', 'workinbox', 'view'],
        'workinbox.my' => ['shop', 'workinbox', 'view'],
        'workinbox.settings' => ['shop', 'workinbox', 'view'],
        'workinbox.settings.save' => ['shop', 'workinbox', 'edit'],
        'workinbox.tasks.store' => ['shop', 'workinbox', 'edit'],
        'workinbox.tasks.bulkDone' => ['shop', 'workinbox', 'edit'],
        'workinbox.tasks.start' => ['shop', 'workinbox', 'edit'],
        'workinbox.tasks.done' => ['shop', 'workinbox', 'edit'],
        'workinbox.tasks.reopen' => ['shop', 'workinbox', 'edit'],
        'workinbox.tasks.reassign' => ['shop', 'workinbox', 'edit'],
        'workinbox.runNow' => ['shop', 'workinbox', 'edit'],

        // ------------------------------------------------ shop: task & follow-up
        'tasks.home' => ['shop', 'tasks', 'view'],
        'tasks.board' => ['shop', 'tasks', 'view'],
        'tasks.cockpit' => ['shop', 'tasks', 'view'],
        'tasks.followups' => ['shop', 'tasks', 'view'],
        'tasks.myFollowUps' => ['shop', 'tasks', 'view'],
        'tasks.performance' => ['shop', 'tasks', 'view'],
        'tasks.store' => ['shop', 'tasks', 'edit'],
        'tasks.update' => ['shop', 'tasks', 'edit'],
        'tasks.status' => ['shop', 'tasks', 'edit'],
        'tasks.destroy' => ['shop', 'tasks', 'edit'],
        'tasks.followups.store' => ['shop', 'tasks', 'edit'],
        'tasks.followups.bulkReassign' => ['shop', 'tasks', 'edit'],
        'tasks.followups.outcome' => ['shop', 'tasks', 'edit'],
        'tasks.followups.destroy' => ['shop', 'tasks', 'edit'],

        // ------------------------------------------------ shop: reports
        'reports.pl' => ['shop', 'reports', 'view'],
        'reports.pl.estimate' => ['shop', 'reports', 'edit'],
        'reports.order' => ['shop', 'reports', 'view'],
        'reports.courier' => ['shop', 'reports', 'view'],
        'reports.product' => ['shop', 'reports', 'view'],
        'reports.employee' => ['shop', 'reports', 'view'],
        'reports.call' => ['shop', 'reports', 'view', ['callCenterPack']],
        'reports.customer' => ['shop', 'reports', 'view'],
        'reports.financialPosition' => ['shop', 'reports', 'view'],
        'reports.aging' => ['shop', 'reports', 'view'],
        'reports.valuation' => ['shop', 'reports', 'view'],
        'reports.limits' => ['shop', 'reports', 'view'],
        'reports.export' => ['shop', 'reports', 'export'],

        // ------------------------------------------------ shop: inventory
        'inventory.dashboard' => ['shop', 'inventory', 'view'],
        'inventory.redirect' => ['shop', 'inventory', 'view'],
        'inventory.products' => ['shop', 'inventory', 'view'],
        // The create FORM rides the edit tick, like orders.create:
        // view-only staff keep the list, but the form whose every
        // write the server would refuse does not render for them
        // (Round 3 fix 2).
        'inventory.products.create' => ['shop', 'inventory', 'edit'],
        'inventory.products.store' => ['shop', 'inventory', 'edit'],
        'inventory.products.import' => ['shop', 'inventory', 'edit'],
        'inventory.products.export' => ['shop', 'inventory', 'export'],
        'inventory.products.template' => ['shop', 'inventory', 'export'],
        'inventory.products.update' => ['shop', 'inventory', 'edit'],
        'inventory.products.destroy' => ['shop', 'inventory', 'delete'],
        'inventory.products.copy' => ['shop', 'inventory', 'edit'],
        'inventory.products.toggle' => ['shop', 'inventory', 'edit'],
        'inventory.products.adjust' => ['shop', 'inventory', 'edit'],
        'inventory.products.purchase-history' => ['shop', 'inventory', 'view'],
        'inventory.categories.store' => ['shop', 'inventory', 'edit'],
        'inventory.categories.destroy' => ['shop', 'inventory', 'delete'],
        'inventory.brands.store' => ['shop', 'inventory', 'edit'],
        'inventory.brands.destroy' => ['shop', 'inventory', 'delete'],
        'inventory.variants.store' => ['shop', 'inventory', 'edit'],
        'inventory.variants.update' => ['shop', 'inventory', 'edit'],
        'inventory.variants.destroy' => ['shop', 'inventory', 'delete'],
        'inventory.ledger' => ['shop', 'inventory', 'view'],
        'inventory.reconcile' => ['shop', 'inventory', 'edit'],
        'inventory.branches' => ['shop', 'inventory', 'view'],
        'inventory.branches.toggleStock' => ['shop', 'inventory', 'edit'],
        'inventory.branches.store' => ['shop', 'inventory', 'edit'],
        'inventory.branches.update' => ['shop', 'inventory', 'edit'],
        'inventory.branches.destroy' => ['shop', 'inventory', 'delete'],
        'inventory.transfers.store' => ['shop', 'inventory', 'edit'],
        'inventory.transfers.update' => ['shop', 'inventory', 'edit'],
        'inventory.warranty' => ['shop', 'inventory', 'view'],
        'inventory.warranty.store' => ['shop', 'inventory', 'edit'],
        'inventory.warranty.update' => ['shop', 'inventory', 'edit'],
        'inventory.warranty.settings' => ['shop', 'inventory', 'edit'],

        // ------------------------------------------------ shop: messages + comments
        'messages.inbox' => ['shop', 'messages', 'view'],
        'messages.inbox.poll' => ['shop', 'messages', 'view'],
        'messages.products.search' => ['shop', 'messages', 'view'],
        'messages.conversations.read' => ['shop', 'messages', 'view'],
        'messages.conversations.product' => ['shop', 'messages', 'edit'],
        'messages.conversations.sendProduct' => ['shop', 'messages', 'edit'],
        'messages.conversations.summaryRegenerate' => ['shop', 'messages', 'edit'],
        'messages.handoffs' => ['shop', 'messages', 'view'],
        'messages.reply' => ['shop', 'messages', 'edit'],
        'messages.toggleAi' => ['shop', 'messages', 'edit'],
        'messages.conversations.note' => ['shop', 'messages', 'edit'],
        'messages.conversations.assign' => ['shop', 'messages', 'edit'],
        'messages.conversations.block' => ['shop', 'messages', 'edit'],
        'messages.conversations.summary' => ['shop', 'messages', 'edit'],
        'messages.conversations.aiMode' => ['shop', 'messages', 'edit'],
        'messages.conversations.deleteContact' => ['shop', 'messages', 'delete'],
        'messages.handoffs.claim' => ['shop', 'messages', 'edit'],
        'messages.handoffs.resolve' => ['shop', 'messages', 'edit'],
        'messages.drafts.approve' => ['shop', 'messages', 'edit'],
        'messages.drafts.reject' => ['shop', 'messages', 'edit'],
        'messages.activity' => ['shop', 'messages', 'view'],
        'messages.activity.correct' => ['shop', 'messages', 'edit'],
        'messages.comments' => ['shop', 'messages', 'view'],
        'messages.comments.reply' => ['shop', 'messages', 'edit'],
        'messages.comments.aiDraft' => ['shop', 'messages', 'edit'],
        'messages.comments.private' => ['shop', 'messages', 'edit'],
        'messages.comments.like' => ['shop', 'messages', 'edit'],
        'messages.comments.hide' => ['shop', 'messages', 'edit'],
        'messages.comments.done' => ['shop', 'messages', 'edit'],
        'messages.comments.destroy' => ['shop', 'messages', 'delete'],
        'messages.commentReplies.approve' => ['shop', 'messages', 'edit'],
        'messages.commentReplies.reject' => ['shop', 'messages', 'edit'],

        // ------------------------------------------------ shop: customers
        'customers.index' => ['shop', 'customers', 'view'],
        'customers.store' => ['shop', 'customers', 'edit'],
        'customers.upload' => ['shop', 'customers', 'view'],
        'customers.show' => ['shop', 'customers', 'view'],
        'customers.update' => ['shop', 'customers', 'edit'],
        'customers.destroy' => ['shop', 'customers', 'delete'],
        'customers.blacklist' => ['shop', 'customers', 'edit'],
        'customers.loyalty' => ['shop', 'customers', 'edit'],

        // ------------------------------------------------ shop: billing (owner-only key)
        'billing' => ['shop', 'billing', 'view'],
        'billing.claims.store' => ['shop', 'billing', 'edit'],
        'billing.claims.submit' => ['shop', 'billing', 'edit'],
        'billing.pay' => ['shop', 'billing', 'view'],
        'billing.pay.complete' => ['shop', 'billing', 'edit'],

        // ------------------------------------------------ shop: storefront
        'storefront.overview' => ['shop', 'storefront', 'view'],
        'storefront.state' => ['shop', 'storefront', 'view'],
        'storefront.publish' => ['shop', 'storefront', 'edit'],
        'storefront.unpublish' => ['shop', 'storefront', 'edit'],
        'storefront.reset-hosted' => ['shop', 'storefront', 'edit'],
        'storefront.edit' => ['shop', 'storefront', 'view'],
        'storefront.wizard' => ['shop', 'storefront', 'view'],
        'storefront.builder-frame' => ['shop', 'storefront', 'view'],
        'storefront.onboarding.save' => ['shop', 'storefront', 'edit'],
        'storefront.wizard.publish' => ['shop', 'storefront', 'edit'],
        'storefront.published' => ['shop', 'storefront', 'view'],
        'storefront.logo' => ['shop', 'storefront', 'edit'],
        'storefront.pages' => ['shop', 'storefront', 'view'],
        'storefront.pages.create' => ['shop', 'storefront', 'edit'],
        'storefront.pages.meta' => ['shop', 'storefront', 'edit'],
        'storefront.products' => ['shop', 'storefront', 'view'],
        'storefront.products.mode' => ['shop', 'storefront', 'edit'],
        'storefront.products.toggle' => ['shop', 'storefront', 'edit'],
        'storefront.products.featured' => ['shop', 'storefront', 'edit'],
        'storefront.products.bulk' => ['shop', 'storefront', 'edit'],
        'storefront.products.category' => ['shop', 'storefront', 'edit'],
        'storefront.ai.command' => ['shop', 'storefront', 'edit'],
        'storefront.ai.sfx' => ['shop', 'storefront', 'edit'],
        'storefront.pages.edit' => ['shop', 'storefront', 'view'],
        'storefront.pages.preview' => ['shop', 'storefront', 'view'],
        'storefront.pages.draft' => ['shop', 'storefront', 'edit'],
        'storefront.pages.publish' => ['shop', 'storefront', 'edit'],
        'storefront.pages.duplicate' => ['shop', 'storefront', 'edit'],
        'storefront.pages.pause' => ['shop', 'storefront', 'edit'],
        'storefront.pages.resume' => ['shop', 'storefront', 'edit'],
        'storefront.pages.restore' => ['shop', 'storefront', 'edit'],
        'storefront.pages.delete' => ['shop', 'storefront', 'delete'],
        'storefront.settings' => ['shop', 'storefront', 'view'],
        'storefront.settings.save' => ['shop', 'storefront', 'edit'],
        'storefront.setup' => ['shop', 'storefront', 'view'],
        // Connect Website holds shop credentials (API key, Woo
        // connection, status mapping), so it sits behind the
        // settings permission like Settings -> Website Integration
        // (owner-only key): shop owner + platform admin in view-as
        // pass, staff follow the settings rule, never storefront.
        'storefront.connect' => ['shop', 'settings', 'view'],
        'storefront.connect.key' => ['shop', 'settings', 'edit'],
        'storefront.connect.webhook' => ['shop', 'settings', 'edit'],
        'storefront.connect.test' => ['shop', 'settings', 'edit'],
        // Website integrations (Connect page sections). Credential
        // mutations are ownerOnly: API keys, the outbound webhook URL
        // and the WooCommerce connection hold shop credentials.
        'integrations.api-keys.index' => ['shop', 'storefront', 'view'],
        'integrations.api-keys.store' => ['shop', 'storefront', 'edit', ['ownerOnly']],
        'integrations.api-keys.destroy' => ['shop', 'storefront', 'delete', ['ownerOnly']],
        'integrations.webhook-settings.show' => ['shop', 'storefront', 'view'],
        'integrations.webhook-settings.update' => ['shop', 'storefront', 'edit', ['ownerOnly']],
        'integrations.webhook-settings.test' => ['shop', 'storefront', 'edit'],
        'integrations.webhook-settings.secret' => ['shop', 'storefront', 'edit', ['ownerOnly']],
        'integrations.webhook-settings.enable' => ['shop', 'storefront', 'edit'],
        'integrations.webhook-settings.disable' => ['shop', 'storefront', 'edit'],
        'integrations.woo.show' => ['shop', 'storefront', 'view'],
        'integrations.woo.events' => ['shop', 'storefront', 'view'],
        'integrations.woo.store' => ['shop', 'storefront', 'edit', ['ownerOnly']],
        'integrations.woo.auth-start' => ['shop', 'storefront', 'edit', ['ownerOnly']],
        'integrations.woo.import-history' => ['shop', 'storefront', 'edit', ['ownerOnly']],
        'integrations.woo.destroy' => ['shop', 'storefront', 'delete', ['ownerOnly']],
        'integrations.woo.status-map.show' => ['shop', 'settings', 'view'],
        'integrations.woo.status-map.update' => ['shop', 'settings', 'edit'],
        'integrations.product-mapping.index' => ['shop', 'storefront', 'view'],
        'integrations.product-mapping.search' => ['shop', 'storefront', 'view'],
        'integrations.product-mapping.match' => ['shop', 'storefront', 'edit'],
        'integrations.product-mapping.auto-match' => ['shop', 'storefront', 'edit'],
        'integrations.product-mapping.summary' => ['shop', 'storefront', 'view'],
        'integrations.connections.health' => ['shop', 'storefront', 'view'],
        'storefront.availability' => ['shop', 'storefront', 'view'],
        'storefront.subdomain.save' => ['shop', 'storefront', 'edit'],
        'storefront.branding.save' => ['shop', 'storefront', 'edit'],
        'storefront.builder.save' => ['shop', 'storefront', 'edit'],
        'storefront.images' => ['shop', 'storefront', 'edit'],
        'storefront.domains.request' => ['shop', 'storefront', 'edit'],
        'storefront.domains.verifyPrimary' => ['shop', 'storefront', 'edit'],
        'storefront.domains.removePrimary' => ['shop', 'storefront', 'delete'],
        'storefront.domains.verify' => ['shop', 'storefront', 'edit'],
        'storefront.domains.primary' => ['shop', 'storefront', 'edit'],
        'storefront.domains.remove' => ['shop', 'storefront', 'delete'],
        // Old GET pages that redirect into Store Settings / My Pages.
        'storefront.subdomain.page' => ['shop', 'storefront', 'view'],
        'storefront.branding.page' => ['shop', 'storefront', 'view'],
        'storefront.builder.page' => ['shop', 'storefront', 'view'],
        'storefront.domains.page' => ['shop', 'storefront', 'view'],
    ];

    /** Every declaration, keyed by route name (raw stored shape). */
    public static function declarations(): array
    {
        return self::MAP;
    }

    /** The normalized declaration for a route name, or null. */
    public static function for(string $name): ?array
    {
        $row = self::MAP[$name] ?? null;
        if ($row === null) {
            return null;
        }

        return [
            'context' => $row[0],
            'key' => $row[1] ?? null,
            'tick' => $row[2] ?? null,
            'flags' => $row[3] ?? [],
        ];
    }

    /**
     * Owner-level inside a shop: the marked owner (ধাপ ১), or a
     * business user carrying the shop-admin role string (the legacy
     * owner shape StaffRolesController's own owner rule accepts).
     * Platform admins are handled separately by callers.
     */
    public static function isOwnerLevel(User $user): bool
    {
        return $user->isShopOwner()
            || ($user->business_id !== null && $user->role === 'admin');
    }

    /**
     * Shop-context routes that Platform Admin genuinely uses on his own
     * Platform panel even when cross-panel dev access (`SIMULATION_MODE`) is OFF.
     * Every other shop-context route returns 403 for Platform Admin when locked down.
     */
    private const PLATFORM_SHARED_ROUTES = [
        'dashboard',
        'dashboard.earnings',
        'dashboard.stock',
        'settings',
        'settings.cacheClear',
    ];

    /**
     * Module key -> sidebar menu label map used to enforce Admin's
     * "Seller Menu Access" (`business.{id}.hidden_menus`) server-side in PermissionGate.
     * `dashboard` and `settings` are intentionally excluded so they can never be locked out.
     */
    private const MODULE_KEY_TO_MENU_LABEL = [
        'orders' => 'Orders',
        'delivery' => 'Delivery',
        'inventory' => 'Inventory',
        'messages' => 'Messages',
        'purchase' => 'Purchase',
        'tasks' => 'Task & Follow-up',
        'callcenter' => 'Call Center',
        'workinbox' => 'Work Inbox',
        'ads' => 'Ads',
        'marketing' => 'Marketing',
        'customers' => 'Customers',
        'storefront' => 'Storefront',
        'hrm' => 'HRM',
        'finance' => 'Finance',
        'reports' => 'Reports',
        'billing' => 'Points & Billing',
    ];

    /**
     * True when Platform Admin has disabled this module for the given shop
     * via Seller Menu Access (`business.{id}.hidden_menus`).
     */
    public static function isModuleHiddenForBusiness(int $businessId, string $moduleKey): bool
    {
        $label = self::MODULE_KEY_TO_MENU_LABEL[$moduleKey] ?? null;
        if ($label === null || $businessId <= 0 || ! Schema::hasTable('settings')) {
            return false;
        }
        $hidden = (array) app(\App\Services\SettingsService::class)->get('business.'.$businessId.'.hidden_menus', []);

        return in_array($label, $hidden, true);
    }

    /**
     * The pure permission decision for one declaration (or route
     * name). Gate-level policies that are NOT permissions — approval
     * pending, zero balance, check-in, TOTP — live in their own
     * middleware and are not decided here.
     */
    public static function allows(User $user, array|string $declaration, ?string $routeName = null): bool
    {
        if (is_string($declaration)) {
            $routeName = $declaration;
            $declaration = self::for($declaration);
            if ($declaration === null) {
                return false;
            }
        }

        return match ($declaration['context']) {
            'public', 'account' => true,
            'platform' => $user->isPlatformAdmin(),
            'shop' => self::allowsShop($user, $declaration, $routeName),
            default => false,
        };
    }

    private static function allowsShop(User $user, array $declaration, ?string $routeName = null): bool
    {
        if ($user->isPlatformAdmin()) {
            // Owner rule (2026-12-26): Platform Admin has full access to all
            // seller modules directly (in his own ADMIN_SHOP) as well as via
            // View-as-Seller in production too. Sellers remain strictly 403
            // on all platform/admin routes.
            return true;
        }
        if (! $user->business_id) {
            return false; // gap G-E: no shop, no shop surface
        }
        // Pack-feature gate (owner order 2026-12-08): the Call Center
        // module exists for a shop only when the shop's current pack
        // includes it. This one check gates the menu item (via
        // canViewModule) and every callcenter.* route at once, for
        // owners and staff alike.
        if ((($declaration['key'] ?? null) === 'callcenter' || in_array('callCenterPack', $declaration['flags'] ?? [], true))
            && ! app(\App\Services\PlanFeatureService::class)->businessHas((int) $user->business_id, 'call_center')) {
            return false;
        }
        if (self::isOwnerLevel($user)) {
            return true;
        }
        if (in_array('selfService', $declaration['flags'], true)) {
            return true;
        }
        if (in_array('ownerOnly', $declaration['flags'], true)) {
            return false;
        }
        $key = $declaration['key'];
        if ($key === null) {
            return false;
        }
        // Note N2: owner-only keys are never satisfied by a stored
        // list or a role — owner-level users already returned above.
        if (RolePermissions::isOwnerOnly($key)) {
            return false;
        }
        // Active Call Center staff (added by the owner in Step 3) automatically
        // qualify for Call Center staff routes; owner-only routes remain gated by CallCenterSetupGate.
        if ($key === 'callcenter'
            && Schema::hasTable('call_staff')
            && \App\Models\CallStaff::where('business_id', $user->business_id)
                ->where('user_id', $user->id)
                ->where('is_active', true)
                ->exists()) {
            return true;
        }

        $ticks = RolePermissions::ticksFor($user);

        return ! empty($ticks[$key][$declaration['tick'] ?? 'view']);
    }

    /** May this user open the module at all (its view tick)? */
    public static function canViewModule(User $user, string $key): bool
    {
        return self::allows($user, ['context' => 'shop', 'key' => $key, 'tick' => 'view', 'flags' => []]);
    }


    /**
     * The sidebar structure, in the exact shape the shell renders.
     * 'key' is the module key that filters the item (the old client
     * MODKEY map, now server-side); an item without a key is shell
     * chrome for every signed-in user. Children ride with their
     * parent, as they always have. The Settings and HRM children and
     * the Platform section are assembled in menuFor() because they
     * depend on the user; the Storefront children are the defaults —
     * the shell still replaces them with the server-computed sfMenu
     * state and adds All Storefronts for platform admins.
     */
    private const MENU = [
        ['sec' => null, 'items' => [
            ['label' => 'Dashboard', 'icon' => 'grid', 'href' => '/dashboard', 'key' => 'dashboard'],
        ]],
        ['sec' => 'Operations', 'items' => [
            ['label' => 'Orders', 'icon' => 'box', 'href' => '/orders', 'key' => 'orders', 'children' => [
                ['label' => 'New Order', 'href' => '/orders/create'],
                ['label' => 'Order List', 'href' => '/orders', 'badgeKey' => 'orders_list'],
                ['label' => 'POS Orders', 'href' => '/orders/pos'],
                ['label' => 'Auto Pick Orders', 'href' => '/orders/autopick'],
                ['label' => 'Auto Call Center', 'href' => '/orders/autocall'],
                ['label' => 'Order Block List', 'href' => '/orders/block-list'],
                ['label' => 'Preorders', 'href' => '/orders/preorders'],
            ]],
            ['label' => 'POS', 'icon' => 'cart', 'href' => '/pos', 'key' => 'orders'],
            ['label' => 'Delivery', 'icon' => 'truck', 'href' => '/delivery/ready', 'key' => 'delivery', 'children' => [
                ['label' => 'Ready to Ship', 'href' => '/delivery/ready', 'badgeKey' => 'delivery_ready'],
                ['label' => 'Courier Management', 'href' => '/delivery/parcels'],
                ['label' => 'Courier Ledger', 'href' => '/delivery/ledger'],
            ]],
            ['label' => 'Inventory', 'icon' => 'layers', 'href' => '/inventory/dashboard', 'key' => 'inventory', 'children' => [
                ['label' => 'Inventory Dashboard', 'href' => '/inventory/dashboard'],
                ['label' => 'Products', 'href' => '/inventory/products'],
                ['label' => 'Stock Ledger', 'href' => '/inventory/ledger'],
                ['label' => 'Branches', 'href' => '/inventory/branches'],
                ['label' => 'Warranty', 'href' => '/inventory/warranty'],
            ]],
            ['label' => 'Messages', 'icon' => 'chat', 'href' => '/messages/inbox', 'key' => 'messages', 'children' => [
                ['label' => 'Inbox', 'href' => '/messages/inbox', 'badgeKey' => 'messages_inbox', 'badgeTitle' => 'AI drafts waiting for your approval'],
                ['label' => 'Comments', 'href' => '/messages/comments'],
                ['label' => 'AI Activity', 'href' => '/messages/activity'],
                ['label' => 'AI Auto Reply', 'href' => '/settings?group=ai'],
            ]],
            ['label' => 'Purchase', 'icon' => 'cart', 'href' => '/purchase', 'key' => 'purchase', 'children' => [
                ['label' => 'Purchase Dashboard', 'href' => '/purchase'],
                ['label' => 'Purchases', 'href' => '/purchases', 'badgeKey' => 'purchases_toreceive'],
                ['label' => 'Suppliers', 'href' => '/suppliers'],
            ]],
            ['label' => 'Task & Follow-up', 'icon' => 'check', 'href' => '/tasks/board', 'key' => 'tasks', 'children' => [
                ['label' => 'Task Board', 'href' => '/tasks/board'],
                ['label' => 'Agent Cockpit', 'href' => '/tasks/cockpit'],
                ['label' => 'Follow-up Management', 'href' => '/tasks/follow-ups'],
                ['label' => 'My Follow-ups', 'href' => '/tasks/my-follow-ups'],
                ['label' => 'Follow-up Performance', 'href' => '/tasks/performance'],
            ]],
            ['label' => 'Call Center', 'icon' => 'phone', 'href' => '/call-center/dashboard', 'key' => 'callcenter', 'children' => [
                ['label' => 'Call Dashboard', 'href' => '/call-center/dashboard'],
                ['label' => 'Order Calls', 'href' => '/call-center/orders'],
                ['label' => 'Missed Calls', 'href' => '/call-center/missed', 'badgeKey' => 'callcenter_missed'],
                ['label' => 'Call History', 'href' => '/call-center/history'],
                ['label' => 'Reports', 'href' => '/call-center/report'],
                ['label' => 'Call Setup', 'href' => '/call-center/setup'],
            ]],
            ['label' => 'Work Inbox', 'icon' => 'inbox', 'href' => '/work-inbox/control', 'key' => 'workinbox', 'children' => [
                ['label' => 'Work Control', 'href' => '/work-inbox/control', 'badgeKey' => 'work_control'],
                ['label' => 'Settings', 'href' => '/work-inbox/settings'],
            ]],
        ]],
        ['sec' => 'Growth', 'items' => [
            ['label' => 'Ads', 'icon' => 'chart', 'href' => '/ads', 'key' => 'ads', 'children' => [
                ['label' => 'Dashboard', 'href' => '/ads'],
                ['label' => 'Meta Ads', 'href' => '/ads/meta'],
                ['label' => 'Add spend manually', 'href' => '/ads/record-spend'],
                ['label' => 'Ad Profit', 'href' => '/ads/ad-profit'],
                ['label' => 'TikTok', 'href' => '/ads/tiktok'],
                ['label' => 'Google', 'href' => '/ads/google'],
            ]],
            ['label' => 'Marketing', 'icon' => 'megaphone', 'href' => '/marketing/sms', 'key' => 'marketing', 'children' => [
                ['label' => 'Send SMS', 'href' => '/marketing/sms'],
                ['label' => 'Coupons', 'href' => '/marketing/coupons'],
                ['label' => 'Automatic SMS', 'href' => '/marketing'],
                ['label' => 'Sales Growth', 'href' => '/marketing/growth'],
                ['label' => 'SMS Report', 'href' => '/marketing/report'],
            ]],
            ['label' => 'Customers', 'icon' => 'users', 'href' => '/customers', 'key' => 'customers'],
            ['label' => 'Storefront', 'icon' => 'store', 'href' => '/storefront', 'key' => 'storefront', 'children' => [
                ['label' => 'Overview', 'href' => '/storefront'],
                ['label' => 'My Pages', 'href' => '/storefront/pages'],
                ['label' => 'Store Settings', 'href' => '/storefront/settings'],
            ]],
        ]],
        ['sec' => 'Business Control', 'items' => [
            ['label' => 'HRM', 'icon' => 'briefcase', 'href' => '/hrm', 'key' => 'hrm', 'children' => [
                ['label' => 'HR Dashboard', 'href' => '/hrm'],
                ['label' => 'Attendance', 'href' => '/hrm/attendance'],
                ['label' => 'Departments & SOP', 'href' => '/hrm/departments'],
                ['label' => 'HR Settings', 'href' => '/hrm/settings'],
            ]],
            ['label' => 'Finance', 'icon' => 'wallet', 'href' => '/finance', 'key' => 'finance', 'children' => [
                ['label' => 'Finance Dashboard', 'href' => '/finance'],
                ['label' => 'Accounts & Bank', 'href' => '/finance/accounts'],
                ['label' => 'Income & Expense', 'href' => '/finance/income-expense'],
                ['label' => 'Cash Flow', 'href' => '/finance/cash-flow'],
            ]],
            // Note 27: Single Reports menu item — clicking opens /reports with all report tabs inside
            ['label' => 'Reports', 'icon' => 'report', 'href' => '/reports', 'key' => 'reports'],
            ['label' => 'Points & Billing', 'icon' => 'wallet', 'href' => '/billing', 'key' => 'billing'],
            ['label' => 'Settings', 'icon' => 'gear', 'href' => '/settings', 'key' => 'settings', 'settings' => true, 'children' => []],
            ['label' => 'Support', 'icon' => 'help', 'href' => '/module/support', 'children' => ['Help Center', 'Updates']],
        ]],
    ];

    /**
     * The navigation for one user, in one of three contexts (ধাপ ৩):
     *
     *  - platform: a platform admin who is not viewing a shop gets
     *    the platform menu ONLY (Platform Home, Sellers, All
     *    Storefronts, the platform Settings groups) and no topbar
     *    actions - shop pages are not offered in platform context.
     *  - view: a platform admin inside a shop (view-as-seller) gets
     *    that shop's full menu, read-only: no Platform section (the
     *    banner's Exit is the way back), no topbar actions, and the
     *    Settings children lose the platform groups and Staff & Roles.
     *  - shop: everyone else - the permission-filtered shop menu, as
     *    before. The topbar switches follow the same declarations.
     *
     * Quick Search derives its index from these same sections, so a
     * page the user cannot open is never offered (gap G-I / G-J).
     */
    public static function menuFor(User $user, ?int $viewAsBusinessId = null): array
    {
        if ($user->isPlatformAdmin()) {
            if ($viewAsBusinessId !== null) {
                return [
                    'sections' => self::shopSections($user, $viewAsBusinessId, 'view'),
                    'topbar' => ['new_order' => false, 'order_list' => false, 'send_message' => false],
                ];
            }

            return self::platformMenu($user);
        }

        return [
            'sections' => self::shopSections($user, $user->business_id ? (int) $user->business_id : null, 'shop'),
            'topbar' => [
                'new_order' => self::allows($user, 'orders.create'),
                'order_list' => self::allows($user, 'orders.index'),
                'send_message' => self::allows($user, 'messages.inbox'),
            ],
        ];
    }

    /** The platform shell's menu (ধাপ ৩ prep map section 3.3). */
    private static function platformMenu(User $user): array
    {
        $sections = [
            ['sec' => null, 'items' => [
                ['label' => 'Platform Home', 'icon' => 'grid', 'href' => '/dashboard'],
            ]],
            ['sec' => 'Platform', 'items' => [
                ['label' => 'Sellers', 'icon' => 'users', 'href' => '/admin', 'children' => [
                    ['label' => 'Seller Dashboard', 'href' => '/admin'],
                    ['label' => 'All Sellers', 'href' => '/admin/sellers'],
                    ['label' => 'Seller Verification', 'href' => '/admin/claims', 'badgeKey' => 'sellers_pending'],
                ]],
                ['label' => 'All Storefronts', 'icon' => 'store', 'href' => '/admin/storefronts'],
                ['label' => 'Call Center', 'icon' => 'phone', 'href' => '/admin/call-center', 'children' => [
                    ['label' => 'Overview', 'href' => '/admin/call-center'],
                    ['label' => 'Approvals', 'href' => '/admin/call-center/approvals', 'badgeKey' => 'callcenter_pending_payments'],
                    ['label' => 'Seller Accounts', 'href' => '/admin/call-center/sellers'],
                    ['label' => 'Number Stock', 'href' => '/admin/call-center/number-stock'],
                    ['label' => 'Packages & Pricing', 'href' => '/admin/call-center/packages-pricing'],
                    ['label' => 'Usage Reports', 'href' => '/admin/call-center/usage-reports'],
                    ['label' => 'Contact Leads', 'href' => '/admin/call-center/contact-leads', 'badgeKey' => 'callcenter_new_leads'],
                    ['label' => 'Activity Log', 'href' => '/admin/call-center/activity-log'],
                ]],
                ['label' => 'Settings', 'icon' => 'gear', 'href' => '/settings', 'settings' => true, 'children' => []],
            ]],
        ];

        // Owner rule (2026-12-26): Platform Admin sees BOTH Platform menus
        // and ALL Seller menus in production just like simulation (his own
        // isolated ADMIN_SHOP), deduplicating Call Center and Settings.
        $shopSecs = self::shopSections(
            $user,
            $user->business_id ? (int) $user->business_id : (\App\Support\ShopContext::adminShopId() ?: null),
            'shop',
        );
        $shopCallChildren = [];
        $dedupedShopSecs = [];
        foreach ($shopSecs as $sec) {
            $kept = [];
            foreach ($sec['items'] as $it) {
                if (($it['label'] ?? '') === 'Call Center') {
                    $shopCallChildren = $it['children'] ?? [];
                    continue;
                }
                if (! empty($it['settings']) && ($it['label'] ?? '') === 'Settings') {
                    continue;
                }
                $kept[] = $it;
            }
            if ($kept !== []) {
                $dedupedShopSecs[] = ['sec' => $sec['sec'], 'items' => $kept];
            }
        }
        foreach ($sections[1]['items'] as &$pItem) {
            if (($pItem['label'] ?? '') === 'Call Center' && $shopCallChildren !== []) {
                $existingHrefs = array_column($pItem['children'] ?? [], 'href');
                foreach ($shopCallChildren as $sc) {
                    if (empty($sc['href']) || ! in_array($sc['href'], $existingHrefs, true)) {
                        $pItem['children'][] = $sc;
                    }
                }
            }
        }
        unset($pItem);

        return [
            'sections' => array_merge($sections, $dedupedShopSecs),
            'topbar' => ['new_order' => false, 'order_list' => false, 'send_message' => false],
        ];
    }

    /**
     * The shop menu sections, filtered by the user's module ticks.
     * $payrollBiz is the shop whose payroll switch adds the Payroll
     * child (the user's own shop, or the viewed shop in view mode);
     * $context picks the Settings children variant.
     */
    private static function shopSections(User $user, ?int $payrollBiz, string $context): array
    {
        $payrollOn = $payrollBiz && Schema::hasTable('settings')
            && (bool) app(\App\Services\SettingsService::class)->get('hr.'.$payrollBiz.'.payroll_enabled', false);

        // Pack-feature gate for call-center children that ride under
        // other modules (owner order 2026-12-08): when a real shop is
        // in scope and its pack has no Call Center, the Auto Call
        // Center (under Orders) and Call Center Report (under
        // Reports) children are stripped. No shop in scope (the
        // platform admin's own full menu) keeps everything.
        $scopedBiz = $context === 'view' ? $payrollBiz : $user->business_id;
        // Never for the platform admin: in view-as he keeps every
        // menu even when that seller's pack has no Call Center.
        $stripCallChildren = ! $user->isPlatformAdmin() && $scopedBiz !== null
            && ! app(\App\Services\PlanFeatureService::class)->businessHas((int) $scopedBiz, 'call_center');

        $sections = [];
        foreach (self::MENU as $section) {
            $items = [];
            foreach ($section['items'] as $item) {
                if (isset($item['key']) && ! self::canViewModule($user, $item['key'])) {
                    continue;
                }
                if ($stripCallChildren && ! empty($item['children'])) {
                    $item['children'] = array_values(array_filter(
                        $item['children'],
                        fn ($c) => ! in_array($c['href'] ?? '', ['/orders/autocall', '/reports/call'], true)
                    ));
                }
                if ($item['label'] === 'Call Center' && $scopedBiz !== null && Schema::hasTable('call_accounts')) {
                    $setupSvc = app(\App\Services\CallCenter\SetupStateService::class);
                    $actorSvc = app(\App\Services\CallCenter\CallActor::class);
                    $bizInt = (int) $scopedBiz;
                    $isShopOwner = $user->isPlatformAdmin() || $actorSvc->isOwner($user, $bizInt);
                    $complete = $setupSvc->isComplete($bizInt);

                    if ($isShopOwner) {
                        $item['children'] = $setupSvc->sidebarChildren($user, $bizInt);
                        $item['href'] = ($complete || $user->isPlatformAdmin()) ? '/call-center/dashboard' : '/call-center/setup';
                    } elseif (! $complete) {
                        $item['children'] = [['note' => 'Menu opens after the owner finishes setup']];
                        $item['href'] = '/call-center/orders';
                    } elseif ($actorSvc->isActiveCallStaff($user, $bizInt)) {
                        $item['children'] = $setupSvc->sidebarChildren($user, $bizInt);
                        $item['href'] = '/call-center/orders';
                    } else {
                        continue;
                    }
                }
                if ($item['label'] === 'HRM' && $payrollOn) {
                    $item['children'][] = ['label' => 'Payroll', 'href' => '/hrm/payroll'];
                }
                if (! empty($item['settings'])) {
                    // Settings renders as a direct link into Settings Studio
                    // (which owns its own refactored secondary sidebar).
                    $item['children'] = [];
                }
                unset($item['key']);
                $items[] = $item;
            }
            if ($items !== []) {
                $sections[] = ['sec' => $section['sec'], 'items' => $items];
            }
        }

        return $sections;
    }

    /** Settings sub-menu groups, per context (synced 1:1 with refactored Settings Studio). */
    private static function settingsChildren(User $user, string $context = 'shop'): array
    {
        if ($context === 'platform') {
            return [
                ['label' => 'Platform Control Studio', 'g' => 'home'],
                ['label' => 'Seller Packages & Pricing', 'g' => 'packages'],
                ['label' => 'Seller Menu Access', 'g' => 'platform_features'],
                ['label' => 'AI Integration', 'g' => 'platform_ai'],
                ['label' => 'Meta Webhook & Channels', 'g' => 'api', 't' => 'channels'],
                ['label' => 'Platform Payment Gateway', 'g' => 'gateway'],
                ['label' => 'Service Rates & Quotas', 'g' => 'platform_services'],
                ['label' => 'Audit Log', 'href' => '/admin/audit-log'],
            ];
        }

        $children = [
            ['label' => 'Settings Dashboard', 'g' => 'home'],
            ['label' => 'Connect Accounts', 'g' => 'api'],
            ['label' => 'Payment Gateway', 'g' => 'gateway'],
            ['label' => 'PBX & Auto Call', 'g' => 'pbx'],
            ['label' => 'Business & Merchant', 'g' => 'business'],
            ['label' => 'AI & Auto Reply', 'g' => 'ai'],
            ['label' => 'Templates', 'g' => 'calls', 't' => 'templates'],
        ];
        if ($context === 'view') {
            if ($user->isPlatformAdmin()) {
                $children[] = ['label' => 'Staff & Roles', 'g' => 'staff'];
            }

            return $children;
        }
        // Staff & Roles follows StaffRolesController::canManage:
        // platform admin in his own shop, marked shop owner, or shop admin. Staff never.
        if ($user->isPlatformAdmin() || $user->isShopOwner()
            || ($user->role === 'admin' && $user->business_id)) {
            $children[] = ['label' => 'Staff & Roles', 'g' => 'staff'];
        }

        return $children;
    }
}
