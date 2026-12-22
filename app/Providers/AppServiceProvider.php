<?php

namespace App\Providers;

use App\Models\AiRule;
use App\Models\Business;
use App\Models\CallLog;
use App\Models\KnowledgeEntry;
use App\Models\Order;
use App\Models\Policy;
use App\Models\Product;
use App\Observers\AiKnowledgeReindexObserver;
use App\Observers\BusinessObserver;
use App\Observers\CallLogEvidenceObserver;
use App\Observers\OrderWebhookObserver;
use App\Observers\WooOrderObserver;
use App\Services\Ai\Clients\RoutedLLMClient;
use App\Services\Ai\Contracts\LLMClient;
use App\Services\CallCenter\Contracts\TelephonyProvider;
use App\Services\CallCenter\Telephony\MockTelephonyProvider;
use App\Services\CallCenter\Telephony\SipBridgeProvider;
use App\Services\Pbx\PbxSettings;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(\App\Services\SettingsService::class);

        $this->app->bind(
            LLMClient::class,
            RoutedLLMClient::class
        );

        $this->app->bind(TelephonyProvider::class, function ($app) {
            $pbx = $app->make(PbxSettings::class);
            if ($app->environment('production') || $pbx->bridgeConfigured()) {
                return $app->make(SipBridgeProvider::class);
            }

            return $app->make(MockTelephonyProvider::class);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Vite::prefetch(concurrency: 3);

        // Flush per-request SettingsService memo before every queued job so
        // long-running queue workers never serve stale settings across jobs.
        \Illuminate\Support\Facades\Queue::before(function () {
            $this->app->make(\App\Services\SettingsService::class)->flushMemo();
        });

        // Production generates https URLs only (pairs with the
        // ForceHttps middleware redirecting plain-http requests).
        if (app()->environment('production')) {
            URL::forceScheme('https');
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
        Order::observe(OrderWebhookObserver::class);
        Order::observe(WooOrderObserver::class);

        // A new shop must never be rule-less: the observer installs the
        // Rule Brain's default intent rules on Business creation, which
        // is the single funnel for registration, admin creation and
        // every other creation path.
        Business::observe(BusinessObserver::class);
        CallLog::observe(CallLogEvidenceObserver::class);

        // AI-first knowledge reindexing (no-op for legacy shops; safe against un-migrated DB).
        Product::observe(AiKnowledgeReindexObserver::class);
        KnowledgeEntry::observe(AiKnowledgeReindexObserver::class);
        Policy::observe(AiKnowledgeReindexObserver::class);
        AiRule::observe(AiKnowledgeReindexObserver::class);
    }
}
