<?php

use App\Http\Controllers\Auth\TotpController;
use App\Http\Controllers\ExternalOrderController;
use App\Http\Controllers\WebhookController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrderToolsController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SettingsController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    // Signed-in users keep the old behaviour (straight to the dashboard);
    // guests get the small public front page (legal name/address for
    // Meta Business Verification + a login button).
    if (auth()->check()) {
        return redirect()->route('dashboard');
    }

    return app(\App\Http\Controllers\LandingController::class)->index();
})->name('landing');

// Public: language switch (en|bn), same pattern as TPDA e-Sheba.
Route::post('/locale/{locale}', [LocaleController::class, 'switch'])
    ->whereIn('locale', ['en', 'bn'])
    ->name('locale.switch');

// Friendly shortcuts: the login lives at /admin/login and the inbox at
// /messages/inbox — the short forms people type should land there too
// instead of 404ing.
Route::redirect('/login', '/admin/login')->name('login.redirect');
Route::redirect('/messages', '/messages/inbox')->name('messages.redirect');

// Fail-closed local-only dev login (Step 2.2):
// Runs ONLY when APP_ENV=local AND DEV_LOGIN_ENABLED=true AND host is
// localhost/127.0.0.1. Always returns 404 on simulation, production, and
// whenever the explicit flag is off.
Route::get('/dev-login/{role}', function (\Illuminate\Http\Request $request, string $role) {
    abort_unless(
        app()->environment('local')
        && (bool) config('app.dev_login_enabled', false)
        && in_array($request->getHost(), ['localhost', '127.0.0.1'], true),
        404
    );

    if ($role === 'admin') {
        // Same account PlatformSeeder creates. Never re-hash password if it already
        // matches, or AuthenticateSession will log out every other active browser session.
        $user = \App\Models\User::firstOrNew(['email' => 'platform@skaleup.test']);
        $user->fill([
            'name' => 'Abu Sufian (Platform)',
            'business_id' => null,
            'is_platform_admin' => true,
            'role' => 'admin',
        ]);
        if (! $user->exists || ! \Illuminate\Support\Facades\Hash::check('password', (string) $user->password)) {
            $user->password = 'password';
        }
        $user->save();
    } else {
        // Same account + shop DatabaseSeeder / OrdersSeeder create.
        $biz = \App\Models\Business::firstOrCreate(
            ['public_id' => 'demo-shop'],
            ['name' => 'Demo Shop'],
        );
        if ($biz->status !== 'approved') {
            $biz->forceFill(['status' => 'approved', 'approved_at' => now()])->save();
        }
        $user = \App\Models\User::firstOrNew(['email' => 'admin@skaleup.test']);
        $user->fill([
            'name' => 'Abu Sufian',
            'business_id' => $biz->id,
            'is_platform_admin' => false,
            'is_owner' => true,
            'role' => 'admin',
        ]);
        if (! $user->exists || ! \Illuminate\Support\Facades\Hash::check('password', (string) $user->password)) {
            $user->password = 'password';
        }
        $user->save();
    }
    $user->forceFill(['totp_secret' => null, 'totp_confirmed_at' => null,
        'email_verified_at' => now()])->save();

    \Illuminate\Support\Facades\Auth::login($user);
    $request->session()->regenerate();

    return redirect()->route('dashboard');
})->whereIn('role', ['admin', 'seller'])->name('dev-login');

// Public pricing page (M19) — renders live from the point packs.
Route::get('/pricing', [\App\Http\Controllers\PricingController::class, 'index'])->name('pricing');

// Courier logos: the design asks for /images/courier/{name}.webp, but the
// real courier marks we can ship through Git are SVG text files in
// public/images/courier/. Serve the exact path the design already uses,
// with the true SVG content type - no design change, no broken image.
Route::get('/images/courier/{courier}.webp', [\App\Http\Controllers\DeliveryController::class, 'courierLogo'])
    ->whereIn('courier', ['pathao', 'steadfast', 'carrybee', 'paperfly', 'redx', 'ecourier'])
    ->name('courier.logo');

// Public privacy policy (final production version, owner 2026-12-12).
Route::get('/privacy-policy', fn () => Inertia::render('PrivacyPolicy'))->name('privacy-policy');

// M18 Storefront — public shop endpoints. These only work on a tenant
// host (ResolveStorefrontHost attaches the storefront); on the platform
// host they 404 in the controller.
Route::get('/p/{product}', [\App\Http\Controllers\StorefrontPublicController::class, 'product'])->whereNumber('product')->name('sf.product');
Route::post('/order', [\App\Http\Controllers\StorefrontPublicController::class, 'order'])->middleware('throttle:30,1')->name('sf.order');
Route::get('/order-success/{invoice}', [\App\Http\Controllers\StorefrontPublicController::class, 'success'])->name('sf.success');
Route::get('/order-invoice/{invoice}', [\App\Http\Controllers\StorefrontPublicController::class, 'invoice'])->name('sf.invoice');
Route::get('/track', [\App\Http\Controllers\StorefrontPublicController::class, 'trackForm'])->name('sf.track');
Route::post('/track', [\App\Http\Controllers\StorefrontPublicController::class, 'trackOrder'])->middleware('throttle:20,1')->name('sf.track.lookup');
Route::get('/report', [\App\Http\Controllers\StorefrontPublicController::class, 'reportForm'])->name('sf.report');
Route::post('/report', [\App\Http\Controllers\StorefrontPublicController::class, 'reportStore'])->middleware('throttle:5,1')->name('sf.report.store');

// Registration verification (reachable while signed in but not yet
// verified; SellerApprovalGate exempts these routes itself).
Route::middleware('auth')->group(function () {
    Route::get('/register/verify', [\App\Http\Controllers\Auth\RegistrationVerificationController::class, 'show'])->name('registration.verify');
    Route::post('/register/verify', [\App\Http\Controllers\Auth\RegistrationVerificationController::class, 'store'])->name('registration.verify.store');
    Route::post('/register/verify/resend', [\App\Http\Controllers\Auth\RegistrationVerificationController::class, 'resend'])->name('registration.verify.resend');
});

// TOTP enrollment + challenge (reachable while signed in; the totp
// middleware exempts these routes itself).
Route::middleware('auth')->group(function () {
    Route::get('/totp/setup', [TotpController::class, 'setup'])->name('totp.setup');
    Route::post('/totp/setup', [TotpController::class, 'confirmSetup'])->middleware('throttle:6,1')->name('totp.setup.confirm');
    Route::get('/totp/challenge', [TotpController::class, 'challenge'])->name('totp.challenge');
    Route::post('/totp/challenge', [TotpController::class, 'verifyChallenge'])->middleware('throttle:6,1')->name('totp.challenge.verify');
    Route::post('/totp/disable', [TotpController::class, 'disable'])->name('totp.disable');
});

