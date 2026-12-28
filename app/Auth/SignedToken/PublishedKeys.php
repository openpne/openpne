<?php

declare(strict_types=1);

namespace App\Auth\SignedToken;

use App\Outbound\OutboundException;
use App\Outbound\SafeHttpFetcher;
use App\Support\ReadOnlySite;
use Firebase\JWT\JWK;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

/** The public keys of whoever signs a token, kept in the cache since an access proxy's is verified on every request. */
final class PublishedKeys
{
    private const int FRESH_SECONDS = 3600;

    /** While they cannot be read, the ones held go on being used this long. */
    private const int KEPT_SECONDS = 86400;

    /** Between two readings, whatever key a request names: anyone can name one. */
    private const int PAUSE_SECONDS = 10;

    /** After this long a reading that never ended (its process was stopped) is not waited for. */
    private const int READING_SECONDS = 15;

    private const int WAIT_MILLISECONDS = 100;

    private const int WAITS = 30;

    private const string READING = 'reading';

    private const string READ = 'read';

    private const string FAILED = 'failed';

    private const int MAX_BYTES = 262144;

    /** Signatures only the holder of a private key can make. */
    private const array ALGORITHMS = ['RSA' => ['RS256', 'RS384', 'RS512'], 'EC' => ['ES256', 'ES384']];

    /** The id asked for by a token that names none, and that of a key without one. */
    public const string ONLY = '';

    /** @param  string  $url  one whoever runs the server chose, or that the provider they chose names */
    public function __construct(private readonly SafeHttpFetcher $fetcher, private readonly string $url) {}

    public static function at(string $url): self
    {
        return new self(app(SafeHttpFetcher::class)->toOperatorAddress(), $url);
    }

    /**
     * Null for a key that is not among them.
     *
     * @throws KeysUnread
     */
    public function find(string $id): ?Key
    {
        $held = $this->held();
        $found = $held['keys'][$id] ?? null;

        if ($found === null || $held['at'] < now()->getTimestamp() - self::FRESH_SECONDS) {
            // A page view goes on where the cache cannot be written.
            if (ReadOnlySite::skip(fn () => Cache::add($this->slot('asked'), self::READING, self::READING_SECONDS), false)) {
                $found = $this->readFor($id, $found);
            } elseif ($found === null) {
                $found = $this->readByAnother($id);
            }
        }

        return $found === null ? null : JWK::parseKey($found);
    }

    /**
     * @param  array<string, string>|null  $held
     * @return array<string, string>|null
     */
    private function readFor(string $id, ?array $held): ?array
    {
        $outcome = self::FAILED;
        try {
            $held = $this->read()[$id] ?? null;
            $outcome = self::READ;
        } catch (Throwable $e) {
            Log::warning('The keys that sign-in tokens are verified with could not be read.', ['url' => $this->url, 'reason' => $e->getMessage()]);
        } finally {
            ReadOnlySite::skip(fn () => Cache::put($this->slot('asked'), $outcome, self::PAUSE_SECONDS));
        }

        return $held === null && $outcome === self::FAILED ? throw new KeysUnread : $held;
    }

    /**
     * What the reading under way in another request brings: after a change of keys, all that an open page sends at once meets it.
     *
     * @return array<string, string>|null
     */
    private function readByAnother(string $id): ?array
    {
        for ($waits = 0; $waits < self::WAITS; $waits++) {
            // Ahead of the keys, which are put before it.
            $outcome = Cache::get($this->slot('asked'));
            $found = $this->held()['keys'][$id] ?? null;
            if ($found !== null || $outcome === self::READ) {
                return $found;
            }
            if ($outcome !== self::READING) {
                break;
            }
            Sleep::for(self::WAIT_MILLISECONDS)->milliseconds();
        }

        throw new KeysUnread;
    }

    /**
     * @return array<string, array<string, string>> by key id
     *
     * @throws OutboundException
     */
    public function read(): array
    {
        $answer = $this->fetcher->get($this->url, self::MAX_BYTES);
        $set = $answer->status === 200 && ! $answer->truncated ? json_decode($answer->body, true) : null;

        $keys = [];
        foreach (is_array($set) && is_array($set['keys'] ?? null) ? $set['keys'] : [] as $key) {
            $type = is_array($key) && is_string($key['kty'] ?? null) ? $key['kty'] : '';
            $algorithm = $key['alg'] ?? match (is_array($key) ? $key['crv'] ?? $type : '') {
                'RSA' => 'RS256',
                'P-256' => 'ES256',
                'P-384' => 'ES384',
                default => null,
            };
            $id = $key['kid'] ?? self::ONLY;
            if (is_string($id) && in_array($algorithm, self::ALGORITHMS[$type] ?? [], true) && ($key['use'] ?? 'sig') === 'sig') {
                $keys[$id] = array_filter(['alg' => $algorithm] + $key, is_string(...));
            }
        }
        // A signer with one key need not say which it used; one with several has to.
        $only = count($keys) === 1 ? reset($keys) : null;
        unset($keys[self::ONLY]);
        if ($only !== null) {
            $keys[self::ONLY] = $only;
        }
        if ($keys === []) {
            throw OutboundException::failed('No signing key in the answer, status '.$answer->status.'.');
        }

        ReadOnlySite::skip(fn () => Cache::put($this->slot('keys'), ['at' => now()->getTimestamp(), 'keys' => $keys], self::KEPT_SECONDS));

        return $keys;
    }

    /** @return array{at: int, keys: array<string, array<string, string>>} */
    private function held(): array
    {
        $held = Cache::get($this->slot('keys'));

        return is_array($held) && is_int($held['at'] ?? null) && is_array($held['keys'] ?? null) ? $held : ['at' => 0, 'keys' => []];
    }

    /** By address, so that changing the setting leaves no key of the former signer in use. */
    private function slot(string $name): string
    {
        return 'signing-keys.'.$name.'.'.hash('sha256', $this->url);
    }
}
