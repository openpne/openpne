<?php

namespace App\Http\Middleware;

use App\Admin\AdminApp;
use App\Admin\Look\LookScreen;
use App\Auth\External\ExternalSignInOnly;
use App\Auth\MemberSessions;
use App\Auth\ProxySignIn\ProxySignIn;
use App\Features\GroupTalk\Queries\NavTalkRooms;
use App\Features\Home\UnreadCounts;
use App\Features\PasswordHelp\PasswordHelp;
use App\Features\PasswordHelp\PasswordHelpers;
use App\Files\GeneratedIcon;
use App\Files\ImageUploadPolicy;
use App\Models\Member;
use App\Notifications\Push\WebPushConfig;
use App\Services\SnsSettingService;
use App\Services\TermService;
use App\Support\AdminRealm;
use App\Support\Autoplay;
use App\Support\BrandColor;
use App\Support\ClassicOnlyHandoff;
use App\Support\Feature;
use App\Support\LayoutHooks;
use App\Support\ModernMenu;
use App\Support\PushDelivery;
use App\Support\ReadOnlySite;
use App\Support\SnsSettingKey;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Middleware;
use Inertia\Support\Header;
use Inertia\Support\RequestAttribute;
use Symfony\Component\HttpFoundation\Response;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    /** Flashed by a write that may leave other writing on the page it came from, such as a sticker sent beside a draft. */
    public const string KEEPS_WRITING = 'keeps_writing';

    public function handle(Request $request, Closure $next): Response
    {
        // The browser keeps each page's props in its history; the login screen drops the key they are encrypted with.
        // Over plain HTTP the browser has no encryption, and Inertia would fail at every visit. A browser sends
        // Sec-Fetch-* only where it has, which tells it behind a proxy the site does not name too.
        Inertia::encryptHistory($request->isSecure() || $request->hasHeader('Sec-Fetch-Site'));

        $response = ClassicOnlyHandoff::for($request) ?? parent::handle($request, $next);

        // Again after the parent, which sets it before it swaps in the empty answer of a changed asset version or of a
        // redirect with a fragment. Without it a browser going back shows that stored answer as the page.
        if (! in_array(Header::INERTIA, $response->getVary(), true)) {
            $response->setVary(Header::INERTIA, false);
        }

        // Not compressed (docs/internals/runtime.md), so Japanese and addresses go as they are and not as twice their length in escapes.
        if ($response instanceof JsonResponse && $response->headers->has(Header::INERTIA)) {
            // Not setEncodingOptions(), which empties the answer when it cannot read its own data again, as with a key that begins with a NUL.
            $plain = json_encode(json_decode((string) $response->getContent()), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (is_string($plain) && $plain !== 'null') {
                $response->setJson($plain);
            }
        }

        return $response;
    }

    /**
     * A refused submission, or a write beside a draft, is answered as it is, since the full load would take what is written with it. It goes out under
     * the version the browser runs, so that the next visit loads the new one.
     *
     * Undoes the put-back of the page flash this visit pulled that Inertia added in 3.8, so it never lands in the stored session:
     * a shown-once value rides on it and must be drawn again from what the session keeps (docs/internals/security.md, "Member two-factor authentication").
     */
    public function onVersionChange(Request $request, Response $response): Response
    {
        if ($response instanceof JsonResponse && $response->headers->has(Header::INERTIA) && $request->hasSession() && $request->session()->hasAny(['errors', self::KEEPS_WRITING])) {
            $page = $response->getData();
            $page->version = $request->header(Header::VERSION, '');

            return $response->setData($page);
        }

        $request->attributes->remove(RequestAttribute::PULLED_FLASH_DATA);

        return parent::onVersionChange($request, $response);
    }

    public function rootView(Request $request): string
    {
        return self::drawsAdmin($request) ? 'admin' : parent::rootView($request);
    }

    /** The look editor's preview has an address of the admin realm, so its gate, and is a page of the member app. */
    private static function drawsAdmin(Request $request): bool
    {
        return AdminRealm::matches($request) && ! $request->is(LookScreen::PREVIEW_PATH);
    }

    /**
     * What costs anything is a closure, which only a page that is drawn calls: most requests are the data
     * an open page asks for every few seconds.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $locale = app()->getLocale();
        if (self::drawsAdmin($request)) {
            return [
                ...parent::share($request),
                'name' => fn () => sns_name(),
                'pageMember' => $request->user('member')?->id,
                'panelName' => fn () => sns_name().' '.__('Admin panel'),
                'navigation' => fn () => AdminApp::navigation(),
                'flash' => [
                    'status' => fn () => $request->session()->get('status'),
                    'error' => fn () => $request->session()->get('error'),
                ],
                'readOnly' => fn () => ReadOnlySite::declared(),
                'externalOnly' => fn () => ExternalSignInOnly::inForce(),
                'locale' => $locale,
                'timezone' => config('app.timezone'),
                'imageUpload' => fn () => ImageUploadPolicy::shared(),
                'terms' => fn () => $this->termsForClient($locale),
                'iconRaster' => fn () => app(GeneratedIcon::class)->wantedRaster(),
            ];
        }

        $user = $request->user('member');

        return [
            ...parent::share($request),
            'name' => fn () => sns_name(),
            // Who the page is drawn for, which the client names in what it writes (RefusePageOfAnotherMember).
            'pageMember' => $user?->id,
            'auth' => fn () => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'loginId' => $user->login_id,
                    'imageUrl' => $user->avatar?->file?->thumbnailUrl(120, 120, square: true),
                    'avatarColor' => $user->avatar_color?->hex(),
                    // Always false in practice — an AI account cannot sign in — but the shape is a
                    // member reference, and one shape means one Avatar call everywhere.
                    'isAi' => $user->isAiAccount(),
                    // Shown only to the member it describes, so no member page tells one member another
                    // is an administrator (docs/internals/administrators.md, "Links between the realms").
                    'canAccessAdmin' => $user->canAccessAdmin(),
                ] : null,
            ],
            'readOnly' => fn () => ReadOnlySite::declared(),
            'externalOnly' => fn () => ExternalSignInOnly::inForce(),
            'passwordRecovery' => fn () => $user === null ? null : ProxySignIn::passwordRecoveryUrl($request),
            'passwordHelpNotice' => fn () => $user === null ? null : PasswordHelpers::notice($user),
            // On the first page alone, as it stays until they do something.
            'passwordUnprepared' => fn () => $user !== null && $request->routeIs('home') && PasswordHelp::unprepared($user),
            // A guest gets a constant all-false map in the same shape, so this prop discloses no toggle
            // state and the client type stays non-nullable.
            'enabledFeatures' => fn () => $user
                ? Feature::enabledMap()
                : array_fill_keys(array_column(Feature::cases(), 'value'), false),
            'modernHome' => fn () => app(SnsSettingService::class)->get(SnsSettingKey::ModernHome)->value,
            // Null for a guest, who has no menu.
            'menu' => fn () => $user ? ModernMenu::forPages() : null,
            'groupList' => fn () => app(SnsSettingService::class)->get(SnsSettingKey::ModernGroupList)->value,
            // False for a guest, who cannot reach the switch that stops it (docs/internals/images.md,
            // "Which placements animate"); a closure, so a partial reload that leaves it out reads no row.
            'autoplayAnimations' => fn () => $user?->autoplayAnimations() === Autoplay::On,
            // Null for a guest, who has no hint to dismiss and no row to keep it in.
            'rowActionsHint' => fn () => $user?->rowActionsHint()->value,
            'imageUpload' => fn () => ImageUploadPolicy::shared(),
            'unread' => $user ? fn () => app(UnreadCounts::class)->for($user) : null,
            'layoutHooks' => fn () => app(LayoutHooks::class)->clientMap(),
            // Null rather than an empty list for a guest or while talk is off; the nav renders no room
            // section on null.
            'talkNavRooms' => fn () => $user !== null && Feature::GroupTalk->enabled()
                ? app(NavTalkRooms::class)($user)
                : null,
            // Null for a guest or a site without a VAPID keypair; the UI hides push on null, so nothing
            // else re-derives availability.
            'push' => fn () => $user !== null && WebPushConfig::configured()
                ? ['vapidPublicKey' => (string) config('webpush.vapid.public_key'), 'login' => MemberSessions::currentKey($request->session()), 'paused' => $user->pushDelivery() === PushDelivery::Disabled]
                : null,
            // Without a square logo the mark is a color badge with the site's initial; without a wide one, the mark and the site name.
            'snsLogo' => fn () => [
                'color' => brand_color() ?? BrandColor::DEFAULT,
                'square' => brand_logo(SnsSettingKey::BrandLogoFile, SnsSettingKey::BrandLogoDarkFile),
                'wide' => brand_logo(SnsSettingKey::BrandLogoWideFile, SnsSettingKey::BrandLogoWideDarkFile),
            ],
            'flash' => [
                'status' => fn () => $request->session()->get('status'),
                'error' => fn () => $request->session()->get('error'),
            ],
            'locale' => $locale,
            // Shipped so the client formats in the site's zone rather than the browser's, which would
            // make Modern and Classic disagree by the viewer's offset (docs/internals/runtime.md).
            'timezone' => config('app.timezone'),
            'terms' => fn () => $this->termsForClient($locale),
        ];
    }

    /**
     * Expand each term into the case/plural placeholder variants the client
     * looks up directly (`%name%`, `%Name%`, `%names%`, `%Names%`), so the
     * frontend stays a flat dictionary read and irregular plurals are
     * resolved here. Japanese collapses every variant to the same value
     * because it has no case and no pluralisation.
     *
     * @return array<string, string>
     */
    private function termsForClient(string $locale): array
    {
        $terms = app(TermService::class)->getTerms($locale);
        $isJa = str_starts_with($locale, 'ja');

        $expanded = [];
        foreach ($terms as $name => $value) {
            $upper = $isJa ? $value : Str::ucfirst($value);
            $plural = $isJa ? $value : Str::plural($value);
            $pluralUpper = $isJa ? $value : Str::ucfirst($plural);

            $expanded[$name] = $value;
            $expanded[Str::ucfirst($name)] = $upper;
            $pluralKey = Str::plural($name);
            $expanded[$pluralKey] = $plural;
            $expanded[Str::ucfirst($pluralKey)] = $pluralUpper;
        }

        return $expanded;
    }
}
