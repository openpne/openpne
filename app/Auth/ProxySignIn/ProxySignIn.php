<?php

declare(strict_types=1);

namespace App\Auth\ProxySignIn;

use App\Auth\External\ExternalSignInOnly;
use App\Support\SiteMail;
use Illuminate\Http\Request;

/** Signing in by what an access proxy in front of the site vouches for (docs/internals/security.md, "Signing in through an access proxy"). */
final class ProxySignIn
{
    /** On a request whose person has no account to sign in to, for the login page to say so. */
    public const string REFUSED = 'openpne.proxy_sign_in.refused';

    /** On a request whose header could not be judged, as the proxy's keys could not be read. */
    public const string UNSURE = 'openpne.proxy_sign_in.unsure';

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

    public static function keysUrl(): string
    {
        // Cloudflare Access's place for them.
        return self::setting('keys_url') ?: rtrim(self::setting('issuer'), '/').'/cdn-cgi/access/certs';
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

    /** For an identity check, which is where a member the proxy signs in finds that they forgot it: they never see the login page. */
    public static function passwordRecoveryUrl(Request $request): ?string
    {
        return match (true) {
            self::address($request) === null || ExternalSignInOnly::inForce() => null,
            SiteMail::enabled() => route('password.request'),
            default => route('password_help'),
        };
    }

    /** Where a sign-out goes on to: with the proxy still signed in, the next page would sign the member in again. */
    public static function logoutUrl(Request $request): ?string
    {
        $url = self::setting('logout_url');

        return $url !== '' && self::address($request) !== null ? $url : null;
    }
}
