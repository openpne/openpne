<?php

declare(strict_types=1);

namespace App\Features\Profile\Queries;

use App\Features\Block\BlockLookup;
use App\Features\Profile\Data\BirthdayMembers;
use App\Models\Member;
use App\Models\MemberProfile;
use App\Models\Profile;
use App\Services\PresetProfileService;
use App\Support\Visibility;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The members whose birthday falls on a day, of those who show it to every member. A birthday kept to
 * friends is left out for a friend too: a list on the front page announces, where a profile answers
 * (docs/internals/home-issues.md, "Today's birthdays").
 */
final class BirthdaysOn
{
    public const LIMIT = 30;

    public function __construct(private readonly PresetProfileService $presets) {}

    public function __invoke(Member $viewer, CarbonImmutable $day, int $limit = self::LIMIT): BirthdayMembers
    {
        $field = Profile::query()->where('name', $this->presets->nameForKey('birthday')['name'])->first();
        if ($field === null) {
            return new BirthdayMembers(collect(), 0);
        }

        $query = MemberProfile::query()
            ->where('profile_id', $field->getKey())
            ->where(fn (Builder $q) => $this->fallsOn($q, $day));
        $this->shownToEveryMember($query, $field);
        BlockLookup::excludeOwnersBlockingViewer($query, $viewer, 'member_profiles.member_id');
        $query->whereNotExists(DB::table('members')
            ->whereColumn('members.id', 'member_profiles.member_id')
            ->where('members.is_login_rejected', true));

        // Friends first, so that a cut falls on the members the viewer is least likely to know.
        $ids = $query
            ->orderByDesc(DB::table('friendships')
                ->selectRaw('COUNT(*)')
                ->whereColumn('friendships.member_id', 'member_profiles.member_id')
                ->where('friendships.friend_id', $viewer->getKey()))
            ->orderBy('member_id')
            ->pluck('member_id')
            ->unique()
            ->values();

        $shown = $ids->take($limit);
        $members = $shown->isEmpty()
            ? collect()
            : Member::query()->with('avatar.file')->findMany($shown)
                ->sortBy(fn (Member $member): int|false => $shown->search($member->getKey()))
                ->values()
                ->toBase();

        return new BirthdayMembers($members, $ids->count() - $shown->count());
    }

    /** @param  Builder<MemberProfile>  $query */
    private function fallsOn(Builder $query, CarbonImmutable $day): void
    {
        $query->where(fn (Builder $q) => $q->whereMonth('value_datetime', $day->month)->whereDay('value_datetime', $day->day));

        // As in the Classic birthday box, February 29 is kept on March 1 in a common year.
        if ($day->month === 3 && $day->day === 1 && ! $day->isLeapYear()) {
            $query->orWhere(fn (Builder $q) => $q->whereMonth('value_datetime', 2)->whereDay('value_datetime', 29));
        }
    }

    /**
     * The same effective visibility as {@see VisibleBirthday}, which this must stay in agreement with.
     *
     * @param  Builder<MemberProfile>  $query
     */
    private function shownToEveryMember(Builder $query, Profile $field): void
    {
        $default = $field->default_visibility->value <= Visibility::Members->value;

        if (! $field->is_edit_public_flag) {
            $query->when(! $default, fn (Builder $q) => $q->whereRaw('1 = 0'));

            return;
        }

        $query->where(fn (Builder $q) => $q
            ->where('visibility', '<=', Visibility::Members->value)
            ->when($default, fn (Builder $q) => $q->orWhereNull('visibility')));
    }
}
