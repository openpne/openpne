<?php

namespace App\Features\Member;

use App\Auth\External\ExternalSignInOnly;
use App\Auth\Reauth\ReauthGrantRefused;
use App\Auth\Reauth\ReauthGrants;
use App\Auth\Reauth\ReauthMethods;
use App\Auth\Reauth\ReauthPurpose;
use App\Features\AiAccount\AiAccountSettings;
use App\Features\AiAccount\Serializers\AiAccountSerializer;
use App\Features\Diary\DiaryVisibility;
use App\Features\GroupTalk\Queries\TalkNotifyExceptions;
use App\Features\Home\Queries\YearReview;
use App\Features\Member\Actions\AdministratorRoleHeld;
use App\Features\Member\Actions\ChangeMemberPassword;
use App\Features\Member\Actions\RequestEmailChange;
use App\Features\Member\Actions\WithdrawalStarted;
use App\Features\Member\Actions\WithdrawMember;
use App\Features\Member\Serializers\MemberConfigSerializer;
use App\Features\Member\Serializers\MemberDeviceSerializer;
use App\Features\Member\Serializers\MemberMfaSerializer;
use App\Features\Member\Serializers\MemberPasskeySerializer;
use App\Features\Member\Serializers\MemberRecoveryCodesSerializer;
use App\Features\Notifications\ConsumeNotificationRows;
use App\Features\Notifications\NotificationTarget;
use App\Features\Notifications\Serializers\NotificationSettingsSerializer;
use App\Features\PasswordHelp\PasswordHelp;
use App\Features\PasswordHelp\PasswordHelpers;
use App\Features\Profile\AgeVisibility;
use App\Features\Profile\ProfilePageVisibility;
use App\Features\Profile\Queries\BirthdayFieldExists;
use App\Http\Controllers\Concerns\RespondsWithSurface;
use App\Http\Controllers\Controller;
use App\Http\Middleware\NoStore;
use App\Http\Requests\Member\RequestEmailChangeRequest;
use App\Http\Requests\Member\UpdateAgeVisibilityRequest;
use App\Http\Requests\Member\UpdateAutoplayAnimationsRequest;
use App\Http\Requests\Member\UpdateDiaryDefaultRequest;
use App\Http\Requests\Member\UpdateLookBackRequest;
use App\Http\Requests\Member\UpdatePasswordRequest;
use App\Http\Requests\Member\UpdatePreferredSurfaceRequest;
use App\Http\Requests\Member\UpdateProfileVisibilityRequest;
use App\Http\Requests\Member\WithdrawalRequest;
use App\Mcp\OAuth\ConnectGuide;
use App\Mcp\OAuth\Connections;
use App\Models\PasswordCode;
use App\Notifications\Member\PasswordChangedNotification;
use App\Notifications\Push\WebPushConfig;
use App\Support\Feature;
use App\Support\PreferenceKey;
use App\Support\PushDelivery;
use App\Support\SecurityLog;
use App\Support\SiteLocale;
use App\Support\SiteMail;
use App\Support\Surface;
use App\Support\SurfaceResolver;
use App\Support\UserAgentLabel;
use App\Support\Visibility;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Each section is its own submit, so saving one never writes back another's read-time clamped
 * default — a stored Open would collapse once web-public is off.
 */
class MemberConfigController extends Controller
{
    use RespondsWithSurface;

    public function __construct(private readonly AiAccountSettings $aiSettings) {}

