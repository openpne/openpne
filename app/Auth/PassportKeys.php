<?php

declare(strict_types=1);

namespace App\Auth;

use Laravel\Passport\Passport;

/**
 * Both halves of the signing pair, from config or from Passport's key path; one half alone counts
 * as absent. Routes and the guard consult this at boot, so a site opens OAuth by adding the keys
 * (docs/internals/mcp.md, "Signing in from a client").
 */
final class PassportKeys
{
    public static function present(): bool
    {
        if (config('passport.private_key') && config('passport.public_key')) {
            return true;
        }

        foreach (self::files() as $path) {
            // An empty one is what a full disk left of it.
            if (! is_readable($path) || (int) @filesize($path) === 0) {
                return false;
            }
        }

        return true;
    }

    /** Whether files are there that present() does not take: half a pair, an empty one, or another account's. */
    public static function unusable(): bool
    {
        return ! self::present() && array_filter(self::files(), file_exists(...)) !== [];
    }

    /** @return list<string> */
    private static function files(): array
    {
        return [Passport::keyPath('oauth-private.key'), Passport::keyPath('oauth-public.key')];
    }
}
