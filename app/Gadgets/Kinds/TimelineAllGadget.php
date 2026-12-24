<?php

declare(strict_types=1);

namespace App\Gadgets\Kinds;

/** The whole SNS's recent timeline (OpenPNE 3 timelineAll). */
class TimelineAllGadget extends TimelineListGadget
{
    public function name(): string
    {
        return 'timelineAll';
    }

    public function label(): string
    {
        return __('%Activity%, whole SNS');
    }

    public function description(): string
    {
        return __('The %activity% of every member, where members post, reply and read on to older posts.');
    }

    public function component(): string
    {
        return 'gadget.timeline-all';
    }

    public function partId(int $gadgetId): ?string
    {
        return 'homeAllTimeline_'.$gadgetId;
    }
}