    public function show(Request $request, BirthdayFieldExists $birthdayExists, TalkNotifyExceptions $talkNotifyExceptions, ConsumeNotificationRows $feedRows): View|InertiaResponse|RedirectResponse|Response
    {
        // OpenPNE 3's access-block URL (docs/internals/classic-compatibility.md, "URLs are canonical,
        // not Classic-only").
        if ($request->query('category') === MemberConfigCategory::AccessBlock->value) {
            return redirect()->route('block.list');
        }

        // OpenPNE 3 split the address into two categories, and called the mail settings `mail`.
        $renamed = match ($request->query('category')) {
            'pcAddress', 'mobileAddress' => MemberConfigCategory::Email,
            'mail' => MemberConfigCategory::Notification,
            default => null,
        };
        if ($renamed === MemberConfigCategory::Email && SurfaceResolver::canonicalSurface($request, 'member') === SurfaceResolver::MODERN) {
            return redirect()->route('member.config.email.edit');
        }
        if ($renamed !== null) {
            return redirect()->route('member.config', ['category' => $renamed->value]);
        }

        // Notification mails link here for either surface. Modern's settings page has no categories, and a
        // member who chose Classic arrives as an Inertia visit when the login page before it was Modern.
        if ($request->query('category') === MemberConfigCategory::Notification->value) {
            if (SurfaceResolver::canonicalSurface($request, 'member') === SurfaceResolver::MODERN) {
                return redirect()->route('member.config.notifications.edit');
            }
            if ($request->hasHeader('X-Inertia')) {
                return Inertia::location($request->fullUrl());
            }
        }

        $viewer = $this->viewer();
        $currentSurface = Surface::from(SurfaceResolver::desktopSurface($request, 'member'));

        if ($request->query('category') === MemberConfigCategory::Passkey->value
            && SurfaceResolver::resolve($request, 'member') === SurfaceResolver::CLASSIC
            && RecoveryCodesPage::takeMove($request->session())) {
            return RecoveryCodesPage::redirect($request)
                ->with('status', __('The passkey has been registered.'));
        }

        $response = $this->respondWith($request, 'member', [
            // An absent or unrecognized `?category=` is the landing, never a 404.
            SurfaceResolver::CLASSIC => function () use ($viewer, $currentSurface, $request, $birthdayExists, $talkNotifyExceptions, $feedRows) {
                $raw = $request->query('category');
                $category = is_string($raw) ? MemberConfigCategory::tryFrom($raw) : null;

                // With neither an age to gate nor a profile-page choice the privacy category is dead
                // weight, hidden from the nav and folded into the landing where OpenPNE 3 always showed it.
                $ageAvailable = $birthdayExists();
                $profileChoice = ProfilePageVisibility::memberMayChoose();
                $publicFlagAvailable = ProfilePageVisibility::privacyCategoryAvailable($ageAvailable);
                if ($category === MemberConfigCategory::PublicFlag && ! $publicFlagAvailable) {
                    $category = null;
                }

                // Same fold for a switched-off diary: the section is gone from the nav, and its URL
                // lands on the landing rather than a form whose POST target 404s.
                if ($category === MemberConfigCategory::Diary && ! Feature::Diary->enabled()) {
                    $category = null;
                }

                // The general category holds only the surface picker, which a single-surface mode has no use for.
                if ($category === MemberConfigCategory::General && ! SurfaceResolver::coexists()) {
                    $category = null;
                }

                if ($category === MemberConfigCategory::ExternalAccounts && ! ExternalAccounts::hasPage($viewer)) {
                    $category = null;
                }

                if ($category === MemberConfigCategory::Password && ExternalSignInOnly::inForce()) {
                    $category = null;
                }

                if ($category === MemberConfigCategory::PasswordHelp && ! PasswordHelp::hasPage($viewer)) {
                    $category = null;
                }

                $aiAvailable = ConnectGuide::categoryOfferedTo($viewer);
                if ($category === MemberConfigCategory::Ai && ! $aiAvailable) {
                    $category = null;
                }

                if ($category === MemberConfigCategory::Ai) {
                    $feedRows->markTargetsRead((int) $viewer->getKey(), NotificationTarget::aiAccounts());
                }

                return view('member.config', [
                    'category' => $category,
                    'ageAvailable' => $ageAvailable,
                    'profileChoice' => $profileChoice,
                    'publicFlagAvailable' => $publicFlagAvailable,
                    'profileDefault' => ProfilePageVisibility::defaultFor($viewer),
                    'profileOptions' => ProfilePageVisibility::options(),
                    'aiAvailable' => $aiAvailable,
                    'ai' => $category === MemberConfigCategory::Ai && $this->aiSettings->availableTo($viewer)
                        ? AiAccountSerializer::list($viewer, $this->aiSettings)
                        : null,
                    'connections' => $category === MemberConfigCategory::Ai
                        ? ['items' => Connections::listFor($viewer)]
                        : null,
                    'connectAi' => $category === MemberConfigCategory::Ai && ConnectGuide::offered()
                        ? ConnectGuide::toArray()
                        : null,
                    'diaryDefault' => DiaryVisibility::defaultFor($viewer),
                    'diaryOptions' => DiaryVisibility::options(),
                    'ageDefault' => AgeVisibility::defaultFor($viewer),
                    'ageOptions' => AgeVisibility::optionsFor($viewer),
                    'locale' => app()->getLocale(),
                    'currentSurface' => $currentSurface,
                    'lookBack' => YearReview::offered() ? $viewer->lookBackPosts() : null,
                    'email' => $viewer->email,
                    'loginId' => $viewer->login_id,
                    'passwordCode' => $category === MemberConfigCategory::PasswordHelp
                        ? ['offered' => PasswordHelp::offeredTo($viewer), 'madeAt' => PasswordCode::usable()->find($viewer->getKey())?->created_at, 'expired' => PasswordCode::where('expires_at', '<=', now())->whereKey($viewer->getKey())->exists(), 'shown' => PasswordHelp::shown(), 'joined' => $request->boolean('joined')]
                        : null,
                    'passwordHelpers' => $category === MemberConfigCategory::PasswordHelp ? PasswordHelpers::page($viewer, classic: true) : null,
                    'externalAccounts' => $category === MemberConfigCategory::ExternalAccounts ? ['rows' => ExternalAccounts::rows($viewer), 'held' => PasswordHelpers::hold($viewer) !== null] : null,
                    'disconnects' => $category === MemberConfigCategory::Password && ExternalAccounts::hasAny($viewer),
                    'hasPassword' => ExternalSignInOnly::asksPasswordOf($viewer),
                    'passwordHelpNotice' => PasswordHelpers::notice($viewer),
                    'codeWillEnd' => $category === MemberConfigCategory::Password && PasswordHelp::endsWithPassword($viewer)
                        ? ($viewer->isReachedByMail() ? 'mail' : 'code')
                        : null,
                    'emailGrant' => $category === MemberConfigCategory::Email
                        ? ReauthGrants::pending($request->session(), $viewer, ReauthPurpose::EmailChange)?->id
                        : null,
                    'passwordGrant' => $category === MemberConfigCategory::Password
                        ? ReauthGrants::pending($request->session(), $viewer, ReauthPurpose::PasswordChange)?->id
                        : null,
                    'withdrawalGrant' => $category === MemberConfigCategory::Withdrawal
                        ? ReauthGrants::pending($request->session(), $viewer, ReauthPurpose::Withdrawal)?->id
                        : null,
                    'ownsAiAccounts' => $category === MemberConfigCategory::Withdrawal && $viewer->aiAccounts()->exists(),
                    'heldBecause' => $category === MemberConfigCategory::Withdrawal ? ReauthPurpose::Withdrawal->refusedBecause($viewer) : null,
                    'withdrawable' => ReauthPurpose::Withdrawal->admits($viewer, null),
                    'withdrawalStarted' => $viewer->withdrawal_started_at !== null,
                    'mfa' => $category === MemberConfigCategory::Mfa
                        ? MemberMfaSerializer::state($viewer, $request->session())
                        : null,
                    'passkeys' => $category === MemberConfigCategory::Passkey
                        ? MemberPasskeySerializer::state($viewer, $request->session())
                            + ['continuation' => MemberPasskeySerializer::continuation($viewer, $request->session())]
                        : null,
                    'recoveryCodes' => $category === MemberConfigCategory::RecoveryCodes
                        ? MemberRecoveryCodesSerializer::state($viewer, $request->session())
                            + ['codes' => RecoveryCodesPage::revealedCodes($viewer, $request->session())]
                        : null,
                    'devices' => $category === MemberConfigCategory::Devices
                        ? MemberDeviceSerializer::state($viewer, $request->session())['devices']
                        : null,
                    'notificationGroups' => $category === MemberConfigCategory::Notification
                        ? NotificationSettingsSerializer::form($viewer)['groups']
                        : null,
                    'talkNotifyExceptions' => $category === MemberConfigCategory::Notification
                        ? $talkNotifyExceptions($viewer)
                        : null,
                    // The subscribe UI is Modern-only, but push rides on the in-app row these boxes gate.
                    'pushReachesDevices' => $category === MemberConfigCategory::Notification
                        && WebPushConfig::configured()
                        && $viewer->pushDelivery() === PushDelivery::Enabled
                        && $viewer->pushSubscriptions()->exists(),
                ]);
            }, // Modern serves no age section — its setter lives on the profile-edit form.
            SurfaceResolver::MODERN => fn () => Inertia::render('member/config', [
                'form' => MemberConfigSerializer::form($viewer, $currentSurface, $this->aiSettings),
            ]),
        ]);

        // Only the render that shows codes is kept out of every cache, not the rest of the settings.
        if ($response instanceof View && (($response->getData()['recoveryCodes']['codes'] ?? null) !== null || ($response->getData()['passwordCode']['shown'] ?? null) !== null)) {
            return response($response)->header('Cache-Control', NoStore::HEADER);
        }

        return $response;
    }

