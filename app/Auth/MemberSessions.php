<?php

declare(strict_types=1);

namespace App\Auth;

use App\Auth\Reauth\ReauthGrants;
use App\Auth\Reauth\ReauthLogin;
use App\Models\Member;
use App\Session\MemberSessionLifetime;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** The stored sessions that are still a sign-in of one member (docs/internals/sessions.md, "The device list"). */
final class MemberSessions
{
    /** False on a driver whose sessions cannot be found by member. */
    public static function listable(): bool
    {
        return config('session.driver') === 'database';
    }

    /** @return list<MemberSession> the most recently used first */
    public static function of(Member $member): array
    {
        $sessions = [];
        foreach (self::rows($member) as [$session]) {
            // One sign-in can hold two rows for a moment, while a request moves it to a new id.
            $sessions[$session->key] ??= $session;
        }

        return array_values($sessions);
    }

    /** The key of the sign-in a session holds, which also names its push subscription. */
    public static function currentKey(Session $session): string
    {
        return ReauthLogin::key($session) ?? self::idKey($session->getId());
    }

    /** Deletes every row of the sign-in, which signs it out: a request it still has running updates a row, never re-creates one. */
    public static function forget(Member $member, string $key): void
    {
        $ids = [];
        foreach (self::rows($member) as [$session, $id]) {
            if ($session->key === $key) {
                $ids[] = $id;
            }
        }

        if ($ids !== []) {
            self::table()->whereIn('id', $ids)->delete();
        }
    }

    /** @return iterable<array{MemberSession, string}> each with its session id */
    private static function rows(Member $member): iterable
    {
        if (! self::listable()) {
            return;
        }

        $rows = self::table()
            ->where('user_id', $member->getKey())
            ->where('last_activity', '>=', now()->subMinutes(MemberSessionLifetime::idleMinutes())->getTimestamp())
            ->orderByDesc('last_activity')->orderBy('id')
            ->get();

        foreach ($rows as $row) {
            $session = self::read($member, $row);
            if ($session !== null) {
                yield [$session, (string) $row->id];
            }
        }
    }

    /** Null where the guard would not take the session for this member's: SessionGuard::user() decides by the same values. */
    private static function read(Member $member, object $row): ?MemberSession
    {
        $guard = Auth::guard('member');
        assert($guard instanceof SessionGuard);
        $data = self::decode((string) $row->payload);

        if ((int) ($data[$guard->getName()] ?? 0) !== (int) $member->getKey()
            || (int) ($data[$guard->generationKey()] ?? 0) !== (int) $member->session_generation) {
            return null;
        }

        $signedInAt = $data[$guard->signedInAtKey()] ?? null;
        $signedInAt = is_int($signedInAt) ? $signedInAt : null;
        $absolute = $guard->absoluteMinutes();
        if ($signedInAt !== null && $absolute !== null && now()->getTimestamp() - $signedInAt > $absolute * 60) {
            return null;
        }

        $login = $data[$guard->loginKeyName()] ?? null;
        $login = is_string($login) && $login !== '' ? $login : null;

        return new MemberSession(
            key: $login === null ? self::idKey((string) $row->id) : ReauthLogin::digest($login),
            signedInAt: $signedInAt,
            lastActiveAt: (int) $row->last_activity,
            ip: $row->ip_address === null ? null : (string) $row->ip_address,
            userAgent: $row->user_agent === null ? null : (string) $row->user_agent,
            browser: KnownBrowsers::browserIn($data),
        );
    }

    /**
     * What the framework's session store reads from the row; what it cannot read is an empty session there too.
     *
     * @return array<array-key, mixed>
     */
    private static function decode(string $payload): array
    {
        $json = base64_decode($payload);
        if (config('session.encrypt')) {
            try {
                $json = Crypt::decrypt($json);
            } catch (DecryptException) {
                return [];
            }
        }
        $data = is_string($json) ? json_decode($json, true) : null;

        return is_array($data) ? $data : [];
    }

    private static function idKey(string $sessionId): string
    {
        return ReauthGrants::digest('session', $sessionId);
    }

    private static function table(): Builder
    {
        return DB::connection(config('session.connection'))->table((string) config('session.table'));
    }
}
