<?php

namespace App\Console\Commands;

use App\Models\ChannelConnection;
use App\Services\Ai\SchemaGuard;
use App\Services\MetaGraphService;
use App\Services\SettingsService;
use App\Services\ZernioService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Deploy-safety preflight check. Exits non-zero when pending migrations,
 * missing critical schema columns, or missing required settings are detected.
 * Never prints any secret value and never mutates data.
 */
class AppPreflight extends Command
{
    protected $signature = 'app:preflight {--json : Output machine-readable JSON report}';

    protected $description = 'Verify zero pending migrations, required schema, build manifest, and critical settings before serving traffic';

    /** @var list<array{0: string, 1: ?string}> */
    private const REQUIRED_SCHEMA = [
        ['webhook_events', null],
        ['seller_settings', 'ai_pipeline_mode'],
        ['seller_settings', 'zernio_connect_enabled'],
        ['seller_settings', 'zernio_profile_id'],
        ['seller_settings', 'ai_disclosure_enabled'],
        ['seller_settings', 'daily_llm_cap'],
        ['seller_settings', 'channel_modes_json'],
        ['conversations', 'ai_mode_override'],
        ['ai_rule_proposals', 'dismissed_at'],
        ['ai_audit_logs', null],
        ['data_deletion_requests', null],
        ['channel_connections', 'disconnected_at'],
        ['channel_connections', 'zernio_delete_after_at'],
        ['channel_connections', 'scopes_json'],
        ['chat_messages', 'delivery_status'],
        ['ai_runs', 'context_snapshot_enc'],
    ];

    public function handle(SettingsService $settings, ZernioService $zernio): int
    {
        SchemaGuard::reset();

        $pendingMigrations = $this->pendingMigrations();
        $missingSchema = $this->missingSchema();
        $missingSettings = $this->missingRequiredSettings($settings, $zernio);
        $warnings = [];

        $manifestPath = public_path('build/manifest.json');
        $buildManifestOk = File::exists($manifestPath);
        if (! $buildManifestOk) {
            $warnings[] = 'public/build/manifest.json is missing (run npm run build)';
        }

        // Phase 6 Task E: non-blocking WARNING when global Meta app secret is not set.
        if (SchemaGuard::hasTable('settings')) {
            $globalMetaSecret = (string) (MetaGraphService::decrypt($settings->get('meta.app_secret_enc')) ?? '');
            if ($globalMetaSecret === '') {
                $warnings[] = 'Global meta.app_secret_enc is not set — /api/meta/data-deletion and /api/meta/deauthorize return HTTP 503 until configured in Settings > API Connection > Messaging Channels.';
            }
        }

        $failed = $pendingMigrations !== [] || $missingSchema !== [] || $missingSettings !== [];

        $report = [
            'ok' => ! $failed,
            'environment' => app()->environment(),
            'pending_migrations' => $pendingMigrations,
            'missing_schema' => $missingSchema,
            'missing_settings' => $missingSettings,
            'build_manifest_present' => $buildManifestOk,
            'warnings' => $warnings,
        ];

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return $failed ? self::FAILURE : self::SUCCESS;
        }

        $this->info('Scalenow Bd Deploy Preflight Check (read-only)');
        $this->line('Environment: '.$report['environment']);
        $this->line('Pending migrations: '.count($pendingMigrations));
        foreach ($pendingMigrations as $m) {
            $this->error("  - Pending migration: {$m}");
        }

        $this->line('Missing required schema items: '.count($missingSchema));
        foreach ($missingSchema as $s) {
            $this->error("  - Missing schema: {$s}");
        }

        $this->line('Missing required settings: '.count($missingSettings));
        foreach ($missingSettings as $s) {
            $this->error("  - Missing setting: {$s}");
        }

        foreach ($warnings as $w) {
            $this->warn("  - Warning: {$w}");
        }

        if ($failed) {
            $this->error('PREFLIGHT FAILED — resolve pending migrations / missing settings before serving traffic.');

            return self::FAILURE;
        }

        $this->info('PREFLIGHT PASSED — database schema and required settings are ready.');

        return self::SUCCESS;
    }

    /** @return list<string> */
    private function pendingMigrations(): array
    {
        $migrator = app('migrator');
        $files = $migrator->getMigrationFiles(database_path('migrations'));
        $names = array_keys($files);

        if (! $migrator->repositoryExists()) {
            return array_values($names);
        }

        $ran = $migrator->getRepository()->getRan();

        return array_values(array_diff($names, $ran));
    }

    /** @return list<string> */
    private function missingSchema(): array
    {
        $missing = [];
        foreach (self::REQUIRED_SCHEMA as [$table, $column]) {
            if ($column === null) {
                if (! SchemaGuard::hasTable($table)) {
                    $missing[] = "table:{$table}";
                }
            } elseif (! SchemaGuard::hasColumn($table, $column)) {
                $missing[] = "{$table}.{$column}";
            }
        }

        return $missing;
    }

    /** @return list<string> */
    private function missingRequiredSettings(SettingsService $settings, ZernioService $zernio): array
    {
        $missing = [];

        if (trim((string) config('app.key', '')) === '') {
            $missing[] = 'APP_KEY is empty';
        }

        if (! SchemaGuard::hasTable('settings') || ! SchemaGuard::hasTable('channel_connections')) {
            return $missing;
        }

        $liveZernio = ChannelConnection::where('channel', ZernioService::CHANNEL)
            ->where('status', '!=', 'disconnected')
            ->exists();

        if ($liveZernio) {
            if ($zernio->apiKey() === null) {
                $missing[] = 'zernio.api_key_enc (required for live Zernio connections)';
            }
            if ($zernio->webhookSecret() === null) {
                $missing[] = 'zernio.webhook_secret_enc (required for fail-closed Zernio webhooks)';
            }
        }

        if (app()->environment('production')) {
            $liveMeta = ChannelConnection::whereIn('channel', ['facebook', 'instagram', 'whatsapp'])
                ->where('status', '!=', 'disconnected')
                ->exists();
            $globalMetaSecret = (string) (MetaGraphService::decrypt($settings->get('meta.app_secret_enc')) ?? '');
            if ($liveMeta && $globalMetaSecret === '') {
                $hasOwnSecretCol = SchemaGuard::hasColumn('channel_connections', 'app_secret_enc');
                $anyUnprotected = ChannelConnection::whereIn('channel', ['facebook', 'instagram', 'whatsapp'])
                    ->where('status', '!=', 'disconnected')
                    ->get()
                    ->contains(fn ($c) => ! $hasOwnSecretCol || (string) (MetaGraphService::decrypt($c->app_secret_enc) ?? '') === '');
                if ($anyUnprotected) {
                    $missing[] = 'meta.app_secret_enc or per-shop app_secret_enc (run webhooks:check-secrets)';
                }
            }
        }

        return $missing;
    }
}
