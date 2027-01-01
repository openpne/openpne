<?php

namespace App\Features\Diary\Actions;

use App\Features\Diary\Data\DiaryFormData;
use App\Features\Polls\PollDraft;
use App\Features\Post\Actions\WritePost;
use App\Files\ImageEdit;
use App\Models\Diary;
use App\Models\Member;
use App\Support\BodyFormat;
use Closure;

class UpdateDiary
{
    public function __construct(private readonly WritePost $write) {}

    /**
     * @param  DiaryFormData|Closure(Diary): DiaryFormData  $data  the whole form, or, for a change of a part of it, what
     *                                                             makes the whole from the diary as it is under the lock
     */
    public function __invoke(Member $actor, Diary $diary, DiaryFormData|Closure $data, ImageEdit $images, ?PollDraft $poll = null): void
    {
        $this->write->update($actor, $diary, $images, $poll, function (Diary $diary) use ($data): ?BodyFormat {
            $data = $data instanceof Closure ? $data($diary) : $data;
            $diary->fill(['title' => $data->title, 'body' => $data->body, 'visibility' => $data->visibility]);

            return $data->format;
        });
    }
}
