<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers 404 to a number in the address that is past what an integer holds. `whereNumber` lets any run of
 * digits through, and an action that takes the number as an `int` then fails with a TypeError. Only a
 * parameter held to digits is looked at: a tag or a token may be a long number.
 */
class RefuseOversizedIds
{
    private const DIGITS = '[0-9]+';

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();

        foreach ($route?->originalParameters() ?? [] as $name => $value) {
            // Added rather than cast, as a cast stops at the largest integer: past it the sum is a float.
            abort_if(($route->wheres[$name] ?? null) === self::DIGITS && is_string($value) && ctype_digit($value) && ! is_int($value + 0), 404);
        }

        return $next($request);
    }
}
