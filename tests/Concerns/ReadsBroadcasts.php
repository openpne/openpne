<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Models\Member;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/** What a broadcast told a member, under Notification::fake(): it sends its mails, and writes its feed rows itself. */
trait ReadsBroadcasts
{
    /**
     * @param  class-string  $class
     * @return list<string> a channel for each time it was used
     */
    private function channelsTold(Member $member, string $class): array
    {
        $sent = Notification::sent($member, $class)->count();
        $this->assertCount($sent, Notification::sent($member, $class, fn (object $notification, array $channels): bool => $channels === ['mail']), 'a broadcast sends nothing but mails');

        $rows = DB::table('notifications')
            ->where('notifiable_type', $member->getMorphClass())
            ->where('notifiable_id', $member->getKey())
            ->where('type', $class)
            ->count();

        return [...array_fill(0, $sent, 'mail'), ...array_fill(0, $rows, 'database')];
    }
}
