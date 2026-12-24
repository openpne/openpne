<?php

declare(strict_types=1);

namespace App\Features\Home\Queries;

use App\Features\AiAccount\SelfIntroductionField;
use App\Models\Group;
use App\Models\Member;
use App\Support\Feature;
use App\Support\FirstStepsCard;
use Carbon\CarbonImmutable;

/** What a member who joined lately has yet to do (docs/internals/home-issues.md, "First steps"). */
final class FirstSteps
{
    /** How long after joining a member is new. */
    public const DAYS = 30;

    public function __construct(private readonly SelfIntroductionField $introduction) {}

    /** @return list<'picture'|'introduction'|'group'> */
    public function __invoke(Member $member, CarbonImmutable $now): array
    {
        // An imported row may have no date; whoever it is did not join lately.
        if ($member->created_at === null || $member->created_at->lessThan($now->subDays(self::DAYS))) {
            return [];
        }
        if ($member->firstStepsCard() === FirstStepsCard::Dismissed) {
            return [];
        }

        return array_keys(array_filter([
            'picture' => ! $member->avatar()->exists(),
            'introduction' => $this->introductionIsBlank($member),
            'group' => $this->hasGroupToJoin($member),
        ]));
    }

    /** False on a site without the field, or with one a member cannot write in. */
    private function introductionIsBlank(Member $member): bool
    {
        $field = ($this->introduction)();

        return $field !== null && ! $member->memberProfiles()
            ->where('profile_id', $field->getKey())
            ->whereNotNull('value')
            ->where('value', '<>', '')
            ->exists();
    }

    /** A request waiting for an answer is the step taken. */
    private function hasGroupToJoin(Member $member): bool
    {
        return Feature::Group->enabled()
            && ! $member->groupMemberships()->exists()
            && ! $member->groupJoinRequests()->exists()
            && Group::query()->exists();
    }
}
