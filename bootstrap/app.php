<?php

use App\Admin\AdminApp;
use App\Files\CanonicalUnavailableException;
use App\Files\ImageProcessingException;
use App\Files\ImageProcessorUnavailableException;
use App\Http\Middleware\EnsureAdministrator;
use App\Http\Middleware\EnsureFeatureEnabled;
use App\Http\Middleware\EnsureTimelinePostingEnabled;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LandOnDownloadPage;
use App\Http\Middleware\LoadAdminRealmInFull;
use App\Http\Middleware\LogOutStoppedAccounts;
use App\Http\Middleware\NoReferrer;
use App\Http\Middleware\NoStore;
use App\Http\Middleware\PrefixSessionCookie;
use App\Http\Middleware\PreventRequestForgery as AppPreventRequestForgery;
use App\Http\Middleware\RefuseOversizedIds;
use App\Http\Middleware\RefusePageOfAnotherMember;
use App\Http\Middleware\RefuseWritesWhileReadOnly;
use App\Http\Middleware\RemoveCookiesFromPublicFileResponses;
use App\Http\Middleware\ScrubMalformedInput;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\SignInThroughProxy;
use App\Http\Middleware\TakeSendKey;
use App\Http\Middleware\TickHousekeeping;
use App\Http\Middleware\WaitForTimesInUtc;
use App\Models\Member;
use App\Support\BootCaches;
use App\Support\ClassicErrorPage;
use App\Support\GuestLoginRedirect;
use App\Support\ReadOnlySite;
use App\Support\SecurityLog;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Session\Middleware\AuthenticatesSessions;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Inertia\Support\Header;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Log\LogLevel;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Webauthn\Exception\WebauthnException;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // .env is not loaded yet, so this sees the process environment only; a value in .env arrives
        // through config/trustedproxy.php.
        $proxies = trim((string) env('TRUSTED_PROXIES'));
        $middleware->trustProxies(
            at: $proxies === '' ? null : $proxies,
            // X-Forwarded-Host is deliberately not trusted: the Host is validated by trustHosts instead
            // (docs/internals/runtime.md, "Reverse proxy & HTTPS").
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO,
        );

        // Exactly APP_URL's host, subdomains refused too, so a forged Host cannot poison generated URLs
        // such as the password-reset link.
        $middleware->trustHosts(
            at: fn () => array_filter([
                ($host = parse_url((string) config('app.url'), PHP_URL_HOST)) ? '^'.preg_quote($host).'$' : null,
            ]),
            subdomains: false,
        );

        // Read as sent by the check that runs before the framework boots; both names, literal, because
        // this runs before the configuration that picks one (docs/internals/images.md, "The fast path").
        $middleware->encryptCookies(except: ['openpne-img', '__Host-openpne-img']);

        // Markdown and a stylesheet are stored as written, their first and last spaces and lines included.
        $middleware->trimStrings(except: ['config_value', 'config_value_markdown', AdminApp::savesSettings(...)]);
        $middleware->convertEmptyStringsToNull(except: [AdminApp::savesSettings(...)]);

        $middleware->prepend(PrefixSessionCookie::class);
        // Outermost, so every answer carries them, one refused before a route is found included.
        $middleware->prepend(SecurityHeaders::class);
        // Before anything that writes.
        $middleware->append(WaitForTimesInUtc::class);
        $middleware->append(RefuseWritesWhileReadOnly::class);
        $middleware->append(LoadAdminRealmInFull::class);
        $middleware->append(ScrubMalformedInput::class);

        // Global: the daily tick needs the signed-in request whatever the route group.
        $middleware->append(TickHousekeeping::class);

        // An abort unwinds only through middleware already entered, so SetLocale must
        // sit ahead of the first middleware that can abort (docs/internals/security.md).
        $middleware->web(prepend: [
            // Outermost, so it sees the response after EncryptCookies and
            // AddQueuedCookiesToResponse have attached the session cookies.
            RemoveCookiesFromPublicFileResponses::class,
            // Again here: laravel/mcp's global middleware adds a policy of its own to the consent
            // screen, which the outer pass would take for the screen's.
            SecurityHeaders::class,
        ], append: [
            SignInThroughProxy::class,
            LogOutStoppedAccounts::class,
            SetLocale::class,
            HandleInertiaRequests::class,
            EnsureAdministrator::class,
            RefuseOversizedIds::class,
            RefusePageOfAnotherMember::class,
            TakeSendKey::class,
        ], replace: [
            PreventRequestForgery::class => AppPreventRequestForgery::class,
        ]);
        $middleware->appendToPriorityList(ShareErrorsFromSession::class, PreventRequestForgery::class);
        $middleware->prependToPriorityList(PreventRequestForgery::class, SetLocale::class);
        $middleware->prependToPriorityList(SetLocale::class, SignInThroughProxy::class);
        $middleware->prependToPriorityList(SetLocale::class, LogOutStoppedAccounts::class);
        // Ahead of the CSRF check and every route middleware, so a 419, a guest redirect or a 429 at a secret URL carries these headers too.
        $middleware->prependToPriorityList(PreventRequestForgery::class, NoReferrer::class);
        $middleware->prependToPriorityList(PreventRequestForgery::class, NoStore::class);

        // Around auth, whose redirect it changes.
        $middleware->prependToPriorityList(AuthenticatesRequests::class, LandOnDownloadPage::class);

        // Before the binding, so that a write from another member's page is refused whether or not the record exists.
        $middleware->appendToPriorityList(AuthenticatesSessions::class, RefusePageOfAnotherMember::class);

        // The feature gate runs after auth, so a guest at a signed-in route never learns the toggle state, and before
        // ThrottleRequests and SubstituteBindings, so a disabled unit consumes no limiter and reads no
        // bound record.
        $middleware->appendToPriorityList(AuthenticatesRequests::class, EnsureFeatureEnabled::class);
        $middleware->appendToPriorityList(EnsureFeatureEnabled::class, EnsureTimelinePostingEnabled::class);

        // Around the binding, so a record that does not exist is answered with the same headers (`Vary`)
        // as one the visitor may not see.
        $middleware->appendToPriorityList(AuthenticatesSessions::class, HandleInertiaRequests::class);

        // After the session's credential check and before route-model binding, so a refused visitor
        // learns nothing of whether the bound record exists.
        $middleware->appendToPriorityList(AuthenticatesSessions::class, EnsureAdministrator::class);

        // Sanctum ships its ability checks unaliased; `ability` is the any-of check, which for a single
        // ability is also all-of.
        $middleware->alias(['ability' => CheckForAnyAbility::class]);

        // An already-authenticated member on /login or /register goes through the root so the
        // landing stays surface-aware; the framework default would pick the Modern /dashboard.
        $middleware->redirectUsersTo(fn () => route('home'));

        // Null for the MCP endpoint, which answers 401 with no body: a bearer client has no login form,
        // and a target here would flash a notice into a session that realm never starts.
        $middleware->redirectGuestsTo(
            fn (Request $request): ?string => $request->is('mcp') ? null : GuestLoginRedirect::target(),
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The handler ignores every HttpException by default, and un-ignoring only the subclass would
        // not lift that, so the parent is un-ignored and ->stop() keeps the rest out of the default channel.
        $exceptions->stopIgnoring(HttpException::class);

        // Unspent second factors and reset tokens stay out of the old input a failed form writes to the
        // session (docs/internals/security.md, "Member re-authentication").
        $exceptions->dontFlash(['code', 'recovery_code', 'token', 'auth_token', 'reauth_grant']);

        // Passport's guard reports every bearer it cannot read, which on `auth:sanctum,oauth` is each
        // refused personal token too; the endpoint already answers these with 401.
        $exceptions->dontReport(OAuthServerException::class);
        $exceptions->report(function (HttpException $e): void {
            if ($e instanceof ThrottleRequestsException) {
                // The limiter key is never logged: login keys embed the attempted email.
                SecurityLog::event('throttle.hit', [
                    'route' => request()->route()?->getName(),
                    'member_id' => ($user = request()->user()) instanceof Member ? $user->getKey() : null,
                ]);
            }
        })->stop();

        // A picture the processor refuses is not there (404); a processor outage is retryable (503).
        $exceptions->map(ImageProcessingException::class, fn (ImageProcessingException $e) => new NotFoundHttpException('', $e));
        $exceptions->map(CanonicalUnavailableException::class, fn (CanonicalUnavailableException $e) => new NotFoundHttpException('', $e));
        $exceptions->map(ImageProcessorUnavailableException::class, fn (ImageProcessorUnavailableException $e) => new HttpException(503, '', $e, ['Retry-After' => '30']));

        // Its message names the model and the id, which would set a record that does not exist apart from
        // one the visitor may not see.
        $exceptions->map(ModelNotFoundException::class, fn (ModelNotFoundException $e) => new NotFoundHttpException('', $e));

        // The database takes no write (a full disk, a server made read-only): what was sent is still on the page. A commit
        // fails without a query.
        $exceptions->map(PDOException::class, fn (PDOException $e) => ReadOnlySite::refusal($e) ?? $e);

        // A 405 from the router or a body over PHP's limit comes before the session, so before SetLocale, and so does what a read-only site refuses.
        $exceptions->render(function (HttpExceptionInterface $e, Request $request): void {
            if (! $request->hasSession() && ($e->getStatusCode() < 500 || isset($e->getHeaders()[ReadOnlySite::HEADER]))) {
                App::setLocale(SetLocale::browserLocale($request));
            }
        });

        // A render callback rather than a view per status, which would apply to every realm and surface.
        $exceptions->render(fn (HttpExceptionInterface $e, Request $request) => ClassicErrorPage::render($request, $e));

        // An AI client shows its model the body alone, so the wait is in it.
        $exceptions->render(fn (ThrottleRequestsException $e, Request $request) => $request->is('mcp')
            ? response()->json(['message' => 'Too many calls: this one did nothing. Wait '.($e->getHeaders()['Retry-After'] ?? 60).' seconds, then make it again; '.($e->getHeaders()['X-RateLimit-Limit'] ?? 60).' are taken in a minute.'], 429, $e->getHeaders())
            : null);

        // Following the redirect to the login page would take what was written with it, so a form sent after the login
        // ended is answered with the status alone, and the page says so over the text (http-error-dialog.tsx).
        // The withdrawal's own second press is told what became of it ({@see GuestLoginRedirect}).
        $exceptions->render(fn (AuthenticationException $e, Request $request) => $request->hasHeader(Header::INERTIA)
            && ! $request->isMethod('GET') && ! $request->routeIs('logout', 'member.config.withdrawal')
                ? response('', 401)
                : null);

        // Rendered as the member's input (422) but still reported: the same class covers a corrupt
        // stored credential or a moved domain, which must not vanish behind a retry message.
        $exceptions->level(WebauthnException::class, LogLevel::WARNING);
        $exceptions->render(fn (WebauthnException $e, Request $request) => app(ExceptionHandler::class)
            ->render($request, InvalidPasskeyException::make(__('The passkey could not be used. Please try again.'))));
    })->create();

// Deployer-chosen env and storage paths; unset means the in-project locations (docs/internals/runtime.md).
if ($path = getenv('OPENPNE_ENV_PATH')) {
    $app->useEnvironmentPath($path);
}
if ($path = getenv('LARAVEL_STORAGE_PATH')) {
    $app->useStoragePath($path);
}

BootCaches::dropStale($app);

return $app;
