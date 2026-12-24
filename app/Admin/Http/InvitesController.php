<?php

declare(strict_types=1);

namespace App\Admin\Http;

use App\Admin\Members\InviteMembers;
use App\Features\AdminOperations\Actions\RecordAdminOperation;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\Auth\Actions\IssueRegistrationToken;
use App\Features\Auth\Actions\IssueResult;
use App\Features\Auth\Actions\RevokeRegistrationLink;
use App\Features\Auth\Actions\StopInviteLink;
use App\Features\Auth\RegistrationTokenSource;
use App\Http\Controllers\Controller;
use App\Models\InviteLink;
use App\Models\Member;
use App\Rules\NewEmailAddress;
use App\Support\SameOriginReferer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

final class InvitesController extends Controller
{
    public function __construct(private readonly RecordAdminOperation $record) {}

    public function index(Request $request): Response
    {
        $this->authorizeScreen();

        return Inertia::render('invite-members', (new InviteMembers)->toProps($request));
    }

    public function send(Request $request, IssueRegistrationToken $issue): RedirectResponse
    {
        $this->authorizeScreen();
        $input = $request->validate(['emails' => ['required', 'string']], attributes: ['emails' => __('Email addresses')]);

        [$valid, $invalid] = self::partitionAddresses($input['emails']);
        $sent = 0;
        $skipped = 0;
        $unseated = 0;
        foreach ($valid as $email) {
            match ($issue($email, RegistrationTokenSource::AdminInvite)) {
                IssueResult::Issued => $sent++,
                IssueResult::AlreadyMember => $skipped++,
                IssueResult::CapacityFull => $unseated++,
            };
        }
        if ($sent > 0) {
            ($this->record)(AdminOperationType::InvitationsSent, $this->actor($request), details: ['count' => $sent]);
        }

        $message = __(':sent sent, :skipped already registered, :invalid invalid.', ['sent' => $sent, 'skipped' => $skipped, 'invalid' => $invalid]);
        if ($unseated > 0) {
            $message .= ' '.($unseated === 1
                ? __('1 not sent: the site reached the member capacity.')
                : __(':count not sent: the site reached the member capacity.', ['count' => $unseated]));
        }

        return redirect(InviteMembers::getUrl(), 303)->with($sent > 0 && $unseated === 0 ? 'status' : 'error', $message);
    }

    /** By the ids chosen: a link that left the list meanwhile counts as not revoked. */
    public function revoke(Request $request, RevokeRegistrationLink $revoke): RedirectResponse
    {
        $this->authorizeScreen();
        $ids = $request->validate([
            'ids' => ['required', 'array', 'max:'.InviteMembers::MAX_SELECTED],
            'ids.*' => ['integer', 'distinct'],
        ])['ids'];

        $actor = $this->actor($request);
        $revoked = count(array_filter($ids, static fn (mixed $id): bool => $revoke((int) $id, $actor)));
        $missed = count($ids) - $revoked;
        if ($revoked > 0) {
            ($this->record)(AdminOperationType::InvitationsRevoked, $actor, details: ['count' => $revoked]);
        }

        return $this->toList($request)->with($missed === 0 ? 'status' : 'error', match (true) {
            count($ids) > 1 && $missed === 0 => __(':revoked revoked.', ['revoked' => $revoked]),
            count($ids) > 1 => __(':revoked revoked, :missed not revoked: used, expired or changed meanwhile.', ['revoked' => $revoked, 'missed' => $missed]),
            $revoked === 1 => __('The link was revoked'),
            default => __('The link could not be revoked: it was used, expired or changed meanwhile.'),
        });
    }

    public function stopLink(Request $request, InviteLink $link, StopInviteLink $stop): RedirectResponse
    {
        $this->authorizeScreen();
        $actor = $this->actor($request);
        if (! $stop($link, $actor)) {
            return self::linkGone();
        }
        ($this->record)(AdminOperationType::InviteLinkStopped, $actor, (int) $link->member_id);

        return $this->toList($request)->with('status', __('The invite link was stopped.'));
    }

    public static function linkGone(): RedirectResponse
    {
        return redirect(InviteMembers::getUrl(), 303)->with('error', __('The link had already been stopped'));
    }

    /**
     * The unique lowercased valid addresses, and how many other lines there are.
     *
     * @return array{list<string>, int}
     */
    private static function partitionAddresses(string $input): array
    {
        $valid = [];
        $invalid = [];
        foreach (preg_split('/\r\n|\r|\n/', $input) ?: [] as $line) {
            $line = Str::trim($line);
            if ($line === '') {
                continue;
            }
            if (Validator::make(['email' => $line], ['email' => NewEmailAddress::rules()])->fails()) {
                $invalid[$line] = true;
            } else {
                $valid[Str::lower($line)] = true;
            }
        }

        return [array_map(strval(...), array_keys($valid)), count($invalid)];
    }

    private function toList(Request $request): RedirectResponse
    {
        return redirect(SameOriginReferer::or($request, InviteMembers::getUrl()), 303);
    }

    private function authorizeScreen(): void
    {
        abort_unless(InviteMembers::canAccess(), 403);
    }

    private function actor(Request $request): Member
    {
        $actor = $request->user('member');
        assert($actor instanceof Member);

        return $actor;
    }
}
