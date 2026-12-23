<?php

namespace App\Services\Zernio;

use App\Models\ChannelConnection;
use App\Models\Comment;
use App\Services\Ai\SchemaGuard;
use App\Services\ZernioService;

/**
 * Step 6: Seller-only TikTok comment moderation actions via Zernio v1 Comments API.
 *
 * Strictly SELLER-TRIGGERED ONLY (never invoked by AI):
 *   - reply, hide, unhide, delete, pin, unpin, like
 * Every call requires an active TikTok ChannelConnection belonging to the seller's business,
 * attaches Idempotency-Key, and maps errors into plain Bangla without ever mentioning "Zernio".
 */
class TikTokCommentModerationService
{
    public function __construct(private readonly ZernioClient $client) {}

    /**
     * @return array{ok: bool, error?: string, reason_code?: string}
     */
    public function moderate(int $businessId, Comment $comment, string $action, ?string $replyText = null): array
    {
        if ((int) $comment->business_id !== $businessId || strtolower((string) $comment->channel) !== 'tiktok') {
            return ['ok' => false, 'reason_code' => 'not_found', 'error' => 'TikTok কমেন্টটি পাওয়া যায়নি।'];
        }

        $conn = $this->resolveTikTokConnection($businessId, $comment->channel_connection_id);
        if (! $conn) {
            return ['ok' => false, 'reason_code' => 'not_connected', 'error' => 'এই দোকানে কোনো সক্রিয় TikTok অ্যাকাউন্ট যুক্ত নেই।'];
        }

        $accountId = (string) $conn->external_id;
        $postId = trim((string) $comment->post_ref);
        $commentId = trim((string) $comment->external_id);
        if ($postId === '' || $commentId === '') {
            return ['ok' => false, 'reason_code' => 'missing_ids', 'error' => 'কমেন্টটির পোস্ট বা কমেন্ট আইডি অসম্পূর্ণ।'];
        }

        $basePath = '/inbox/comments/'.rawurlencode($postId).'/'.rawurlencode($commentId);
        $idempKey = 'tt-cmt-'.$action.'-'.$comment->id.'-'.substr(sha1((string) ($replyText ?? '')), 0, 10);

        $res = match ($action) {
            'reply' => $this->client->post($basePath.'/reply', [
                'accountId' => $accountId,
                'message' => trim((string) $replyText),
            ], $idempKey, false),
            'hide' => $this->client->post($basePath.'/hide', ['accountId' => $accountId], $idempKey, false),
            'unhide' => $this->client->post($basePath.'/unhide', ['accountId' => $accountId], $idempKey, false),
            'pin' => $this->client->post($basePath.'/pin', ['accountId' => $accountId], $idempKey, false),
            'unpin' => $this->client->post($basePath.'/unpin', ['accountId' => $accountId], $idempKey, false),
            'like' => $this->client->post($basePath.'/like', ['accountId' => $accountId], $idempKey, false),
            'delete' => $this->client->delete($basePath, ['accountId' => $accountId], $idempKey, false),
            default => ['ok' => false, 'status' => 422, 'error_code' => 'invalid_action', 'error' => 'Invalid action'],
        };

        if (! $res['ok']) {
            $mapped = TikTokErrorMapper::map(
                (string) ($res['error_code'] ?? ''),
                (int) ($res['status'] ?? 0),
                (string) ($res['error'] ?? '')
            );

            return [
                'ok' => false,
                'reason_code' => $mapped['reason_code'],
                'error' => $mapped['seller_message_bn'],
            ];
        }

        // Update local comment row cleanly
        if ($action === 'hide') {
            $comment->hidden_by_ai = true;
            $comment->save();
        } elseif ($action === 'unhide') {
            $comment->hidden_by_ai = false;
            $comment->save();
        } elseif ($action === 'like') {
            $comment->liked = true;
            $comment->save();
        } elseif ($action === 'pin' && SchemaGuard::hasColumn('comments', 'pinned')) {
            $comment->pinned = true;
            $comment->save();
        } elseif ($action === 'unpin' && SchemaGuard::hasColumn('comments', 'pinned')) {
            $comment->pinned = false;
            $comment->save();
        } elseif ($action === 'delete') {
            $comment->status = 'deleted';
            if (SchemaGuard::hasColumn('comments', 'deleted_externally_at')) {
                $comment->deleted_externally_at = now();
            }
            $comment->save();
        }

        return ['ok' => true];
    }

    private function resolveTikTokConnection(int $businessId, ?int $connectionId): ?ChannelConnection
    {
        if ($connectionId) {
            $c = ChannelConnection::where('id', $connectionId)
                ->where('business_id', $businessId)
                ->where('channel', ZernioService::CHANNEL)
                ->where('status', '!=', 'disconnected')
                ->first();
            if ($c) {
                return $c;
            }
        }

        return ChannelConnection::where('business_id', $businessId)
            ->where('channel', ZernioService::CHANNEL)
            ->where('status', '!=', 'disconnected')
            ->get()
            ->first(fn (ChannelConnection $c) => strtolower((string) (($c->meta ?? [])['platform'] ?? '')) === 'tiktok');
    }
}
