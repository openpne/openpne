<?php

declare(strict_types=1);

namespace App\Mcp\HowTo;

use App\Auth\External\ExternalSignInOnly;
use App\Auth\External\Provider;
use App\Features\Auth\LoginFormData;
use App\Features\Auth\MemberCapacity;
use App\Features\Auth\RegistrationMode;
use App\Features\Diary\DiaryVisibility;
use App\Features\Group\JoinPolicy;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Member\ExternalAccounts;
use App\Features\Member\MemberConfigCategory;
use App\Files\PostImages;
use App\Support\Feature;
use App\Support\SiteMail;
use App\Support\Surface;
use App\Support\Visibility;

/**
 * What only the person does, on the site's own screens (docs/internals/mcp.md, "How a person does it"). Every answer is worked out
 * from the settings as they are, by what the screens themselves ask, so that it does not promise what this site has switched off.
 */
enum HowToTopic: string
{
    case PasswordForgotten = 'password-forgotten';
    case PasswordPrepare = 'password-prepare';
    case PasswordChange = 'password-change';
    case TwoFactor = 'two-factor';
    case ExternalAccounts = 'external-accounts';
    case EmailChange = 'email-change';
    case Notifications = 'notifications';
    case Withdraw = 'withdraw';
    case Block = 'block';
    case FriendRequest = 'friend-request';
    case ProfileEdit = 'profile-edit';
    case ProfilePhoto = 'profile-photo';
    case Invite = 'invite';
    case DiaryAudience = 'diary-audience';
    case DiaryPicture = 'diary-picture';
    case DiaryDelete = 'diary-delete';
    case GroupCreate = 'group-create';
    case OwnPostsDownload = 'own-posts-download';

    /** What a member says when they mean it. */
    public function about(): string
    {
        return match ($this) {
            self::PasswordForgotten => 'They forgot their password and cannot sign in, or ask what to do if they do.',
            self::PasswordPrepare => 'Getting ready for a forgotten password where no mail can bring a new one.',
            self::PasswordChange => 'Changing the password while signed in.',
            self::TwoFactor => 'Two-factor authentication with an authenticator app: setting it up, removing it, or having lost the app.',
            self::ExternalAccounts => 'Signing in with an account of another service, such as Google, and connecting or disconnecting one.',
            self::EmailChange => 'Changing or adding their email address.',
            self::Notifications => 'Too many mails or notifications; turning some of them off or on.',
            self::Withdraw => 'Leaving the site, and what becomes of what they wrote.',
            self::Block => 'Blocking a member, taking a block back, and what the other member notices.',
            self::FriendRequest => 'Becoming friends with a member.',
            self::ProfileEdit => 'Changing their name or profile, and who sees each item.',
            self::ProfilePhoto => 'Changing or removing their photo.',
            self::Invite => 'Inviting somebody to the site.',
            self::DiaryAudience => 'Changing or correcting a diary they wrote, or who can see it.',
            self::DiaryPicture => 'Adding a picture or a file to a diary they already wrote, or taking one off.',
            self::DiaryDelete => 'Deleting a diary they wrote.',
            self::GroupCreate => 'Making a group, and keeping strangers from joining or reading it.',
            self::OwnPostsDownload => 'Getting everything they wrote as a file.',
        };
    }

