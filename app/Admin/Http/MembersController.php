<?php

declare(strict_types=1);

namespace App\Admin\Http;

use App\Admin\Members\MemberFieldsForm;
use App\Admin\Members\MemberListScreen;
use App\Admin\Members\MemberOperation;
use App\Features\AdminOperations\Actions\RecordAdminOperation;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\AiProposals\Actions\LetPropose;
use App\Features\AiProposals\ProposalLeave;
use App\Features\Member\Actions\AdministratorMfaResult;
use App\Features\Member\Actions\AdministratorRoleHeld;
use App\Features\Member\Actions\AdministratorRoleResult;
use App\Features\Member\Actions\AllowMemberLogin;
use App\Features\Member\Actions\DisableMemberMfaByAdministrator;
use App\Features\Member\Actions\GrantAdministrator;
use App\Features\Member\Actions\RejectMemberLogin;
use App\Features\Member\Actions\RevokeAdministrator;
use App\Features\Member\Actions\WithdrawMember;
use App\Features\Member\Export\MemberCsv;
use App\Features\Profile\Actions\EditMemberFields;
use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Models\Profile;
use App\Support\SameOriginReferer;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class MembersController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('members', (new MemberListScreen)->toProps($request, $this->actor($request)));
    }

    public function edit(Request $request, Member $member): Response
    {
        return Inertia::render('member-fields', MemberFieldsForm::props($member, (string) $request->getQueryString()));
    }

    public function update(Request $request, Member $member, EditMemberFields $edit, RecordAdminOperation $record): RedirectResponse
    {
        [$values, $rules, $names] = MemberFieldsForm::read($request->post(), $member);
        $request->validate($rules, attributes: $names);

        $changed = $edit($member, $values);
        if ($changed->isNotEmpty()) {
            $record(AdminOperationType::MemberFieldsEdited, $this->actor($request), (int) $member->getKey(), details: ['fields' => self::captions($changed)]);
        }
        $query = (string) $request->getQueryString();

        return redirect(MemberListScreen::getUrl().($query === '' ? '' : '?'.$query), 303)->with('status', $changed->isEmpty() ? __('Nothing was changed.') : __('Saved. The member is told in their notifications.'));
    }

    /** One value for one item of several members. */
    public function updateSeveral(Request $request, EditMemberFields $edit, RecordAdminOperation $record): RedirectResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array', 'max:'.MemberCsv::MAX_SELECTED], 'ids.*' => ['integer', 'distinct']])['ids'];
        [$values, $rules, $names] = MemberFieldsForm::read($request->post(), null);
        abort_if(count($values) !== 1 || EditMemberFields::open()->whereKey(array_key_first($values))->value('is_unique'), 422);
        $request->validate($rules, attributes: $names);

        $count = 0;
        $items = null;
        foreach (Member::query()->whereKey($ids)->get() as $member) {
            $changed = $edit($member, $values);
            if ($changed->isNotEmpty()) {
                $count++;
                $items ??= self::captions($changed);
            }
        }
        if ($count > 0) {
            $record(AdminOperationType::MembersFieldEdited, $this->actor($request), details: ['fields' => $items, 'count' => $count]);
        }

        return redirect(self::list($request), 303)->with('status', $count === 0 ? __('Nothing was changed.') : __('Changed, and told in their notifications (members: :count).', ['count' => $count]));
    }

    /**
     * @param  Collection<int, Profile>  $items
     * @return list<string>
     */
    private static function captions(Collection $items): array
    {
        return $items->map(static fn (Profile $item): string => $item->getCaption('ja_JP') ?: $item->getCaption('en'))->values()->all();
    }

    /** Called outside any transaction, which the role changes' own retry needs (docs/internals/administrators.md, "Locks"). */
    public function operate(Request $request, Member $member, MemberOperation $operation): RedirectResponse
    {
        $actor = $this->actor($request);
        if ($operation->needsFreshProof() && ($entry = FreshProof::missing($request, $actor)) !== null) {
            return $entry;
        }
        if (! $operation->isOfferedOn($member->loadExists('passkeys'), $actor)) {
            return redirect(self::list($request), 303)->with('error', __('The member has changed since this list was shown. Check the list and try again.'));
        }

        [$done, $message] = match ($operation) {
            MemberOperation::GrantAdministrator => self::role(app(GrantAdministrator::class)($member, $actor)),
            MemberOperation::RevokeAdministrator => self::role(app(RevokeAdministrator::class)($member, $actor)),
            MemberOperation::RejectLogin => self::unlessAdministrator(
                fn () => app(RejectMemberLogin::class)($member, $actor),
                __('The member can no longer log in'),
                __('An administrator cannot have login rejected'),
            ),
            MemberOperation::AllowLogin => self::allowLogin($member, $actor),
            MemberOperation::LetPropose => self::propose($member, $actor, ProposalLeave::Posts, true),
            MemberOperation::StopProposing => self::propose($member, $actor, ProposalLeave::Posts, false),
            MemberOperation::LetProposeSettings => self::propose($member, $actor, ProposalLeave::Settings, true),
            MemberOperation::StopProposingSettings => self::propose($member, $actor, ProposalLeave::Settings, false),
            MemberOperation::RemoveSecondFactor => self::secondFactor(app(DisableMemberMfaByAdministrator::class)($member, $actor)),
            MemberOperation::Withdraw => self::unlessAdministrator(
                fn () => app(WithdrawMember::class)($member, $actor),
                __('The member was withdrawn'),
                __('An administrator cannot be withdrawn'),
            ),
        };

        return redirect(self::list($request), 303)->with($done ? 'status' : 'error', $message);
    }

    /** For a member withdrawn since the list was shown. */
    public static function gone(Request $request): RedirectResponse
    {
        return redirect(self::list($request), 303)->with('error', __('The member no longer exists'));
    }

    /** @return array{bool, string} */
    private static function allowLogin(Member $member, Member $actor): array
    {
        app(AllowMemberLogin::class)($member, $actor);

        return [true, __('The member can log in again')];
    }

    /** @return array{bool, string} */
    private static function propose(Member $member, Member $actor, ProposalLeave $about, bool $may): array
    {
        app(LetPropose::class)($member, $actor, $about, $may);

        return [true, match ([$about, $may]) {
            [ProposalLeave::Posts, true] => __('The AI account can now propose to the administrators'),
            [ProposalLeave::Posts, false] => __('The AI account can no longer propose'),
            [ProposalLeave::Settings, true] => __('The AI account can now read the settings and propose to change them'),
            [ProposalLeave::Settings, false] => __('The AI account can no longer read the settings or propose to change them'),
        }];
    }

    /**
     * @param  callable(): mixed  $operation
     * @return array{bool, string}
     */
    private static function unlessAdministrator(callable $operation, string $done, string $refused): array
    {
        try {
            $operation();
        } catch (AdministratorRoleHeld) {
            return [false, $refused]; // granted since the member was read
        }

        return [true, $done];
    }

    /** @return array{bool, string} */
    private static function role(AdministratorRoleResult $result): array
    {
        return [$result->succeeded(), match ($result) {
            AdministratorRoleResult::Granted, AdministratorRoleResult::AlreadyAdministrator => __('The member is now an administrator'),
            AdministratorRoleResult::Revoked, AdministratorRoleResult::NotAdministrator => __('The member is no longer an administrator'),
            AdministratorRoleResult::MemberGone => __('The member no longer exists'),
            AdministratorRoleResult::AiAccount => __('An AI account cannot be an administrator'),
            AdministratorRoleResult::Withdrawing => __('The member is being withdrawn'),
            AdministratorRoleResult::LoginRejected => __('A member whose login is rejected cannot be an administrator'),
            AdministratorRoleResult::LastAdministrator => __('The last administrator cannot lose the role'),
            AdministratorRoleResult::OwnRole => __('You cannot remove your own administrator role'),
            AdministratorRoleResult::ActorNotAdministrator => __('You are no longer an administrator'),
        }];
    }

    /** @return array{bool, string} */
    private static function secondFactor(AdministratorMfaResult $result): array
    {
        return [$result === AdministratorMfaResult::Disabled, match ($result) {
            AdministratorMfaResult::Disabled => __("The member's two-factor authentication was removed"),
            AdministratorMfaResult::NothingHeld => __('Two-factor authentication is no longer active for this member'),
            AdministratorMfaResult::OwnFactors => __('You cannot remove your own two-factor authentication here'),
            AdministratorMfaResult::ActorNotAdministrator => __('You are no longer an administrator'),
        }];
    }

    /** The list as it was searched, sorted and paged. */
    private static function list(Request $request): string
    {
        return SameOriginReferer::or($request, MemberListScreen::getUrl());
    }

    private function actor(Request $request): Member
    {
        $actor = $request->user('member');
        assert($actor instanceof Member);

        return $actor;
    }
}
