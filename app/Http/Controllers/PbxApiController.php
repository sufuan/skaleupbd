<?php

namespace App\Http\Controllers;

use App\Services\Pbx\CallService;
use App\Services\Pbx\PbxRefused;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The app side of the bridge contract. The VPS bridge calls exactly these
 * three endpoints (all behind the pbx.secret middleware):
 *  - events:    what happened on the line (ringing/answered/ended/dtmf/...)
 *  - authorize: may this browser-originated call go out, and for how long
 *  - incoming:  who is this caller, and which shop's seat should ring
 * Business refusals come back as {ok:false, reason, message} with the
 * refusal's own HTTP status; allow/deny and match decisions are 200s.
 */
class PbxApiController extends Controller
{
    public function __construct(private readonly CallService $calls)
    {
    }

    public function events(Request $request): JsonResponse
    {
        try {
            return response()->json($this->calls->handleEvent($request->all()));
        } catch (PbxRefused $e) {
            return $this->refused($e);
        }
    }

    public function authorize(Request $request): JsonResponse
    {
        return response()->json($this->calls->authorizeOutbound($request->all()));
    }

    public function incoming(Request $request): JsonResponse
    {
        try {
            return response()->json($this->calls->lookupIncoming(
                (string) $request->input('asterisk_id', ''),
                $request->input('phone'), $request->input('did'),
            ));
        } catch (PbxRefused $e) {
            return $this->refused($e);
        }
    }

    private function refused(PbxRefused $e): JsonResponse
    {
        return response()->json([
            'ok' => false,
            'reason' => $e->reason,
            'message' => $e->getMessage(),
        ], $e->status);
    }
}
