<?php

declare(strict_types=1);

namespace App\Features\Post\Actions;

use App\Features\Group\BoardBumpedAt;
use App\Features\Group\BoardSweep;
use App\Features\GroupTalk\TalkReactionVersion;
use App\Features\Home\Data\SourceRef;
use App\Features\Home\LookBackOmissions;
use App\Features\Post\Audience;
use App\Features\Post\Exceptions\PostActionException;
use App\Features\Post\Exceptions\PostActionFailure;
use App\Features\Post\PostAccess;
use App\Features\Post\PostLock;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\Post;
use Illuminate\Support\Facades\DB;

/** A post of any kind but a message, with what is under it. */
class DeletePost
{
    /** @throws PostActionException */
    public function __invoke(Member $actor, Post $post): void
    {
        if (! PostAccess::canDelete($actor, $post)) {
            throw new PostActionException(PostActionFailure::CannotDelete);
        }

        $this->purge($post);
    }

    /**
     * No authorization: the `purge()` half of the Action split (docs/internals/feature-modules.md, "Surface responsibilities").
     * The cascade drops the comments and the image rows but never the File bytes nor the reactions, so both are collected
     * under the lock; the reactions go inside the transaction and the Files after it, since their bytes are irreversible on a
     * backend outside the database.
     *
     * @return bool false when it had gone already
     */
    public function purge(Post $post): bool
    {
        $said = $post instanceof GroupTopic ? $post->talkTo()->first() : null;

        $fileIds = DB::transaction(function () use ($post, $said): ?array {
            // Before the topic's own lock, as the deletion of a message goes on to the topics made of it.
            $named = $said !== null && PostLock::hold($said);
            if (! PostLock::hold($post)) {
                return null;
            }

            // The transaction's first consistent read, so its snapshot is taken under the lock above.
            $gone = [[$post::KIND, [(int) $post->getKey()]]];
            if ($post::KIND->comments() !== null && $post->under() === null) {
                $under = $post::KIND->comments();
                $gone[] = [$under, $under->rows()->where($under->parentColumn(), $post->getKey())->orderBy('id')->pluck('id')->all()];
            }

            $fileIds = [];
            foreach ($gone as [$kind, $ids]) {
                array_push($fileIds, ...BoardSweep::rowsOf($kind, $ids));
            }

            if ($post instanceof GroupMessage) {
                $this->forgetWhereTopicsCameFrom($post);
            }
            // A deadlock after this rolls the row back and not the model, which would then delete nothing on the next attempt.
            $post->exists = true;
            $post->delete();

            if ($post::KIND->isComment() && $post::KIND->audience() === Audience::Group) {
                BoardBumpedAt::settle($post->root());
            }
            if ($named) {
                TalkReactionVersion::bump($said);
            }

            return $fileIds;
        }, attempts: 3);

        BoardSweep::files($fileIds ?? []);

        return $fileIds !== null;
    }

    /** Once it is gone nothing says that a topic was kept from talk, and its author did not want it brought back. */
    private function forgetWhereTopicsCameFrom(GroupMessage $message): void
    {
        GroupTopic::query()->where('talk_from_id', $message->getKey())->orWhere('talk_to_id', $message->getKey())->get(['id'])
            ->each(static fn (GroupTopic $topic) => LookBackOmissions::add(SourceRef::of($topic)));
    }
}
