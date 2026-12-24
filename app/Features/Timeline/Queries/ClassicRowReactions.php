<?php

namespace App\Features\Timeline\Queries;

use App\Features\Reactions\Queries\FriendReactors;
use App\Features\Reactions\Queries\ReactionAggregates;
use App\Features\Reactions\ReactionVocabulary;
use App\Models\Member;
use App\Models\TimelinePost;

class ClassicRowReactions
{
    public function __construct(private readonly ReactionAggregates $reactions, private readonly FriendReactors $friends) {}

    /**
     * Reads the replies each row already has loaded, so the caller loads them first.
     *
     * @param  iterable<TimelinePost>  $posts
     * @return array{timelineReactions: array<int, list<array{emoji: string, count: int, mine: bool}>>, timelineFriendReactors: array<int, list<array{id: int, name: string}>>, reactionVocabulary: list<array{emoji: string, effect: string, face?: array{name: string, color: string|null, textColor: string|null, imageUrl: string|null}}>}
     */
    public function __invoke(?Member $viewer, iterable $posts): array
    {
        if ($viewer === null) {
            return ['timelineReactions' => [], 'timelineFriendReactors' => [], 'reactionVocabulary' => []];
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
            'timelineFriendReactors' => ($this->friends)($viewer, TimelinePost::class, $ids),
            'reactionVocabulary' => ReactionVocabulary::offered(),
        ];
    }
}
