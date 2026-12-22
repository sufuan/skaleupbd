<?php

namespace App\Console\Commands;

use App\Http\Controllers\MetaComplianceController;
use App\Models\Business;
use App\Services\Ai\MetaComplianceService;
use Illuminate\Console\Command;
use Illuminate\Http\Request;

/**
 * Safe Meta Data Deletion / Deauthorize signed_request simulator (Phase 5 Item 9).
 *
 * Computes the HMAC-SHA256 signed_request in-process from the encrypted Meta App Secret
 * without EVER printing the secret or raw signature key, and dispatches through
 * MetaComplianceController directly.
 *
 * Strict refusals:
 *   - REFUSES when APP_ENV is `production`.
 *   - REFUSES any business that is NOT Demo Shop (`demo-shop`) or `[AI-TEST]`-prefixed.
 */
class AiSimulateMetaDeletion extends Command
{
    protected $signature = 'ai:simulate-meta-deletion
        {--business= : Target business ID (MUST be Demo Shop or [AI-TEST] shop)}
        {--user-id= : Simulated Meta external user ID (e.g. ai-test-user-1)}
        {--invalid : Deliberately corrupt the signature to test fail-closed rejection}
        {--replay : Send the same signed_request twice to test replay rejection}
        {--deauthorize : Target /api/meta/deauthorize instead of /api/meta/data-deletion}';

    protected $description = 'Safely simulate a signed Meta data deletion or deauthorize callback without printing secrets (Demo Shop / [AI-TEST] only)';

    public function handle(MetaComplianceService $compliance, MetaComplianceController $controller): int
    {
        if (app()->environment('production') || strtolower((string) config('app.env')) === 'production') {
            $this->error('REFUSED: ai:simulate-meta-deletion cannot run when APP_ENV is production.');

            return self::FAILURE;
        }

        $bizId = (int) ($this->option('business') ?? 0);
        if ($bizId <= 0) {
            $this->error('Missing required --business=<id>.');

            return self::FAILURE;
        }

        $business = Business::find($bizId);
        if (! $business) {
            $this->error("Business #{$bizId} not found.");

            return self::FAILURE;
        }

        $isDemo = strtolower((string) $business->public_id) === 'demo-shop'
            || strtolower(trim((string) $business->name)) === 'demo shop';
        $isAiTest = str_starts_with((string) $business->name, '[AI-TEST]')
            || str_starts_with(strtolower((string) $business->public_id), 'ai-test');

        if (! $isDemo && ! $isAiTest) {
            $this->error("REFUSED: Business #{$bizId} ({$business->name}) is neither Demo Shop nor an [AI-TEST] shop.");

            return self::FAILURE;
        }

        $userId = trim((string) ($this->option('user-id') ?? ''));
        if ($userId === '') {
            $this->error('Missing required --user-id=<external_user_id>.');

            return self::FAILURE;
        }

        $secrets = $compliance->configuredAppSecrets();
        if ($secrets === []) {
            $this->error('No encrypted Meta App Secret is configured in platform settings. Set it in Admin Settings > API Connection > Messaging Channels first.');

            return self::FAILURE;
        }

        $secret = $secrets[0];
        $signedRequest = $compliance->buildSignedRequest(['user_id' => $userId], $secret);
        if ($this->option('invalid')) {
            $signedRequest = 'INVALID_SIG_'.substr($signedRequest, 12);
        }

        $isDeauth = (bool) $this->option('deauthorize');
        $uri = $isDeauth ? '/api/meta/deauthorize' : '/api/meta/data-deletion';

        $dispatch = function (string $sr) use ($uri, $isDeauth, $controller): array {
            $req = Request::create($uri, 'POST', ['signed_request' => $sr]);
            $resp = $isDeauth ? $controller->deauthorize($req) : $controller->dataDeletion($req);

            return [
                'http_status' => $resp->getStatusCode(),
                'body' => json_decode((string) $resp->getContent(), true),
            ];
        };

        $first = $dispatch($signedRequest);
        $result = [
            'ok' => true,
            'endpoint' => $uri,
            'business_id' => $bizId,
            'first_attempt' => $first,
        ];

        if ($this->option('replay')) {
            $result['replay_attempt'] = $dispatch($signedRequest);
        }

        // Never print $secret or $signedRequest!
        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