    public function guide(): Guide
    {
        return match ($this) {
            self::PasswordForgotten, self::PasswordPrepare, self::PasswordChange => ExternalSignInOnly::inForce() ? self::noPassword() : $this->password(),
            self::TwoFactor => self::twoFactor(),
            self::ExternalAccounts => Provider::all() === [] ? Guide::cannot('No other service signs anyone in to this site. Whoever runs the server sets one up.')
                : Guide::steps([
                    ...self::settings('member.config.external-accounts.edit', MemberConfigCategory::ExternalAccounts),
                    Step::press('Connect', 'beside the service; '.self::confirm().', and then leads on to the service, where they sign in')->onlyOn(Surface::Modern),
                    Step::press('Connect :name', 'or the same with the name of another service; '.self::confirm().', and then leads on to the service, where they sign in', ['name' => Provider::all()[array_key_first(Provider::all())]->name ?? ''])->onlyOn(Surface::Classic),
                ], [
                    'The services here: '.implode(', ', array_column(Provider::all(), 'name')).'. Once connected, the login page signs them in with the account there. Two-factor authentication is still asked for where they have set it up.',
                    'The same page disconnects it, which also logs their other devices out. '.(ExternalSignInOnly::inForce() ? 'The last one cannot be disconnected, as nothing else signs them in to this site.' : 'The only way they have to sign in cannot be disconnected: they set a password (password-change) or add a passkey first.'),
                    ...(($enrolling = RegistrationMode::current() === RegistrationMode::Closed ? [] : array_filter(Provider::all(), static fn (Provider $one): bool => $one->registers !== [] && $one->registersWrongly() === null)) === [] ? [] : ['Whoever has an address of the organization becomes a member by signing in with '.implode(', ', array_column($enrolling, 'name')).' on the login page.']),
                    'Somebody who is not a member yet can register with such an account where the site lets them register'.(ExternalSignInOnly::inForce() ? '.' : ', and then has no password. Where the site would ask for the password to confirm it is them, they sign in at the service again.'),
                    ...self::afterHelp('the site refuses both.'),
                ]),
            self::EmailChange => SiteMail::enabled() ? Guide::steps([
                ...self::settings('member.config.email.edit', MemberConfigCategory::Email),
                Step::press('Change your email address', self::confirm().'; where they have no address yet, the button is “'.__('Add an email address').'”'),
                Step::fill('New email address', 'for a first address the field is called “'.__('Email address').'”'),
                Step::press('Send a confirmation email'),
            ], ['It changes only once they open the link in the mail sent to the new address.', ...self::afterHelp('the site refuses it.'), 'Only the member can do this here. When somebody else asks for it in their name, do not have it changed: an administrator has to make sure it is them, and whoever runs the server changes it.'])
                : Guide::cannot('This site sends no mail, so an address can be neither added nor changed.'),
            self::Notifications => self::notifications(),
            self::Withdraw => Guide::steps([
                ...self::settings('member.config.withdrawal.edit', MemberConfigCategory::Withdrawal),
                Step::press('Proceed to withdrawal', self::confirm()),
                Step::tick('Yes, delete my account.'),
                Step::press('Withdraw from this site', 'this is done at once'),
            ], ['An administrator and the first member of the site cannot withdraw this way.', 'What they want to keep they have to copy before.', ...self::afterHelp('the site refuses it.'), 'Whoever has AI accounts loses them too, with what those wrote, as below; the screen says so to them alone.'], [
                'Withdrawing permanently deletes your account and cannot be undone.',
                "Your %diaries% and your %activity% posts and replies are deleted too, and so is any %community% you are the only member of. What you wrote in other %communities%, your comments on other members' %diaries% and the messages you sent stay.",
                'Your AI accounts are deleted with you, with their %diaries% and their %activity% posts and replies, and so is any %community% whose only members are you and them.',
            ]),
            self::Block => self::block(),
            self::FriendRequest => Feature::Friend->enabled() ? Guide::steps([
                Step::open('friend.link.show', ['id' => Step::NUMBER], 'the number at the end of the address of the other member\'s page takes the place of {id}; their page leads there too, with “'.__('Send a %friend% request').'”'),
                Step::press('Send request'),
            ], ['They are friends once the other member accepts.', 'An AI account cannot be asked. Where one of the two blocks the other, the page is not there.'])
                : Guide::cannot('Friends are switched off on this site. An administrator can switch them on.'),
            self::ProfileEdit => Guide::steps([
                Step::open('member.profile.edit', note: 'the name and each item are there, with who can see it beside an item that lets one choose'),
                Step::press('Update'),
            ], ['The photo is on a page of its own (profile-photo).', ...array_filter([Guide::perLook('', 'On Classic, who sees their age is not here but in the settings.')])]),
            self::ProfilePhoto => Guide::steps([
                Step::open('member.avatar.edit'),
                Step::choose('Choose Image', null, 'a picture file')->onlyOn(Surface::Modern),
                Step::choose('Profile image', null, 'a picture file')->onlyOn(Surface::Classic),
                Step::press('Upload', 'where they have a photo already, Classic says “'.__('Replace photo').'”')->onlyOn(Surface::Classic),
                Step::press('Use this area', 'after moving the picture to where they want it; this sends it')->onlyOn(Surface::Modern),
            ], ['There is one photo: a new one takes the place of the old. “'.__('Remove').'” on the same page takes it away.', ...array_filter([Guide::perLook('On Modern, for an animated picture or one the browser cannot open no area is asked for: they press “'.__('Upload').'” below the profile image instead.', '')])]),
            self::Invite => self::invite(),
            self::DiaryAudience => self::diaryAudience(),
            self::DiaryPicture => self::diaryPicture(),
            self::DiaryDelete => Feature::Diary->enabled() ? Guide::steps([
                Step::open('diary.show', ['diary' => Step::NUMBER], 'their own diary')->onlyOn(Surface::Modern),
                Step::press('More actions', 'the “…” beside their name')->onlyOn(Surface::Modern),
                Step::press('Delete')->onlyOn(Surface::Modern),
                Step::open('diary.edit', ['diary' => Step::NUMBER], 'the page to edit their own diary')->onlyOn(Surface::Classic),
                Step::press('Delete', 'below the form')->onlyOn(Surface::Classic),
                Step::press('Delete', 'once more, where the site asks whether they are sure'),
            ], ['The member who wrote it does this, or an administrator of the site; for a diary of an AI account, its owner does, from the page of the diary. It cannot be undone, and the comments on it go with it.', 'To hide it instead, they can change who can see it (diary-audience).'])
                : Guide::cannot('Diaries are switched off on this site, so nobody can open one, its author included. Those written before are kept; an administrator can delete one.'),
            self::GroupCreate => self::groupCreate(),
            self::OwnPostsDownload => Guide::cannot('The site has no such screen. They can copy the text from their own pages.'),
        };
    }