    public function connectAi(): InertiaResponse
    {
        abort_unless(ConnectGuide::offered(), 404);

        return Inertia::render('member/config/connect-ai', ConnectGuide::toArray());
    }

    public function editEmail(): InertiaResponse|RedirectResponse
    {
        // Only a mailed link confirms an address.
        if (! SiteMail::enabled()) {
            return redirect()->route('member.config');
        }
        $viewer = $this->viewer();

        return Inertia::render('member/config/email', ['email' => $viewer->email, 'reauth' => ReauthMethods::of($viewer)]);
    }

    public function editPassword(): InertiaResponse
    {
        $viewer = $this->viewer();

        return Inertia::render('member/config/password', ['loginName' => $viewer->email ?? $viewer->login_id ?? '', 'endsPrepared' => PasswordHelp::endsWithPassword($viewer), 'byMail' => $viewer->isReachedByMail(), 'disconnects' => ExternalAccounts::hasAny($viewer), 'hasPassword' => filled($viewer->getAuthPassword()), 'reauth' => ReauthMethods::of($viewer)]);
    }

    public function editWithdrawal(): InertiaResponse
    {
        $viewer = $this->viewer();

        return Inertia::render('member/config/withdrawal', [
            'reauth' => ReauthMethods::of($viewer),
            'ownsAiAccounts' => $viewer->aiAccounts()->exists(),
            'heldBecause' => ReauthPurpose::Withdrawal->refusedBecause($viewer),
            'withdrawable' => ReauthPurpose::Withdrawal->admits($viewer, null),
            'withdrawalStarted' => $viewer->withdrawal_started_at !== null,
        ]);
    }

