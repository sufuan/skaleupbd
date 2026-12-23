<?php

namespace App\Services\Ai;

use App\Models\AiRun;
use App\Models\ChatMessage;
use App\Models\ContextSource;
use App\Models\Conversation;
use App\Models\ConversationSummary;
use App\Models\Customer;
use App\Models\DataDeletionRequest;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeEntry;
use App\Models\Order;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\PhoneNormalizer;
use Illuminate\Support\Str;

/**
 * Contact data deletion & anonymization service (Phase 5 Item 7).
 *
 * Removes or anonymizes:
 *   - conversation_summaries rows for the contact's conversations
 *   - ai_runs.context_snapshot_enc + PII in understanding_json/draft_text
 *   - knowledge_chunks / knowledge_entries tied directly to the contact/conversation
 *   - webhook_events.payload_enc referencing the contact's external_user_id or conversation
 *   - conversation contact fields & chat message bodies
 *
 * STRICTLY RETAINS `orders` (and financial/accounting ledger rows) untouched as
 * required by tax, accounting, and dispute-resolution obligations in Bangladesh.
 */
class ContactDataDeletionService
{
    public function __construct(private readonly AiAuditService $audit) {}

    /**
     * Delete/anonymize contact data by Meta external_user_id (or optional business scope)
     * or by a specific conversation.
     *
     * @return array{
     *     confirmation_code: string,
     *     status: string,
     *     summary: array<string, int|bool>,
     *     record: ?DataDeletionRequest
     * }
     */
    public function deleteForContact(
        ?string $externalUserId = null,
        ?int $businessId = null,
        ?int $conversationId = null,
        string $provider = 'meta',
        ?string $requestHash = null,
        ?User $actor = null,
        bool $dryRun = false,
    ): array {
        $extId = trim((string) ($externalUserId ?? ''));
        $confirmationCode = 'DEL-'.strtoupper(Str::random(12));

        $convQuery = Conversation::query();
        if ($businessId !== null && $businessId > 0) {
            $convQuery->where('business_id', $businessId);
        }
        if ($conversationId !== null && $conversationId > 0) {
            $convQuery->where('id', $conversationId);
        } elseif ($extId !== '') {
            $extDigits = preg_replace('/\D+/', '', $extId) ?? '';
            $normExt = $extDigits !== '' ? PhoneNormalizer::normalize($extDigits) : null;
            $convQuery->where(function ($q) use ($extId, $extDigits, $normExt) {
                $q->where('external_id', $extId);
                if ($extDigits !== '' && $extDigits !== $extId) {
                    $q->orWhere('external_id', $extDigits);
                }
                if ($normExt !== null && $normExt !== '') {
                    $q->orWhere('customer_phone', $normExt);
                }
            });
        } else {
            $convQuery->whereRaw('1 = 0');
        }

        $conversations = $convQuery->get();
        $convIds = $conversations->pluck('id')->map(fn ($id) => (int) $id)->all();
        $bizIds = $conversations->pluck('business_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        if ($businessId !== null && $businessId > 0 && ! in_array($businessId, $bizIds, true)) {
            $bizIds[] = $businessId;
        }

        $phones = $conversations->pluck('customer_phone')
            ->filter()
            ->map(fn ($p) => PhoneNormalizer::normalize((string) $p))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $summary = [
            'conversations_anonymized' => count($convIds),
            'messages_anonymized' => 0,
            'summaries_deleted' => 0,
            'ai_run_snapshots_cleared' => 0,
            'contact_knowledge_deleted' => 0,
            'webhook_payloads_scrubbed' => 0,
            'context_sources_deleted' => 0,
            'whatsapp_notification_logs_deleted' => 0,
            'whatsapp_media_deleted' => 0,
            'orders_retained' => 0,
            'dry_run' => $dryRun,
        ];

        // Count retained orders (NEVER deleted!)
        if ($phones !== [] && $bizIds !== []) {
            $summary['orders_retained'] = Order::whereIn('business_id', $bizIds)
                ->whereIn('customer_phone', $phones)
                ->count();
        }

        // 1. Conversation summaries
        if ($convIds !== [] && SchemaGuard::hasTable('conversation_summaries')) {
            $q = ConversationSummary::whereIn('conversation_id', $convIds);
            $summary['summaries_deleted'] = $dryRun ? $q->count() : $q->delete();
        }

        // 2. AI Runs context_snapshot_enc + draft PII scrub
        if ($convIds !== [] && SchemaGuard::hasTable('ai_runs')) {
            $runs = AiRun::whereIn('conversation_id', $convIds)->get();
            $summary['ai_run_snapshots_cleared'] = $runs->count();
            if (! $dryRun) {
                foreach ($runs as $run) {
                    $u = is_array($run->understanding_json) ? $run->understanding_json : null;
                    if (is_array($u) && isset($u['entities']) && is_array($u['entities'])) {
                        foreach (['customer_name', 'phone', 'address', 'area'] as $piiKey) {
                            if (isset($u['entities'][$piiKey])) {
                                $u['entities'][$piiKey] = null;
                            }
                        }
                    }
                    $run->context_snapshot_enc = null;
                    $run->understanding_json = $u;
                    $run->save();
                }
            }
        }

        // 3. Contact-tied knowledge entries / chunks (explicitly referencing contact external_id, conversation_id, or phone)
        $tokens = array_values(array_filter(array_unique(array_merge(
            $extId !== '' ? [$extId] : [],
            array_map(fn ($id) => "conversation:{$id}", $convIds),
            $phones
        ))));
        if ($tokens !== [] && $bizIds !== []) {
            if (SchemaGuard::hasTable('knowledge_chunks')) {
                $chunkQ = KnowledgeChunk::whereIn('business_id', $bizIds)
                    ->where(function ($sub) use ($tokens) {
                        foreach ($tokens as $tok) {
                            $sub->orWhere('content', 'like', '%'.$tok.'%')
                                ->orWhere('title', 'like', '%'.$tok.'%');
                        }
                    });
                $summary['contact_knowledge_deleted'] += $dryRun ? $chunkQ->count() : $chunkQ->delete();
            }
            if (SchemaGuard::hasTable('knowledge_entries')) {
                $entryQ = KnowledgeEntry::whereIn('business_id', $bizIds)
                    ->where(function ($sub) use ($tokens) {
                        foreach ($tokens as $tok) {
                            $sub->orWhere('body', 'like', '%'.$tok.'%')
                                ->orWhere('title', 'like', '%'.$tok.'%');
                        }
                    });
                $summary['contact_knowledge_deleted'] += $dryRun ? $entryQ->count() : $entryQ->delete();
            }
        }

        // 4. Webhook payloads referencing this contact
        $extTargets = array_values(array_filter(array_unique(array_merge(
            $extId !== '' ? [$extId] : [],
            $conversations->pluck('external_id')->filter()->map(fn ($v) => (string) $v)->all()
        ))));
        if ($extTargets !== [] && SchemaGuard::hasTable('webhook_events')) {
            $events = WebhookEvent::query()
                ->when($bizIds !== [], fn ($q) => $q->where(function ($sub) use ($bizIds) {
                    $sub->whereIn('business_id', $bizIds)->orWhereNull('business_id');
                }))
                ->whereNotNull('payload_enc')
                ->get();

            foreach ($events as $ev) {
                $encoded = json_encode($ev->payload_enc, JSON_UNESCAPED_UNICODE) ?: '';
                $hit = false;
                foreach ($extTargets as $target) {
                    if ($target !== '' && str_contains($encoded, $target)) {
                        $hit = true;
                        break;
                    }
                }
                if ($hit) {
                    $summary['webhook_payloads_scrubbed']++;
                    if (! $dryRun) {
                        $ev->payload_enc = ['redacted' => true, 'confirmation_code' => $confirmationCode];
                        $ev->save();
                    }
                }
            }
        }

        // 5. Context sources for these conversations
        if ($convIds !== [] && SchemaGuard::hasTable('context_sources')) {
            $csQ = ContextSource::whereIn('conversation_id', $convIds);
            $summary['context_sources_deleted'] = $dryRun ? $csQ->count() : $csQ->delete();
        }

        // 5b. WhatsApp notification logs for this contact (orders stay untouched)
        if (SchemaGuard::hasTable('whatsapp_notification_log') && $phones !== [] && $bizIds !== []) {
            $contactOrderIds = Order::whereIn('business_id', $bizIds)
                ->whereIn('customer_phone', $phones)
                ->pluck('id')
                ->all();
            $contactCustomerIds = Customer::whereIn('business_id', $bizIds)
                ->whereIn('phone', $phones)
                ->pluck('id')
                ->all();

            if ($contactOrderIds !== [] || $contactCustomerIds !== []) {
                $waLogQ = \Illuminate\Support\Facades\DB::table('whatsapp_notification_log')
                    ->whereIn('business_id', $bizIds)
                    ->where(function ($sub) use ($contactOrderIds, $contactCustomerIds) {
                        if ($contactOrderIds !== []) {
                            $sub->orWhereIn('order_id', $contactOrderIds);
                        }
                        if ($contactCustomerIds !== []) {
                            $sub->orWhereIn('customer_id', $contactCustomerIds);
                        }
                    });
                $summary['whatsapp_notification_logs_deleted'] = $dryRun ? $waLogQ->count() : $waLogQ->delete();
            }
        }

        // 5c. Anonymize matching comments by this author (TikTok/Facebook comment authors, orders stay untouched)
        if ($extTargets !== [] && SchemaGuard::hasTable('comments')) {
            $cmtQ = \App\Models\Comment::query()
                ->when($bizIds !== [], fn ($q) => $q->whereIn('business_id', $bizIds))
                ->whereIn('author_ref', $extTargets);
            $summary['comments_anonymized'] = $dryRun ? $cmtQ->count() : $cmtQ->update([
                'author_name' => 'Deleted User',
                'body' => '[deleted]',
            ]);
        }

        // 6. Anonymize conversations & chat messages (keeping conversation rows intact for referential integrity)
        if ($convIds !== []) {
            $msgQ = ChatMessage::whereIn('conversation_id', $convIds);
            $summary['messages_anonymized'] = $msgQ->count();

            // 6a. Purge cached WhatsApp media files linked to these messages
            $mediaBase = realpath(storage_path('app/whatsapp-media')) ?: storage_path('app/whatsapp-media');
            $msgsWithMeta = ChatMessage::whereIn('conversation_id', $convIds)->whereNotNull('meta')->get(['id', 'meta']);
            foreach ($msgsWithMeta as $m) {
                $metaArr = is_array($m->meta) ? $m->meta : [];
                $candidatePaths = array_filter([
                    $metaArr['cached_path'] ?? null,
                    $metaArr['media_path'] ?? null,
                    $metaArr['local_path'] ?? null,
                ], 'is_string');
                foreach ($candidatePaths as $relOrAbs) {
                    $abs = str_starts_with($relOrAbs, $mediaBase)
                        ? $relOrAbs
                        : storage_path('app/'.ltrim($relOrAbs, '/\\'));
                    $real = realpath($abs);
                    if ($real && str_starts_with($real, $mediaBase) && is_file($real)) {
                        $summary['whatsapp_media_deleted']++;
                        if (! $dryRun) {
                            @unlink($real);
                        }
                    }
                }
            }

            if (! $dryRun) {
                $updateMsg = ['body' => '[deleted]', 'meta' => ['deleted_by_compliance' => true]];
                if (SchemaGuard::hasColumn('chat_messages', 'normalized_text')) {
                    $updateMsg['normalized_text'] = null;
                }
                ChatMessage::whereIn('conversation_id', $convIds)->update($updateMsg);

                foreach ($conversations as $conv) {
                    $conv->customer_name = 'Deleted User';
                    $conv->customer_phone = null;
                    $conv->customer_address = null;
                    $conv->staff_note = null;
                    $conv->ai_paused = true;
                    $conv->state_data = ['deleted_at' => now()->toIso8601String(), 'confirmation_code' => $confirmationCode];
                    $conv->save();
                }
            }
        }

        $record = null;
        if (! $dryRun && SchemaGuard::hasTable('data_deletion_requests')) {
            $customerId = ($phones !== [] && $bizIds !== [])
                ? Customer::whereIn('business_id', $bizIds)->whereIn('phone', $phones)->value('id')
                : null;

            $record = DataDeletionRequest::create([
                'provider' => substr($provider, 0, 30),
                'confirmation_code' => $confirmationCode,
                'request_hash' => $requestHash,
                'external_user_id' => $extId !== '' ? substr($extId, 0, 120) : null,
                'business_id' => $businessId ?? ($bizIds[0] ?? null),
                'customer_id' => $customerId ? (int) $customerId : null,
                'status' => 'completed',
                'summary_json' => $summary,
                'requested_at' => now(),
                'completed_at' => now(),
            ]);

            $this->audit->record(
                action: 'contact_data_deleted',
                actor: $actor,
                businessId: $businessId ?? ($bizIds[0] ?? null),
                targetType: 'contact',
                targetId: $conversationId,
                from: $extId !== '' ? 'external_user:'.substr($extId, -4) : null,
                to: $confirmationCode,
                meta: $summary,
            );
        }

        return [
            'confirmation_code' => $confirmationCode,
            'status' => 'completed',
            'summary' => $summary,
            'record' => $record,
        ];
    }
}
