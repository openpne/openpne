<?php

declare(strict_types=1);

namespace App\Admin\Dashboard;

use App\Admin\AdminApp;
use App\Admin\AiProposals\ProposalsScreen;
use App\Admin\Content\ContentKind;
use App\Admin\Content\ContentScreen;
use App\Admin\Groups\GroupListScreen;
use App\Admin\Members\MemberListScreen;
use App\Admin\Settings\Screens\RegistrationSettings;
use App\Features\AiAccount\AiAccountSettings;
use App\Features\Auth\CapacityState;
use App\Features\Auth\MemberCapacity;
use App\Features\Auth\RegistrationMode;
use App\Models\Diary;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Message volume and any 1:1 communication metric are deliberately omitted (OpenPNE's privacy stance).
 * Members and AI accounts are counted apart, as the host's two caps are.
 */
final class Statistics
{
    public function __construct(private readonly MemberCapacity $members, private readonly AiAccountSettings $aiAccounts) {}

    /** @return list<array{label: string, value: string, note: string|null, tone: 'low'|'bad'|null, screen: array{label: string, url: string, inApp: bool}|null}> */
    public function toProps(): array
    {
        return array_values(array_filter([
            self::proposals(),
            $this->memberCount(),
            $this->aiAccountCount(),
            self::thisMonth(__('New members this month'), Member::query()->whereNull('owner_member_id'), MemberListScreen::class),
            self::thisMonth(__('%Diaries% this month'), Diary::query(), ContentScreen::class, ContentScreen::urlFor(ContentKind::Diaries)),
            self::statistic(__('%Communities%'), number_format(Group::query()->count()), screen: GroupListScreen::class),
            self::statistic(
                __('Active %communities% (last 30 days)'),
                number_format(self::activeGroupCount(now()->subDays(30))),
                __('%Topics%, events, comments, or talk in the last 30 days'),
            ),
            $this->registrationMode(),
        ]));
    }

    /**
     * Topics and events by bumped_at, so a fresh comment on an old thread counts as activity and an edit does
     * not. Talk by each group's newest message, which MySQL finds with one step into an index per group; an EXISTS
     * or a LIMIT 1 for each group made it read every message there is.
     */
    public static function activeGroupCount(CarbonInterface $since): int
    {
        return GroupTopic::query()->where('bumped_at', '>=', $since)->distinct()->pluck('group_id')
            ->merge(GroupEvent::query()->where('bumped_at', '>=', $since)->distinct()->pluck('group_id'))
            ->merge(GroupMessage::query()->groupBy('group_id')->havingRaw('max(created_at) >= ?', [$since])->pluck('group_id'))
            ->unique()
            ->count();
    }

    /** @return array<string, mixed>|null only while some wait: the site tells administrators of them nowhere else */
    private static function proposals(): ?array
    {
        $waiting = ProposalsScreen::badge();

        return $waiting === 0 ? null : self::statistic(__('Proposals by AI'), number_format($waiting), __('Waiting for an answer'), 'low', ProposalsScreen::class);
    }

    /** @return array<string, mixed> */
    private function memberCount(): array
    {
        $limit = $this->members->limit();
        if ($limit === null) {
            return self::statistic(__('Member count'), number_format($this->members->members()), screen: MemberListScreen::class);
        }

        $state = $this->members->state();
        $pending = $this->members->pending();

        return self::statistic(
            __('Member count'),
            number_format($this->members->members()).' / '.number_format($limit),
            match ($state) {
                CapacityState::Over => __('Over capacity'),
                CapacityState::Full => __('At capacity'),
                default => self::left((int) $this->members->remaining()),
            }.' · '.($pending === 1 ? __('1 invited') : __(':count invited', ['count' => $pending])),
            match ($state) {
                CapacityState::Over, CapacityState::Full => 'bad',
                CapacityState::Low => 'low',
                default => null,
            },
            MemberListScreen::class,
        );
    }

    /** @return array<string, mixed>|null */
    private function aiAccountCount(): ?array
    {
        $inUse = $this->aiAccounts->inUse();
        $capacity = $this->aiAccounts->capacity();
        if ($capacity === null) {
            return $this->aiAccounts->enabled() || $inUse > 0 ? self::statistic(__('AI accounts'), number_format($inUse)) : null;
        }
        $full = $inUse >= $capacity;

        return self::statistic(
            __('AI accounts'),
            number_format($inUse).' / '.number_format($capacity),
            $full ? __('At capacity') : self::left($capacity - $inUse),
            $full ? 'bad' : null,
        );
    }

    /**
     * Closed is the one that stands out: registration left suspended unnoticed is the costly mistake.
     *
     * @return array<string, mixed>
     */
    private function registrationMode(): array
    {
        $mode = RegistrationMode::current();

        return self::statistic(
            SnsSettingKey::RegistrationMode->label(),
            __($mode->label()),
            __('Who may create an account'),
            $mode === RegistrationMode::Closed ? 'bad' : null,
            RegistrationSettings::class,
        );
    }

    private static function left(int $count): string
    {
        return $count === 1 ? __('1 left') : __(':count left', ['count' => $count]);
    }

    /**
     * @param  Builder<*>  $query
     * @param  class-string  $screen
     * @return array<string, mixed>
     */
    private static function thisMonth(string $label, Builder $query, string $screen, ?string $url = null): array
    {
        $month = now()->startOfMonth();
        $now = (clone $query)->where('created_at', '>=', $month)->count();
        $change = $now - (clone $query)->where('created_at', '>=', $month->copy()->subMonthNoOverflow())->where('created_at', '<', $month)->count();

        return self::statistic(
            $label,
            number_format($now),
            ($change > 0 ? '+' : '').number_format($change).' '.__('vs last month'),
            screen: $screen,
            url: $url,
        );
    }

    /**
     * @param  'low'|'bad'|null  $tone
     * @param  class-string|null  $screen
     * @param  string|null  $url  a place on that screen
     * @return array<string, mixed>
     */
    private static function statistic(string $label, string $value, ?string $note = null, ?string $tone = null, ?string $screen = null, ?string $url = null): array
    {
        $link = $screen === null ? null : AdminApp::link($screen);

        return [
            'label' => $label,
            'value' => $value,
            'note' => $note,
            'tone' => $tone,
            'screen' => $link !== null && $url !== null ? [...$link, 'url' => $url] : $link,
        ];
    }
}
