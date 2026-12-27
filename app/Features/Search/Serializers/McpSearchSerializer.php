<?php

declare(strict_types=1);

namespace App\Features\Search\Serializers;

use App\Features\Diary\DiaryTitle;
use App\Features\Group\Serializers\McpBoardSerializer;
use App\Features\Search\Data\SearchPage;
use App\Features\Search\SearchCursor;
use App\Features\Search\SearchKind;
use App\Models\Diary;
use App\Models\DirectMessage;
use App\Models\Group;
use App\Models\GroupCalendarEntry;
use App\Models\GroupEvent;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\BodyRenderer;
use App\Support\BodyText;
use App\Support\SearchExcerpt;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** One shape for every kind, quoted around the term: the kind's own tool reads the rest (docs/internals/mcp.md, "Search"). */
class McpSearchSerializer
{
    /**
     * @param  SearchPage<Model>  $page
     * @param  list<string>  $terms
     * @param  list<SearchKind>  $foundIn
     * @return array{kind: string, results: list<array<string, mixed>>, foundIn: list<string>, hasMore: bool, cursor: string|null, searchedTo: string|null}
     */
    public static function results(SearchKind $kind, SearchPage $page, Member $viewer, array $terms, array $foundIn): array
    {
        if ($kind === SearchKind::Topic || $kind === SearchKind::Event || $kind === SearchKind::Calendar) {
            // The screen's rows name the group alone.
            $page->rows->loadMissing('member');
        }

        return [
            'kind' => $kind->value,
            'results' => $page->rows->map(fn (Model $row): array => self::row($row, $viewer, $terms))->values()->all(),
            'foundIn' => array_column($foundIn, 'value'),
            'hasMore' => $page->next !== null,
            'cursor' => SearchCursor::seal($page->next),
            'searchedTo' => $page->searchedTo?->toDateString(),
        ];
    }

    /**
     * @param  list<string>  $terms
     * @return array<string, mixed>
     */
    private static function row(Model $row, Member $viewer, array $terms): array
    {
        [$title, $text, $author, $group] = match (true) {
            $row instanceof Diary => [DiaryTitle::own($row), BodyRenderer::plainText($row->body, $row->format), $row->member, null],
            $row instanceof TimelinePost => [null, $row->body, $row->member, null],
            $row instanceof GroupTopic, $row instanceof GroupEvent => [$row->name, BodyRenderer::plainText($row->body, $row->format), $row->member, $row->group],
            $row instanceof GroupCalendarEntry => [$row->title, Str::trim($row->place.' '.$row->note), $row->member, $row->group],
            $row instanceof Group => [$row->name, (string) $row->description, null, $row],
            $row instanceof GroupMessage => [null, $row->body, $row->author, $row->group],
            // The term may stand in either, and the conversation shows both.
            $row instanceof DirectMessage => [null, $row->subject.' '.BodyText::stripDecoration($row->body), $row->sender, null],
        };
        $counterpart = match (true) {
            ! $row instanceof DirectMessage => null,
            (int) $row->sender_id === (int) $viewer->getKey() => $row->recipients->first()?->recipient,
            default => $row->sender,
        };

        return [
            'id' => (int) $row->getKey(),
            'title' => $title,
            'excerpt' => SearchExcerpt::of((string) $text, $terms),
            ...McpBoardSerializer::author($author),
            'groupId' => $group === null ? null : (int) $group->getKey(),
            'groupName' => $group?->name,
            'day' => $row instanceof GroupCalendarEntry ? $row->nearestDay(Carbon::now()->startOfDay()) : null,
            'conversationMemberId' => $counterpart === null ? null : (int) $counterpart->getKey(),
            'conversationMemberName' => $counterpart?->name,
            'createdAt' => $row->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, Type> */
    public static function schema(JsonSchema $schema): array
    {
        return [
            'kind' => $schema->string()->enum(array_column(SearchKind::cases(), 'value'))->required(),
            'results' => $schema->array()->items($schema->object([
                'id' => $schema->integer()->required()->description('What the kind\'s reading tool takes: diaryId, timelinePostId, topicId, eventId, entryId of a calendar entry, groupId, or the id of the message.'),
                'title' => $schema->string()->nullable()->required()->description('Null for a kind that has none.'),
                'excerpt' => $schema->string()->required()->description('A few words of the text around what was looked for.'),
                ...McpBoardSerializer::authorSchema($schema),
                'groupId' => $schema->integer()->nullable()->required()->description('Null on a calendar entry that is your own and no group\'s.'),
                'groupName' => $schema->string()->nullable()->required(),
                'day' => $schema->string()->nullable()->required()->description('For a calendar entry, the day it stands on as YYYY-MM-DD; of one that repeats, the next, or the last once it has ended.'),
                'conversationMemberId' => $schema->integer()->nullable()->required()->description('For a direct message, the other member of its conversation.'),
                'conversationMemberName' => $schema->string()->nullable()->required(),
                'createdAt' => $schema->string()->nullable()->required(),
            ]))->required(),
            'foundIn' => $schema->array()->items($schema->string())->required()->description('Where a first call found nothing: the other kinds that do hold the keyword. One not named may not have been looked at.'),
            'hasMore' => $schema->boolean()->required(),
            'cursor' => $schema->string()->nullable()->required()->description('To read on, with the same kind and keyword.'),
            'searchedTo' => $schema->string()->nullable()->required()->description('A day as YYYY-MM-DD when this call stopped before the end of the site\'s posts: nothing older has been looked at yet, so few or no results here do not mean there are no more.'),
        ];
    }
}
