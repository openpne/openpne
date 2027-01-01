<?php

namespace App\Features\Diary\Actions;

use App\Features\Diary\Data\DiaryFormData;
use App\Features\Polls\PollDraft;
use App\Features\Post\Actions\WritePost;
use App\Models\Diary;
use App\Models\Member;
use App\Support\BodyFormat;
use Illuminate\Http\UploadedFile;

class CreateDiary
{
    public function __construct(private readonly WritePost $write) {}

    /**
     * @param  array<int, UploadedFile>  $images  attached images (slot 1..N), at most the upload cap
     */
    public function __invoke(Member $author, DiaryFormData $data, array $images = [], ?PollDraft $poll = null): Diary
    {
        return $this->write->create($author, $author->diaries()->make([
            'title' => $data->title,
            'body' => $data->body,
            'visibility' => $data->visibility,
            'format' => $data->format ?? BodyFormat::Plain,
        ]), $images, $poll);
    }
}
