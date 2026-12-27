<?php

declare(strict_types=1);

namespace App\Notifications\Member;

use App\Models\Member;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Notification as Notifications;

/** On a site that sends no mail, what the administrator's address would have been told. */
class AdministratorNoticeNotification extends Notification
{
    public const string KIND = 'administrator_notice';

    /** @param  'member_withdrew'|'seats_requested'  $reason */
    private function __construct(private readonly string $reason, private readonly ?int $memberId = null, private readonly ?string $name = null) {}

    public static function memberWithdrew(int $memberId, string $name): void
    {
        Notifications::send(self::administrators()->get(), new self('member_withdrew', $memberId, $name));
    }

    /** Once until it is read, since anyone can ask, again and again. */
    public static function seatsRequested(): void
    {
        $asked = new self('seats_requested');
        self::administrators()->get()
            ->reject(static fn (Member $member): bool => $member->unreadNotifications()->where('type', self::class)->get()
                ->contains(static fn ($row): bool => ($row->data['reason'] ?? null) === $asked->reason))
            ->each(static fn (Member $member) => $member->notify($asked));
    }

    /** @return Builder<Member> */
    private static function administrators(): Builder
    {
        return Member::query()->whereNotNull('admin_granted_at')->whereNull('owner_member_id')->where('is_login_rejected', false);
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array{kind: string, reason: string, member_id: int|null, name: string|null} */
    public function toArray(object $notifiable): array
    {
        return ['kind' => self::KIND, 'reason' => $this->reason, 'member_id' => $this->memberId, 'name' => $this->name];
    }
}
