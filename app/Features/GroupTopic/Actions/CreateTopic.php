<?php

namespace App\Features\GroupTopic\Actions;

use App\Features\GroupTalk\TalkReactionVersion;
use App\Features\GroupTopic\Data\GroupTopicFormData;
use App\Features\GroupTopic\Events\TopicPosted;
use App\Features\GroupTopic\Exceptions\GroupTopicActionException;
use App\Features\GroupTopic\Exceptions\GroupTopicActionFailure;
use App\Features\GroupTopic\GroupTopicAccess;
use App\Features\Home\Data\SourceRef;
use App\Features\Home\LookBackOmissions;
use App\Features\Polls\Actions\CreatePoll;
use App\Features\Polls\PollDraft;
use App\Files\PostImages;
use App\Jobs\SyncLinkCard;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Support\BodyFormat;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class CreateTopic
{
    public function __construct(private readonly PostImages $images) {}

    /**
     * @param  array<int, UploadedFile>  $images  attached images (slot 1..N), at most the upload cap
     */
    public function __invoke(Member $author, Group $group, GroupTopicFormData $data, array $images = [], ?PollDraft $poll = null): GroupTopic
    {
        if (! GroupTopicAccess::canPostTopic($group, $author)) {
            throw new GroupTopicActionException(GroupTopicActionFailure::CannotPost);
        }

        $topic = $this->images->attach(
            'groupTopic',
            $images,
            // One instant for created_at and bumped_at: created_at is not fillable, so it is forced.
            persist: fn (): GroupTopic => tap($group->topics()->make([
                'member_id' => $author->getKey(),
                'name' => $data->name,
                'body' => $data->body,
                'format' => $data->format ?? BodyFormat::Plain,
            ])->forceFill(['created_at' => $now = now(), 'bumped_at' => $now]), function (GroupTopic $topic) use ($group, $data, $poll): void {
                $last = $this->keptFrom($group, $data, $topic);
                $topic->save();
                // Deleted while the form was open: as after a deletion later on (DeleteGroupMessage).
                if (array_filter([$data->talkFromId, $data->talkToId]) !== [] && ($topic->talk_from_id === null || $topic->talk_to_id === null)) {
                    LookBackOmissions::add(SourceRef::of($topic));
                }
                CreatePoll::in($topic, $poll);
                if ($last !== null) {
                    TalkReactionVersion::bump($last);
                }
            }),
            relation: fn (GroupTopic $topic) => $topic->images(),
        );

        TopicPosted::dispatch($topic, $author);
        SyncLinkCard::for($topic);

        return $topic;
    }

    /**
     * Where in the group's own talk it came from, in the order it was said. Another group's message, or one deleted
     * meanwhile, is none. Locks the group before the messages (docs/internals/group-talk.md, "One lock order"), so that none is
     * deleted between here and the insert.
     *
     * @return GroupMessage|null the last one, which now names the topic: the caller bumps its version
     */
    private function keptFrom(Group $group, GroupTopicFormData $data, GroupTopic $topic): ?GroupMessage
    {
        $ids = array_filter([$data->talkFromId, $data->talkToId]);
        if ($ids === []) {
            return null;
        }
        DB::table('groups')->where('id', $group->getKey())->lockForUpdate()->value('id');
        $live = GroupMessage::query()->where('group_id', $group->getKey())->whereKey($ids)
            ->orderBy('created_at')->orderBy('id')->lockForUpdate()->get(['id', 'group_id', 'created_at']);
        $both = $live->count() === count(array_unique($ids));
        $from = $both ? $live->first() : $live->find($data->talkFromId);
        $to = $both ? $live->last() : $live->find($data->talkToId);
        $topic->forceFill(['talk_from_id' => $from?->getKey(), 'talk_to_id' => $to?->getKey()]);

        return $to;
    }
}
