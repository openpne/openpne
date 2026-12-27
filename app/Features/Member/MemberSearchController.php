<?php

namespace App\Features\Member;

use App\Features\Auth\RegistrationMode;
use App\Features\Diary\Queries\SearchDiaries;
use App\Features\Member\Queries\SearchMembers;
use App\Features\Member\Queries\VisibleSelfIntroductions;
use App\Features\Member\Serializers\MemberSearchSerializer;
use App\Features\Search\Queries\FoundElsewhere;
use App\Features\Search\SearchKind;
use App\Http\Controllers\Concerns\RespondsWithSurface;
use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Support\SearchInputRejected;
use App\Support\SurfaceResolver;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class MemberSearchController extends Controller
{
    use RespondsWithSurface;

    public function search(Request $request, SearchMembers $query, VisibleSelfIntroductions $selfIntroductions, FoundElsewhere $elsewhere): View|InertiaResponse
    {
        $viewer = $this->viewer();
        $nameParam = $request->query('name', '');
        $name = is_string($nameParam) ? $nameParam : '';
        $profileFilters = $this->arrayParam($request, 'profile');
        $dateRanges = $this->arrayParam($request, 'date');
        $monthDayRanges = $this->arrayParam($request, 'monthday');
        $showAge = $query->ageSearchable();
        // When the age criterion is not offered, discard the parameter like a filter on an
        // unsearchable field — otherwise a stale URL keeps applying and re-echoing an invisible
        // always-empty filter the form cannot clear.
        $ageRange = $showAge ? $this->arrayParam($request, 'age') : [];

        $members = $query($viewer, $name, $profileFilters, $dateRanges, $monthDayRanges, $ageRange);
        $introductions = $selfIntroductions($viewer, array_map(fn (Member $m): int => $m->getKey(), $members->items()));
        $lang = app()->getLocale() === 'ja' ? 'ja_JP' : 'en';
        $profiles = $query->searchableProfiles();
        $birthdayName = $query->birthdayProfileName();

        return $this->respondWith($request, 'member', [
            SurfaceResolver::CLASSIC => fn () => view('member.search', [
                'members' => $members,
                'profiles' => $profiles,
                'name' => $name,
                'filters' => $profileFilters,
                'dateRanges' => $dateRanges,
                'monthDayRanges' => $monthDayRanges,
                'ageRange' => $ageRange,
                'birthdayName' => $birthdayName,
                'showAge' => $showAge,
                'lang' => $lang,
                'introductions' => $introductions,
            ]),
            SurfaceResolver::MODERN => fn () => Inertia::render('member/search', [
                'members' => MemberSearchSerializer::paginator($members, $introductions),
                'profiles' => MemberSearchSerializer::formFields($profiles, $lang, $birthdayName),
                'showAge' => $showAge,
                'searchKinds' => SearchKind::availableValues(),
                'foundIn' => $members->total() > 0 ? [] : $this->foundIn($elsewhere, $viewer, $name),
                'canInvite' => RegistrationMode::current()->allowsInviteLinkOf($viewer),
                // Cast to object so an empty filter set serialises as {} (a keyed map), not [].
                'criteria' => [
                    'name' => $name,
                    'profile' => (object) $profileFilters,
                    'date' => (object) $dateRanges,
                    'monthday' => (object) $monthDayRanges,
                    'age' => (object) $ageRange,
                ],
            ]),
        ]);
    }

    /** @return list<string> the kinds of the search; a name is not held to its limits, and one beyond them is not looked for there */
    private function foundIn(FoundElsewhere $elsewhere, Member $viewer, string $name): array
    {
        try {
            $terms = SearchDiaries::terms($name);
        } catch (SearchInputRejected) {
            return [];
        }

        return $terms === [] ? [] : array_column($elsewhere($viewer, $terms, SearchKind::besides(null)), 'value');
    }

    /** @return array<int|string, mixed> */
    private function arrayParam(Request $request, string $key): array
    {
        $value = $request->query($key, []);

        return is_array($value) ? $value : [];
    }
}
