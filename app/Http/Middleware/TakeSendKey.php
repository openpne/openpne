<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\SentOnce;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Puts the key a page sent a form with where {@see SentOnce} looks for it, out of what an action might store. */
class TakeSendKey
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethodSafe()) {
            $request->attributes->set(SentOnce::FIELD, $request->headers->get(SentOnce::HEADER) ?? $request->input(SentOnce::FIELD));
            $request->request->remove(SentOnce::FIELD);
        }

        return $next($request);
    }
}
