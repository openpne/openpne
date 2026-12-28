<?php

declare(strict_types=1);

namespace App\Features\GroupTalk;

/**
 * What a member chose for one room (docs/internals/group-talk.md, "One room's notifications"). No
 * choice is null, not a case: the room then follows the member's notification settings. `label()`
 * and `description()` return translation keys.
 */
enum TalkNotifyLevel: string
{
    case All = 'all';

    case Mentions = 'mentions';

    case None = 'none';

    /** Out of the nav badge, and no notice of a message or a reaction. */
    public function isQuiet(): bool
    {
        return $this !== self::All;
    }

    public function label(): string
    {
        return match ($this) {
            self::All => 'Every message',
            self::Mentions => 'Only mentions and replies',
            self::None => 'None',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::All => 'Every message here is notified, whatever your notification settings say.',
            self::Mentions => 'You are notified only when mentioned or replied to, and this %community% is not counted in the badge.',
            self::None => 'Nothing is notified, not even a mention or a reply, and this %community% is not counted in the badge.',
        };
    }

    /** Beside the option of no choice. */
    public static function defaultDescription(bool $newMessagesNotified): string
    {
        return $newMessagesNotified
            ? 'Follows your notification settings, which now notify you of new messages.'
            : 'Follows your notification settings, which now do not notify you of new messages.';
    }
}
