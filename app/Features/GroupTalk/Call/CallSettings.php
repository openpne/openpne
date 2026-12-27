<?php

declare(strict_types=1);

namespace App\Features\GroupTalk\Call;

use Illuminate\Support\Str;

/** What the operator has set up for calls, in .env alone (docs/internals/talk-calls.md, "Setting it up"). */
final class CallSettings
{
    /** Longer than a call lasts: a relay refuses a name whose time is over, also in the middle of one. */
    private const RELAY_SECONDS = 43_200;

    public static function enabled(): bool
    {
        return (bool) config('openpne.calls.enabled');
    }

    /**
     * What RTCPeerConnection takes as `iceServers`. The relay's password is worked out from the shared secret, so
     * that one relay serves any number of sites and keeps no accounts.
     *
     * @return list<array{urls: list<string>, username?: string, credential?: string}>
     */
    public static function servers(): array
    {
        $servers = [];
        if (($stun = self::addresses('stun')) !== []) {
            $servers[] = ['urls' => $stun];
        }
        $secret = (string) config('openpne.calls.turn_secret');
        if ($secret !== '' && ($turn = self::addresses('turn')) !== []) {
            $name = (string) (time() + self::RELAY_SECONDS);
            $servers[] = ['urls' => $turn, 'username' => $name, 'credential' => base64_encode(hash_hmac('sha1', $name, $secret, true))];
        }

        return $servers;
    }

    /** @return list<string> */
    private static function addresses(string $key): array
    {
        return array_values(array_filter(array_map(Str::trim(...), explode(',', (string) config("openpne.calls.{$key}")))));
    }
}
