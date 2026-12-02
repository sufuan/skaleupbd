<?php

namespace App\Services\Pbx;

/**
 * Signed call authorisations the VPS bridge can verify ON ITS OWN.
 *
 * Why this exists (2026-12-02): the bridge used to ask the app
 * "may this call go out?" over HTTPS in the middle of every call.
 * The shared host's firewall intermittently resets connections from
 * the VPS address, so calls died one second in with "no answer"
 * even though every part of the system was healthy. Now the app
 * signs its approval into the token at call-start time (after the
 * balance hold and seat checks have already passed), and the bridge
 * verifies the HMAC with the shared secret locally - no live call
 * to the app is needed for a call to proceed. Events flow back
 * through the bridge outbox and the app's per-minute pull instead.
 *
 * Format: base64url(json claims) . '.' . base64url(hmac-sha256).
 * The bridge implements the same check in Python; the two sides
 * are pinned to each other by the cross-check in the test suite.
 */
class PbxToken
{
    public function __construct(private readonly PbxSettings $s)
    {
    }

    /** @param array<string,mixed> $claims */
    public function issue(array $claims, int $ttlSec = 300): string
    {
        $claims['exp'] = time() + $ttlSec;
        $json = (string) json_encode($claims);
        $sig = hash_hmac('sha256', $json, $this->s->bridgeSecret(), true);

        return self::b64($json).'.'.self::b64($sig);
    }

    /** @return array<string,mixed>|null the claims, or null when the token is not ours / expired */
    public function verify(string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2) {
            return null;
        }
        $json = self::unb64($parts[0]);
        $sig = self::unb64($parts[1]);
        if ($json === null || $sig === null) {
            return null;
        }
        $want = hash_hmac('sha256', $json, $this->s->bridgeSecret(), true);
        if (! hash_equals($want, $sig)) {
            return null;
        }
        $claims = json_decode($json, true);
        if (! is_array($claims) || (int) ($claims['exp'] ?? 0) < time()) {
            return null;
        }

        return $claims;
    }

    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function unb64(string $enc): ?string
    {
        $pad = strlen($enc) % 4;
        if ($pad) {
            $enc .= str_repeat('=', 4 - $pad);
        }
        $out = base64_decode(strtr($enc, '-_', '+/'), true);

        return $out === false ? null : $out;
    }
}
