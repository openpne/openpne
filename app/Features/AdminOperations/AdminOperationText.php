<?php

declare(strict_types=1);

namespace App\Features\AdminOperations;

use App\Admin\AdminApp;
use App\Admin\Look\LookScreen;
use App\Features\Profile\AdministratorEdits;
use App\Mail\Template\MailTemplate;
use App\Models\AdminOperation;
use App\Models\Member;
use App\Services\TermService;
use App\Support\SnsSettingKey;
use Illuminate\Support\Carbon;

/** A recorded operation in the reader's language; plain text, for the caller to escape. */
final class AdminOperationText
{
    /** Of a bulk edit; the row in the database holds them all. */
    private const int IDS_SHOWN = 50;

    public static function actor(AdminOperation $operation): string
    {
        return $operation->actor_id === null
            ? __('Command on the server')
            : $operation->actor->name ?? self::withdrawn($operation->actor_id);
    }

    public static function headline(AdminOperation $operation): string
    {
        $details = $operation->details ?? [];
        $member = $operation->member_id === null ? null : self::member($operation->member, $operation->member_id);
        $subject = $operation->subject?->label() ?? (string) ($details['label'] ?? '');
        $name = (string) ($details['name'] ?? '');
        if ($operation->subject === AdminOperationSubject::Navigation) {
            // A caption, recorded with its term placeholders.
            $name = app(TermService::class)->replace($name, app()->getLocale());
        }
        $count = (string) ($details['count'] ?? '');

        return match ($operation->operation) {
            AdminOperationType::MemberBanned => __('Rejected the login of :member', ['member' => $member]),
            AdminOperationType::MemberUnbanned => __('Allowed the login of :member again', ['member' => $member]),
            AdminOperationType::ProposingAllowed => __('Let :member propose to the administrators', ['member' => $member]),
            AdminOperationType::ProposingStopped => __('Stopped :member from proposing to the administrators', ['member' => $member]),
            AdminOperationType::ProposingSettingsAllowed => __('Let :member propose changes of the settings', ['member' => $member]),
            AdminOperationType::ProposingSettingsStopped => __('Stopped :member from proposing changes of the settings', ['member' => $member]),
            AdminOperationType::MemberWithdrawn => __('Withdrew :member', ['member' => $member]),
            AdminOperationType::PasswordPagePrinted => __('Printed a page where :member sets a new password', ['member' => $member]),
            AdminOperationType::MemberMfaDisabled => __('Removed the two-factor authentication of :member', ['member' => $member]),
            AdminOperationType::AccountsDisconnected => __('Disconnected the external accounts of :member', ['member' => $member]),
            AdminOperationType::MemberEmailChanged => __('Changed the email address of :member', ['member' => $member]),
            AdminOperationType::MemberEdited => __('Edited what :member entered', ['member' => $member]),
            AdminOperationType::MembersEdited => __('Edited what members entered (members: :count)', ['count' => $count]),
            AdminOperationType::AdministratorGranted => __('Made :member an administrator', ['member' => $member]),
            AdminOperationType::AdministratorRevoked => __('Removed the administrator role from :member', ['member' => $member]),
            AdminOperationType::TokenIssued => __('Issued an access token for :member', ['member' => $member]),
            AdminOperationType::TokenRevoked => __('Revoked the access tokens of :member', ['member' => $member]),
            AdminOperationType::MembersExported => __('Exported the member list (members: :count)', ['count' => $count]),
            AdminOperationType::InvitationsSent => __('Sent invitations (addresses: :count)', ['count' => $count]),
            AdminOperationType::InvitationLinkPrinted => ($details['administrator'] ?? false)
                ? __('Issued a registration link for a new administrator')
                : __('Issued a registration link'),
            AdminOperationType::InvitationsRevoked => ($details['administrator'] ?? false)
                ? __('Cancelled the invite of a new administrator')
                : __('Revoked registration links (links: :count)', ['count' => $count]),
            AdminOperationType::InviteLinkStopped => __('Stopped an invite link made by :member', ['member' => $member]),
            AdminOperationType::ContentDeleted => match (true) {
                $member !== null => __('Deleted :subject by :member', ['subject' => $subject, 'member' => $member]),
                $name !== '' => __('Deleted :subject ":name"', ['subject' => $subject, 'name' => $name]),
                default => __('Deleted :subject', ['subject' => $subject]),
            },
            AdminOperationType::FilesDeleted => __('Deleted files (files: :count)', ['count' => $count]),
            AdminOperationType::FileUploaded => __('Uploaded a public image'),
            AdminOperationType::ParticipantRemoved => $member === null
                ? __('Removed a participant from an event')
                : __('Removed :member from the participants of an event', ['member' => $member]),
            AdminOperationType::GroupUpdated => __('Changed :subject ":name"', ['subject' => __('%Community%'), 'name' => $name]),
            AdminOperationType::GroupMadeDefault => __('Made %community% ":name" one that new members start out in', ['name' => $name]),
            AdminOperationType::GroupUnmadeDefault => __('Made %community% ":name" no longer one that new members start out in', ['name' => $name]),
            AdminOperationType::GroupMembersAdded => __('Added every member to %community% ":name" (added: :count)', ['name' => $name, 'count' => $count]),
            AdminOperationType::SettingsChanged => ($screen = self::screen($details['screen'] ?? null)) === null
                ? __('Changed settings')
                : __('Changed ":screen"', ['screen' => $screen]),
            AdminOperationType::ItemCreated => $name === ''
                ? __('Added :subject', ['subject' => $subject])
                : __('Added :subject ":name"', ['subject' => $subject, 'name' => $name]),
            AdminOperationType::ItemUpdated => $name === ''
                ? __('Changed :subject', ['subject' => $subject])
                : __('Changed :subject ":name"', ['subject' => $subject, 'name' => $name]),
            AdminOperationType::ItemDeleted => $name === ''
                ? __('Deleted :subject', ['subject' => $subject])
                : __('Deleted :subject ":name"', ['subject' => $subject, 'name' => $name]),
            AdminOperationType::ItemsReordered => __('Changed the order of :subject', ['subject' => $subject]),
        };
    }

