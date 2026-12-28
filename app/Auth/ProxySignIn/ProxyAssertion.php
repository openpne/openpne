<?php

declare(strict_types=1);

namespace App\Auth\ProxySignIn;

use App\Auth\SignedToken\KeysUnread;
use App\Auth\SignedToken\PublishedKeys;
use App\Auth\SignedToken\SignedToken;
use App\Support\SecurityLog;
use Illuminate\Http\Request;
use stdClass;

/** Reads the signed header. A header with the bare address, which some proxies send too, is never read: anyone can write one. */
final class ProxyAssertion
{
    /** Lowercased, or null where the header is absent, does not hold, or names no person (a proxy's service token). */
    public function address(Request $request): ?string
    {
        $token = (string) $request->headers->get(ProxySignIn::setting('header'));
        if ($token === '') {
            return null;
        }

        try {
            $claims = SignedToken::claims($token, PublishedKeys::at(ProxySignIn::keysUrl()), ProxySignIn::setting('issuer'), ProxySignIn::setting('audience'));
        } catch (KeysUnread) {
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
}
