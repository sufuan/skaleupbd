<?php

namespace App\Http\Controllers;

use App\Models\ChannelConnection;
use App\Models\Conversation;
use App\Models\DataDeletionRequest;
use App\Services\Ai\AiAuditService;
use App\Services\Ai\ContactDataDeletionService;
use App\Services\Ai\MetaComplianceService;
use App\Services\Ai\SchemaGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Meta Platform Compliance Endpoints (Phase 5 Item 7):
 *   - POST /api/meta/data-deletion  (signed_request verified fail-closed -> {url, confirmation_code})
 *   - GET  /meta/data-deletion/{code} (public status lookup page, zero PII)
 *   - POST /api/meta/deauthorize    (signed_request verified fail-closed -> marks connections deauthorized)
 */
class MetaComplianceController extends Controller
{
    public function __construct(
        private readonly MetaComplianceService $compliance,
        private readonly ContactDataDeletionService $deletion,
        private readonly AiAuditService $audit,
    ) {}

    public function dataDeletion(Request $request): JsonResponse
    {
        $signed = (string) $request->input('signed_request', '');
        $verified = $this->compliance->verifySignedRequest($signed, 'data_deletion');
        if (! $verified['ok']) {
            return response()->json(['error' => $verified['error']], $verified['status']);
        }

        $res = $this->deletion->deleteForContact(
            externalUserId: (string) $verified['user_id'],
            businessId: null,
            conversationId: null,
            provider: 'meta',
            requestHash: (string) $verified['request_hash'],
            actor: null,
            dryRun: false,
        );

        $code = $res['confirmation_code'];

        return response()->json([
            'url' => url("/meta/data-deletion/{$code}"),
            'confirmation_code' => $code,
        ], 200);
    }

    public function deauthorize(Request $request): JsonResponse
    {
        $signed = (string) $request->input('signed_request', '');
        $verified = $this->compliance->verifySignedRequest($signed, 'deauthorize');
        if (! $verified['ok']) {
            return response()->json(['error' => $verified['error']], $verified['status']);
        }

        $userId = (string) $verified['user_id'];
        $affectedConnections = 0;

        if (SchemaGuard::hasTable('channel_connections')) {
            $conns = ChannelConnection::whereIn('channel', ['facebook', 'instagram', 'whatsapp', 'zernio'])
                ->where(function ($q) use ($userId) {
                    $q->where('external_id', $userId)
                        ->orWhere('meta_json', 'like', '%'.$userId.'%');
                })
                ->get();

            foreach ($conns as $conn) {
                $conn->status = 'disconnected';
                $conn->last_error = 'Deauthorized via Meta callback';
                if (SchemaGuard::hasColumn('channel_connections', 'disconnected_at')) {
                    $conn->disconnected_at = now();
                }
                $conn->save();
                $affectedConnections++;
            }
        }

        // Also pause automation on conversations for that user id so no further automated replies fire.
        $affectedConvs = Conversation::where('external_id', $userId)->update(['ai_paused' => true]);

        $this->audit->record(
            action: 'meta_deauthorized',
            actor: null,
            businessId: null,
            targetType: 'meta_user',
            targetId: null,
            from: 'authorized',
            to: 'deauthorized',
            meta: ['affected_connections' => $affectedConnections, 'affected_conversations' => $affectedConvs],
        );

        return response()->json(['ok' => true, 'status' => 'deauthorized'], 200);
    }

    /** Public status lookup page for a Meta Data Deletion confirmation code (zero PII). */
    public function status(string $code): Response
    {
        $cleanCode = preg_replace('/[^A-Za-z0-9\-_]/', '', $code) ?: '';
        $record = ($cleanCode !== '' && SchemaGuard::hasTable('data_deletion_requests'))
            ? DataDeletionRequest::where('confirmation_code', $cleanCode)->first()
            : null;

        if (! $record) {
            return response(
                '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Data Deletion Status - Scalenow Bd</title></head>'
                .'<body style="font-family:system-ui,sans-serif;max-width:640px;margin:48px auto;padding:0 20px;color:#241a2b;">'
                .'<h1>Data Deletion Request Not Found</h1>'
                .'<p>No data deletion request was found for confirmation code <code>'.e($cleanCode).'</code>.</p>'
                .'</body></html>',
                404,
                ['Content-Type' => 'text/html; charset=UTF-8']
            );
        }

        $summary = (array) ($record->summary_json ?? []);
        $statusLabel = e(ucfirst((string) $record->status));
        $completedAt = e($record->completed_at?->toIso8601String() ?? $record->requested_at?->toIso8601String() ?? '');
        $ordersRetained = (int) ($summary['orders_retained'] ?? 0);

        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<title>Data Deletion Status - Scalenow Bd</title></head>'
            .'<body style="font-family:system-ui,sans-serif;background:#faf8fb;color:#241a2b;margin:0;padding:36px 20px;">'
            .'<main style="max-width:680px;margin:0 auto;background:#fff;border:1px solid #e6ddea;border-radius:14px;padding:28px 32px;">'
            .'<h1 style="margin-top:0;color:#411550;">Scalenow Bd — Data Deletion Status</h1>'
            .'<p><strong>Confirmation Code:</strong> <code>'.e($record->confirmation_code).'</code></p>'
            .'<p><strong>Status:</strong> '.$statusLabel.'</p>'
            .'<p><strong>Completed At (UTC):</strong> '.$completedAt.'</p>'
            .'<p>Conversation messages, AI conversation summaries, AI context snapshots, contact-linked knowledge, and matching webhook payloads have been deleted or anonymised.</p>'
            .'<p><strong>Legal &amp; Accounting Notice:</strong> Order and financial invoice records ('.e((string) $ordersRetained).' linked record(s)) are retained only as required by applicable accounting, tax, and dispute-resolution obligations in Bangladesh.</p>'
            .'<p><a href="/privacy-policy" style="color:#411550;">View Privacy Policy</a></p>'
            .'</main></body></html>';

        return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }
}