Route::middleware(['auth', 'verified', 'totp'])->group(function () {
    Route::get('/dashboard', [\App\Http\Controllers\DashboardController::class, 'index'])->name('dashboard');
    Route::get('/dashboard/earnings', [\App\Http\Controllers\DashboardController::class, 'earnings'])->name('dashboard.earnings');
    Route::get('/dashboard/stock', [\App\Http\Controllers\DashboardController::class, 'stock'])->name('dashboard.stock');
    // Notes 26 & 27: Dedicated unlisted drill-down page for Dashboard "Today's Summary" & P&L Source links
    Route::get('/dashboard/ledger', [\App\Http\Controllers\DashboardController::class, 'ledger'])->name('dashboard.ledger');

    // Live sidebar/topbar counts, polled by the app shell (no page reload
    // needed). Each count belongs to one sub-menu item; the shell sums
    // them onto a collapsed parent. Watermarked keys clear when the user
    // visits the owning page (POST /sidebar-counts/seen).
    Route::get('/sidebar-counts', function (\Illuminate\Http\Request $request) {
        // Background badge polling must never consume one-shot flash messages
        // (success / error banners) intended for the page currently rendering.
        $request->session()->reflash();

        // The shop in context (viewed shop / own shop / the admin's own
        // shop), exactly as the shared prop resolves it - the poll used
        // to pass only the viewed shop, so the admin's badges reset to
        // 0 on the first poll even where the paint had them right.
        return response()->json(app(\App\Services\SidebarCountsService::class)->countsFor(
            $request->user(),
            \App\Support\ShopContext::id($request) ?: null,
        ));
    })->name('sidebar.counts');

    Route::post('/sidebar-counts/seen', function (\Illuminate\Http\Request $request) {
        $svc = app(\App\Services\SidebarCountsService::class);
        $key = (string) $request->input('key', '');
        abort_unless($svc->isWatermarked($key), 422);

        return response()->json($svc->markSeen($request->user(), $key, \App\Support\ShopContext::id($request) ?: null));
    })->name('sidebar.counts.seen');

    Route::get('/settings', [SettingsController::class, 'index'])->name('settings');
    // Staff & Roles (ধাপ ৪): the single home for staff logins and
    // seller-defined roles - moved out of HRM's old User & Role page.
    Route::post('/settings/staff-roles', [\App\Http\Controllers\StaffRolesController::class, 'storeRole'])->name('settings.staffRoles.store');
    Route::patch('/settings/staff-roles/{role}', [\App\Http\Controllers\StaffRolesController::class, 'updateRole'])->name('settings.staffRoles.update');
    Route::delete('/settings/staff-roles/{role}', [\App\Http\Controllers\StaffRolesController::class, 'destroyRole'])->name('settings.staffRoles.destroy');
    Route::post('/settings/staff', [\App\Http\Controllers\StaffRolesController::class, 'storeStaff'])->name('settings.staff.store');
    Route::patch('/settings/staff/{user}', [\App\Http\Controllers\StaffRolesController::class, 'updateStaff'])->name('settings.staff.update');
    Route::post('/settings/totp', [SettingsController::class, 'updateTotp'])->name('settings.totp');
    // Device Approvals: the Advanced switch + approve/reject/revoke.
    Route::post('/settings/devices/toggle', [SettingsController::class, 'updateDeviceApproval'])->name('settings.devices.toggle');
    Route::post('/settings/devices/{device}/approve', [SettingsController::class, 'approveDevice'])->name('settings.devices.approve');
    Route::post('/settings/devices/{device}/reject', [SettingsController::class, 'rejectDevice'])->name('settings.devices.reject');
    Route::post('/settings/devices/{device}/revoke', [SettingsController::class, 'revokeDevice'])->name('settings.devices.revoke');
    Route::post('/settings/business', [SettingsController::class, 'updateBusiness'])->name('settings.business');
    Route::post('/settings/meta-app', [SettingsController::class, 'updateSharedMetaApp'])->name('settings.metaApp');
    Route::post('/settings/features-menu', [SettingsController::class, 'updateFeaturesMenu'])->name('settings.featuresMenu');
    Route::post('/admin/settings/seller-features-menu', [SettingsController::class, 'updateSellerFeaturesMenu'])->name('platform.settings.sellerFeaturesMenu');
    Route::post('/settings/merchant', [SettingsController::class, 'updateMerchant'])->name('settings.merchant');
    Route::post('/settings/sources', [SettingsController::class, 'updateSources'])->name('settings.sources');
    Route::post('/settings/sources/reset', [SettingsController::class, 'resetSources'])->name('settings.sources.reset');
    Route::post('/settings/sources/add', [SettingsController::class, 'storeSource'])->name('settings.sources.store');
    Route::patch('/settings/sources/{source}', [SettingsController::class, 'updateSource'])->name('settings.sources.update');
    Route::delete('/settings/sources/{source}', [SettingsController::class, 'destroySource'])->name('settings.sources.destroy');
    Route::post('/settings/advanced', [SettingsController::class, 'updateAdvanced'])->name('settings.advanced');
    Route::post('/settings/cache-clear', [SettingsController::class, 'clearCache'])->name('settings.cacheClear');
    Route::post('/settings/maintenance/rederive-stock', [SettingsController::class, 'rederiveStock'])->name('settings.maintenance.rederiveStock');
    Route::post('/settings/deletion-logs/{log}/restore', [SettingsController::class, 'restoreDeletion'])->name('settings.deletionLogs.restore');
    Route::post('/settings/templates', [SettingsController::class, 'updateTemplates'])->name('settings.templates');
    Route::post('/settings/order-toggles', [SettingsController::class, 'updateOrderToggles'])->name('settings.orderToggles');
    Route::post('/settings/auto-approve', [SettingsController::class, 'updateAutoApprove'])->name('settings.autoApprove');
    Route::post('/settings/order-archive', [SettingsController::class, 'updateOrderArchive'])->name('settings.orderArchive');
    Route::post('/settings/inventory', [SettingsController::class, 'updateInventory'])->name('settings.inventory');
    Route::post('/settings/finance', [SettingsController::class, 'updateFinance'])->name('settings.finance');
    Route::post('/settings/marketing-sms', [SettingsController::class, 'updateMarketingSms'])->middleware('throttle:20,1')->name('settings.marketingSms');
    Route::post('/settings/sms-check', [SettingsController::class, 'checkSmsConnection'])->middleware('throttle:20,1')->name('settings.smsCheck');
    Route::post('/settings/sms-test', [SettingsController::class, 'sendTestSms'])->middleware('throttle:10,1')->name('settings.smsTest');
    Route::post('/settings/payment-gateway', [\App\Http\Controllers\PaymentGatewayController::class, 'updateSeller'])->name('settings.paymentGateway');
    Route::post('/settings/payment-gateway/platform', [\App\Http\Controllers\PaymentGatewayController::class, 'updatePlatform'])->name('settings.paymentGateway.platform');
    Route::post('/settings/courier-methods', [SettingsController::class, 'addCourierMethod'])->name('settings.courierMethods');

    // M2 Orders
    Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
    Route::get('/orders/pos', [OrderController::class, 'posOrders'])->name('orders.pos');
    Route::get('/orders/create', [OrderController::class, 'create'])->name('orders.create');
    Route::post('/orders', [OrderController::class, 'store'])->name('orders.store');
    Route::post('/orders/bulk-status', [OrderController::class, 'bulkStatus'])->name('orders.bulkStatus');
    Route::get('/orders/export', [OrderController::class, 'export'])->name('orders.export');
    Route::get('/orders/next', [OrderController::class, 'next'])->name('orders.next');
    Route::get('/orders/autopick', [OrderToolsController::class, 'autopick'])->name('orders.autopick');
    Route::get('/orders/autopick/{status}/next', [OrderToolsController::class, 'autopickNext'])->name('orders.autopick.next');
    Route::post('/orders/autopick/toggle', [OrderToolsController::class, 'autopickToggle'])->name('orders.autopick.toggle');
    Route::get('/pos', [\App\Http\Controllers\PosController::class, 'index'])->name('pos.index');
    Route::post('/pos', [\App\Http\Controllers\PosController::class, 'store'])->name('pos.store');
    Route::get('/pos/customer', [\App\Http\Controllers\PosController::class, 'customer'])->name('pos.customer');
    Route::get('/pos/lookup', [\App\Http\Controllers\PosController::class, 'lookup'])->name('pos.lookup');
    Route::post('/pos/orders/due-sms/bulk', [\App\Http\Controllers\PosController::class, 'sendBulkDueSms'])->middleware('throttle:10,1')->name('pos.orders.dueSmsBulk');
    Route::post('/pos/orders/{order}/due-sms', [\App\Http\Controllers\PosController::class, 'sendDueSms'])->middleware('throttle:30,1')->name('pos.orders.dueSms');
    Route::post('/pos/orders/{order}/payments', [\App\Http\Controllers\PosController::class, 'collectDue'])->name('pos.orders.payments');
    Route::post('/pos/orders/{order}/return', [\App\Http\Controllers\PosController::class, 'returnSale'])->name('pos.orders.return');
    Route::get('/orders/autocall', [OrderToolsController::class, 'autocall'])->name('orders.autocall');
    Route::post('/orders/autocall/log', [OrderToolsController::class, 'autocallLog'])->name('orders.autocall.log');
    Route::get('/orders/block-list', [OrderToolsController::class, 'blocklist'])->name('orders.blocklist');
    Route::post('/orders/block-list', [OrderToolsController::class, 'blockStore'])->name('orders.blocklist.store');
    Route::post('/orders/block-list/cleanup', [OrderToolsController::class, 'blockCleanup'])->name('orders.blocklist.cleanup');
    Route::delete('/orders/block-list/{block}', [OrderToolsController::class, 'blockDestroy'])->name('orders.blocklist.destroy');
    Route::get('/orders/preorders', [OrderToolsController::class, 'preorders'])->name('orders.preorders');
    Route::post('/orders/preorders/{order}/notify', [OrderToolsController::class, 'preorderNotify'])->name('orders.preorders.notify');
    Route::get('/orders/dashboard', [OrderToolsController::class, 'dashboard'])->name('orders.dashboard');
    Route::get('/orders/dashboard/export', [OrderToolsController::class, 'dashboardExport'])->name('orders.dashboard.export');
    Route::get('/orders/super-edit', [OrderToolsController::class, 'superEdit'])->name('orders.superedit');
    Route::post('/orders/super-edit/{order}', [OrderToolsController::class, 'superEditSave'])->name('orders.superedit.save');
    Route::get('/orders/{order}', [OrderController::class, 'show'])->name('orders.show');
    Route::get('/orders/{order}/packing-slip', [\App\Http\Controllers\DeliveryController::class, 'packingSlip'])->name('orders.packingSlip');

    // M3 Delivery
    Route::get('/delivery/ready', [\App\Http\Controllers\DeliveryController::class, 'ready'])->name('delivery.ready');
    Route::post('/delivery/send', [\App\Http\Controllers\DeliveryController::class, 'send'])->name('delivery.send');
    Route::post('/delivery/send-bulk', [\App\Http\Controllers\DeliveryController::class, 'sendBulk'])->name('delivery.sendBulk');
    Route::post('/delivery/{order}/send', [\App\Http\Controllers\DeliveryController::class, 'sendOne'])->name('delivery.sendOne');
    Route::post('/delivery/{order}/retry', [\App\Http\Controllers\DeliveryController::class, 'retry'])->name('delivery.retry');
    Route::post('/delivery/{order}/change-courier', [\App\Http\Controllers\DeliveryController::class, 'changeCourier'])->name('delivery.changeCourier');
    Route::post('/delivery/{order}/cancel-booking', [\App\Http\Controllers\DeliveryController::class, 'cancelBooking'])->name('delivery.cancelBooking');
    Route::post('/delivery/{order}/force-check', [\App\Http\Controllers\DeliveryController::class, 'forceCheck'])->name('delivery.forceCheck');
    Route::patch('/delivery/parcels/{order}', [\App\Http\Controllers\DeliveryController::class, 'updateParcel'])->name('delivery.parcel.update');
    Route::get('/delivery/parcels', [\App\Http\Controllers\DeliveryController::class, 'parcels'])->name('delivery.parcels');
    Route::get('/delivery/entries/export', [\App\Http\Controllers\DeliveryController::class, 'entriesExport'])->name('delivery.entries.export');
    Route::get('/delivery/scan', [\App\Http\Controllers\DeliveryController::class, 'scanPage'])->name('delivery.scan');
    Route::post('/delivery/scan', [\App\Http\Controllers\DeliveryController::class, 'scan'])->name('delivery.scan.apply');
    Route::get('/delivery/ledger', [\App\Http\Controllers\CourierLedgerController::class, 'ledger'])->name('delivery.ledger');
    Route::get('/delivery/invoice', [\App\Http\Controllers\CourierLedgerController::class, 'workbench'])->name('delivery.invoice');
    Route::post('/delivery/invoice/preview', [\App\Http\Controllers\CourierLedgerController::class, 'uploadPreview'])->name('delivery.invoice.preview');
    Route::post('/delivery/invoice/confirm', [\App\Http\Controllers\CourierLedgerController::class, 'uploadConfirm'])->name('delivery.invoice.confirm');
    Route::post('/delivery/payments/propose', [\App\Http\Controllers\CourierLedgerController::class, 'proposePayment'])->name('delivery.payments.propose');
    Route::post('/delivery/payments', [\App\Http\Controllers\CourierLedgerController::class, 'storePayment'])->name('delivery.payments.store');
    Route::post('/delivery/pull', [\App\Http\Controllers\CourierLedgerController::class, 'pull'])->name('delivery.pull');
    Route::post('/delivery/allocations/{allocation}/dispute', [\App\Http\Controllers\CourierLedgerController::class, 'markDisputed'])->name('delivery.allocations.dispute');

    // Settings → Courier (M3 wiring)
    Route::post('/settings/couriers', [\App\Http\Controllers\CourierSettingsController::class, 'store'])->name('settings.couriers.store');
    Route::patch('/settings/couriers/{courier}', [\App\Http\Controllers\CourierSettingsController::class, 'update'])->name('settings.couriers.update');
    Route::post('/settings/couriers/{courier}/toggle', [\App\Http\Controllers\CourierSettingsController::class, 'toggle'])->name('settings.couriers.toggle');
    Route::post('/settings/couriers/{courier}/shared-fraud', [\App\Http\Controllers\CourierSettingsController::class, 'toggleSharedFraud'])->name('settings.couriers.sharedFraud');
    Route::post('/settings/couriers/{courier}/default', [\App\Http\Controllers\CourierSettingsController::class, 'setDefault'])->name('settings.couriers.default');
    Route::post('/settings/couriers/{courier}/preferred', [\App\Http\Controllers\CourierSettingsController::class, 'setPreferred'])->name('settings.couriers.preferred');
    Route::post('/settings/couriers/{courier}/test', [\App\Http\Controllers\CourierSettingsController::class, 'testConnection'])->name('settings.couriers.test');
    Route::post('/settings/couriers/{courier}/sync-stores', [\App\Http\Controllers\CourierSettingsController::class, 'syncStores'])->name('settings.couriers.syncStores');
    Route::delete('/settings/couriers/{courier}', [\App\Http\Controllers\CourierSettingsController::class, 'destroy'])->name('settings.couriers.destroy');
    Route::post('/settings/courier-rules', [\App\Http\Controllers\CourierSettingsController::class, 'storeRule'])->name('settings.courierRules.store');
    Route::delete('/settings/courier-rules/{rule}', [\App\Http\Controllers\CourierSettingsController::class, 'destroyRule'])->name('settings.courierRules.destroy');
    Route::post('/orders/fraud-check', [OrderController::class, 'fraudCheck'])->middleware('throttle:30,1')->name('orders.fraudCheck');
    Route::patch('/orders/{order}', [OrderController::class, 'update'])->name('orders.update');
    Route::post('/orders/{order}', [OrderController::class, 'callPanelUpdate'])->name('orders.callUpdate');
    Route::post('/orders/{order}/items', [OrderController::class, 'addItem'])->name('orders.items.add');
    Route::patch('/orders/{order}/items/{item}', [OrderController::class, 'updateItem'])->name('orders.items.update');
    Route::delete('/orders/{order}/items/{item}', [OrderController::class, 'destroyItem'])->name('orders.items.destroy');
    Route::post('/orders/{order}/approve', [OrderController::class, 'approve'])->name('orders.approve');
    Route::post('/orders/{order}/sms', [OrderController::class, 'sendSms'])->middleware('throttle:30,1')->name('orders.sms');
    Route::post('/orders/{order}/block', [OrderController::class, 'block'])->name('orders.block');
    Route::post('/orders/{order}/refund-advance', [OrderController::class, 'refundAdvance'])->name('orders.refundAdvance');
    Route::post('/orders/{order}/archive', [OrderController::class, 'archive'])->name('orders.archive');
    Route::post('/orders/{order}/unarchive', [OrderController::class, 'unarchive'])->name('orders.unarchive');
    Route::delete('/orders/{order}', [OrderController::class, 'destroy'])->name('orders.destroy');
    Route::get('/orders/{order}/invoice', [OrderController::class, 'invoice'])->name('orders.invoice');

    // M8 Call Center (seller side — guarded by CallCenterSetupGate)
    Route::middleware('callcenter.gate')->group(function () {
        Route::get('/call-center/dashboard', [\App\Http\Controllers\CallCenterController::class, 'dashboard'])->name('callcenter.dashboard');
        Route::get('/call-center/orders', [\App\Http\Controllers\CallCenterController::class, 'orders'])->name('callcenter.orders');
        Route::get('/call-center/missed', [\App\Http\Controllers\CallCenterController::class, 'missed'])->name('callcenter.missed');
        Route::get('/call-center/history', [\App\Http\Controllers\CallCenterController::class, 'history'])->name('callcenter.history');
        Route::get('/call-center/report', [\App\Http\Controllers\CallCenterController::class, 'report'])->name('callcenter.report');
        Route::get('/call-center/setup', [\App\Http\Controllers\CallCenterController::class, 'setup'])->name('callcenter.setup');

        // Legacy URL redirects / compatibility
        Route::get('/call-center/auto', [\App\Http\Controllers\CallCenterController::class, 'auto'])->name('callcenter.auto');
        Route::get('/call-center/ai-review', [\App\Http\Controllers\CallCenterController::class, 'aiReview'])->name('callcenter.aiReview');
        Route::get('/call-center/team', [\App\Http\Controllers\CallCenterController::class, 'team'])->name('callcenter.team');
        Route::redirect('/call-center/agents', '/call-center/setup')->name('callcenter.agents');
        Route::post('/call-center/report/scoring-rules', [\App\Http\Controllers\CallCenterController::class, 'saveScoringRules'])->name('callcenter.report.scoringRules');
        Route::post('/call-center/setup', [\App\Http\Controllers\CallCenterController::class, 'saveSetup'])->name('callcenter.setup.save');
        Route::post('/call-center/request-number', [\App\Http\Controllers\CallCenterController::class, 'requestNumber'])->name('callcenter.requestNumber');

        // Seller actions (payments, setup, staff, settings, auto-call, call lifecycle, callbacks, reviews)
        Route::post('/call-center/payments', [\App\Http\Controllers\CallCenterController::class, 'submitPayment'])->middleware('throttle:15,1')->name('callcenter.payments.submit');
        Route::post('/call-center/package-contact', [\App\Http\Controllers\CallCenterController::class, 'contactPackage'])->middleware('throttle:10,1')->name('callcenter.package.contact');
        Route::post('/call-center/number/shared', [\App\Http\Controllers\CallCenterController::class, 'useSharedNumber'])->name('callcenter.number.shared');
        Route::post('/call-center/staff', [\App\Http\Controllers\CallCenterController::class, 'addStaff'])->name('callcenter.staff.store');
        Route::delete('/call-center/staff/{staff}', [\App\Http\Controllers\CallCenterController::class, 'removeStaff'])->name('callcenter.staff.destroy');
        Route::post('/call-center/settings/late-minutes', [\App\Http\Controllers\CallCenterController::class, 'saveLateMinutes'])->name('callcenter.settings.late');
        Route::post('/call-center/test-call', [\App\Http\Controllers\CallCenterController::class, 'testCall'])->middleware('throttle:10,1')->name('callcenter.testCall');
        Route::post('/call-center/auto/settings', [\App\Http\Controllers\CallCenterController::class, 'saveAutoSettings'])->name('callcenter.auto.settings');
        Route::post('/call-center/auto/run', [\App\Http\Controllers\CallCenterController::class, 'runAutoBatch'])->middleware('throttle:20,1')->name('callcenter.auto.run');
        Route::post('/call-center/session/start', [\App\Http\Controllers\CallCenterController::class, 'startSessionCall'])->middleware('throttle:30,1')->name('callcenter.session.start');
        Route::post('/call-center/session/{id}/answered', [\App\Http\Controllers\CallCenterController::class, 'markSessionAnswered'])->name('callcenter.session.answered');
        Route::post('/call-center/session/{id}/hangup', [\App\Http\Controllers\CallCenterController::class, 'endSessionCall'])->name('callcenter.session.hangup');
        Route::post('/call-center/orders/{order}/result', [\App\Http\Controllers\CallCenterController::class, 'saveOrderResult'])->name('callcenter.orders.result');
        Route::post('/call-center/missed/{callback}/result', [\App\Http\Controllers\CallCenterController::class, 'saveMissedResult'])->name('callcenter.missed.result');
        Route::post('/call-center/reviews', [\App\Http\Controllers\CallCenterController::class, 'saveReview'])->name('callcenter.reviews.store');
    });
    // Ads module (EcomDrive layout): 6 pages + sync/spend/platform/pixel posts
    Route::get('/ads', [\App\Http\Controllers\MetaAdsController::class, 'index'])->name('ads.index');
    Route::get('/ads/meta', [\App\Http\Controllers\MetaAdsController::class, 'meta'])->name('ads.meta');
    Route::get('/ads/record-spend', [\App\Http\Controllers\MetaAdsController::class, 'record'])->name('ads.record');
    Route::get('/ads/ad-profit', [\App\Http\Controllers\MetaAdsController::class, 'profit'])->name('ads.profit');
    Route::get('/ads/tiktok', fn (\Illuminate\Http\Request $r) => app(\App\Http\Controllers\MetaAdsController::class)->platform($r, 'tiktok'))->name('ads.tiktok');
    Route::get('/ads/google', fn (\Illuminate\Http\Request $r) => app(\App\Http\Controllers\MetaAdsController::class)->platform($r, 'google'))->name('ads.google');
    Route::post('/ads/connect', [\App\Http\Controllers\MetaAdsController::class, 'connect'])->middleware('throttle:20,1')->name('ads.connect');
    Route::post('/ads/accounts', [\App\Http\Controllers\MetaAdsController::class, 'accounts'])->middleware('throttle:20,1')->name('ads.accounts');
    Route::post('/ads/auto-sync', [\App\Http\Controllers\MetaAdsController::class, 'autoSync'])->middleware('throttle:30,1')->name('ads.autoSync');
    Route::post('/ads/disconnect', [\App\Http\Controllers\MetaAdsController::class, 'disconnect'])->name('ads.disconnect');
    Route::post('/ads/sync', [\App\Http\Controllers\MetaAdsController::class, 'sync'])->middleware('throttle:20,1')->name('ads.sync');
    Route::post('/ads/sync-all', [\App\Http\Controllers\MetaAdsController::class, 'sync'])->middleware('throttle:20,1')->name('ads.syncAll');
    Route::post('/ads/options', [\App\Http\Controllers\MetaAdsController::class, 'options'])->name('ads.options');
    Route::post('/ads/test-connection', [\App\Http\Controllers\MetaAdsController::class, 'testConnection'])->middleware('throttle:20,1')->name('ads.testConnection');
    Route::post('/ads/spend', [\App\Http\Controllers\MetaAdsController::class, 'storeSpend'])->name('ads.spend.store');
    Route::delete('/ads/spend/{id}', [\App\Http\Controllers\MetaAdsController::class, 'destroySpend'])->whereNumber('id')->name('ads.spend.destroy');
    Route::post('/ads/platform/{platform}/connect', [\App\Http\Controllers\MetaAdsController::class, 'platformConnect'])->middleware('throttle:20,1')->name('ads.platform.connect');
    Route::post('/ads/platform/{platform}/disconnect', [\App\Http\Controllers\MetaAdsController::class, 'platformDisconnect'])->name('ads.platform.disconnect');
    Route::post('/settings/pixel/{provider}', [\App\Http\Controllers\MetaAdsController::class, 'pixelSave'])->name('settings.pixel.save');
    Route::post('/settings/pixel/{provider}/test', [\App\Http\Controllers\MetaAdsController::class, 'pixelTest'])->middleware('throttle:20,1')->name('settings.pixel.test');
    Route::post('/call-center/buy-minutes', [\App\Http\Controllers\CallCenterController::class, 'buyMinutes'])->name('callcenter.buyMinutes');
    Route::post('/call-center/buy-minutes/{claim}/submit', [\App\Http\Controllers\CallCenterController::class, 'submitMinutesPayment'])->name('callcenter.buyMinutes.submit');
    Route::post('/call-center/connect', [\App\Http\Controllers\CallCenterController::class, 'connect'])->name('callcenter.connect');
    Route::post('/call-center/rules', [\App\Http\Controllers\CallCenterController::class, 'saveRules'])->name('callcenter.rules');
    Route::post('/call-center/log', [\App\Http\Controllers\CallCenterController::class, 'log'])->name('callcenter.log');
    Route::get('/call-center/phone-config', [\App\Http\Controllers\CallCenterController::class, 'phoneConfig'])->name('callcenter.phoneConfig');
    Route::post('/call-center/call/start', [\App\Http\Controllers\CallCenterController::class, 'startCall'])->name('callcenter.call.start');
    Route::get('/call-center/call/{id}/status', [\App\Http\Controllers\CallCenterController::class, 'callStatus'])->name('callcenter.call.status');
    Route::post('/call-center/call/{id}/hangup', [\App\Http\Controllers\CallCenterController::class, 'hangup'])->name('callcenter.call.hangup');
    Route::get('/call-center/recent', [\App\Http\Controllers\CallCenterController::class, 'recentCalls'])->name('callcenter.recent');
    Route::get('/call-center/incoming', [\App\Http\Controllers\CallCenterController::class, 'incomingLookup'])->name('callcenter.incoming');
    Route::get('/call-center/incoming/pending', [\App\Http\Controllers\CallCenterController::class, 'pendingIncoming'])->name('callcenter.incoming.pending');
    Route::get('/call-center/call/{id}/recording', [\App\Http\Controllers\CallCenterController::class, 'recording'])->name('callcenter.recording');
    Route::post('/call-center/auto/toggle', [\App\Http\Controllers\CallCenterController::class, 'autoToggle'])->name('callcenter.auto.toggle');
    Route::post('/call-center/auto/start', [\App\Http\Controllers\CallCenterController::class, 'autoStart'])->name('callcenter.auto.start');

    // Finance (M14)
    Route::get('/finance', [\App\Http\Controllers\FinanceController::class, 'dashboard'])->name('finance.dashboard');
    Route::get('/finance/accounts', [\App\Http\Controllers\FinanceController::class, 'accounts'])->name('finance.accounts');
    Route::post('/finance/accounts', [\App\Http\Controllers\FinanceController::class, 'storeAccount'])->name('finance.accounts.store');
    Route::patch('/finance/accounts/{account}', [\App\Http\Controllers\FinanceController::class, 'updateAccount'])->name('finance.accounts.update');
    Route::delete('/finance/accounts/{account}', [\App\Http\Controllers\FinanceController::class, 'destroyAccount'])->name('finance.accounts.destroy');
    Route::post('/finance/preferences/precision', [\App\Http\Controllers\FinanceController::class, 'setPrecisionPreference'])->name('finance.preferences.precision');
    Route::post('/finance/wizard/dismiss', [\App\Http\Controllers\FinanceController::class, 'dismissWizard'])->name('finance.wizard.dismiss');
    Route::post('/finance/transactions', [\App\Http\Controllers\FinanceController::class, 'storeTransaction'])->name('finance.transactions.store');
    Route::post('/finance/transactions/{transaction}/void', [\App\Http\Controllers\FinanceController::class, 'voidTransaction'])->name('finance.transactions.void');
    Route::patch('/finance/transactions/{transaction}', [\App\Http\Controllers\FinanceController::class, 'updateTransaction'])->name('finance.transactions.update');
    Route::get('/finance/income-expense', [\App\Http\Controllers\FinanceController::class, 'incomeExpense'])->name('finance.ie');
    Route::get('/finance/income-expense/export', [\App\Http\Controllers\FinanceController::class, 'exportCsv'])->name('finance.ie.export');
    Route::post('/finance/categories', [\App\Http\Controllers\FinanceController::class, 'storeCategory'])->name('finance.categories.store');
    Route::patch('/finance/categories/{category}', [\App\Http\Controllers\FinanceController::class, 'updateCategory'])->name('finance.categories.update');
    Route::delete('/finance/categories/{category}', [\App\Http\Controllers\FinanceController::class, 'deleteCategory'])->name('finance.categories.delete');
    Route::get('/finance/cash-flow', [\App\Http\Controllers\FinanceController::class, 'cashflow'])->name('finance.cashflow');
    Route::post('/finance/close-month', [\App\Http\Controllers\FinanceController::class, 'closeMonth'])->name('finance.closeMonth');
    Route::post('/finance/daily-close', [\App\Http\Controllers\FinanceController::class, 'dailyClose'])->name('finance.dailyClose');
    Route::post('/finance/payout-task', [\App\Http\Controllers\FinanceController::class, 'raisePayoutTask'])->name('finance.payoutTask');

    // Purchase (M5) — 3 pages: Dashboard / Purchases / Suppliers.
    Route::get('/purchase', [\App\Http\Controllers\PurchaseController::class, 'dashboard'])->name('purchase.dashboard');
    Route::get('/purchases', [\App\Http\Controllers\PurchaseController::class, 'index'])->name('purchases.index');
    Route::get('/purchases/create', [\App\Http\Controllers\PurchaseController::class, 'create'])->name('purchases.create');
    Route::post('/purchases', [\App\Http\Controllers\PurchaseController::class, 'store'])->name('purchases.store');
    Route::get('/purchases/quick', [\App\Http\Controllers\PurchaseController::class, 'quickForm'])->name('purchases.quick');
    Route::post('/purchases/quick', [\App\Http\Controllers\PurchaseController::class, 'storeQuick'])->name('purchases.quick.store');
    Route::get('/purchases/{purchase}/receive', [\App\Http\Controllers\PurchaseController::class, 'receiveForm'])->name('purchases.receive');
    Route::post('/purchases/{purchase}/receive', [\App\Http\Controllers\PurchaseController::class, 'storeReceive'])->name('purchases.receive.store');
    Route::post('/purchases/{purchase}/pay', [\App\Http\Controllers\PurchaseController::class, 'payPurchase'])->name('purchases.pay');
    Route::get('/purchases/{purchase}', [\App\Http\Controllers\PurchaseController::class, 'show'])->name('purchases.show');
    Route::get('/purchases/{purchase}/voucher', [\App\Http\Controllers\PurchaseController::class, 'voucher'])->name('purchases.voucher');
    Route::delete('/purchases/{purchase}', [\App\Http\Controllers\PurchaseController::class, 'destroy'])->name('purchases.destroy');
    Route::get('/suppliers', [\App\Http\Controllers\PurchaseController::class, 'suppliers'])->name('suppliers.index');
    Route::get('/suppliers/{supplier}', [\App\Http\Controllers\PurchaseController::class, 'supplierShow'])->name('suppliers.show');
    Route::post('/suppliers', [\App\Http\Controllers\PurchaseController::class, 'storeSupplier'])->name('suppliers.store');
    Route::patch('/suppliers/{supplier}', [\App\Http\Controllers\PurchaseController::class, 'updateSupplier'])->name('suppliers.update');
    Route::delete('/suppliers/{supplier}', [\App\Http\Controllers\PurchaseController::class, 'destroySupplier'])->name('suppliers.destroy');
    Route::post('/suppliers/{supplier}/pay', [\App\Http\Controllers\PurchaseController::class, 'paySupplier'])->name('suppliers.pay');

    // HRM (M13)
    Route::get('/hrm', [\App\Http\Controllers\HrmController::class, 'dashboard'])->name('hrm.dashboard');
    Route::get('/hrm/attendance', [\App\Http\Controllers\HrmController::class, 'attendance'])->name('hrm.attendance');
    Route::get('/hrm/attendance/export', [\App\Http\Controllers\HrmController::class, 'exportReport'])->name('hrm.attendance.export');
    Route::post('/hrm/attendance/check-in', [\App\Http\Controllers\HrmController::class, 'checkIn'])->name('hrm.checkin');
    Route::post('/hrm/attendance/check-out', [\App\Http\Controllers\HrmController::class, 'checkOut'])->name('hrm.checkout');
    Route::post('/hrm/attendance/break', [\App\Http\Controllers\HrmController::class, 'breakToggle'])->name('hrm.break');
    Route::post('/hrm/leaves', [\App\Http\Controllers\HrmController::class, 'applyLeave'])->name('hrm.leaves.apply');
    Route::post('/hrm/leaves/{leave}/decide', [\App\Http\Controllers\HrmController::class, 'decideLeave'])->name('hrm.leaves.decide');
    Route::get('/hrm/departments', [\App\Http\Controllers\HrmController::class, 'departments'])->name('hrm.departments');
    Route::post('/hrm/departments', [\App\Http\Controllers\HrmController::class, 'storeDepartment'])->name('hrm.departments.store');
    Route::patch('/hrm/departments/{department}', [\App\Http\Controllers\HrmController::class, 'updateDepartment'])->name('hrm.departments.update');
    Route::delete('/hrm/departments/{department}', [\App\Http\Controllers\HrmController::class, 'destroyDepartment'])->name('hrm.departments.destroy');
    Route::post('/hrm/sops', [\App\Http\Controllers\HrmController::class, 'storeSop'])->name('hrm.sops.store');
    Route::patch('/hrm/sops/{sop}', [\App\Http\Controllers\HrmController::class, 'updateSop'])->name('hrm.sops.update');
    Route::delete('/hrm/sops/{sop}', [\App\Http\Controllers\HrmController::class, 'destroySop'])->name('hrm.sops.destroy');
    Route::post('/hrm/shifts', [\App\Http\Controllers\HrmController::class, 'storeShift'])->name('hrm.shifts.store');
    Route::patch('/hrm/shifts/{shift}', [\App\Http\Controllers\HrmController::class, 'updateShift'])->name('hrm.shifts.update');
    Route::delete('/hrm/shifts/{shift}', [\App\Http\Controllers\HrmController::class, 'destroyShift'])->name('hrm.shifts.destroy');
    Route::post('/hrm/shifts/{shift}/assign', [\App\Http\Controllers\HrmController::class, 'assignShift'])->name('hrm.shifts.assign');
    Route::get('/hrm/settings', [\App\Http\Controllers\HrmController::class, 'settings'])->name('hrm.settings');
    Route::post('/hrm/settings', [\App\Http\Controllers\HrmController::class, 'updateSettings'])->name('hrm.settings.update');
    Route::post('/hrm/holidays', [\App\Http\Controllers\HrmController::class, 'storeHoliday'])->name('hrm.holidays.store');
    Route::delete('/hrm/holidays/{holiday}', [\App\Http\Controllers\HrmController::class, 'destroyHoliday'])->name('hrm.holidays.destroy');
    // Payroll (M13) — built, disabled by default (HR Settings switch)
    Route::get('/hrm/payroll', [\App\Http\Controllers\PayrollController::class, 'index'])->name('hrm.payroll');
    Route::post('/hrm/payroll/build', [\App\Http\Controllers\PayrollController::class, 'build'])->name('hrm.payroll.build');
    Route::patch('/hrm/payroll/items/{item}', [\App\Http\Controllers\PayrollController::class, 'updateItem'])->name('hrm.payroll.items.update');
    Route::post('/hrm/payroll/{run}/pay', [\App\Http\Controllers\PayrollController::class, 'pay'])->name('hrm.payroll.pay');
    Route::post('/hrm/payroll/{run}/void', [\App\Http\Controllers\PayrollController::class, 'void'])->name('hrm.payroll.void');

    // Marketing (M12) — 5-section Studio
    Route::get('/marketing/overview', [\App\Http\Controllers\MarketingStudioController::class, 'overview'])->name('marketing.overview');
    Route::get('/marketing/customers', [\App\Http\Controllers\MarketingStudioController::class, 'customers'])->name('marketing.customers');
    Route::post('/marketing/opt-out', [\App\Http\Controllers\MarketingStudioController::class, 'storeOptOut'])->middleware('throttle:30,1')->name('marketing.optOut.store');
    Route::delete('/marketing/opt-out/{optOut}', [\App\Http\Controllers\MarketingStudioController::class, 'destroyOptOut'])->middleware('throttle:30,1')->name('marketing.optOut.destroy');
    Route::get('/marketing/coupons', [\App\Http\Controllers\MarketingStudioController::class, 'coupons'])->name('marketing.coupons');
    Route::post('/marketing/coupons', [\App\Http\Controllers\MarketingStudioController::class, 'storeCoupon'])->middleware('throttle:30,1')->name('marketing.coupons.store');
    Route::patch('/marketing/coupons/{coupon}', [\App\Http\Controllers\MarketingStudioController::class, 'updateCoupon'])->middleware('throttle:30,1')->name('marketing.coupons.update');
    Route::delete('/marketing/coupons/{coupon}', [\App\Http\Controllers\MarketingStudioController::class, 'destroyCoupon'])->middleware('throttle:30,1')->name('marketing.coupons.destroy');
    Route::post('/marketing/audiences', [\App\Http\Controllers\MarketingStudioController::class, 'storeSavedAudience'])->middleware('throttle:30,1')->name('marketing.audiences.store');
    Route::delete('/marketing/audiences/{audience}', [\App\Http\Controllers\MarketingStudioController::class, 'destroySavedAudience'])->middleware('throttle:30,1')->name('marketing.audiences.destroy');
    Route::get('/marketing/report/export', [\App\Http\Controllers\MarketingStudioController::class, 'exportReport'])->middleware('throttle:10,1')->name('marketing.report.export');
    Route::post('/marketing/growth/audits', [\App\Http\Controllers\GrowthController::class, 'storeAudit'])->middleware('throttle:60,1')->name('marketing.growth.audits.store');
    Route::get('/marketing', [\App\Http\Controllers\MarketingController::class, 'automation'])->name('marketing.automation');
    Route::post('/marketing/flows/{key}', [\App\Http\Controllers\MarketingController::class, 'saveFlow'])->name('marketing.flows.save');
    Route::post('/marketing/templates', [\App\Http\Controllers\MarketingController::class, 'storeTemplate'])->name('marketing.templates.store');
    Route::patch('/marketing/templates/{template}', [\App\Http\Controllers\MarketingController::class, 'updateTemplate'])->name('marketing.templates.update');
    Route::delete('/marketing/templates/{template}', [\App\Http\Controllers\MarketingController::class, 'deleteTemplate'])->name('marketing.templates.delete');
    Route::get('/marketing/sms', [\App\Http\Controllers\MarketingController::class, 'sms'])->name('marketing.sms');
    Route::post('/marketing/sms/estimate', [\App\Http\Controllers\MarketingController::class, 'estimate'])->middleware('throttle:60,1')->name('marketing.sms.estimate');
    Route::post('/marketing/sms/suggest-copy', [\App\Http\Controllers\MarketingExtraController::class, 'suggestCopy'])->middleware('throttle:20,1')->name('marketing.sms.suggestCopy');
    Route::post('/marketing/sms/festival-drafts', [\App\Http\Controllers\MarketingExtraController::class, 'createFestivalDrafts'])->middleware('throttle:10,1')->name('marketing.sms.festivalDrafts');
    Route::post('/marketing/sms/send', [\App\Http\Controllers\MarketingController::class, 'sendCampaign'])->middleware('throttle:20,1')->name('marketing.sms.send');
    Route::post('/marketing/campaigns/{campaign}/pause', [\App\Http\Controllers\MarketingController::class, 'pauseCampaign'])->middleware('throttle:30,1')->name('marketing.campaigns.pause');
    Route::post('/marketing/campaigns/{campaign}/resume', [\App\Http\Controllers\MarketingController::class, 'resumeCampaign'])->middleware('throttle:30,1')->name('marketing.campaigns.resume');
    Route::post('/marketing/campaigns/{campaign}/cancel', [\App\Http\Controllers\MarketingController::class, 'cancelCampaign'])->middleware('throttle:30,1')->name('marketing.campaigns.cancel');
    Route::get('/marketing/campaigns/{campaign}', [\App\Http\Controllers\MarketingCampaignDetailController::class, 'show'])->name('marketing.campaigns.show');
    Route::post('/marketing/campaigns/{campaign}/reasons', [\App\Http\Controllers\MarketingCampaignDetailController::class, 'saveReason'])->middleware('throttle:60,1')->name('marketing.campaigns.reasons');
    Route::post('/marketing/campaigns/{campaign}/reasons/suggest', [\App\Http\Controllers\MarketingCampaignDetailController::class, 'suggestReason'])->middleware('throttle:30,1')->name('marketing.campaigns.reasons.suggest');
    Route::post('/marketing/campaigns/{campaign}/follow-up', [\App\Http\Controllers\MarketingCampaignDetailController::class, 'followUpNonBuyers'])->middleware('throttle:10,1')->name('marketing.campaigns.followUp');
    Route::get('/marketing/report', [\App\Http\Controllers\MarketingController::class, 'report'])->name('marketing.report');
    Route::post('/marketing/report/window', [\App\Http\Controllers\MarketingController::class, 'saveWindow'])->name('marketing.report.window');
    // Sales Growth (বিক্রি বাড়ান) — stage funnel + today's action tasks.
    Route::get('/marketing/growth', [\App\Http\Controllers\GrowthController::class, 'index'])->name('marketing.growth');
    Route::get('/marketing/growth/summary', [\App\Http\Controllers\GrowthController::class, 'summary'])->name('marketing.growth.summary');
    Route::get('/marketing/growth/tasks', [\App\Http\Controllers\GrowthController::class, 'tasks'])->name('marketing.growth.tasks');
    Route::post('/marketing/growth/tasks/{task}/status', [\App\Http\Controllers\GrowthController::class, 'taskStatus'])->name('marketing.growth.tasks.status');
    Route::get('/marketing/growth/tasks/{task}/customers', [\App\Http\Controllers\GrowthController::class, 'taskCustomers'])->name('marketing.growth.tasks.customers');
    Route::post('/marketing/growth/tasks/{task}/drafts', [\App\Http\Controllers\GrowthController::class, 'taskDrafts'])->name('marketing.growth.tasks.drafts');
    Route::post('/marketing/growth/tasks/{task}/calls', [\App\Http\Controllers\GrowthController::class, 'taskCalls'])->name('marketing.growth.tasks.calls');
    Route::get('/marketing/growth/conversations/{conversation}/why', [\App\Http\Controllers\GrowthController::class, 'why'])->name('marketing.growth.why');

    // Work Inbox (M10) — system-made problem tasks; My Work page is built
    // but stays OFF unless the shop turns it on in Work Inbox Settings.
    Route::get('/work-inbox', fn () => redirect('/work-inbox/control'))->name('workinbox.home');
    Route::get('/work-inbox/control', [\App\Http\Controllers\WorkInboxController::class, 'control'])->name('workinbox.control');
    Route::get('/work-inbox/my', [\App\Http\Controllers\WorkInboxController::class, 'my'])->name('workinbox.my');
    Route::get('/work-inbox/settings', [\App\Http\Controllers\WorkInboxController::class, 'settings'])->name('workinbox.settings');
    Route::post('/work-inbox/settings', [\App\Http\Controllers\WorkInboxController::class, 'saveSettings'])->name('workinbox.settings.save');
    Route::post('/work-inbox/tasks', [\App\Http\Controllers\WorkInboxController::class, 'store'])->name('workinbox.tasks.store');
    Route::post('/work-inbox/tasks/bulk-done', [\App\Http\Controllers\WorkInboxController::class, 'bulkDone'])->name('workinbox.tasks.bulkDone');
    Route::post('/work-inbox/tasks/{task}/start', [\App\Http\Controllers\WorkInboxController::class, 'start'])->name('workinbox.tasks.start');
    Route::post('/work-inbox/tasks/{task}/done', [\App\Http\Controllers\WorkInboxController::class, 'done'])->name('workinbox.tasks.done');
    Route::post('/work-inbox/tasks/{task}/reopen', [\App\Http\Controllers\WorkInboxController::class, 'reopen'])->name('workinbox.tasks.reopen');
    Route::post('/work-inbox/tasks/{task}/reassign', [\App\Http\Controllers\WorkInboxController::class, 'reassign'])->name('workinbox.tasks.reassign');
    Route::post('/work-inbox/run-now', [\App\Http\Controllers\WorkInboxController::class, 'runNow'])->name('workinbox.runNow');

    // Task & Follow-up Module
    Route::get('/tasks', fn () => redirect('/tasks/board'))->name('tasks.home');
    Route::get('/tasks/board', [\App\Http\Controllers\TaskFollowUpController::class, 'board'])->name('tasks.board');
    Route::get('/tasks/cockpit', [\App\Http\Controllers\TaskFollowUpController::class, 'cockpit'])->name('tasks.cockpit');
    Route::get('/tasks/follow-ups', [\App\Http\Controllers\TaskFollowUpController::class, 'followUps'])->name('tasks.followups');
    Route::get('/tasks/my-follow-ups', [\App\Http\Controllers\TaskFollowUpController::class, 'myFollowUps'])->name('tasks.myFollowUps');
    Route::get('/tasks/performance', [\App\Http\Controllers\TaskFollowUpController::class, 'performance'])->name('tasks.performance');
    Route::post('/tasks', [\App\Http\Controllers\TaskFollowUpController::class, 'storeTask'])->name('tasks.store');
    Route::patch('/tasks/{task}', [\App\Http\Controllers\TaskFollowUpController::class, 'updateTask'])->name('tasks.update');
    Route::post('/tasks/{task}/status', [\App\Http\Controllers\TaskFollowUpController::class, 'updateTaskStatus'])->name('tasks.status');
    Route::delete('/tasks/{task}', [\App\Http\Controllers\TaskFollowUpController::class, 'destroyTask'])->name('tasks.destroy');
    Route::post('/tasks/follow-ups', [\App\Http\Controllers\TaskFollowUpController::class, 'storeFollowUp'])->name('tasks.followups.store');
    Route::post('/tasks/follow-ups/bulk-reassign', [\App\Http\Controllers\TaskFollowUpController::class, 'bulkReassignFollowUps'])->name('tasks.followups.bulkReassign');
    Route::post('/tasks/follow-ups/{followUp}/outcome', [\App\Http\Controllers\TaskFollowUpController::class, 'logFollowUpOutcome'])->name('tasks.followups.outcome');
    Route::delete('/tasks/follow-ups/{followUp}', [\App\Http\Controllers\TaskFollowUpController::class, 'destroyFollowUp'])->name('tasks.followups.destroy');

    // Reports (M15)
    Route::get('/reports', [\App\Http\Controllers\ReportsController::class, 'pl'])->name('reports.pl');
    Route::post('/reports/pl/estimate', [\App\Http\Controllers\ReportsController::class, 'saveEstimate'])->name('reports.pl.estimate');
    Route::get('/reports/order', [\App\Http\Controllers\ReportsController::class, 'order'])->name('reports.order');
    Route::get('/reports/courier', [\App\Http\Controllers\ReportsController::class, 'courier'])->name('reports.courier');
    Route::get('/reports/product', [\App\Http\Controllers\ReportsController::class, 'product'])->name('reports.product');
    Route::get('/reports/employee', [\App\Http\Controllers\ReportsController::class, 'employee'])->name('reports.employee');
    Route::get('/reports/call', [\App\Http\Controllers\ReportsController::class, 'call'])->name('reports.call');
    Route::get('/reports/customer', [\App\Http\Controllers\ReportsController::class, 'customer'])->name('reports.customer');
    Route::get('/reports/financial-position', [\App\Http\Controllers\ReportsController::class, 'financialPosition'])->name('reports.financialPosition');
    Route::get('/reports/aging', [\App\Http\Controllers\ReportsController::class, 'aging'])->name('reports.aging');
    Route::get('/reports/valuation', [\App\Http\Controllers\ReportsController::class, 'valuation'])->name('reports.valuation');
    Route::get('/reports/limits', [\App\Http\Controllers\ReportsController::class, 'limits'])->name('reports.limits');
    Route::get('/reports/{key}/export', [\App\Http\Controllers\ReportsController::class, 'export'])->name('reports.export');

    // Inventory (M4)
    Route::get('/inventory/dashboard', [\App\Http\Controllers\InventoryController::class, 'dashboard'])->name('inventory.dashboard');
    Route::get('/inventory/products', [\App\Http\Controllers\InventoryController::class, 'products'])->name('inventory.products');
    Route::get('/inventory/products/create', [\App\Http\Controllers\InventoryController::class, 'createProduct'])->name('inventory.products.create');
    Route::post('/inventory/products', [\App\Http\Controllers\InventoryController::class, 'storeProduct'])->name('inventory.products.store');
    Route::post('/inventory/products/import', [\App\Http\Controllers\InventoryController::class, 'importProducts'])->name('inventory.products.import');
    Route::get('/inventory/products/export', [\App\Http\Controllers\InventoryController::class, 'exportProducts'])->name('inventory.products.export');
    Route::get('/inventory/products/template', [\App\Http\Controllers\InventoryController::class, 'templateProducts'])->name('inventory.products.template');
    Route::patch('/inventory/products/{product}', [\App\Http\Controllers\InventoryController::class, 'updateProduct'])->name('inventory.products.update');
    Route::delete('/inventory/products/{product}', [\App\Http\Controllers\InventoryController::class, 'destroyProduct'])->name('inventory.products.destroy');
    Route::post('/inventory/products/{product}/copy', [\App\Http\Controllers\InventoryController::class, 'copyProduct'])->name('inventory.products.copy');
    Route::post('/inventory/products/{product}/toggle', [\App\Http\Controllers\InventoryController::class, 'toggleProduct'])->name('inventory.products.toggle');
    Route::post('/inventory/products/{product}/adjust', [\App\Http\Controllers\InventoryController::class, 'adjustStock'])->name('inventory.products.adjust');
    Route::post('/inventory/categories', [\App\Http\Controllers\InventoryController::class, 'storeCategory'])->name('inventory.categories.store');
    Route::delete('/inventory/categories/{category}', [\App\Http\Controllers\InventoryController::class, 'destroyCategory'])->name('inventory.categories.destroy');
    Route::post('/inventory/brands', [\App\Http\Controllers\InventoryController::class, 'storeBrand'])->name('inventory.brands.store');
    Route::delete('/inventory/brands/{brand}', [\App\Http\Controllers\InventoryController::class, 'destroyBrand'])->name('inventory.brands.destroy');
    Route::post('/inventory/products/{product}/variants', [\App\Http\Controllers\InventoryController::class, 'storeVariant'])->name('inventory.variants.store');
    Route::patch('/inventory/variants/{variant}', [\App\Http\Controllers\InventoryController::class, 'updateVariant'])->name('inventory.variants.update');
    Route::delete('/inventory/variants/{variant}', [\App\Http\Controllers\InventoryController::class, 'destroyVariant'])->name('inventory.variants.destroy');
    Route::get('/inventory/products/{product}/purchase-history', [\App\Http\Controllers\PurchaseController::class, 'productHistory'])->name('inventory.products.purchase-history');
    Route::get('/inventory/ledger', [\App\Http\Controllers\InventoryOpsController::class, 'ledger'])->name('inventory.ledger');
    Route::post('/inventory/reconcile', [\App\Http\Controllers\InventoryOpsController::class, 'reconcile'])->name('inventory.reconcile');
    Route::get('/inventory/branches', [\App\Http\Controllers\InventoryOpsController::class, 'branches'])->name('inventory.branches');
    Route::post('/inventory/branches/toggle-stock', [\App\Http\Controllers\InventoryOpsController::class, 'toggleBranchStock'])->name('inventory.branches.toggleStock');
    Route::post('/inventory/branches', [\App\Http\Controllers\InventoryOpsController::class, 'storeBranch'])->name('inventory.branches.store');
    Route::patch('/inventory/branches/{branch}', [\App\Http\Controllers\InventoryOpsController::class, 'updateBranch'])->name('inventory.branches.update');
    Route::delete('/inventory/branches/{branch}', [\App\Http\Controllers\InventoryOpsController::class, 'destroyBranch'])->name('inventory.branches.destroy');
    Route::post('/inventory/transfers', [\App\Http\Controllers\InventoryOpsController::class, 'storeTransfer'])->name('inventory.transfers.store');
    Route::patch('/inventory/transfers/{transfer}', [\App\Http\Controllers\InventoryOpsController::class, 'updateTransfer'])->name('inventory.transfers.update');
    Route::get('/inventory/warranty', [\App\Http\Controllers\InventoryOpsController::class, 'warranty'])->name('inventory.warranty');
    Route::post('/inventory/warranty', [\App\Http\Controllers\InventoryOpsController::class, 'storeClaim'])->name('inventory.warranty.store');
    Route::patch('/inventory/warranty/{claim}', [\App\Http\Controllers\InventoryOpsController::class, 'updateClaim'])->name('inventory.warranty.update');
    Route::post('/inventory/warranty-settings', [\App\Http\Controllers\InventoryOpsController::class, 'saveWarrantySettings'])->name('inventory.warranty.settings');

    // M6 Messages
    Route::get('/messages/inbox', [\App\Http\Controllers\MessagesController::class, 'inbox'])->name('messages.inbox');
    Route::get('/messages/inbox/poll', [\App\Http\Controllers\MessagesController::class, 'poll'])->middleware('throttle:120,1')->name('messages.inbox.poll');
    Route::get('/messages/audio/{message}', [\App\Http\Controllers\MessagesController::class, 'streamAudio'])->name('messages.audio');
    Route::get('/messages/products/search', [\App\Http\Controllers\MessagesController::class, 'searchProducts'])->middleware('throttle:60,1')->name('messages.products.search');
    Route::post('/messages/conversations/{conversation}/read', [\App\Http\Controllers\MessagesController::class, 'markRead'])->name('messages.conversations.read');
    Route::post('/messages/conversations/{conversation}/product', [\App\Http\Controllers\MessagesController::class, 'setProduct'])->name('messages.conversations.product');
    Route::post('/messages/conversations/{conversation}/send-product', [\App\Http\Controllers\MessagesController::class, 'sendProduct'])->middleware('throttle:30,1')->name('messages.conversations.sendProduct');
    Route::post('/messages/conversations/{conversation}/summary/regenerate', [\App\Http\Controllers\MessagesController::class, 'regenerateSummary'])->middleware('throttle:15,1')->name('messages.conversations.summaryRegenerate');
    Route::get('/messages/handoffs', [\App\Http\Controllers\MessagesController::class, 'handoffs'])->name('messages.handoffs');
    Route::post('/messages/panic', [\App\Http\Controllers\MessagesController::class, 'panic'])->name('messages.panic');
    Route::post('/messages/conversations/{conversation}/reply', [\App\Http\Controllers\MessagesController::class, 'reply'])->name('messages.reply');
    Route::post('/messages/conversations/{conversation}/toggle-ai', [\App\Http\Controllers\MessagesController::class, 'toggleAi'])->name('messages.toggleAi');
    Route::post('/messages/conversations/{conversation}/note', [\App\Http\Controllers\MessagesController::class, 'saveNote'])->name('messages.conversations.note');
    Route::post('/messages/conversations/{conversation}/assign', [\App\Http\Controllers\MessagesController::class, 'assignStaff'])->name('messages.conversations.assign');
    Route::post('/messages/conversations/{conversation}/block', [\App\Http\Controllers\MessagesController::class, 'toggleBlock'])->name('messages.conversations.block');
    Route::post('/messages/conversations/{conversation}/summary', [\App\Http\Controllers\MessagesController::class, 'updateSummary'])->name('messages.conversations.summary');
    Route::post('/messages/conversations/{conversation}/ai-mode', [\App\Http\Controllers\MessagesController::class, 'updateAiMode'])->name('messages.conversations.aiMode');
    Route::post('/messages/conversations/{conversation}/delete-contact-data', [\App\Http\Controllers\MessagesController::class, 'deleteContactData'])->middleware('throttle:10,1')->name('messages.conversations.deleteContact');
    Route::post('/messages/handoffs/{handoff}/claim', [\App\Http\Controllers\MessagesController::class, 'claimHandoff'])->name('messages.handoffs.claim');
    Route::post('/messages/handoffs/{handoff}/resolve', [\App\Http\Controllers\MessagesController::class, 'resolveHandoff'])->name('messages.handoffs.resolve');
    Route::post('/messages/drafts/{message}/approve', [\App\Http\Controllers\MessagesController::class, 'approveDraft'])->name('messages.drafts.approve');
    Route::post('/messages/drafts/{message}/reject', [\App\Http\Controllers\MessagesController::class, 'rejectDraft'])->name('messages.drafts.reject');
    Route::get('/messages/activity', [\App\Http\Controllers\MessagesController::class, 'activity'])->name('messages.activity');
    Route::post('/messages/activity/{activity}/correct', [\App\Http\Controllers\MessagesController::class, 'correctActivity'])->middleware('throttle:ai-interactive')->name('messages.activity.correct');
    Route::get('/messages/comments', [\App\Http\Controllers\CommentsController::class, 'index'])->name('messages.comments');
    Route::post('/messages/comments/{comment}/reply', [\App\Http\Controllers\CommentsController::class, 'reply'])->name('messages.comments.reply');
    Route::post('/messages/comments/{comment}/ai-draft', [\App\Http\Controllers\CommentsController::class, 'aiDraft'])->middleware('throttle:ai-interactive')->name('messages.comments.aiDraft');
    Route::post('/messages/comments/{comment}/private-reply', [\App\Http\Controllers\CommentsController::class, 'privateReply'])->name('messages.comments.private');
    Route::post('/messages/comments/{comment}/like', [\App\Http\Controllers\CommentsController::class, 'like'])->name('messages.comments.like');
    Route::post('/messages/comments/{comment}/hide', [\App\Http\Controllers\CommentsController::class, 'hide'])->name('messages.comments.hide');
    Route::post('/messages/comments/{comment}/done', [\App\Http\Controllers\CommentsController::class, 'done'])->name('messages.comments.done');
    Route::delete('/messages/comments/{comment}', [\App\Http\Controllers\CommentsController::class, 'destroy'])->name('messages.comments.destroy');
    Route::post('/messages/comment-replies/{reply}/approve', [\App\Http\Controllers\CommentsController::class, 'approveReply'])->name('messages.commentReplies.approve');
    Route::post('/messages/comment-replies/{reply}/reject', [\App\Http\Controllers\CommentsController::class, 'rejectReply'])->name('messages.commentReplies.reject');

    // Settings → AI & Auto Reply (M6)
    Route::post('/settings/ai-rules', [SettingsController::class, 'storeAiRule'])->name('settings.aiRules.store');
    Route::patch('/settings/ai-rules/{rule}', [SettingsController::class, 'updateAiRule'])->name('settings.aiRules.update');
    Route::delete('/settings/ai-rules/{rule}', [SettingsController::class, 'deleteAiRule'])->name('settings.aiRules.destroy');
    Route::post('/settings/ai-rules/test', [SettingsController::class, 'testAiRule'])->name('settings.aiRules.test');
    Route::post('/settings/ai-reply', [SettingsController::class, 'updateAiReply'])->name('settings.aiReply');
    Route::post('/settings/ai-negotiation', [SettingsController::class, 'updateAiNegotiation'])->name('settings.aiNegotiation');
    Route::post('/settings/ai-negotiation/products', [SettingsController::class, 'updateProductDiscounts'])->name('settings.aiNegotiation.products');
    Route::post('/settings/ai-talker', [SettingsController::class, 'updateAiTalker'])->name('settings.aiTalker');
    Route::post('/settings/ai-talker/test', [SettingsController::class, 'testAiTalker'])->middleware('throttle:ai-interactive')->name('settings.aiTalker.test');
    Route::post('/settings/ai-behavior', [SettingsController::class, 'updateAiBehavior'])->name('settings.aiBehavior');
    Route::post('/settings/ai-knowledge', [SettingsController::class, 'storeKnowledge'])->name('settings.aiKnowledge.store');
    Route::patch('/settings/ai-knowledge/{entry}', [SettingsController::class, 'updateKnowledge'])->name('settings.aiKnowledge.update');
    Route::delete('/settings/ai-knowledge/{entry}', [SettingsController::class, 'deleteKnowledge'])->name('settings.aiKnowledge.destroy');
    Route::post('/settings/ai-training/rules', [SettingsController::class, 'storeShopRule'])->name('settings.aiTraining.rules.store');
    Route::delete('/settings/ai-training/rules/{index}', [SettingsController::class, 'deleteShopRule'])->whereNumber('index')->name('settings.aiTraining.rules.destroy');
    Route::post('/settings/ai-training/profile', [SettingsController::class, 'updateTrainingProfile'])->name('settings.aiTraining.profile');
    Route::post('/settings/ai-training/test', [SettingsController::class, 'testTraining'])->middleware('throttle:ai-interactive')->name('settings.aiTraining.test');
    Route::post('/settings/ai-training/teach', [SettingsController::class, 'teachTraining'])->name('settings.aiTraining.teach');
    Route::post('/settings/ai-training/learn', [SettingsController::class, 'learnFromChats'])->middleware('throttle:ai-interactive')->name('settings.aiTraining.learn');
    Route::post('/settings/ai-training/suggestions/{index}/approve', [SettingsController::class, 'approveSuggestion'])->whereNumber('index')->name('settings.aiTraining.suggestions.approve');
    Route::post('/settings/ai-training/suggestions/{index}/reject', [SettingsController::class, 'rejectSuggestion'])->whereNumber('index')->name('settings.aiTraining.suggestions.reject');
    Route::post('/settings/ai-proposals/{proposal}/approve', [SettingsController::class, 'approveProposal'])->name('settings.aiProposals.approve');
    Route::post('/settings/ai-proposals/{proposal}/reject', [SettingsController::class, 'rejectProposal'])->name('settings.aiProposals.reject');
    Route::post('/settings/ai-proposals/{proposal}/dismiss', [SettingsController::class, 'dismissProposal'])->name('settings.aiProposals.dismiss');
    Route::post('/settings/ai-policies', [SettingsController::class, 'savePolicy'])->name('settings.aiPolicies.save');
    Route::post('/settings/ai-post-mappings', [SettingsController::class, 'savePostMapping'])->name('settings.aiPostMappings.save');

    // M7 Customers (seller-facing) — single direct list & full details report (Bulk Upload removed)
    Route::get('/customers', [\App\Http\Controllers\CustomersController::class, 'index'])->name('customers.index');
    Route::post('/customers', [\App\Http\Controllers\CustomersController::class, 'store'])->name('customers.store');
    Route::get('/customers/upload', fn () => redirect()->route('customers.index'))->name('customers.upload');
    Route::get('/customers/{customer}', [\App\Http\Controllers\CustomersController::class, 'show'])->name('customers.show');
    Route::patch('/customers/{customer}', [\App\Http\Controllers\CustomersController::class, 'update'])->name('customers.update');
    Route::delete('/customers/{customer}', [\App\Http\Controllers\CustomersController::class, 'destroy'])->name('customers.destroy');
    Route::post('/customers/{customer}/blacklist', [\App\Http\Controllers\CustomersController::class, 'toggleBlacklist'])->name('customers.blacklist');
    Route::post('/customers/{customer}/loyalty', [\App\Http\Controllers\CustomersController::class, 'adjustLoyalty'])->middleware('throttle:30,1')->name('customers.loyalty');

    // Platform (Super Admin) — Sellers & Packages
    Route::get('/admin', [\App\Http\Controllers\PlatformController::class, 'dashboard'])->name('platform.dashboard');
    Route::get('/admin/sellers', [\App\Http\Controllers\PlatformController::class, 'sellers'])->name('platform.sellers');
    Route::get('/admin/sellers/{business}', [\App\Http\Controllers\PlatformController::class, 'sellerShow'])->name('platform.seller');
    Route::patch('/admin/sellers/{business}', [\App\Http\Controllers\PlatformController::class, 'updateSeller'])->name('platform.seller.update');
    Route::post('/admin/sellers/{business}/subscribe', [\App\Http\Controllers\PlatformController::class, 'subscribe'])->middleware('throttle:30,1')->name('platform.seller.subscribe');
    Route::post('/admin/sellers/{business}/refund-first-purchase', [\App\Http\Controllers\PlatformController::class, 'refundFirstPurchase'])->middleware('throttle:20,1')->name('platform.seller.refund');
    Route::post('/admin/sellers/{business}/payments', [\App\Http\Controllers\PlatformController::class, 'storePayment'])->middleware('throttle:30,1')->name('platform.seller.payment');
    Route::post('/admin/sellers/{business}/points', [\App\Http\Controllers\PlatformController::class, 'addPoints'])->middleware('throttle:30,1')->name('platform.seller.points');
    Route::post('/admin/sellers/{business}/sms-credit', [\App\Http\Controllers\PlatformController::class, 'creditSmsWallet'])->middleware('throttle:30,1')->name('platform.seller.smsCredit');
    Route::post('/admin/sellers/{business}/view', [\App\Http\Controllers\ViewAsController::class, 'enter'])->middleware('throttle:30,1')->name('platform.viewAs.enter');
    Route::post('/admin/view-as/exit', [\App\Http\Controllers\ViewAsController::class, 'exit'])->name('platform.viewAs.exit');
    Route::post('/admin/sellers/{business}/approve', [\App\Http\Controllers\PlatformController::class, 'approveSeller'])->middleware('throttle:30,1')->name('platform.seller.approve');
    Route::post('/admin/sellers/{business}/reject', [\App\Http\Controllers\PlatformController::class, 'rejectSeller'])->middleware('throttle:30,1')->name('platform.seller.reject');
    Route::post('/admin/sellers/{business}/reset-data', [\App\Http\Controllers\PlatformController::class, 'resetShopData'])->middleware('throttle:10,1')->name('platform.seller.resetData');
    Route::post('/admin/sellers/{business}/reset-password', [\App\Http\Controllers\PlatformController::class, 'resetSellerPassword'])->middleware('throttle:10,1')->name('platform.seller.resetPassword');
    Route::get('/admin/packages', [\App\Http\Controllers\PlatformController::class, 'packages'])->name('platform.packages');
    Route::get('/admin/audit-log', [\App\Http\Controllers\PlatformController::class, 'auditLog'])->name('platform.auditLog');
    Route::get('/admin/claims', [\App\Http\Controllers\PlatformController::class, 'claims'])->name('platform.claims');
    Route::post('/admin/claims/{claim}/approve', [\App\Http\Controllers\PlatformController::class, 'approveClaim'])->middleware('throttle:30,1')->name('platform.claims.approve');
    Route::post('/admin/claims/{claim}/reject', [\App\Http\Controllers\PlatformController::class, 'rejectClaim'])->middleware('throttle:30,1')->name('platform.claims.reject');
    // Call Center ADMIN (platform only, prototype call-center-admin.html)
    Route::get('/admin/call-center', [\App\Http\Controllers\CallCenterAdminController::class, 'overview'])->name('platform.callCenter.overview');
    Route::get('/admin/call-center/approvals', [\App\Http\Controllers\CallCenterAdminController::class, 'approvals'])->name('platform.callCenter.approvals');
    Route::post('/admin/call-center/approvals/{payment}/approve', [\App\Http\Controllers\CallCenterAdminController::class, 'approve'])->name('platform.callCenter.approve');
    Route::post('/admin/call-center/approvals/{payment}/reject', [\App\Http\Controllers\CallCenterAdminController::class, 'reject'])->name('platform.callCenter.reject');
    Route::get('/admin/call-center/sellers', [\App\Http\Controllers\CallCenterAdminController::class, 'sellers'])->name('platform.callCenter.sellers');
    Route::post('/admin/call-center/sellers/{business}/adjust-minutes', [\App\Http\Controllers\CallCenterAdminController::class, 'adjustMinutes'])->name('platform.callCenter.adjustMinutes');
    Route::post('/admin/call-center/sellers/{business}/fee-due', [\App\Http\Controllers\CallCenterAdminController::class, 'feeDue'])->name('platform.callCenter.feeDue');
    Route::post('/admin/call-center/sellers/{business}/fee-paid', [\App\Http\Controllers\CallCenterAdminController::class, 'feePaid'])->name('platform.callCenter.feePaid');
    Route::post('/admin/call-center/sellers/{business}/suspend', [\App\Http\Controllers\CallCenterAdminController::class, 'suspend'])->name('platform.callCenter.suspend');
    Route::post('/admin/call-center/sellers/{business}/activate', [\App\Http\Controllers\CallCenterAdminController::class, 'activate'])->name('platform.callCenter.activate');
    Route::post('/admin/call-center/sellers/{business}/release-number', [\App\Http\Controllers\CallCenterAdminController::class, 'releaseNumber'])->name('platform.callCenter.releaseNumber');
    Route::post('/admin/call-center/sellers/{business}/change-package', [\App\Http\Controllers\CallCenterAdminController::class, 'changePackage'])->name('platform.callCenter.changePackage');
    Route::get('/admin/call-center/number-stock', [\App\Http\Controllers\CallCenterAdminController::class, 'numbers'])->name('platform.callCenter.numbers');
    Route::post('/admin/call-center/number-stock', [\App\Http\Controllers\CallCenterAdminController::class, 'storeNumber'])->name('platform.callCenter.numbers.store');
    Route::put('/admin/call-center/number-stock/{number}', [\App\Http\Controllers\CallCenterAdminController::class, 'updateNumber'])->name('platform.callCenter.numbers.update');
    Route::delete('/admin/call-center/number-stock/{number}', [\App\Http\Controllers\CallCenterAdminController::class, 'destroyNumber'])->name('platform.callCenter.numbers.destroy');
    Route::get('/admin/call-center/packages-pricing', [\App\Http\Controllers\CallCenterAdminController::class, 'pricing'])->name('platform.callCenter.pricing');
    Route::put('/admin/call-center/packages-pricing/settings', [\App\Http\Controllers\CallCenterAdminController::class, 'updateSettings'])->name('platform.callCenter.settings.update');
    Route::put('/admin/call-center/packages-pricing/packages/{package}', [\App\Http\Controllers\CallCenterAdminController::class, 'updatePackage'])->name('platform.callCenter.packages.update');
    Route::put('/admin/call-center/packages-pricing/packs/{pack}', [\App\Http\Controllers\CallCenterAdminController::class, 'updatePack'])->name('platform.callCenter.packs.update');
    Route::get('/admin/call-center/usage-reports', [\App\Http\Controllers\CallCenterAdminController::class, 'usage'])->name('platform.callCenter.usage');
    Route::get('/admin/call-center/contact-leads', [\App\Http\Controllers\CallCenterAdminController::class, 'leads'])->name('platform.callCenter.leads');
    Route::post('/admin/call-center/contact-leads/{lead}/status', [\App\Http\Controllers\CallCenterAdminController::class, 'leadStatus'])->name('platform.callCenter.leads.status');
    Route::put('/admin/call-center/contact-leads/{lead}/note', [\App\Http\Controllers\CallCenterAdminController::class, 'leadNote'])->name('platform.callCenter.leads.note');
    Route::get('/admin/call-center/activity-log', [\App\Http\Controllers\CallCenterAdminController::class, 'audit'])->name('platform.callCenter.audit');
    Route::post('/settings/packages', [SettingsController::class, 'storePackage'])->name('settings.packages.store');
    Route::post('/settings/channels', [SettingsController::class, 'updateChannels'])->name('settings.channels');
    Route::post('/settings/channels/check', [SettingsController::class, 'checkChannel'])->name('settings.channels.check');
    Route::post('/settings/my-channels', [\App\Http\Controllers\ChannelConnectionsController::class, 'store'])->name('settings.myChannels.store');
    Route::post('/settings/my-channels/pages', [\App\Http\Controllers\ChannelConnectionsController::class, 'pages'])->middleware('throttle:20,1')->name('settings.myChannels.pages');
    Route::post('/settings/my-channels/check', [\App\Http\Controllers\ChannelConnectionsController::class, 'check'])->name('settings.myChannels.check');
    Route::post('/settings/my-channels/disconnect', [\App\Http\Controllers\ChannelConnectionsController::class, 'disconnect'])->name('settings.myChannels.disconnect');
    // Seller Zernio self-connect (Facebook Page Messenger only, disabled by default per shop).
    Route::get('/settings/zernio/status', [\App\Http\Controllers\ZernioConnectController::class, 'status'])->middleware('throttle:zernio-connect')->name('settings.zernio.status');
    Route::post('/settings/zernio/connect', [\App\Http\Controllers\ZernioConnectController::class, 'start'])->middleware('throttle:zernio-connect')->name('settings.zernio.connect');
    Route::get('/settings/zernio/callback', [\App\Http\Controllers\ZernioConnectController::class, 'callback'])->middleware('throttle:zernio-connect')->name('settings.zernio.callback');
    Route::post('/settings/zernio/disconnect', [\App\Http\Controllers\ZernioConnectController::class, 'disconnect'])->middleware('throttle:zernio-connect')->name('settings.zernio.disconnect');
    // Neutral seller-facing Messenger connect/disconnect aliases (zero internal transport naming in seller UI).
    Route::post('/settings/channels/messenger/connect', [\App\Http\Controllers\ZernioConnectController::class, 'start'])->middleware('throttle:zernio-connect')->name('settings.channels.messenger.connect');
    Route::post('/settings/channels/messenger/disconnect', [\App\Http\Controllers\ZernioConnectController::class, 'disconnect'])->middleware('throttle:zernio-connect')->name('settings.channels.messenger.disconnect');
    // Direct WhatsApp Cloud API (seller-own-token, gated by seller_settings.whatsapp_direct_enabled).
    Route::get('/settings/whatsapp/status', [\App\Http\Controllers\WhatsAppSettingsController::class, 'status'])->middleware('throttle:60,1')->name('settings.whatsapp.status');
    Route::post('/settings/whatsapp/connect', [\App\Http\Controllers\WhatsAppSettingsController::class, 'connect'])->middleware('throttle:30,1')->name('settings.whatsapp.connect');
    Route::post('/settings/whatsapp/reconnect', [\App\Http\Controllers\WhatsAppSettingsController::class, 'reconnect'])->middleware('throttle:30,1')->name('settings.whatsapp.reconnect');
    Route::post('/settings/whatsapp/test', [\App\Http\Controllers\WhatsAppSettingsController::class, 'test'])->middleware('throttle:20,1')->name('settings.whatsapp.test');
    Route::post('/settings/whatsapp/subscribe', [\App\Http\Controllers\WhatsAppSettingsController::class, 'subscribe'])->middleware('throttle:20,1')->name('settings.whatsapp.subscribe');
    Route::get('/settings/whatsapp/templates', [\App\Http\Controllers\WhatsAppSettingsController::class, 'templates'])->middleware('throttle:60,1')->name('settings.whatsapp.templates');
    Route::post('/settings/whatsapp/templates/sync', [\App\Http\Controllers\WhatsAppSettingsController::class, 'syncTemplates'])->middleware('throttle:20,1')->name('settings.whatsapp.templates.sync');
    Route::post('/settings/whatsapp/templates/{template}/purpose', [\App\Http\Controllers\WhatsAppSettingsController::class, 'mapTemplatePurpose'])->middleware('throttle:30,1')->name('settings.whatsapp.templates.purpose');
    Route::delete('/settings/whatsapp', [\App\Http\Controllers\WhatsAppSettingsController::class, 'disconnect'])->middleware('throttle:20,1')->name('settings.whatsapp.disconnect');
    // Step 8: Seller setup guides for WhatsApp Cloud API (Direct) and Facebook Page (Messenger).
    Route::get('/help/whatsapp-setup', [\App\Http\Controllers\ChannelSetupGuideController::class, 'whatsapp'])->name('help.whatsapp.setup');
    Route::get('/help/facebook-setup', [\App\Http\Controllers\ChannelSetupGuideController::class, 'facebook'])->name('help.facebook.setup');
    Route::get('/help/tiktok-setup', [\App\Http\Controllers\ChannelSetupGuideController::class, 'tiktok'])->name('help.tiktok.setup');
    Route::post('/settings/channels/tiktok/connect', [\App\Http\Controllers\ZernioConnectController::class, 'startTikTok'])->middleware('throttle:zernio-connect')->name('settings.channels.tiktok.connect');
    Route::get('/settings/channels/tiktok/callback', [\App\Http\Controllers\ZernioConnectController::class, 'callback'])->middleware('throttle:zernio-connect')->name('settings.channels.tiktok.callback');
    Route::post('/settings/channels/tiktok/preferences', [\App\Http\Controllers\TikTokChannelController::class, 'updatePreferences'])->middleware('throttle:30,1')->name('settings.channels.tiktok.preferences');
    Route::post('/settings/channels/tiktok/disconnect', [\App\Http\Controllers\TikTokChannelController::class, 'disconnect'])->middleware('throttle:20,1')->name('settings.channels.tiktok.disconnect');
    // Instagram Messaging OAuth connection lifecycle (seller-scoped, token-free status, Professional accounts only).
    Route::get('/settings/channels/instagram/status', [\App\Http\Controllers\ZernioConnectController::class, 'statusInstagram'])->middleware('throttle:zernio-connect')->name('settings.channels.instagram.status');
    Route::post('/settings/channels/instagram/connect', [\App\Http\Controllers\ZernioConnectController::class, 'startInstagram'])->middleware('throttle:zernio-connect')->name('settings.channels.instagram.connect');
    Route::get('/settings/channels/instagram/callback', [\App\Http\Controllers\ZernioConnectController::class, 'callback'])->middleware('throttle:zernio-connect')->name('settings.channels.instagram.callback');
    Route::post('/settings/channels/instagram/disconnect', [\App\Http\Controllers\ZernioConnectController::class, 'disconnectInstagram'])->middleware('throttle:zernio-connect')->name('settings.channels.instagram.disconnect');
    // Phase 7/9: Seller-scoped Automatic AI Follow-up controls (distinct from manual CRM follow_ups).
    Route::get('/settings/ai-followups', [\App\Http\Controllers\AiFollowUpController::class, 'index'])->middleware('throttle:60,1')->name('settings.aiFollowups.index');
    Route::post('/settings/ai-followups/settings', [\App\Http\Controllers\AiFollowUpController::class, 'updateSettings'])->middleware('throttle:30,1')->name('settings.aiFollowups.settings');
    Route::post('/settings/ai-followups/{followUp}/cancel', [\App\Http\Controllers\AiFollowUpController::class, 'cancel'])->middleware('throttle:30,1')->name('settings.aiFollowups.cancel');
    Route::post('/settings/ai-followups/conversations/{conversation}/pause', [\App\Http\Controllers\AiFollowUpController::class, 'pauseConversation'])->middleware('throttle:30,1')->name('settings.aiFollowups.pauseConversation');
    Route::post('/comments/{comment}/tiktok-moderate', [\App\Http\Controllers\TikTokChannelController::class, 'moderateComment'])->middleware('throttle:30,1')->name('comments.tiktok.moderate');
    Route::patch('/settings/packages/{package}', [SettingsController::class, 'updatePackage'])->name('settings.packages.update');
    Route::delete('/settings/packages/{package}', [SettingsController::class, 'deletePackage'])->name('settings.packages.destroy');
    Route::post('/settings/pricing', [SettingsController::class, 'updatePricing'])->name('settings.pricing');
    Route::post('/settings/registration', [SettingsController::class, 'updateRegistration'])->name('settings.registration');
    // Platform-dynamic Settings (2026-12-19): the six admin sections,
    // one JSON row each in platform_settings. Platform admin only
    // (registry + controller check; view-as admin keeps full power).
    // Maintenance / registration are enforced by middleware; the SMS,
    // courier, call-pricing and AI sections are stored + props only -
    // the live engines keep their existing settings and tables.
    Route::post('/admin/settings/branding', [\App\Http\Controllers\PlatformSettingsController::class, 'branding'])->name('platform.settings.branding');
    Route::post('/admin/settings/landing', [\App\Http\Controllers\PlatformSettingsController::class, 'landing'])->name('platform.settings.landing');
    Route::post('/admin/settings/sms-otp', [\App\Http\Controllers\PlatformSettingsController::class, 'smsOtp'])->name('platform.settings.smsOtp');
    Route::post('/admin/settings/courier-platform', [\App\Http\Controllers\PlatformSettingsController::class, 'courierPlatform'])->name('platform.settings.courierPlatform');
    Route::post('/admin/settings/courier-platform/test-fraud', [\App\Http\Controllers\PlatformSettingsController::class, 'testCentralFraud'])->middleware('throttle:30,1')->name('platform.settings.courierPlatform.testFraud');
    Route::post('/admin/settings/call-center-pricing', [\App\Http\Controllers\PlatformSettingsController::class, 'callCenterPricing'])->name('platform.settings.callCenterPricing');
    Route::post('/admin/settings/ai-limits', [\App\Http\Controllers\PlatformSettingsController::class, 'aiLimits'])->name('platform.settings.aiLimits');
    Route::get('/admin/ai-integration', [\App\Http\Controllers\PlatformSettingsController::class, 'aiIntegrationPage'])->name('platform.aiIntegration');
    Route::post('/admin/settings/ai-integration', [\App\Http\Controllers\PlatformSettingsController::class, 'aiIntegration'])->middleware('throttle:30,1')->name('platform.settings.aiIntegration');
    Route::post('/admin/settings/ai-integration/test', [\App\Http\Controllers\PlatformSettingsController::class, 'aiIntegrationTest'])->middleware('throttle:ai-interactive')->name('platform.settings.aiIntegration.test');
    Route::post('/admin/settings/ai-integration/seller/{business}', [\App\Http\Controllers\PlatformSettingsController::class, 'aiIntegrationSeller'])->middleware('throttle:30,1')->name('platform.settings.aiIntegration.seller');
    Route::post('/admin/settings/ai-integration/seller/{business}/pipeline-mode', [\App\Http\Controllers\PlatformSettingsController::class, 'aiPipelineMode'])->middleware('throttle:30,1')->name('platform.settings.aiIntegration.pipelineMode');
    Route::post('/admin/settings/ai-integration/seller/{business}/controls', [\App\Http\Controllers\PlatformSettingsController::class, 'aiSellerControls'])->middleware('throttle:30,1')->name('platform.settings.aiIntegration.sellerControls');
    Route::post('/admin/settings/ai-integration/force-legacy', [\App\Http\Controllers\PlatformSettingsController::class, 'aiForceLegacy'])->middleware('throttle:30,1')->name('platform.settings.aiIntegration.forceLegacy');
    Route::post('/admin/settings/ai-integration/test-message', [\App\Http\Controllers\PlatformSettingsController::class, 'aiIntegrationTestMessage'])->middleware('throttle:ai-interactive')->name('platform.settings.aiIntegration.testMessage');
    Route::get('/admin/settings/ai-integration/pool', [\App\Http\Controllers\PlatformSettingsController::class, 'geminiPoolIndex'])->middleware('throttle:60,1')->name('platform.settings.aiIntegration.poolIndex');
    Route::post('/admin/settings/ai-integration/pool', [\App\Http\Controllers\PlatformSettingsController::class, 'geminiPoolStore'])->middleware('throttle:30,1')->name('platform.settings.aiIntegration.poolStore');
    Route::put('/admin/settings/ai-integration/pool/{apiConfig}', [\App\Http\Controllers\PlatformSettingsController::class, 'geminiPoolUpdate'])->middleware('throttle:30,1')->name('platform.settings.aiIntegration.poolUpdate');
    Route::delete('/admin/settings/ai-integration/pool/{apiConfig}', [\App\Http\Controllers\PlatformSettingsController::class, 'geminiPoolDestroy'])->middleware('throttle:30,1')->name('platform.settings.aiIntegration.poolDestroy');
    Route::post('/admin/settings/ai-integration/pool/{apiConfig}/toggle', [\App\Http\Controllers\PlatformSettingsController::class, 'geminiPoolToggle'])->middleware('throttle:30,1')->name('platform.settings.aiIntegration.poolToggle');
    Route::post('/admin/settings/ai-integration/pool/{apiConfig}/primary', [\App\Http\Controllers\PlatformSettingsController::class, 'geminiPoolSetPrimary'])->middleware('throttle:30,1')->name('platform.settings.aiIntegration.poolPrimary');
    Route::post('/admin/settings/ai-integration/pool/{apiConfig}/test', [\App\Http\Controllers\PlatformSettingsController::class, 'geminiPoolTestOne'])->middleware('throttle:ai-interactive')->name('platform.settings.aiIntegration.poolTestOne');
    Route::post('/admin/settings/ai-integration/pool/test-raw', [\App\Http\Controllers\PlatformSettingsController::class, 'geminiPoolTestRaw'])->middleware('throttle:ai-interactive')->name('platform.settings.aiIntegration.poolTestRaw');
    Route::post('/admin/settings/ai-integration/pool/test-pool', [\App\Http\Controllers\PlatformSettingsController::class, 'geminiPoolTestFull'])->middleware('throttle:ai-interactive')->name('platform.settings.aiIntegration.poolTestFull');
    Route::get('/admin/settings/ai-integration/pool/{apiConfig}/usage', [\App\Http\Controllers\PlatformSettingsController::class, 'geminiPoolUsage'])->middleware('throttle:60,1')->name('platform.settings.aiIntegration.poolUsage');
    // Zernio transport (platform admin only): encrypted key/secret + account-to-shop mapping.
    Route::get('/admin/settings/zernio/status', [\App\Http\Controllers\ZernioSettingsController::class, 'status'])->middleware('throttle:30,1')->name('platform.settings.zernio.status');
    Route::get('/admin/settings/zernio/accounts', [\App\Http\Controllers\ZernioSettingsController::class, 'accounts'])->middleware('throttle:30,1')->name('platform.settings.zernio.accounts');
    Route::get('/admin/settings/zernio/webhook-status', [\App\Http\Controllers\ZernioSettingsController::class, 'webhookStatus'])->middleware('throttle:30,1')->name('platform.settings.zernio.webhookStatus');
    Route::post('/admin/settings/zernio/webhook-fix', [\App\Http\Controllers\ZernioSettingsController::class, 'fixWebhook'])->middleware('throttle:20,1')->name('platform.settings.zernio.webhookFix');
    Route::post('/admin/settings/zernio', [\App\Http\Controllers\ZernioSettingsController::class, 'save'])->middleware('throttle:30,1')->name('platform.settings.zernio');
    Route::post('/admin/settings/zernio/mapping', [\App\Http\Controllers\ZernioSettingsController::class, 'mapping'])->middleware('throttle:30,1')->name('platform.settings.zernio.mapping');
    Route::delete('/admin/settings/zernio/mapping/{connection}', [\App\Http\Controllers\ZernioSettingsController::class, 'unmap'])->middleware('throttle:30,1')->name('platform.settings.zernio.unmap');
    Route::post('/admin/settings/zernio/seller/{business}', [\App\Http\Controllers\ZernioSettingsController::class, 'toggleSeller'])->middleware('throttle:30,1')->name('platform.settings.zernio.seller');
    Route::post('/admin/sellers/{business}/whatsapp-direct', [\App\Http\Controllers\WhatsAppSettingsController::class, 'adminToggleDirect'])->middleware('throttle:30,1')->name('platform.settings.whatsapp.seller');
    Route::get('/admin/settings/whatsapp/usage', [\App\Http\Controllers\WhatsAppSettingsController::class, 'adminUsage'])->middleware('throttle:30,1')->name('platform.settings.whatsapp.usage');
    Route::post('/admin/sellers/{business}/tiktok', [\App\Http\Controllers\TikTokChannelController::class, 'adminToggle'])->middleware('throttle:30,1')->name('platform.settings.tiktok.seller');

    // M19 Pricing — the seller's points page + self-serve purchase flow
    Route::get('/account/status', [\App\Http\Controllers\AccountStatusController::class, 'index'])->name('account.status');
    Route::get('/billing', [\App\Http\Controllers\BillingController::class, 'index'])->name('billing');
    Route::post('/billing/claims', [\App\Http\Controllers\BillingController::class, 'storeClaim'])->name('billing.claims.store');
    Route::post('/billing/claims/{claim}/submit', [\App\Http\Controllers\BillingController::class, 'submitClaim'])->name('billing.claims.submit');
    Route::get('/billing/pay/{claim}', [\App\Http\Controllers\BillingController::class, 'payPage'])->name('billing.pay');
    Route::post('/billing/pay/{claim}/complete', [\App\Http\Controllers\BillingController::class, 'payComplete'])->name('billing.pay.complete');

    // M18 Storefront — seller section (merged redesign: wizard, My Pages,
    // Store Settings, Connect Website; menu state is server-computed).
    Route::get('/storefront', [\App\Http\Controllers\StorefrontController::class, 'overview'])->name('storefront.overview');
    Route::get('/storefront/state', [\App\Http\Controllers\StorefrontController::class, 'state'])->name('storefront.state');
    Route::post('/storefront/publish', [\App\Http\Controllers\StorefrontController::class, 'publish'])->name('storefront.publish');
    Route::post('/storefront/unpublish', [\App\Http\Controllers\StorefrontController::class, 'unpublish'])->name('storefront.unpublish');
    Route::post('/storefront/reset-hosted', [\App\Http\Controllers\StorefrontController::class, 'resetHosted'])->name('storefront.reset-hosted');
    // Wizard
    Route::get('/storefront/edit', [\App\Http\Controllers\StorefrontController::class, 'editStore'])->name('storefront.edit');
    Route::get('/storefront/wizard', [\App\Http\Controllers\StorefrontController::class, 'wizard'])->name('storefront.wizard');
Route::get('/storefront/builder-frame', [\App\Http\Controllers\StorefrontController::class, 'builderFrame'])->name('storefront.builder-frame');
    Route::post('/storefront/onboarding', [\App\Http\Controllers\StorefrontController::class, 'saveOnboarding'])->name('storefront.onboarding.save');
    Route::post('/storefront/wizard/publish', [\App\Http\Controllers\StorefrontController::class, 'wizardPublish'])->name('storefront.wizard.publish');
    Route::get('/storefront/published', [\App\Http\Controllers\StorefrontController::class, 'wizardDone'])->name('storefront.published');
    Route::post('/storefront/logo', [\App\Http\Controllers\StorefrontController::class, 'uploadLogo'])->name('storefront.logo');
    // Gemini-powered "Ask Scalenow Bd" header assistant
    Route::post('/assistant/ask', [\App\Http\Controllers\AssistantController::class, 'ask'])->middleware('throttle:20,1')->name('assistant.ask');
    // Storefront Products catalog (auto-synced from Inventory, grouped by category)
    Route::get('/storefront/products', [\App\Http\Controllers\StorefrontController::class, 'products'])->name('storefront.products');
    Route::post('/storefront/products/mode', [\App\Http\Controllers\StorefrontController::class, 'updateCatalogMode'])->name('storefront.products.mode');
    Route::post('/storefront/products/toggle', [\App\Http\Controllers\StorefrontController::class, 'toggleProductVisibility'])->name('storefront.products.toggle');
    Route::post('/storefront/products/featured', [\App\Http\Controllers\StorefrontController::class, 'toggleProductFeatured'])->name('storefront.products.featured');
    Route::post('/storefront/products/bulk', [\App\Http\Controllers\StorefrontController::class, 'bulkProductVisibility'])->name('storefront.products.bulk');
    Route::post('/storefront/products/category', [\App\Http\Controllers\StorefrontController::class, 'updateProductCategory'])->name('storefront.products.category');
    // Storefront Gemini AI builder command (7-step wizard & page editor)
    Route::post('/storefront/ai/command', [\App\Http\Controllers\StorefrontAiController::class, 'command'])->middleware('throttle:30,1')->name('storefront.ai.command');
Route::post('/storefront/ai/sfx', [\App\Http\Controllers\StorefrontAiController::class, 'sfx'])->middleware('throttle:30,1')->name('storefront.ai.sfx');
    // Unified Pages & Store Editor
    Route::get('/storefront/pages', [\App\Http\Controllers\StorefrontController::class, 'pages'])->name('storefront.pages');
    Route::post('/storefront/pages', [\App\Http\Controllers\StorefrontController::class, 'createPage'])->name('storefront.pages.create');
    Route::patch('/storefront/pages/{page}/meta', [\App\Http\Controllers\StorefrontController::class, 'updatePageMeta'])->whereNumber('page')->name('storefront.pages.meta');
    Route::get('/storefront/pages/{page}/edit', [\App\Http\Controllers\StorefrontController::class, 'editPage'])->whereNumber('page')->name('storefront.pages.edit');
    Route::get('/storefront/pages/{page}/preview', [\App\Http\Controllers\StorefrontController::class, 'previewPage'])->whereNumber('page')->name('storefront.pages.preview');
    Route::post('/storefront/pages/{page}/draft', [\App\Http\Controllers\StorefrontController::class, 'saveDraft'])->whereNumber('page')->name('storefront.pages.draft');
    Route::post('/storefront/pages/{page}/publish', [\App\Http\Controllers\StorefrontController::class, 'publishPage'])->whereNumber('page')->name('storefront.pages.publish');
    Route::post('/storefront/pages/{page}/duplicate', [\App\Http\Controllers\StorefrontController::class, 'duplicatePage'])->whereNumber('page')->name('storefront.pages.duplicate');
    Route::post('/storefront/pages/{page}/pause', [\App\Http\Controllers\StorefrontController::class, 'pausePage'])->whereNumber('page')->name('storefront.pages.pause');
    Route::post('/storefront/pages/{page}/resume', [\App\Http\Controllers\StorefrontController::class, 'resumePage'])->whereNumber('page')->name('storefront.pages.resume');
    Route::post('/storefront/pages/{page}/restore/{version}', [\App\Http\Controllers\StorefrontController::class, 'restorePage'])->whereNumber('page')->whereNumber('version')->name('storefront.pages.restore');
    Route::delete('/storefront/pages/{page}', [\App\Http\Controllers\StorefrontController::class, 'deletePage'])->whereNumber('page')->name('storefront.pages.delete');
    // Store Settings (accordion) + Door 2 Connect Website
    Route::get('/storefront/settings', [\App\Http\Controllers\StorefrontController::class, 'settingsPage'])->name('storefront.settings');
    Route::post('/storefront/settings', [\App\Http\Controllers\StorefrontController::class, 'saveSettings'])->name('storefront.settings.save');
    Route::get('/storefront/setup', [\App\Http\Controllers\StorefrontController::class, 'setup'])->name('storefront.setup');
    Route::get('/storefront/connect', [\App\Http\Controllers\StorefrontController::class, 'connect'])->name('storefront.connect');
    Route::post('/storefront/connect/key', [\App\Http\Controllers\StorefrontController::class, 'connectKey'])->name('storefront.connect.key');
    Route::post('/storefront/connect/webhook', [\App\Http\Controllers\StorefrontController::class, 'connectWebhook'])->middleware('throttle:60,1')->name('storefront.connect.webhook');
    Route::post('/storefront/connect/test-order', [\App\Http\Controllers\StorefrontController::class, 'connectTestOrder'])->middleware('throttle:20,1')->name('storefront.connect.test');
    // Website integrations (WooCommerce + custom site): JSON endpoints
    // backing the Connect page sections. The business always comes from
    // the logged-in seller's session, never from the request.
    Route::get('/storefront/integrations/keys', [\App\Http\Controllers\Integrations\ApiKeyController::class, 'index'])->name('integrations.api-keys.index');
    Route::post('/storefront/integrations/keys', [\App\Http\Controllers\Integrations\ApiKeyController::class, 'store'])->middleware('throttle:30,1')->name('integrations.api-keys.store');
    Route::delete('/storefront/integrations/keys/{id}', [\App\Http\Controllers\Integrations\ApiKeyController::class, 'revoke'])->whereNumber('id')->middleware('throttle:30,1')->name('integrations.api-keys.destroy');
    Route::get('/storefront/integrations/webhook', [\App\Http\Controllers\Integrations\WebhookSettingsController::class, 'show'])->middleware('throttle:60,1')->name('integrations.webhook-settings.show');
    Route::put('/storefront/integrations/webhook', [\App\Http\Controllers\Integrations\WebhookSettingsController::class, 'save'])->middleware('throttle:60,1')->name('integrations.webhook-settings.update');
    Route::post('/storefront/integrations/webhook/test', [\App\Http\Controllers\Integrations\WebhookSettingsController::class, 'test'])->middleware('throttle:30,1')->name('integrations.webhook-settings.test');
    Route::post('/storefront/integrations/webhook/secret', [\App\Http\Controllers\Integrations\WebhookSettingsController::class, 'rotateSecret'])->middleware('throttle:20,1')->name('integrations.webhook-settings.secret');
    Route::post('/storefront/integrations/webhook/enable', [\App\Http\Controllers\Integrations\WebhookSettingsController::class, 'enable'])->middleware('throttle:30,1')->name('integrations.webhook-settings.enable');
    Route::post('/storefront/integrations/webhook/disable', [\App\Http\Controllers\Integrations\WebhookSettingsController::class, 'disable'])->middleware('throttle:30,1')->name('integrations.webhook-settings.disable');
    Route::get('/storefront/integrations/woo', [\App\Http\Controllers\Integrations\WooConnectController::class, 'show'])->middleware('throttle:60,1')->name('integrations.woo.show');
    Route::get('/storefront/integrations/woo/events', [\App\Http\Controllers\Integrations\WooConnectController::class, 'events'])->middleware('throttle:60,1')->name('integrations.woo.events');
    Route::post('/storefront/integrations/woo', [\App\Http\Controllers\Integrations\WooConnectController::class, 'store'])->middleware('throttle:20,1')->name('integrations.woo.store');
    Route::post('/storefront/integrations/woo/auth-start', [\App\Http\Controllers\Integrations\WooConnectController::class, 'authStart'])->middleware('throttle:20,1')->name('integrations.woo.auth-start');
    Route::post('/storefront/integrations/woo/import-history', [\App\Http\Controllers\Integrations\WooConnectController::class, 'importHistory'])->middleware('throttle:10,1')->name('integrations.woo.import-history');
    Route::delete('/storefront/integrations/woo', [\App\Http\Controllers\Integrations\WooConnectController::class, 'destroy'])->name('integrations.woo.destroy');
    Route::get('/storefront/integrations/woo/status-map', [\App\Http\Controllers\Integrations\WooStatusMapController::class, 'show'])->name('integrations.woo.status-map.show');
    Route::put('/storefront/integrations/woo/status-map', [\App\Http\Controllers\Integrations\WooStatusMapController::class, 'update'])->name('integrations.woo.status-map.update');
    Route::get('/storefront/integrations/products/unmatched', [\App\Http\Controllers\Integrations\ProductMappingController::class, 'unmatched'])->name('integrations.product-mapping.index');
    Route::get('/storefront/integrations/products/local', [\App\Http\Controllers\Integrations\ProductMappingController::class, 'localSearch'])->name('integrations.product-mapping.search');
    Route::post('/storefront/integrations/products/match', [\App\Http\Controllers\Integrations\ProductMappingController::class, 'match'])->name('integrations.product-mapping.match');
    Route::post('/storefront/integrations/products/auto-match', [\App\Http\Controllers\Integrations\ProductMappingController::class, 'autoMatch'])->name('integrations.product-mapping.auto-match');
    Route::get('/storefront/integrations/products/summary', [\App\Http\Controllers\Integrations\ProductMappingController::class, 'summary'])->name('integrations.product-mapping.summary');
    Route::get('/storefront/integrations/connections/{connection}/health', [\App\Http\Controllers\Integrations\ConnectionHealthController::class, 'show'])->whereNumber('connection')->name('integrations.connections.health');
    // Kept endpoints (availability, branding save, images, domains CRUD)
    Route::get('/storefront/availability', [\App\Http\Controllers\StorefrontController::class, 'availability'])->name('storefront.availability');
    Route::post('/storefront/subdomain', [\App\Http\Controllers\StorefrontController::class, 'saveSubdomain'])->name('storefront.subdomain.save');
    Route::post('/storefront/branding', [\App\Http\Controllers\StorefrontController::class, 'saveBranding'])->name('storefront.branding.save');
    Route::post('/storefront/builder', [\App\Http\Controllers\StorefrontController::class, 'saveBlocks'])->name('storefront.builder.save');
    Route::post('/storefront/images', [\App\Http\Controllers\StorefrontController::class, 'uploadImage'])->name('storefront.images');
    Route::post('/storefront/domains', [\App\Http\Controllers\StorefrontController::class, 'requestDomain'])->name('storefront.domains.request');
    Route::post('/storefront/domains/verify', [\App\Http\Controllers\StorefrontController::class, 'verifyPrimaryDomain'])->name('storefront.domains.verifyPrimary');
    Route::delete('/storefront/domains', [\App\Http\Controllers\StorefrontController::class, 'removePrimaryDomain'])->name('storefront.domains.removePrimary');
    Route::post('/storefront/domains/{domain}/verify', [\App\Http\Controllers\StorefrontController::class, 'verifyDomain'])->whereNumber('domain')->name('storefront.domains.verify');
    Route::post('/storefront/domains/{domain}/primary', [\App\Http\Controllers\StorefrontController::class, 'primaryDomain'])->whereNumber('domain')->name('storefront.domains.primary');
    Route::delete('/storefront/domains/{domain}', [\App\Http\Controllers\StorefrontController::class, 'removeDomain'])->whereNumber('domain')->name('storefront.domains.remove');
    // Old GET pages redirect to their new homes (nothing 404s)
    // GET-only on purpose: Route::redirect() would answer ANY verb
    // and shadow the real POST /storefront/domains route below.
    Route::get('/storefront/subdomain', fn () => redirect('/storefront/settings'))->name('storefront.subdomain.page');
    Route::get('/storefront/branding', fn () => redirect('/storefront/settings'))->name('storefront.branding.page');
    Route::get('/storefront/builder', fn () => redirect('/storefront/pages'))->name('storefront.builder.page');
    Route::get('/storefront/domains', fn () => redirect('/storefront/settings'))->name('storefront.domains.page');

    // M18 Storefront — platform admin
    Route::get('/admin/storefronts', [\App\Http\Controllers\PlatformStorefrontController::class, 'index'])->name('platform.storefronts');
    Route::post('/admin/storefronts/{storefront}/takedown', [\App\Http\Controllers\PlatformStorefrontController::class, 'takedown'])->middleware('throttle:20,1')->name('platform.storefronts.takedown');
    Route::post('/admin/storefronts/{storefront}/restore', [\App\Http\Controllers\PlatformStorefrontController::class, 'restore'])->middleware('throttle:20,1')->name('platform.storefronts.restore');
    Route::post('/admin/storefronts/{storefront}/domain-added', [\App\Http\Controllers\PlatformStorefrontController::class, 'markDomainAdded'])->middleware('throttle:30,1')->name('platform.storefronts.domainAdded');
    Route::post('/admin/storefronts/reports/{report}/resolve', [\App\Http\Controllers\PlatformStorefrontController::class, 'resolveReport'])->middleware('throttle:30,1')->name('platform.storefronts.reports.resolve');

    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.readAll');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'markRead'])->name('notifications.read');

    // Browser Web Push: the signed-in user's own browser subscriptions.
    Route::get('/push/public-key', [\App\Http\Controllers\PushSubscriptionController::class, 'publicKey'])->name('push.publicKey');
    Route::post('/push/subscribe', [\App\Http\Controllers\PushSubscriptionController::class, 'subscribe'])->name('push.subscribe');
    Route::post('/push/unsubscribe', [\App\Http\Controllers\PushSubscriptionController::class, 'unsubscribe'])->name('push.unsubscribe');

    // Placeholder shells for the deferred modules. Only the slugs
    // the menu actually links to render a shell — an arbitrary slug
    // is a plain 404 (gap G-A). Round 3 fix 3: one route serves
    // every slug, so the RouteRegistry cannot carry the tick; each
    // slug is gated here by its own module view tick through the
    // same canViewModule() the menu uses (owner and platform admin
    // always pass, the Call Center pack rule rides along). Support
    // has no module key: shell chrome for every signed-in user.
    Route::get('/module/{slug}', function (\Illuminate\Http\Request $request, string $slug) {
        abort_unless(in_array($slug, ['task', 'call-center', 'support'], true), 404);
        $key = ['task' => 'tasks', 'call-center' => 'callcenter'][$slug] ?? null;
        if ($key !== null && ! \App\Support\RouteRegistry::canViewModule($request->user(), $key)) {
            abort(403, __('You do not have permission to see this page.'));
        }
        if ($slug === 'task') {
            return redirect('/tasks/board');
        }

        return Inertia::render('Module/Placeholder', [
            'title' => ucwords(str_replace('-', ' ', $slug)),
        ]);
    })->name('module');

    // Redesign link aliases (2026-12-19): the new shell links these
    // bare paths; each lands on the one real home of that feature.
    Route::redirect('/support', '/module/support')->name('support.redirect');
    Route::redirect('/account', '/profile')->name('account.redirect');
    Route::redirect('/inventory', '/inventory/dashboard')->name('inventory.redirect');
});

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

