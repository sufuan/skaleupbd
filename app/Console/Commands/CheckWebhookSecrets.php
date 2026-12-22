<?php

namespace App\Console\Commands;

use App\Models\ChannelConnection;
use App\Services\MetaGraphService;
use App\Services\SettingsService;
use App\Services\ZernioService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only audit of webhook signing secrets across the platform and every
 * live seller channel connection. Run this before enabling or verifying
 * fail-closed webhook enforcement so no seller's live messages stop unexpectedly.
 * Never prints any secret value.
 */
class CheckWebhookSecrets extends Command
{
    protected $signature = 'webhooks:check-secrets {--json : Output JSON summary}';

    protected $description = 'Audit Meta and Zernio webhook signing secrets across all live shop connections (read-only)';

    public function handle(SettingsService $settings, ZernioService $zernio): int
    {
        $globalMetaSet = (string) (MetaGraphService::decrypt($settings->get('meta.app_secret_enc')) ?? '') !== '';
        $globalZernioSet = $zernio->webhookSecret() !== null;
        $hasConnSecretCol = Schema::hasColumn('channel_connections', 'app_secret_enc');

        $connections = ChannelConnection::with('business:id,name,public_id')
            ->where('status', '!=', 'disconnected')
            ->orderBy('business_id')
            ->orderBy('channel')
            ->get();

        $rows = [];
        $unprotected = [];
        $missingOwnMetaSecret = [];

        foreach ($connections as $conn) {
            $ownSecretSet = $hasConnSecretCol
                && (string) (MetaGraphService::decrypt($conn->app_secret_enc) ?? '') !== '';
            $isZernio = $conn->channel === ZernioService::CHANNEL;
            $effectiveProtected = $isZernio
                ? $globalZernioSet
                : ($ownSecretSet || $globalMetaSet);

            $item = [
                'connection_id' => $conn->id,
                'business_id' => (int) $conn->business_id,
                'shop_name' => $conn->business?->name ?? '(unknown)',
                'channel' => $conn->channel,
                'external_id' => $conn->external_id,
                'status' => $conn->status,
                'own_secret' => $isZernio ? 'n/a (global)' : ($ownSecretSet ? 'SET' : 'MISSING'),
                'effective_status' => $effectiveProtected ? 'PROTECTED' : 'UNPROTECTED',
            ];
            $rows[] = $item;

            if (! $effectiveProtected) {
                $unprotected[] = $item;
            }
            if (! $isZernio && ! $ownSecretSet) {
                $missingOwnMetaSecret[] = $item;
            }
        }

        $summary = [
            'environment' => app()->environment(),
            'global_meta_secret' => $globalMetaSet ? 'SET' : 'MISSING',
            'global_zernio_secret' => $globalZernioSet ? 'SET' : 'MISSING',
            'live_connections' => count($rows),
            'unprotected_count' => count($unprotected),
            'missing_own_meta_secret_count' => count($missingOwnMetaSecret),
            'unprotected' => $unprotected,
            'missing_own_meta_secret' => $missingOwnMetaSecret,
            'connections' => $rows,
        ];

        if ($this->option('json')) {
            $this->line(json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->info('Webhook Secret Audit (read-only — no secret values shown)');
        $this->line('Environment: ' . $summary['environment']);
        $this->line('Global Meta App Secret (meta.app_secret_enc): ' . $summary['global_meta_secret']);
        $this->line('Global Zernio Webhook Secret (zernio.webhook_secret_enc): ' . $summary['global_zernio_secret']);
        $this->line('Live connections checked: ' . $summary['live_connections']);

        if ($rows !== []) {
            $this->table(
                ['Conn ID', 'Shop ID', 'Shop Name', 'Channel', 'External ID', 'Status', 'Own Secret', 'Effective'],
                array_map(fn ($r) => [
                    $r['connection_id'],
                    $r['business_id'],
                    $r['shop_name'],
                    $r['channel'],
                    $r['external_id'],
                    $r['status'],
                    $r['own_secret'],
                    $r['effective_status'],
                ], $rows)
            );
        } else {
            $this->line('No live channel connections found in this database.');
        }

        if ($unprotected !== []) {
            $this->warn('UNPROTECTED connections (will receive HTTP 403 in production once fail-closed is active): ' . count($unprotected));
        } else {
            $this->info('All live connections have a valid signing secret path.');
        }

        return self::SUCCESS;
    }
}