    /** @return list<Step> */
    private static function settings(string $modern, MemberConfigCategory $category): array
    {
        return [
            Step::open($modern)->onlyOn(Surface::Modern),
            Step::open('member.config', ['category' => $category->value])->onlyOn(Surface::Classic),
        ];
    }

    private static function confirm(): string
    {
        return 'the site first asks them to confirm it is them, with a passkey or '.(ExternalSignInOnly::inForce() ? 'by signing in at the other service again' : 'with their password').', and with a code of their authenticator app or a recovery code where they have set that up';
    }

    /** @return list<string> */
    private static function afterHelp(string $what): array
    {
        return ExternalSignInOnly::inForce() ? [] : ['For some days after they set a new password with another member\'s help, '.$what];
    }

    private function password(): Guide
    {
        return match ($this) {
            self::PasswordForgotten => self::passwordForgotten(),
            self::PasswordPrepare => self::passwordPrepare(),
            default => Guide::steps([
                ...self::settings('member.config.password.edit', MemberConfigCategory::Password),
                Step::press('Change your password', self::confirm().(Provider::all() === [] ? '' : '. Whoever has no password yet finds “'.__('Set a password').'” instead, and signs in at the other service again where the password would be asked for')),
                Step::fill('New password'),
                Step::fill('New password (confirm)'),
                Step::press('Save'),
            ], [
                'Nobody else can read a password. Never ask for one, and never take one in a message.',
                ...(LoginFormData::takesLoginId() ? ['Whoever got ready for a forgotten password (password-prepare) has to do it again: the change ends the code on paper and the choice of who helps. It also ends the invite links they made that ask for no address.'] : []),
                ...(Provider::all() !== [] ? ['It also disconnects their accounts of other services that sign them in here (external-accounts), except, for a first password, the one they confirmed with. They connect them again afterwards.'] : []),
            ]),
        };
    }

