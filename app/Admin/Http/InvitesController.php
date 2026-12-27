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
use App\Support\SiteMail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

final class InvitesController extends Controller
{
    /** How many addresses a message names; the rest are counted. */
    private const int NAMED = 5;

    public function __construct(private readonly RecordAdminOperation $record) {}

    public function index(Request $request): Response
    {
        $this->authorizeScreen();

        return Inertia::render('invite-members', (new InviteMembers)->toProps($request));
    }

    public function send(Request $request, IssueRegistrationToken $issue): RedirectResponse
    {
        $this->authorizeScreen();
        abort_unless(SiteMail::enabled(), 404);
        $input = $request->validate(['emails' => ['required', 'string']], attributes: ['emails' => __('Email addresses')]);

        [$valid, $invalid] = self::partitionAddresses($input['emails']);
        $sent = 0;
        $members = [];
        $unseated = [];
        foreach ($valid as $email) {
            match ($issue($email, RegistrationTokenSource::AdminInvite)) {
                IssueResult::Issued => $sent++,
                IssueResult::AlreadyMember => $members[] = $email,
                IssueResult::CapacityFull => $unseated[] = $email,
            };
        }
        if ($sent > 0) {
            ($this->record)(AdminOperationType::InvitationsSent, $this->actor($request), details: ['count' => $sent]);
        }

        $unsent = [...$invalid, ...$unseated];
        $lines = [
            $sent > 0 ? __('Invitations sent: :count', ['count' => $sent]) : __('No invitation was sent.'),
            $members === [] ? null : __('Already members, so not sent: :emails', ['emails' => self::named($members)]),
            $invalid === [] ? null : __('Not an email address, so not sent: :lines', ['lines' => self::named($invalid)]),
            $unseated === [] ? null : __('Not sent, as the site reached the member capacity: :emails', ['emails' => self::named($unseated)]),
            $unsent === [] ? null : __('What can be put right is left in the box.'),
        ];

        return redirect(InviteMembers::getUrl(), 303)
            ->with($sent > 0 && $unsent === [] ? 'status' : 'error', implode("\n", array_filter($lines)))
            ->with(InviteMembers::UNSENT, $unsent);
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
     * The unique lowercased valid addresses, and the other lines.
     *
     * @return array{list<string>, list<string>}
     */
    private static function partitionAddresses(string $input): array
    {
        $valid = [];
        $invalid = [];
        foreach (preg_split('/\r\n|\r|\n/', $input) ?: [] as $line) {
            foreach (self::isNewAddress(Str::trim($line)) ? [$line] : self::pieces($line) as $piece) {
                $piece = Str::trim($piece);
                $address = self::namedAddress($piece) ?? $piece;
                if ($piece === '') {
                    continue;
                }
                if (self::isNewAddress($address)) {
                    $valid[Str::lower($address)] = true;
                } else {
                    $invalid[$piece] = true;
                }
            }
        }

        return [array_map(strval(...), array_keys($valid)), array_map(strval(...), array_keys($invalid))];
    }

    private static function isNewAddress(string $address): bool
    {
        return ! Validator::make(['email' => $address], ['email' => ['required', ...NewEmailAddress::rules()]])->fails();
    }

    /**
     * The address of an entry as a mail program copies it: Hanako <hanako@example.com>. Null when what stands before
     * it may be more than a name, such as another entry with no comma between, which must not be lost.
     */
    private static function namedAddress(string $piece): ?string
    {
        if (preg_match('/^("[^"]*"\s*|[^"<>]*)<([^<>]+)>$/u', $piece, $entry) !== 1) {
            return null;
        }
        [, $name, $address] = array_map(fn (string $part): string => Str::trim($part, " \t\"'"), $entry);

        return str_contains($name, '@') && Str::lower($name) !== Str::lower($address) ? null : $address;
    }

    /** @return list<string> a line at its commas and semicolons, except those within a quoted name */
    private static function pieces(string $line): array
    {
        return preg_split('/[,;、，；](?=(?:[^"]*"[^"]*")*[^"]*$)/u', $line) ?: [$line];
    }

    /** @param  non-empty-list<string>  $lines */
    private static function named(array $lines): string
    {
        $named = implode(', ', array_map(static fn (string $line): string => Str::limit($line, 60, '…'), array_slice($lines, 0, self::NAMED)));
        $more = count($lines) - self::NAMED;

        return $more > 0 ? __(':names and :count more', ['names' => $named, 'count' => $more]) : $named;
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