    /** A second line, where the headline leaves something out. */
    public static function note(AdminOperation $operation): ?string
    {
        $details = $operation->details ?? [];
        $parts = [];

        if (isset($details['items'])) {
            $parts[] = implode(__(', '), array_unique(array_filter(array_map(
                static fn (string $item): ?string => self::item($item),
                $details['items'],
            ))));
        }
        if (isset($details['fields'])) {
            $parts[] = AdministratorEdits::names($details);
        }
        if (isset($details['member_ids'])) {
            $ids = $details['member_ids'];
            $parts[] = 'ID: '.implode(', ', array_slice($ids, 0, self::IDS_SHOWN)).(count($ids) > self::IDS_SHOWN ? ' …' : '');
        }
        if (isset($details['group'])) {
            $parts[] = __('%Community%: :name', ['name' => $details['group']]);
        }
        if (isset($details['posted_at'])) {
            $parts[] = __('Posted: :time', ['time' => Carbon::createFromTimestamp($details['posted_at'], config('app.timezone'))->format('Y-m-d H:i')]);
        }

        if (isset($details['proposal'], $details['ai'])) {
            // By id, as members are named everywhere here, so that one who withdraws leaves no name.
            $ai = (int) $details['ai'];
            $parts[] = __('Approved a proposal by an AI account: :name', ['name' => self::member(Member::query()->find($ai), $ai)]);
        }

        if ($operation->subject === AdminOperationSubject::File && $operation->subject_id !== null) {
            $parts[] = 'ID: '.$operation->subject_id;
        }

        $note = implode(' / ', array_filter($parts, static fn (string $part): bool => $part !== ''));

        return $note === '' ? null : $note;
    }

    public static function member(?Member $member, int $id): string
    {
        return $member === null ? self::withdrawn($id) : __(':name (ID: :id)', ['name' => $member->name, 'id' => $id]);
    }

    private static function withdrawn(int $id): string
    {
        return __('%Withdrawn_member% (ID: :id)', ['id' => $id]);
    }

    /** @param  string|null  $screen  the page's class name without its namespace; one renamed or removed since has no label */
    private static function screen(?string $screen): ?string
    {
        // What the look editor took the place of.
        $page = in_array($screen, ['BrandingSettings', 'LoginScreenSettings', 'LandingPageSettings'], true)
            ? LookScreen::class
            : array_find(AdminApp::SCREENS, static fn (string $each): bool => class_basename($each) === $screen);

        return $page === null ? null : $page::getNavigationLabel();
    }

    /** Null for an item that only its screen names. */
    private static function item(string $item): ?string
    {
        return match (true) {
            // Where openpne:convert-operator-html wrote (App\Support\OperatorContentItem).
            str_starts_with($item, 'gadgets:') => __('Gadget'),
            str_starts_with($item, 'banners:') => __('Banner'),
            default => SnsSettingKey::tryFrom($item)?->label() ?? MailTemplate::tryFrom($item)?->caption(),
        };
    }
}
