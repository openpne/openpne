<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Diary\Queries\DiaryFeedAfter;
use App\Features\Diary\Queries\ListRecentDiaries;
use App\Features\Diary\Serializers\McpDiarySerializer;
use App\Models\Diary;
use App\Support\Stream\SettledFeed;
use App\Support\Stream\StreamCursor;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-diaries')]
#[Title('List diaries')]
#[Description('The site\'s newest diaries, most recently posted first: every member\'s entries open to the membership at large, with a one-line excerpt of each. This is the feed, so friends-only and private entries are not in it — not even your own, which read-diary still reads by id. To get only the diaries posted since, hand afterDiaryId back as after_diary_id: they then come in id order, which is roughly oldest first, at most '.SettledFeed::SIZE.' at a time, and you call again at once while hasNewer is true, each time with the afterDiaryId of the answer before. Start from the afterDiaryId of an answer without a position, not from the highest diaryId you saw; it is null while there is nothing to start from, so ask again later. A diary is held back for about '.SettledFeed::SETTLE_SECONDS.' seconds after it is posted, so one you saw on the first page may come again; the wait is not a guarantee, and one still being saved when a later one is sent can be missed. An id beyond the newest answers nothing until ids reach it. Edits are not sent, and a walk never goes back below its position, so an entry there that becomes readable to you only later (its audience widened afterwards) is not sent.')]
#[IsReadOnly]
class ListDiariesTool extends DiaryTool
{
    public function handle(Request $request, ListRecentDiaries $recent, DiaryFeedAfter $feed): ResponseFactory|Response
    {
        $validated = $request->validate([
            'before' => ['sometimes', 'nullable', 'string'],
            'after_diary_id' => ['sometimes', 'nullable', 'integer', 'min:0', 'prohibits:before'],
        ]);

        if (isset($validated['after_diary_id'])) {
            $after = (int) $validated['after_diary_id'];

            return Response::structured(McpDiarySerializer::diariesAfter($feed($this->member($request), $after), $after));
        }

        $before = null;
        if (isset($validated['before'])) {
            // A cursor that cannot name a diary is refused rather than read as the head, which would hand the same page out forever.
            $before = StreamCursor::tryParse($validated['before']);
            if ($before === null || ! is_int($before->id)) {
                return $this->refused();
            }
        }

        // Taken before the page is read, so the query's own time does not shorten the wait.
        $cutoff = SettledFeed::cutoff(new Diary);
        $page = $recent($this->member($request), $before);
        $page->rows->loadCount('nonPictures');

        return Response::structured(McpDiarySerializer::diaries($page, $before === null ? SettledFeed::startAmong($page->rows, $cutoff) : null));
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return [
            'Diaries per page' => ListRecentDiaries::PER_PAGE,
            'Diaries per answer, with after_diary_id' => SettledFeed::SIZE,
            'Seconds a new diary is held back, with after_diary_id' => SettledFeed::SETTLE_SECONDS,
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'before' => $schema->string()
                ->description('The olderCursor of an earlier answer, to read the '.ListRecentDiaries::PER_PAGE.' diaries before it; omit for the newest.'),
            'after_diary_id' => $schema->integer()->min(0)
                ->description('The afterDiaryId of your previous answer, to read the diaries posted after it; not with before.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return McpDiarySerializer::diariesSchema($schema);
    }
}