    /** On a site that takes no password. */
    private static function noPassword(): Guide
    {
        return Guide::cannot('Nobody signs in to this site with a password. The login page leads to '.implode(', ', array_column(Provider::all(), 'name')).': whoever cannot sign in there asks those who run that service.'
            .(ExternalAccounts::issuersByAddress() === [] ? '' : ' If the account there was replaced by a new one, an administrator of this site can disconnect the old one.'));
    }

    private static function passwordForgotten(): Guide
    {
        $never = 'Nobody can look a password up. Never ask for one, and never take one in a message.';
        $without = 'Without the code, a member they chose beforehand can help, under “'.__('If someone helps you').'” on the same page. Without either, whoever runs the server makes them a page where they set a new one; the admin panel cannot.';
        $before = 'While they can still sign in they can get ready for it (password-prepare).';
        if (! SiteMail::enabled()) {
            return Guide::steps([
                Step::open('password_help', note: 'signed out'),
                Step::fill('Email or login ID'),
                Step::fill('Password reset code', 'the code they made beforehand and wrote down'),
                Step::fill('New password'),
                Step::fill('New password (confirm)'),
                Step::press('Reset Password'),
            ], ['This site sends no mail, so no link comes.', $without, $before, $never])->whileSignedOut();
        }

        return Guide::steps([
            Step::open('login', note: 'signed out'),
            Step::press('Forgot your password?')->onlyOn(Surface::Modern),
            Step::press('Can not access your account?')->onlyOn(Surface::Classic),
            Step::open('password.request', note: 'the page this leads to'),
            Step::fill('Email')->onlyOn(Surface::Modern),
            Step::fill('Mail Address')->onlyOn(Surface::Classic),
            Step::press('Email password reset link'),
        ], [
            'A mail comes with a link to a page where they set a new password. It goes to the address in their settings, so they need to be able to read mail there.',
            ...(LoginFormData::takesLoginId() ? ['A member who signs in with a login ID and has no address gets no mail. They go to '.route('password_help').' and use the code they made beforehand. '.$without, $before] : []),
            $never,
        ])->whileSignedOut();
    }

    private static function passwordPrepare(): Guide
    {
        if (! LoginFormData::takesLoginId()) {
            return Guide::cannot('Nothing needs preparing: a new password is set through a mail to their address (password-forgotten). They only have to keep that address one they can read.');
        }

        return Guide::steps([
            ...self::settings('member.config.password-help', MemberConfigCategory::PasswordHelp),
            Step::press('Make a code', self::confirm().'. Whoever has a code finds “'.__('Make a new code').'” instead, and the old one then stops working'),
        ], [
            'A code ends when they change their password while signed in, and so does their choice of who helps: they make a new one then.',
            'For some days after they set a new password with another member\'s help, the button is not there.',
            ...(SiteMail::enabled() ? ['This is for a member without an email address. Whoever has one gets a mail when they forget their password, and needs no code.'] : ['This site sends no mail, so every member needs it, with an address or without.']),
            'The code is shown once. They write it down on paper and keep it; it is not to be sent to anybody, nor to you.',
            ...(Feature::Friend->enabled() ? ['On the same page they can choose friends who help if they lose the code. A friend has to agree first. An administrator of the site cannot have one.'] : []),
        ]);
    }

