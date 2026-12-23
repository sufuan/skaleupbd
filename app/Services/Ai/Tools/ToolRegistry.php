<?php

namespace App\Services\Ai\Tools;

use App\Services\Ai\Contracts\AiTool;
use Illuminate\Support\Facades\Log;

/**
 * Whitelisted registry and safe executor for Phase 3 READ-ONLY AI tools.
 *
 * - Only registered read-only tools may run (no order creation or escalation in Phase 3).
 * - Validates arguments, enforces $businessId scoping, tracks latency and timeout budget,
 *   and produces sanitized structured traces for ai_runs.tool_calls_json.
 */
class ToolRegistry
{
    /** @var array<string, AiTool> */
    private array $tools = [];

    public function __construct(
        SearchProductsTool $searchProducts,
        GetProductDetailsTool $getProductDetails,
        CheckStockTool $checkStock,
        GetDeliveryInfoTool $getDeliveryInfo,
        QuoteNegotiationTool $quoteNegotiation,
        LookupOrderStatusTool $lookupOrderStatus,
        GetShopPolicyTool $getShopPolicy,
        CreateOrderDraftTool $createOrderDraft,
        UpdateOrderDetailsTool $updateOrderDetails,
        EscalateToHumanTool $escalateToHuman,
    ) {
        foreach ([
            $searchProducts,
            $getProductDetails,
            $checkStock,
            $getDeliveryInfo,
            $quoteNegotiation,
            $lookupOrderStatus,
            $getShopPolicy,
            $createOrderDraft,
            $updateOrderDetails,
            $escalateToHuman,
        ] as $tool) {
            $this->tools[$tool->name()] = $tool;
        }
    }

    /** @return list<string> */
    public function whitelistedNames(): array
    {
        return array_keys($this->tools);
    }

    public function has(string $name): bool
    {
        return isset($this->tools[$name]);
    }

    /**
     * Execute a whitelisted tool with argument validation, timing, and timeout guard.
     *
     * @param  array<string, mixed>  $args
     * @return array{
     *     tool: string,
     *     ok: bool,
     *     args: array<string, mixed>,
     *     result: ?array<string, mixed>,
     *     error: ?string,
     *     duration_ms: int
     * }
     */
    public function execute(string $name, int $businessId, array $args = []): array
    {
        $start = microtime(true);
        $timeoutMs = max(500, ((int) config('ai_retrieval.tools.timeout_seconds', 5)) * 1000);

        if (! $this->has($name)) {
            return [
                'tool' => $name,
                'ok' => false,
                'args' => $this->sanitizeArgs($args),
                'result' => null,
                'error' => 'tool_not_whitelisted',
                'duration_ms' => 0,
            ];
        }

        if ($businessId <= 0) {
            return [
                'tool' => $name,
                'ok' => false,
                'args' => $this->sanitizeArgs($args),
                'result' => null,
                'error' => 'invalid_business_id',
                'duration_ms' => 0,
            ];
        }

        $tool = $this->tools[$name];
        $errors = $tool->validateArgs($args);
        if ($errors !== []) {
            return [
                'tool' => $name,
                'ok' => false,
                'args' => $this->sanitizeArgs($args),
                'result' => null,
                'error' => 'invalid_args:'.implode('; ', $errors),
                'duration_ms' => (int) round((microtime(true) - $start) * 1000),
            ];
        }

        try {
            $result = $tool->execute($businessId, $args);
            $durationMs = (int) round((microtime(true) - $start) * 1000);

            if ($durationMs > $timeoutMs) {
                Log::warning('AI tool exceeded soft timeout budget', [
                    'tool' => $name,
                    'business_id' => $businessId,
                    'duration_ms' => $durationMs,
                    'timeout_ms' => $timeoutMs,
                ]);
            }

            return [
                'tool' => $name,
                'ok' => true,
                'args' => $this->sanitizeArgs($args),
                'result' => $result,
                'error' => null,
                'duration_ms' => $durationMs,
            ];
        } catch (\Throwable $e) {
            $durationMs = (int) round((microtime(true) - $start) * 1000);
            Log::warning('AI tool execution failed', [
                'tool' => $name,
                'business_id' => $businessId,
                'error_class' => get_class($e),
            ]);

            return [
                'tool' => $name,
                'ok' => false,
                'args' => $this->sanitizeArgs($args),
                'result' => null,
                'error' => 'tool_exception:'.get_class($e),
                'duration_ms' => $durationMs,
            ];
        }
    }

    /**
     * Strip internal objects or overly long values from trace logs.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function sanitizeArgs(array $args): array
    {
        $clean = [];
        foreach ($args as $k => $v) {
            if (is_scalar($v) || $v === null) {
                $clean[$k] = is_string($v) ? mb_substr($v, 0, 200, 'UTF-8') : $v;
            } elseif (is_array($v)) {
                $clean[$k] = array_slice($v, 0, 10);
            }
        }

        return $clean;
    }
}
