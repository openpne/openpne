<?php

declare(strict_types=1);

namespace App\Admin\Members;

use App\Admin\Lists\PendingRegistrationLinks;
use App\Admin\Screen;
use App\Admin\Settings\Screens\RegistrationSettings;
use App\Features\Auth\MemberCapacity;
use App\Features\Auth\RegistrationMode;
use App\Models\InviteLink;
use App\SiteCheck\SettingsCheck;
use App\SiteCheck\Verdict;
use App\Support\SiteMail;
use Illuminate\Http\Request;

/** OpenPNE 3 pc_backend member/invite. */
final class InviteMembers extends Screen
{
    /** How many links are revoked at once. */
    public const int MAX_SELECTED = 100;

    /** Flashed: the lines of the last send that were not mailed and can be put right. */
    public const string UNSENT = 'admin_invites_unsent';

    protected static int $navigationSort = 2;

    public static function getNavigationLabel(): string
    {
        return __('Member invites');
    }

    public static function getNavigationGroup(): string
    {
        return __('Members');
    }

    public static function canAccess(): bool
    {
        return RegistrationMode::current()->allowsAdminInvite();
    }

    public function links(): array
    {
        return [RegistrationSettings::class];
    }

    /** @return array<string, mixed> */
    public function toProps(Request $request): array
    {
        return [
            ...$this->head(),
            'mail' => SiteMail::enabled(),
            'inviteUrl' => route('member.invite'),
            'full' => app(MemberCapacity::class)->isFull(),
            'list' => (new PendingRegistrationLinks)->toProps($request),
            'mailIsSent' => app(SettingsCheck::class)->mail()->verdict === Verdict::Ok,
            'linkHours' => (int) config('openpne.registration.token_ttl_minutes') / 60,
            'maxSelected' => self::MAX_SELECTED,
            'inviteLinks' => $this->inviteLinks(),
            'unsent' => $request->session()->get(self::UNSENT, []),
        ];
    }

    /** @return list<array<string, mixed>> those members have made that still work */
    private function inviteLinks(): array
    {
        $mode = RegistrationMode::current();

        return InviteLink::open()->with('member')->latest('id')->get()
            ->filter(static fn (InviteLink $link): bool => $mode->allowsInviteLinkOf($link->member))->values()
            ->map(static fn (InviteLink $link): array => [
                'id' => (int) $link->getKey(),
                'member' => (string) $link->member?->name,
                'uses' => $link->uses,
                'maxUses' => $link->max_uses,
                'createdAt' => $link->created_at?->format('Y-m-d H:i'),
                'expiresAt' => $link->expires_at->format('Y-m-d H:i'),
            ])->all();
    }
}
