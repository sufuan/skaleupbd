<?php
namespace App\Services;
use App\Models\Order;
use App\Models\PixelEvent;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Server-side conversion events (owner 2026-12-15): Meta CAPI,
 * TikTok Events API and GA4 Measurement Protocol, per seller.
 * Tokens encrypted in settings; every attempt is a pixel_events row
 * so Delivery Health (sent / pending / failed) is real, never guessed.
 * Confirmed Purchase fires on order approve (OrderService::approve).
 */
class PixelService {
    public const PROVIDERS = ['meta', 'tiktok', 'ga4'];
    public function __construct(private readonly SettingsService $s) {}

    private function key(int $biz, string $p, string $f): string { return "pixel.{$biz}.{$p}.{$f}"; }

    /** Masked view for Settings — the token itself never leaves the server. */
    public function view(int $biz): array {
        $out = [];
        foreach (self::PROVIDERS as $p) {
            $out[$p] = [
                'id' => (string) $this->s->get($this->key($biz, $p, 'id'), ''),
                'has_token' => (string) $this->s->get($this->key($biz, $p, 'token_enc'), '') !== '',
                'test_event_code' => (string) $this->s->get($this->key($biz, $p, 'test_event_code'), ''),
                'health' => $this->health($biz, $p),
                'last' => $this->lastEvent($biz, $p),
            ];
        }
        return $out;
    }
    public function health(int $biz, string $p): array {
        $h = ['sent' => 0, 'pending' => 0, 'failed' => 0];
        if (!Schema::hasTable('pixel_events')) return $h;
        foreach (PixelEvent::where('business_id', $biz)->where('provider', $p)
            ->selectRaw('status, count(*) c')->groupBy('status')->get() as $r) {
            if (isset($h[$r->status])) $h[$r->status] = (int) $r->c;
        }
        return $h;
    }
    private function lastEvent(int $biz, string $p): ?array {
        if (!Schema::hasTable('pixel_events')) return null;
        $e = PixelEvent::where('business_id', $biz)->where('provider', $p)->latest('id')->first();
        return $e ? ['event' => $e->event_name, 'status' => $e->status,
            'at' => $e->created_at?->timezone('Asia/Dhaka')->format('d M Y, h:i A'),
            'response' => $e->response ? mb_substr($e->response, 0, 300) : null] : null;
    }
    public function configured(int $biz, string $p): bool {
        return (string) $this->s->get($this->key($biz, $p, 'id'), '') !== ''
            && (string) $this->s->get($this->key($biz, $p, 'token_enc'), '') !== '';
    }
    public function save(int $biz, string $p, array $d, $actor): void {
        $this->s->setLogged($this->key($biz, $p, 'id'), trim((string) ($d['id'] ?? '')), $actor);
        $this->s->setLogged($this->key($biz, $p, 'test_event_code'), trim((string) ($d['test_event_code'] ?? '')), $actor);
        // Blank token field = keep the saved one (masked form pattern).
        if (!empty($d['token'])) {
            $this->s->setLogged($this->key($biz, $p, 'token_enc'), MetaGraphService::encrypt(trim($d['token'])), $actor);
        }
        if (!empty($d['clear_token'])) {
            $this->s->setLogged($this->key($biz, $p, 'token_enc'), '', $actor);
        }
    }

    private function hashPhone(?string $phone): ?string {
        $d = preg_replace('/\D/', '', (string) $phone);
        if ($d === '') return null;
        if (str_starts_with($d, '01')) $d = '88' . $d; // BD local -> E.164 digits
        return hash('sha256', $d);
    }
    private function hashEmail(?string $email): ?string {
        $e = strtolower(trim((string) $email));
        return $e === '' ? null : hash('sha256', $e);
    }

    /** One real test event through the provider's own test channel. */
    public function sendTest(int $biz, string $p): array {
        if (!$this->configured($biz, $p)) return ['ok' => false, 'error' => 'Save the ID and access token first.'];
        // Owner decision 2026-12-20: no Test Event Code, no test
        // event at all. Meta and TikTok used to receive this as a
        // REAL 1 taka Purchase when the code was blank, polluting
        // the seller's ad data and teaching the ad account a fake
        // sale. GA4 is the one exception: its test goes to Google's
        // debug endpoint, which only validates and records nothing.
        if ($p !== 'ga4' && trim((string) $this->s->get($this->key($biz, $p, 'test_event_code'), '')) === '') {
            return ['ok' => false, 'error' => 'Add a Test Event Code first, then send the test. Without it the test would go as a real 1 taka Purchase and spoil your ad data, so nothing was sent.'];
        }
        return $this->dispatch($biz, $p, 'Purchase', 'test-' . $p . '-' . now()->timestamp . '-' . substr(md5(uniqid('', true)), 0, 8),
            null, 1.0, 'TEST', null, null, true);
    }

    /** Confirmed Purchase on approve — every configured provider, exactly once per order. */
    public function sendPurchase(Order $order): void {
        if (! in_array($order->status, ['Processing', 'Shipped', 'Delivered'], true)) {
            return;
        }
        foreach (self::PROVIDERS as $p) {
            try {
                if (!$this->configured((int) $order->business_id, $p)) continue;
                $eventId = 'purchase-' . $order->business_id . '-' . $order->id;
                $existing = PixelEvent::where('business_id', $order->business_id)
                    ->where('provider', $p)->where('event_id', $eventId)->first();
                if ($existing && $existing->status === 'sent') continue;
                $this->dispatch((int) $order->business_id, $p, 'Purchase', $eventId, $order->id,
                    (float) $order->grand_total, (string) $order->invoice_no,
                    $order->customer_phone, $order->customer_email ?? null, false, $existing);
            } catch (\Throwable $e) {
                // An ad event must never break order approval.
                report($e);
            }
        }
    }

