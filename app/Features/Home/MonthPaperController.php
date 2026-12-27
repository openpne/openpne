<?php

declare(strict_types=1);

namespace App\Features\Home;

use App\Features\Diary\DiaryTitle;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Home\Data\HydratedItem;
use App\Features\Home\Data\PaperStory;
use App\Features\Home\Queries\YearReview;
use App\Files\ImageLadder;
use App\Files\PostAttachments;
use App\Http\Controllers\Controller;
use App\Models\Diary;
use App\Models\GroupEvent;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\TimelinePost;
use App\Support\BodyRenderer;
use App\Support\Feature;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * A month of the site to print and hand out. An administrator's, as whoever prints it answers for where the paper goes.
 * Nothing is stored: each opening asks anew what may be on it.
 */
final class MonthPaperController extends Controller
{
    private const PICTURES = 3;

    public function __invoke(int $year, int $month, string $layout, YearReview $review): View
    {
        abort_unless($this->viewer()->canAccessAdmin(), 404);
        $from = CarbonImmutable::now()->setDate($year, $month, 1)->startOfDay();
        // A month still going on would be printed twice.
        abort_unless($from->addMonth()->isPast(), 404);

        $stories = array_map($this->story(...), $review->forPaper($this->viewer(), $from));
        abort_if($stories === [], 404);
        // Where everything is said in one place, its name beside each says nothing.
        $inOnePlace = count(array_unique(array_filter(array_column($stories, 'group')))) < 2;

        return view("home.paper.$layout", [
            'month' => $from,
            'stories' => $stories,
            'placed' => ! $inOnePlace,
            'coming' => $this->coming($from->addMonth()),
            'printed' => CarbonImmutable::now(),
        ]);
    }

    private function story(HydratedItem $item): PaperStory
    {
        /** @var Diary|TimelinePost|GroupTopic|GroupEvent|GroupMessage $source */
        $source = $item->source;
        $body = $source instanceof TimelinePost || $source instanceof GroupMessage ? (string) $source->body : BodyRenderer::plainText($source->body, $source->format);

        return new PaperStory(
            $source->getMorphClass(),
            match (true) {
                $source instanceof Diary => DiaryTitle::own($source),
                $source instanceof GroupTopic, $source instanceof GroupEvent => (string) $source->name,
                default => '',
            },
            array_values(array_filter(array_map(trim(...), preg_split('/\R/u', self::withoutAddresses($body)) ?: []), fn (string $line): bool => $line !== '')),
            (string) ($source instanceof GroupMessage ? $source->author : $source->member)?->name,
            $source instanceof Diary || $source instanceof TimelinePost ? '' : (string) $source->group->name,
            $source instanceof GroupEvent ? (string) $source->area : '',
            CarbonImmutable::parse($source instanceof GroupEvent ? $source->open_date : $source->created_at),
            PostAttachments::partition($source->images)['images']->take(self::PICTURES)->map(function ($slot): ?array {
                $image = ImageLadder::of($slot->file);

                // The largest rung: paper wants more dots than any screen.
                return $image['fitSources'] === [] ? null : ['url' => array_last($image['fitSources'])['url'], 'width' => $image['width'], 'height' => $image['height']];
            })->filter()->values()->all(),
            array_map(fn (array $line): array => ['name' => (string) ($line['author']['name'] ?? ''), 'text' => self::withoutAddresses($line['text']), 'before' => $line['before']], $item->extra['lines'] ?? []),
        );
    }

    /** Nobody follows a long address from paper; where it led says enough. */
    private static function withoutAddresses(string $text): string
    {
        return (string) preg_replace_callback('~\s*https?://([^/\s]+)[^\s　、。）」]*\s*~u', fn (array $m): string => "（{$m[1]} のページ）", $text);
    }

    /** @return Collection<int, GroupEvent> */
    private function coming(CarbonImmutable $month): Collection
    {
        return ! Feature::GroupEvent->enabled() ? collect() : GroupEvent::query()
            ->with('group')
            ->whereHas('group', fn (Builder $group) => $group->where('topic_read_access', TopicReadAccess::Everyone))
            ->where('open_date', '>=', $month->toDateString())
            ->where('open_date', '<', $month->addMonth()->toDateString())
            ->orderBy('open_date')->orderBy('open_time')->orderBy('id')
            ->limit(8)
            ->get();
    }
}
