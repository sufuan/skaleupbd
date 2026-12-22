<?php

namespace App\Services\Ai\Contracts;

/**
 * Contract for every whitelisted AI pipeline tool.
 *
 * All Phase 3 tools are strictly READ-ONLY, tenant-scoped by $businessId,
 * validate their own arguments, and never mutate orders, points, or negotiation state.
 */
interface AiTool
{
    public function name(): string;

    public function description(): string;

    /**
     * Validate arguments and return a list of validation errors (empty = valid).
     *
     * @param  array<string, mixed>  $args
     * @return list<string>
     */
    public function validateArgs(array $args): array;

    /**
     * Execute strictly inside $businessId scope.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function execute(int $businessId, array $args): array;
}
