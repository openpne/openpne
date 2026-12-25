<?php

namespace App\Features\Timeline\Actions;

use App\Features\Polls\Actions\CreatePoll;
use App\Features\Polls\PollDraft;
use App\Features\Stickers\SentSticker;
use App\Features\Stickers\StickerLook;
use App\Features\Timeline\Events\TimelineReplyPosted;
use App\Features\Timeline\HashtagParser;
use App\Features\Timeline\TimelineThreadLock;
use App\Jobs\SyncLinkCard;
use App\Models\Member;
use App\Models\Sticker;
use App\Models\TimelinePost;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateReply
{
    public function __construct(private readonly ResolveMentions $mentions) {}

    /**
     * The caller gates viewability and re-centers to the root, so `$parent` is always top-level. A
     * reply carries no image (OpenPNE 3 parity) and inherits the parent's visibility, so a thread is
     * one audience (docs/internals/timeline.md, "Timeline").
     *
     * @param  list<array{member_id: int, offset: int, length: int}>  $mentions  the picker's selection, not yet resolved against $body
     *
     * @throws ValidationException when the picture sticker was deleted since it was picked
     */
    public function __invoke(Member $author, TimelinePost $parent, string $body, array $mentions = [], ?PollDraft $poll = null, StickerLook|Sticker|null $sticker = null): TimelinePost
    {
        // Mentions resolve inside the transaction: resolution share-locks the mentioned members,
        // so one deleted mid-request fails resolution (row dropped, reply goes through) instead
        // of failing the FK insert (reply rolled back).
        return DB::transaction(function () use ($author, $parent, $body, $mentions, $poll, $sticker): TimelinePost {
            // Members before the root: a withdrawal holds its member row and then its roots, so a
            // reply holding the root first deadlocks on the member row (docs/internals/timeline.md, "Reactions").
            $resolved = ($this->mentions)($author, $body, $mentions);
            // The parent was looked up before the transaction; a thread swept since fails here,
            // not as an FK violation on the insert.
            if (! TimelineThreadLock::hold($parent, shared: true)) {
                throw (new ModelNotFoundException)->setModel(TimelinePost::class, [$parent->getKey()]);
            }
            $reply = TimelinePost::create([
                'member_id' => $author->getKey(),
                'in_reply_to_id' => $parent->getKey(),
                'body' => $body,
                ...SentSticker::columns($sticker),
                'visibility' => $parent->visibility,
            ]);
            CreatePoll::in($reply, $poll);
            $reply->mentions()->createMany($resolved);
            // After resolution, because a mention wins any range the two would both claim.
            $reply->tags()->createMany(HashtagParser::parse($body, $resolved));

            // Dispatched here so the snapshot is taken from the rows just written; delivery waits
            // for the commit (ShouldDispatchAfterCommit).
            TimelineReplyPosted::dispatch($reply, $author, ResolveMentions::memberIds($resolved));

            // Likewise held until the commit: the job re-reads the row by id (SyncLinkCard::for).
            SyncLinkCard::for($reply);

            return $reply;
        });
    }
}
