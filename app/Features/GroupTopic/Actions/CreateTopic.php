<?php

namespace App\Features\GroupTopic\Actions;

use App\Features\GroupTalk\TalkReactionVersion;
use App\Features\GroupTalk\TalkWriteLock;
use App\Features\GroupTopic\Data\GroupTopicFormData;
use App\Features\GroupTopic\Events\TopicPosted;
use App\Features\GroupTopic\Exceptions\GroupTopicActionException;
use App\Features\GroupTopic\Exceptions\GroupTopicActionFailure;
use App\Features\GroupTopic\GroupTopicAccess;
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

        $kept = $this->keptFrom($group, $data);

        $topic = $this->images->attach(
            'groupTopic',
            $images,
            // One instant for created_at and bumped_at: created_at is not fillable, so it is forced.
            persist: fn (): GroupTopic => tap($group->topics()->make([
                'member_id' => $author->getKey(),
                'name' => $data->name,
                'body' => $data->body,
                'format' => $data->format ?? BodyFormat::Plain,
            ])->forceFill(['created_at' => $now = now(), 'bumped_at' => $now, ...$kept]), function (GroupTopic $topic) use ($poll): void {
                $topic->save();
                CreatePoll::in($topic, $poll);
            }),
            relation: fn (GroupTopic $topic) => $topic->images(),
        );

        $this->tellTalk($topic);
        TopicPosted::dispatch($topic, $author);
        SyncLinkCard::for($topic);

        return $topic;
    }

    /**
     * Where in the group's own talk it came from. Another group's message, or one deleted meanwhile, is none.
     *
     * @return array{talk_from_id: int|null, talk_to_id: int|null}
     */
    private function keptFrom(Group $group, GroupTopicFormData $data): array
    {
        $ids = array_filter([$data->talkFromId, $data->talkToId]);
        $live = $ids === [] ? [] : GroupMessage::query()->where('group_id', $group->getKey())->whereKey($ids)->pluck('id')->all();

        return [
            'talk_from_id' => in_array($data->talkFromId, $live, true) ? $data->talkFromId : null,
            'talk_to_id' => in_array($data->talkToId, $live, true) ? $data->talkToId : null,
        ];
    }

    /** The message then names the topic on the open screens too. */
    private function tellTalk(GroupTopic $topic): void
    {
        $message = $topic->talk_to_id === null ? null : GroupMessage::query()->find($topic->talk_to_id);
        if ($message !== null) {
            DB::transaction(fn () => TalkWriteLock::hold($message) ? TalkReactionVersion::bump($message) : null, attempts: 3);
        }
    }
}
