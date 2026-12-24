<?php

declare(strict_types=1);

namespace App\Admin\Dashboard;

use App\Admin\Members\MemberListScreen;
use App\Admin\Screen;
use App\Features\Member\RecoveryCodesPage;
use App\Models\Member;
use Filament\Support\Icons\Heroicon;
use Illuminate\Http\Request;

/** What the panel opens with. Its address is the panel's own; its operations are under `/admin/dashboard`. */
final class Dashboard extends Screen
{
    private const int RECENT_MEMBERS = 10;

    protected static int $navigationSort = -2;

    protected static Heroicon $navigationIcon = Heroicon::OutlinedHome;

    public static function getNavigationLabel(): string
    {
        return __('Dashboard');
    }

    public static function getNavigationGroup(): ?string
    {
        return null;
    }

    public static function getUrl(): string
    {
        return url('/admin');
    }

    public static function serves(string $path): bool
    {
        return $path === '';
    }

    /** @return array<string, mixed> */
    public function toProps(Request $request, Member $actor): array
    {
        return [
            ...$this->head(),
            'steps' => (new FirstSteps($actor))->toProps(),
            'secondFactor' => $this->secondFactor($request, $actor),
            'statistics' => app(Statistics::class)->toProps(),
            'recentMembers' => $this->recentMembers(),
        ];
    }

    /** @return array{lacks: 'factor'|'recovery-codes', url: string}|null what the administrator's own account lacks */
    private function secondFactor(Request $request, Member $actor): ?array
    {
        return match (true) {
            // The settings hub rather than one factor's page: either factor answers the prompt.
            ! $actor->holdsSecondFactor() => ['lacks' => 'factor', 'url' => route('member.config')],
            $actor->recoveryCodes() === [] => ['lacks' => 'recovery-codes', 'url' => RecoveryCodesPage::url($request)],
            default => null,
        };
    }

    /** @return list<array<string, mixed>> */
    private function recentMembers(): array
    {
        return Member::query()->orderByDesc('created_at')->orderByDesc('id')->limit(self::RECENT_MEMBERS)->get()
            ->map(static fn (Member $member): array => [
                'id' => (int) $member->getKey(),
                'name' => (string) $member->name,
                'email' => $member->email,
                'isLoginRejected' => (bool) $member->is_login_rejected,
                'createdAt' => $member->created_at?->format('Y-m-d H:i'),
                'url' => MemberListScreen::urlFor($member),
            ])->all();
    }
}
