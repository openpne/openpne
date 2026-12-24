<?php

declare(strict_types=1);

namespace App\Admin\Members;

use App\Admin\Lists\MemberList;
use App\Admin\Screen;
use App\Admin\Settings\Screens\RegistrationSettings;
use App\Features\Member\Export\MemberCsv;
use App\Filament\Resources\Profiles\ProfileResource;
use App\Models\Member;
use Filament\Support\Icons\Heroicon;
use Illuminate\Http\Request;

final class MemberListScreen extends Screen
{
    protected static int $navigationSort = 1;

    protected static Heroicon $navigationIcon = Heroicon::OutlinedUsers;

    public static function slug(): string
    {
        return 'members';
    }

    /** Not "Members", which is the group's name: the label says what this screen is among its siblings. */
    public static function getNavigationLabel(): string
    {
        return __('Member list');
    }

    public static function getNavigationGroup(): string
    {
        return __('Members');
    }

    /** The list narrowed to one member, for a link from the member pages (docs/internals/administrators.md, "Links between the realms"). */
    public static function urlFor(Member $member): string
    {
        return self::getUrl().'?'.http_build_query([MemberList::MEMBER_FILTER => $member->getKey()]);
    }

    public function links(): array
    {
        return [RegistrationSettings::class, ProfileResource::class];
    }

    /** @return array<string, mixed> */
    public function toProps(Request $request, Member $actor): array
    {
        return [
            ...$this->head(),
            'list' => (new MemberList($actor))->toProps($request),
            'export' => ['url' => route('admin.members.export'), 'maxSelected' => MemberCsv::MAX_SELECTED],
        ];
    }
}
