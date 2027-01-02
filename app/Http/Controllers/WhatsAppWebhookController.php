<?php

namespace App\Http\Controllers;

use App\Jobs\WhatsApp\ProcessWhatsAppWebhookJob;
use App\Models\WhatsAppAccount;
use App\Services\Ai\AiLog;
use App\Services\Ai\SchemaGuard;
use App\Services\Ai\WebhookEventStore;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Per-seller direct Meta WhatsApp Cloud API webhook endpoint.
 *
 * Security:
 *   - Tenant resolved ONLY via random 40+ char webhookKey (never business_id in URL).
 *   - GET verifies hub.verify_token with hash_equals.
 *   - POST verifies X-Hub-Signature-256 HMAC-SHA256 over the RAW body with this
 *     account's encrypted app_secret_enc (fail-closed in all environments).
 *   - Cross-checks entry[0].id === waba_id and metadata.phone_number_id === phone_number_id.
 *   - Persists encrypted payload via WebhookEventStore (dedupe) and returns 200 fast.
 */
class WhatsAppWebhookController extends Controller
{
    private const MAX_BODY_BYTES = 1048576; // 1 MB

    public function __construct(private readonly WebhookEventStore $store) {}

    public function verify(Request $request, string $webhookKey): Response
    {
        $account = $this->findAccount($webhookKey);
        if (! $account) {
            return response('Not found', 404);
        }

        $mode = (string) ($request->query('hub_mode') ?? $request->query('hub.mode', ''));
        $token = (string) ($request->query('hub_verify_token') ?? $request->query('hub.verify_token', ''));
        $challenge = (string) ($request->query('hub_challenge') ?? $request->query('hub.challenge', ''));

        $expected = (string) ($account->verify_token_enc ?? '');
        if ($mode === 'subscribe' && $expected !== '' && $token !== '' && hash_equals($expected, $token)) {
            return response($challenge, 200)->header('Content-Type', 'text/plain');
        }

        return response('Forbidden', 403);
    }

