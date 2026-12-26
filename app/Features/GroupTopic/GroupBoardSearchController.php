<?php

namespace App\Features\GroupTopic;

use App\Features\Diary\Queries\SearchDiaries;
use App\Features\Group\GroupPlace;
use App\Features\Group\Serializers\GroupSerializer;
use App\Features\GroupEvent\GroupEventAccess;
use App\Features\GroupEvent\OwnEventParts;
use App\Features\GroupEvent\Serializers\GroupEventSerializer;
use App\Features\GroupTopic\Queries\SearchGroupBoards;
use App\Features\GroupTopic\Serializers\GroupTopicSerializer;
use App\Http\Controllers\Concerns\RespondsWithSurface;
use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Support\Feature;
use App\Support\SearchInputRejected;
use App\Support\SurfaceResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * OpenPNE 3's shared topic / event search (communityTopic/search). A board the viewer cannot read
 * is a 404 whatever the target, as the board itself is.
 */
class GroupBoardSearchController extends Controller
{
    use RespondsWithSurface;

    public function inGroup(Request $request, Group $group, SearchGroupBoards $query): View|InertiaResponse|RedirectResponse
    {
        return $this->classic($request, $query, 'type', 'topic', $group);
    }

    public function topics(Request $request, SearchGroupBoards $query): View|InertiaResponse|RedirectResponse
    {
        return $this->classic($request, $query, 'type', 'topic');
    }

    public function events(Request $request, SearchGroupBoards $query): View|InertiaResponse|RedirectResponse
    {
        return $this->classic($request, $query, 'type', 'event');
    }

    /** OpenPNE 3 searchForm copies search_module into type and forwards to search. */
    public function form(Request $request, SearchGroupBoards $query): View|InertiaResponse|RedirectResponse
    {
        return $this->classic($request, $query, 'search_module', 'topic');
    }

    public function modernTopics(Request $request, Group $group, SearchGroupBoards $query): View|InertiaResponse|RedirectResponse
    {
        return $this->modern($request, $query, 'topic', $group);
    }

    public function modernEvents(Request $request, Group $group, SearchGroupBoards $query): View|InertiaResponse|RedirectResponse
    {
        return $this->modern($request, $query, 'event', $group);
    }

    /** @param 'topic'|'event' $default */
    private function classic(Request $request, SearchGroupBoards $query, string $param, string $default, ?Group $group = null): View|InertiaResponse|RedirectResponse
    {
        $type = $this->type($request, $param, $default);
        abort_unless(self::feature($type)->enabled(), 404);
        $viewer = $this->viewer();
        abort_if($group !== null && ! self::canViewBoard($type, $group, $viewer), 404);

        $keyword = self::text($request, 'keyword');
        $all = $group === null || self::text($request, 'target') === 'all';

        if (SurfaceResolver::resolve($request, 'group') === SurfaceResolver::MODERN) {
            return $all
                ? redirect()->route($type === 'event' ? 'group.events.recent' : 'group.topics.recent')
                : redirect()->route($type === 'event' ? 'group.events.search' : 'group.topics.search', ['group' => $group, 'keyword' => $keyword]);
        }

        try {
            $results = $query($viewer, self::model($type), $keyword, $all ? null : (int) $group->getKey());
        } catch (SearchInputRejected $e) {
            return redirect()->to($request->url().'?'.http_build_query(array_filter([
                $param => $type,
                'target' => $group !== null ? ($all ? 'all' : 'in_community') : null,
            ])))->with('error', $e->getMessage());
        }

        return $this->respondWith($request, 'group', [
            SurfaceResolver::CLASSIC => function () use ($group, $type, $keyword, $all, $results) {
                if ($group !== null) {
                    $this->markLocalNavGroup($group);
                }

                return view('group-topic.search', [
                    'group' => $group,
                    'type' => $type,
                    'types' => array_values(array_filter(['topic', 'event'], fn (string $t): bool => self::feature($t)->enabled())),
                    'keyword' => $keyword,
                    'all' => $all,
                    'results' => $results,
                ]);
            },
            SurfaceResolver::MODERN => fn () => abort(404),
        ]);
    }

    /** @param 'topic'|'event' $type */
    private function modern(Request $request, SearchGroupBoards $query, string $type, Group $group): View|InertiaResponse|RedirectResponse
    {
        $viewer = $this->viewer();
        abort_unless(self::canViewBoard($type, $group, $viewer), 404);
        $keyword = self::text($request, 'keyword');
        $index = $type === 'event' ? 'group.events.index' : 'group.topics.index';

        if (SurfaceResolver::resolve($request, 'group') === SurfaceResolver::CLASSIC) {
            return redirect()->route('group.board_search.in_group', ['group' => $group, 'type' => $type, 'keyword' => $keyword]);
        }

        try {
            if (SearchDiaries::terms($keyword) === []) {
                return redirect()->route($index, ['group' => $group]);
            }
            $results = $query($viewer, self::model($type), $keyword, (int) $group->getKey());
        } catch (SearchInputRejected $e) {
            return redirect()->route($index, ['group' => $group])->with('error', $e->getMessage());
        }

        return $this->respondWith($request, 'group', [
            SurfaceResolver::CLASSIC => fn () => abort(404),
            SurfaceResolver::MODERN => fn () => Inertia::render($type === 'event' ? 'group/event/index' : 'group/topic/index', [
                'group' => GroupSerializer::summary($group),
                $type === 'event' ? 'events' : 'topics' => $type === 'event'
                    ? GroupEventSerializer::paginator($results, OwnEventParts::of($viewer, $results->items()))
                    : GroupTopicSerializer::paginator($results),
                'canPost' => $type === 'event' ? GroupEventAccess::canPostEvent($group, $viewer) : GroupTopicAccess::canPostTopic($group, $viewer),
                'openSections' => GroupPlace::openSections($group, $viewer),
                'keyword' => $keyword,
            ]),
        ]);
    }

    /** @return 'topic'|'event' */
    private function type(Request $request, string $param, string $default): string
    {
        $type = $request->query($param);

        return match (true) {
            $type === null => $default,
            $type === 'event' => 'event',
            default => 'topic',
        };
    }

    private static function text(Request $request, string $param): string
    {
        $value = $request->query($param, '');

        return is_string($value) ? $value : '';
    }

    private static function feature(string $type): Feature
    {
        return $type === 'event' ? Feature::GroupEvent : Feature::GroupTopic;
    }

    /** @return class-string<GroupTopic|GroupEvent> */
    private static function model(string $type): string
    {
        return $type === 'event' ? GroupEvent::class : GroupTopic::class;
    }

    private static function canViewBoard(string $type, Group $group, Member $viewer): bool
    {
        return $type === 'event' ? GroupEventAccess::canViewBoard($group, $viewer) : GroupTopicAccess::canViewBoard($group, $viewer);
    }
}
