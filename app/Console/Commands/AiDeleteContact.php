<?php

namespace App\Console\Commands;

use App\Services\Ai\ContactDataDeletionService;
use Illuminate\Console\Command;

/**
 * CLI contact data deletion / anonymization (Phase 5 Item 7).
 * Retains orders untouched as required by accounting & tax law.
 */
class AiDeleteContact extends Command
{
    protected $signature = 'ai:delete-contact
        {--business= : Business ID scope (optional when using --external-user)}
        {--conversation= : Specific conversation ID to delete/anonymize}
        {--external-user= : External Meta/platform user ID (PSID/ASID)}
        {--dry-run : Preview counts without modifying any database rows}';

    protected $description = 'Delete/anonymize a contact\'s messages, summaries, AI context snapshots, contact-tied knowledge, and webhook payloads (retains orders)';

    public function handle(ContactDataDeletionService $service): int
    {
        $biz = $this->option('business') !== null && $this->option('business') !== ''
            ? (int) $this->option('business')
            : null;
        $convId = $this->option('conversation') !== null && $this->option('conversation') !== ''
            ? (int) $this->option('conversation')
            : null;
        $extUser = trim((string) ($this->option('external-user') ?? '')) ?: null;
        $dryRun = (bool) $this->option('dry-run');

        if ($convId === null && $extUser === null) {
            $this->error('Provide at least --conversation=<id> or --external-user=<id>.');

            return self::FAILURE;
        }

        $res = $service->deleteForContact(
            externalUserId: $extUser,
            businessId: $biz,
            conversationId: $convId,
            provider: 'cli',
            actor: null,
            dryRun: $dryRun,
        );

        $this->info($dryRun ? 'Dry-run summary (no changes written):' : 'Contact data deleted/anonymized:');
        $this->line(json_encode([
            'confirmation_code' => $res['confirmation_code'],
            'status' => $res['status'],
            'summary' => $res['summary'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
