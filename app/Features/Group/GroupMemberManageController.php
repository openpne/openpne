<?php

namespace App\Features\Group;

use App\Features\AiAccount\OwnerDisclosure;
use App\Features\Group\Actions\AcceptAdminTransfer;
use App\Features\Group\Actions\AppointSubAdmin;
use App\Features\Group\Actions\CancelAdminTransfer;
use App\Features\Group\Actions\DemoteSubAdmin;
use App\Features\Group\Actions\DropMember;
use App\Features\Group\Actions\RejectAdminTransfer;
use App\Features\Group\Actions\RequestAdminTransfer;
use App\Features\Group\Exceptions\GroupActionException;
use App\Features\Group\Exceptions\GroupActionFailure;
use App\Features\Group\Queries\ListGroupMembers;
use App\Features\Group\Serializers\GroupSerializer;
use App\Http\Controllers\Concerns\RespondsWithSurface;
use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\Member;
use App\Support\RequestNote;
use App\Support\RequestRepeatLimit;
use App\Support\SurfaceResolver;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A Modern GET confirm redirects to the roster only after the same state guards Classic runs, so a
 * crafted GET can never render a confirm for an invalid target.
 */
class GroupMemberManageController extends Controller
{
    use RespondsWithSurface;

    public function __construct(private readonly ListGroupMembers $members) {}

    public function manage(Request $request, int $group): View|InertiaResponse
    {
        $found = Group::findOrFail($group);
        abort_unless(Gate::allows('moderateMembers', $found), 404);
        $role = GroupMembership::roleOf($found, $this->viewer());
        $members = ($this->members)($found);

        return $this->respondWith($request, 'group', [
            SurfaceResolver::CLASSIC => function () use ($found, $members, $role) {
                $this->markLocalNavGroup($found);

                return view('group.manage', [
                    'group' => $found,
                    'members' => $members,
                    'viewerRole' => $role,
                    'pendingAdminId' => $found->pending_admin_member_id,
                ]);
            },
            SurfaceResolver::MODERN => fn () => Inertia::render('community/manage', [
                'group' => GroupSerializer::summary($found),
                'members' => GroupSerializer::memberPaginator($members),
                'viewerRole' => $role?->slug(),
                'pendingAdminId' => $found->pending_admin_member_id,
                'leavingAiAccounts' => $this->leavingAiAccounts($found, $members->pluck('member_id')->map(intval(...))->all()),
                'openSections' => GroupPlace::openSections($found, $this->viewer()),
            ]),
        ]);
    }

    public function showAppoint(Request $request): View|RedirectResponse
    {
        return $this->confirm(
            $request,
            'manageMembers',
            fn (Group $c, Member $t) => $this->targetRole($c, $t) === GroupRole::Member
                && (int) $c->pending_admin_member_id !== (int) $t->getKey(),
            title: __("Appoint this member as this %community%'s sub-administrator"),
            messageKey: 'Appoint :name as a sub-administrator of this %community%?',
            submitLabel: __("Appoint this member as this %community%'s sub-administrator"),
            actionRoute: 'group.members.appoint',
            boxKind: 'form',
            boxId: 'communitySubAdminRequest',
        );
    }

    public function appoint(Request $request, AppointSubAdmin $action): Response
    {
        return $this->operate($request, 'manageMembers',
            fn (Group $c, Member $t) => $action($this->viewer(), $c, $t),
            __('Sub-administrator appointed.'));
    }

    public function showDemote(Request $request): View|RedirectResponse
    {
        return $this->confirm(
            $request,
            'manageMembers',
            fn (Group $c, Member $t) => $this->targetRole($c, $t) === GroupRole::SubAdmin,
            title: __("Demote this member from this %community%'s sub-administrator"),
            messageKey: "Demote :name from this %community%'s sub-administrator?",
            submitLabel: __('Yes'),
            actionRoute: 'group.members.demote',
            boxKind: 'yesNo',
            boxId: 'removeSubAdminConfirmForm',
        );
    }

    public function demote(Request $request, DemoteSubAdmin $action): Response
    {
        return $this->operate($request, 'manageMembers',
            fn (Group $c, Member $t) => $action($this->viewer(), $c, $t),
            __('Sub-administrator demoted.'));
    }

