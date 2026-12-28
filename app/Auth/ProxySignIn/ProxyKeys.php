<?php

declare(strict_types=1);

namespace App\Auth\ProxySignIn;

use App\Outbound\OutboundException;
use App\Outbound\SafeHttpFetcher;
use Firebase\JWT\JWK;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/** The proxy's public keys, kept in the cache since every request is verified. */
final class ProxyKeys
{
    private const int FRESH_SECONDS = 3600;

    /** While the proxy's keys cannot be read, the ones held go on being used this long. */
    private const int KEPT_SECONDS = 86400;

    /** Between two readings, whatever key a request names: anyone can name one. */
    private const int PAUSE_SECONDS = 60;

    private const int MAX_BYTES = 262144;

    /** Signatures only the holder of a private key can make. */
    private const array ALGORITHMS = ['RSA' => ['RS256', 'RS384', 'RS512'], 'EC' => ['ES256', 'ES384']];

    public function __construct(private readonly SafeHttpFetcher $fetcher) {}

    public function find(string $id): ?Key
    {
        $held = $this->held();
        $found = $held['keys'][$id] ?? null;

        if (($found === null || $held['at'] < now()->getTimestamp() - self::FRESH_SECONDS)
            && Cache::add($this->slot('asked'), true, self::PAUSE_SECONDS)) {
            try {
                $found = $this->read()[$id] ?? null;
            } catch (Throwable $e) {
                Log::warning('The keys of the access proxy could not be read.', ['reason' => $e->getMessage()]);
            }
        }

        return $found === null ? null : JWK::parseKey($found);
    }

    /**
     * @return array<string, array<string, string>> by key id
     *
     * @throws OutboundException
     */
    public function read(): array
    {
        $answer = $this->fetcher->get(self::url(), self::MAX_BYTES);
        $set = $answer->status === 200 && ! $answer->truncated ? json_decode($answer->body, true) : null;

        $keys = [];
        foreach (is_array($set) && is_array($set['keys'] ?? null) ? $set['keys'] : [] as $key) {
            $type = is_array($key) && is_string($key['kty'] ?? null) ? $key['kty'] : '';
            $algorithm = $key['alg'] ?? ['RSA' => 'RS256', 'EC' => 'ES256'][$type] ?? null;
            if (is_string($key['kid'] ?? null) && in_array($algorithm, self::ALGORITHMS[$type] ?? [], true) && ($key['use'] ?? 'sig') === 'sig') {
                $keys[$key['kid']] = array_filter(['alg' => $algorithm] + $key, is_string(...));
            }
        }
        if ($keys === []) {
            throw OutboundException::failed('No signing key in the answer, status '.$answer->status.'.');
        }

        Cache::put($this->slot('keys'), ['at' => now()->getTimestamp(), 'keys' => $keys], self::KEPT_SECONDS);

        return $keys;
    }

    public static function url(): string
    {
        // Cloudflare Access's place for them.
        return ProxySignIn::setting('keys_url') ?: rtrim(ProxySignIn::setting('issuer'), '/').'/cdn-cgi/access/certs';
    }

    /** @return array{at: int, keys: array<string, array<string, string>>} */
    private function held(): array
    {
        $held = Cache::get($this->slot('keys'));

        return is_array($held) && is_int($held['at'] ?? null) && is_array($held['keys'] ?? null) ? $held : ['at' => 0, 'keys' => []];
    }

    /** By address, so that changing the setting leaves no key of the former proxy in use. */
    private function slot(string $name): string
    {
        return 'proxy-sign-in.'.$name.'.'.hash('sha256', self::url());
    }
}
