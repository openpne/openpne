<?php

declare(strict_types=1);

namespace App\Features\Search;

use App\Features\Diary\Queries\SearchDiaries;
use App\Features\Reactions\Queries\ReactionAggregates;
use App\Features\Reactions\ReactionVocabulary;
use App\Features\Search\Data\SearchPage;
use App\Features\Search\Queries\FoundElsewhere;
use App\Features\Search\Queries\SearchEntries;
use App\Features\Search\Serializers\SearchSerializer;
use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Stream\StreamCursor;
use App\Support\Stream\StreamProps;
use App\Support\Stream\StreamRequest;
use App\Support\SurfaceResolver;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Inertia\ScrollMetadata;
use Inertia\ScrollProp;

class SearchController extends Controller
{
    public function show(Request $request, SearchKind $kind, SearchEntries $query, FoundElsewhere $elsewhere, ReactionAggregates $reactions): InertiaResponse|RedirectResponse
    {
        abort_unless($kind->available(), 404);

        $keyword = $request->query('keyword');
        $keyword = is_string($keyword) ? $keyword : '';

        if (SurfaceResolver::resolve($request, 'search') === SurfaceResolver::CLASSIC) {
            return $this->classicCounterpart($kind, $keyword);
        }

        $viewer = $this->viewer();
        // Like any stream's, a cursor that does not read is the head.
        $before = SearchCursor::open($request->query(StreamRequest::PARAM));
        $terms = SearchDiaries::terms($keyword);
        $page = $terms === [] ? new SearchPage(new Collection, null, null) : $query->readOn($viewer, $kind, $terms, $before, StreamRequest::rows($request, SearchEntries::PER_PAGE));

        return Inertia::render('search/index', [
            'kind' => $kind->value,
            'searchKinds' => SearchKind::availableValues(),
            'keyword' => $keyword,
            'hasKeyword' => $terms !== [],
            'foundIn' => $terms !== [] && $before === null && $page->rows->isEmpty() ? $this->foundIn($elsewhere, $kind, $viewer, $keyword, $terms) : [],
            'entries' => $this->stream($page, $kind, $viewer, $terms, $before, $reactions),
            'streamGeneration' => StreamProps::generation(),
            'headUrl' => $before === null || $terms === [] ? null : route('search.show', ['kind' => $kind->value, 'keyword' => $keyword]),
            'reactionVocabulary' => $kind === SearchKind::Timeline ? ReactionVocabulary::offered() : [],
        ]);
    }

    /**
     * @param  non-empty-list<string>  $terms
     * @return list<string> the tabs, by the kind or `member`
     */
    private function foundIn(FoundElsewhere $elsewhere, SearchKind $kind, Member $viewer, string $keyword, array $terms): array
    {
        return [
            ...array_column($elsewhere($viewer, $terms, SearchKind::besides($kind)), 'value'),
            ...($elsewhere->member($viewer, $keyword) ? ['member'] : []),
        ];
    }

    /** Classic keeps OpenPNE 3's search per screen, which had none for the timeline, the calendar, the talk or messages. */
    private function classicCounterpart(SearchKind $kind, string $keyword): RedirectResponse
    {
        $query = $keyword === '' ? [] : ['keyword' => $keyword];

        return match ($kind) {
            SearchKind::Diary => redirect()->route('diary.search', $query),
            SearchKind::Timeline => redirect()->route('timeline.index'),
            SearchKind::Topic => redirect()->route('group.board_search.topics', $query),
            SearchKind::Event => redirect()->route('group.board_search.events', $query),
            SearchKind::Calendar => redirect()->route('group.list_mine'),
            SearchKind::Group => redirect()->route('group.search', $query),
            SearchKind::Talk => redirect()->route('group.list_mine'),
            SearchKind::Message => redirect()->route('message.index'),
        };
    }

    /**
     * `searchedTo` rides inside the prop the client loads more of: a "load more" asks for nothing else.
     * It is a day and no more, since the row it comes from may be one the reader may not see.
     *
     * @param  SearchPage<Model>  $page
     * @param  list<string>  $terms
     */
    private function stream(SearchPage $page, SearchKind $kind, Member $viewer, array $terms, ?StreamCursor $before, ReactionAggregates $reactions): ScrollProp
    {
        $chips = $kind === SearchKind::Timeline ? $reactions($viewer, TimelinePost::class, $page->rows->modelKeys()) : [];

        // Matched by id: a topic whose newest comment is deleted between two loads moves back behind the cursor and is read again.
        return Inertia::scroll(
            fn (): array => [
                'data' => $page->rows->map(fn ($row): array => SearchSerializer::row($row, $viewer, $terms, $chips[$row->getKey()] ?? []))->all(),
                'searchedTo' => $page->searchedTo?->toDateString(),
            ],
            metadata: new ScrollMetadata(StreamRequest::PARAM, null, SearchCursor::seal($page->next), SearchCursor::seal($before)),
        )->matchOn('data.id');
    }
}
