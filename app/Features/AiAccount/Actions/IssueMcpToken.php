<?php

declare(strict_types=1);

namespace App\Features\AiAccount\Actions;

use App\Auth\Reauth\ReauthGrants;
use App\Auth\Reauth\ReauthPurpose;
use App\Auth\SessionCredential;
use App\Features\AiAccount\ActorLock;
use App\Features\AiAccount\Exceptions\AiAccountActionException;
use App\Features\AiAccount\Exceptions\AiAccountActionFailure;
use App\Features\AiAccount\MemberSelector;
use App\Features\AiAccount\TokenActorEligibility;
use App\Mcp\McpAbilities;
use App\Models\Member;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\NewAccessToken;

/**
 * No authorization is decided here, but the abilities are always named — never Sanctum's wildcard,
 * which passes every gate. The transaction ends when this returns, so a caller that logs or prints
 * afterwards is reporting a token that exists.
 */
class IssueMcpToken
{
    /**
     * A caller that found the member itself passes a {@see MemberSelector}, so how it was named is
     * re-asked inside this transaction rather than trusted from a lookup that ran before it. A
     * caller acting on a session passes it with the owner's grant for this account, and the mint
     * needs both to still hold on the owner's locked row.
     *
     * @throws AiAccountActionException
     * @throws AuthenticationException
     */
    public function __invoke(Member|MemberSelector $member, bool $readOnly = false, ?Session $session = null, mixed $grant = null, bool $messages = true, bool $settingsOnly = false): NewAccessToken
    {
        $selector = $member instanceof Member ? MemberSelector::of($member) : $member;
        $abilities = $settingsOnly ? McpAbilities::settingsOnly() : McpAbilities::granted($readOnly, $messages);

        return DB::transaction(function () use ($selector, $abilities, $session, $grant): NewAccessToken {
            if ($session !== null) {
                // The owner first, ahead of ActorLock's plain read, as the claim requires; `owner_member_id` never changes, so the unlocked read names the right row.
                $named = $selector->member();
                Member::whereKey($named->owner_member_id ?? $named->getKey())->lockForUpdate()->first();
            }

            $actor = $this->lockActor($selector);

            if (! TokenActorEligibility::permits($actor)) {
                throw new AiAccountActionException(AiAccountActionFailure::ActorFrozen);
            }

            if ($session !== null) {
                $owner = $actor->owner ?? $actor;
                if (! SessionCredential::stillHolds($session, $owner)) {
                    throw new AuthenticationException;
                }
                ReauthGrants::claim($session, $owner, ReauthPurpose::AiToken, (string) $actor->getKey(), $grant);
            }

            return $actor->createToken(McpAbilities::TOKEN_NAME, $abilities);
        });
    }

    /**
     * Everything judged comes from the locked rows, including whether the selector still names
     * this one.
     *
     * @throws AiAccountActionException
     */
    private function lockActor(MemberSelector $selector): Member
    {
        $actor = ActorLock::acquire((int) $selector->member()->getKey());

        if ($actor === null || ! $selector->names($actor)) {
            throw new AiAccountActionException(AiAccountActionFailure::MemberGone);
        }

        return $actor;
    }
}