// External API intake for sellers' websites (API-key auth, no session).
// All four endpoints share the 'external-api' rate limiter (per API key,
// defined in AppServiceProvider) so a leaked or abused key cannot flood
// order intake.
Route::post('/api/external/v1/orders', [ExternalOrderController::class, 'store'])->middleware('throttle:external-api')->name('api.external.orders');
Route::get('/api/external/v1/orders/{externalRef}', [ExternalOrderController::class, 'status'])->middleware('throttle:external-api')->name('api.external.orders.show');
// Custom-site product + stock endpoints (API-key auth via the api.key
// middleware; the business is derived from the key alone).
Route::post('/api/external/v1/products', [\App\Http\Controllers\Integrations\ExternalProductController::class, 'upsert'])->middleware(['api.key', 'throttle:external-api'])->name('api.external.products');
Route::post('/api/external/v1/stock/check', [\App\Http\Controllers\Integrations\ExternalProductController::class, 'stockCheck'])->middleware(['api.key', 'throttle:external-api'])->name('api.external.stock.check');
// WooCommerce webhook receiver: always answers 200 after storing the
// raw event; HMAC is verified inside the controller. The URL shape is
// the one WooCommerceConnectService registers on the seller's site.
Route::post('/api/webhooks/woo/{token}/{type}/{event}', [\App\Http\Controllers\Integrations\WooWebhookController::class, 'receive'])->middleware('throttle:120,1')->name('api.webhooks.woocommerce');
Route::post('/api/webhooks/woo-auth', [\App\Http\Controllers\Integrations\WooAuthCallbackController::class, 'receive'])->middleware('throttle:60,1')->name('api.webhooks.woo-auth');
Route::get('/api/webhooks/meta', [\App\Http\Controllers\MetaWebhookController::class, 'verify'])->middleware('throttle:webhooks-meta')->name('api.webhooks.meta.verify');
Route::post('/api/webhooks/meta', [\App\Http\Controllers\MetaWebhookController::class, 'receive'])->middleware('throttle:webhooks-meta')->name('api.webhooks.meta');
// Meta Platform Compliance Callbacks (signed_request HMAC-SHA256 verified fail-closed) + public status page.
Route::post('/api/meta/data-deletion', [\App\Http\Controllers\MetaComplianceController::class, 'dataDeletion'])->middleware('throttle:webhooks-meta')->name('api.meta.dataDeletion');
Route::post('/api/meta/deauthorize', [\App\Http\Controllers\MetaComplianceController::class, 'deauthorize'])->middleware('throttle:webhooks-meta')->name('api.meta.deauthorize');
Route::get('/meta/data-deletion/{code}', [\App\Http\Controllers\MetaComplianceController::class, 'status'])->middleware('throttle:60,1')->name('meta.dataDeletion.status');
// Zernio v1 webhook (message.received + comment.received): HMAC
// verified fail-closed inside when a secret is saved; Zernio is only
// the transport, the Rule Brain writes every reply.
Route::post('/api/webhooks/zernio', [\App\Http\Controllers\ZernioWebhookController::class, 'receive'])->middleware('throttle:webhooks-zernio')->name('api.webhooks.zernio');
// Direct WhatsApp Cloud API per-seller webhooks (CSRF-excluded via api/webhooks/*, signed with per-account app secret).
Route::get('/api/webhooks/whatsapp/{webhookKey}', [\App\Http\Controllers\WhatsAppWebhookController::class, 'verify'])->middleware('throttle:600,1')->name('api.webhooks.whatsapp.verify');
Route::post('/api/webhooks/whatsapp/{webhookKey}', [\App\Http\Controllers\WhatsAppWebhookController::class, 'receive'])->middleware('throttle:600,1')->name('api.webhooks.whatsapp');
Route::post('/api/webhooks/steadfast/dm/{method}', [WebhookController::class, 'steadfast'])->middleware('throttle:120,1')->name('api.webhooks.steadfast');
Route::post('/api/webhooks/pathao/dm/{method}', [WebhookController::class, 'pathao'])->middleware('throttle:120,1')->name('api.webhooks.pathao');
Route::post('/api/webhooks/carrybee/dm/{method}', [WebhookController::class, 'carrybee'])->middleware('throttle:120,1')->name('api.webhooks.carrybee');
Route::post('/api/webhooks/paperfly/dm/{method}', [WebhookController::class, 'paperfly'])->middleware('throttle:120,1')->name('api.webhooks.paperfly');
Route::post('/api/webhooks/redx/dm/{method}', [WebhookController::class, 'redx'])->middleware('throttle:120,1')->name('api.webhooks.redx');
Route::post('/api/webhooks/ecourier/dm/{method}', [WebhookController::class, 'ecourier'])->middleware('throttle:120,1')->name('api.webhooks.ecourier');
Route::post('/api/webhooks/sms/amarsms', [\App\Http\Controllers\SmsWebhookController::class, 'amarsms'])->middleware('throttle:60,1')->name('api.webhooks.sms.amarsms');
Route::post('/api/webhooks/sms/nishchit', [\App\Http\Controllers\SmsWebhookController::class, 'nishchit'])->middleware('throttle:60,1')->name('api.webhooks.sms.nishchit');
// Call Center engine: the VPS bridge talks to exactly these three
// endpoints, guarded by the shared-secret middleware (fail closed:
// while no bridge secret is configured, every one answers 401).
Route::post('/api/pbx/events', [\App\Http\Controllers\PbxApiController::class, 'events'])->middleware(['pbx.secret', 'throttle:300,1'])->name('api.pbx.events');
Route::post('/api/pbx/authorize', [\App\Http\Controllers\PbxApiController::class, 'authorize'])->middleware(['pbx.secret', 'throttle:300,1'])->name('api.pbx.authorize');
Route::post('/api/pbx/incoming', [\App\Http\Controllers\PbxApiController::class, 'incoming'])->middleware(['pbx.secret', 'throttle:300,1'])->name('api.pbx.incoming');

