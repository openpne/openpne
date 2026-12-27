<?php

declare(strict_types=1);

namespace App\Features\AiAccount\Serializers;

use App\Features\AiAccount\AiAccountSettings;
use App\Features\AiAccount\OwnerDisclosure;
use App\Features\AiProposals\ProposalLeave;
use App\Features\Member\Serializers\MemberRefSerializer;
use App\Mcp\McpAbilities;
use App\Mcp\OAuth\ConnectGuide;
use App\Mcp\OAuth\Connections;
use App\Models\Member;
use App\Models\Profile;
use App\Models\Vendor\PersonalAccessToken;
use App\Support\Feature;

/**
 * The identity half is MemberRefSerializer's, so an account's avatar and AI mark read the same here
 * as anywhere else.
 */
class AiAccountSerializer
{
    /**
     * Shared so the Modern page and the Classic category cannot disagree about whether the create
     * form is offered.
     *
     * @return array{accounts: list<array<string, mixed>>, used: int, limit: int, enabled: bool, siteFull: bool, canCreate: bool, ownerShownFrom: string|null}
     */
    public static function list(Member $viewer, AiAccountSettings $settings): array
    {
        $accounts = $viewer->aiAccounts()->with('avatar.file')->withCount('groupMemberships')->orderBy('id')->get();

        return [
            'accounts' => self::accounts($accounts),
            'used' => $accounts->count(),
            'limit' => $settings->limit(),
            'enabled' => $settings->enabled(),
            'siteFull' => $settings->capacityReached(),
            // Advisory only: the creation re-reads everything under the locks.
            'canCreate' => $settings->canCreate($accounts->count()),
            'ownerShownFrom' => OwnerDisclosure::pendingFrom()?->toDateString(),
        ];
    }

    /**
     * @return array{tokens: list<array{id: int, readOnly: bool, settingsOnly: bool, older: bool, createdAt: string, lastUsedAt: string|null}>, mcpEnabled: bool, connections: int, offersConnecting: bool, offersSettingsOnly: bool}
     */
    public static function tokens(Member $aiAccount): array
    {
        $tokens = $aiAccount->tokens()->where('name', McpAbilities::TOKEN_NAME)->orderByDesc('id')->get();

        return [
            'tokens' => array_map(self::token(...), $tokens->all()),
            // Reported, not a gate: the unit is the endpoint's kill switch and a token outlives it
            // being thrown.
            'mcpEnabled' => Feature::Mcp->enabled(),
            'connections' => Connections::countFor($aiAccount),
            'offersConnecting' => ConnectGuide::offered(),
            'offersSettingsOnly' => $aiAccount->mayPropose(ProposalLeave::Settings) || $aiAccount->owner?->isAdministrator() === true,
        ];
    }

    /**
     * Null whenever SelfIntroductionField answers null, the same null that keeps the POST from
     * writing one.
     *
     * @return array{label: string, value: string, maxLength: int|null}|null
     */
    public static function selfIntroduction(Member $aiAccount, ?Profile $field, string $lang): ?array
    {
        if ($field === null) {
            return null;
        }

        $max = $field->value_max;

        return [
            'label' => $field->getCaption($lang),
            'value' => (string) ($aiAccount->memberProfiles()->where('profile_id', $field->getKey())->value('value') ?? ''),
            'maxLength' => ($max === null || $max === '') ? null : (int) $max,
        ];
    }

    /**
     * @return array{id: int, readOnly: bool, settingsOnly: bool, older: bool, createdAt: string, lastUsedAt: string|null}
     */
    private static function token(PersonalAccessToken $token): array
    {
        return [
            'id' => (int) $token->getKey(),
            'readOnly' => ! in_array(McpAbilities::WRITE, (array) $token->abilities, true),
            'settingsOnly' => McpAbilities::areSettingsOnly((array) $token->abilities),
            'older' => McpAbilities::isOlderGrant((array) $token->abilities),
            'createdAt' => $token->created_at->toIso8601String(),
            'lastUsedAt' => $token->last_used_at?->toIso8601String(),
        ];
    }

    /**
     * @return array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool, groupCount: int}
     */
    public static function account(Member $aiAccount): array
    {
        return [
            ...MemberRefSerializer::ref($aiAccount),
            // The fallback keeps a route-bound account, loaded without `withCount`, from reporting
            // zero.
            'groupCount' => (int) ($aiAccount->group_memberships_count ?? $aiAccount->groupMemberships()->count()),
        ];
    }

    /**
     * @param  iterable<Member>  $aiAccounts
     * @return list<array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool, groupCount: int}>
     */
    public static function accounts(iterable $aiAccounts): array
    {
        $rows = [];
        foreach ($aiAccounts as $aiAccount) {
            $rows[] = self::account($aiAccount);
        }

        return $rows;
    }
}
