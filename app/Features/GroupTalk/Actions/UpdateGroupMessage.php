<?php

declare(strict_types=1);

namespace App\Features\GroupTalk\Actions;

use App\Features\GroupTalk\Exceptions\GroupTalkActionException;
use App\Features\GroupTalk\Exceptions\GroupTalkActionFailure;
use App\Features\GroupTalk\GroupTalkPermissions;
use App\Features\GroupTalk\TalkReactionVersion;
use App\Features\GroupTalk\TalkWriteLock;
use App\Features\Stickers\WordSticker;
use App\Features\Timeline\Actions\ResolveEditedMentions;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\EditedBody;
use Illuminate\Support\Facades\DB;

class UpdateGroupMessage
{
    /** How far back from the newest message an answer quoting the edited one is re-sent; an older one waits for a reload. */
    public const QUOTES_REACH = 200;

    public function __construct(private readonly ResolveEditedMentions $mentions) {}

    /**
     * The words alone change, and nobody is notified, a member the edit newly mentions included
     * (docs/internals/group-talk.md, "Editing a message").
     *
     * @param  string  $body  normalized and bounded by the caller, as CreateGroupMessage's is
     * @param  list<array{member_id: int, offset: int, length: int}>  $mentions
     *
     * @throws GroupTalkActionException
     */
    public function __invoke(Member $author, GroupMessage $message, string $body, array $mentions = []): GroupMessage
    {
        $group = $message->group;
        if (! GroupTalkPermissions::for($group, $author)->canEdit($message)) {
            throw new GroupTalkActionException(GroupTalkActionFailure::CannotEdit);
        }

        $edited = DB::transaction(function () use ($author, $group, $message, $body, $mentions): GroupMessage {
            $this->mentions->holdMembers($mentions);
            if (! TalkWriteLock::hold($message)) {
                throw new GroupTalkActionException(GroupTalkActionFailure::UnknownMessage);
            }
            $message = GroupMessage::findOrFail($message->getKey());

            $resolved = ($this->mentions)($author, $message, $body, $mentions, $group);
            $mentionsChanged = $this->mentions->differ($message, $resolved);

            if ($message->body === $body && ! $mentionsChanged) {
                return $message;
            }

            if (! WordSticker::fits($body)) {
                $message->sticker = null;
            }
            EditedBody::write($message, $body);

            $message->mentions()->delete();
            $message->mentions()->createMany($resolved);

            TalkReactionVersion::bump($message);
            $this->bumpQuotes($message);

            return $message;
        }, attempts: 3);

        // After the commit, when a link to this site has its card.
        return GroupMessage::find($edited->getKey()) ?? $edited;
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
