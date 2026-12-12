<?php

namespace App\Features\Timeline\Queries;

use App\Features\Reactions\Queries\ReactionAggregates;
use App\Features\Reactions\ReactionVocabulary;
use App\Models\Member;
use App\Models\TimelinePost;

/** The view data `timeline._post` and `timeline._reply` draw their reaction boxes from, read once for the page. */
class ClassicRowReactions
{
    public function __construct(private readonly ReactionAggregates $reactions) {}

    /**
     * Reads the replies each row already has loaded, so the caller loads them first.
     *
     * @param  iterable<TimelinePost>  $posts
     * @return array{timelineReactions: array<int, list<array{emoji: string, count: int, mine: bool}>>, reactionVocabulary: list<string>}
     */
    public function __invoke(?Member $viewer, iterable $posts): array
    {
        if ($viewer === null) {
            return ['timelineReactions' => [], 'reactionVocabulary' => []];
        }

        $ids = [];
        foreach ($posts as $post) {
            $ids[] = (int) $post->getKey();
            foreach (['recentReplies', 'replies'] as $relation) {
                if ($post->relationLoaded($relation)) {
                    foreach ($post->getRelation($relation) as $reply) {
                        $ids[] = (int) $reply->getKey();
                    }
                }
            }
        }

        return [
            'timelineReactions' => ($this->reactions)($viewer, TimelinePost::class, $ids),
            'reactionVocabulary' => ReactionVocabulary::offered(),
        ];
    }
}
