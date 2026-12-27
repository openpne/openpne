<?php

declare(strict_types=1);

namespace App\Features\Diary;

use Carbon\CarbonImmutable;
use Illuminate\Support\HtmlString;

/** The head of a diary entry and its text as pages/diary/show.tsx draws them (docs/internals/first-screen.md). */
final class DiaryFirstScreen
{
    /** @param  array<string, mixed>  $props */
    public function draw(array $props, string $url): HtmlString
    {
        $diary = $props['diary'];
        $ja = app()->getLocale() === 'ja';

        return new HtmlString(view('first-screen.diary', [
            'props' => $props,
            'path' => $url,
            'diary' => $diary,
            'at' => CarbonImmutable::parse($diary['createdAt'])->setTimezone(config('app.timezone'))->locale($ja ? 'ja' : 'en')->isoFormat($ja ? 'YYYY年M月D日 HH:mm' : 'MMMM D, YYYY [at] HH:mm'),
            'runs' => self::runs($diary),
        ])->render());
    }

    /**
     * The text down to the first thing that stands in its place or whose height only React knows: a card, a video, a poll.
     *
     * @param  array<string, mixed>  $diary
     * @return list<array{body: string, bodyHtml: ?string}>
     */
    private static function runs(array $diary): array
    {
        if ($diary['bodyParts'] === null) {
            return [$diary];
        }
        $runs = [];
        foreach ($diary['bodyParts'] as $part) {
            if ($part['linkCard'] !== null || $part['linkCardControl'] !== null) {
                break;
            }
            if ($part['body'] !== '' || $part['bodyHtml'] !== null) {
                $runs[] = $part;
            }
            if ($part['videos'] !== [] || $part['linkedPoll'] !== null) {
                break;
            }
        }

        return $runs;
    }
}
