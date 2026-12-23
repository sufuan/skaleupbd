<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\WhatsAppAccount;
use App\Services\Ai\SchemaGuard;
use Illuminate\Console\Command;
use Illuminate\Http\Request;

/**
 * Local & Simulation-only signed WhatsApp webhook simulator.
 *
 * Refuses production and non-Demo / non-[AI-TEST] shops. Signs payload in-process
 * using the account's encrypted app_secret_enc without ever printing any secret,
 * and dispatches directly to the local /api/webhooks/whatsapp/{webhookKey} route.
 */
class WhatsAppSimulateWebhook extends Command
{
    protected $signature = 'whatsapp:simulate-webhook
        {--business=1 : Target business_id (Demo Shop or [AI-TEST] shop only)}
        {--type=text : text|image|audio|location|button|reaction|referral|status}
        {--text=Cotton Panjabi dam koto? : Message body for text/referral/button}
        {--from=8801315775550 : Simulated sender wa_id}';

    protected $description = 'Send a properly signed simulated WhatsApp Cloud API webhook to the local app route (refuses production).';

    public function handle(): int
    {
        if (app()->environment('production')) {
            $this->error('Refused: whatsapp:simulate-webhook cannot run in production.');

            return self::FAILURE;
        }

        if (! SchemaGuard::hasTable('whatsapp_accounts')) {
            $this->error('whatsapp_accounts table does not exist.');

            return self::FAILURE;
        }

        $bizId = (int) $this->option('business');
        $biz = Business::find($bizId);
        if (! $biz) {
            $this->error("Business #{$bizId} not found.");

            return self::FAILURE;
        }

        $isDemo = $bizId === 1 || str_starts_with((string) $biz->name, '[AI-TEST]');
        if (! $isDemo) {
            $this->error("Refused: business #{$bizId} ({$biz->name}) is neither Demo Shop nor an [AI-TEST] shop.");

            return self::FAILURE;
        }

        $account = WhatsAppAccount::forBusiness($bizId)->latest('id')->first();
        if (! $account) {
            $this->error("No WhatsAppAccount found for business #{$bizId}.");

            return self::FAILURE;
        }

        $type = strtolower(trim((string) $this->option('type')));
        $text = (string) $this->option('text');
        $from = preg_replace('/\D+/', '', (string) $this->option('from')) ?: '8801315775550';

        $payload = $this->buildPayload($account, $type, $text, $from);
        $raw = (string) json_encode($payload, JSON_UNESCAPED_UNICODE);
        $sig = 'sha256='.hash_hmac('sha256', $raw, (string) $account->app_secret_enc);

        $req = Request::create(
            "/api/webhooks/whatsapp/{$account->webhook_key}",
            'POST',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_HUB_SIGNATURE_256' => $sig,
            ],
            $raw
        );

        $response = app()->handle($req);
        $status = $response->getStatusCode();
        $this->info("Simulated WhatsApp webhook ({$type}) -> HTTP {$status} {$response->getContent()}");

        return $status === 200 ? self::SUCCESS : self::FAILURE;
    }

    /** @return array<string, mixed> */
    private function buildPayload(WhatsAppAccount $account, string $type, string $text, string $from): array
    {
        $wamid = 'wamid.SIM_'.bin2hex(random_bytes(8));
        $ts = (string) now()->timestamp;

        $value = [
            'messaging_product' => 'whatsapp',
            'metadata' => [
                'display_phone_number' => $account->display_phone_number ?: '8801581523795',
                'phone_number_id' => $account->phone_number_id,
            ],
        ];

        if ($type === 'status') {
            $value['statuses'] = [[
                'id' => $wamid,
                'status' => 'delivered',
                'timestamp' => $ts,
                'recipient_id' => $from,
            ]];
        } else {
            $value['contacts'] = [[
                'profile' => ['name' => '[AI-TEST] WhatsApp Customer'],
                'wa_id' => $from,
            ]];
            $msg = [
                'from' => $from,
                'id' => $wamid,
                'timestamp' => $ts,
                'type' => match ($type) {
                    'button' => 'interactive',
                    'referral' => 'text',
                    default => $type,
                },
            ];
            match ($type) {
                'image' => $msg['image'] = ['id' => 'media_sim_img_1', 'mime_type' => 'image/jpeg', 'caption' => $text],
                'audio' => $msg['audio'] = ['id' => 'media_sim_aud_1', 'mime_type' => 'audio/ogg; codecs=opus', 'voice' => true],
                'location' => $msg['location'] = ['latitude' => 23.8103, 'longitude' => 90.4125, 'name' => 'Mirpur 10', 'address' => 'Mirpur 10, Dhaka'],
                'button' => $msg['interactive'] = ['type' => 'button_reply', 'button_reply' => ['id' => 'btn_price', 'title' => $text]],
                'reaction' => $msg['reaction'] = ['message_id' => 'wamid.PREV', 'emoji' => '👍'],
                'referral' => [
                    $msg['text'] = ['body' => $text],
                    $msg['referral'] = ['source_type' => 'ad', 'source_id' => 'ad_sim_123', 'headline' => 'Cotton Panjabi Offer'],
                ],
                default => $msg['text'] = ['body' => $text],
            };
            $value['messages'] = [$msg];
        }

        return [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => $account->waba_id,
                'changes' => [[
                    'field' => 'messages',
                    'value' => $value,
                ]],
            ]],
        ];
    }
}
