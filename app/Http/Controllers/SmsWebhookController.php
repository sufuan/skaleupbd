<?php

namespace App\Http\Controllers;

use App\Models\SmsLog;
use App\Models\SmsOutbox;
use App\Services\Sms\SmsWalletService;
use App\Services\SmsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Amar SMS delivery reports (DLR). The provider POSTs its message id and
 * the delivery status here; the matching sms_logs row (written at send
 * time) learns whether the SMS actually arrived.
 *
 * The exact callback field names are confirmed from portal.amarsms.com/docs
 * with the account, so they are read defensively from the likely keys
 * (message_id / id, status / delivery_status). The raw payload of a matched
 * callback is kept on the row's provider_response; a callback that matches
 * no send has no row to attach to, so its raw payload goes to the app log
 * for later reconciliation with the portal docs.
 */
class SmsWebhookController extends Controller
{
    public function amarsms(Request $request)
    {
        $messageId = $request->input('message_id') ?? $request->input('id')
            ?? $request->input('msgid') ?? $request->input('messageId');
        $status = $request->input('status') ?? $request->input('delivery_status')
            ?? $request->input('dlr_status') ?? $request->input('state');

        $log = null;
        if ($messageId) {
            $log = SmsLog::where('provider', 'amarsms')
                ->where('provider_message_id', (string) $messageId)->latest('id')->first()
                ?? SmsLog::where('provider_message_id', (string) $messageId)->latest('id')->first();
        }

        if ($log && $status) {
            // If a webhook secret is saved for this shop, require a valid HMAC signature (fail closed).
            $secret = app(SmsService::class)->webhookSecret((int) $log->business_id);
            if ($secret !== null) {
                $raw = (string) $request->getContent();
                $sig = (string) ($request->header('X-AmarSMS-Signature', '') ?: $request->header('X-Signature', ''));
                $expected = hash_hmac('sha256', $raw, $secret);
                if ($sig === '' || ! hash_equals($expected, $sig)) {
                    Log::warning('sms webhook amarsms rejected', [
                        'business_id' => $log->business_id,
                        'has_message_id' => (bool) $messageId,
                        'reason' => 'signature check failed',
                    ]);

                    return response()->json(['status' => 'error', 'error' => 'Signature verification failed'], 400);
                }
            }

            // Forward-only: a later report must never move a message backwards.
            if ($this->dlrMovesForward($log->delivery_status, (string) $status)) {
                $log->update([
                    'delivery_status' => (string) $status,
                    'provider_response' => json_encode(['status' => (string) $status, 'message_id' => (string) $messageId]),
                    'updated_at' => now(),
                ]);
                $this->syncOutboxAndRefund((int) $log->business_id, (string) $messageId, (string) $status);
            } else {
                Log::info('sms dlr backward ignored', [
                    'business_id' => $log->business_id,
                    'current' => $log->delivery_status,
                    'reported' => (string) $status,
                ]);
            }
        } else {
            // Do not log raw webhook body or phone numbers (PII safety).
            Log::info('sms dlr unmatched', [
                'provider' => 'amarsms',
                'has_message_id' => (bool) $messageId,
                'status' => $status ? (string) $status : null,
            ]);
        }

        return response()->json(['status' => 'success']);
    }

    /**
     * Rank + class of a delivery status. Terminal states (delivered,
     * failed family) rank above in-flight ones; "undelivered" is tested
     * before "delivered" because it contains it.
     *
     * @return array{0: int, 1: string}
     */
    private function dlrRank(?string $status): array
    {
        $s = strtolower(trim((string) $status));
        if ($s === '') {
            return [0, 'none'];
        }
        if (str_contains($s, 'undeliver') || str_contains($s, 'fail') || str_contains($s, 'reject')
            || str_contains($s, 'expir') || str_contains($s, 'error') || str_contains($s, 'block')) {
            return [2, 'failed'];
        }
        if (str_contains($s, 'deliver')) {
            return [2, 'delivered'];
        }

        return [1, 'inflight'];
    }

    /** A report may apply only if it moves the row forward (or repeats its own terminal state). */
    private function dlrMovesForward(?string $current, string $reported): bool
    {
        [$curRank, $curClass] = $this->dlrRank($current);
        [$newRank, $newClass] = $this->dlrRank($reported);
        if ($newRank > $curRank) {
            return true;
        }

        return $newRank === $curRank && $newClass === $curClass;
    }

