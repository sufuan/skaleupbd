<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(
            \App\Services\Ai\Contracts\LLMClient::class,
            \App\Services\Ai\Clients\RoutedLLMClient::class
        );

        $this->app->bind(\App\Services\CallCenter\Contracts\TelephonyProvider::class, function ($app) {
            $pbx = $app->make(\App\Services\Pbx\PbxSettings::class);
            if ($app->environment('production') || $pbx->bridgeConfigured()) {
                return $app->make(\App\Services\CallCenter\Telephony\SipBridgeProvider::class);
            }

            return $app->make(\App\Services\CallCenter\Telephony\MockTelephonyProvider::class);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Vite::prefetch(concurrency: 3);

        // Production generates https URLs only (pairs with the
        // ForceHttps middleware redirecting plain-http requests).
        if (app()->environment('production')) {
            \Illuminate\Support\Facades\URL::forceScheme('https');
        }

        // External API (api/external/*): 60 requests per minute per API
        // key. The bucket is keyed by a hash of the presented key, never
        // the key itself; keyless calls fall back to a per-IP bucket.
        RateLimiter::for('external-api', function (Request $request) {
            $key = trim((string) $request->header('x-api-key', ''));

            return $key !== ''
                ? Limit::perMinute(60)->by('api-key:'.hash('sha256', $key))
                : Limit::perMinute(60)->by('ip:'.$request->ip());
        });

        // Inbound messaging webhooks (Meta & Zernio): generous ceiling
        // for legitimate traffic bursts while blocking flood attacks.
        RateLimiter::for('webhooks-meta', function (Request $request) {
            return Limit::perMinute(300)->by('webhooks-meta:'.$request->ip());
        });

        RateLimiter::for('webhooks-zernio', function (Request $request) {
            return Limit::perMinute(300)->by('webhooks-zernio:'.$request->ip());
        });

        // Interactive AI endpoints (test/learn/draft/correct): prevents
        // runaway loops or abuse of paid LLM API calls per signed-in actor.
        RateLimiter::for('ai-interactive', function (Request $request) {
            $actor = $request->user()?->id ? 'user:'.$request->user()->id : 'ip:'.$request->ip();

            return Limit::perMinute(30)->by('ai-interactive:'.$actor);
        });

        // Seller Zernio OAuth connect/callback/disconnect routes.
        RateLimiter::for('zernio-connect', function (Request $request) {
            $actor = $request->user()?->id ? 'user:'.$request->user()->id : 'ip:'.$request->ip();

            return Limit::perMinute(20)->by('zernio-connect:'.$actor);
        });

        // Website integration: order status changes fan out to the
        // seller's own website (custom-site webhook + WooCommerce
        // write-back). Both observers only queue jobs; they never send
        // inline. Status changes made through OrderService save via
        // Eloquent, so the observers see every transition.
        \App\Models\Order::observe(\App\Observers\OrderWebhookObserver::class);
        \App\Models\Order::observe(\App\Observers\WooOrderObserver::class);

        // A new shop must never be rule-less: the observer installs the
        // Rule Brain's default intent rules on Business creation, which
        // is the single funnel for registration, admin creation and
        // every other creation path.
        \App\Models\Business::observe(\App\Observers\BusinessObserver::class);
        \App\Models\CallLog::observe(\App\Observers\CallLogEvidenceObserver::class);
    }
}
