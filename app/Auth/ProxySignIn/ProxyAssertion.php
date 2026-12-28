<?php

declare(strict_types=1);

namespace App\Auth\ProxySignIn;

use App\Support\SecurityLog;
use Firebase\JWT\JWT;
use Illuminate\Http\Request;
use ReflectionClass;
use stdClass;
use Throwable;

/** Reads the signed header. A header with the bare address, which some proxies send too, is never read: anyone can write one. */
final class ProxyAssertion
{
    private const int MAX_LENGTH = 16384;

    private const int CLOCK_SKEW_SECONDS = 60;

    public function __construct(private readonly ProxyKeys $keys) {}

    /** Lowercased, or null where the header is absent, does not hold, or names no person (a proxy's service token). */
    public function address(Request $request): ?string
    {
        $token = (string) $request->headers->get(ProxySignIn::setting('header'));
        if ($token === '') {
            return null;
        }

        try {
            $claims = $this->claims($token);
        } catch (ProxyKeysUnread) {
            $request->attributes->set(ProxySignIn::UNSURE, true);

            return null;
        }
        if (! $claims instanceof stdClass) {
            SecurityLog::refusal('proxy_sign_in.refused', ['reason' => $claims]);

            return null;
        }

        $email = $claims->email ?? null;

        return is_string($email) && str_contains($email, '@') && ($claims->email_verified ?? true) === true
            // Not Str::lower(), which turns some letters that are not ASCII into ones that are.
            ? strtolower(trim($email))
            : null;
    }

    /**
     * @return stdClass|string the claims, or why they do not hold
     *
     * @throws ProxyKeysUnread
     */
    private function claims(string $token): stdClass|string
    {
        if (strlen($token) > self::MAX_LENGTH) {
            return 'too_long';
        }

        $header = json_decode((string) base64_decode(strtr(explode('.', $token)[0], '-_', '+/')), true);
        $key = is_array($header) && is_string($header['kid'] ?? null) ? $this->keys->find($header['kid']) : null;
        if ($key === null) {
            return 'unknown_key';
        }

        $leeway = JWT::$leeway;
        try {
            JWT::$leeway = self::CLOCK_SKEW_SECONDS;
            $claims = JWT::decode($token, $key);
        } catch (Throwable $e) {
            return (new ReflectionClass($e))->getShortName();
        } finally {
            JWT::$leeway = $leeway;
        }

        return match (true) {
            // The library checks `exp` only where there is one.
            ! is_numeric($claims->exp ?? null) => 'no_expiry',
            ! is_string($claims->iss ?? null) || rtrim($claims->iss, '/') !== rtrim(ProxySignIn::setting('issuer'), '/') => 'issuer',
            ! in_array(ProxySignIn::setting('audience'), (array) ($claims->aud ?? []), true) => 'audience',
            default => $claims,
        };
    }
}
