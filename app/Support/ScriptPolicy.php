<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * A page of the React shells runs only the scripts its response printed itself, marked with a nonce no other response
 * has, and what those load; HTML that found its way into the page runs nothing. The shell opens the policy, so a page of
 * another layout has none (docs/internals/security.md, "Scripts of a page").
 */
final class ScriptPolicy
{
    private const string ATTRIBUTE = 'openpne.script_nonce';

    /** At the top of a root view, before anything asks for attribute(). */
    public static function open(): void
    {
        if (! request()->attributes->has(self::ATTRIBUTE)) {
            request()->attributes->set(self::ATTRIBUTE, Vite::useCspNonce());
        }
    }

    /** The nonce="…" for a script tag of this page, empty where the page has no policy. */
    public static function attribute(): string
    {
        $nonce = request()->attributes->get(self::ATTRIBUTE);

        return $nonce === null ? '' : 'nonce="'.$nonce.'"';
    }

    /** @return ?string null too for the page that took the place of one that opened the policy, as an error page does */
    public static function directives(Response $response): ?string
    {
        $nonce = request()->attributes->get(self::ATTRIBUTE);

        // The answer to a HEAD request has lost its body by now, and names what the page would.
        $isOfThisPage = $nonce !== null
            && (request()->isMethod('HEAD') || str_contains((string) $response->getContent(), 'nonce="'.$nonce.'"'));

        return $isOfThisPage ? "script-src 'nonce-{$nonce}' 'strict-dynamic'; object-src 'none'" : null;
    }
}
