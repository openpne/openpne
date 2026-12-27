<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Diary\Queries\SearchDiaries;
use App\Features\Search\Queries\FoundElsewhere;
use App\Features\Search\Queries\SearchEntries;
use App\Features\Search\SearchCursor;
use App\Features\Search\SearchKind;
use App\Features\Search\Serializers\McpSearchSerializer;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\Spends;
use App\Support\Feature;
use App\Support\MemberBudget;
use App\Support\SearchInput;
use App\Support\SearchInputRejected;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('search')]
#[Title('Search the site')]
#[Description('Find posts by their words, one kind at a time, the newest first: diaries, timeline posts, topics and events by title or text, the calendar entries of the groups you have joined by title, place or note (what is still to come first, then what goes on repeating, then what is over) and your own, whose groupId is null and which nobody else sees, so where others read, tell no more of them than list-calendar-entries says, groups by name, the talk of the groups you have joined, and, where this connection reaches them, your own direct messages (kind message). Every word of the keyword has to be there. Comments, replies and what a poll asks are not looked through, nor are diaries for friends only and your own private ones: list-member-diaries takes a keyword for those of one member, and list-polls lists the polls with their questions. What a group says of itself, such as its rules or its fee, is in read-group. To find a member, use list-members. Where nothing is found, foundIn names the kinds to try next. Read what you found with the kind\'s own tool; a talk message with read-talk-messages, with its groupId and mode=around, and a direct message with its conversationMemberId, the same way. An excerpt is a few words: read the whole before you answer from it.')]
#[IsReadOnly]
#[AsMember]
#[Spends(MemberBudget::Search)]
class SearchTool extends McpTool
{
    protected const REFUSED = 'That cursor does not read: search again without one.';

    public function anyOfFeatures(): array
    {
        return [Feature::Diary, Feature::Timeline, Feature::GroupTopic, Feature::GroupEvent, Feature::GroupCalendar, Feature::Group, Feature::GroupTalk, Feature::DirectMessage];
    }

    public function handle(Request $request, SearchEntries $search, FoundElsewhere $elsewhere): Response|ResponseFactory
    {
        $member = $this->member($request);
        $validated = $request->validate([
            'kind' => ['required', 'string', Rule::in(self::kinds())],
            'keyword' => ['required', 'string'],
            'cursor' => ['sometimes', 'nullable', 'string'],
        ]);

        $before = null;
        if (isset($validated['cursor'])) {
            // Refused rather than read as the head, which would hand the same page out forever.
            $before = SearchCursor::open($validated['cursor']);
            if ($before === null) {
                return $this->refused();
            }
        }

        // It reads as many rows as the screen's request does, so it costs the same.
        if (($throttled = $this->overBudget($member, MemberBudget::Search)) !== null) {
            return $throttled;
        }

        try {
            $terms = SearchDiaries::terms((string) self::text($request, 'keyword'));
        } catch (SearchInputRejected $e) {
            return Response::error($e->getMessage());
        }
        if ($terms === []) {
            return Response::error('The keyword has no word in it.');
        }

        $kind = SearchKind::from($validated['kind']);

        $page = $search->readOn($member, $kind, $terms, $before);
        $foundIn = $before === null && $page->rows->isEmpty()
            ? $elsewhere($member, $terms, array_filter(SearchKind::besides($kind), fn (SearchKind $other): bool => in_array($other->value, self::kinds(), true)))
            : [];

        return Response::structured(McpSearchSerializer::results($kind, $page, $member, $terms, $foundIn));
    }

    protected function hasSomethingToOffer(): bool
    {
        return self::kinds() !== [];
    }

    /** @return list<string> */
    private static function kinds(): array
    {
        return array_values(array_diff(SearchKind::availableValues(), self::tokenReachesMessages() ? [] : [SearchKind::Message->value]));
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return [
            'Results per answer' => SearchEntries::PER_PAGE,
            'Characters in the keyword' => SearchInput::MAX_LENGTH,
            'Words in the keyword' => SearchInput::MAX_TERMS,
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return self::fields($schema, self::kinds());
    }

    /**
     * @return array<string, Type>
     */
    public function referenceSchema(JsonSchema $schema): array
    {
        return self::fields($schema, array_column(SearchKind::cases(), 'value'));
    }

    /**
     * @param  list<string>  $kinds
     * @return array<string, Type>
     */
    private static function fields(JsonSchema $schema, array $kinds): array
    {
        return [
            'kind' => $schema->string()->enum($kinds)->required()->description('What to look through. talk is group talk; message, where it is a choice here, your direct messages.'),
            'keyword' => $schema->string()->required()->description('One or more words, separated by spaces.'),
            'cursor' => $schema->string()->description('The cursor of an earlier answer with the same kind and keyword, to read on from there.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return McpSearchSerializer::schema($schema);
    }
}
