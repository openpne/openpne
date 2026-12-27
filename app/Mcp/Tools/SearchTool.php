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
#[Description('Find posts by words in them, one kind at a time, the newest first (calendar entries by their day, what is ahead first). Every word of the keyword has to be there: begin with one word. It does not look through comments and replies, polls (list-polls), the talk and calendars of groups you have not joined (read-talk-messages, list-calendar-entries), diaries for friends only or private (list-member-diaries), or what a group says of itself, such as its rules or fee (read-group). For a member, use list-members. Calendar entries with groupId null are your own and nobody else sees them: where others read, tell no more of them than list-calendar-entries says. Where nothing is found, tryNext says what to do. An excerpt is a few words: before you answer from it, read the whole with the kind\'s own tool, a talk message with read-talk-messages (groupId and the message_id) and a direct message with read-direct-messages (conversationMemberId and the message_id).')]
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
        $nothing = $before === null && $page->rows->isEmpty();
        $others = array_values(array_filter(SearchKind::besides($kind), fn (SearchKind $other): bool => in_array($other->value, self::kinds(), true)));
        $foundIn = $nothing ? $elsewhere($member, $terms, $others) : [];
        $words = array_values(array_unique(array_map(mb_strtolower(...), $terms)));
        $alone = $nothing && $foundIn === [] && $page->next === null && count($words) > 1 ? $elsewhere->eachAlone($member, $words, [$kind, ...$others]) : [];

        return Response::structured(McpSearchSerializer::results($kind, $page, $member, $terms, $foundIn, $before === null, $alone));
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
