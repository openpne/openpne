<?php

declare(strict_types=1);

namespace App\Http\Requests\Timeline;

use App\Features\Timeline\TimelineAccess;
use App\Models\Member;
use App\Models\TimelinePost;

/** A post and a reply alike: the words and their mentions are all an edit changes. */
class UpdateTimelinePostRequest extends StoreReplyRequest
{
    /** Ahead of validation, whose answer would otherwise tell a stranger that the post exists. */
    public function authorize(): bool
    {
        $post = $this->route('timelinePost');
        $viewer = $this->user();
        abort_unless($post instanceof TimelinePost && $viewer instanceof Member && TimelineAccess::canEdit($viewer, $post), 404);

        return true;
    }

    protected function getRedirectUrl(): string
    {
        return route('timeline.edit', $this->route('timelinePost'));
    }
}
