<?php

declare(strict_types=1);

namespace App\Features\GroupTalk;

use App\Support\BodyText;
use App\Support\Feature;
use Carbon\CarbonImmutable;
use Illuminate\Support\HtmlString;
use Normalizer;

/**
 * The foot of a talk as pages/group/talk draws it, where a talk opens. Its rows hang from the foot, so whatever is
 * left out can only be missing above them (docs/internals/first-screen.md).
 */
final class TalkFirstScreen
{
    /** More than a phone or a tablet held upright can show. */
    private const int ROWS = 30;

    /** resources/js/lib/chat/message-grouping.ts */
    private const int RUN_SECONDS = 7 * 60;

    /** resources/js/pages/group/calendar/from-message.ts reads so far. */
    private const int READ = 400;

    /** @param  array<string, mixed>  $props */
    public function draw(array $props, string $url): ?HtmlString
    {
        $messages = $props['page']['messages'];
        if (! $props['canPost'] || $props['anchor'] !== null || $props['page']['hasNewer'] || $messages === []) {
            return null;
        }

        $rows = $this->rows($messages, $props);
        $from = 0;
        foreach ($rows as $index => $row) {
            if (self::isOfUnknownHeight($row['message'], $props['canAddToCalendar'])) {
                $from = $index + 1;
            } elseif ($row['unread'] && isset($props['unreadDigest'])) {
                // The digest stands over this row, inside what separates it.
                $from = $index;
                $rows[$index]['day'] = null;
                $rows[$index]['unread'] = false;
            }
        }
        if (! isset($rows[$from]) || ($from > 0 && ! $props['page']['hasOlder'])) {
            // Without its beginning, a talk short enough to stand at the top would be drawn at the wrong place.
            return null;
        }

        return new HtmlString(view('first-screen.talk', [
            'props' => $props,
            'path' => $url,
            'cut' => $from > 0,
            'rows' => array_slice($rows, max($from, count($rows) - self::ROWS)),
            'hint' => ! $props['page']['hasOlder'] && $props['rowActionsHint'] === 'shown' && $props['reactionVocabulary'] !== [],
        ])->render());
    }

    /**
     * What stands above each message, and whether it goes on with the turn of the one before.
     *
     * @param  list<array<string, mixed>>  $messages
     * @param  array<string, mixed>  $props
     * @return list<array{message: array<string, mixed>, at: CarbonImmutable, day: ?string, unread: bool, grouped: bool}>
     */
    private function rows(array $messages, array $props): array
    {
        $snapshot = $props['talkUnreadSnapshot'];
        $read = $snapshot === null || $snapshot['count'] === 0 ? null : self::position($snapshot['readThrough']['at'], $snapshot['readThrough']['id']);
        $rows = [];
        $previous = null;
        foreach ($messages as $index => $message) {
            $at = CarbonImmutable::parse($message['createdAt'])->setTimezone(config('app.timezone'));
            $opensDay = $previous === null || ! $previous['at']->isSameDay($at);
            $unread = false;
            if ($read !== null && self::position($message['createdAt'], $message['id']) > $read) {
                // Atop a page that has more before it, the line is not drawn at all.
                $unread = $index > 0 || ! $props['page']['hasOlder'];
                $read = null;
            }
            $seconds = $previous === null ? -1 : $previous['at']->diffInSeconds($at);
            $rows[] = $previous = [
                'message' => $message,
                'at' => $at,
                'day' => $opensDay ? self::day($at) : null,
                'unread' => $unread,
                'grouped' => ! $opensDay && ! $unread && $message['inReplyTo'] === null && $message['author'] !== null
                    && ($previous['message']['author']['id'] ?? null) === $message['author']['id'] && $seconds >= 0 && $seconds <= self::RUN_SECONDS,
            ];
        }

        return $rows;
    }

    /** @return array{int, int} */
    private static function position(string $at, int $id): array
    {
        return [(int) CarbonImmutable::parse($at)->getPreciseTimestamp(3), $id];
    }

    private static function day(CarbonImmutable $at): string
    {
        $now = CarbonImmutable::now(config('app.timezone'));
        $ja = app()->getLocale() === 'ja';

        return match (true) {
            $at->isSameDay($now) => __('Today'),
            $at->isSameDay($now->subDay()) => __('Yesterday'),
            default => $at->locale($ja ? 'ja' : 'en')->isoFormat(($ja ? ['M月D日(dd)', 'YYYY年M月D日(dd)'] : ['ddd, MMMM D', 'ddd, MMMM D, YYYY'])[$at->year === $now->year ? 0 : 1]),
        };
    }

