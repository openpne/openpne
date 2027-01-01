<?php

namespace App\Features\GroupTopic\Actions;

use App\Features\GroupTalk\TalkReactionVersion;
use App\Features\GroupTopic\Data\GroupTopicFormData;
use App\Features\Polls\PollDraft;
use App\Features\Post\Actions\WritePost;
use App\Features\Post\PostLock;
use App\Files\ImageEdit;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Support\BodyFormat;
use Closure;

class UpdateTopic
{
    public function __construct(private readonly WritePost $write) {}

    /**
     * @param  GroupTopicFormData|Closure(GroupTopic): GroupTopicFormData  $data  the whole form, or, for a change of a part
     *                                                                            of it, what makes the whole from the topic as it is under the lock
     */
    public function __invoke(Member $actor, GroupTopic $topic, GroupTopicFormData|Closure $data, ImageEdit $images, ?PollDraft $poll = null): GroupTopic
    {
        $said = $topic->talkTo()->first();
        $shown = $renamed = false;

        $this->write->update($actor, $topic, $images, $poll, function (GroupTopic $topic) use ($data, &$renamed): ?BodyFormat {
            $data = $data instanceof Closure ? $data($topic) : $data;
            $topic->fill(['name' => $data->name, 'body' => $data->body]);
            $renamed = $topic->isDirty('name');

            return $data->format;
        }, saved: function () use ($said, &$shown, &$renamed): void {
            if ($shown && $renamed) {
                TalkReactionVersion::bump($said);
            }
        }, first: function () use ($said, &$shown): void {
            // Before the topic's own lock, as the deletion of a message goes on to the topics made of it.
            $shown = $said !== null && PostLock::hold($said);
        });

        return $topic;
    }
}
