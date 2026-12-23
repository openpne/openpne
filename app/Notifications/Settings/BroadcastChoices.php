<?php

declare(strict_types=1);

namespace App\Notifications\Settings;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who among one chunk of a broadcast's audience chose otherwise than the kinds' defaults, read in one
 * query (docs/internals/notifications.md, "Broadcast fan-out").
 */
final class BroadcastChoices
{
    /**
     * @param  array<string, array<string, bool>>  $defaults  [kind][channel]
     * @param  array<string, array<string, array<int, true>>>  $differing  [kind][channel][member_id]
     */
    private function __construct(private readonly array $defaults, private readonly array $differing) {}

    /**
     * @param  Collection<int, int>  $memberIds
     * @param  list<NotificationKind>  $kinds
     */
    public static function among(Collection $memberIds, array $kinds): self
    {
        $defaults = [];
        foreach ($kinds as $kind) {
            foreach (NotificationChannel::cases() as $channel) {
                $defaults[$kind->value][$channel->value] = $kind->defaultEnabled($channel);
            }
        }

        $rows = [];

        DB::table('member_notification_settings')
            ->where(function (Builder $differs) use ($defaults): void {
                foreach ($defaults as $kind => $channels) {
                    foreach ($channels as $channel => $default) {
                        $differs->orWhere(fn (Builder $row) => $row->where('kind', $kind)->where('channel', $channel)->where('is_enabled', ! $default));
                    }
                }
            })
            ->whereIntegerInRaw('member_id', $memberIds)
            ->get(['member_id', 'kind', 'channel'])
            ->each(function (object $row) use (&$rows): void {
                $rows[$row->kind][$row->channel][(int) $row->member_id] = true;
            });

        return new self($defaults, $rows);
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
            fn (NotificationKind $kind): bool => $this->defaults[$kind->value][$channel->value] !== isset($this->differing[$kind->value][$channel->value][$memberId]),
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