    /**
     * Whether only React knows how tall the message is.
     *
     * @param  array<string, mixed>  $message
     */
    private static function isOfUnknownHeight(array $message, bool $canAddToCalendar): bool
    {
        return $message['sticker'] !== null
            || $message['poll'] !== null
            || $message['linkedPoll'] !== null
            || $message['videos'] !== []
            || $message['files'] !== []
            || $message['calendarEntry'] !== null
            || $message['keptTopics'] !== []
            || ($message['linkCardControl']['hidden'] ?? false)
            || array_filter($message['images'], static fn (array $image): bool => count($message['images']) === 1 && ! ($image['width'] && $image['height'])) !== []
            || ($message['stickerPicture'] !== null && ! ($message['stickerPicture']['width'] && $message['stickerPicture']['height']))
            || ($canAddToCalendar && self::mayNameADay($message['body'], CarbonImmutable::parse($message['createdAt'])->setTimezone(config('app.timezone'))->startOfDay()));
    }

    /**
     * Whatever draftFrom() may offer to put in the calendar, with a button under the message, and more: a day still to
     * come, with a time or a month.
     */
    private static function mayNameADay(string $body, CarbonImmutable $written): bool
    {
        $words = mb_substr((string) preg_replace('~https?://\S+~u', ' ', $body), 0, self::READ);
        $words = Normalizer::normalize($words, Normalizer::NFKC) ?: $words;
        if (preg_match('~\d\s*(?:[:時月/]|[ap]\.?m)~iu', $words) !== 1 || preg_match('~中止|延期|キャンセル|無理|cancel|postpone~iu', $words) === 1) {
            return false;
        }

        if (preg_match('~\d\s*[月/]\s*\d|[日間]後~u', $words) === 1) {
            return true;
        }

        // A day without its month is the next one of its name, counted from when it was written.
        preg_match_all('~([日月火水木金土])\s*曜~u', $words, $weekdays);
        $ahead = max(
            preg_match('~\d\s*日~u', $words) === 1 ? 32 : 0,
            str_contains($words, '週') ? 21 : 0,
            preg_match('~明後日|あさって~u', $words) === 1 ? 2 : 0,
            preg_match('~明日|あした~u', $words) === 1 ? 1 : 0,
            ...array_map(static fn (string $day): int => (mb_strpos('日月火水木金土', $day) - $written->dayOfWeek + 7) % 7, $weekdays[1]),
        );

        return $written->addDays($ahead)->isAfter(CarbonImmutable::now(config('app.timezone')));
    }

    /** @param  array<string, mixed>  $message */
    public static function body(array $message): HtmlString
    {
        $html = '';
        $end = 0;
        foreach ($message['mentions'] as $mention) {
            $html .= self::words(mb_substr($message['body'], $end, $mention['offset'] - $end))
                .'<a href="/member/'.$mention['memberId'].'" class="text-link underline">'.e(mb_substr($message['body'], $mention['offset'], $mention['length'])).'</a>';
            $end = $mention['offset'] + $mention['length'];
        }

        return new HtmlString($html.self::words(mb_substr($message['body'], $end)));
    }

    /** As UserText: the paragraph keeps the line breaks, so none is written twice. */
    private static function words(string $text): string
    {
        return str_replace(['<br />', '<a href='], ['', '<a class="break-all text-link underline" href='], BodyText::render($text)->toHtml());
    }

    /**
     * resources/js/lib/image-sources.ts, fitSrcSet() and fitFallbackUrl()
     *
     * @param  list<array{url: string, box: int}>  $sources
     * @return array{src: string, srcset: string}
     */
    public static function fit(array $sources, ?int $width, ?int $height): array
    {
        $widths = [];
        foreach ($width && $height ? $sources : [] as $source) {
            $widths[max(1, (int) round($width * min(1, $source['box'] / $width, $source['box'] / $height)))] ??= $source['url'];
        }

        return [
            'src' => $sources[intdiv(count($sources), 2)]['url'] ?? '',
            'srcset' => implode(', ', array_map(static fn (string $url, int $wide): string => "{$url} {$wide}w", $widths, array_keys($widths))),
        ];
    }

    /** @param  array<string, mixed>  $props */
    public static function takesPoll(array $props): bool
    {
        return $props['enabledFeatures'][Feature::Polls->value] ?? false;
    }
}
