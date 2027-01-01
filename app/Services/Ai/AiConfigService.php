<?php

namespace App\Services\Ai;

use App\Services\PlatformDynamicSettings;
use App\Services\SettingsService;
use Illuminate\Support\Facades\Crypt;

/**
 * Single source of truth for AI provider keys, task model routing, fallbacks,
 * and cost parameters. Reads strictly from encrypted DB Admin Settings
 * (platform_settings.ai_integration); never hardcodes model names inside
 * business logic and never exposes raw keys.
 */
class AiConfigService
{
    public const VALID_TASKS = ['heavy', 'light', 'vision', 'training', 'comment'];

    public function __construct(
        private readonly PlatformDynamicSettings $platformSettings,
        private readonly SettingsService $settings,
    ) {}

    /** @return array<string, mixed> */
    public function integration(): array
    {
        return $this->platformSettings->section('ai_integration');
    }

    public function isEnabled(): bool
    {
        return (bool) ($this->integration()['enabled'] ?? true);
    }

    public function provider(): string
    {
        $p = (string) ($this->integration()['provider'] ?? 'gemini');

        return in_array($p, ['gemini', 'claude'], true) ? $p : 'gemini';
    }

    public function modelFor(string $taskType): string
    {
        $task = in_array($taskType, self::VALID_TASKS, true) ? $taskType : 'light';
        $int = $this->integration();

        return trim((string) ($int[$task.'_model'] ?? ''));
    }

    public function fallbackFor(string $taskType): string
    {
        $task = in_array($taskType, self::VALID_TASKS, true) ? $taskType : 'light';
        $int = $this->integration();

        return trim((string) ($int[$task.'_fallback'] ?? ''));
    }

    /** Single canonical embedding model configured in Admin Settings. */
    public function embeddingModel(): string
    {
        return trim((string) ($this->integration()['embedding_model'] ?? ''));
    }

    public function temperature(): float
    {
        return max(0.0, min(1.5, (float) ($this->integration()['temperature'] ?? 0.4)));
    }

    public function maxOutputTokens(): int
    {
        return max(50, min(2000, (int) ($this->integration()['max_output_tokens'] ?? 300)));
    }

    public function usdToBdt(): float
    {
        return max(1.0, (float) ($this->integration()['usd_to_bdt'] ?? 122.0));
    }

    /**
     * Resolve encrypted API key: for Gemini, checks the dynamic `ai_api_configurations`
     * pool first (highest-priority enabled healthy config), falling back to stored
     * `platform_settings.ai_integration` -> legacy `ai.talker` -> env.
     */
    public function apiKey(string $provider): ?string
    {
        if ($provider === 'gemini' && SchemaGuard::hasTable('ai_api_configurations')) {
            try {
                $poolRow = \App\Models\AiApiConfiguration::where('provider', 'gemini')
                    ->where('enabled', true)
                    ->where('health_status', '!=', \App\Models\AiApiConfiguration::HEALTH_AUTH_FAILED)
                    ->orderBy('priority')
                    ->orderBy('id')
                    ->first();
                if ($poolRow && ($k = $poolRow->decryptedApiKey()) !== null) {
                    return $k;
                }
            } catch (\Throwable) {
            }
        }

        return $this->rawStoredKey($provider);
    }

    /** Direct read of legacy/platform stored Gemini key (used strictly for one-time pool bootstrap & fallback). */
    public function rawStoredGeminiKey(): ?string
    {
        return $this->rawStoredKey('gemini');
    }

    private function rawStoredKey(string $provider): ?string
    {
        $int = $this->integration();
        $enc = $int[$provider.'_key_enc'] ?? null;
        if ($enc) {
            try {
                $key = trim(Crypt::decryptString((string) $enc));
                if ($key !== '') {
                    return $key;
                }
            } catch (\Throwable) {
            }
        }

        $legacy = $this->settings->get('ai.talker', []);
        if (is_array($legacy) && ! empty($legacy[$provider.'_key_enc'])) {
            try {
                $key = trim(Crypt::decryptString((string) $legacy[$provider.'_key_enc']));
                if ($key !== '') {
                    return $key;
                }
            } catch (\Throwable) {
            }
        }

        $envKey = $provider === 'gemini'
            ? (string) config('services.gemini.key', '')
            : (string) config('services.anthropic.key', '');

        return trim($envKey) !== '' ? trim($envKey) : null;
    }

    /**
     * Estimate USD & BDT cost for a given model and token count.
     *
     * @return array{usd: float, bdt: float}
     */
    public function estimateCost(string $model, int $inputTokens, int $outputTokens): array
    {
        $m = strtolower($model);
        // Approximate per-1M token rates (USD).
        [$inRate, $outRate] = match (true) {
            str_contains($m, 'flash-lite') => [0.10, 0.40],
            str_contains($m, 'flash') => [0.30, 2.50],
            str_contains($m, 'claude') => [3.00, 15.00],
            default => [1.25, 10.00], // heavy / hydrogen / pro tier
        };

        $usd = round((($inputTokens / 1_000_000) * $inRate) + (($outputTokens / 1_000_000) * $outRate), 6);
        $bdt = round($usd * $this->usdToBdt(), 4);

        return ['usd' => $usd, 'bdt' => $bdt];
    }
}
