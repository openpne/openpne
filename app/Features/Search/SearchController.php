<?php

declare(strict_types=1);

namespace App\Features\Search;

use App\Features\Diary\Queries\SearchDiaries;
use App\Features\Reactions\Queries\ReactionAggregates;
use App\Features\Reactions\ReactionVocabulary;
use App\Features\Search\Data\SearchPage;
use App\Features\Search\Queries\SearchEntries;
use App\Features\Search\Serializers\SearchSerializer;
use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Stream\StreamCursor;
use App\Support\Stream\StreamProps;
use App\Support\Stream\StreamRequest;
use App\Support\SurfaceResolver;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Inertia\ScrollMetadata;
use Inertia\ScrollProp;

class SearchController extends Controller
{
    public function show(Request $request, SearchKind $kind, SearchEntries $query, ReactionAggregates $reactions): InertiaResponse|RedirectResponse
    {
        abort_unless($kind->available(), 404);

        $keyword = $request->query('keyword');
        $keyword = is_string($keyword) ? $keyword : '';

        if (SurfaceResolver::resolve($request, 'search') === SurfaceResolver::CLASSIC) {
            return $this->classicCounterpart($kind, $keyword);
        }

        $viewer = $this->viewer();
        $before = $this->openCursor($request->query(StreamRequest::PARAM));
        $terms = SearchDiaries::terms($keyword);
        $page = $terms === [] ? new SearchPage(new Collection, null, null) : $query($viewer, $kind, $terms, $before);

        return Inertia::render('search/index', [
            'kind' => $kind->value,
            'searchKinds' => SearchKind::availableValues(),
            'keyword' => $keyword,
            'hasKeyword' => $terms !== [],
            'entries' => $this->stream($page, $kind, $viewer, $terms, $before, $reactions),
            'streamGeneration' => StreamProps::generation(),
            'headUrl' => $before === null || $terms === [] ? null : route('search.show', ['kind' => $kind->value, 'keyword' => $keyword]),
            'viewerId' => $viewer->getKey(),
            'reactionVocabulary' => $kind === SearchKind::Timeline ? ReactionVocabulary::offered() : [],
        ]);
    }

    /** Classic keeps OpenPNE 3's search per screen, which had none for the timeline, the talk or messages. */
    private function classicCounterpart(SearchKind $kind, string $keyword): RedirectResponse
    {
        $query = $keyword === '' ? [] : ['keyword' => $keyword];

        return match ($kind) {
            SearchKind::Diary => redirect()->route('diary.search', $query),
            SearchKind::Timeline => redirect()->route('timeline.index'),
            SearchKind::Topic => redirect()->route('group.board_search.topics', $query),
            SearchKind::Event => redirect()->route('group.board_search.events', $query),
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
            metadata: new ScrollMetadata(StreamRequest::PARAM, null, $this->sealCursor($page->next), $this->sealCursor($before)),
        )->matchOn('data.id');
    }

    /** A window can end at a row the reader may not see, whose id and time the cursor must not tell. */
    private function sealCursor(?StreamCursor $cursor): ?string
    {
        return $cursor === null ? null : Crypt::encryptString((string) $cursor);
    }

    /** Like any stream's, a cursor that does not read is the head. */
    private function openCursor(mixed $sealed): ?StreamCursor
    {
        try {
            return is_string($sealed) ? StreamCursor::tryParse(Crypt::decryptString($sealed)) : null;
        } catch (DecryptException) {
            return null;
        }
    }
}
