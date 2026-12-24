<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Diary\Queries\ShowDiary;
use App\Files\ImageCache;
use App\Mcp\Tools\Concerns\AnswersWithImages;
use App\Models\DiaryComment;
use App\Models\DiaryCommentImage;
use App\Models\File;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('read-diary-images')]
#[Title('Read the pictures on a diary')]
#[Description('The pictures attached to a diary entry, or to one of its comments, as image data. read-diary says how many an entry and each of its comments carry, in imageCount.')]
#[IsReadOnly]
class ReadDiaryImagesTool extends DiaryTool
{
    use AnswersWithImages;

    public function handle(Request $request, ShowDiary $show, ImageCache $cache): Response|ResponseFactory
    {
        $validated = $request->validate([
            'diary_id' => ['required', 'integer', 'min:1'],
            'comment_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            ...$this->pictureRules(),
        ]);

        $member = $this->member($request);

        // The entry's own gate first, and nothing about a comment is looked up before it passes.
        $diary = $show($member, (int) $validated['diary_id']);
        if ($diary === null) {
            return $this->refused();
        }

        if (! isset($validated['comment_id'])) {
            return $this->answerWithChosen($cache, $member, $this->slotRows($diary->images()), $validated);
        }

        // Looked up within the entry the caller has just passed the gate on, so a comment of another
        // entry refuses as an id that names nothing does.
        $comment = $diary->comments()->whereKey((int) $validated['comment_id'])->first();

        return $comment === null ? $this->refused() : $this->answerWithChosen($cache, $member, $this->commentRows($comment), $validated);
    }

    /**
     * A comment image carries no slot column (OpenPNE 3 has none), so `number` is a position counted
     * over every row before any is judged, never a row id.
     *
     * @return list<array{0: int, 1: File|null, 2: int}>
     */
    private function commentRows(DiaryComment $comment): array
    {
        return $comment->images()->with('file')->get()
            ->values()
            ->map(fn (DiaryCommentImage $image, int $index): array => [$index + 1, $image->file, (int) $image->getKey()])
            ->all();
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'diary_id' => $schema->integer()->min(1)->required()
                ->description('The entry to look at, as list-diaries reports it in diaryId.'),
            'comment_id' => $schema->integer()->min(1)
                ->description('A comment of that entry, as read-diary reports it in comments[].id: its pictures rather than the entry\'s own. Omit it for the entry\'s.'),
            'size' => $this->sizeArgument($schema),
            'number' => $schema->integer()->min(1)
                ->description('The pictures in one slot rather than all of them. On the entry it is the slot the picture was attached in, which nothing keeps to one picture; on a comment, whose pictures have no slots, it is their position in the comment, counting from 1. Omit it for every picture, which is also the way to learn the numbers and ids.'),
            'image_id' => $schema->integer()->min(1)
                ->description('One picture exactly, by the id the answer reports beside its number; an id is an entry picture\'s or a comment picture\'s as the answer that reported it was, so pass the same comment_id with it.'),
        ];
    }
}