require __DIR__.'/auth.php';

// Simulation toolbar account switcher — registered ONLY when
// SIMULATION_MODE=true AND APP_ENV is strictly local/simulation/testing.
// In production this route does not exist at all. See docs/simulation-deployment.md.
if (config('simulation.enabled') && app()->environment(['local', 'simulation', 'testing'])) {
    // The switch must work FROM a locked/zero-points test shop too,
    // so the seller gates are lifted for this one sim-only route
    // (the controller still only accepts whitelisted test accounts).
    Route::post('/simulation/switch', [\App\Http\Controllers\SimulationController::class, 'switch'])
        ->withoutMiddleware([
            \App\Http\Middleware\PlatformDynamicGate::class,
            \App\Http\Middleware\PermissionGate::class,
            \App\Http\Middleware\CheckInGate::class,
            \App\Http\Middleware\TokenGate::class,
            \App\Http\Middleware\SellerApprovalGate::class,
            \App\Http\Middleware\StoreSetupGate::class,
        ])
        ->name('simulation.switch');
    // Shop subdomains do not exist in simulation, so a shop opens
    // here: /shop/<slug>[/...] = the same public shop code.
    Route::any('/shop/{slug}/{path?}', [\App\Http\Controllers\SimulationShopController::class, 'show'])
        ->where('slug', '[a-z0-9][a-z0-9-]*')->where('path', '.*')
        ->withoutMiddleware([
            \App\Http\Middleware\PermissionGate::class,
            \App\Http\Middleware\CheckInGate::class,
            \App\Http\Middleware\TokenGate::class,
            \App\Http\Middleware\SellerApprovalGate::class,
            \App\Http\Middleware\StoreSetupGate::class,
        ])
        ->name('simulation.shop');
}

// M18: storefront page slugs (/{page-slug}) on tenant hosts are
// intercepted by ResolveStorefrontHost before this route can run;
// the route only exists so the URL is routable at all. On the
// platform host a bare slug is a plain 404. Defined LAST — after
// auth.php too — so every real single-segment route (register,
// forgot-password, ...) wins first.
Route::get('/{sfPageSlug}', function () {
    abort(404);
})->where('sfPageSlug', '[a-z0-9][a-z0-9-]*')->name('sf.page');
