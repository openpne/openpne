<?php

declare(strict_types=1);

namespace App\Auth\SignedToken;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use ReflectionClass;
use SensitiveParameter;
use stdClass;
use Throwable;

/** Reads a signed token (a JWT), and answers what it says only once all of it holds. */
final class SignedToken
{
    private const int MAX_LENGTH = 16384;

    private const int CLOCK_SKEW_SECONDS = 60;

    /**
     * @param  string|null  $secret  one shared with the signer, which it may sign with (HS256) in place of a key of its own
     * @return stdClass|string the claims, or why they do not hold
     *
     * @throws KeysUnread
     */
    public static function claims(#[SensitiveParameter] string $token, PublishedKeys $keys, string $issuer, string $audience, #[SensitiveParameter] ?string $secret = null): stdClass|string
    {
        if (strlen($token) > self::MAX_LENGTH) {
            return 'too_long';
        }

        $header = json_decode((string) base64_decode(strtr(explode('.', $token)[0], '-_', '+/')), true);
        $header = is_array($header) ? $header : [];

        $leeway = JWT::$leeway;
        try {
            $key = match (true) {
                $secret !== null && ($header['alg'] ?? null) === 'HS256' => new Key($secret, 'HS256'),
                is_string($header['kid'] ?? null) => $keys->find($header['kid']),
                default => null,
            };
            if ($key === null) {
                return 'unknown_key';
            }
            JWT::$leeway = self::CLOCK_SKEW_SECONDS;
            $claims = JWT::decode($token, $key);
        } catch (KeysUnread $e) {
            throw $e;
        } catch (Throwable $e) {
            return (new ReflectionClass($e))->getShortName();
        } finally {
            JWT::$leeway = $leeway;
        }

        return match (true) {
            // The library checks `exp` only where there is one.
            ! is_numeric($claims->exp ?? null) => 'no_expiry',
            ! is_string($claims->iss ?? null) || rtrim($claims->iss, '/') !== rtrim($issuer, '/') => 'issuer',
            ! in_array($audience, (array) ($claims->aud ?? []), true) => 'audience',
            default => $claims,
        };
    }
}
