<?php

namespace App\Http\Middleware;

use App\Services\Pbx\PbxSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Machine-facing guard for api/pbx/*. The VPS bridge proves itself with the
 * shared secret in the X-Pbx-Secret header (the same header the app sends
 * to the bridge). FAIL CLOSED, the courier-webhook precedent: while no
 * secret is configured, every pbx endpoint answers 401 to everyone.
 */
class VerifyPbxSecret
{
    public function __construct(private readonly PbxSettings $pbx)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $expected = $this->pbx->bridgeSecret();
        $given = (string) $request->header('X-Pbx-Secret', '');

        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return response()->json([
                'ok' => false,
                'reason' => 'unauthorized',
                'message' => 'Invalid or missing bridge secret.',
            ], 401);
        }

        return $next($request);
    }
}
