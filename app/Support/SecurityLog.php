<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Stringable;
use Throwable;

/**
 * An event carries the actor and guard where one is resolved, an email address or attempted
 * identifier only for a named few events, and never a password, token, session id, recovery code
 * or raw credentials array (docs/internals/logging.md, "PII / injection contract").
 */
final class SecurityLog
{
    private const MAX_LENGTH = 256;

    /** Never throws: what a line tells of has already happened, and a failure here would cost the caller the steps that follow. */
    public static function event(string $event, array $context = []): void
    {
        try {
            self::write($event, $context);
        } catch (Throwable $e) {
            // The application's log is most often in the same folder, so the report may fail as well.
            rescue(static fn () => report($e), report: false);
        }
    }

    /** The lines a minute one address gets for one kind of refusal; the last of them says that more are left out. */
    private const REFUSALS_A_MINUTE = 30;

    /** What a visitor was refused. Never throws either, and reports nothing: anyone can be refused, and would fill the application's log. */
    public static function refusal(string $event, array $context = []): void
    {
        $key = 'refusal-log|'.$event.'|'.ThrottleAddress::of(app('request'));
        $count = (int) rescue(static fn () => RateLimiter::hit($key), 0, report: false);
        if ($count <= self::REFUSALS_A_MINUTE) {
            rescue(static fn () => self::write($event, $context + ($count === self::REFUSALS_A_MINUTE ? ['more_left_out' => true] : [])), report: false);
        }
    }

    /** @param array<string, mixed> $context */
    private static function write(string $event, array $context): void
    {
        // Caller-set keys win; the request fields fill only what is absent.
        Log::channel('security')->info($event, self::sanitize($context + self::requestContext()));
    }

    /** @param array<string, mixed> $context */
    private static function sanitize(array $context): array
    {
        $clean = [];

        foreach ($context as $key => $value) {
            $string = self::stringify($value);
            if ($string === null) {
                continue;
            }

            // By bytes, so malformed UTF-8 is read too; \xC2 leads the C1 controls.
            $string = (string) preg_replace('/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]/', ' ', $string);
            $clean[$key] = mb_substr($string, 0, self::MAX_LENGTH);
        }

        return $clean;
    }

    private static function stringify(mixed $value): ?string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            $value instanceof Stringable => (string) $value,
            default => null,
        };
    }

    /**
     * The client's ip / user_agent for HTTP requests. A console command binds a CLI-derived stub
     * request (argv in its server bag) with a bogus 127.0.0.1 / "Symfony" client, so it must not
     * stamp network fields — both conditions guard that, and neither the file nor its truncation
     * is applied here (sanitize() handles the merged result).
     *
     * @return array<string, string|null>
     */
    private static function requestContext(): array
    {
        if (! app()->bound('request')) {
            return [];
        }

        $request = app('request');

        if (app()->runningInConsole() && $request->server->has('argv')) {
            return [];
        }

        return ['ip' => $request->ip(), 'user_agent' => $request->userAgent()];
    }
}
