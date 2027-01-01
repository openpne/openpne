<?php

declare(strict_types=1);

namespace App\Features\GroupTalk;

use App\Features\Post\PostScope;
use App\Models\GroupMessage;
use App\Models\Member;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/** What a member put aside to read later, theirs alone to see (docs/internals/group-talk.md, "Read later"). */
class SavedMessages
{
    public const PER_PAGE = 50;

    /** @var array<int, array<int, bool>> whether each message asked about is put aside, by member */
    private array $known = [];

    /**
     * The site's clock when a page was read or a message put aside, in milliseconds. A page of a later one than a press
     * already tells of it, and the browser goes by the page (resources/js/lib/saved-messages.ts).
     */
    public static function clock(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    /**
     * One read for all of a page's messages, before each is asked about.
     *
     * @param  list<int>  $messageIds
     */
    public function warm(Member $member, array $messageIds): void
    {
        if ($messageIds === []) {
            return;
        }
        $saved = DB::table('group_message_saves')->where('member_id', $member->getKey())->whereIntegerInRaw('group_message_id', $messageIds)
            ->pluck('group_message_id')->map(intval(...))->all();
        $this->known[(int) $member->getKey()] = array_fill_keys($saved, true) + array_fill_keys($messageIds, false) + ($this->known[(int) $member->getKey()] ?? []);
    }

    public function has(Member $member, GroupMessage $message): bool
    {
        [$memberId, $messageId] = [(int) $member->getKey(), (int) $message->getKey()];
        if (! isset($this->known[$memberId][$messageId])) {
            $this->warm($member, [$messageId]);
        }

        return $this->known[$memberId][$messageId];
    }

    public function save(Member $member, GroupMessage $message): void
    {
        DB::table('group_message_saves')->insertOrIgnore([
            'member_id' => $member->getKey(), 'group_message_id' => $message->getKey(), 'created_at' => now(),
        ]);
        $this->known = [];
    }

    public function forget(Member $member, GroupMessage $message): void
    {
        DB::table('group_message_saves')->where('member_id', $member->getKey())->where('group_message_id', $message->getKey())->delete();
        $this->known = [];
    }

    /**
     * Last put aside first, as `saved_id` names the place of each. A message of a talk the member may no longer read is
     * left out until they may.
     *
     * @param  int|null  $before  a `saved_id`: a page is what lies beyond it, so that taking messages out moves none past the reader
     * @return array{rows: Collection<int, GroupMessage>, next: int|null}
     */
    public function of(Member $member, ?int $before = null, int $perPage = self::PER_PAGE): array
    {
        $rows = GroupMessage::query()
            ->join('group_message_saves', 'group_message_saves.group_message_id', '=', 'group_messages.id')
            ->where('group_message_saves.member_id', $member->getKey())
            ->when($before !== null, fn (Builder $query) => $query->where('group_message_saves.id', '<', $before))
            ->whereHas('group', fn (Builder $groups) => PostScope::boards($groups, $member))
            ->orderByDesc('group_message_saves.id')
            ->select(['group_messages.*', 'group_message_saves.id as saved_id'])
            ->withExists(['pictures', 'images'])
            ->with(['author.avatar.file', 'group'])
            ->limit($perPage + 1)
            ->get();
        $page = $rows->take($perPage)->values();

        return ['rows' => $page, 'next' => $rows->count() > $perPage ? (int) $page->last()->getAttribute('saved_id') : null];
    }
}
