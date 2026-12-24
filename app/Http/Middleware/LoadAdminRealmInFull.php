<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Admin\AdminApp;
use App\Support\AdminRealm;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Global, so it answers ahead of every gate on either stack, whoever sends the visit: an Inertia visit
 * from the member app, as the Modern login and registration make to url.intended, can swap in neither a
 * panel page nor a refusal, and one from the admin app cannot swap in what lies outside it.
 */
final class LoadAdminRealmInFull
{
    /** Sent with every visit of resources/js/admin.tsx. */
    public const ADMIN_APP = 'X-Admin-App';

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasHeader('X-Inertia') || ! AdminRealm::matches($request)) {
            return $next($request);
        }

        // The admin app says so itself: the member app runs under the same header and has none of these pages.
        if (! $request->hasHeader(self::ADMIN_APP) || ! AdminApp::serves(url($request->path()))) {
            return self::inFull($request->fullUrl());
        }

        // The admin app has none of the pages outside it: the login, the panel's entry, a Filament screen.
        $response = $next($request);

        $target = (string) $response->headers->get('Location');
        if (! $response->isRedirect() || AdminApp::serves($target)) {
            return $response;
        }

        $full = self::inFull($target);
        foreach ($response->headers->getCookies() as $cookie) {
            $full->headers->setCookie($cookie); // a session signed out on the way has a new one
        }

        return $full;
    }

    private static function inFull(string $url): Response
    {
        $response = Inertia::location($url);
        $response->headers->set('Vary', 'X-Inertia');

        return $response;
    }
}
