<?php

namespace App\Features\Member\Serializers;

use App\Features\Member\LastLoginLabel;
use App\Features\Profile\Serializers\ProfileOptionLists;
use App\Models\Member;
use App\Models\Profile;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

class MemberSearchSerializer
{
    /**
     * @param  LengthAwarePaginator<int, Member>  $members
     * @param  array<int, string>  $introductions  member id => self-introduction visible to the viewer
     * @return array{data: list<array{id: int, name: string, imageUrl: ?string, avatarColor: ?string, isAi: bool, selfIntroduction: ?string, lastLogin: ?string}>, meta: array{currentPage: int, lastPage: int, perPage: int, total: int}}
     */
    public static function paginator(LengthAwarePaginator $members, array $introductions = []): array
    {
        return [
            'data' => array_map(
                fn (Member $member): array => self::memberRow($member, $introductions[$member->getKey()] ?? null),
                $members->items(),
            ),
            'meta' => [
                'currentPage' => $members->currentPage(),
                'lastPage' => $members->lastPage(),
                'perPage' => $members->perPage(),
                'total' => $members->total(),
            ],
        ];
    }

    /**
     * @param  Collection<int, Profile>  $profiles
     * @return list<array<string, mixed>>
     */
    public static function formFields(Collection $profiles, string $lang, string $birthdayName): array
    {
        // The birthday renders as a month/day picker (its year is searched via the age criterion), so
        // it gets a synthetic 'birthday' formType the front-end switches on.
        return $profiles->map(fn (Profile $profile): array => [
            'id' => $profile->getKey(),
            'name' => $profile->name,
            'caption' => $profile->getCaption($lang),
            'formType' => $profile->name === $birthdayName ? 'birthday' : $profile->form_type,
            'options' => $profile->choices($lang),
            'countries' => ProfileOptionLists::countries($profile, $lang),
            'regions' => ProfileOptionLists::regions($profile, $lang),
        ])->values()->all();
    }

    /** @return array{id: int, name: string, imageUrl: ?string, avatarColor: ?string, isAi: bool, selfIntroduction: ?string, lastLogin: ?string} */
    private static function memberRow(Member $member, ?string $selfIntroduction): array
    {
        return [
            ...MemberRefSerializer::ref($member),
            'selfIntroduction' => $selfIntroduction,
            'lastLogin' => LastLoginLabel::for($member),
        ];
    }
}
