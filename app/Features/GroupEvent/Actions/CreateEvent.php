<?php

namespace App\Features\GroupEvent\Actions;

use App\Features\GroupEvent\Data\GroupEventFormData;
use App\Features\GroupEvent\EventSlots;
use App\Features\Polls\PollDraft;
use App\Features\Post\Actions\WritePost;
use App\Features\Post\Exceptions\PostActionException;
use App\Features\Post\Exceptions\PostActionFailure;
use App\Features\Post\PostAccess;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\Member;
use App\Support\BodyFormat;
use Illuminate\Http\UploadedFile;

class CreateEvent
{
    public function __construct(private readonly WritePost $write) {}

    /**
     * @param  array<int, UploadedFile>  $images  attached images (slot 1..N), at most the upload cap
     */
    public function __invoke(Member $author, Group $group, GroupEventFormData $data, array $images = [], ?PollDraft $poll = null): GroupEvent
    {
        if (! PostAccess::canPost($group, $author)) {
            throw new PostActionException(PostActionFailure::CannotPost);
        }

        return $this->write->create($author, $group->events()->make([
            'member_id' => $author->getKey(),
            'name' => $data->name,
            'body' => $data->body,
            'open_date' => $data->open_date,
            'open_time' => $data->open_time ?: null,
            'open_date_comment' => $data->open_date_comment,
            'area' => $data->area,
            'application_deadline' => $data->application_deadline,
            'capacity' => $data->slots ? null : $data->capacity,
            'accepts_waiting' => $data->accepts_waiting ?? true,
            'format' => $data->format ?? BodyFormat::Plain,
        ]), $images, $poll, function (GroupEvent $event) use ($data): void {
            $event->save();
            EventSlots::save($event, $data->slots ?? []);
        });
    }
}
