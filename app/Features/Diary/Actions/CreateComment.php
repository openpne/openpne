<?php

namespace App\Features\Diary\Actions;

use App\Features\Diary\Events\DiaryCommentPosted;
use App\Features\Polls\Actions\CreatePoll;
use App\Features\Polls\PollDraft;
use App\Features\Stickers\SentSticker;
use App\Features\Stickers\StickerLook;
use App\Files\PostImages;
use App\Jobs\SyncLinkCard;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Member;
use App\Models\Sticker;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class CreateComment
{
    public function __construct(private readonly PostImages $images) {}

    /**
     * The caller gates viewability; this only appends. The parent diary row is locked because an
     * empty thread has no comment row to serialize on (docs/internals/diary.md, "Comment numbering").
     *
     * @param  array<int, UploadedFile>  $images  attached images, at most the upload cap
     *
     * @throws ValidationException when the picture sticker was deleted since it was picked
     */
    public function __invoke(Member $author, Diary $diary, string $body, array $images = [], ?PollDraft $poll = null, StickerLook|Sticker|null $sticker = null): DiaryComment
    {
        return $this->images->compensating(function (callable $store) use ($author, $diary, $body, $images, $poll, $sticker): DiaryComment {
            Diary::whereKey($diary->getKey())->lockForUpdate()->firstOrFail();

            $number = (int) $diary->comments()->max('number') + 1;

            $comment = $diary->comments()->create([
                'member_id' => $author->getKey(),
                'number' => $number,
                'body' => $body,
                ...SentSticker::columns($sticker),
            ]);
            CreatePoll::in($comment, $poll);

            foreach (array_values($images) as $upload) {
                $file = $store($upload, 'diaryComment', (int) $comment->getKey());
                $comment->images()->create(['file_id' => $file->getKey()]);
            }

            DiaryCommentPosted::dispatch($diary, $comment, $author);
            // Held until the commit: the job re-reads the row by id (SyncLinkCard::for).
            SyncLinkCard::for($comment);

            return $comment;
        });
    }
}
