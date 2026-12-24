<?php

namespace App\Features\Diary\Actions;

use App\Features\Diary\Data\DiaryFormData;
use App\Features\Diary\Events\DiaryPosted;
use App\Features\Polls\Actions\CreatePoll;
use App\Features\Polls\PollDraft;
use App\Files\PostImages;
use App\Jobs\SyncLinkCard;
use App\Models\Diary;
use App\Models\Member;
use App\Support\BodyFormat;
use Illuminate\Http\UploadedFile;

class CreateDiary
{
    public function __construct(private readonly PostImages $images) {}

    /**
     * @param  array<int, UploadedFile>  $images  attached images (slot 1..N), at most the upload cap
     */
    public function __invoke(Member $author, DiaryFormData $data, array $images = [], ?PollDraft $poll = null): Diary
    {
        $diary = $this->images->attach(
            'diary',
            $images,
            persist: fn (): Diary => tap($author->diaries()->create([
                'title' => $data->title,
                'body' => $data->body,
                'visibility' => $data->visibility,
                'format' => $data->format ?? BodyFormat::Plain,
            ]), fn (Diary $diary) => CreatePoll::in($diary, $poll)),
            relation: fn (Diary $diary) => $diary->images(),
        );

        DiaryPosted::dispatch($diary, $author);
        SyncLinkCard::for($diary);

        return $diary;
    }
}