    private static function twoFactor(): Guide
    {
        $passkeys = Guide::perLook(route('member.config.passkeys.edit'), route('member.config', ['category' => MemberConfigCategory::Passkey->value]));

        $only = ExternalSignInOnly::inForce();
        $first = $only ? 'their account at the other service' : 'their password';

        return Guide::steps([
            ...self::settings('member.config.mfa.edit', MemberConfigCategory::Mfa),
            Step::press('Set up the authenticator app', self::confirm().'. Whoever began before and did not finish finds “'.__('Start the set-up again').'” instead'),
            Step::fill('Authenticator app code', 'the code the app shows once it has read the QR code on the page. An app on the same phone cannot read it: they copy the text below it into the app instead'),
            Step::press('Confirm'),
        ], [
            'They need an authenticator app on their phone first.',
            'Where they have no passkey, the site then shows recovery codes, only once, and any they had before no longer work. Each signs them in once, with '.$first.', when they cannot use the app: they keep them on paper or somewhere else that is not lost with the phone. Whoever has a passkey keeps the recovery codes they already have.',
            'Codes, recovery codes and what the page shows are for them alone. Never ask for one, and never take one in a message.',
            'Setting it up or removing it signs them out on their other devices.',
            'Whoever has set it up finds “'.__('Remove the authenticator app').'” on the same page instead, which also ends every recovery code. To move to a new phone they remove it and set it up again while they still have the old one.',
            'Whoever lost the phone signs in with one recovery code and at once removes the app with another, then sets it up again. A passkey on another device does in place of each code. If a passkey was on that phone too, they remove that passkey first, at '.$passkeys.' , and the app after it: with the app gone and the lost passkey left, neither '.$first.' nor a recovery code lets them in.',
            'With fewer recovery codes than that, or none, an administrator of the site can remove their two-factor authentication in the admin panel, once sure that it is them; for an administrator another one does, or whoever runs the server.',
            ...self::afterHelp('the site refuses to set it up, but not to remove it: whoever has it leaves it as it is until then.'),
            ($only ? '' : 'Signing in with a passkey asks for no code. ').'A passkey is registered at '.$passkeys.' . Once there is one, signing in with '.($only ? 'the other service' : 'the password').' asks for a passkey or a recovery code, or for the app\'s code where that is set up too.',
        ], [$only ? 'Once set up, signing in with an external account also asks for a code from your authenticator app.' : 'Once set up, signing in with your password also asks for a code from your authenticator app.']);
    }

    private static function notifications(): Guide
    {
        $mail = SiteMail::enabled();

        return Guide::steps([
            ...self::settings('member.config.notifications.edit', MemberConfigCategory::Notification),
            Step::untick($mail ? 'Email notifications' : 'In-app notifications', 'beside each kind they no longer want')->onlyOn(Surface::Classic),
            Step::untick($mail ? 'Email notifications' : 'In-app notifications', 'beside each kind they no longer want; it is saved at once. Where a kind has more choices, “'.__('Do not notify').'” is the one')->onlyOn(Surface::Modern),
            Step::press('Save')->onlyOn(Surface::Classic),
        ], [
            $mail ? 'There is no one switch for all mails: each kind has its own. “'.__('In-app notifications').'” beside it is for those on the site.' : 'This site sends no mail. A mail that says it is from here is not.',
            ...($mail && LoginFormData::takesLoginId() ? ['A member without an address gets no mail and has no box for it.'] : []),
            ...(Feature::GroupTalk->enabled() ? ['The talk of one group is quietened in that talk: '.Guide::perLook('on Modern by the bell at its top', 'on Classic below the messages, under “'.__('Notifications of this %community%').'”').'.'] : []),
        ]);
    }

    private static function block(): Guide
    {
        $noticed = [
            'The other member is not told. They may still notice: the page and diaries of whoever blocked them are no longer there for them, and no direct message can be sent either way.',
            'In a group both are in, each still sees what the other writes.',
        ];
        if (! Feature::Block->enabled()) {
            return Guide::cannot('Blocking is switched off on this site, so nobody can block anyone now. An administrator can switch it on.', [
                'Blocks made before still hold, and whoever made one can take it back at '.route('block.list').'.',
                'What a block does where there is one:',
                ...$noticed,
            ]);
        }

        return Guide::steps([
            Step::open('block.list'),
            Step::fill('Member ID', 'the number at the end of the address of the other member\'s page'),
            Step::press('Block'),
            Step::press('Block', 'once more, on the page that shows whom'),
        ], [
            ...$noticed,
            ...(Feature::Friend->enabled() ? ['If the two are friends, they no longer are, and taking the block back does not bring that back.'] : []),
            'It is taken back on the same page, with “'.__('Unblock').'”.',
        ]);
    }

