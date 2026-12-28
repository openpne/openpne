<?php

declare(strict_types=1);

namespace App\Auth\ProxySignIn;

use App\Auth\LoginAddress;
use App\Models\Member;
use Illuminate\Http\Request;

/** Signing in by what an access proxy in front of the site vouches for (docs/internals/security.md, "Signing in through an access proxy"). */
final class ProxySignIn
{
    /** On a request whose person has no account to sign in to, for the login page to say so. */
    public const string REFUSED = 'openpne.proxy_sign_in.refused';

    public const string UNKNOWN = 'unknown';

    public const string STOPPED = 'stopped';

    /** Neither works alone: without an audience, a token the same proxy made for another site would be taken here. */
    public static function enabled(): bool
    {
        return self::setting('issuer') !== '' && self::setting('audience') !== '';
    }

    public static function setting(string $name): string
    {
        return trim((string) config('openpne.proxy_sign_in.'.$name));
    }

    /** The address the proxy vouches for on this request, verified once. */
    public static function address(Request $request): ?string
    {
        if (! self::enabled()) {
            return null;
        }

        $key = self::class.'.address';
        if (! $request->attributes->has($key)) {
            $request->attributes->set($key, app(ProxyAssertion::class)->address($request));
        }

        return $request->attributes->get($key);
    }

    public static function memberOf(string $address): ?Member
    {
        return LoginAddress::member(Member::query(), $address);
    }

    /** What the login page says to someone the proxy let through and the site cannot sign in. */
    public static function refusalNotice(Request $request): ?string
    {
        return match ($request->attributes->get(self::REFUSED)) {
            self::UNKNOWN => __('No member has the address :email. If you are already a member, sign in here and change your address to it.', ['email' => (string) self::address($request)]),
            self::STOPPED => __('The member with the address :email cannot sign in now. Please ask the administrator.', ['email' => (string) self::address($request)]),
            default => null,
        };
    }

    /** Where a sign-out goes on to: with the proxy still signed in, the next page would sign the member in again. */
    public static function logoutUrl(Request $request): ?string
    {
        $url = self::setting('logout_url');

        return $url !== '' && self::address($request) !== null ? $url : null;
    }
}