    public function showDrop(Request $request): View|RedirectResponse
    {
        return $this->confirm(
            $request,
            'moderateMembers',
            fn (Group $c, Member $t) => $this->targetRole($c, $t) === GroupRole::Member,
            title: __('Drop this member'),
            messageKey: 'Drop :name from this %community%?',
            submitLabel: __('Yes'),
            actionRoute: 'group.members.drop',
            boxKind: 'yesNo',
            boxId: 'dropMemberConfirmForm',
            detail: function (Group $c, Member $t): ?string {
                $names = $this->leavingAiAccounts($c, [(int) $t->getKey()])[$t->getKey()] ?? [];

                return $names === [] ? null : __('Their AI accounts are dropped too: :names', ['names' => implode(__(', '), $names)]);
            },
        );
    }

    public function drop(Request $request, DropMember $action): Response
    {
        return $this->operate($request, 'moderateMembers',
            fn (Group $c, Member $t) => $action($this->viewer(), $c, $t),
            __('Member dropped.'));
    }

    public function showTransfer(Request $request): View|RedirectResponse
    {
        return $this->confirm(
            $request,
            'manageMembers',
            // A sub-admin nominee is allowed (OpenPNE 3 parity); only the current admin and the
            // member already nominated are refused.
            fn (Group $c, Member $t) => ($role = $this->targetRole($c, $t)) !== null
                && $role !== GroupRole::Admin
                && (int) $c->pending_admin_member_id !== (int) $t->getKey(),
            title: __('Admin transfer request'),
            messageKey: "Ask :name to take over this %community%'s administration?",
            submitLabel: __('Send'),
            actionRoute: 'group.members.transfer',
            boxKind: 'form',
            boxId: 'communityAdminRequest',
            noteForm: 'admin_request',
        );
    }

    public function transfer(Request $request, RequestAdminTransfer $action): Response
    {
        return $this->operate($request, 'manageMembers',
            fn (Group $c, Member $t) => $action($this->viewer(), $c, $t, RequestNote::from($request, 'admin_request', $this->transferAgain($request, $c))),
            __('Admin transfer requested.'),
            fn (Group $c, Member $t, string $error) => RequestNote::refused($request, 'admin_request', $this->transferAgain($request, $c), $error));
    }

    /** Modern asks for the note in a dialog on the roster. */
    private function transferAgain(Request $request, Group $group): Closure
    {
        return RequestNote::again($request, 'group', $this->redirectToManage($group, $this->pageFrom($request))->getTargetUrl(), 'group.members.transfer.show', fn () => $this->showTransfer($request));
    }

    public function cancelTransfer(Request $request, CancelAdminTransfer $action): Response
    {
        return $this->operate($request, 'manageMembers',
            fn (Group $c, Member $t) => $action($this->viewer(), $c, $t),
            __('Admin transfer request cancelled.'));
    }

    public function acceptTransfer(Request $request, AcceptAdminTransfer $action): RedirectResponse
    {
        return $this->respondToTransfer($request,
            fn (Group $c) => $action($this->viewer(), $c),
            __("You are now this %community%'s administrator."));
    }

    public function rejectTransfer(Request $request, RejectAdminTransfer $action): RedirectResponse
    {
        return $this->respondToTransfer($request,
            fn (Group $c) => $action($this->viewer(), $c),
            __('Admin transfer declined.'));
    }

    /**
     * No policy ability: being the nominee is state, not a role, so the action's NoTransferPending
     * check is authoritative.
     */
    private function respondToTransfer(Request $request, Closure $run, string $status): RedirectResponse
    {
        $group = $this->groupFrom($request);

        try {
            $run($group);
        } catch (GroupActionException $e) {
            return redirect()->route('group.show', $group)->with('error', $this->messageFor($e->reason));
        }

        return redirect()->route('group.show', $group)->with('status', $status);
    }

