<?php

declare(strict_types=1);

namespace App\Features\Post\Actions;

use App\Features\Diary\Events\DiaryCommentPosted;
use App\Features\Group\BoardBumpedAt;
use App\Features\GroupEvent\Events\EventCommentPosted;
use App\Features\GroupTopic\Events\TopicCommentPosted;
use App\Features\Polls\Actions\CreatePoll;
use App\Features\Polls\PollDraft;
use App\Features\Post\Audience;
use App\Features\Post\Exceptions\PostActionException;
use App\Features\Post\Exceptions\PostActionFailure;
use App\Features\Post\PostAccess;
use App\Features\Post\PostKind;
use App\Features\Stickers\SentSticker;
use App\Features\Stickers\StickerLook;
use App\Files\PostImages;
use App\Jobs\SyncLinkCard;
use App\Models\Member;
use App\Models\Post;
use App\Models\Sticker;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/** A comment on a diary, a topic or an event. */
class CreateComment
{
    public function __construct(private readonly PostImages $images) {}

    /**
     * @param  array<int, UploadedFile>  $images  attached images (slot 1..N), at most the upload cap
     *
     * @throws PostActionException
     * @throws ValidationException when the picture sticker was deleted since it was picked
     */
    public function __invoke(Member $author, Post $post, string $body, array $images = [], ?PollDraft $poll = null, StickerLook|Sticker|null $sticker = null): Post
    {
        self::authorize($author, $post);

        return $this->images->attach(
            $post::KIND->comments()->value,
            $images,
            persist: fn (): Post => self::insert($author, self::lock($post), $body, $poll, $sticker),
            relation: fn (Post $comment) => $comment->images(),
        );
    }

    public static function authorize(Member $author, Post $post): void
    {
        if (! PostAccess::canAnswer($author, $post)) {
            throw new PostActionException(PostActionFailure::CannotComment);
        }
    }

    /**
     * The post's row is locked first, so that concurrent commenters serialize on a row that always exists: an empty thread has no
     * comment rows, so max(number) alone would let two both claim 1.
     */
    public static function lock(Post $post): Post
    {
        $post->newQuery()->whereKey($post->getKey())->lockForUpdate()->firstOrFail(['id']);

        return $post;
    }

    /** Inside a transaction that holds {@see lock()}. */
    public static function insert(Member $author, Post $post, string $body, ?PollDraft $poll, StickerLook|Sticker|null $sticker): Post
    {
        $comment = $post->comments()->create([
            'member_id' => $author->getKey(),
            'number' => (int) $post->comments()->max('number') + 1,
            'body' => $body,
            ...SentSticker::columns($sticker),
        ]);
        CreatePoll::in($comment, $poll);

        if ($post::KIND->audience() === Audience::Group) {
            BoardBumpedAt::lift($post, $comment->created_at);
        }

        // Both are held until the commit: the job re-reads the row by id (SyncLinkCard::for).
        match ($post::KIND) {
            PostKind::Diary => DiaryCommentPosted::dispatch($post, $comment, $author),
            PostKind::Topic => TopicCommentPosted::dispatch($post, $comment, $author),
            PostKind::Event => EventCommentPosted::dispatch($post, $comment, $author),
        };
        SyncLinkCard::for($comment);

        return $comment;
    }
}