    private function dispatch(int $biz, string $p, string $event, string $eventId, ?int $orderId,
        float $value, string $orderRef, ?string $phone, ?string $email, bool $isTest, ?PixelEvent $row = null): array {
        $row ??= PixelEvent::firstOrCreate(
            ['business_id' => $biz, 'provider' => $p, 'event_id' => $eventId],
            ['event_name' => $isTest ? $event . ' (test)' : $event, 'order_id' => $orderId, 'status' => 'pending']);
        if ($row->status === 'sent' && !$isTest) return ['ok' => true, 'error' => null];
        $row->update(['status' => 'pending', 'order_id' => $orderId ?? $row->order_id]);
        try {
            [$ok, $msg] = $this->call($biz, $p, $event, $eventId, $value, $orderRef, $phone, $email, $isTest);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Pixel dispatch failed', [
                'business_id' => $biz,
                'provider' => $p,
                'event_id' => $eventId,
                'error' => $e->getMessage(),
            ]);
            [$ok, $msg] = [false, 'Could not reach the pixel server right now. Check your Pixel ID and token and try again.'];
        }
        $row->update(['status' => $ok ? 'sent' : 'failed', 'response' => mb_substr((string) $msg, 0, 1000),
            'sent_at' => $ok ? now() : null]);
        return ['ok' => $ok, 'error' => $ok ? null : $msg];
    }

    /** @return array{0:bool,1:string} */
    private function call(int $biz, string $p, string $event, string $eventId, float $value,
        string $orderRef, ?string $phone, ?string $email, bool $isTest): array {
        $id = (string) $this->s->get($this->key($biz, $p, 'id'), '');
        $token = MetaGraphService::decrypt((string) $this->s->get($this->key($biz, $p, 'token_enc'), ''));
        $testCode = trim((string) $this->s->get($this->key($biz, $p, 'test_event_code'), ''));

        if ($p === 'meta') {
            $userData = array_filter(['ph' => $this->hashPhone($phone) ? [$this->hashPhone($phone)] : null,
                'em' => $this->hashEmail($email) ? [$this->hashEmail($email)] : null]);
            $body = ['data' => [[
                'event_name' => $event, 'event_time' => now()->timestamp, 'event_id' => $eventId,
                'action_source' => 'website', 'user_data' => $userData ?: ['client_user_agent' => 'Scalenow Bd'],
                'custom_data' => ['currency' => 'BDT', 'value' => $value, 'order_id' => $orderRef],
            ]], 'access_token' => $token];
            if ($isTest && $testCode !== '') $body['test_event_code'] = $testCode;
            $r = Http::timeout(15)->post('https://graph.facebook.com/v21.0/' . rawurlencode($id) . '/events', $body);
            return $r->successful()
                ? [true, 'Meta received ' . ($r->json('events_received') ?? 1) . ' event(s).']
                : [false, $r->json('error.message') ?? ('Meta HTTP ' . $r->status())];
        }
        if ($p === 'tiktok') {
            $body = ['event_source' => 'web', 'event_source_id' => $id, 'data' => [[
                'event' => 'CompletePayment', 'event_time' => now()->timestamp, 'event_id' => $eventId,
                'user' => array_filter(['phone' => $this->hashPhone($phone), 'email' => $this->hashEmail($email)]),
                'properties' => ['currency' => 'BDT', 'value' => $value, 'order_id' => $orderRef],
            ]]];
            if ($isTest && $testCode !== '') $body['test_event_code'] = $testCode;
            $r = Http::timeout(15)->withHeaders(['Access-Token' => $token])
                ->post('https://business-api.tiktok.com/open_api/v1.3/event/track/', $body);
            $code = $r->json('code');
            return ($r->successful() && ($code === 0 || $code === '0'))
                ? [true, 'TikTok received the event.']
                : [false, $r->json('message') ?? ('TikTok HTTP ' . $r->status())];
        }
        // GA4 Measurement Protocol; the debug endpoint validates a test event.
        $url = ($isTest ? 'https://www.google-analytics.com/debug/mp/collect' : 'https://www.google-analytics.com/mp/collect')
            . '?measurement_id=' . urlencode($id) . '&api_secret=' . urlencode((string) $token);
        $r = Http::timeout(15)->post($url, [
            'client_id' => 'scalenow-' . $biz . '-' . substr(md5($eventId), 0, 12),
            'events' => [['name' => 'purchase', 'params' => [
                'transaction_id' => $orderRef, 'currency' => 'BDT', 'value' => $value,
                'engagement_time_msec' => 1, 'session_id' => (string) now()->timestamp,
            ]]],
        ]);
        if (!$r->successful()) return [false, 'GA4 HTTP ' . $r->status()];
        $errors = $r->json('validationMessages') ?? [];
        return $errors === [] ? [true, $isTest ? 'GA4 validated the test event with no errors.' : 'GA4 received the event.']
            : [false, collect($errors)->pluck('description')->implode('; ')];
    }
}
