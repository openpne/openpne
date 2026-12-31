<?php

declare(strict_types=1);

namespace App\Features\GroupTalk;

use App\Features\Diary\Queries\SearchDiaries;
use App\Features\Group\GroupPlace;
use App\Features\Group\Serializers\GroupSerializer;
use App\Features\GroupTalk\Queries\SearchGroupMessages;
use App\Features\GroupTalk\Serializers\GroupMessageSerializer;
use App\Features\Post\PostAccess;
use App\Features\Search\Data\SearchPage;
use App\Features\Search\Queries\ReadOn;
use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Support\Stream\StreamCursor;
use App\Support\Stream\StreamProps;
use App\Support\Stream\StreamRequest;
use App\Support\SurfaceResolver;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Inertia\ScrollMetadata;

/** The search inside one group's talk; a result opens the talk on its message (docs/internals/group-talk.md, "Search"). */
class GroupTalkSearchController extends Controller
{
    public function __invoke(Request $request, Group $group, SearchGroupMessages $query): InertiaResponse|RedirectResponse
    {
        $viewer = $this->viewer();
        abort_unless(PostAccess::canViewBoard($group, $viewer), 404);

        // Classic keeps the searches OpenPNE 3 had, and its community timeline had none.
        if (SurfaceResolver::resolve($request, 'group') === SurfaceResolver::CLASSIC) {
            return redirect()->route('group.talk.show', $group);
        }

        $keyword = $request->query('keyword');
        $keyword = is_string($keyword) ? $keyword : '';
        $terms = SearchDiaries::terms($keyword);
        $before = StreamCursor::tryParse($request->query(StreamRequest::PARAM));
        $page = $terms === [] ? new SearchPage(new Collection, null, null) : ReadOn::from(
            $before,
            StreamRequest::rows($request, SearchGroupMessages::PER_PAGE),
            fn (?StreamCursor $from, int $rows): SearchPage => $query($group, $terms, $from, perPage: $rows),
            held: StreamRequest::held($request),
        );

        return Inertia::render('group/talk/search', [
            'group' => GroupSerializer::summary($group),
            'openSections' => GroupPlace::openSections($group, $viewer),
            'keyword' => $keyword,
            'hasKeyword' => $terms !== [],
            // `searchedTo` rides inside the prop for the reason docs/internals/search.md gives. The
            // cursor is left readable: the reader may read every message a window can end at.
            'entries' => Inertia::scroll(
                fn (): array => [
                    'data' => $page->rows->map(fn (GroupMessage $message): array => GroupMessageSerializer::searchResult($message, $terms))->all(),
                    'searchedTo' => $page->searchedTo?->toDateString(),
                ],
                metadata: new ScrollMetadata(StreamRequest::PARAM, null, $page->next === null ? null : (string) $page->next, $before === null ? null : (string) $before),
            )->matchOn('data.id'),
            'streamGeneration' => StreamProps::generation(),
            'headUrl' => $before === null || $terms === [] ? null : route('group.talk.search', ['group' => $group, 'keyword' => $keyword]),
        ]);
    }
}