    /**
     * The target is state-guarded before anything renders, so an invalid confirm never is.
     * $boxKind / $boxId are the Classic parts kind and id of the OpenPNE 3 input page this confirm
     * replaces, which a site's skin targets.
     */
    private function confirm(Request $request, string $ability, Closure $targetOk, string $title, string $messageKey, string $submitLabel, string $actionRoute, string $boxKind, string $boxId, ?string $noteForm = null, ?Closure $detail = null): View|RedirectResponse
    {
        $group = $this->groupFrom($request);
        $target = Member::findOrFail($request->integer('member_id'));
        abort_unless(Gate::allows($ability, $group), 404);
        abort_unless($targetOk($group, $target), 404);

        if (SurfaceResolver::resolve($request, 'group') === SurfaceResolver::MODERN) {
            return $this->redirectToManage($group, $this->pageFrom($request));
        }

        return $this->classic('group.member-action', [
            'group' => $group,
            'target' => $target,
            'page' => $this->pageFrom($request),
            'title' => $title,
            'message' => __($messageKey, ['name' => $target->name]),
            'submitLabel' => $submitLabel,
            'actionUrl' => route($actionRoute, ['group' => $group]),
            'boxKind' => $boxKind,
            'boxId' => $boxId,
            'noteForm' => $noteForm,
            'detail' => $detail === null ? null : $detail($group, $target),
        ]);
    }

    /**
     * Whose they are is left out until profiles say it.
     *
     * @param  list<int>  $ownerIds
     * @return array<int, list<string>> names by the owner's id
     */
    private function leavingAiAccounts(Group $group, array $ownerIds): array
    {
        $accounts = SeatRemoval::aiAccountsLeavingWith($group, $ownerIds);
        if ($accounts->isEmpty() || OwnerDisclosure::ownerFor($this->viewer(), $accounts->first()) === null) {
            return [];
        }

        return $accounts->groupBy('owner_member_id')->map(fn ($of): array => $of->pluck('name')->all())->all();
    }

    /** @param  (Closure(Group, Member, string): Response)|null  $refused  answers a repeat-limit refusal instead of the roster */
    private function operate(Request $request, string $ability, Closure $run, string $status, ?Closure $refused = null): Response
    {
        $group = $this->groupFrom($request);
        abort_unless(Gate::allows($ability, $group), 404);
        $target = Member::findOrFail($request->integer('member_id'));
        $page = $this->pageFrom($request);
        $error = null;

        try {
            $run($group, $target);
        } catch (GroupActionException $e) {
            $error = $this->messageFor($e->reason, $e->retryAfter);
            if ($refused !== null && $e->reason === GroupActionFailure::TooManyRequests) {
                return $refused($group, $target, $error);
            }
        }

        $page = $page > 1 ? min($page, ($this->members)($group)->lastPage()) : 1;
        $redirect = $this->redirectToManage($group, $page);

        return $error === null ? $redirect->with('status', $status) : $redirect->with('error', $error);
    }

    private function targetRole(Group $group, Member $target): ?GroupRole
    {
        return GroupMembership::roleOf($group, $target);
    }

    private function pageFrom(Request $request): int
    {
        return max(1, $request->integer('page', 1));
    }

    private function redirectToManage(Group $group, int $page): RedirectResponse
    {
        return redirect()->route('group.members.manage', ['group' => $group->getKey()] + ($page > 1 ? ['page' => $page] : []));
    }

    /** The path {group}; the Classic forms still carry the same id in a hidden field. */
    private function groupFrom(Request $request): Group
    {
        $routeId = $request->route('group');

        return Group::findOrFail($routeId !== null ? (int) $routeId : $request->integer('id'));
    }

    private function classic(string $view, array $data): View
    {
        $this->markLocalNavGroup($data['group']);

        return $this->classicPage($view, $data);
    }

    private function messageFor(GroupActionFailure $reason, int $retryAfter = 0): string
    {
        return match ($reason) {
            GroupActionFailure::NotAdmin, GroupActionFailure::NotManager => __('You are not allowed to manage this %community%.'),
            GroupActionFailure::NotMember => __('That member is no longer in this %community%.'),
            GroupActionFailure::TargetNotPlainMember => __("That member's role has changed."),
            GroupActionFailure::NotSubAdmin => __('That member is not a sub-administrator.'),
            GroupActionFailure::TargetIsPendingAdmin => __('That member is awaiting an administrator handover.'),
            GroupActionFailure::TransferAlreadyRequested => __('An admin transfer to this member is already pending.'),
            GroupActionFailure::NoTransferPending => __('No admin transfer is pending for you.'),
            GroupActionFailure::NotPending => __('That admin transfer request is no longer pending.'),
            GroupActionFailure::TooManyRequests => __('You can ask this member to take over up to :max times in 24 hours. You can ask again after :time.', ['max' => RequestRepeatLimit::max(), 'time' => RequestRepeatLimit::retryTime($retryAfter)]),
            default => __('You are not allowed to manage this %community%.'),
        };
    }
}
