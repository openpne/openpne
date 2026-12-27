<?php

declare(strict_types=1);

namespace App\Live;

use App\Models\Member;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

use function Illuminate\Support\defer;

/**
 * Tells the open pages of a conversation that it has something new, never what: the page then asks the application,
 * which decides who may see it. Without a hub, or while it is down, the pages ask at an interval
 * (docs/internals/live-updates.md).
 */
final class LiveHub
{
    public const PATH = '/.well-known/mercure';

    /** How long a page hears of a room that its member can no longer read. */
    public const TICKET_SECONDS = 600;

    public const SECRET_LENGTH = 32;

    private const DETAIL = 'https://mercure.rocks/authorization-detail';

    public static function configured(): bool
    {
        return config('openpne.live.url') !== '' && strlen((string) config('openpne.live.secret')) >= self::SECRET_LENGTH;
    }

    public static function room(int $groupId): string
    {
        return "room/{$groupId}";
    }

    public static function conversation(int $memberId, int $otherId): string
    {
        return 'conversation/'.min($memberId, $otherId).'-'.max($memberId, $otherId);
    }

    /**
     * What a page needs to hear of the topic. Only for a caller that has already let the member read it.
     *
     * @return array{topic: string, token: string, seconds: int}|null null on a site without a hub
     */
    public static function ticket(string $topic, Member $member): ?array
    {
        return self::configured() ? [
            'topic' => $topic,
            'token' => self::token('subscribe', $topic, self::TICKET_SECONDS, (string) $member->getKey()),
            'seconds' => self::TICKET_SECONDS,
        ] : null;
    }

    /**
     * Once the change is committed, as a page would otherwise ask too early and find nothing; and once the answer is
     * sent, so that a hub that hangs keeps nobody waiting. Call it before queueing what another server delivers: a site
     * without a worker does that in the same place, in the order asked for.
     */
    public static function changed(string $topic): void
    {
        if (self::configured()) {
            DB::afterCommit(static fn () => defer(static fn () => self::tell($topic), "live:{$topic}", always: true));
        }
    }

    private static function tell(string $topic): void
    {
        $status = self::publish($topic);

        // The pages may hear a hub that PHP cannot reach, and then wait a minute for each message, so it is said, but not each time.
        if ($status === null && Cache::add('live-hub-unreachable', true, 3600)) {
            Log::warning('The live hub does not answer. Said once an hour.', ['url' => config('openpne.live.url')]);
        }
        if ($status !== null && $status >= 300) {
            Log::warning('The live hub refused a change.', ['status' => $status]);
        }
    }

    /** @return int|null what the hub answered, null when it did not */
    public static function publish(string $topic): ?int
    {
        try {
            return Http::withToken(self::token('publish', '*', 60, 'site'))
                ->connectTimeout(0.2)->timeout(0.5)
                ->asForm()
                ->post(config('openpne.live.url').self::PATH, ['topic' => $topic, 'data' => $topic, 'private' => 'on'])
                ->status();
        } catch (ConnectionException) {
            return null;
        }
    }

    private static function token(string $action, string $topic, int $seconds, string $subject): string
    {
        $site = rtrim((string) config('app.url'), '/');

        return JWT::encode([
            'iss' => $site,
            'aud' => $site.self::PATH,
            'sub' => $subject,
            'client_id' => $site,
            'iat' => time(),
            'exp' => time() + $seconds,
            'jti' => (string) Str::uuid(),
            'authorization_details' => [[
                'type' => self::DETAIL,
                'actions' => [$action],
                'topics' => [['match' => $topic]],
            ]],
        ], (string) config('openpne.live.secret'), 'HS256', head: ['typ' => 'at+jwt']);
    }
}