    /**
     * Nishchit delivery events (docs: nishchit.tech/docs/webhooks).
     *
     * Every delivery is signed: header `Nishchit-Signature: t=<unix>,v1=<hex>`
     * where v1 is the HMAC-SHA256 of "{t}.{raw body}" keyed with the webhook
     * secret of the shop's own Nishchit account. Verification runs against
     * the RAW body before anything is trusted: a stale timestamp (outside
     * the documented five-minute window) or a bad signature is rejected
     * with 400 and nothing is updated. The message id is read only to find
     * which shop's secret applies — lookup is not trust. Events that match
     * no send (or carry no message id, e.g. balance.low) are logged raw
     * and acknowledged with 200, as the docs prescribe for unknown ids.
     *
     * Status mapping: the event's `delivery_status` is what the network
     * reported; on the primary BD route it stays "unknown" and the message
     * simply ends at status "sent" — so the row records delivery_status
     * when the network reported one, otherwise the message status itself
     * (accepted / sent / failed). A delivered state is never invented.
     */
    public function nishchit(Request $request)
    {
        $raw = (string) $request->getContent();
        $payload = json_decode($raw, true);
        $data = is_array($payload) && isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : [];
        $messageId = isset($data['message_id']) ? (string) $data['message_id'] : null;

        $log = null;
        if ($messageId) {
            $log = SmsLog::where('provider', 'nishchit')
                ->where('provider_message_id', $messageId)->latest('id')->first();
        }
        if (! $log) {
            // Do not log raw webhook body or PII (phone/message text).
            Log::info('sms webhook nishchit unmatched', [
                'provider' => 'nishchit',
                'has_message_id' => (bool) $messageId,
                'event' => isset($payload['event']) ? (string) $payload['event'] : null,
            ]);

            return response()->json(['status' => 'success']);
        }

        $secret = app(SmsService::class)->webhookSecret((int) $log->business_id);
        if ($secret === null || ! $this->nishchitSignatureValid($request, $raw, $secret)) {
            Log::warning('sms webhook nishchit rejected', [
                'business_id' => $log->business_id,
                'has_message_id' => (bool) $messageId,
                'reason' => $secret === null ? 'no webhook secret saved for the shop' : 'signature check failed',
            ]);

            return response()->json(['status' => 'error', 'error' => 'Signature verification failed'], 400);
        }

        // Replay guard (10 minutes window covering the 5-minute HMAC timestamp window).
        $sigHeader = (string) $request->header('Nishchit-Signature', '');
        $replayHash = hash('sha256', $sigHeader . '|' . $raw);
        if (! Cache::add("sms:wh:nishchit:{$replayHash}", 1, 600)) {
            return response()->json(['status' => 'success', 'duplicate' => true]);
        }

        $reported = isset($data['delivery_status']) ? (string) $data['delivery_status'] : null;
        $status = $reported !== null && $reported !== '' && $reported !== 'unknown'
            ? $reported
            : (isset($data['status']) ? (string) $data['status'] : null);

        if ($status) {
            if ($this->dlrMovesForward($log->delivery_status, $status)) {
                $log->update([
                    'delivery_status' => $status,
                    'provider_response' => json_encode(['status' => $status, 'message_id' => $messageId]),
                    'updated_at' => now(),
                ]);
                $this->syncOutboxAndRefund((int) $log->business_id, (string) $messageId, $status);
            } else {
                Log::info('sms webhook nishchit backward ignored', [
                    'business_id' => $log->business_id,
                    'current' => $log->delivery_status,
                    'reported' => $status,
                ]);
            }
        }

        return response()->json(['status' => 'success']);
    }

    /**
     * Sync DLR status onto sms_outbox and release Scalenow SMS balance on confirmed delivery failure.
     */
    private function syncOutboxAndRefund(int $biz, string $messageId, string $status): void
    {
        if ($messageId === '' || ! Schema::hasTable('sms_outbox')) {
            return;
        }
        $outbox = SmsOutbox::where('business_id', $biz)
            ->where('provider_message_id', $messageId)
            ->latest('id')
            ->first();
        if (! $outbox) {
            return;
        }
        if (! $this->dlrMovesForward($outbox->delivery_status, $status)) {
            return;
        }

        [, $class] = $this->dlrRank($status);
        $updates = ['delivery_status' => $status];

        if ($class === 'failed' && $outbox->status !== 'failed') {
            $refundPaisa = (int) ($outbox->mode === 'platform' ? ($outbox->cost_paisa ?: $outbox->parts * $outbox->rate_paisa) : 0);
            $updates['status'] = 'failed';
            $updates['error_code'] = 'DLR: ' . mb_substr($status, 0, 120);
            $updates['cost_paisa'] = 0;
            $outbox->update($updates);

            if ($refundPaisa > 0) {
                $wallet = app(SmsWalletService::class);
                $wasCaptured = \App\Models\SmsWalletLedger::where('business_id', $biz)
                    ->where('type', 'capture')
                    ->where('reference_type', 'outbox')
                    ->where('reference_id', (string) $outbox->id)
                    ->exists();
                if ($wasCaptured) {
                    $wallet->refund(
                        $biz,
                        $refundPaisa,
                        'outbox',
                        $outbox->id,
                        "refund:dlr:outbox:{$outbox->id}",
                        "Refunded confirmed DLR failure ({$status})",
                    );
                } else {
                    $wallet->release(
                        $biz,
                        $refundPaisa,
                        'outbox',
                        $outbox->id,
                        "release:dlr:outbox:{$outbox->id}",
                        "Released confirmed DLR failure ({$status})",
                    );
                }
            }

            return;
        }

        $outbox->update($updates);
    }

    /** The documented scheme: v1 = HMAC-SHA256(secret, "{t}.{rawBody}"), t within five minutes. */
    private function nishchitSignatureValid(Request $request, string $raw, string $secret): bool
    {
        $header = (string) $request->header('Nishchit-Signature', '');
        $parts = [];
        foreach (explode(',', $header) as $piece) {
            $kv = explode('=', trim($piece), 2);
            if (count($kv) === 2) {
                $parts[trim($kv[0])] = trim($kv[1]);
            }
        }
        $t = $parts['t'] ?? null;
        $v1 = $parts['v1'] ?? null;
        if ($t === null || $v1 === null || ! ctype_digit($t)) {
            return false;
        }
        if (abs(time() - (int) $t) > 300) {
            return false;
        }
        $expected = hash_hmac('sha256', $t . '.' . $raw, $secret);

        return hash_equals($expected, $v1);
    }
}
