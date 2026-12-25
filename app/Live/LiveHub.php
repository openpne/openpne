<?php

declare(strict_types=1);

namespace App\Live;

use App\Features\GroupTalk\GroupTalkAccess;
use App\Features\GroupTalk\Queries\JoinedTalkRooms;
use App\Features\GroupTalk\TalkNotifyLevel;
use App\Models\Member;
use App\Support\Feature;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Tells open pages that a room or a conversation has something new, never what: the page then asks the
 * application, which decides who may see it. The hub is another process that holds the connections, and it
 * speaks the part of the Mercure 1.0 protocol used here, so any server of that protocol will do.
 *
 * A hub that is absent, down or slow costs nothing but time: the pages go on asking at an interval.
 */
final class LiveHub
{
    public const PATH = '/.well-known/mercure';

    public const COOKIE = '__Secure-mercure_access_token';

    /** How long a page hears of a room its member has left. */
    public const TICKET_SECONDS = 600;

    /** The token travels in a cookie, which a browser keeps to 4 KB. The rooms past it are found by the interval. */
    private const MAX_ROOMS = 150;

    private const DETAIL = 'https://mercure.rocks/authorization-detail';

    public function __construct(private readonly JoinedTalkRooms $rooms) {}

    public static function configured(): bool
    {
        return config('openpne.live.url') !== '' && strlen((string) config('openpne.live.secret')) >= 32;
    }

    public static function room(int $groupId): string
    {
        return "room/{$groupId}";
    }

    public static function member(int $memberId): string
    {
        return "member/{$memberId}";
    }

    /**
     * What the member's pages may hear of. `$openRoom` is a room the caller has already been let into by
     * {@see GroupTalkAccess::canView()}: a reader who has not joined, or one who quieted it.
     *
     * @return list<string>
     */
    public function topics(Member $member, ?int $openRoom = null): array
    {
        $rooms = Feature::GroupTalk->enabled()
            ? $this->rooms->ordered($member)->limit(self::MAX_ROOMS)->get()
                // A quiet room moves no badge.
                ->reject(static fn ($group): bool => (bool) TalkNotifyLevel::tryFrom((string) $group->talk_notify_level)?->isQuiet())
                ->map(static fn ($group): string => self::room((int) $group->getKey()))->all()
            : [];

        return array_values(array_unique([
            self::member((int) $member->getKey()),
            ...($openRoom === null ? [] : [self::room($openRoom)]),
            ...$rooms,
        ]));
    }

    /** @param  list<string>  $topics */
    public function cookie(Member $member, array $topics): Cookie
    {
        $token = $this->token('subscribe', $topics, self::TICKET_SECONDS, (string) $member->getKey());

        return Cookie::create(self::COOKIE, $token, time() + self::TICKET_SECONDS, self::PATH, null, true, true, false, Cookie::SAMESITE_STRICT);
    }

    /** Called once the change is committed, or a page would ask too early and find nothing. */
    public function changed(string ...$topics): void
    {
        if (! self::configured() || $topics === []) {
            return;
        }

        foreach ($topics as $topic) {
            try {
                $answer = Http::withToken($this->token('publish', ['*'], 60, 'server'))
                    // A hub may refuse a host other than the site's own.
                    ->withHeaders(['Host' => (string) parse_url((string) config('app.url'), PHP_URL_HOST)])
                    ->connectTimeout(0.1)->timeout(0.3)
                    ->asForm()
                    ->post(config('openpne.live.url').self::PATH, ['topic' => $topic, 'data' => $topic, 'private' => 'on']);
            } catch (ConnectionException) {
                // The interval finds it.
                return;
            }

            if (! $answer->successful()) {
                Log::warning('The live hub refused a change.', ['status' => $answer->status()]);
            }
        }
    }

    /** @param  list<string>  $topics */
    private function token(string $action, array $topics, int $seconds, string $subject): string
    {
        $issuer = rtrim((string) config('app.url'), '/');

        return JWT::encode([
            'iss' => $issuer,
            'aud' => $issuer.self::PATH,
            'sub' => $subject,
            'client_id' => $issuer,
            'iat' => time(),
            'exp' => time() + $seconds,
            'jti' => (string) Str::uuid(),
            'authorization_details' => [[
                'type' => self::DETAIL,
                'actions' => [$action],
                'topics' => array_map(static fn (string $topic): array => ['match' => $topic], $topics),
            ]],
        ], (string) config('openpne.live.secret'), 'HS256', head: ['typ' => 'at+jwt']);
    }
}
