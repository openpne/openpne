<?php

use App\Admin\AdminApp;
use App\Admin\Http\CacheToolsController;
use App\Admin\Http\ContentController;
use App\Admin\Http\DashboardController;
use App\Admin\Http\FilesController;
use App\Admin\Http\FinderController;
use App\Admin\Http\FreshProof;
use App\Admin\Http\GroupsController;
use App\Admin\Http\InvitesController;
use App\Admin\Http\ItemsController;
use App\Admin\Http\LookController;
use App\Admin\Http\MailTemplatesController;
use App\Admin\Http\MembersController;
use App\Admin\Http\OperationHistoryController;
use App\Admin\Http\ProposalsController;
use App\Admin\Http\SettingsController;
use App\Admin\Http\SettingsIndexController;
use App\Admin\Http\SiteReportController;
use App\Admin\Http\SurfaceModeController;
use App\Admin\Members\MemberOperation;
use App\Auth\PassportKeys;
use App\Auth\ProxySignIn\ProxySignIn;
use App\Auth\Reauth\ReauthPurpose;
use App\Captcha\Captcha;
use App\Compat\Openpne3Address;
use App\Features\AiAccount\AiAccountController;
use App\Features\AiAccount\AiCallController;
use App\Features\Auth\AdminEntryController;
use App\Features\Auth\ExternalSignInController;
use App\Features\Auth\JoinWithoutEmailController;
use App\Features\Auth\PasskeyChallengeController;
use App\Features\Auth\PasskeyLoginController;
use App\Features\Auth\RegistrationController;
use App\Features\Auth\ResetPasswordController;
use App\Features\Block\BlockController;
use App\Features\Compose\EditorPreferenceController;
use App\Features\Compose\PreviewController;
use App\Features\Diary\DiaryCommentController;
use App\Features\Diary\DiaryController;
use App\Features\Diary\DiaryReactionController;
use App\Features\DirectMessage\ConversationController;
use App\Features\DirectMessage\DirectMessageController;
use App\Features\Friend\FriendController;
use App\Features\Group\GroupController;
use App\Features\Group\GroupCoverController;
use App\Features\Group\GroupMemberManageController;
use App\Features\Group\GroupPhotoController;
use App\Features\GroupCalendar\GroupCalendarController;
use App\Features\GroupCalendar\OwnCalendarController;
use App\Features\GroupEvent\GroupEventCommentController;
use App\Features\GroupEvent\GroupEventController;
use App\Features\GroupEvent\GroupEventNonMemberController;
use App\Features\GroupEvent\GroupEventParticipationController;
use App\Features\GroupEvent\GroupEventReactionController;
use App\Features\GroupTalk\GroupTalkController;
use App\Features\GroupTalk\GroupTalkReactionController;
use App\Features\GroupTalk\GroupTalkSearchController;
use App\Features\GroupTalk\SavedMessageController;
use App\Features\GroupTodo\GroupTodoController;
use App\Features\GroupTopic\GroupBoardSearchController;
use App\Features\GroupTopic\GroupTopicCommentController;
use App\Features\GroupTopic\GroupTopicController;
use App\Features\GroupTopic\GroupTopicReactionController;
use App\Features\Home\FirstStepsController;
use App\Features\Home\HomeController;
use App\Features\Home\HomeIssueController;
use App\Features\Home\LookBackController;
use App\Features\Home\UnreadCountsController;
use App\Features\Member\ClassicAdminBarController;
use App\Features\Member\EmailChangeLinkController;
use App\Features\Member\InviteController;
use App\Features\Member\MemberAvatarController;
use App\Features\Member\MemberConfigController;
use App\Features\Member\MemberCoverController;
use App\Features\Member\MemberDeviceController;
use App\Features\Member\MemberExternalAccountController;
use App\Features\Member\MemberMfaController;
use App\Features\Member\MemberPasskeyController;
use App\Features\Member\MemberRecoveryCodesController;
use App\Features\Member\MemberSearchController;
use App\Features\Member\ReauthController;
use App\Features\Member\ReauthExternalController;
use App\Features\Member\ReauthPasskeyController;
use App\Features\Member\RowActionsHintController;
use App\Features\Member\SecondFactorUndoController;
use App\Features\Notifications\NotificationCenterController;
use App\Features\Notifications\NotificationFeedController;
use App\Features\Notifications\NotificationSettingsController;
use App\Features\Notifications\PushSubscriptionController;
use App\Features\PasswordHelp\PasswordCodeController;
use App\Features\PasswordHelp\PasswordHelpController;
use App\Features\PasswordHelp\PasswordHelpersController;
use App\Features\PasswordHelp\PasswordHelpRequestController;
use App\Features\Polls\PollController;
use App\Features\Profile\ProfileController;
use App\Features\Search\SearchController;
use App\Features\Search\SearchKind;
use App\Features\Stickers\GroupStickerController;
use App\Features\Timeline\TimelineController;
use App\Features\Timeline\TimelineReactionController;
use App\Features\UploadFile\UploadFileController;
use App\Files\AppIcon;
use App\Files\SiteIcon;
use App\Files\SiteIconState;
use App\Http\Controllers\Admin\AdminFileController;
use App\Http\Controllers\Admin\MemberExportController;
use App\Http\Controllers\Admin\SiteIconRasterController;
use App\Http\Controllers\AppIconController;
use App\Http\Controllers\BannerImageController;
use App\Http\Controllers\CustomizingCssController;
use App\Http\Controllers\FileController;
use App\Http\Controllers\ImageController;
use App\Http\Controllers\LegacyActivityController;
use App\Http\Controllers\LegacyUploadFileController;
use App\Http\Controllers\LinkCardImageController;
use App\Http\Controllers\LinkCardVisibilityController;
use App\Http\Controllers\PolicyController;
use App\Http\Controllers\PublicFileController;
use App\Http\Controllers\SecurityTxtController;
use App\Http\Controllers\SignedInDownloadController;
use App\Http\Controllers\SiteIconController;
use App\Http\Controllers\UploadBoxFileController;
use App\Http\Middleware\AsBackgroundFetch;
use App\Http\Middleware\EnsureFeatureEnabled;
use App\Http\Middleware\EnsureMemberInviteAllowed;
use App\Http\Middleware\EnsureOpenRegistration;
use App\Http\Middleware\EnsurePasswordSignIn;
use App\Http\Middleware\EnsureTimelinePostingEnabled;
use App\Http\Middleware\EnsureWebPublicDiaryEnabled;
use App\Http\Middleware\LandOnDownloadPage;
use App\Http\Middleware\NoReferrer;
use App\Http\Middleware\NoStore;
use App\Http\Middleware\RedirectOpenpne2Urls;
use App\Http\Middleware\RequireReauthLogin;
use App\Http\Middleware\SetLocale;
use App\Mcp\OAuth\ApproveController;
use App\Mcp\OAuth\AuthorizeController;
use App\Mcp\OAuth\ConsentPage;
use App\Mcp\OAuth\DenyController;
use App\Models\Group;
use App\Models\Member;
use App\Support\BrandColor;
use App\Support\ClassicErrorPage;
use App\Support\Feature;
use App\Support\SameOriginReferer;
use App\Support\SurfaceResolver;
use Illuminate\Http\Request;
use Illuminate\Routing\RedirectController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

// OpenPNE 3 member/home, guest-reachable, so it carries auth.session itself: a session whose
// password hash is stale must not keep reading member content.
Route::get('/', [HomeController::class, 'index'])->middleware([RedirectOpenpne2Urls::class, 'auth.session'])->name('home');

// OpenPNE 3 member_index alias (/member) for the same member/home portal.
Route::get('/member', fn () => redirect('/'))->name('member.index_compat');

Route::post('/locale', function (Request $request) {
    $locale = $request->input('locale');
    if (in_array($locale, SetLocale::SUPPORTED_LOCALES, strict: true)) {
        $request->session()->put('locale', $locale);
        // Written to both the column and the session so the two never disagree for a member.
        $member = $request->user('member');
        if ($member instanceof Member) {
            $member->forceFill(['locale' => $locale])->save();
        }
    }

    // A full page load leaves nothing that was drawn, or fetched ahead, in the old locale.
    $target = SameOriginReferer::namedOr($request, route('home'));
    if ($request->header('X-Inertia')) {
        return Inertia::location($target);
    }

    return redirect($target);
})->name('locale.switch');

// A bookmark from when the panel had its own login; under /admin, so a guest is sent to the member login first.
Route::redirect('/admin/login', '/admin')->name('admin.login.legacy');

// Of the admin screens' own, for EnsureAdministrator leaves it alone: a lapsed proof or a role taken away does not keep one signed in.
Route::post('/admin/logout', function (Request $request) {
    Auth::guard('member')->logout();
    $request->session()->invalidate();
    $request->session()->regenerateToken();

    return redirect()->to(ProxySignIn::logoutUrl($request) ?? route('login'));
})->name('admin.logout');

// Under /admin so EnsureAdministrator gates it; SetLocale reads it on the admin realm.
Route::post('/admin/locale/session', function (Request $request) {
    $locale = $request->input('locale');
    if (in_array($locale, SetLocale::SUPPORTED_LOCALES, strict: true)) {
        $request->session()->put(SetLocale::ADMIN_SESSION_KEY, $locale);
    }

    return response()->noContent();
})->name('locale.switch.session');

// Under /admin so EnsureAdministrator gates it.
Route::post('/admin/members/export', MemberExportController::class)->name('admin.members.export');

// The screens of the admin app (App\Admin\AdminApp). Under /admin so EnsureAdministrator gates them, and kept by no browser:
// after a sign-out, Back with the network cut off would show the members and their addresses.
Route::middleware(NoStore::class.':recorded')->group(function () {
    Route::prefix('/admin/members')->name('admin.members')->group(function () {
        Route::get('/', [MembersController::class, 'index']);
        Route::post('/proof', FreshProof::class)->name('.proof');
        Route::post('/fields', [MembersController::class, 'updateSeveral'])->name('.fields');
        Route::get('/{member}/edit', [MembersController::class, 'edit'])->whereNumber('member')->name('.edit')->missing(fn (Request $request) => MembersController::gone($request));
        Route::post('/{member}/fields', [MembersController::class, 'update'])->whereNumber('member')->name('.update')->missing(fn (Request $request) => MembersController::gone($request));
        Route::post('/{member}/{operation}', [MembersController::class, 'operate'])->whereNumber('member')->whereIn('operation', MemberOperation::cases())->name('.operate')
            ->missing(fn (Request $request) => MembersController::gone($request));
    });
    Route::prefix('/admin/posts')->name('admin.posts')->group(function () {
        Route::get('/', [ContentController::class, 'index']);
        Route::get('/{kind}/{id}', [ContentController::class, 'read'])->where('id', '[0-9]{1,18}')->name('.read');
        Route::delete('/{kind}/{id}', [ContentController::class, 'destroy'])->where('id', '[0-9]{1,18}')->name('.destroy');
    });
    Route::prefix('/admin/files')->name('admin.files')->group(function () {
        Route::get('/', [FilesController::class, 'index']);
        Route::post('/upload', [FilesController::class, 'store'])->name('.upload');
        Route::post('/delete', [FilesController::class, 'destroy'])->name('.destroy');
    });
    Route::prefix('/admin/groups')->name('admin.groups')->missing(fn (Request $request) => GroupsController::gone($request))->group(function () {
        Route::get('/', [GroupsController::class, 'index']);
        Route::get('/{group}/edit', [GroupsController::class, 'edit'])->whereNumber('group')->name('.edit');
        Route::post('/{group}', [GroupsController::class, 'update'])->whereNumber('group')->name('.update');
        Route::delete('/{group}', [GroupsController::class, 'destroy'])->whereNumber('group')->name('.destroy');
        Route::post('/{group}/default', [GroupsController::class, 'makeDefault'])->whereNumber('group')->name('.default');
        Route::post('/{group}/members', [GroupsController::class, 'addAllMembers'])->whereNumber('group')->name('.members');
    });
    Route::prefix('/admin/proposals')->name('admin.proposals')->missing(fn () => ProposalsController::answered())->group(function () {
        Route::get('/', [ProposalsController::class, 'index']);
        Route::post('/decline', [ProposalsController::class, 'declineShown'])->name('.decline_shown');
        Route::post('/{proposal}/approve', [ProposalsController::class, 'approve'])->whereNumber('proposal')->name('.approve');
        Route::post('/{proposal}/decline', [ProposalsController::class, 'decline'])->whereNumber('proposal')->name('.decline');
    });
    Route::get('/admin/settings', SettingsIndexController::class)->name('admin.settings_index');
    Route::get('/admin/finder', FinderController::class)->name('admin.finder');
    Route::get('/admin/operations', OperationHistoryController::class)->name('admin.operations');
    // The addresses of the lists that the posts screen took the place of.
    foreach (['diaries' => 'diaries', 'diary-comments' => 'diary-comments', 'group-topics' => 'topics', 'group-events' => 'events'] as $old => $kind) {
        Route::redirect("/admin/{$old}/{any?}", "/admin/posts?kind={$kind}")->where('any', '.*');
    }
    Route::get('/admin', [DashboardController::class, 'show'])->name('admin.dashboard');
    Route::post('/admin/dashboard/default-group', [DashboardController::class, 'createDefaultGroup'])->name('admin.dashboard.default_group');
    Route::prefix('/admin/invite-members')->name('admin.invites')->group(function () {
        Route::get('/', [InvitesController::class, 'index']);
        Route::post('/', [InvitesController::class, 'send'])->name('.send');
        Route::post('/revoke', [InvitesController::class, 'revoke'])->name('.revoke');
        Route::post('/links/{link}/stop', [InvitesController::class, 'stopLink'])->whereNumber('link')->name('.stop_link')
            ->missing(fn () => InvitesController::linkGone());
    });
    Route::prefix('/admin/{items}')->where(['items' => implode('|', array_keys(AdminApp::items())), 'id' => '[0-9]{1,18}'])->name('admin.items')->group(function () {
        Route::get('/', [ItemsController::class, 'index']);
        Route::post('/', [ItemsController::class, 'store'])->name('.store');
        Route::get('/create', [ItemsController::class, 'create'])->name('.create');
        Route::put('/order', [ItemsController::class, 'reorder'])->name('.reorder');
        Route::get('/{id}/edit', [ItemsController::class, 'edit'])->name('.edit');
        Route::post('/{id}', [ItemsController::class, 'update'])->name('.update');
        Route::put('/{id}/enabled', [ItemsController::class, 'enable'])->name('.enable');
        Route::delete('/{id}', [ItemsController::class, 'destroy'])->name('.destroy');
    });
    Route::get('/admin/look', [LookController::class, 'show'])->name('admin.look');
    Route::get('/admin/look/preview', [LookController::class, 'preview'])->name('admin.look.preview');
    Route::post('/admin/look/render', [LookController::class, 'render'])->name('admin.look.render');
    Route::post('/admin/look', [LookController::class, 'update'])->name('admin.look.update');
    // The screens it took the place of, for a bookmark or a link in a note.
    foreach (['branding-settings', 'login-screen-settings', 'landing-page-settings'] as $former) {
        // GET alone, so that a save from a page opened before is refused and not dropped.
        Route::get("/admin/{$former}", RedirectController::class)->defaults('destination', '/admin/look')->defaults('status', 302);
    }
    Route::whereIn('settings', array_keys(AdminApp::settings()))->group(function () {
        Route::get('/admin/{settings}', [SettingsController::class, 'show'])->name('admin.settings');
        Route::put('/admin/{settings}', [SettingsController::class, 'update'])->name('admin.settings.update');
    });
    Route::prefix('/admin/mail-template-settings')->name('admin.mail_templates')->group(function () {
        Route::get('/', [MailTemplatesController::class, 'index']);
        Route::post('/test', [MailTemplatesController::class, 'test'])->name('.test');
        Route::get('/{template}/edit', [MailTemplatesController::class, 'edit'])->name('.edit');
        Route::put('/{template}', [MailTemplatesController::class, 'update'])->name('.update');
    });
    Route::get('/admin/cache-tools', [CacheToolsController::class, 'show'])->name('admin.cache_tools');
    Route::post('/admin/cache-tools/clear', [CacheToolsController::class, 'clear'])->name('admin.cache_tools.clear');
    Route::get('/admin/site-report', SiteReportController::class)->name('admin.site_report');
    Route::put('/admin/sns-base-settings/surface-mode', SurfaceModeController::class)->name('admin.surface_mode');
});

