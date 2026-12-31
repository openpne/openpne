<?php

namespace App\Features\GroupTopic\Actions;

use App\Features\GroupTalk\TalkReactionVersion;
use App\Features\GroupTalk\TalkWriteLock;
use App\Features\GroupTopic\Data\GroupTopicFormData;
use App\Features\GroupTopic\Exceptions\GroupTopicActionException;
use App\Features\GroupTopic\Exceptions\GroupTopicActionFailure;
use App\Features\GroupTopic\GroupTopicAccess;
use App\Features\Polls\Actions\CreatePoll;
use App\Features\Polls\PollDraft;
use App\Files\ImageEdit;
use App\Files\PostImages;
use App\Jobs\SyncLinkCard;
use App\Models\File;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Support\BodyFormat;
use Closure;

class UpdateTopic
{
    public function __construct(private readonly PostImages $images) {}

    /**
     * Image bytes are rollback-safe: new uploads are compensated if the transaction fails, and
     * removed images' bytes are purged only after commit.
     *
     * @param  GroupTopicFormData|Closure(GroupTopic): GroupTopicFormData  $data  the whole form, or, for a change of a part
     *                                                                            of it, what makes the whole from the topic as it is under the lock
     */
    public function __invoke(Member $actor, GroupTopic $topic, GroupTopicFormData|Closure $data, ImageEdit $images, ?PollDraft $poll = null): GroupTopic
    {
        if (! GroupTopicAccess::canEditTopic($topic, $actor)) {
            throw new GroupTopicActionException(GroupTopicActionFailure::CannotEdit);
        }

        $said = $topic->talkTo()->first();

        $removedFiles = $this->images->compensating(function (callable $store) use ($topic, $data, $images, $poll, $said): array {
            // Before the topic's own lock, as the deletion of a message goes on to the topics made of it.
            $shown = $said !== null && TalkWriteLock::hold($said);
            // Serialize concurrent edits of this topic: the free-slot read below and the inserts must
            // not interleave with another edit, or both could claim the same slot (number is not
            // unique) or push past the image cap.
            // From the locked row: a save writes only what differs from the model, and the one loaded before the lock can be older than another save.
            $topic->setRawAttributes(GroupTopic::whereKey($topic->getKey())->lockForUpdate()->firstOrFail()->getAttributes(), sync: true);
            if ($data instanceof Closure) {
                $data = $data($topic);
            }
            $renamed = $topic->name !== $data->name;

            // edited_at marks a name or body change; an edit never lifts the thread on the board.
            $contentChanged = $renamed || $topic->body !== $data->body;
            $topic->name = $data->name;
            $topic->body = $data->body;
            // An op3 body keeps its format regardless of input: op3 is a migration-only format with no
            // author-facing editor, so an edit must never convert it (invariant, not just validation).
            if ($data->format !== null && $topic->format !== BodyFormat::Op3) {
                $topic->format = $data->format;
            }
            if ($contentChanged) {
                $topic->edited_at = now();
            }
            // Detached in the same write as the body it was derived from, so a reader in between
            // never sees the new text under the old card.
            $topic->clearLinkCardIfBodyChanged();
            $topic->save();
            CreatePoll::in($topic, $poll);
            if ($shown && $renamed) {
                TalkReactionVersion::bump($said);
            }

            // This topic's images only — an id from another topic is ignored — and their Files are
            // purged after commit.
            $removed = $topic->images()->whereKey($images->removals)->with('file')->get();
            File::disown(...$removed->pluck('file')->filter());
            $topic->images()->whereKey($removed->modelKeys())->delete();

            // Recheck the count under the lock: the request validated against the pre-lock state,
            // so a concurrent edit could leave too few slots.
            $used = $topic->images()->pluck('number')->all();
            $free = array_values(array_diff(range(1, PostImages::MAX_IMAGES), $used));
            if (count($images->additions) > count($free)) {
                throw new GroupTopicActionException(GroupTopicActionFailure::TooManyImages);
            }
            foreach ($images->additions as $index => $upload) {
                $file = $store($upload, 'groupTopic', (int) $topic->getKey());
                $topic->images()->create(['file_id' => $file->getKey(), 'number' => $free[$index]]);
            }

            return $removed->pluck('file')->filter()->values()->all();
        });

        foreach ($removedFiles as $file) {
            $file->delete();
        }

        SyncLinkCard::for($topic);

        return $topic;
    }
}
