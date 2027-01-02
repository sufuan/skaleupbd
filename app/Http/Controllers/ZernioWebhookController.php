<?php

namespace App\Http\Controllers;

use App\Jobs\Ai\ProcessZernioWebhookJob;
use App\Services\Ai\SchemaGuard;
use App\Services\Ai\WebhookEventStore;
use App\Services\Zernio\ZernioWebhookProcessor;
use App\Services\ZernioService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Zernio v1 webhook intake: verifies X-Zernio-Signature (fail-closed when a
 * secret is saved or in production), deduplicates atomically via
 * WebhookEventStore on (provider, event_id), persists encrypted payload,
 * dispatches ProcessZernioWebhookJob, and returns 200 OK within Zernio's 5s SLA.
 *
 * Un-migrated deploy safety: if webhook_events does not exist yet, degrades
 * gracefully to direct verified processing instead of throwing HTTP 500.
 */
class ZernioWebhookController extends Controller
{
    public function __construct(
        private readonly ZernioService $zernio,
        private readonly WebhookEventStore $events,
        private readonly ZernioWebhookProcessor $processor,
    ) {}

    public function receive(Request $request): JsonResponse
    {
        $secret = $this->zernio->webhookSecret();
        if ($secret !== null) {
            $given = (string) $request->header('X-Zernio-Signature', '');
            if (! hash_equals(hash_hmac('sha256', $request->getContent(), $secret), $given)) {
                return response()->json(['ok' => false, 'error' => 'Bad signature'], 403);
            }
        } elseif (app()->environment('production')) {
            Log::error('Zernio webhook rejected in production: no webhook secret configured');

            return response()->json(['ok' => false, 'error' => 'Webhook secret not configured'], 403);
        } else {
            Log::warning('Zernio webhook received with no webhook secret saved - signature not verified');
        }

        $payload = (array) $request->json()->all();
        $event = (string) ($payload['event'] ?? $request->header('X-Zernio-Event', ''));
        $eventId = trim((string) ($payload['id'] ?? $request->header('X-Zernio-Event-Id', '')));

        try {
            if (! SchemaGuard::hasTable('webhook_events')) {
                Log::warning('Zernio webhook fallback: webhook_events table missing (run php artisan migrate)');
                $this->processor->processRawPayload($payload, $event);
            } else {
                $recorded = $this->events->record('zernio', $eventId, $event !== '' ? $event : null, $payload);
                if (! $recorded['duplicate'] && $recorded['event'] !== null) {
                    ProcessZernioWebhookJob::dispatch($recorded['event']->id);
                }
            }
        } catch (\Throwable $e) {
            Log::error('Zernio webhook intake failed', [
                'event' => $event,
                'error_class' => get_class($e),
            ]);

            return response()->json(['ok' => false, 'error' => 'Event persistence failed'], 500);
        }

        return response()->json(['ok' => true]);
    }
}
