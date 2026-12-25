<?php

namespace App\Features\GroupTopic\Actions;

use App\Features\Group\BoardBumpedAt;
use App\Features\GroupTopic\Events\TopicCommentPosted;
use App\Features\GroupTopic\Exceptions\GroupTopicActionException;
use App\Features\GroupTopic\Exceptions\GroupTopicActionFailure;
use App\Features\GroupTopic\GroupTopicAccess;
use App\Features\Polls\Actions\CreatePoll;
use App\Features\Polls\PollDraft;
use App\Features\Stickers\SentSticker;
use App\Features\Stickers\StickerLook;
use App\Files\PostImages;
use App\Jobs\SyncLinkCard;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\Sticker;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class CreateTopicComment
{
    public function __construct(private readonly PostImages $images) {}

    /**
     * Lock the parent topic row first so concurrent commenters serialize on a row that always
     * exists: an empty thread has no comment rows, so max(number) alone would let two posts both
     * claim 1. The comment lifts the topic's bumped_at without a model save, so updated_at stays.
     *
     * @param  array<int, UploadedFile>  $images  attached images (slot 1..N), at most the upload cap
     *
     * @throws ValidationException when the picture sticker was deleted since it was picked
     */
    public function __invoke(Member $author, GroupTopic $topic, string $body, array $images = [], ?PollDraft $poll = null, StickerLook|Sticker|null $sticker = null): GroupTopicComment
    {
        if (! GroupTopicAccess::canComment($topic, $author)) {
            throw new GroupTopicActionException(GroupTopicActionFailure::CannotComment);
        }

        return $this->images->attach(
            'groupTopicComment',
            $images,
            persist: function () use ($author, $topic, $body, $poll, $sticker): GroupTopicComment {
                GroupTopic::whereKey($topic->getKey())->lockForUpdate()->firstOrFail();

                $number = (int) $topic->comments()->max('number') + 1;

                $comment = $topic->comments()->create([
                    'member_id' => $author->getKey(),
                    'number' => $number,
                    'body' => $body,
                    ...SentSticker::columns($sticker),
                ]);
                CreatePoll::in($comment, $poll);

                BoardBumpedAt::lift($topic, $comment->created_at);

                TopicCommentPosted::dispatch($topic, $comment, $author);
                // Held until the commit: the job re-reads the row by id (SyncLinkCard::for).
                SyncLinkCard::for($comment);

                return $comment;
            },
            relation: fn (GroupTopicComment $comment) => $comment->images(),
        );
    }
}
