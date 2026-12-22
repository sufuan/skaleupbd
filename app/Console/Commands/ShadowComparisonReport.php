<?php

namespace App\Console\Commands;

use App\Models\AiRun;
use App\Models\ChatMessage;
use App\Services\Ai\SchemaGuard;
use Illuminate\Console\Command;

/**
 * Phase 4 Part B8 — Side-by-side shadow comparison report.
 *
 * Compares legacy RuleBrainService replies against new AI-first pipeline shadow
 * drafts per turn: legacy silence vs new reply counts, validator fail rate,
 * fallback level distribution, handoff rate, and average cost/latency per turn.
 * Supports readable plain text and CSV output (`--format=csv` or `--csv=path`).
 */
class ShadowComparisonReport extends Command
{
    protected $signature = 'ai:shadow-report
        {--business= : Filter by business_id}
        {--days=7 : Number of days to look back}
        {--format=text : Output format: text | csv}
        {--csv= : Optional file path to also write CSV rows}';

    protected $description = 'Compare legacy replies vs AI-first shadow drafts side by side (plain text and CSV)';

    public function handle(): int
    {
        if (! SchemaGuard::hasTable('ai_runs')) {
            $this->error('ai_runs table does not exist yet. Run php artisan migrate first.');

            return self::FAILURE;
        }

        $bizOpt = $this->option('business');
        $businessId = ($bizOpt !== null && $bizOpt !== '') ? (int) $bizOpt : null;
        $days = max(1, min(365, (int) $this->option('days')));
        $cutoff = now()->subDays($days);

        $runs = AiRun::query()
            ->when($businessId !== null, fn ($q) => $q->where('business_id', $businessId))
            ->where('created_at', '>=', $cutoff)
            ->orderBy('id')
            ->get();

        $total = $runs->count();
        $legacySilence = 0;
        $newReplied = 0;
        $validatorChecked = 0;
        $validatorFailed = 0;
        $handoffCount = 0;
        $fallbackDist = [0 => 0, 1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
        $fallbackReasons = [];
        $sumUsd = 0.0;
        $sumBdt = 0.0;
        $sumLatency = 0;

        $rows = [];
        foreach ($runs as $run) {
            $inbound = $run->inbound_message_id
                ? ChatMessage::where('business_id', $run->business_id)->find($run->inbound_message_id)
                : null;

            // Find the legacy reply created right after this inbound message (if any).
            $legacyReply = null;
            if ($inbound) {
                $nextInboundId = ChatMessage::where('business_id', $run->business_id)
                    ->where('conversation_id', $run->conversation_id)
                    ->where('direction', 'in')
                    ->where('id', '>', $inbound->id)
                    ->min('id');

                $legacyReply = ChatMessage::where('business_id', $run->business_id)
                    ->where('conversation_id', $run->conversation_id)
                    ->where('direction', 'out')
                    ->where('sender', 'ai')
                    ->where('id', '>', $inbound->id)
                    ->when($nextInboundId !== null, fn ($q) => $q->where('id', '<', $nextInboundId))
                    ->when(SchemaGuard::hasColumn('chat_messages', 'ai_run_id'), fn ($q) => $q->whereNull('ai_run_id'))
                    ->orderBy('id')
                    ->first();
            }

            $legacyText = trim((string) ($legacyReply?->body ?? ''));
            $newDraft = trim((string) ($run->draft_text ?? ''));
            if ($legacyText === '') {
                $legacySilence++;
            }
            if ($newDraft !== '') {
                $newReplied++;
            }

            $vJson = (array) ($run->validator_result_json ?? []);
            if (isset($vJson['validator']) && is_array($vJson['validator'])) {
                $validatorChecked++;
                if (empty($vJson['validator']['passed'])) {
                    $validatorFailed++;
                }
            }

            $lvl = (int) $run->fallback_level;
            $fallbackDist[$lvl] = ($fallbackDist[$lvl] ?? 0) + 1;

            $fbReason = (string) ($vJson['fallback_reason'] ?? '');
            if ($lvl === 4 && $fbReason !== '') {
                $fallbackReasons[$fbReason] = ($fallbackReasons[$fbReason] ?? 0) + 1;
            }

            $isHandoff = $run->final_action === 'handoff'
                || in_array((string) ($vJson['policy']['action'] ?? ''), ['hard_handoff', 'voice_failed_handoff'], true)
                || $lvl === 4;
            if ($isHandoff) {
                $handoffCount++;
            }

            $sumUsd += (float) $run->cost_usd;
            $sumBdt += (float) $run->cost_bdt;
            $sumLatency += (int) $run->latency_ms;

            $rows[] = [
                'ai_run_id' => $run->id,
                'business_id' => $run->business_id,
                'conversation_id' => $run->conversation_id,
                'created_at' => $run->created_at?->toDateTimeString() ?? '',
                'customer_message' => mb_substr(str_replace(["\r", "\n"], ' ', (string) ($inbound?->body ?? '')), 0, 120, 'UTF-8'),
                'legacy_reply' => $legacyText !== '' ? mb_substr(str_replace(["\r", "\n"], ' ', $legacyText), 0, 140, 'UTF-8') : '[SILENT]',
                'new_draft' => $newDraft !== '' ? mb_substr(str_replace(["\r", "\n"], ' ', $newDraft), 0, 140, 'UTF-8') : '[NONE]',
                'final_action' => (string) $run->final_action,
                'fallback_level' => $lvl,
                'fallback_reason' => $fbReason !== '' ? $fbReason : '-',
                'validator_passed' => isset($vJson['validator']['passed']) ? ($vJson['validator']['passed'] ? 'yes' : 'no') : 'n/a',
                'latency_ms' => (int) $run->latency_ms,
                'cost_usd' => number_format((float) $run->cost_usd, 6, '.', ''),
                'cost_bdt' => number_format((float) $run->cost_bdt, 4, '.', ''),
            ];
        }

        $summary = [
            'total_turns' => $total,
            'legacy_silence_count' => $legacySilence,
            'new_reply_count' => $newReplied,
            'validator_fail_rate_pct' => $validatorChecked > 0 ? round(($validatorFailed / $validatorChecked) * 100, 2) : 0.0,
            'handoff_rate_pct' => $total > 0 ? round(($handoffCount / $total) * 100, 2) : 0.0,
            'fallback_distribution' => $fallbackDist,
            'avg_cost_usd' => $total > 0 ? round($sumUsd / $total, 6) : 0.0,
            'avg_cost_bdt' => $total > 0 ? round($sumBdt / $total, 4) : 0.0,
            'avg_latency_ms' => $total > 0 ? (int) round($sumLatency / $total) : 0,
        ];

        $csvOut = $this->formatCsv($rows);
        $csvPath = $this->option('csv');
        if (is_string($csvPath) && trim($csvPath) !== '') {
            file_put_contents(trim($csvPath), $csvOut);
        }

        if (strtolower((string) $this->option('format')) === 'csv') {
            $this->line($csvOut);

            return self::SUCCESS;
        }

        $this->info('Scalenow Bd — AI Shadow Comparison Report');
        $this->table(
            ['Metric', 'Value'],
            [
                ['Business filter', $businessId !== null ? "#{$businessId}" : 'All businesses'],
                ['Lookback window', "{$days} day(s)"],
                ['Total runs analyzed', $summary['total_turns']],
                ['Legacy silence count', $summary['legacy_silence_count']],
                ['New pipeline reply/draft count', $summary['new_reply_count']],
                ['Validator fail rate', $summary['validator_fail_rate_pct'].'%'],
                ['Handoff rate', $summary['handoff_rate_pct'].'%'],
                ['Fallback levels (L0/L1/L2/L3/L4/L5)', implode(' / ', $summary['fallback_distribution'])],
                ['Level-4 reasons', $fallbackReasons !== []
                    ? implode(', ', array_map(fn ($k, $v) => "{$k}={$v}", array_keys($fallbackReasons), $fallbackReasons))
                    : 'none'],
                ['Avg cost per turn', '$'.number_format($summary['avg_cost_usd'], 6).' ('.number_format($summary['avg_cost_bdt'], 4).' BDT)'],
                ['Avg latency per turn', $summary['avg_latency_ms'].' ms'],
            ]
        );

        if ($rows !== []) {
            $this->table(
                ['Run', 'Customer', 'Legacy Reply', 'New Draft', 'Action', 'Lvl', 'Reason', 'Val'],
                array_map(fn ($r) => [
                    $r['ai_run_id'],
                    mb_substr($r['customer_message'], 0, 35, 'UTF-8'),
                    mb_substr($r['legacy_reply'], 0, 40, 'UTF-8'),
                    mb_substr($r['new_draft'], 0, 40, 'UTF-8'),
                    $r['final_action'],
                    $r['fallback_level'],
                    $r['fallback_reason'],
                    $r['validator_passed'],
                ], array_slice($rows, 0, 50))
            );
        }

        return self::SUCCESS;
    }

    /** @param list<array<string, mixed>> $rows */
    private function formatCsv(array $rows): string
    {
        $headers = [
            'ai_run_id', 'business_id', 'conversation_id', 'created_at',
            'customer_message', 'legacy_reply', 'new_draft', 'final_action',
            'fallback_level', 'fallback_reason', 'validator_passed', 'latency_ms', 'cost_usd', 'cost_bdt',
        ];
        $fh = fopen('php://temp', 'r+');
        fputcsv($fh, $headers);
        foreach ($rows as $row) {
            fputcsv($fh, array_map(fn ($h) => $row[$h] ?? '', $headers));
        }
        rewind($fh);
        $csv = (string) stream_get_contents($fh);
        fclose($fh);

        return trim($csv);
    }
}
