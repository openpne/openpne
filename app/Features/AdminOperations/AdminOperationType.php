<?php

declare(strict_types=1);

namespace App\Features\AdminOperations;

/** The stored values are kept for a year, so a case is renamed only with its rows. */
enum AdminOperationType: string
{
    case MemberBanned = 'member.banned';
    case MemberUnbanned = 'member.unbanned';
    case ProposingAllowed = 'member.proposing_allowed';
    case ProposingStopped = 'member.proposing_stopped';
    case ProposingSettingsAllowed = 'member.proposing_settings_allowed';
    case ProposingSettingsStopped = 'member.proposing_settings_stopped';
    case MemberWithdrawn = 'member.withdrawn';
    case MemberMfaDisabled = 'member.mfa_disabled';
    case AccountsDisconnected = 'member.accounts_disconnected';
    case MemberEmailChanged = 'member.email_changed';
    case MemberEdited = 'member.edited';
    case MembersEdited = 'members.edited';
    case PasswordPagePrinted = 'member.password_page_printed';
    case AdministratorGranted = 'administrator.granted';
    case AdministratorRevoked = 'administrator.revoked';
    case TokenIssued = 'token.issued';
    case TokenRevoked = 'token.revoked';
    case MembersExported = 'members.exported';
    case InvitationsSent = 'invitations.sent';
    case InvitationLinkPrinted = 'invitations.link_printed';
    case InvitationsRevoked = 'invitations.revoked';
    case InviteLinkStopped = 'invitations.invite_link_stopped';

    case ContentDeleted = 'content.deleted';
    case FilesDeleted = 'files.deleted';
    case FileUploaded = 'file.uploaded';
    case ParticipantRemoved = 'participant.removed';
    case GroupUpdated = 'group.updated';
    case GroupMadeDefault = 'group.made_default';
    case GroupUnmadeDefault = 'group.unmade_default';
    case GroupMembersAdded = 'group.members_added';

    case SettingsChanged = 'settings.changed';
    case ItemCreated = 'item.created';
    case ItemUpdated = 'item.updated';
    case ItemDeleted = 'item.deleted';
    case ItemsReordered = 'items.reordered';

    public function category(): AdminOperationCategory
    {
        return match ($this) {
            self::MemberBanned, self::MemberUnbanned, self::MemberWithdrawn, self::MemberMfaDisabled, self::AccountsDisconnected,
            self::MemberEdited, self::MembersEdited, self::MemberEmailChanged, self::PasswordPagePrinted, self::AdministratorGranted, self::AdministratorRevoked,
            self::TokenIssued, self::TokenRevoked, self::MembersExported, self::ProposingAllowed, self::ProposingStopped,
            self::ProposingSettingsAllowed, self::ProposingSettingsStopped, self::InvitationsSent,
            self::InvitationLinkPrinted, self::InvitationsRevoked, self::InviteLinkStopped => AdminOperationCategory::Members,
            self::ContentDeleted, self::FilesDeleted, self::FileUploaded, self::ParticipantRemoved,
            self::GroupUpdated, self::GroupMadeDefault, self::GroupUnmadeDefault,
            self::GroupMembersAdded => AdminOperationCategory::Content,
            self::SettingsChanged, self::ItemCreated, self::ItemUpdated, self::ItemDeleted,
            self::ItemsReordered => AdminOperationCategory::Settings,
        };
    }

    /** Whether the code that carries the operation out writes a line of its own to the security log. */
    public function hasOwnSecurityEvent(): bool
    {
        return match ($this) {
            self::MemberBanned, self::MemberUnbanned, self::MemberWithdrawn, self::MemberMfaDisabled, self::AccountsDisconnected,
            self::MemberEmailChanged, self::PasswordPagePrinted, self::AdministratorGranted, self::AdministratorRevoked,
            self::TokenIssued, self::TokenRevoked, self::MembersExported, self::ProposingAllowed, self::ProposingStopped,
            self::ProposingSettingsAllowed, self::ProposingSettingsStopped, self::InvitationLinkPrinted,
            self::InvitationsRevoked, self::InviteLinkStopped => true,
            default => false,
        };
    }
}