    public function updateDiary(UpdateDiaryDefaultRequest $request): RedirectResponse
    {
        $value = PreferenceKey::DiaryDefaultVisibility->coerce($request->validated('diary_default_visibility'));
        $this->viewer()->setPreference(PreferenceKey::DiaryDefaultVisibility, $value);

        return $this->savedRedirect($request, MemberConfigCategory::Diary, flashOnModern: false);
    }

    public function updateAutoplayAnimations(UpdateAutoplayAnimationsRequest $request): RedirectResponse
    {
        $this->viewer()->setAutoplayAnimations($request->autoplay());

        return $this->savedRedirect($request, MemberConfigCategory::General, flashOnModern: false);
    }

    public function updateLookBack(UpdateLookBackRequest $request): RedirectResponse
    {
        $this->viewer()->setLookBackPosts($request->posts());

        return $this->savedRedirect($request, MemberConfigCategory::General, flashOnModern: false);
    }

    public function updateProfileVisibility(UpdateProfileVisibilityRequest $request): RedirectResponse
    {
        // Under a policy that decides for everyone the section is hidden, and a crafted POST
        // persists nothing, landing where the hidden category's URL does.
        if (! ProfilePageVisibility::memberMayChoose()) {
            return redirect()->route('member.config');
        }

        $viewer = $this->viewer();
        $viewer->profile_visibility = Visibility::from((int) $request->validated('profile_visibility'));
        $viewer->save();

        return $this->savedRedirect($request, MemberConfigCategory::PublicFlag, flashOnModern: false);
    }

