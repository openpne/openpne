<?php

declare(strict_types=1);

namespace App\Features\Home\Data;

use App\Models\Diary;
use App\Models\GroupEvent;
use App\Models\GroupTopic;
use App\Models\TimelinePost;
use Carbon\CarbonImmutable;

/** A story from years ago, as one member may read it. */
final readonly class OnThisDayStory
{
    public function __construct(
        public HydratedItem $item,
        /** The day it was written, or an event was held. */
        public CarbonImmutable $day,
        public int $years,
        /** Whether the reader may take it off the front page for everyone. */
        public bool $mayOmit,
    ) {}

    public function source(): Diary|TimelinePost|GroupTopic|GroupEvent
    {
        /** @var Diary|TimelinePost|GroupTopic|GroupEvent */
        return $this->item->source;
    }
}
