<?php

namespace App\Features\Member\Queries;

use App\Features\Block\BlockLookup;
use App\Features\Profile\Queries\FieldRows;
use App\Models\Member;
use App\Models\Profile;
use App\Services\PresetProfileService;
use Illuminate\Support\Facades\DB;

/**
 * The effective-visibility and clearance SQL mirrors `SearchMembers::applyVisibility`, so the two
 * agree on what a viewer may see. A blocking owner, an empty value, or one above the viewer's
 * clearance is absent from the map rather than an error.
 */
class VisibleSelfIntroductions
{
    public function __construct(private PresetProfileService $presets) {}

    /**
     * @param  list<int>  $memberIds
     * @return array<int, string>
     */
    public function __invoke(Member $viewer, array $memberIds): array
    {
        if ($memberIds === []) {
            return [];
        }

        $name = $this->presets->nameForKey('self_introduction')['name'];
        $profile = Profile::query()->where('name', $name)->first();
        if ($profile === null) {
            return []; // field not registered on this install
        }

        $effVis = FieldRows::audience($profile);
        $viewerId = $viewer->getKey();

        /** @var array<int, string> $intros */
        $intros = DB::table('member_profiles')
            ->where('profile_id', $profile->getKey())
            ->whereIn('member_id', $memberIds)
            ->whereNotNull('value')
            ->where('value', '<>', '')
            ->whereRaw("{$effVis} <= {$this->clearanceCase()}", [$viewerId, $viewerId])
            ->tap(fn ($q) => BlockLookup::excludeOwnersBlockingViewer($q, $viewer, 'member_profiles.member_id'))
            ->get(['id', 'member_id', 'value'])
            // The first of several rows is the one kept. Sorted here: asked for the order, SQLite walks the field's rows of every member.
            ->sortByDesc('id')
            ->pluck('value', 'member_id')
            ->all();

        return $intros;
    }

    /** The viewer's clearance for the owning member_profiles row (two `?` bound to the viewer id). */
    private function clearanceCase(): string
    {
        return '(CASE WHEN member_profiles.member_id = ? THEN 3 '
            .'WHEN EXISTS (SELECT 1 FROM friendships WHERE friendships.member_id = member_profiles.member_id AND friendships.friend_id = ?) THEN 2 '
            .'ELSE 1 END)';
    }
}
