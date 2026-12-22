<?php

namespace App\Services\Ai;

use App\Models\WebhookEvent;
use Illuminate\Database\QueryException;

/**
 * Atomic, encrypted persistence & deduplication layer for inbound webhooks.
 * Enforces UNIQUE(provider, event_id) so at-least-once webhook deliveries are
 * never processed twice.
 */
class WebhookEventStore
{
    /**
     * Record a verified webhook event. Returns duplicate=true if (provider, event_id)
     * was already recorded previously.
     *
     * @param  array<string, mixed>  $payload
     * @return array{event: ?WebhookEvent, duplicate: bool}
     */
    public function record(string $provider, string $eventId, ?string $eventType, array $payload, ?int $businessId = null): array
    {
        $cleanId = trim($eventId);
        if ($cleanId === '') {
            $cleanId = 'hash-'.hash('sha256', (string) json_encode($payload));
        }

        if (WebhookEvent::where('provider', $provider)->where('event_id', $cleanId)->exists()) {
            return ['event' => null, 'duplicate' => true];
        }

        try {
            $event = WebhookEvent::create([
                'provider' => $provider,
                'event_id' => $cleanId,
                'event_type' => $eventType !== null ? substr($eventType, 0, 60) : null,
                'business_id' => $businessId,
                'payload_enc' => $payload,
                'status' => 'pending',
                'attempts' => 0,
                'received_at' => now(),
            ]);

            return ['event' => $event, 'duplicate' => false];
        } catch (QueryException $e) {
            // Concurrent delivery hit UNIQUE(provider, event_id).
            if (WebhookEvent::where('provider', $provider)->where('event_id', $cleanId)->exists()) {
                return ['event' => null, 'duplicate' => true];
            }
            throw $e;
        }
    }
}