    private static function invite(): Guide
    {
        $mode = RegistrationMode::current();
        if (! $mode->allowsMemberInvite()) {
            return Guide::cannot($mode === RegistrationMode::Closed ? 'Nobody can register on this site now.' : 'On this site only administrators invite. A member can ask one of them.');
        }

        if (app(MemberCapacity::class)->isFull()) {
            return Guide::cannot('The site has as many members as it takes, so invitations are paused. Whoever runs the server can raise the number.');
        }

        return Guide::steps([
            Step::open('member.invite'),
            ...(SiteMail::enabled() ? [Step::fill('Email', 'the address of whom they invite'), Step::press('Send invitation')] : []),
        ], [SiteMail::enabled() ? 'The same page also makes a link to hand to somebody.' : 'That page makes a link to hand to somebody; this site sends no mail.']);
    }

    private static function diaryAudience(): Guide
    {
        if (! Feature::Diary->enabled()) {
            return Guide::cannot('Diaries are switched off on this site.');
        }
        $narrow = Feature::Friend->enabled() ? Visibility::Friends : Visibility::Private;

        return Guide::steps([
            Step::open('diary.edit', ['diary' => Step::NUMBER], 'their own diary; its page leads there too'),
            Step::choose('Visibility', $narrow->label(), 'or another of the choices, which are '.implode(', ', array_map(static fn (Visibility $one): string => '“'.__($one->label()).'”', DiaryVisibility::options()))),
            Step::press('Save'),
        ], [
            ...(Feature::Friend->enabled() ? ['With friends alone, a member who has no friends here yet is the only one who can read it.'] : ['Friends are switched off on this site, so “friends only” is not a choice for a diary that did not have it already.']),
            'What a new diary starts with is chosen in the settings, at '.route('member.config').'.',
        ]);
    }

    private static function diaryPicture(): Guide
    {
        if (! Feature::Diary->enabled()) {
            return Guide::cannot('Diaries are switched off on this site.');
        }

        return Guide::steps([
            Step::open('diary.edit', ['diary' => Step::NUMBER], 'their own diary; its page leads there too'),
            Step::choose('Attachments', null, 'a picture or another file')->onlyOn(Surface::Modern),
            Step::choose('Attachment :n', null, 'a picture or another file; where that one is taken, the next that is free. With none free, one is taken off and saved first', ['n' => 1])->onlyOn(Surface::Classic),
            Step::press('Save'),
        ], [
            'A diary has at most '.PostImages::MAX_IMAGES.', those it has already among them.',
            'One is taken off on the same page: '.Guide::perLook('on Modern by ticking “'.__('Delete').'” under it', 'on Classic by ticking “'.__('remove the current attachment').'”').', and then “'.__('Save').'”.',
            'Only the member who wrote the diary can do this.',
        ]);
    }

    private static function groupCreate(): Guide
    {
        if (! Feature::Group->enabled()) {
            return Guide::cannot('Groups are switched off on this site.');
        }

        return Guide::steps([
            Step::open('group.edit'),
            Step::fill('Name'),
            Step::choose('Join policy', JoinPolicy::Approval->label(), 'to keep strangers out; with “'.__(JoinPolicy::Open->label()).'” any member walks in'),
            Step::press('Create'),
        ], [
            'Whoever makes it runs it. With approval, a member asks to join and the group\'s administrator accepts or declines, from the page of the group.',
            'Who can read what is written there is a choice of its own on the same page: unless it is “'.__(TopicReadAccess::MembersOnly->label()).'”, members outside the group can read it.',
        ]);
    }
}