// Under /admin so EnsureAdministrator gates it.
Route::post('/admin/site-icon/raster', [SiteIconRasterController::class, 'store'])->name('admin.site_icon.raster');

// Public, yet auth.session: without it a session whose password hash is stale keeps a non-null
// viewer here, and every gate downstream reads that viewer's clearance.
Route::middleware('auth.session')->group(function () {
    Route::get('/member/{member}', [ProfileController::class, 'show'])
        ->whereNumber('member')->name('member.profile.show');
    // OpenPNE 3 member_profile_raw: its trailing splat matched extra segments, so {tail} is captured
    // and ignored.
    Route::get('/member/profile/id/{member}/{tail?}', fn (int $member) => redirect()->route('member.profile.show', ['member' => $member]))
        ->whereNumber('member')->where('tail', '.*')->name('member.profile.raw_compat');
    // OpenPNE 3's page of a member's photos: a member has one here, shown on the profile.
    Route::get('/friend/showImage/{member}', fn (int $member) => redirect()->route('member.profile.show', ['member' => $member]))
        ->whereNumber('member')->name('member.profile.photos_compat');
});

// Fortify's own routes are off: its /user/two-factor-* endpoints would bypass this app's re-auth
// and session-revocation contract (docs/internals/security.md), so the routes used are declared here.
Route::middleware([NoReferrer::class, 'throttle:password-reset'])->group(function () {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])
        ->middleware('guest:member')->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])
        ->middleware([EnsurePasswordSignIn::class, 'guest:member', 'throttle:login'])->name('login.store');
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
        ->middleware('auth:member')->name('logout');

    Route::get('/forgot-password', [PasswordResetLinkController::class, 'create'])
        ->middleware([EnsurePasswordSignIn::class, 'guest:member'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetLinkController::class, 'store'])
        ->middleware([EnsurePasswordSignIn::class, 'guest:member'])->name('password.email');
    Route::get('/reset-password/{token}', [ResetPasswordController::class, 'create'])
        ->middleware([EnsurePasswordSignIn::class, 'guest:member', NoStore::class])->name('password.reset');
    Route::post('/reset-password', [ResetPasswordController::class, 'store'])
        ->middleware([EnsurePasswordSignIn::class, 'guest:member'])->name('password.update');

    // The challenge GET is deliberately unthrottled (vendor parity): a refresh or back-navigation
    // render must not consume the code-guess budget before the member has typed anything.
    Route::get('/two-factor-challenge', [TwoFactorAuthenticatedSessionController::class, 'create'])
        ->middleware([EnsurePasswordSignIn::SECOND_STEP, 'guest:member'])->name('two-factor.login');
    Route::post('/two-factor-challenge', [TwoFactorAuthenticatedSessionController::class, 'store'])
        ->middleware([EnsurePasswordSignIn::SECOND_STEP, 'guest:member', 'throttle:two-factor'])->name('two-factor.login.store');

    // The options GET carries no limiter, as at the login screen; an assertion cannot be guessed, so
    // its POST shares the login screen's per-IP budget, and only the recovery code is keyed by member.
    Route::get('/login/passkey', [PasskeyChallengeController::class, 'create'])
        ->middleware([EnsurePasswordSignIn::SECOND_STEP, 'guest:member'])->block()->name('login.passkey');
    Route::get('/login/passkey/options', [PasskeyChallengeController::class, 'options'])
        ->middleware([EnsurePasswordSignIn::SECOND_STEP, 'guest:member'])->block()->name('login.passkey.options');
    Route::post('/login/passkey', [PasskeyChallengeController::class, 'store'])
        ->middleware([EnsurePasswordSignIn::SECOND_STEP, 'guest:member', 'throttle:passkey-login'])->block()->name('login.passkey.store');
    Route::post('/login/passkey/recovery', [PasskeyChallengeController::class, 'recovery'])
        ->middleware([EnsurePasswordSignIn::SECOND_STEP, 'guest:member', 'throttle:passkey-challenge'])->block()->name('login.passkey.recovery');

    // The callback stands outside the guest gate, as a member comes back through it who connects an account.
    Route::controller(ExternalSignInController::class)->prefix('/login/with/{provider}')->where(['provider' => '[a-z][a-z0-9_]*'])->middleware([NoStore::class, 'throttle:external-sign-in'])->group(function () {
        Route::get('/', 'start')->middleware('guest:member')->block()->name('login.with');
        Route::get('/callback', 'callback')->block()->name('login.with.callback');
    });

    // The options GET carries no passkey limiter (the group's password-reset limiter is name-filtered
    // to the reset routes): the login page's autofill fetches it on every view.
    Route::get('/passkeys/login/options', [PasskeyLoginController::class, 'index'])
        ->middleware([EnsurePasswordSignIn::class, 'guest:member'])->name('passkey.login-options');
    Route::post('/passkeys/login', [PasskeyLoginController::class, 'store'])
        ->middleware([EnsurePasswordSignIn::class, 'guest:member', 'throttle:passkey-login'])->name('passkey.login');
});

// For members no mail reaches.
Route::middleware([NoReferrer::class, NoStore::class, EnsurePasswordSignIn::class])->prefix('/password-help')->controller(PasswordHelpController::class)->group(function () {
    Route::get('/', 'start')->name('password_help');
    Route::post('/code', 'useCode')->middleware('throttle:password-help')->name('password_help.code');
    Route::get('/done', 'done')->name('password_help.done');
    Route::post('/ask', [PasswordHelpRequestController::class, 'ask'])->middleware('throttle:password-help')->name('password_help.ask');
    Route::get('/asked/{token}', [PasswordHelpRequestController::class, 'show'])->where('token', '[a-f0-9]{8}[A-Za-z0-9]{32}')->middleware('throttle:60,1')->name('password_help.asked');
    Route::post('/asked/{token}', [PasswordHelpRequestController::class, 'setPassword'])->where('token', '[a-f0-9]{8}[A-Za-z0-9]{32}')->middleware('throttle:password-page')->name('password_help.asked.set');
    Route::get('/{token}', 'show')->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:60,1')->name('password_help.show');
    Route::post('/{token}', 'setPassword')->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:password-page')->name('password_help.set');
});

// OpenPNE 3 member/login.
Route::get('/member/login/{tail?}', fn () => redirect()->route('login'))
    ->where('tail', '.*')->name('member.login_compat');

// OpenPNE 3 GET /leave; its POST is deliberately not carried, since the submit is member.config.withdrawal.
Route::get('/leave', fn () => redirect()->route('member.config', ['category' => 'withdrawal']))
    ->name('member.leave_compat');

// OpenPNE 3 sites carrying the notification extension served its settings at
// member/configNotification (a global-fallback URL, no named route); OpenPNE serves them as
// the member-config notification category.
Route::get('/member/configNotification', fn () => redirect()->route('member.config', ['category' => 'notification']))
    ->name('member.config_notification_compat');

