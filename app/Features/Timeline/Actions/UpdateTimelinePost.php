<?php

declare(strict_types=1);

namespace App\Features\Timeline\Actions;

use App\Features\Stickers\WordSticker;
use App\Features\Timeline\HashtagParser;
use App\Features\Timeline\TimelineThreadLock;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\EditedBody;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

class UpdateTimelinePost
{
    public function __construct(private readonly ResolveEditedMentions $mentions) {}

    /**
     * The caller gates who may edit. The words alone change, and nobody is notified, a member the edit
     * newly mentions included (docs/internals/timeline.md, "Editing").
     *
     * @param  list<array{member_id: int, offset: int, length: int}>  $mentions  the picker's selection, not yet resolved against $body
     */
    public function __invoke(Member $author, TimelinePost $post, string $body, array $mentions = []): TimelinePost
    {
        return DB::transaction(function () use ($author, $post, $body, $mentions): TimelinePost {
            $this->mentions->holdMembers($mentions);
            if (! TimelineThreadLock::hold($post)) {
                throw (new ModelNotFoundException)->setModel(TimelinePost::class, [$post->getKey()]);
            }
            $post = TimelinePost::findOrFail($post->getKey());

            $resolved = ($this->mentions)($author, $post, $body, $mentions);
            $mentionsChanged = $this->mentions->differ($post, $resolved);

            if ($post->body === $body && ! $mentionsChanged) {
                return $post;
            }

            if (! WordSticker::fits($body)) {
                $post->sticker = null;
            }
            EditedBody::write($post, $body);

            $post->mentions()->delete();
            $post->mentions()->createMany($resolved);
            $post->tags()->delete();
            // After resolution, because a mention wins any range the two would both claim.
            $post->tags()->createMany(HashtagParser::parse($body, $resolved));

            return $post->unsetRelations();
        }, attempts: 3);
    }
}
