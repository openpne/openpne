<?php

declare(strict_types=1);

namespace App\Features\Post\Actions;

use App\Features\GroupTalk\TalkReactionVersion;
use App\Features\Post\Exceptions\PostActionException;
use App\Features\Post\Exceptions\PostActionFailure;
use App\Features\Post\PostAccess;
use App\Features\Post\PostKind;
use App\Features\Post\PostLock;
use App\Features\Stickers\WordSticker;
use App\Features\Timeline\Actions\ResolveEditedMentions;
use App\Features\Timeline\HashtagParser;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Models\Post;
use App\Support\EditedBody;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/** The words of a timeline post or a talk message, sent without a title. */
class EditWords
{
    /** How far back from the newest message an answer quoting the edited one is re-sent; an older one waits for a reload. */
    public const QUOTES_REACH = 200;

    public function __construct(private readonly ResolveEditedMentions $mentions) {}

    /**
     * The words alone change, and nobody is notified, a member the edit newly mentions included
     * (docs/internals/timeline.md, "Editing"; docs/internals/group-talk.md, "Editing a message").
     *
     * @param  string  $body  normalized and bounded by the caller
     * @param  list<array{member_id: int, offset: int, length: int}>  $mentions  the picker's selection, not yet resolved against $body
     *
     * @throws PostActionException
     * @throws ModelNotFoundException when it was deleted meanwhile
     */
    public function __invoke(Member $author, Post $post, string $body, array $mentions = []): Post
    {
        if (! PostAccess::canEdit($author, $post)) {
            throw new PostActionException(PostActionFailure::CannotEdit);
        }

        $edited = DB::transaction(function () use ($author, $post, $body, $mentions): Post {
            $this->mentions->holdMembers($mentions);
            if (! PostLock::hold($post)) {
                throw (new ModelNotFoundException)->setModel($post::class, [$post->getKey()]);
            }

            $stored = $post->newQuery()->findOrFail($post->getKey());
            $resolved = ($this->mentions)($author, $stored, $body, $mentions, $post::KIND === PostKind::Talk ? $post->group : null);
            if ($stored->body === $body && ! $this->mentions->differ($stored, $resolved)) {
                return $stored;
            }

            if (! WordSticker::fits($body)) {
                $stored->sticker = null;
            }
            EditedBody::write($stored, $body);
            $stored->mentions()->delete();
            $stored->mentions()->createMany($resolved);

            if ($stored instanceof GroupMessage) {
                TalkReactionVersion::bump($stored);
                $this->bumpQuotes($stored);
            } else {
                $stored->tags()->delete();
                // After resolution, because a mention wins any range the two would both claim.
                $stored->tags()->createMany(HashtagParser::parse($body, $resolved));
            }

            return $stored;
        }, attempts: 3);

        // After the commit, when a link to this site has its card.
        return $post->newQuery()->find($edited->getKey()) ?? $edited;
    }

    /** An answer draws the edited words in its header, so the screens holding it need it again too. */
    private function bumpQuotes(GroupMessage $message): void
    {
        GroupMessage::query()
            ->where('group_id', $message->group_id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::QUOTES_REACH)
            ->get(['id', 'group_id', 'in_reply_to_id'])
            ->filter(fn (GroupMessage $row): bool => (int) $row->in_reply_to_id === (int) $message->getKey())
            ->each(TalkReactionVersion::bump(...));
    }
}
