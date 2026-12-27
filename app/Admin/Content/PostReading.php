<?php

declare(strict_types=1);

namespace App\Admin\Content;

use App\Features\Diary\DiaryTitle;
use App\Files\PostAttachments;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\File;
use App\Models\GroupEvent;
use App\Models\GroupEventMember;
use App\Models\GroupEventSlot;
use App\Models\GroupTopic;
use App\Models\Poll;
use App\Models\PollOption;
use App\Models\TimelinePost;
use App\Support\BodyFormat;
use App\Support\BodyRenderer;
use App\Support\Visibility;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** One post in full, to be read before it is judged. */
final class PostReading
{
    /** What a diary or a timeline post only its author can open holds reaches nobody else, so it is not shown to an administrator either; nor is what hangs on it. */
    public static function allows(Model $record): bool
    {
        $post = match (true) {
            $record instanceof DiaryComment => $record->diary,
            $record instanceof TimelinePost => $record->parent ?? $record,
            default => $record,
        };

        return ! $record instanceof GroupEventMember
            && ! (($post instanceof Diary || $post instanceof TimelinePost) && $post->visibility === Visibility::Private);
    }

    /**
     * As text, with each link's address written out: nothing in it can be pressed by mistake or fetched from another site.
     *
     * @return array{title: string|null, body: string, details: list<array{label: string, text: string}>, pictures: list<string>, files: list<array{name: string, url: string}>}
     */
    public static function of(Model $record): array
    {
        $attached = PostAttachments::partition($record->load('images.file')->getRelation('images')->sortBy('number')->values());
        $raw = static fn (File $file): string => route('admin.file.raw', ['file' => $file->getKey()]);
        $filesOf = static fn (string $kind): array => $attached[$kind]->pluck('file')->filter()->values()->all();

        return [
            // Null for a comment and a timeline post, which have none.
            'title' => match (true) {
                $record instanceof Diary => DiaryTitle::own($record) ?: __('Untitled'),
                $record instanceof GroupTopic, $record instanceof GroupEvent => Str::trim((string) $record->name) ?: __('Untitled'),
                default => null,
            },
            'body' => Str::trim(BodyRenderer::plainText($record->getAttribute('body'), $record->getAttribute('format') ?? BodyFormat::Plain)),
            'details' => self::details($record),
            'pictures' => array_map($raw, $filesOf('images')),
            'files' => array_map(static fn (File $file): array => [
                'name' => Str::trim((string) $file->original_filename) ?: $file->name,
                'url' => $raw($file).'?download=1',
            ], $filesOf('files')),
        ];
    }

    /**
     * What members wrote beside the body.
     *
     * @return list<array{label: string, text: string}>
     */
    private static function details(Model $record): array
    {
        $details = [];
        if ($record instanceof GroupEvent) {
            $note = Str::trim((string) $record->open_date_comment);
            $details[] = ['label' => __('Event Date'), 'text' => implode(' ', array_filter([
                $record->open_date?->format('Y-m-d'), $record->open_time, $note === '' ? null : "({$note})",
            ]))];
            $details[] = ['label' => __('Area'), 'text' => Str::trim((string) $record->area)];
            $details[] = ['label' => __('Slots'), 'text' => $record->slots->map(static fn (GroupEventSlot $slot): string => '- '.$slot->name)->implode("\n")];
        }
        $poll = Poll::query()->with('options')->whereMorphedTo('pollable', $record)->first();
        if ($poll !== null) {
            $details[] = ['label' => __('Poll'), 'text' => implode("\n", [
                $poll->question, ...$poll->options->map(static fn (PollOption $option): string => '- '.$option->label),
            ])];
        }

        return array_values(array_filter($details, static fn (array $detail): bool => $detail['text'] !== ''));
    }
}
