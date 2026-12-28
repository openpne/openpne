<?php

declare(strict_types=1);

namespace App\Features\Auth\Actions;

use App\Actions\Fortify\CreateNewMember;
use App\Auth\External\Identity;
use App\Features\Auth\Events\MemberRegistered;
use App\Features\Auth\ExternalAccountTaken;
use App\Features\Auth\ExternalRegistration;
use App\Features\Auth\MemberCapacity;
use App\Features\Auth\MemberCapacityReached;
use App\Features\Auth\RegistrationLinkUnusable;
use App\Features\Auth\RegistrationMode;
use App\Features\Group\Actions\JoinDefaultGroups;
use App\Features\PasswordHelp\PasswordHelp;
use App\Features\PasswordHelp\PasswordHelpers;
use App\Models\AdminRoleInvite;
use App\Models\InviteLink;
use App\Models\Member;
use App\Notifications\Member\AccountSecurityNotification;
use App\Rules\NewLoginId;
use App\Support\Feature;
use App\Support\ViewerRelations;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Registers whoever holds an invite link that asks for no address. The link is the whole proof, so its limits are read under its lock. */
class RegisterWithoutEmail
{
    public function __construct(private CreateNewMember $create, private MemberCapacity $capacity, private JoinDefaultGroups $joinDefaultGroups) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  Identity|null  $account  signs the member in, who then has no password
     * @return array{Member, string} the member and their password code, readable only here
     *
     * @throws ExternalAccountTaken
     * @throws ValidationException
     * @throws MemberCapacityReached
     * @throws RegistrationLinkUnusable
     */
    public function __invoke(InviteLink $opened, array $input, ?Identity $account = null): array
    {
        $hash = $account === null ? $this->create->hashPassword($input) : null;

        [$member, $code, $asked] = $this->capacity->reserveUninvited(fn (): array => DB::transaction(function () use ($opened, $input, $hash, $account): array {
            $asked = false;
            $link = InviteLink::whereKey($opened->getKey())->where('without_email', true)->open()->lockForUpdate()->first();
            if ($link === null) {
                throw new RegistrationLinkUnusable(refused: false);
            }
            if (! RegistrationMode::locked()->allowsInviteLinkOf($link->member)) {
                throw new RegistrationLinkUnusable(refused: true);
            }

            $member = $this->create->createWithLoginId($input, $hash, $account !== null);
            ExternalRegistration::connect($member, $account);
            $member->forceFill(['inviter_id' => $link->member_id])->save();
            $link->increment('uses');

            // One person the maker chose, as with a mailed invitation; a link for several can be passed on to anyone.
            if ($link->max_uses === 1) {
                $this->befriend((int) $link->member_id, $member);
                $asked = in_array($input['takes_help'] ?? null, ['1', true], true) && PasswordHelpers::propose($member, $link->member);
            }
            ($this->joinDefaultGroups)($member);

            return [$member, PasswordHelp::makeCode($member), $asked];
        }));

        // The code is nowhere else, so nothing after the commit may keep it from the member.
        rescue(fn () => MemberRegistered::dispatch($member));
        // Whoever holds the maker's phone for a moment can make a link, and a friend reads what is for friends.
        if ($opened->max_uses === 1 && Feature::Friend->enabled()) {
            // One for each, also of the same name: a second one is what the maker has to see.
            rescue(fn () => $opened->member->notify(new AccountSecurityNotification('joined_by_link', null, $member->name)));
        }
        if ($asked) {
            PasswordHelpers::tell($opened->member, 'help_wanted', $member);
        }

        return [$member, $code];
    }

    /**
     * Ahead of the CAPTCHA, whose solution is good for one use.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function validate(array $input, bool $withoutPassword = false): void
    {
        $this->create->validateWithLoginId($input, $withoutPassword);

        // Held for the administrator the operator invited by it.
        $loginId = NewLoginId::normalized($input['login_id'] ?? null);
        if (AdminRoleInvite::liveFor((string) $loginId)) {
            throw ValidationException::withMessages(['login_id' => __('This login ID is already in use.')]);
        }
    }

    private function befriend(int $makerId, Member $member): void
    {
        if (! Feature::Friend->enabled()) {
            return;
        }
        $at = now();
        DB::table('friendships')->insert([
            ['member_id' => $makerId, 'friend_id' => $member->getKey(), 'created_at' => $at],
            ['member_id' => $member->getKey(), 'friend_id' => $makerId, 'created_at' => $at],
        ]);
        ViewerRelations::flush();
    }
}