    // Classic-only: the Modern setter lives on the profile-edit form.
    public function updateAge(UpdateAgeVisibilityRequest $request, BirthdayFieldExists $birthdayExists): RedirectResponse
    {
        // Without a birthday item a crafted POST persists nothing, landing where the hidden
        // category's URL does.
        if (! $birthdayExists()) {
            return redirect()->route('member.config');
        }

        $value = PreferenceKey::AgeVisibility->coerce($request->validated('age_visibility'));
        $this->viewer()->setPreference(PreferenceKey::AgeVisibility, $value);

        return $this->savedRedirect($request, MemberConfigCategory::PublicFlag);
    }

    public function updatePassword(UpdatePasswordRequest $request, ChangeMemberPassword $change): RedirectResponse
    {
        $viewer = $this->viewer();
        $prepared = PasswordHelp::endsWithPassword($viewer);

        try {
            // This device keeps its session: auth.session reads the committed hash synced onto $viewer.
            $change($viewer, $request->validated('password'), $request->session(), $request->reauthGrant());
        } catch (ReauthGrantRefused $e) {
            if (! ReauthGrants::wasUsed($request->session(), $viewer, ReauthPurpose::PasswordChange, null, $e->grantId)) {
                throw $request->reauthAgain();
            }

            // Which save used it is not told: comparing the password sent would answer guesses without a check.
            $isClassic = SurfaceResolver::resolve($request, 'member') === SurfaceResolver::CLASSIC;

            return redirect()->route('member.config', $isClassic ? ['category' => MemberConfigCategory::Password->value] : [])
                ->with('status', __('Your password was already changed with this identity check.'));
        }

        // Logged before the enqueue, whose failure is reported: the password is changed by now.
        SecurityLog::event('password.changed', ['guard' => 'member', 'member_id' => $viewer->getKey()]);

        rescue(fn () => $viewer->notify((new PasswordChangedNotification(
            $viewer->locale ?? SiteLocale::default(), now()->getTimestamp(), UserAgentLabel::for(request()->userAgent()),
        ))->sentTo($viewer->email)));

        if ($prepared && PasswordHelp::unprepared($viewer)) {
            return redirect()->to(PasswordHelp::settingsUrl())
                ->with('status', __('Your password was changed. What you had prepared for a forgotten password no longer works, so please prepare again.'));
        }

        return $this->savedRedirect($request, MemberConfigCategory::Password);
    }

    public function updateEmail(RequestEmailChangeRequest $request, RequestEmailChange $requestChange): RedirectResponse
    {
        $viewer = $this->viewer();
        $newEmail = (string) $request->validated('new_email');

        try {
            $requestChange($viewer, $newEmail, $request->session(), $request->reauthGrant());
        } catch (AuthenticationException $e) {
            // The session's credential no longer holds: end it here, not on the next request.
            Auth::guard('member')->logout();
            $request->session()->invalidate();

            throw $e;
        } catch (ReauthGrantRefused $e) {
            // Only a resend of the save that used the grant, whose answer was lost, answers as that success.
            if (! ReauthGrants::wasUsed($request->session(), $viewer, ReauthPurpose::EmailChange, null, $e->grantId) || ! $requestChange->pendingTo($viewer, $newEmail)) {
                throw $request->reauthAgain();
            }
        }

        $params = SurfaceResolver::resolve($request, 'member') === SurfaceResolver::CLASSIC
            ? ['category' => MemberConfigCategory::Email->value]
            : [];

        return redirect()->route('member.config', $params)
            ->with('status', filled($viewer->email)
                ? __('We sent a confirmation link to your new email address. Open it to finish the change.')
                : __('We sent a confirmation link to that email address. It is added once you open the link.'));
    }

