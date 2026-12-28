<?php

declare(strict_types=1);

namespace App\Notifications\GroupTodo;

use App\Features\GroupTodo\TodoRules;
use App\Models\Member;
use App\Models\Todo;
use App\Models\TodoList;
use App\Notifications\Concerns\GatedByFeature;
use App\Notifications\FeatureNotification;
use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use App\Support\Feature;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/** No mail: a list shared out among a group would fill mailboxes. A block does not stop it, as they are counted on to do it. */
class PutInChargeNotification extends Notification implements FeatureNotification, ShouldQueue
{
    use GatedByFeature {
        shouldSend as private featureShouldSend;
    }
    use Queueable;

    public const KIND = 'group_todo_put_in_charge';

    /** The reason of a row that stands for more than one. */
    public const SEVERAL = 'several';

    /** @param  non-empty-list<int>  $todoIds */
    public function __construct(
        public readonly array $todoIds,
        public readonly int $groupId,
        public readonly int $byId,
    ) {}

    public static function feature(): Feature
    {
        return Feature::GroupTodo;
    }

    /** What was done, deleted or given to somebody else since, or whose group they left, is not told. */
    public function shouldSend(Member $notifiable, string $channel): bool
    {
        return $this->featureShouldSend($notifiable, $channel)
            && $this->standing($notifiable) !== [];
    }

    /**
     * Whether the row is still true, asked again before the push. One that stands for several names only the first of them.
     *
     * @param  array<string, mixed>  $data
     */
    public static function stillTells(Member $notifiable, array $data): bool
    {
        return ($data['reason'] ?? null) === self::SEVERAL
            || self::inChargeOf($notifiable, [(int) ($data['todo_id'] ?? 0)], (int) ($data['group_id'] ?? 0)) !== [];
    }

    /** @return list<string> */
    public function via(Member $notifiable): array
    {
        return $notifiable->wantsNotification(NotificationKind::GroupTodoPutInCharge, NotificationChannel::Web) ? ['database'] : [];
    }

    /** @return array<string, mixed> */
    public function toArray(Member $notifiable): array
    {
        $standing = $this->standing($notifiable);

        return [
            'kind' => self::KIND,
            'todo_id' => $standing[0] ?? $this->todoIds[0],
            'group_id' => $this->groupId,
            'by_id' => $this->byId,
            'reason' => count($standing) > 1 ? self::SEVERAL : null,
        ];
    }

    /** @return list<int> */
    private function standing(Member $notifiable): array
    {
        return self::inChargeOf($notifiable, $this->todoIds, $this->groupId);
    }

    /**
     * A plain list has nobody in charge, whatever its to-dos had before it was made one.
     *
     * @param  list<int>  $todoIds
     * @return list<int>
     */
    private static function inChargeOf(Member $member, array $todoIds, int $groupId): array
    {
        if (! TodoRules::isInGroup((int) $member->getKey(), $groupId)) {
            return [];
        }

        return Todo::query()->whereKey($todoIds)->where('assignee_id', $member->getKey())->whereNull('done_at')
            ->whereIn('todo_list_id', TodoList::query()->where('is_plain', false)->select('id'))
            ->orderBy('id')->pluck('id')->map(static fn (mixed $id): int => (int) $id)->values()->all();
    }
}
