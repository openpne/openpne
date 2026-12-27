<?php

namespace App\Features\Member;

use App\Compat\RouteParityRegistry;
use App\Features\Auth\Actions\CreateInviteLink;
use App\Features\Auth\Actions\IssueRegistrationToken;
use App\Features\Auth\Actions\IssueResult;
use App\Features\Auth\Actions\StopInviteLink;
use App\Features\Auth\MemberCapacity;
use App\Features\Auth\RegistrationTokenSource;
use App\Http\Controllers\Controller;
use App\Http\Requests\Member\CreateInviteLinkRequest;
use App\Http\Requests\Member\InviteRequest;
use App\Models\InviteLink;
use App\Support\QrImage;
use App\Support\SiteMail;
use App\Support\SurfaceResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * The mode gate is EnsureMemberInviteAllowed, not this controller. Telling an authenticated inviter
 * that the address is taken is not the enumeration leak the anonymous entry must avoid.
 */
class InviteController extends Controller
{
    public function __construct(private readonly MemberCapacity $capacity) {}

    public function show(Request $request): View|InertiaResponse
    {
        $paused = $this->capacity->isFull();
        $links = InviteLink::open()->where('member_id', $this->viewer()->getKey())->orderByDesc('id')->get();

        // The Classic screen makes mailed invitations only.
        if (SiteMail::enabled() && SurfaceResolver::resolve($request, 'member') === SurfaceResolver::CLASSIC) {
            return view('member.invite', ['paused' => $paused, 'links' => $links])
                ->with('pageId', RouteParityRegistry::bodyId('member.invite'));
        }

        return Inertia::render('member/invite', [
            'paused' => $paused,
            'dayOptions' => InviteLink::DAYS,
            'maxUsesOptions' => InviteLink::MAX_USES,
            'mail' => SiteMail::enabled(),
            'withoutEmail' => SiteMail::optionalForMembers() ? ['dayOptions' => InviteLink::DAYS_WITHOUT_EMAIL, 'maxUsesOptions' => InviteLink::MAX_USES_WITHOUT_EMAIL] : null,
            'links' => $links->map(static fn (InviteLink $link): array => [
                'id' => $link->id,
                'url' => $link->url(),
                'uses' => $link->uses,
                'maxUses' => $link->max_uses,
                'withoutEmail' => $link->without_email,
                'offersHelp' => $link->offers_help,
                'qr' => $link->without_email ? QrImage::dataUri($link->url()) : null,
                'expiresAt' => $link->expires_at->toIso8601String(),
            ])->all(),
        ]);
    }

    public function submit(InviteRequest $request, IssueRegistrationToken $issue): RedirectResponse
    {
        abort_unless(SiteMail::enabled(), 404);
        $email = $request->validated('email');

        $result = $issue(
            $email,
            RegistrationTokenSource::MemberInvite,
            $this->viewer(),
            $request->validated('message'),
        );

        $status = match ($result) {
            IssueResult::AlreadyMember => __('That address already has an account, so no invitation was sent.'),
            IssueResult::Issued => __('An invitation has been sent to :email.', ['email' => $email]),
            IssueResult::CapacityFull => null, // the screen itself now says why
        };

        return redirect()->route('member.invite')->with('status', $status);
    }

    public function createLink(CreateInviteLinkRequest $request, CreateInviteLink $create): RedirectResponse
    {
        if (! $this->capacity->isFull()) {
            $create($this->viewer(), $request->days(), $request->maxUses(), $request->withoutEmail(), $request->offersHelp());
        }

        return redirect()->route('member.invite');
    }

    /** Another member's link answers as one already gone. */
    public function stopLink(int $inviteLink, StopInviteLink $stop): RedirectResponse
    {
        $link = InviteLink::whereKey($inviteLink)->where('member_id', $this->viewer()->getKey())->first();
        if ($link !== null) {
            $stop($link, $this->viewer());
        }

        return redirect()->route('member.invite')->with('status', __('The invite link was stopped.'));
    }
}