// Neither guest- nor auth-restricted (the link may be opened on another device), and the change
// happens on POST so a mail scanner's prefetch cannot consume the token.
Route::get('/member/config/email/confirm/{token}', [EmailChangeLinkController::class, 'confirmEmailForm'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware([NoReferrer::class, NoStore::class, 'throttle:30,1'])->name('member.config.email.confirm');
Route::post('/member/config/email/confirm/{token}', [EmailChangeLinkController::class, 'confirmEmail'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware([NoReferrer::class, NoStore::class, 'throttle:30,1'])->name('member.config.email.confirm.submit');

// Same shape as confirmation, with its own token, so the old-address holder can void a change
// without signing in.
Route::get('/member/config/email/cancel/{token}', [EmailChangeLinkController::class, 'cancelEmailForm'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware([NoReferrer::class, NoStore::class, 'throttle:30,1'])->name('member.config.email.cancel');
Route::post('/member/config/email/cancel/{token}', [EmailChangeLinkController::class, 'cancelEmail'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware([NoReferrer::class, NoStore::class, 'throttle:30,1'])->name('member.config.email.cancel.submit');

// Same shape again, for the mail about a newly registered passkey or authenticator app.
Route::get('/member/config/second-factor/undo/{token}', [SecondFactorUndoController::class, 'show'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware([NoReferrer::class, NoStore::class, 'throttle:30,1'])->name('member.second-factor.undo');
Route::post('/member/config/second-factor/undo/{token}', [SecondFactorUndoController::class, 'store'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware([NoReferrer::class, NoStore::class, 'throttle:30,1'])->name('member.second-factor.undo.submit');

// OpenPNE 3 opAuthMailAddress: its id + token scheme cannot be honored by Fortify, so both entry
// points restart at the request form.
Route::get('/opAuthMailAddress/passwordRecovery', fn () => redirect()->route('password.request'))
    ->name('auth.password_recovery_compat');
Route::get('/opAuthMailAddress/passwordRecoveryComplete', fn () => redirect()->route('password.request'))
    ->name('auth.password_recovery_complete_compat');

// OpenPNE 3's mailed registration link (/member/register/token/<t> or ?token=); its token is not honoured.
Route::get('/member/register/{tail?}', [RegistrationController::class, 'legacyLink'])
    ->where('tail', '.*')->middleware(NoReferrer::class)->name('register.legacy_compat');

Route::middleware(['guest', NoReferrer::class, EnsureOpenRegistration::class])->controller(RegistrationController::class)->group(function () {
    // Not kept for Back: each send takes a render of its own (SpamTrap), and would else be dropped unsaid.
    Route::get('/register', 'requestForm')->middleware(NoStore::class.':recorded')->name('register');
    Route::post('/register', 'request')->middleware('throttle:register-email')->name('register.request');
    Route::get('/register/sent', 'sent')->name('register.sent');
});
// What a member's invite link opens. show is outside the guest gate so that a member trying their own link is told what it is for.
Route::middleware([NoReferrer::class, EnsureMemberInviteAllowed::class])->controller(RegistrationController::class)->group(function () {
    Route::get('/invite/sent', 'sent')->middleware('guest')->name('invite_link.sent');
    Route::get('/invite/{token}', 'inviteForm')->where('token', '[A-Za-z0-9]{24}')
        ->middleware([NoStore::class.':recorded', 'throttle:invite-link'])->name('invite_link.show');
    Route::post('/invite/{token}', 'inviteRequest')->where('token', '[A-Za-z0-9]{24}')
        ->middleware(['guest', 'throttle:register-email'])->name('invite_link.request');
});
Route::post('/invite/{token}/join', [JoinWithoutEmailController::class, 'store'])->where('token', '[A-Za-z0-9]{24}')
    ->middleware([NoReferrer::class, NoStore::class, 'guest', 'throttle:invite-link'])->name('invite_link.join');
// Outside both the guest and the open-registration gates: a member on the invite screen sends it too.
Route::post('/register/capacity-request', [RegistrationController::class, 'capacityRequest'])
    ->middleware([NoReferrer::class, 'throttle:capacity-request'])->name('register.capacity-request');
// The completion half sits outside EnsureOpenRegistration because an invited member must finish in
// any mode their link allows; the controller re-checks the mode against the token's origin.
Route::middleware(['guest', NoReferrer::class, NoStore::class])->controller(RegistrationController::class)->group(function () {
    Route::get('/register/{token}', 'form')->where('token', '[A-Za-z0-9]{40}')
        ->middleware('throttle:register-complete')->name('register.form');
    Route::post('/register/{token}', 'register')->where('token', '[A-Za-z0-9]{40}')
        ->middleware('throttle:register-complete')->name('register.complete');
});

// Public: someone deciding whether to join reads them before they have an account.
Route::get('/terms', [PolicyController::class, 'terms'])->name('policy.terms');
Route::get('/privacy', [PolicyController::class, 'privacy'])->name('policy.privacy');
Route::get('/userAgreement', fn () => redirect()->route('policy.terms', [], 301))->name('policy.terms_compat');
Route::get('/default/userAgreement', fn () => redirect()->route('policy.terms', [], 301))->name('policy.terms.default_compat');
Route::get('/privacyPolicy', fn () => redirect()->route('policy.privacy', [], 301))->name('policy.privacy_compat');
Route::get('/default/privacyPolicy', fn () => redirect()->route('policy.privacy', [], 301))->name('policy.privacy.default_compat');

Route::get('/altcha/challenge', fn (Captcha $captcha) => response()->json($captcha->challenge()))
    ->middleware(['throttle:captcha-challenge', AsBackgroundFetch::class])->name('altcha.challenge');

// Standalone display with a site-wide scope: without it iOS overlays a title bar on every in-app
// navigation.
Route::get('/manifest.webmanifest', fn () => response()->json([
    'name' => sns_name(),
    'short_name' => sns_name(),
    'start_url' => '/',
    'scope' => '/',
    'display' => 'standalone',
    'background_color' => '#ffffff',
    'theme_color' => brand_color() ?? BrandColor::DEFAULT,
    'icons' => [
        ['src' => app_icon_url(192), 'sizes' => '192x192', 'type' => 'image/png'],
        ['src' => app_icon_url(512), 'sizes' => '512x512', 'type' => 'image/png'],
        // The generated icon fills its square and keeps the letter in the middle, so Android may cut it to its own shape.
        ...(app(SiteIcon::class)->state() === SiteIconState::Uploaded ? [] : [
            ['src' => app_icon_url(192), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'maskable'],
            ['src' => app_icon_url(512), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
        ]),
    ],
], options: JSON_UNESCAPED_SLASHES)->header('Content-Type', 'application/manifest+json'))->name('webmanifest');

// Both segments are constrained here: an unlisted size must 404 before a typed int parameter rejects
// it as a 500.
Route::get('/app-icon/{token}/{size}.png', [AppIconController::class, 'show'])
    ->where(['token' => '[A-Za-z0-9_.-]+', 'size' => implode('|', AppIcon::SIZES)])
    ->name('app_icon');
Route::get('/site-icon/{size}.png', [SiteIconController::class, 'png'])
    ->where('size', implode('|', AppIcon::SIZES))
    ->name('site_icon');
Route::get('/favicon.svg', [SiteIconController::class, 'svg'])->name('favicon.svg');
Route::get('/favicon.ico', [SiteIconController::class, 'ico'])->name('favicon.ico');

// Without the web group's middleware: a fetch must not start a session or set a cookie.
Route::get('/.well-known/security.txt', SecurityTxtController::class)
    ->withoutMiddleware('web')
    ->name('security_txt');

// OpenPNE 3 /cache/css/customizing.css, served from the database rather than a written cache file.
Route::get('/cache/css/customizing.css', [CustomizingCssController::class, 'show'])->name('design.customizing_css');

// Public, as OpenPNE 3 banners show to guests; the controller serves banner-owned files only.
Route::get('/banner/image/{file:name}', [BannerImageController::class, 'show'])->name('banner.image');

// No login; the controller serves only files explicitly marked public.
Route::get('/file/public/{file:name}', [PublicFileController::class, 'show'])->name('file.public');

// Under /admin so EnsureAdministrator gates it, deliberately bypassing FilePolicy: an administrator may
// inspect any file. By id, because an OpenPNE 3 upload's name holds slashes.
Route::get('/admin/file/{file}/raw', [AdminFileController::class, 'show'])->whereNumber('file')->name('admin.file.raw');

// Login-free so a web-public page's bytes render for the guest reading it, with FilePolicy gating
// every fetch by the owning entity; auth.session for the same reason as the profile route.
Route::middleware('auth.session')->group(function () {
    Route::get('/file/{file:name}', [FileController::class, 'show'])->name('file.show');

    // The size must be whitelisted (ImageTransform), so arbitrary sizes 404.
    Route::get('/cache/img/{format}/{geometry}/{name}.{ext}', [ImageController::class, 'show'])
        ->where([
            'format' => 'jpg|png|gif|webp',
            // `_a` only here: the link-card route has no animated form (docs/internals/link-cards.md, "The image is copied, and the order of checks is the safety").
            'geometry' => 'w[0-9]*_h[0-9]*(_sq|_a)?',
            // `.` is admitted because OpenPNE 3 file names allow [\w._-]; the pattern is not the gate,
            // since the File-name lookup and Flysystem's traversal guard decide what is served.
            'name' => '[A-Za-z0-9_.-]+',
            'ext' => 'jpg|png|gif|webp',
        ])
        ->name('image.show');
});

// Authorised through the post named in the URL, not the file: the same card can sit under a
// world-readable diary and a private one at once.
Route::middleware('auth.session')->group(function () {
    Route::get('/linkCard/{context}/{record}/img/{format}/{geometry}/{name}.{ext}', [LinkCardImageController::class, 'show'])
        ->where([
            // A closed list, not a class name: the URL may choose which post is consulted, never
            // which model the app resolves.
            'context' => 'diary|topic|event|timeline|talk|diaryComment|topicComment|eventComment',
            'record' => '[0-9]+',
            'format' => 'jpg|png|gif|webp',
            // A box is required: the bare `w_h` canonical is the one form that may keep frames, and a card shows a still.
            'geometry' => 'w[0-9]+_h[0-9]+(_sq)?',
            'name' => '[A-Za-z0-9_.-]+',
            'ext' => 'jpg|png|gif|webp',
        ])
        ->name('linkCard.image');
});

// Guest-reachable as in OpenPNE 3 (`is_secure: false`); the feature gate precedes the web-public
// gate so a switched-off diary 404s the guest too.
Route::middleware(['auth.session', EnsureFeatureEnabled::class.':diary', EnsureWebPublicDiaryEnabled::class])->group(function () {
    // OpenPNE 3 diary_index forwarded /diary to the list action; redirected here (URL preserved,
    // canonical URL is /diary/list).
    Route::get('/diary', fn () => redirect()->route('diary.list'))->name('diary.index_compat');

    Route::prefix('diary')->controller(DiaryController::class)->group(function () {
        // Literal-prefix routes must precede the {diary} wildcard.
        Route::get('/search', 'search')->middleware('throttle:search')->name('diary.search');
        Route::get('/list', 'list')->name('diary.list');
        Route::get('/listMember/{member?}', 'listMember')->whereNumber('member')->middleware('throttle:search')->name('diary.list_member');
        // Calendar archive: same listMember view narrowed to a month or day.
        Route::get('/listMember/{member}/{year}/{month}/{day?}', 'listMemberArchive')
            ->where(['member' => '[0-9]+', 'year' => '[12][0-9]{3}', 'month' => '0?[1-9]|1[0-2]', 'day' => '0?[1-9]|[12][0-9]|3[01]'])
            ->middleware('throttle:search')
            ->name('diary.list_member.archive');
        Route::get('/{diary}', 'show')->whereNumber('diary')->name('diary.show');
    });
});

// Open to a guest, as the post it leads to may be.
Route::get('/polls/{poll}', [PollController::class, 'show'])->whereNumber('poll')
    ->middleware(['auth.session', EnsureFeatureEnabled::class.':polls'])->name('polls.show');

// OpenPNE 3 member/invite.
Route::middleware(['auth', 'auth.session', EnsureMemberInviteAllowed::class])->controller(InviteController::class)->group(function () {
    Route::get('/invite', 'show')->name('member.invite');
    Route::post('/invite', 'submit')->middleware('throttle:member-invite')->name('member.invite.submit');
    Route::post('/invite/links', 'createLink')->middleware('throttle:invite-link-create')->name('member.invite_link.store');
    Route::post('/invite/links/{inviteLink}/delete', 'stopLink')->whereNumber('inviteLink')->name('member.invite_link.destroy');
});

// Outside `auth`, so a guest is counted before the controller sends them to log in
// (docs/internals/mcp.md, "Signing in from a client").
if (PassportKeys::present()) {
    Route::get('/oauth/authorize', [AuthorizeController::class, 'authorize'])
        ->middleware(['auth.session', EnsureFeatureEnabled::class.':mcp', 'throttle:oauth-authorize'])
        ->name('passport.authorizations.authorize');
}

// auth.session (AuthenticateSession) drops a logged-in session on its next protected request once
// the member's password hash changes.
Route::middleware(['auth', 'auth.session'])->group(function () {
    Route::get('/dashboard', [HomeController::class, 'dashboard'])->name('dashboard');

    // Each OpenPNE 3 confirmation category lands where its requests are answered now; no category
    // lands on the friend requests by choice, since OpenPNE 3 listed nothing for it.
    Route::get('/confirmation', function (Request $request) {
        $category = $request->query('category') ?? 'friend_confirm';
        abort_unless(in_array($category, ['friend_confirm', 'community_confirm', 'community_admin_request', 'community_sub_admin_request'], true), 404);

        if ($category === 'friend_confirm') {
            return redirect()->route('friend.requests');
        }

        // A nomination is answered from the banner on its own group's top, on either surface.
        $nominating = $category === 'community_admin_request' && Feature::Group->enabled()
            ? Group::where('pending_admin_member_id', $request->user()->getKey())->orderBy('id')->first()
            : null;
        if ($nominating !== null) {
            return redirect()->route('group.show', ['group' => $nominating->getKey()]);
        }

        // Join requests are listed on the Classic home and on the Modern digest.
        return SurfaceResolver::resolve($request, 'home') === SurfaceResolver::MODERN
            ? redirect()->route('dashboard')
            : redirect()->route('home');
    })->name('confirmation.list_compat');

    // The OAuth consent screen, the one session-bound step of the token realm
    // (docs/internals/mcp.md, "Signing in from a client"); the rest is in routes/ai.php.
    if (PassportKeys::present()) {
        Route::middleware(EnsureFeatureEnabled::class.':mcp')->group(function () {
            Route::get('/oauth/consent/{request}', [ConsentPage::class, 'show'])->name('mcp.oauth.consent.show');
            Route::post('/oauth/authorize', [ApproveController::class, 'consent'])
                ->middleware('throttle:ai-manage')->name('passport.authorizations.approve');
            Route::delete('/oauth/authorize', [DenyController::class, 'deny'])
                ->middleware('throttle:ai-manage')->name('passport.authorizations.deny');
        });
    }

    // OpenPNE 3 upload-plugin links (/f/show/{id}.{ext}); the extension is whatever the uploader's name ended in.
    Route::get('/f/show/{file}', [LegacyUploadFileController::class, 'show'])->middleware(LandOnDownloadPage::class)
        ->where('file', '[0-9]+(\\..*)?')->name('file.legacy_upload');
    Route::get(SignedInDownloadController::PREFIX.'/f/show/{file}', [SignedInDownloadController::class, 'legacy'])
        ->where('file', '[0-9]+(\\..*)?')->name('file.legacy_upload.signed_in');

    // An upload-box file's pasted address, outside the unit's gate so switching the page off keeps pasted links working.
    Route::get('/f/{file}', [UploadBoxFileController::class, 'show'])->middleware(LandOnDownloadPage::class)
        ->where('file', '[A-Za-z0-9]{40}(\\.[^/]*)?')->name('file.upload_box');
    Route::get(SignedInDownloadController::PREFIX.'/f/{file}', [SignedInDownloadController::class, 'uploadBox'])
        ->where('file', '[A-Za-z0-9]{40}(\\.[^/]*)?')->name('file.upload_box.signed_in');

    Route::middleware(EnsureFeatureEnabled::class.':uploadFile')->controller(UploadFileController::class)->group(function () {
        Route::get('/files', 'index')->name('upload_file.index');
        Route::post('/files', 'store')->middleware('throttle:posting')->name('upload_file.store');
        Route::delete('/files/{file}', 'destroy')->whereNumber('file')->name('upload_file.destroy');
    });

    // Shell-wide, not notification-owned, so it carries no unit gate (docs/internals/notifications.md).
    Route::get('/unread-counts', [UnreadCountsController::class, 'show'])->name('unread.counts');

    // No unit owns the issues: each band inside one is gated by its own unit as it renders
    // (docs/internals/home-issues.md).
    Route::get('/home/issues', [HomeIssueController::class, 'index'])->name('home.issues');
    Route::get('/home/latest', [HomeController::class, 'latest'])->name('home.latest');
    Route::post('/home/look-back/{type}/{id}/omit', [LookBackController::class, 'omit'])->whereNumber('id')->name('home.look_back.omit');
    Route::post('/home/look-back/{type}/{id}/restore', [LookBackController::class, 'restore'])->whereNumber('id')->name('home.look_back.restore');
    Route::get('/home/{year}', [HomeIssueController::class, 'year'])
        ->where('year', '[12][0-9]{3}')
        ->name('home.year');
    Route::get('/home/{year}/{month}', [HomeIssueController::class, 'month'])
        ->where(['year' => '[12][0-9]{3}', 'month' => '0?[1-9]|1[0-2]'])
        ->name('home.month');
    Route::get('/home/{year}/{month}/{day}', [HomeIssueController::class, 'show'])
        ->where(['year' => '[12][0-9]{3}', 'month' => '0?[1-9]|1[0-2]', 'day' => '0?[1-9]|[12][0-9]|3[01]'])
        ->name('home.issue');

    // Its own limiter: a keystroke-driven endpoint fires far more often than a post.
    Route::post('/compose/preview', [PreviewController::class, 'preview'])->middleware('throttle:preview')->name('compose.preview');
    // Unthrottled, like the /member/config/* preference POSTs.
    Route::post('/compose/editor', [EditorPreferenceController::class, 'update'])->name('compose.editor');
    // Modern-only, so it renders Inertia directly rather than through a surface twin.
    Route::get('/groups/recent', [HomeController::class, 'groupActivity'])
        ->middleware(EnsureFeatureEnabled::class.':group')->name('group.recent');

    Route::prefix('notifications')->controller(NotificationFeedController::class)->group(function () {
        Route::get('/', 'index')->name('notifications.index');
        Route::post('/read-all', 'readAll')->name('notifications.readAll');
        Route::post('/{notification}/open', 'open')->whereUuid('notification')->name('notifications.open');
    });

    // The throttle bounds the churn one member can cause reaching the controller's per-member cap.
    Route::post('/push/subscriptions', [PushSubscriptionController::class, 'store'])
        ->middleware('throttle:30,1')->name('push.subscriptions.store');
    Route::post('/push/subscriptions/delete', [PushSubscriptionController::class, 'destroy'])
        ->name('push.subscriptions.destroy');

    // The Classic header panel: its rows, and the two decisions OpenPNE 3 let a member take without
    // leaving the page.
    Route::prefix('notifications/center')->controller(NotificationCenterController::class)->group(function () {
        Route::get('/', 'panel')->name('notifications.center');
        Route::get('/counts', 'counts')->name('notifications.center.counts');
        // Friend decisions taken from the panel: friend-owned endpoints outside the /friend prefix,
        // so they carry the feature gate individually (the panel itself is not friend-owned).
        Route::post('/{notification}/friend-accept', 'acceptFriend')->whereUuid('notification')
            ->middleware(['throttle:friend-request', EnsureFeatureEnabled::class.':friend'])->name('notifications.center.friendAccept');
        Route::post('/{notification}/friend-reject', 'rejectFriend')->whereUuid('notification')
            ->middleware(EnsureFeatureEnabled::class.':friend')->name('notifications.center.friendReject');
    });

    Route::prefix('friend')->middleware(EnsureFeatureEnabled::class.':friend')->controller(FriendController::class)->group(function () {
        Route::get('/list', 'list')->name('friend.list');
        // OpenPNE 3's friend/manage: the member's own roster with an unlink column.
        Route::get('/manage', 'manage')->name('friend.manage');
        // The pending-request queues (received / sent) — no OpenPNE 3 page behind this; its
        // requests were answered from the notification center and home cautions.
        Route::get('/requests', 'requests')->name('friend.requests');
        Route::get('/link', 'showLink')->name('friend.link.show');
        // The spelling OpenPNE 3's own pages linked: symfony 1 put the query in the path.
        Route::get('/link/id/{id}', fn (string $id) => redirect()->route('friend.link.show', ['id' => $id]))
            ->whereNumber('id')->name('friend.link.compat');
        Route::post('/link', 'submitLink')->middleware('throttle:friend-request')->name('friend.link');
        Route::post('/accept', 'submitAccept')->middleware('throttle:friend-request')->name('friend.accept');
        Route::post('/reject', 'submitReject')->name('friend.reject');
        Route::post('/cancel', 'submitCancel')->middleware('throttle:friend-request')->name('friend.cancel');
        // A scalar id, not an implicit binding: OpenPNE 3 answers a vanished member the same way
        // it answers a non-friend — a notice on the manage page — and a binding would 404 first.
        Route::get('/unlink/{member}', 'showUnlink')->whereNumber('member')->name('friend.unlink.show');
        Route::post('/unlink/{member}', 'submitUnlink')->whereNumber('member')->name('friend.unlink.submit');
    });

    Route::prefix('block')->controller(BlockController::class)->group(function () {
        Route::get('/list', 'list')->name('block.list');
        // The list and the lifting stay open while the unit is off (docs/internals/feature-toggles.md, "What a disabled unit does not change").
        Route::middleware(EnsureFeatureEnabled::class.':block')->group(function () {
            Route::get('/add', 'showAdd')->name('block.add.show');
            Route::post('/add', 'submitAdd')->name('block.add');
        });
        Route::get('/remove/{member}', 'showRemove')->name('block.remove.show');
        Route::post('/remove/{member}', 'submitRemove')->name('block.remove.submit');
    });

    // The write half; the guest-reachable read screens are the group above.
    Route::prefix('diary')->middleware(EnsureFeatureEnabled::class.':diary')->controller(DiaryController::class)->group(function () {
        // Two gates: the lens is the friend unit, and friendships survive its toggle, so this deep
        // link would otherwise keep serving it.
        Route::get('/listFriend', 'listFriend')->middleware(EnsureFeatureEnabled::class.':friend')->name('diary.list_friend');
        Route::get('/new', 'new')->name('diary.new');
        Route::post('/create', 'store')->middleware('throttle:posting')->name('diary.store');
        Route::get('/edit/{diary}', 'edit')->whereNumber('diary')->name('diary.edit');
        Route::post('/update/{diary}', 'update')->whereNumber('diary')->middleware('throttle:posting')->name('diary.update');
        Route::get('/deleteConfirm/{diary}', 'showDelete')->whereNumber('diary')->name('diary.delete.show');
        Route::post('/delete/{diary}', 'delete')->whereNumber('diary')->name('diary.delete');
    });

    // OpenPNE 3 diaryComment.
    Route::controller(DiaryCommentController::class)->middleware(EnsureFeatureEnabled::class.':diary')->group(function () {
        // OpenPNE 3 @diary_comment_history: the diaries the viewer commented on, by last comment.
        Route::get('/diary/comment/history', 'history')->name('diary.comment.history');
        Route::post('/diary/{diary}/comment/create', 'store')->whereNumber('diary')->middleware('throttle:posting')->name('diary.comment.store');
        Route::get('/diary/comment/deleteConfirm/{comment}', 'showDelete')->whereNumber('comment')->name('diary.comment.delete.show');
        Route::post('/diary/comment/delete/{comment}', 'delete')->whereNumber('comment')->name('diary.comment.delete');
    });

    Route::middleware([EnsureFeatureEnabled::class.':diary', EnsureFeatureEnabled::class.':reactions'])->controller(DiaryReactionController::class)->group(function () {
        Route::post('/diary/{diary}/reactions', 'store')
            ->whereNumber('diary')->middleware('throttle:reaction')->name('diary.reactions.store');
        Route::post('/diary/{diary}/reactions/delete', 'delete')
            ->whereNumber('diary')->middleware('throttle:reaction')->name('diary.reactions.delete');
        Route::get('/diary/{diary}/reactions', 'index')
            ->whereNumber('diary')->middleware('throttle:reaction-read')->name('diary.reactions.index');
        Route::post('/diary/comment/{comment}/reactions', 'storeComment')
            ->whereNumber('comment')->middleware('throttle:reaction')->name('diary.comment.reactions.store');
        Route::post('/diary/comment/{comment}/reactions/delete', 'deleteComment')
            ->whereNumber('comment')->middleware('throttle:reaction')->name('diary.comment.reactions.delete');
        Route::get('/diary/comment/{comment}/reactions', 'indexComment')
            ->whereNumber('comment')->middleware('throttle:reaction-read')->name('diary.comment.reactions.index');
    });

    Route::controller(DiaryCommentController::class)->group(function () {
        // No GET delete-confirm twin — Modern confirms delete inline (Radix AlertDialog).
    });

    // Which unit the post belongs to is asked in the controller.
    Route::post('/linkCardVisibility/{context}/{record}', LinkCardVisibilityController::class)
        ->whereNumber('record')->middleware('throttle:reaction')->name('linkCard.visibility');

    // Which unit the poll's post belongs to is asked in the controller (docs/internals/polls.md).
    Route::prefix('polls/{poll}')->whereNumber('poll')->middleware(EnsureFeatureEnabled::class.':polls')->controller(PollController::class)->group(function () {
        Route::post('/vote', 'vote')->middleware('throttle:reaction')->name('polls.vote');
        Route::post('/pass', 'pass')->middleware('throttle:reaction')->name('polls.pass');
        Route::post('/close', 'close')->middleware('throttle:reaction')->name('polls.close');
        Route::post('/reopen', 'reopen')->middleware('throttle:reaction')->name('polls.reopen');
        Route::post('/delete', 'delete')->name('polls.delete');
        Route::get('/voters', 'voters')->middleware('throttle:reaction-read')->name('polls.voters');
    });

    // OpenPNE 3 opTimelinePlugin.
    Route::controller(TimelineController::class)->middleware(EnsureFeatureEnabled::class.':timeline')->group(function () {
        Route::get('/timeline', 'index')->name('timeline.index');
        Route::get('/timeline/rows', 'indexRows')->name('timeline.index.rows');
        Route::get('/timeline/friend', 'friend')->middleware(EnsureFeatureEnabled::class.':friend')->name('timeline.friend');
        Route::get('/timeline/friend/rows', 'friendRows')->middleware(EnsureFeatureEnabled::class.':friend')->name('timeline.friend.rows');
        Route::get('/member/{member}/timeline', 'member')->whereNumber('member')->name('timeline.member');
        Route::get('/member/{member}/timeline/rows', 'memberRows')->whereNumber('member')->name('timeline.member.rows');
        Route::get('/timeline/new', 'new')->middleware(EnsureTimelinePostingEnabled::class)->name('timeline.new');
        // What the compose form's @mention picker reads (JSON), on a keystroke-rate limiter like the preview's.
        Route::get('/timeline/mention-candidates', 'mentionCandidates')->middleware([EnsureTimelinePostingEnabled::class, 'throttle:mention-search'])->name('timeline.mention_candidates');
        // The tag is percent-encoded in the URL and reaches the action decoded.
        Route::get('/timeline/tag/{tag}', 'tag')->name('timeline.tag');
        Route::get('/timeline/tag/{tag}/rows', 'tagRows')->name('timeline.tag.rows');
        Route::post('/timeline/create', 'store')->middleware([EnsureTimelinePostingEnabled::class, 'throttle:posting'])->name('timeline.store');
        Route::get('/timeline/edit/{timelinePost}', 'edit')->whereNumber('timelinePost')->middleware(EnsureTimelinePostingEnabled::class)->name('timeline.edit');
        Route::post('/timeline/update/{timelinePost}', 'update')->whereNumber('timelinePost')->middleware([EnsureTimelinePostingEnabled::class, 'throttle:posting'])->name('timeline.update');
        Route::get('/timeline/deleteConfirm/{timelinePost}', 'showDelete')->whereNumber('timelinePost')->name('timeline.delete.show');
        Route::post('/timeline/delete/{timelinePost}', 'delete')->whereNumber('timelinePost')->name('timeline.delete');
        Route::post('/timeline/{timelinePost}/reply', 'storeReply')->whereNumber('timelinePost')->middleware([EnsureTimelinePostingEnabled::class, 'throttle:posting'])->name('timeline.reply.store');
        // What the Classic row's 以前のコメントを見る reads: the thread's whole reply list as an HTML
        // fragment, gated exactly as the thread page is.
        Route::get('/timeline/{timelinePost}/replies', 'replies')->whereNumber('timelinePost')->name('timeline.replies');
        Route::get('/timeline/{timelinePost}', 'show')->whereNumber('timelinePost')->name('timeline.show');
    });

    // Two URLs rather than one toggle, as the talk's (group.talk.reactions.*).
    Route::middleware([EnsureFeatureEnabled::class.':timeline', EnsureFeatureEnabled::class.':reactions'])->controller(TimelineReactionController::class)->group(function () {
        Route::post('/timeline/{timelinePost}/reactions', 'store')
            ->whereNumber('timelinePost')->middleware('throttle:reaction')->name('timeline.reactions.store');
        Route::post('/timeline/{timelinePost}/reactions/delete', 'delete')
            ->whereNumber('timelinePost')->middleware('throttle:reaction')->name('timeline.reactions.delete');
        Route::get('/timeline/{timelinePost}/reactions', 'index')
            ->whereNumber('timelinePost')->middleware('throttle:reaction-read')->name('timeline.reactions.index');
    });

    Route::controller(TimelineController::class)->group(function () {
        // No GET delete-confirm twin — Modern confirms delete inline (Radix AlertDialog).
    });

    // The community timeline's compose and POST routes are deliberately gone: a redirect that dropped
    // a member's draft would be worse than a 404 (docs/internals/timeline.md, "The community timeline was replaced by group talk").
    $talkRedirect = fn (Request $request, int $group) => redirect()
        ->route('group.talk.show', ['group' => $group] + $request->query());

    // Gated on groupTalk, not timeline: the destination is a talk screen, so a site with the timeline
    // unit off must still honour these URLs.
    Route::middleware(EnsureFeatureEnabled::class.':groupTalk')->group(function () use ($talkRedirect) {
        Route::get('/groups/{group}/timeline', $talkRedirect)->whereNumber('group')->name('group.talk.timeline_compat');
        Route::get('/community/{group}/timeline', $talkRedirect)->whereNumber('group')->name('group.talk.legacy_compat');
        Route::get('/timeline/community/id/{group}', $talkRedirect)->whereNumber('group')->name('group.talk.legacy_fallback_compat');
    });

    // OpenPNE 3 linked the single-post permalink at /timeline/show/id/:id (reached via the global
    // /:module/:action fallback); preserve that URL by redirecting to where the activity is now.
    Route::get('/timeline/show/id/{activity}', LegacyActivityController::class)
        ->whereNumber('activity')->name('timeline.show.compat');

    // OpenPNE 3 activity lists; symfony 1 put a pager's or member's parameters in the path as /key/value pairs.
    Route::middleware(EnsureFeatureEnabled::class.':timeline')->group(function () {
        Route::get('/member/showActivity/{tail?}', function (Request $request, ?string $tail = null) {
            $segments = explode('/', (string) $tail);
            $at = array_search('id', $segments, true);
            $id = is_int($at) && $at % 2 === 0 ? ($segments[$at + 1] ?? null) : $request->query('id');
            $member = is_string($id) && ctype_digit($id) ? (int) $id : $request->user()->getKey();

            return redirect()->route('timeline.member', ['member' => $member]);
        })->where('tail', '.*')->name('timeline.member.activity_compat');
        Route::get('/member/showAllMemberActivity/{tail?}', fn () => redirect()->route('timeline.index'))
            ->where('tail', '.*')->name('timeline.index.all_activity_compat');
        Route::get('/friend/showActivity/{tail?}', fn () => redirect()->route(Feature::Friend->enabled() ? 'timeline.friend' : 'timeline.index'))
            ->where('tail', '.*')->name('timeline.index.friend_activity_compat');
    });

    // OpenPNE 3's SNS-wide timeline lived at /sns/timeline; preserve that URL by redirecting to the
    // canonical home feed at /timeline.
    Route::get('/sns/timeline', fn () => redirect()->route('timeline.index'))
        ->middleware(EnsureFeatureEnabled::class.':timeline')->name('timeline.index.compat');

    // OpenPNE 3 member/config; each section saves on its own POST so one change never rewrites another.
    Route::get('/member/config', [MemberConfigController::class, 'show'])->name('member.config');
    // Diary-owned, outside the /diary prefix (it is a member-config section), so it carries the gate itself.
    Route::post('/member/config/diary', [MemberConfigController::class, 'updateDiary'])
        ->middleware(EnsureFeatureEnabled::class.':diary')->name('member.config.diary');
    Route::post('/member/config/age', [MemberConfigController::class, 'updateAge'])->name('member.config.age');
    Route::post('/member/config/profile-visibility', [MemberConfigController::class, 'updateProfileVisibility'])->name('member.config.profile_visibility');
    Route::post('/member/config/surface', [MemberConfigController::class, 'updateSurface'])->name('member.config.surface');
    Route::post('/member/config/autoplay', [MemberConfigController::class, 'updateAutoplayAnimations'])->name('member.config.autoplay');
    Route::post('/member/config/look-back', [MemberConfigController::class, 'updateLookBack'])->name('member.config.look_back');
    Route::post('/member/config/admin-bar/hide', [ClassicAdminBarController::class, 'hide'])->name('member.config.admin_bar.hide');
    Route::post('/member/config/admin-bar/show', [ClassicAdminBarController::class, 'show'])->name('member.config.admin_bar.show');
    // Unthrottled and bodyless, like /compose/editor: the first-use hint, dismissed once per member.
    Route::post('/member/config/row-actions-hint', [RowActionsHintController::class, 'dismiss'])->name('member.config.row_actions_hint');
    Route::post('/member/config/first-steps', [FirstStepsController::class, 'dismiss'])->name('member.config.first_steps');
    // Ends an OAuth connection (docs/internals/mcp.md, "Signing in from a client"); no unit gate, so a
    // grant can be ended while the endpoint is switched off, as a token can.
    Route::post('/member/config/connections/{client}/{subject}/delete', [MemberConfigController::class, 'destroyConnection'])
        ->whereUuid('client')->whereNumber('subject')->middleware('throttle:ai-manage')->name('member.config.connections.destroy');
    Route::post('/member/config/password', [MemberConfigController::class, 'updatePassword'])
        ->middleware([EnsurePasswordSignIn::class, 'throttle:member-credential-write'])
        // One at a time per session, so a second press reads the session the first one bound to the new password.
        ->block()->name('member.config.password');
    Route::post('/member/config/withdrawal', [MemberConfigController::class, 'withdraw'])
        ->middleware('throttle:member-credential-write')->name('member.config.withdrawal');
    Route::post('/member/config/email', [MemberConfigController::class, 'updateEmail'])
        ->middleware('throttle:email-change')->name('member.config.email');

    Route::get('/member/config/password-help', [PasswordCodeController::class, 'edit'])
        ->middleware([EnsurePasswordSignIn::class, NoStore::class.':recorded'])->name('member.config.password-help');
    Route::post('/member/config/password-help/code', [PasswordCodeController::class, 'newCode'])
        ->middleware([EnsurePasswordSignIn::class, 'throttle:member-credential-write'])->name('member.config.password-help.code');
    Route::controller(PasswordHelpersController::class)->middleware(EnsurePasswordSignIn::class)->prefix('/member/config/password-help')->name('member.config.password-help.')->group(function () {
        Route::get('/give', 'giveCheck')->name('give.check');
        Route::middleware('throttle:member-credential-write')->group(function () {
            Route::post('/helpers/{subject}', 'add')->whereNumber('subject')->name('helper.add');
            Route::post('/helpers/{subject}/remove', 'remove')->whereNumber('subject')->name('helper.remove');
            Route::post('/give/{subject}', 'give')->where('subject', '[0-9]+-[0-9]{6}')->name('give');
            Route::post('/helping/{member}/accept', 'accept')->whereNumber('member')->name('helping.accept');
            Route::post('/helping/{member}/leave', 'leave')->whereNumber('member')->name('helping.leave');
        });
        // Beside no other write, so that nothing keeps a member from stopping a request.
        Route::post('/requests/{id}', 'answer')->whereNumber('id')->middleware('throttle:60,1')->name('request.answer');
    });

    Route::controller(MemberExternalAccountController::class)->prefix('/member/config/external-accounts')->name('member.config.external-accounts.')->group(function () {
        Route::get('/', 'edit')->name('edit');
        Route::middleware('throttle:member-credential-write')->group(function () {
            Route::post('/{subject}/connect', 'connect')->where('subject', '[a-z][a-z0-9_]*')->block()->name('connect');
            Route::post('/{subject}/disconnect', 'disconnect')->whereNumber('subject')->block()->name('disconnect');
        });
    });

    // Modern-only detail pages with no Classic twin, so no surface default and no `.modern.` name.
    Route::get('/member/config/connections', [MemberConfigController::class, 'connectAi'])->name('member.config.connections.guide');
    Route::get('/member/config/email', [MemberConfigController::class, 'editEmail'])->name('member.config.email.edit');
    Route::get('/member/config/password', [MemberConfigController::class, 'editPassword'])->middleware(EnsurePasswordSignIn::class)->name('member.config.password.edit');
    Route::get('/member/config/withdrawal', [MemberConfigController::class, 'editWithdrawal'])->name('member.config.withdrawal.edit');

    Route::get('/member/config/notifications', [NotificationSettingsController::class, 'edit'])->name('member.config.notifications.edit');
    Route::post('/member/config/notifications', [NotificationSettingsController::class, 'update'])->name('member.config.notifications');
    // The global push pause switch, its own POST like every other member-config section.
    Route::post('/member/config/notifications/push', [NotificationSettingsController::class, 'updatePush'])->name('member.config.notifications.push');

    Route::controller(AiAccountController::class)->group(function () {
        Route::get('/member/config/ai', 'index')->name('member.config.ai');
        // Creating and deleting share one per-member budget, like the two-factor management POSTs.
        Route::post('/member/config/ai', 'store')->middleware('throttle:ai-manage')->name('member.config.ai.store');

        // Route middleware rather than only Gate::authorize, so it outranks the password-carrying
        // FormRequests: a wrong password against a stranger's account must 404, not report a password error.
        Route::middleware('can:manageAiAccount,member')->group(function () {
            Route::get('/member/config/ai/{member}', 'show')->whereNumber('member')->name('member.config.ai.show');
            // No re-auth: a profile edit, not a credential change.
            Route::post('/member/config/ai/{member}', 'update')
                ->whereNumber('member')->middleware('throttle:ai-manage')->name('member.config.ai.update');
            Route::post('/member/config/ai/{member}/avatar', 'updateAvatar')
                ->whereNumber('member')->middleware('throttle:ai-manage')->name('member.config.ai.avatar');
            Route::post('/member/config/ai/{member}/avatar/delete', 'destroyAvatar')
                ->whereNumber('member')->middleware('throttle:ai-manage')->name('member.config.ai.avatar.delete');
            Route::post('/member/config/ai/{member}/delete', 'destroy')
                ->whereNumber('member')->middleware('throttle:ai-manage')->name('member.config.ai.destroy');
            // Who is told when the account is called.
            Route::controller(AiCallController::class)->middleware('throttle:ai-calls')->group(function () {
                Route::post('/member/config/ai/{member}/calls', 'store')->whereNumber('member')->middleware(NoStore::class)->name('member.config.ai.calls.store');
                Route::post('/member/config/ai/{member}/calls/start', 'start')->whereNumber('member')->name('member.config.ai.calls.start');
                Route::post('/member/config/ai/{member}/calls/test', 'test')->whereNumber('member')->name('member.config.ai.calls.test');
                Route::post('/member/config/ai/{member}/calls/delete', 'destroy')->whereNumber('member')->name('member.config.ai.calls.destroy');
                Route::post('/member/config/ai/{member}/calls/by-ai', 'byAi')->whereNumber('member')->name('member.config.ai.calls.by-ai');
                Route::post('/member/config/ai/{member}/calls/groups/{group}', 'hearOwner')->whereNumber(['member', 'group'])
                    ->middleware(EnsureFeatureEnabled::class.':group')->name('member.config.ai.calls.hear-owner');
            });
            // The token pair spends the same budget and carries no `mcp` feature gate on purpose: the
            // unit is the endpoint's kill switch, and revoking a token has to keep working while it
            // is off.
            Route::post('/member/config/ai/{member}/tokens', 'storeToken')
                ->whereNumber('member')->middleware(['throttle:ai-manage', NoStore::class])
                // One at a time per session, so the first press's save cannot overwrite the second's message.
                ->block()->name('member.config.ai.tokens.store');
            Route::post('/member/config/ai/{member}/tokens/{token}/delete', 'destroyToken')
                ->whereNumber(['member', 'token'])->middleware('throttle:ai-manage')->name('member.config.ai.tokens.destroy');
            // The AI's membership is its own: it survives the owner leaving the same group and is given
            // up only from here.
            Route::middleware(EnsureFeatureEnabled::class.':group')->group(function () {
                Route::post('/member/config/ai/{member}/groups/{group}/join', 'joinGroup')
                    ->whereNumber(['member', 'group'])->middleware('throttle:group-join')->name('member.config.ai.groups.join');
                Route::post('/member/config/ai/{member}/groups/{group}/quit', 'quitGroup')
                    ->whereNumber(['member', 'group'])->name('member.config.ai.groups.quit');
                Route::post('/member/config/ai/{member}/groups/{group}/cancel', 'cancelGroupRequest')
                    ->whereNumber(['member', 'group'])->middleware('throttle:group-join')->name('member.config.ai.groups.cancel');
            });
        });
    });

    Route::controller(MemberMfaController::class)->group(function () {
        // The management POSTs share one per-member budget (FortifyServiceProvider's mfa-manage
        // limiter); the GET render is left out so a refresh never spends it.
        Route::middleware('throttle:mfa-manage')->group(function () {
            // A wrong code answers with the set-up again (docs/internals/security.md, "Member two-factor authentication").
            Route::post('/member/config/mfa/confirm', 'confirm')->middleware([NoStore::class, NoReferrer::class])->block()->name('member.config.mfa.confirm');
            Route::post('/member/config/mfa/disable', 'disable')->name('member.config.mfa.disable');
        });
        // Modern-only detail page, like the email/password/withdrawal ones above; recorded, as a wrong code returns to it.
        Route::get('/member/config/mfa', 'edit')->middleware([NoStore::class.':recorded', NoReferrer::class])->name('member.config.mfa.edit');
    });

    Route::controller(MemberRecoveryCodesController::class)->group(function () {
        // In the two-factor POSTs' budget, which it shares with them.
        Route::post('/member/config/mfa/recovery-codes', 'regenerate')->middleware('throttle:mfa-manage')->name('member.config.mfa.recovery');
        Route::get('/member/config/recovery-codes', 'edit')->name('member.config.recovery-codes.edit');
    });

    Route::controller(MemberDeviceController::class)->group(function () {
        Route::get('/member/config/devices', 'edit')->name('member.config.devices.edit');
        // One at a time per session: a second press must read the generation the first one gave the session, not save the old one back.
        Route::post('/member/config/devices/others/delete', 'destroyOthers')->block()->name('member.config.devices.destroy_others');
        Route::post('/member/config/devices/{device}/delete', 'destroy')->where('device', '[0-9a-f]{64}')->block()->name('member.config.devices.destroy');
    });

    Route::controller(MemberPasskeyController::class)->group(function () {
        // The mutating routes share one per-member budget; the render and the challenge GET are left
        // out so a refresh or a cancelled browser prompt never spends it.
        Route::middleware('throttle:passkey-manage')->group(function () {
            Route::post('/member/config/passkeys', 'store')->block()->name('member.config.passkeys.store');
            Route::delete('/member/config/passkeys/{id}', 'destroy')->whereNumber('id')->name('member.config.passkeys.destroy');
        });
        Route::get('/member/config/passkeys', 'edit')->name('member.config.passkeys.edit');
    });

    // Outside /admin, so the gate that sends an administrator here does not guard it
    // (docs/internals/administrators.md, "The panel's entry").
    Route::controller(AdminEntryController::class)->group(function () {
        Route::get('/member/admin-entry', 'show')->name('member.admin_entry');
        Route::post('/member/admin-entry', 'store')->middleware('throttle:member-reauth')->name('member.admin_entry.store');
    });

    // Blocked per session, since two ceremonies racing would overwrite each other's challenge.
    Route::controller(ReauthPasskeyController::class)->group(function () {
        Route::get('/member/reauth/passkey/options', 'options')->block()->name('member.reauth.passkey.options');
        // The answer for an authenticator app set-up carries its QR code and setup key.
        Route::post('/member/reauth/passkey', 'store')->middleware(['throttle:reauth-passkey', NoStore::class, NoReferrer::class])->block()->name('member.reauth.passkey.store');
    });

    Route::get('/member/reauth/with/{provider}', [ReauthExternalController::class, 'start'])->where('provider', '[a-z][a-z0-9_]*')
        ->middleware([RequireReauthLogin::class, NoStore::class, 'throttle:external-sign-in'])->block()->name('member.reauth.external');

    // Classic's check page, and the password method of the check that issues a grant (docs/internals/security.md, "Grants").
    Route::controller(ReauthController::class)->group(function () {
        $paged = array_column(array_filter(ReauthPurpose::cases(), fn (ReauthPurpose $p) => $p->hasCheckPage()), 'value');
        $granted = array_column(array_filter(ReauthPurpose::cases(), fn (ReauthPurpose $p) => $p->grantSeconds() !== null), 'value');
        Route::get('/member/reauth/{purpose}', 'show')->whereIn('purpose', $paged)->name('member.reauth.show');
        // Not ->block(): a second check would wait, then load the session the first one's id rotation deleted (docs/internals/security.md, "Grants").
        Route::post('/member/reauth/{purpose}', 'store')->whereIn('purpose', $granted)
            ->middleware(['throttle:member-reauth', RequireReauthLogin::class, NoStore::class, NoReferrer::class])->name('member.reauth.store');
    });

    Route::prefix('member')->controller(MemberAvatarController::class)->group(function () {
        Route::get('/avatar', 'edit')->name('member.avatar.edit');
        Route::post('/avatar', 'update')->middleware('throttle:posting')->name('member.avatar.update');
        Route::delete('/avatar', 'destroy')->name('member.avatar.destroy');
        Route::post('/avatar/color', 'updateColor')->name('member.avatar.color');
    });

    Route::prefix('member')->controller(MemberCoverController::class)->group(function () {
        Route::post('/cover', 'update')->middleware('throttle:posting')->name('member.cover.update');
        Route::delete('/cover', 'destroy')->name('member.cover.destroy');
    });

    // OpenPNE 3 served the avatar editor at /member/image/config; preserve the URL.
    Route::get('/member/image/config', fn () => redirect()->route('member.avatar.edit'))
        ->name('member.image.config_compat');

    // OpenPNE 3 own-profile alias (routing.yml member_profile_mine): /member/profile is the
    // viewer's own profile — login-required (it needs the viewer), redirects to /member/{id}.
    // ?id= named another member there.
    Route::get('/member/profile', fn (Request $request) => redirect()->route('member.profile.show', [
        'member' => is_string($id = $request->query('id')) && ctype_digit($id) ? $id : $request->user()->getKey(),
    ]))
        ->name('member.profile.mine_compat');

    // OpenPNE 3 member/search.
    Route::get('/member/search', [MemberSearchController::class, 'search'])->middleware('throttle:search')->name('member.search');

    // OpenPNE 3 global_search.
    Route::get('/search', function (Request $request) {
        $term = $request->query('search_query');
        $term = is_string($term) ? $term : '';

        // Asked for nothing, as OpenPNE 3's form never does, this is the way into Modern's search screen.
        if (! $request->query->has('search_module') && ! $request->query->has('search_query')) {
            $kind = SearchKind::availableValues()[0] ?? null;

            return $kind !== null && SurfaceResolver::resolve($request, 'search') === SurfaceResolver::MODERN
                ? redirect()->route('search.show', ['kind' => $kind])
                : redirect()->route('member.search');
        }

        return match ($request->query('search_module')) {
            'member' => redirect()->route('member.search', $term === '' ? [] : ['name' => $term]),
            'community' => Feature::Group->enabled()
                ? redirect()->route('group.search', $term === '' ? [] : ['search_query' => $term])
                : abort(404),
            default => abort(404),
        };
    })->name('search.dispatch');
    Route::get('/search/{kind}', [SearchController::class, 'show'])->middleware('throttle:search')->name('search.show');

    // OpenPNE 3 member/editProfile.
    Route::get('/member/edit/profile', [ProfileController::class, 'edit'])->name('member.profile.edit');
    Route::post('/member/edit/profile', [ProfileController::class, 'update'])->middleware('throttle:posting')->name('member.profile.update');

    // OpenPNE 3 community.
    Route::prefix('groups')->middleware(EnsureFeatureEnabled::class.':group')->controller(GroupController::class)->group(function () {
        Route::get('/', 'search')->middleware('throttle:search')->name('group.search');
        Route::get('/mine', 'listMine')->name('group.list_mine');
        // Single endpoint for new+edit and create+update (?id= switches), as in OpenPNE 3.
        Route::get('/edit', 'edit')->name('group.edit');
        Route::post('/edit', 'save')->middleware('throttle:posting')->name('group.save');
        // join / quit / delete: GET confirm, POST submit.
        Route::get('/{group}/join', 'showJoin')->whereNumber('group')->name('group.join.show');
        Route::post('/{group}/join', 'join')->whereNumber('group')->middleware('throttle:group-join')->name('group.join');
        Route::post('/{group}/join/cancel', 'cancelJoin')->whereNumber('group')->middleware('throttle:group-join')->name('group.join.cancel');
        Route::get('/{group}/quit', 'showQuit')->whereNumber('group')->name('group.quit.show');
        Route::post('/{group}/quit', 'quit')->whereNumber('group')->name('group.quit');
        Route::get('/{group}/delete', 'showDelete')->whereNumber('group')->name('group.delete.show');
        Route::post('/{group}/delete', 'delete')->whereNumber('group')->name('group.delete');
        // Member roster + pending-member approval.
        Route::get('/{group}/members', 'members')->whereNumber('group')->name('group.members');
        Route::get('/{group}/members/pending', 'pendingMembers')->whereNumber('group')->name('group.members.pending');
        Route::post('/{group}/members/approve', 'approve')->whereNumber('group')->middleware('throttle:group-join')->name('group.members.approve');
        Route::post('/{group}/members/decline', 'decline')->whereNumber('group')->middleware('throttle:group-join')->name('group.members.decline');
        Route::post('/{group}/cover', [GroupCoverController::class, 'update'])->whereNumber('group')->middleware('throttle:posting')->name('group.cover.update');
        Route::delete('/{group}/cover', [GroupCoverController::class, 'destroy'])->whereNumber('group')->name('group.cover.destroy');

        Route::middleware(EnsureFeatureEnabled::class.':stickers')->controller(GroupStickerController::class)->group(function () {
            Route::get('/{group}/stickers', 'index')->whereNumber('group')->name('group.stickers.index');
            Route::post('/{group}/stickers', 'store')->whereNumber('group')->middleware('throttle:posting')->name('group.stickers.store');
            Route::post('/{group}/stickers/{sticker}', 'update')->whereNumber(['group', 'sticker'])->name('group.stickers.update');
            Route::post('/{group}/stickers/{sticker}/delete', 'delete')->whereNumber(['group', 'sticker'])->name('group.stickers.delete');
        });

        // The operation endpoints name their target in member_id, as OpenPNE 3 did through its
        // module/action fallback.
        Route::controller(GroupMemberManageController::class)->group(function () {
            Route::get('/{group}/members/manage', 'manage')->whereNumber('group')->name('group.members.manage');
            Route::get('/{group}/members/appoint', 'showAppoint')->whereNumber('group')->name('group.members.appoint.show');
            Route::post('/{group}/members/appoint', 'appoint')->whereNumber('group')->name('group.members.appoint');
            Route::get('/{group}/members/demote', 'showDemote')->whereNumber('group')->name('group.members.demote.show');
            Route::post('/{group}/members/demote', 'demote')->whereNumber('group')->name('group.members.demote');
            Route::get('/{group}/members/drop', 'showDrop')->whereNumber('group')->name('group.members.drop.show');
            Route::post('/{group}/members/drop', 'drop')->whereNumber('group')->name('group.members.drop');
            // Admin transfer: request (GET confirm + POST) from the roster, then the nominee
            // accepts/rejects from a banner on the group home (POST only — no confirm page).
            Route::get('/{group}/members/transfer', 'showTransfer')->whereNumber('group')->name('group.members.transfer.show');
            Route::post('/{group}/members/transfer', 'transfer')->whereNumber('group')->middleware('throttle:group-join')->name('group.members.transfer');
            Route::post('/{group}/members/transfer/cancel', 'cancelTransfer')->whereNumber('group')->middleware('throttle:group-join')->name('group.members.transfer.cancel');
            Route::post('/{group}/members/transfer/accept', 'acceptTransfer')->whereNumber('group')->name('group.members.transfer.accept');
            Route::post('/{group}/members/transfer/reject', 'rejectTransfer')->whereNumber('group')->name('group.members.transfer.reject');
        });

        Route::get('/{group}/photos', GroupPhotoController::class)->whereNumber('group')->name('group.photos');
        Route::get('/{group}', 'show')->whereNumber('group')->name('group.show');
    });

    // OpenPNE 3 /community/* redirects, GET only: a POST submit is not a bookmarkable URL.
    Route::prefix('community')->middleware(EnsureFeatureEnabled::class.':group')->group(function () {
        // The inner closure begins on a line of its own: `route:cache` finds a closure by its line and would keep the outer one.
        $byQueryId = function (string $route) {
            return function (Request $request) use ($route) {
                $id = $request->query('id');
                abort_unless(is_string($id) && ctype_digit($id), 404);

                return redirect()->route($route, ['group' => $request->integer('id')]
                    + array_diff_key($request->query(), ['id' => null]));
            };
        };

        // The OpenPNE 3 search query shape (community[name], community[community_category_id],
        // search_query, page) rides along — GroupController still accepts it, so a bookmarked
        // search must not degrade into the unfiltered list.
        Route::get('/search', fn (Request $request) => redirect()->route('group.search', $request->query()))
            ->name('group.search.compat');
        // ?id= is the member whose list is shown here, not a group — it rides along unchanged.
        Route::get('/joinList', fn (Request $request) => redirect()->route('group.list_mine', $request->query()))
            ->name('group.list_mine.compat');
        // Both surfaces' create form; ?id= switches it to edit, and group.edit keeps that shape.
        Route::get('/edit', fn (Request $request) => redirect()->route('group.edit', $request->query()))
            ->name('group.edit.compat');
        Route::get('/join', $byQueryId('group.join.show'))->name('group.join.compat');
        Route::get('/quit', $byQueryId('group.quit.show'))->name('group.quit.compat');
        Route::get('/member/list', $byQueryId('group.members'))->name('group.members.compat');
        Route::get('/member/pending', $byQueryId('group.members.pending'))->name('group.members.pending.compat');
        Route::get('/member/appointSubAdmin', $byQueryId('group.members.appoint.show'))->name('group.members.appoint.compat');
        Route::get('/member/demoteSubAdmin', $byQueryId('group.members.demote.show'))->name('group.members.demote.compat');
        Route::get('/member/drop', $byQueryId('group.members.drop.show'))->name('group.members.drop.compat');
        Route::get('/member/transferAdmin', $byQueryId('group.members.transfer.show'))->name('group.members.transfer.compat');
        // Path-id redirects keep the query too (the member-manage target paginates), with the
        // path parameter winning over a stray ?group=.
        Route::get('/member/manage/{group}', fn (Request $request, int $group) => redirect()->route('group.members.manage', ['group' => $group] + $request->query()))
            ->whereNumber('group')->name('group.members.manage.compat');
        Route::get('/delete/{group}', fn (Request $request, int $group) => redirect()->route('group.delete.show', ['group' => $group] + $request->query()))
            ->whereNumber('group')->name('group.delete.compat');
        Route::get('/recent', fn (Request $request) => redirect()->route('group.recent', $request->query()))
            ->name('group.recent.compat');
        Route::get('/{group}', fn (Request $request, int $group) => redirect()->route('group.show', ['group' => $group] + $request->query()))
            ->whereNumber('group')->name('group.show.compat');
    });

    Route::middleware(EnsureFeatureEnabled::class.':groupTopic')->controller(GroupTopicController::class)->group(function () {
        Route::get('/topics', 'recent')->name('group.topics.recent');
        Route::get('/groups/{group}/topics', 'index')->whereNumber('group')->name('group.topics.index');
        Route::get('/groups/{group}/topics/new', 'new')->whereNumber('group')->name('group.topics.new');
        Route::post('/groups/{group}/topics', 'store')->whereNumber('group')->middleware('throttle:posting')->name('group.topics.store');
        // edit / delete: GET confirm, POST submit on the same URL (as the group core's).
        Route::get('/topics/{topic}/edit', 'edit')->whereNumber('topic')->name('group.topics.edit');
        Route::post('/topics/{topic}/edit', 'update')->whereNumber('topic')->middleware('throttle:posting')->name('group.topics.update');
        Route::get('/topics/{topic}/delete', 'showDelete')->whereNumber('topic')->name('group.topics.delete.show');
        Route::post('/topics/{topic}/delete', 'delete')->whereNumber('topic')->name('group.topics.delete');
        Route::get('/topics/{topic}', 'show')->whereNumber('topic')->name('group.topics.show');
    });

    // OpenPNE 3 communityTopicComment.
    Route::controller(GroupTopicCommentController::class)->middleware(EnsureFeatureEnabled::class.':groupTopic')->group(function () {
        Route::post('/topics/{topic}/comments', 'store')->whereNumber('topic')->middleware('throttle:posting')->name('group.topics.comment.store');
        Route::get('/topics/comments/{comment}/delete', 'showDelete')->whereNumber('comment')->name('group.topics.comment.delete.show');
        Route::post('/topics/comments/{comment}/delete', 'delete')->whereNumber('comment')->name('group.topics.comment.delete');
    });

    Route::middleware([EnsureFeatureEnabled::class.':groupTopic', EnsureFeatureEnabled::class.':reactions'])->controller(GroupTopicReactionController::class)->group(function () {
        Route::post('/topics/{topic}/reactions', 'store')
            ->whereNumber('topic')->middleware('throttle:reaction')->name('group.topics.reactions.store');
        Route::post('/topics/{topic}/reactions/delete', 'delete')
            ->whereNumber('topic')->middleware('throttle:reaction')->name('group.topics.reactions.delete');
        Route::get('/topics/{topic}/reactions', 'index')
            ->whereNumber('topic')->middleware('throttle:reaction-read')->name('group.topics.reactions.index');
        Route::post('/topics/comments/{comment}/reactions', 'storeComment')
            ->whereNumber('comment')->middleware('throttle:reaction')->name('group.topics.comment.reactions.store');
        Route::post('/topics/comments/{comment}/reactions/delete', 'deleteComment')
            ->whereNumber('comment')->middleware('throttle:reaction')->name('group.topics.comment.reactions.delete');
        Route::get('/topics/comments/{comment}/reactions', 'indexComment')
            ->whereNumber('comment')->middleware('throttle:reaction-read')->name('group.topics.comment.reactions.index');
    });

    // OpenPNE 3 /communityTopic/* redirects, GET only; the query rides along so a ?page=N bookmark
    // does not reset to page 1.
    Route::prefix('communityTopic')->middleware(EnsureFeatureEnabled::class.':groupTopic')->group(function () {
        Route::get('/recentlyTopicList', fn (Request $request) => redirect()->route('group.topics.recent', $request->query()))
            ->name('group.topics.recent.compat');
        Route::get('/listCommunity/{group}', fn (Request $request, int $group) => redirect()->route('group.topics.index', ['group' => $group] + $request->query()))
            ->whereNumber('group')->name('group.topics.index.compat');
        Route::get('/new/{group}', fn (Request $request, int $group) => redirect()->route('group.topics.new', ['group' => $group] + $request->query()))
            ->whereNumber('group')->name('group.topics.new.compat');
        Route::get('/edit/{topic}', fn (Request $request, int $topic) => redirect()->route('group.topics.edit', ['topic' => $topic] + $request->query()))
            ->whereNumber('topic')->name('group.topics.edit.compat');
        Route::get('/deleteConfirm/{topic}', fn (Request $request, int $topic) => redirect()->route('group.topics.delete.show', ['topic' => $topic] + $request->query()))
            ->whereNumber('topic')->name('group.topics.delete.show.compat');
        Route::get('/comment/deleteConfirm/{comment}', fn (Request $request, int $comment) => redirect()->route('group.topics.comment.delete.show', ['comment' => $comment] + $request->query()))
            ->whereNumber('comment')->name('group.topics.comment.delete.show.compat');
        Route::get('/{topic}', fn (Request $request, int $topic) => redirect()->route('group.topics.show', ['topic' => $topic] + $request->query()))
            ->whereNumber('topic')->name('group.topics.show.compat');
    });

    // OpenPNE 3's shared topic / event search; the controller gates on the searched type's unit.
    Route::middleware(EnsureFeatureEnabled::class.':group')->controller(GroupBoardSearchController::class)->group(function () {
        Route::get('/communityTopic/search/{group}', 'inGroup')->whereNumber('group')->middleware('throttle:search')->name('group.board_search.in_group');
        Route::get('/communityTopic/search', 'topics')->middleware('throttle:search')->name('group.board_search.topics');
        Route::get('/communityEvent/search', 'events')->middleware('throttle:search')->name('group.board_search.events');
        Route::get('/communityTopic/searchForm', 'form')->middleware('throttle:search')->name('group.board_search.form');
    });
    Route::middleware(EnsureFeatureEnabled::class.':groupTopic')->get('/groups/{group}/topics/search', [GroupBoardSearchController::class, 'modernTopics'])
        ->whereNumber('group')->middleware('throttle:search')->name('group.topics.search');
    Route::middleware(EnsureFeatureEnabled::class.':groupEvent')->get('/groups/{group}/events/search', [GroupBoardSearchController::class, 'modernEvents'])
        ->whereNumber('group')->middleware('throttle:search')->name('group.events.search');

    // The OpenPNE 3 community timeline URLs reach this screen through the compat redirects above.
    Route::middleware(EnsureFeatureEnabled::class.':groupTalk')->controller(GroupTalkController::class)->group(function () {
        Route::get('/groups/{group}/talk', 'show')->whereNumber('group')->name('group.talk.show');
        Route::get('/groups/{group}/talk/rows', 'rows')->whereNumber('group')->name('group.talk.rows');
        // One page either side of a cursor the client was handed: `after` for the poll, `before`
        // for "load older".
        Route::get('/groups/{group}/talk/messages', 'messages')->whereNumber('group')->name('group.talk.messages');
        Route::get('/groups/{group}/talk/mention-candidates', 'mentionCandidates')->whereNumber('group')
            ->middleware('throttle:mention-search')->name('group.talk.mention_candidates');
        Route::get('/groups/{group}/talk/search', GroupTalkSearchController::class)->whereNumber('group')
            ->middleware('throttle:search')->name('group.talk.search');
        Route::post('/groups/{group}/talk', 'store')->whereNumber('group')
            ->middleware('throttle:posting')->name('group.talk.store');
        // Neither is throttled as posting: one is a reading side effect and the other a preference.
        Route::post('/groups/{group}/talk/read', 'read')->whereNumber('group')->name('group.talk.read');
        Route::post('/groups/{group}/talk/notify', 'setNotifyLevel')->whereNumber('group')->name('group.talk.notify');
        Route::get('/groups/{group}/talk/messages/{message}/edit', 'edit')
            ->whereNumber(['group', 'message'])->name('group.talk.edit');
        Route::post('/groups/{group}/talk/messages/{message}/edit', 'update')
            ->whereNumber(['group', 'message'])->middleware('throttle:posting')->name('group.talk.update');
        // POST delete on its own URL, as the boards do; the path carries the group as well as the
        // message so the two can be checked against each other.
        Route::get('/groups/{group}/talk/messages/{message}/delete', 'showDelete')
            ->whereNumber(['group', 'message'])->name('group.talk.delete.show');
        Route::post('/groups/{group}/talk/messages/{message}/delete', 'delete')
            ->whereNumber(['group', 'message'])->name('group.talk.delete');
        Route::controller(SavedMessageController::class)->name('group.talk.saved.')->group(function () {
            Route::get('/groups/saved', 'index')->name('index');
            Route::post('/groups/{group}/talk/messages/{message}/save', 'store')
                ->whereNumber(['group', 'message'])->middleware('throttle:reaction')->name('store');
            Route::post('/groups/{group}/talk/messages/{message}/save/delete', 'delete')
                ->whereNumber(['group', 'message'])->middleware('throttle:reaction')->name('delete');
        });
    });

    // Add and remove are two URLs rather than one toggle, so a retry or a double tap settles at the
    // state asked for.
    Route::middleware([EnsureFeatureEnabled::class.':groupTalk', EnsureFeatureEnabled::class.':reactions'])->controller(GroupTalkReactionController::class)->group(function () {
        Route::post('/groups/{group}/talk/messages/{message}/reactions', 'store')
            ->whereNumber(['group', 'message'])->middleware('throttle:reaction')->name('group.talk.reactions.store');
        Route::post('/groups/{group}/talk/messages/{message}/reactions/delete', 'delete')
            ->whereNumber(['group', 'message'])->middleware('throttle:reaction')->name('group.talk.reactions.delete');
        Route::get('/groups/{group}/talk/messages/{message}/reactions', 'index')
            ->whereNumber(['group', 'message'])->middleware('throttle:reaction-read')->name('group.talk.reactions.index');
    });

    Route::middleware(EnsureFeatureEnabled::class.':groupCalendar')->controller(GroupCalendarController::class)->group(function () {
        Route::get('/calendar', 'mine')->name('group.calendar.mine');
        Route::controller(OwnCalendarController::class)->name('group.calendar.own.')->group(function () {
            Route::post('/calendar', 'store')->middleware('throttle:posting')->name('store');
            Route::post('/calendar/{entry}/edit', 'update')->whereNumber('entry')->middleware('throttle:posting')->name('update');
            Route::post('/calendar/{entry}/delete', 'delete')->whereNumber('entry')->name('delete');
            Route::post('/calendar/{entry}/change-day', 'changeDay')->whereNumber('entry')->middleware('throttle:posting')->name('change_day');
            Route::post('/calendar/{entry}/skip', 'skip')->whereNumber('entry')->middleware('throttle:posting')->name('skip');
        });
        Route::get('/groups/{group}/calendar', 'show')->whereNumber('group')->name('group.calendar.show');
        Route::post('/groups/{group}/calendar', 'store')->whereNumber('group')->middleware('throttle:posting')->name('group.calendar.store');
        Route::post('/groups/{group}/talk/messages/{message}/calendar', 'storeFromMessage')->whereNumber(['group', 'message'])
            ->middleware('throttle:posting')->name('group.calendar.store_from_message');
        Route::post('/groups/{group}/calendar/{entry}/edit', 'update')->whereNumber(['group', 'entry'])->middleware('throttle:posting')->name('group.calendar.update');
        Route::post('/groups/{group}/calendar/{entry}/delete', 'delete')->whereNumber(['group', 'entry'])->name('group.calendar.delete');
        Route::post('/groups/{group}/calendar/{entry}/change-day', 'changeDay')->whereNumber(['group', 'entry'])->middleware('throttle:posting')->name('group.calendar.change_day');
        Route::post('/groups/{group}/calendar/{entry}/skip', 'skip')->whereNumber(['group', 'entry'])->middleware('throttle:posting')->name('group.calendar.skip');
    });

    Route::middleware(EnsureFeatureEnabled::class.':groupTodo')->controller(GroupTodoController::class)->name('group.todo.')->group(function () {
        Route::get('/todo', 'mine')->name('mine');
        Route::get('/todo/own', 'mine')->name('own');
        Route::get('/todo/lists/{list}', 'mine')->whereNumber('list')->name('list');
        Route::get('/todo/mark', 'mark')->name('mark');
        Route::post('/todo', 'storeOwn')->middleware('throttle:posting')->name('own.store');
        Route::post('/todo/import', 'importOwn')->middleware('throttle:posting')->name('own.import');
        Route::post('/todo/order', 'orderOwn')->middleware('throttle:reaction')->name('own.order');
        // One address for a group's and a member's own: which it is, the to-do says.
        Route::post('/todo/{todo}/edit', 'update')->whereNumber('todo')->middleware('throttle:posting')->name('update');
        Route::post('/todo/{todo}/done', 'done')->whereNumber('todo')->middleware('throttle:reaction')->name('done');
        Route::post('/todo/{todo}/take', 'take')->whereNumber('todo')->middleware('throttle:reaction')->name('take');
        Route::post('/todo/{todo}/star', 'star')->whereNumber('todo')->middleware('throttle:reaction')->name('star');
        Route::post('/todo/{todo}/delete', 'delete')->whereNumber('todo')->name('delete');
        Route::get('/groups/{group}/todo', 'show')->whereNumber('group')->name('show');
        Route::get('/groups/{group}/todo/lists/{list}', 'show')->whereNumber(['group', 'list'])->name('show.list');
        Route::post('/groups/{group}/todo', 'store')->whereNumber('group')->middleware('throttle:posting')->name('store');
        Route::post('/groups/{group}/talk/messages/{message}/todo', 'storeFromMessage')->whereNumber(['group', 'message'])
            ->middleware('throttle:posting')->name('store_from_message');
        Route::post('/groups/{group}/todo/import', 'import')->whereNumber('group')->middleware('throttle:posting')->name('import');
        Route::get('/groups/{group}/todo/people', 'people')->whereNumber('group')->middleware('throttle:mention-search')->name('people');
        Route::get('/groups/{group}/todo/lists', 'lists')->whereNumber('group')->name('lists');
        Route::post('/groups/{group}/todo/lists', 'storeList')->whereNumber('group')->middleware('throttle:posting')->name('lists.store');
        Route::post('/groups/{group}/todo/lists/order', 'orderLists')->whereNumber('group')->middleware('throttle:reaction')->name('lists.order');
        Route::post('/groups/{group}/todo/lists/{list}/order', 'order')->whereNumber(['group', 'list'])->middleware('throttle:reaction')->name('order');
        Route::post('/groups/{group}/todo/lists/{list}/edit', 'updateList')->whereNumber(['group', 'list'])->middleware('throttle:posting')->name('lists.update');
        Route::post('/groups/{group}/todo/lists/{list}/delete', 'deleteList')->whereNumber(['group', 'list'])->name('lists.delete');
    });

    Route::middleware(EnsureFeatureEnabled::class.':groupEvent')->controller(GroupEventController::class)->group(function () {
        Route::get('/events', 'recent')->name('group.events.recent');
        Route::get('/groups/{group}/events', 'index')->whereNumber('group')->name('group.events.index');
        Route::get('/groups/{group}/events/new', 'new')->whereNumber('group')->name('group.events.new');
        Route::post('/groups/{group}/events', 'store')->whereNumber('group')->middleware('throttle:posting')->name('group.events.store');
        // edit / delete: GET confirm, POST submit on the same URL (as the group core's).
        Route::get('/events/{event}/edit', 'edit')->whereNumber('event')->name('group.events.edit');
        Route::post('/events/{event}/edit', 'update')->whereNumber('event')->middleware('throttle:posting')->name('group.events.update');
        Route::get('/events/{event}/delete', 'showDelete')->whereNumber('event')->name('group.events.delete.show');
        Route::post('/events/{event}/delete', 'delete')->whereNumber('event')->name('group.events.delete');
        Route::get('/events/{event}/members', 'memberList')->whereNumber('event')->name('group.events.member_list');
        Route::get('/events/{event}/calendar', 'calendar')->whereNumber('event')->name('group.events.calendar');
        Route::get('/events/{event}', 'show')->whereNumber('event')->name('group.events.show');
    });

    Route::middleware(EnsureFeatureEnabled::class.':groupEvent')->controller(GroupEventParticipationController::class)->group(function () {
        Route::post('/events/{event}/participation', 'store')->whereNumber('event')->middleware('throttle:posting')->name('group.events.participation.store');
        Route::post('/events/{event}/participation/delete', 'delete')->whereNumber('event')->middleware('throttle:posting')->name('group.events.participation.delete');
        Route::post('/events/{event}/waiting', 'wait')->whereNumber('event')->middleware('throttle:posting')->name('group.events.waiting.store');
        Route::post('/events/{event}/waiting/delete', 'stopWaiting')->whereNumber('event')->middleware('throttle:posting')->name('group.events.waiting.delete');
    });

    Route::middleware(EnsureFeatureEnabled::class.':groupEvent')->controller(GroupEventNonMemberController::class)->group(function () {
        Route::post('/events/{event}/non-members', 'store')->whereNumber('event')->middleware('throttle:posting')->name('group.events.non_members.store');
        Route::post('/events/{event}/non-members/{person}/delete', 'delete')->whereNumber(['event', 'person'])->middleware('throttle:posting')->name('group.events.non_members.delete');
    });

    // OpenPNE 3 communityEventComment; the post carries the merged RSVP form.
    Route::controller(GroupEventCommentController::class)->middleware(EnsureFeatureEnabled::class.':groupEvent')->group(function () {
        Route::post('/events/{event}/comments', 'store')->whereNumber('event')->middleware('throttle:posting')->name('group.events.comment.store');
        Route::get('/events/comments/{comment}/delete', 'showDelete')->whereNumber('comment')->name('group.events.comment.delete.show');
        Route::post('/events/comments/{comment}/delete', 'delete')->whereNumber('comment')->name('group.events.comment.delete');
    });

    Route::middleware([EnsureFeatureEnabled::class.':groupEvent', EnsureFeatureEnabled::class.':reactions'])->controller(GroupEventReactionController::class)->group(function () {
        Route::post('/events/{event}/reactions', 'store')
            ->whereNumber('event')->middleware('throttle:reaction')->name('group.events.reactions.store');
        Route::post('/events/{event}/reactions/delete', 'delete')
            ->whereNumber('event')->middleware('throttle:reaction')->name('group.events.reactions.delete');
        Route::get('/events/{event}/reactions', 'index')
            ->whereNumber('event')->middleware('throttle:reaction-read')->name('group.events.reactions.index');
        Route::post('/events/comments/{comment}/reactions', 'storeComment')
            ->whereNumber('comment')->middleware('throttle:reaction')->name('group.events.comment.reactions.store');
        Route::post('/events/comments/{comment}/reactions/delete', 'deleteComment')
            ->whereNumber('comment')->middleware('throttle:reaction')->name('group.events.comment.reactions.delete');
        Route::get('/events/comments/{comment}/reactions', 'indexComment')
            ->whereNumber('comment')->middleware('throttle:reaction-read')->name('group.events.comment.reactions.index');
    });

    // OpenPNE 3 /communityEvent/* redirects, GET only; the query rides along so a ?page=N bookmark
    // does not reset to page 1.
    Route::prefix('communityEvent')->middleware(EnsureFeatureEnabled::class.':groupEvent')->group(function () {
        Route::get('/recentlyEventList', fn (Request $request) => redirect()->route('group.events.recent', $request->query()))
            ->name('group.events.recent.compat');
        Route::get('/listCommunity/{group}', fn (Request $request, int $group) => redirect()->route('group.events.index', ['group' => $group] + $request->query()))
            ->whereNumber('group')->name('group.events.index.compat');
        Route::get('/new/{group}', fn (Request $request, int $group) => redirect()->route('group.events.new', ['group' => $group] + $request->query()))
            ->whereNumber('group')->name('group.events.new.compat');
        Route::get('/edit/{event}', fn (Request $request, int $event) => redirect()->route('group.events.edit', ['event' => $event] + $request->query()))
            ->whereNumber('event')->name('group.events.edit.compat');
        Route::get('/deleteConfirm/{event}', fn (Request $request, int $event) => redirect()->route('group.events.delete.show', ['event' => $event] + $request->query()))
            ->whereNumber('event')->name('group.events.delete.show.compat');
        Route::get('/comment/deleteConfirm/{comment}', fn (Request $request, int $comment) => redirect()->route('group.events.comment.delete.show', ['comment' => $comment] + $request->query()))
            ->whereNumber('comment')->name('group.events.comment.delete.show.compat');
        Route::get('/{event}/memberList', fn (Request $request, int $event) => redirect()->route('group.events.member_list', ['event' => $event] + $request->query()))
            ->whereNumber('event')->name('group.events.member_list.compat');
        Route::get('/{event}', fn (Request $request, int $event) => redirect()->route('group.events.show', ['event' => $event] + $request->query()))
            ->whereNumber('event')->name('group.events.show.compat');
    });

    // OpenPNE 3's smartphone thread with one member, as its route and as the fallback spelling
    // its own script linked; compose is where a member id resolves on either surface.
    Route::prefix('message')->middleware(EnsureFeatureEnabled::class.':directMessage')->group(function () {
        Route::get('/chain/{id}', fn (string $id) => redirect()->route('message.compose', ['id' => $id]))
            ->whereNumber('id')->name('message.chain_compat');
        Route::get('/smtChain', fn (Request $request) => redirect()->route('message.compose', ['id' => (int) $request->query('id')]))
            ->name('message.smt_chain_compat');
        // The spelling OpenPNE 3's own pages linked: symfony 1 put the query in the path.
        Route::get('/sendToFriend/id/{id}', fn (string $id) => redirect()->route('message.compose', ['id' => $id]))
            ->whereNumber('id')->name('message.compose_compat');
    });

    // OpenPNE 3 message.
    Route::prefix('message')->middleware(EnsureFeatureEnabled::class.':directMessage')->controller(DirectMessageController::class)->group(function () {
        Route::get('/', 'index')->name('message.index');
        Route::get('/index', 'index')->name('message.index_compat');
        Route::get('/receiveList', 'receive')->name('message.receive');
        Route::get('/sendList', 'send')->name('message.send');
        Route::get('/draftList', 'draft')->name('message.draft');
        Route::get('/dustList', 'trash')->name('message.trash');
        Route::get('/sendToFriend', 'compose')->name('message.compose');
        Route::post('/sendToFriend', 'store')->middleware('throttle:direct-message-send')->name('message.compose.store');
        Route::get('/reply/{message}', 'reply')->whereNumber('message')->name('message.reply');
        Route::get('/edit/{message}', 'edit')->whereNumber('message')->name('message.draft.edit');
        // The final send passes through this POST; if compose ever gains autosave the per-member limit must be revisited.
        Route::post('/edit/{message}', 'update')->whereNumber('message')->middleware('throttle:direct-message-send')->name('message.draft.update');
        Route::get('/read/{message}', 'showReceived')->whereNumber('message')->name('message.receive.show');
        Route::get('/check/{message}', 'showSent')->whereNumber('message')->name('message.send.show');
        Route::get('/checkDelete/{message}', 'showTrashed')->whereNumber('message')->name('message.trash.show');
        Route::post('/deleteReceiveMessage/{message}', 'trashReceived')->whereNumber('message')->name('message.receive.trash');
        Route::post('/deleteSendMessage/{message}', 'trashSent')->whereNumber('message')->name('message.send.trash');
        Route::post('/restore/{message}', 'restore')->whereNumber('message')->name('message.trash.restore');
        Route::get('/deleteConfirm/{message}', 'purgeConfirm')->whereNumber('message')->name('message.trash.purge.confirm');
        Route::post('/deleteComplete/{message}', 'purge')->whereNumber('message')->name('message.trash.purge');
        Route::post('/bulk', 'bulk')->name('message.bulk');
    });

    // Beside /message/* rather than inside it: the mailbox URLs are OpenPNE 3's and stay exactly as
    // they are.
    Route::prefix('messages')->middleware(EnsureFeatureEnabled::class.':directMessage')->controller(ConversationController::class)->group(function () {
        Route::get('/', 'index')->name('message.chat.index');
        Route::get('/new', 'new')->name('message.chat.new');
        Route::get('/recipients', 'recipients')->middleware('throttle:mention-search')->name('message.chat.recipients');
        // Everyone whose account is gone shares one conversation: a withdrawn member leaves no id to
        // key one by.
        Route::get('/withdrawn', 'showWithdrawn')->name('message.chat.withdrawn');
        Route::get('/withdrawn/messages', 'withdrawnMessages')->name('message.chat.withdrawn.messages');
        Route::post('/withdrawn/read', 'readWithdrawn')->name('message.chat.withdrawn.read');
        Route::post('/withdrawn/delete', 'deleteWithdrawn')->name('message.chat.withdrawn.delete');
        Route::get('/{member}', 'show')->whereNumber('member')->name('message.chat.show');
        Route::get('/{member}/messages', 'messages')->whereNumber('member')->name('message.chat.messages');
        // The withdrawn bucket has no counterpart to deliver to, so it has no store route.
        Route::post('/{member}', 'store')->whereNumber('member')->middleware('throttle:direct-message-send')->name('message.chat.store');
        // The reader's own state, so it is not throttled as posting: reading is what opening the
        // screen does.
        Route::post('/{member}/read', 'read')->whereNumber('member')->name('message.chat.read');
        // Per-side and never a retraction, so it is the viewer's own state too rather than a write
        // anyone else sees (DeleteConversation).
        Route::post('/{member}/delete', 'delete')->whereNumber('member')->name('message.chat.delete');
    });
});

// Retired /m/ GET shapes that do not map onto their canonical URL by dropping the prefix, ahead of
// the catch-all; a retired POST shape was never persisted anywhere and 404s.
$mCompat = fn (string $target) => redirect()->to(
    $target.(($qs = request()->getQueryString()) === null ? '' : (str_contains($target, '?') ? '&' : '?').$qs), 308
);
Route::get('/m/community/joined', fn () => $mCompat('/groups/mine'));
Route::get('/m/community/topic/{topic}', fn (int $topic) => $mCompat("/topics/{$topic}"))->whereNumber('topic');
Route::get('/m/community/topic/{topic}/edit', fn (int $topic) => $mCompat("/topics/{$topic}/edit"))->whereNumber('topic');
Route::get('/m/community/event/{event}', fn (int $event) => $mCompat("/events/{$event}"))->whereNumber('event');
Route::get('/m/community/event/{event}/edit', fn (int $event) => $mCompat("/events/{$event}/edit"))->whereNumber('event');
Route::get('/m/community/event/{event}/members', fn (int $event) => $mCompat("/events/{$event}/members"))->whereNumber('event');
Route::get('/m/community/{group}/members', fn (int $group) => $mCompat("/groups/{$group}/members"))->whereNumber('group');
Route::get('/m/community/{group}/pending', fn (int $group) => $mCompat("/groups/{$group}/members/pending"))->whereNumber('group');
Route::get('/m/community/{group}/topic', fn (int $group) => $mCompat("/groups/{$group}/topics"))->whereNumber('group');
Route::get('/m/community/{group}/topic/new', fn (int $group) => $mCompat("/groups/{$group}/topics/new"))->whereNumber('group');
Route::get('/m/community/{group}/event', fn (int $group) => $mCompat("/groups/{$group}/events"))->whereNumber('group');
Route::get('/m/community/{group}/event/new', fn (int $group) => $mCompat("/groups/{$group}/events/new"))->whereNumber('group');

// 308 keeps the method for stale in-flight forms; the canonical target resolves the surface itself.
Route::any('/m/{path?}', function (Request $request, string $path = '') {
    $query = $request->getQueryString();
    $target = '/'.$path;
    // A target that begins with an empty segment goes behind `/.`, since a Location of `//x` would leave this host.
    $target = str_starts_with($target, '//') ? '/.'.$target : $target;

    return redirect()->to($target.($query === null ? '' : '?'.$query), 308);
})->where('path', '.*')->name('compat.m_prefix');

// A router-level 404 has no session, locale or Classic shell; routing it here makes it an ordinary
// request. An OpenPNE 3 address in a spelling no route above takes is sent on from here.
Route::fallback(fn (Request $request) => ($target = Openpne3Address::target($request)) !== null
    ? redirect()->to($target)->header('Referrer-Policy', 'no-referrer')
    : ClassicErrorPage::respond($request, new NotFoundHttpException));