    public function withdraw(WithdrawalRequest $request, WithdrawMember $withdraw): Response
    {
        $member = $this->viewer();

        try {
            $withdraw->start($member, $request->session(), $request->reauthGrant());
        } catch (AuthenticationException $e) {
            Auth::guard('member')->logout();
            $request->session()->invalidate();

            throw $e;
        } catch (AdministratorRoleHeld) {
            abort(403); // granted after the request was authorized
        } catch (WithdrawalStarted) {
            // Also the resend of the grant that started it, whose purge has not finished while this row is here.
            Auth::guard('member')->logout();

            return $this->signedOutTo($request, WithdrawalStarted::notice());
        } catch (ReauthGrantRefused) {
            throw $request->reauthAgain();
        }

        // After the claim, so the logout's revocation of unused grants cannot refuse it.
        Auth::guard('member')->logout();
        $withdraw->purge($member);

        return $this->signedOutTo($request, __('Your account has been deleted.'));
    }

    private function signedOutTo(Request $request, string $status): Response
    {
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->flash('status', $status);

        $target = route('login');

        return $request->hasHeader('X-Inertia') ? Inertia::location($target) : redirect($target);
    }

    public function updateSurface(UpdatePreferredSurfaceRequest $request): Response
    {
        // Hard gate, not just a hidden picker: a crafted POST under a single-surface mode would write a
        // latent preference that fires if the site later serves both surfaces.
        abort_unless(SurfaceResolver::coexists(), 403);

        $chosen = Surface::from($request->validated('preferred_surface'));
        $viewer = $this->viewer();

        // Only an actual change pins: saving the surface the member already follows, or the one a page left
        // open across a default change still shows, would strip the operator's ability to move them later.
        $changed = $chosen->value !== SurfaceResolver::desktopSurface($request, 'member')
            && $chosen !== Surface::tryFrom((string) $request->validated('shown_surface'));
        if ($changed) {
            $viewer->setPreferredSurface($chosen);
            $request->session()->flash('status', __('Settings updated.'));
        }

        // A full load, since an XHR redirect would keep the Modern SPA alive on a Classic choice.
        $target = $chosen === Surface::Modern
            ? route('member.config')
            : route('member.config', ['category' => MemberConfigCategory::General->value]);

        return $request->hasHeader('X-Inertia') ? Inertia::location($target) : redirect($target);
    }

    /** Ending a connection asks for no identity check, since ending one opens nothing. */
    public function destroyConnection(Request $request, string $client, int $subject): RedirectResponse
    {
        $viewer = $this->viewer();

        abort_unless(Connections::revoke($viewer, $client, $subject), 404);

        SecurityLog::event('token.revoked', [
            'member_id' => $subject,
            'owner_id' => (int) $viewer->getKey(),
            'name' => 'oauth',
            'count' => 1,
            'via' => 'connections',
        ]);

        return $this->savedRedirect($request, MemberConfigCategory::Ai)->with('status', __('Disconnected.'));
    }

    /**
     * `flashOnModern: false` suits an instant-apply preference, which Modern announces inline; Classic
     * always keeps the flash.
     */
    private function savedRedirect(Request $request, MemberConfigCategory $category, bool $flashOnModern = true): RedirectResponse
    {
        $isClassic = SurfaceResolver::resolve($request, 'member') === SurfaceResolver::CLASSIC;
        $redirect = redirect()->route('member.config', $isClassic ? ['category' => $category->value] : []);

        return $isClassic || $flashOnModern ? $redirect->with('status', __('Settings updated.')) : $redirect;
    }
}
