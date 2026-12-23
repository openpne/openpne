<?php

declare(strict_types=1);

namespace App\Notifications\Settings;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who among one chunk of a broadcast's audience switched its kinds off, read in one query. Everyone
 * absent counts as on, so it answers only for kinds that default to on for both channels
 * (docs/internals/notifications.md, "Broadcast fan-out").
 */
final class OptedOutMembers
{
    /** @param  array<string, array<string, array<int, true>>>  $rows  [kind][channel][member_id] */
    private function __construct(private readonly array $rows) {}

    /**
     * @param  Collection<int, int>  $memberIds
     * @param  list<NotificationKind>  $kinds
     */
    public static function among(Collection $memberIds, array $kinds): self
    {
        $rows = [];

        DB::table('member_notification_settings')
            ->whereIn('kind', array_column($kinds, 'value'))
            ->where('is_enabled', false)
            ->whereIntegerInRaw('member_id', $memberIds)
            ->get(['member_id', 'kind', 'channel'])
            ->each(function (object $row) use (&$rows): void {
                $rows[$row->kind][$row->channel][(int) $row->member_id] = true;
            });

        return new self($rows);
    }

    /**
     * The channels a member gets the notification on: each one that any of the kinds applying to them
     * is still on for. A member without an address gets the in-app feed row but never a mail.
     *
     * @param  list<NotificationKind>  $kinds
     * @return list<string>
     */
    public function channelsFor(int $memberId, array $kinds, bool $canMail): array
    {
        $wants = fn (NotificationChannel $channel): bool => array_any(
            $kinds,
            fn (NotificationKind $kind): bool => ! isset($this->rows[$kind->value][$channel->value][$memberId]),
        );

        $channels = [];
        if ($canMail && $wants(NotificationChannel::Mail)) {
            $channels[] = 'mail';
        }
        if ($wants(NotificationChannel::Web)) {
            $channels[] = 'database';
        }

        return $channels;
    }
}
