<?php

declare(strict_types=1);

namespace App\Mcp\OAuth;

use App\Features\AiAccount\ActorLock;
use App\Features\AiAccount\Calls\CallCredential;
use App\Features\Member\Serializers\MemberRefSerializer;
use App\Mcp\McpAbilities;
use App\Models\AiCallDestination;
use App\Models\Member;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;

/**
 * A connection is one client speaking for one member, the pair rather than a token row, since
 * rotation replaces the row every hour. Live means the access token or its refresh token is still
 * usable, addressed by `user_id` and never through Passport's deprecated user relation.
 */
final class Connections
{
    /** @return list<array<string, mixed>> */
    public static function listFor(Member $viewer): array
    {
        $subjects = self::subjectsOf($viewer);

        return self::live($subjects)->with('client')->get()
            ->groupBy(fn (Token $token): string => $token->client_id.':'.$token->user_id)
            ->map(function (Collection $tokens) use ($viewer, $subjects): array {
                /** @var Token $latest */
                $latest = $tokens->sortByDesc('created_at')->first();

                return [
                    'client' => (string) $latest->client_id,
                    'subject' => (int) $latest->user_id,
                    'clientName' => (string) $latest->client?->name,
                    'host' => (string) parse_url((string) ($latest->client?->redirect_uris[0] ?? ''), PHP_URL_HOST),
                    'actor' => (int) $latest->user_id === (int) $viewer->getKey() ? null : MemberRefSerializer::ref($subjects[(int) $latest->user_id]),
                    // What the pair cannot do is what none of its tokens can: connecting again leaves an earlier one alive.
                    'readOnly' => $tokens->every(fn (Token $token): bool => ! in_array(McpAbilities::WRITE, (array) $token->scopes, true)),
                    'withoutMessages' => (int) $latest->user_id === (int) $viewer->getKey()
                        && $tokens->every(fn (Token $token): bool => McpAbilities::leavesMessagesOut((array) $token->scopes)),
                    'settingsOnly' => $tokens->every(fn (Token $token): bool => McpAbilities::areSettingsOnly((array) $token->scopes)),
                    'older' => McpAbilities::isOlderGrant((array) $latest->scopes),
                    'lastRenewedAt' => $latest->created_at?->toIso8601String(),
                ];
            })
            ->sortByDesc('lastRenewedAt')
            ->values()
            ->all();
    }

    /**
     * Every code and token the pair holds, on the subject's locked row (the order a refresh takes),
     * so a rotation in flight cannot leave a fresh pair behind the one ended here.
     *
     * @return bool whether the pair was a live connection of the viewer's
     */
    public static function revoke(Member $viewer, string $clientId, int $subjectId): bool
    {
        return DB::transaction(function () use ($viewer, $clientId, $subjectId): bool {
            if (! self::subjectsOf($viewer)->has($subjectId) || ActorLock::acquire($subjectId) === null) {
                return false;
            }

            $pair = fn (Builder $q): Builder => $q->where('user_id', $subjectId)->where('client_id', $clientId);

            if (! self::liveQuery()->where($pair)->exists()) {
                return false;
            }

            Passport::refreshToken()->newQuery()
                ->whereIn('access_token_id', Passport::token()->newQuery()->where($pair)->select('id'))
                ->delete();
            Passport::token()->newQuery()->where($pair)->delete();
            Passport::authCode()->newQuery()->where($pair)->delete();
            // Not left to be found dead: the same app connected again would be told without having asked.
            AiCallDestination::where('member_id', $subjectId)->where('credential', CallCredential::ofClient($clientId))->delete();

            return true;
        });
    }

    /** Whether one of the pair's live tokens has the ability: connecting again leaves an earlier one alive, and may ask for less. */
    public static function reaches(Member $subject, string $clientId, string $ability): bool
    {
        return self::liveQuery()->where('user_id', $subject->getKey())->where('client_id', $clientId)->get()
            ->contains(fn (Token $token): bool => $token->can($ability));
    }

    public static function countFor(Member $subject): int
    {
        return self::liveQuery()->where('user_id', $subject->getKey())->distinct()->count('client_id');
    }

    /**
     * @param  Collection<int, Member>  $subjects
     * @return Builder<Token>
     */
    private static function live(Collection $subjects): Builder
    {
        return self::liveQuery()->whereIn('user_id', $subjects->keys()->all());
    }

    /** @return Builder<Token> */
    private static function liveQuery(): Builder
    {
        return Passport::token()->newQuery()
            ->where('revoked', false)
            ->where(fn (Builder $q) => $q
                ->where('expires_at', '>', now())
                ->orWhereHas('refreshToken', fn (Builder $r) => $r->where('revoked', false)->where('expires_at', '>', now())));
    }

    /** @return Collection<int, Member> keyed by id: the viewer and the AI accounts they own */
    private static function subjectsOf(Member $viewer): Collection
    {
        return $viewer->aiAccounts()->with('avatar.file')->get()->push($viewer)->keyBy(fn (Member $m) => (int) $m->getKey());
    }
}
