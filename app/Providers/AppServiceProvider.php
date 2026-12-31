<?php

namespace App\Providers;

use App\Auth\MemberUserProvider;
use App\Auth\PassportGuard;
use App\Auth\PasswordBrokers;
use App\Auth\SessionGuard;
use App\Cache\DatabaseStore;
use App\Captcha\AltchaCaptcha;
use App\Captcha\Captcha;
use App\Captcha\ConfigurableCaptcha;
use App\Database\MariaDbConnection;
use App\Database\MySqlConnection;
use App\Database\PatientConnector;
use App\Database\SQLiteConnection;
use App\Database\SQLiteConnector;
use App\Database\TimesToUtc;
use App\Features\GroupTalk\GroupTalkNotifyDefault;
use App\Features\GroupTalk\SavedMessages;
use App\Features\Home\Queries\YearReview;
use App\Features\Home\UnreadCounts;
use App\Features\Polls\Queries\PollReader;
use App\Features\Reactions\ClassicPicker;
use App\Files\FileOwners;
use App\Files\SniffedType;
use App\Http\Middleware\PrefixSessionCookie;
use App\Http\Middleware\StartSession;
use App\Http\Middleware\ThrottleMcpByIp;
use App\LinkCard\InternalCardResolver;
use App\LinkCard\LinkCardSettings;
use App\Listeners\Http\DeclareContentLength;
use App\Mail\MailManager;
use App\Mcp\McpAbilities;
use App\Mcp\OAuth\AuthorizeController;
use App\Mcp\OAuth\ConsentPage;
use App\Mcp\OAuth\LockedAccessTokenRepository;
use App\Mcp\OAuth\SingleUseAuthCodeRepository;
use App\Mcp\OAuth\SingleUseRefreshTokenRepository;
use App\Mcp\WrittenOnce;
use App\Models\BannerImage;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\DirectMessage;
use App\Models\File;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\SiteReaction;
use App\Models\Sticker;
use App\Models\TimelinePost;
use App\Models\Vendor\OAuthAccessToken;
use App\Models\Vendor\OAuthAuthCode;
use App\Models\Vendor\OAuthClient;
use App\Models\Vendor\OAuthDeviceCode;
use App\Models\Vendor\OAuthRefreshToken;
use App\Models\Vendor\Passkey;
use App\Models\Vendor\PersonalAccessToken;
use App\Observers\MemberObserver;
use App\Policies\FilePolicy;
use App\Policies\MemberPolicy;
use App\Queue\DeferredCallbacks;
use App\Queue\DeferredConnector;
use App\Rules\MaxBytes;
use App\Rules\NotCommonPassword;
use App\Rules\NotContextWord;
use App\Services\CountryListService;
use App\Services\SnsSettingService;
use App\Services\TermService;
use App\Session\MemberSessionLifetime;
use App\Session\RealmDatabaseSessionHandler;
use App\Support\BootCaches;
use App\Support\ClassicOnlyResponseFactory;
use App\Support\MemberBudget;
use App\Support\PageMember;
use App\Support\ReadOnlySite;
use App\Support\SchedulerMark;
use App\Support\SentOnce;
use App\Support\SiteMail;
use App\Support\SiteTimezone;
use App\Support\ThrottleAddress;
use App\Support\ViewerRelations;
use App\Translation\TermTranslator;
use Closure;
use DateInterval;
use Illuminate\Auth\Passwords\PasswordBrokerManager;
use Illuminate\Cache\CacheManager;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cache\Repository;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\MariaDbConnector;
use Illuminate\Database\Connectors\MySqlConnector;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\QueueManager;
use Illuminate\Session\Middleware\StartSession as FrameworkStartSession;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Rules\Password;
use Inertia\ResponseFactory as InertiaResponseFactory;
use InvalidArgumentException;
use Laravel\Mcp\Server\Registrar;
use Laravel\Passkeys\Passkeys;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Bridge\AccessTokenRepository;
use Laravel\Passport\Bridge\AuthCodeRepository;
use Laravel\Passport\Bridge\RefreshTokenRepository;
use Laravel\Passport\Passport;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /** Far past any list's last page, and small enough that no page size overflows the offset. */
    private const MAX_PAGE = 1_000_000_000;

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Registered before any connection is made, so migrations get them too (docs/internals/runtime.md, "Row ids" and "Site timezone").
        Connection::resolverFor('sqlite', fn ($pdo, $database, $prefix, $config) => new SQLiteConnection($pdo, $database, $prefix, $config));
        Connection::resolverFor('mysql', fn ($pdo, $database, $prefix, $config) => new MySqlConnection($pdo, $database, $prefix, $config));
        Connection::resolverFor('mariadb', fn ($pdo, $database, $prefix, $config) => new MariaDbConnection($pdo, $database, $prefix, $config));
        // Before a package's provider asks for a store.
        $this->callAfterResolving('cache', function (CacheManager $cache): void {
            $cache->extend('database', function ($app, array $config): Repository {
                $store = new DatabaseStore(
                    $app['db']->connection($config['connection'] ?? null),
                    $config['table'],
                    $config['prefix'] ?? $app['config']->get('cache.prefix'),
                    $config['lock_table'] ?? 'cache_locks',
                    $config['lock_lottery'] ?? [2, 100],
                    $config['lock_timeout'] ?? 86400,
                    $app['config']->get('cache.serializable_classes'),
                );

                return $app['cache']->repository($store->setLockConnection($app['db']->connection($config['lock_connection'] ?? $config['connection'] ?? null)), $config);
            });
        });
        $this->app->bind('db.connector.sqlite', SQLiteConnector::class);
        $this->app->bind('db.connector.mysql', fn () => new PatientConnector(new MySqlConnector));
        $this->app->bind('db.connector.mariadb', fn () => new PatientConnector(new MariaDbConnector));

        SniffedType::install();

        $this->app->scoped(DeferredCallbackCollection::class, DeferredCallbacks::class);

        $this->app->singleton(TermService::class);
        // Rebinds the package singleton: app providers register after package ones.
        $this->app->singleton(InertiaResponseFactory::class, ClassicOnlyResponseFactory::class);

        // Before Passport boots: its routes are replaced by the subset in routes/ai.php and
        // routes/web.php (docs/internals/mcp.md, "Signing in from a client").
        Passport::ignoreRoutes();
        Passport::useTokenModel(OAuthAccessToken::class);
        Passport::useRefreshTokenModel(OAuthRefreshToken::class);
        Passport::useAuthCodeModel(OAuthAuthCode::class);
        Passport::useClientModel(OAuthClient::class);
        Passport::useDeviceCodeModel(OAuthDeviceCode::class);
        Passkeys::usePasskeyModel(Passkey::class);
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);
        $this->app->bind(AccessTokenRepository::class, LockedAccessTokenRepository::class);
        $this->app->bind(RefreshTokenRepository::class, SingleUseRefreshTokenRepository::class);
        $this->app->bind(AuthCodeRepository::class, SingleUseAuthCodeRepository::class);
        $this->app->when(AuthorizeController::class)->needs(StatefulGuard::class)->give(fn () => Auth::guard('member'));

        $this->app->singleton(PrefixSessionCookie::class);

        // Bound under the framework class rather than listed in the web group: every stack naming
        // that class gets ours, and the middleware priority list still matches it by name.
        $this->app->singleton(FrameworkStartSession::class, fn ($app): StartSession => new StartSession(
            $app->make(SessionManager::class),
            fn () => $app->make(CacheFactory::class),
        ));

        // Request-scoped so the shell's nav badges and the dashboard notices reuse one set of counts.
        $this->app->scoped(UnreadCounts::class);
        $this->app->scoped(SavedMessages::class);

        // Holds the country list read from the cache store for the rest of the request.
        $this->app->scoped(CountryListService::class);

        // Scoped, not singleton: a queue worker outlives its jobs, and a job's re-read of this setting
        // must see an operator's switch-off rather than what the worker booted with.
        $this->app->scoped(LinkCardSettings::class);

        // Same scope, same reason it is not static: it holds records read for this page's internal
        // cards, and a worker serves many jobs (see InternalCardResolver).
        $this->app->scoped(InternalCardResolver::class);
        $this->app->scoped(YearReview::class);
        $this->app->scoped(PollReader::class);
        // One listener for the process; what it knows of a call ends with the call.
        $this->app->singleton(WrittenOnce::class);
        $this->app->singleton(SentOnce::class);
        $this->app->scoped(ClassicPicker::class);

        // Scoped for the same reason as LinkCardSettings.
        $this->app->scoped(ViewerRelations::class);

        $this->app->scoped(FileOwners::class);

        // Likewise scoped: it is a catalog kind's default, so a fan-out asks it once per job and a
        // settings page once per request, and an administrator's flip must reach the next one.
        $this->app->scoped(GroupTalkNotifyDefault::class);

        $this->app->singleton(Captcha::class, function ($app): Captcha {
            $config = $app['config']['openpne.captcha'];

            // Fail loudly on an unknown driver rather than silently enforcing nothing.
            $driver = match ($config['driver']) {
                'altcha' => new AltchaCaptcha(
                    $config['hmac_key'] ?: hash('sha256', (string) $app['config']['app.key'].'|altcha'),
                    (int) $config['altcha']['cost'],
                    (int) $config['altcha']['max_number'],
                    (int) $config['altcha']['expires_seconds'],
                ),
                default => throw new InvalidArgumentException("Unknown captcha driver [{$config['driver']}]."),
            };

            // Whether the challenge is enforced is the admin `captcha_enabled` setting, resolved per
            // call by the wrapper (config supplies only the driver's tuning).
            return new ConfigurableCaptcha($app->make(SnsSettingService::class), $driver);
        });

        // Extended, not bound: the framework's deferred provider would bind its own over ours.
        $this->app->extend('mail.manager', MailManager::replacing(...));

        $this->app->extend('auth.password', fn (PasswordBrokerManager $brokers, Application $app): PasswordBrokers => new PasswordBrokers($app));

        $this->app->extend('queue', function (QueueManager $queues): QueueManager {
            $queues->addConnector('deferred', fn (): DeferredConnector => new DeferredConnector);

            return $queues;
        });

        $this->app->extend('translator', function (Translator $base, $app) {
            $wrapped = new TermTranslator(
                $app['translation.loader'],
                $base->getLocale(),
                $app->make(TermService::class),
            );
            $wrapped->setFallback($base->getFallback());

            return $wrapped;
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        SiteTimezone::assertUsable((string) config('app.timezone'));
        Event::listen(MigrationsStarted::class, TimesToUtc::whenMigrating(...));
        SiteMail::obeyServer();
        BootCaches::listen($this->app->make(Dispatcher::class), $this->app);
        SchedulerMark::listen($this->app->make(Dispatcher::class));

        // Every form of a Blade page names the member it was drawn for beside its token, in the one place all of them
        // pass through (App\Http\Middleware\RefusePageOfAnotherMember).
        Blade::directive('csrf', fn (): string => '<?php echo csrf_field(), \\'.PageMember::class.'::field(), \\'.SentOnce::class.'::field(); ?>');

        // Registered after the package providers' listeners so it measures the body they leave.
        Event::listen(RequestHandled::class, DeclareContentLength::class);

        if (config('openpne.security.force_https')) {
            // Commit URL generation + the session cookie to HTTPS even when PHP sees a plain-HTTP
            // request (e.g. behind a TLS-terminating proxy), so links and cookies are never downgraded.
            URL::forceScheme('https');
            config(['session.secure' => true]);
        }

        // The `members` guard and password broker use this so an AI account — a member owned by
        // another, holding no credential of its own — is not retrievable by session id, remember-me
        // cookie or credentials (see MemberUserProvider).
        Auth::provider('member-eloquent', fn ($app, array $config): MemberUserProvider => new MemberUserProvider($app['hash'], $config['model']));

        // The scheduler and a queue worker wait, as in maintenance mode: a copy of the database already taken lacks what
        // they write. Once the command starts, so that a site's own tasks are among them.
        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            if ($event->command === 'schedule:run') {
                foreach ($this->app->make(Schedule::class)->events() as $task) {
                    $task->skip(ReadOnlySite::declared(...));
                }
            }
        });
        Event::listen(Looping::class, fn (): ?bool => ReadOnlySite::declared() ? false : null);

        // Must not ask the guard: it would re-enter the driver being built.
        Session::extend('database', fn ($app): RealmDatabaseSessionHandler => new RealmDatabaseSessionHandler(
            $app['db']->connection($app['config']->get('session.connection')),
            (string) $app['config']->get('session.table'),
            (int) $app['config']->get('session.lifetime'),
            $app,
            MemberSessionLifetime::idleMinutes(),
        ));

        Auth::extend('session', fn ($app, string $name, array $config): SessionGuard => SessionGuard::make($app, $name, $config));
        Auth::extend('passport-if-keyed', fn ($app, string $name, array $config) => PassportGuard::make($app, $config));
        $this->configurePassport();

        // The one password policy; the guessability rules are gated so a dev environment can opt out
        // (docs/internals/security.md).
        Password::defaults(function (): Password {
            // bcrypt takes no NUL byte.
            $rules = [new MaxBytes(72), 'not_regex:/\0/'];
            if (config('openpne.password.blocklist')) {
                $rules[] = new NotCommonPassword;
                $rules[] = new NotContextWord;
            }

            return Password::min(8)->rules($rules);
        });

        // The first alias mapping to a class is what getMorphClass() writes, so each legacy alias is
        // listed after its current one and stays readable.
        Relation::morphMap([
            'member' => Member::class,
            'diary' => Diary::class,
            'diaryComment' => DiaryComment::class,
            'group' => Group::class,
            'community' => Group::class,
            'groupTopic' => GroupTopic::class,
            'groupTopicComment' => GroupTopicComment::class,
            'communityTopic' => GroupTopic::class,
            'communityTopicComment' => GroupTopicComment::class,
            'groupEvent' => GroupEvent::class,
            'groupEventComment' => GroupEventComment::class,
            'communityEvent' => GroupEvent::class,
            'communityEventComment' => GroupEventComment::class,
            'bannerImage' => BannerImage::class,
            'directMessage' => DirectMessage::class,
            'message' => DirectMessage::class,
            'timelinePost' => TimelinePost::class,
            'groupMessage' => GroupMessage::class,
            'siteReaction' => SiteReaction::class,
            'sticker' => Sticker::class,
        ]);

        Gate::policy(File::class, FilePolicy::class);
        Gate::policy(Member::class, MemberPolicy::class);

        Member::observe(MemberObserver::class);

        $this->configureRateLimiting();
        $this->configurePagination();
    }

    /**
     * The framework's resolver takes any page an integer can hold, and the offset computed from a large one
     * overflows. A page out of range is read as a page that is not a number is: as the first.
     */
    private function configurePagination(): void
    {
        Paginator::currentPageResolver(function (string $pageName = 'page'): int {
            $page = filter_var($this->app->make('request')->input($pageName), FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1, 'max_range' => self::MAX_PAGE],
            ]);

            return $page === false ? 1 : $page;
        });
    }

    /**
     * Scopes carry the same abilities the personal tokens do, so the `/mcp` gate reads both
     * kinds alike; `mcp:use` is the one the client asks for (docs/internals/mcp.md, "Signing in
     * from a client").
     */
    private function configurePassport(): void
    {
        Passport::tokensCan([
            Registrar::OAUTH_SCOPE => 'Use the MCP server',
            McpAbilities::READ => 'Read as this member',
            McpAbilities::WRITE => 'Write as this member',
            McpAbilities::MEMBER => 'Take part as this member does on the screens',
            McpAbilities::MESSAGES => 'Read and write this member\'s direct messages',
            McpAbilities::SETTINGS => 'Read the settings of the site and propose changes, and nothing else',
        ]);
        // Intervals: Passport makes one of a time by its wall clock, an hour off where the clocks are set back.
        Passport::tokensExpireIn(new DateInterval('PT1H'));
        Passport::refreshTokensExpireIn(new DateInterval('P30D'));
        Passport::authorizationView(fn (array $params) => $this->app->make(ConsentPage::class)->render($params));
    }

    /**
     * Named limiters for the content-posting and mail-triggering member writes, the keystroke-driven
     * endpoints a compose form calls, the reactor list, the one read a pointer or a keyboard fires
     * without navigating, and the search screens, which scan a table per request (auth-flow limiters
     * live in FortifyServiceProvider). Attached per route in routes/web.php.
     */
    private function configureRateLimiting(): void
    {
        foreach ([MemberBudget::Posting, MemberBudget::DirectMessage, MemberBudget::Reaction] as $budget) {
            RateLimiter::for($budget->limiter(), $this->budgetLimiter($budget));
        }
        RateLimiter::for('preview', $this->writeLimiter('preview', 'preview', 'preview_ip'));
        RateLimiter::for('mention-search', $this->writeLimiter('mention-search', 'mention_search', 'mention_search_ip'));
        RateLimiter::for('friend-request', $this->writeLimiter('friend', 'friend', 'friend_ip'));
        RateLimiter::for('group-join', $this->writeLimiter('group', 'group', 'group_ip'));
        RateLimiter::for('reaction-read', $this->writeLimiter('reaction-read', 'reaction_read', 'reaction_read_ip'));
        $search = $this->budgetLimiter(MemberBudget::Search);
        RateLimiter::for(MemberBudget::Search->limiter(), fn (Request $request): array|Limit => self::isUnfilteredMemberArchive($request) ? Limit::none() : $search($request));
        RateLimiter::for('mcp', $this->tokenLimiter());
    }

    /** A member's diary archive runs a LIKE over that member's entries only under a keyword; with one it spends the budget the search screens share. */
    private static function isUnfilteredMemberArchive(Request $request): bool
    {
        if (! $request->routeIs('diary.list_member', 'diary.list_member.archive')) {
            return false;
        }
        $keyword = $request->query('keyword');

        return ! is_string($keyword) || Str::trim($keyword) === '';
    }

    /**
     * Keyed by the token rather than the member, so one runaway client cannot spend a sibling token's
     * budget. Runs only once a token has been accepted; the unauthenticated caller is bounded earlier
     * by ThrottleMcpByIp.
     */
    private function tokenLimiter(): Closure
    {
        return function (Request $request): Limit {
            $request->attributes->set(ThrottleMcpByIp::HAS_TOKEN_LIMIT, true);
            $perMinute = max(0, (int) config('openpne.throttle.mcp'));
            if ($perMinute === 0) {
                return Limit::none();
            }

            $user = $request->user();
            $token = $user instanceof Member ? $user->currentAccessToken() : null;

            // A session user carries a TransientToken with no id of its own; the endpoint admits no
            // such caller, so falling back to the IP is a backstop rather than a second key space.
            return Limit::perMinute($perMinute)->by('mcp|'.match (true) {
                $token instanceof PersonalAccessToken => $token->getKey(),
                $token instanceof AccessToken => 'oauth:'.$token->oauth_access_token_id,
                default => ThrottleAddress::of($request),
            });
        };
    }

    /** A budget the MCP tools spend too, so its keys are MemberBudget's. */
    private function budgetLimiter(MemberBudget $budget): Closure
    {
        return $this->writeLimiter($budget->prefix(), $budget->value, $budget->value.'_ip');
    }

    /**
     * A disabled (0) limb is omitted rather than passed as Limit::none(): ThrottleRequests bypasses
     * only a none() returned alone, and a none() inside an array degrades to a shared-key PHP_INT_MAX
     * limit.
     */
    private function writeLimiter(string $prefix, string $perMemberKey, string $perIpKey): Closure
    {
        return function (Request $request) use ($prefix, $perMemberKey, $perIpKey): array|Limit {
            $perMember = max(0, (int) config("openpne.throttle.{$perMemberKey}"));
            $perIp = max(0, (int) config("openpne.throttle.{$perIpKey}"));

            $limits = [];
            if ($perMember > 0) {
                $limits[] = Limit::perMinute($perMember)->by($prefix.'|'.($request->user()?->getKey() ?? ThrottleAddress::of($request)));
            }
            if ($perIp > 0) {
                $limits[] = Limit::perMinute($perIp)->by($prefix.'-ip|'.ThrottleAddress::of($request));
            }

            return $limits === [] ? Limit::none() : $limits;
        };
    }
}