    public function receive(Request $request, string $webhookKey): Response
    {
        $raw = (string) $request->getContent();
        if (strlen($raw) > self::MAX_BODY_BYTES) {
            return response('Payload Too Large', 413);
        }

        $account = $this->findAccount($webhookKey);
        if (! $account) {
            return response('Not found', 404);
        }

        // Fail-closed signature verification using THIS account's encrypted app_secret_enc.
        $secret = (string) ($account->app_secret_enc ?? '');
        $sigHeader = (string) $request->header('X-Hub-Signature-256', '');
        if ($secret === '' || ! str_starts_with($sigHeader, 'sha256=')) {
            AiLog::warning('whatsapp_webhook_signature_missing', [
                'business_id' => $account->business_id,
                'account_id' => $account->id,
            ]);

            return response('Forbidden', 403);
        }

        $expectedSig = 'sha256='.hash_hmac('sha256', $raw, $secret);
        if (! hash_equals($expectedSig, $sigHeader)) {
            AiLog::warning('whatsapp_webhook_signature_invalid', [
                'business_id' => $account->business_id,
                'account_id' => $account->id,
            ]);

            return response('Forbidden', 403);
        }

        $payload = json_decode($raw, true);
        if (! is_array($payload)) {
            return response('Bad Request', 400);
        }

        // Cross-tenant safety: verify EVERY entry WABA ID & change phone_number_id match THIS account.
        $entries = (array) ($payload['entry'] ?? []);
        $firstField = 'unknown';
        $firstValue = [];
        foreach ($entries as $entryIdx => $rawEntry) {
            $entry = (array) $rawEntry;
            $entryWabaId = trim((string) ($entry['id'] ?? ''));
            if ($entryWabaId !== '' && $entryWabaId !== (string) $account->waba_id) {
                AiLog::warning('whatsapp_webhook_waba_mismatch', [
                    'business_id' => $account->business_id,
                    'account_id' => $account->id,
                    'entry_index' => $entryIdx,
                ]);

                return response(json_encode(['ok' => true, 'ignored' => 'waba_mismatch']), 200)
                    ->header('Content-Type', 'application/json');
            }

            foreach ((array) ($entry['changes'] ?? []) as $chgIdx => $rawChange) {
                $change = (array) $rawChange;
                if ($entryIdx === 0 && $chgIdx === 0) {
                    $firstField = trim((string) ($change['field'] ?? 'unknown'));
                    $firstValue = (array) ($change['value'] ?? []);
                }
                $value = (array) ($change['value'] ?? []);
                $metaPhoneId = trim((string) ($value['metadata']['phone_number_id'] ?? ''));
                if ($metaPhoneId !== '' && $metaPhoneId !== (string) $account->phone_number_id) {
                    AiLog::warning('whatsapp_webhook_phone_id_mismatch', [
                        'business_id' => $account->business_id,
                        'account_id' => $account->id,
                        'entry_index' => $entryIdx,
                        'change_index' => $chgIdx,
                    ]);

                    return response(json_encode(['ok' => true, 'ignored' => 'phone_number_id_mismatch']), 200)
                        ->header('Content-Type', 'application/json');
                }
            }
        }

        $field = $firstField;
        $eventId = $this->deriveDedupeKey($field, $entries, $raw, (int) $account->id);

        try {
            $recorded = $this->store->record(
                provider: 'whatsapp',
                eventId: $eventId,
                eventType: $field,
                payload: $payload,
                businessId: (int) $account->business_id,
            );
        } catch (\Throwable $e) {
            AiLog::error('whatsapp_webhook_persist_failed', [
                'business_id' => $account->business_id,
                'account_id' => $account->id,
                'error_class' => get_class($e),
            ]);

            return response(json_encode(['ok' => false, 'error' => 'Event persistence failed']), 500)
                ->header('Content-Type', 'application/json');
        }

        $account->last_webhook_at = now();
        $account->save();

        if (! $recorded['duplicate'] && $recorded['event'] !== null) {
            ProcessWhatsAppWebhookJob::dispatch((int) $recorded['event']->id);
        }

        return response(json_encode([
            'ok' => true,
            'duplicate' => $recorded['duplicate'],
        ]), 200)->header('Content-Type', 'application/json');
    }

    private function findAccount(string $webhookKey): ?WhatsAppAccount
    {
        $clean = trim($webhookKey);
        if ($clean === '' || strlen($clean) < 16 || ! SchemaGuard::hasTable('whatsapp_accounts')) {
            return null;
        }

        return WhatsAppAccount::where('webhook_key', $clean)->first();
    }

    /** @param array<int, mixed> $entries */
    private function deriveDedupeKey(string $field, array $entries, string $raw, int $accountId): string
    {
        $keys = [];
        foreach ($entries as $rawEntry) {
            foreach ((array) (((array) $rawEntry)['changes'] ?? []) as $rawChange) {
                $val = (array) (((array) $rawChange)['value'] ?? []);
                foreach ((array) ($val['messages'] ?? []) as $m) {
                    $id = trim((string) (((array) $m)['id'] ?? ''));
                    if ($id !== '') {
                        $keys[] = $id;
                    }
                }
                foreach ((array) ($val['statuses'] ?? []) as $st) {
                    $stArr = (array) $st;
                    $id = trim((string) ($stArr['id'] ?? ''));
                    $state = trim((string) ($stArr['status'] ?? ''));
                    if ($id !== '' && $state !== '') {
                        $keys[] = "{$id}:{$state}";
                    }
                }
            }
        }

        if (count($keys) === 1 && strlen($keys[0]) <= 180) {
            return $keys[0];
        }
        if ($keys !== []) {
            sort($keys);

            return "{$field}:{$accountId}:batch:".hash('sha256', implode('|', $keys));
        }

        return "{$field}:{$accountId}:".hash('sha256', $raw);
    }
}
