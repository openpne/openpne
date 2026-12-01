# Runtime

Some deployments keep an application's secrets and writable runtime state outside its code checkout
— for example when the checkout is a read-only, immutable release. Two process environment
variables, read with `getenv()` before the app boots
([`bootstrap/app.php`](../../bootstrap/app.php)), let a deployer relocate them: `OPENPNE_ENV_PATH`,
the directory the `.env` file is loaded from (`useEnvironmentPath()`), and `LARAVEL_STORAGE_PATH`,
the `storage/` directory (`useStoragePath()`). Set them in the process manager, web server, or
container environment. With neither set the hook is a no-op: it only relocates paths, never changes
behavior. `OPENPNE_ENV_PATH` must not be set inside `.env` — it is resolved before the `.env` file
is loaded and is what tells the framework where that file lives.

Stored bytes are never served from a bare disk URL: every file, thumbnail and the custom stylesheet
streams through the app, so an install never needs `storage:link` and the storage path can live
anywhere `LARAVEL_STORAGE_PATH` points. `public/index.php` answers three things before the
autoloader, in this order, each needing nothing from the framework: maintenance mode, the image fast
path ([images.md](images.md), "The fast path"), then the body length refusal
([security.md](security.md#request-body-length)). The fast path keeps the storage contract: it reads
the cache disk by its filesystem path and finds its own file under the same `LARAVEL_STORAGE_PATH`.
A deploy that wants that file in place before the first request, or gone the moment the fast path is
switched off, runs `php artisan openpne:image-fast-path`.

## Migrations and maintenance mode

A migration that drops a column the old code still writes, or adds a NOT NULL column the new code
needs, runs with the site in maintenance mode (`php artisan down`): neither version of the code can
run against the other's table ([group-boards.md](group-boards.md#the-board-key-is-bumped_at) is
one).

## OAuth signing keys

An AI client that signs in rather than pasting a token ([mcp.md](mcp.md), "Signing in from a
client") needs the site to hold an RSA pair. `php artisan passport:keys` writes
`storage/oauth-private.key` and `storage/oauth-public.key` (so `LARAVEL_STORAGE_PATH` relocates
them with the rest); `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY` carry the same pair in the
environment instead. Without either the OAuth routes are not registered (`PassportKeys::present()`)
and the endpoint behaves as a bearer-only one; the choice is made when the routes load, so a cached
route table is rebuilt after the keys change. Replacing the pair ends every access token at once;
clients recover by refreshing.

## Site timezone

`APP_TIMEZONE` is the site's single clock. There is no per-member timezone: stored wall-clock time
and displayed wall-clock time are the same value read in the same zone, on both surfaces. An
administrator invite's expiry holds Unix seconds instead: it is an elapsed time that a
daylight-saving change must not stretch or shrink
([administrators.md](administrators.md#inviting-an-administrator)). The value must be a canonical
IANA name and is validated at boot (`App\Support\SiteTimezone`), because `date_default_timezone_set`
only warns on a name it cannot use, leaving the previous zone silently in effect.

That makes it a **deployment-time setting, not a runtime one**. Changing it on a live site does not
re-render existing rows into the new zone — it reinterprets them, so every timestamp already stored
silently shifts meaning. Set it before the first write and treat a later change as a data migration.

1. **The application stamps its own timestamps.** No connection timezone is configured, so the
   database clock is UTC on SQLite and the server's zone on MySQL — a row the app did not stamp
   would put a second clock in one column. Write paths pass `now()` explicitly, and the `created_at`
   of the friend, block and join-request tables refuses an unstamped row rather than stamping it
   (the upgrade importer maps each source timestamp explicitly). On MySQL that refusal rests on
   strict mode, which the connection config sets; without it an unstamped row stores a zero date.
   Two columns still default to the database clock: `failed_jobs.failed_at`, which Laravel always
   stamps itself, and the talk read cursor `group_members.talk_read_at`, a backstop described in
   [group-talk.md](group-talk.md), "Unread".
2. **The client formats in the site's zone, not the browser's.** Instants are serialized as
   offset-bearing ISO and the zone travels with them as the `timezone` shared prop, so Modern places
   them on the same clock Classic renders (`resources/js/lib/date.ts`); formatting with the
   browser's zone made the two surfaces disagree by the viewer's offset. eslint keeps
   `Intl.DateTimeFormat`, `Intl.RelativeTimeFormat` and `toLocale*String` out of every other module;
   Modern renders instants through `<Timestamp>` / `<CivilDate>`, which put the machine-readable
   value in `dateTime`. Where the display drops information — a day standing in for an instant — the
   element also carries the exact value as a native `title`. That title is a **mouse-only
   convenience and must stay non-essential**: `title` on a non-interactive element reaches neither
   the keyboard nor assistive technology, so anything a reader needs in order to act belongs in the
   visible text or `dateTime`.
3. **Instants and civil dates are different types.** An event's open date is a `Y-m-d` calendar day
   with no instant attached; reading one as an instant shifts it a day for viewers west of UTC. The
   client has separate formatters and will render a misrouted value verbatim rather than shift it.
4. **Times are stored as `DATETIME`, never `TIMESTAMP`.** MySQL converts a `TIMESTAMP` through the
   connection's `time_zone` on every read and write and refuses a value outside 1970 to 2038-01-19
   UTC; a `DATETIME` keeps the wall-clock value as written. A schema test on the MySQL lane
   (`DateTimeColumnTypeTest`) fails on any `TIMESTAMP` column.

### Upgrading from OpenPNE 3

OpenPNE 3 stores `DATETIME` as its server's wall clock, and the upgrade copies those values through
unchanged. So `APP_TIMEZONE` must already name the zone that OpenPNE 3 ran in **before** the upgrade
runs — otherwise every migrated timestamp is off by the difference.

There is deliberately no migration that shifts existing rows. Once a database holds both migrated
OpenPNE 3 wall-clock values and rows OpenPNE 4 wrote under a different zone, the values alone cannot
say which is which, and a blanket shift would corrupt one of the two sets. Set the zone first; a
database that already mixed them needs a re-import, not a conversion.

## Reverse proxy & HTTPS

The app almost always runs behind a reverse proxy. `TRUSTED_PROXIES` (a proxy IP/CIDR list or `*`,
empty = trust none) makes `$request->ip()` and the HTTPS check read `X-Forwarded-For`/`-Proto`. It
is read as configuration ([`config/trustedproxy.php`](../../config/trustedproxy.php)): from `.env`,
unless the process environment has the variable, even an empty one, and a cached configuration holds
the value it was built with. A non-empty value in the web server's process environment is read on
every request as well ([`bootstrap/app.php`](../../bootstrap/app.php)) and comes before a cached
one. `OPENPNE_FORCE_HTTPS` forces `https://` URL generation and a `Secure` session cookie.

Why this matters, not just hardening:

1. **Rate limits bind to the real client.** The `login` and `register-email` limiters key on
   `$request->ip()`. With no trusted proxy that is the proxy's address, so every client shares one
   bucket and the per-IP limit silently stops working.
2. **Generated links stay HTTPS and on the right host.** `OPENPNE_FORCE_HTTPS` keeps
   password-reset/registration links `https://` even when TLS terminates upstream; `trustHosts()`
   (pinned to `APP_URL`; Laravel enforces it outside `local` and testing) rejects a forged `Host` so
   it cannot poison those links. `X-Forwarded-Host` is intentionally **not** trusted — the validated
   `Host` is authoritative.

The deployment side (nginx `real_ip` / passing `X-Forwarded-*`) is the operator's/hosting layer's
responsibility; this app only consumes the headers once `TRUSTED_PROXIES` says the proxy may set
them.

## Static asset delivery

The JavaScript and CSS under `public/build/assets/` are most of what a first visit downloads, and
how the web server sends them decides how long that visit takes. Two things are expected of it:

- **Compress static text files** (`.js`, `.css`, `.svg`).
- **Mark `public/build/assets/*` as `Cache-Control: public, max-age=31536000, immutable`.** Every
  file there has a content hash in its name, so a new build is a new URL. Only a file that exists
  may carry the header: a 404 for an asset that a deploy has not placed yet must stay uncached.

[`public/.htaccess`](../../public/.htaccess) does both on Apache where `mod_deflate`, `mod_headers`
and `mod_setenvif` are loaded, and nothing where they are not. Any other server (nginx, Caddy) needs
the same two rules in its own configuration.

The scripts and stylesheets the Classic screens load from elsewhere under `public/` keep their paths
and are linked with a `?v=` digest of the file's bytes keyed with the application key
(`versioned_asset()`). A file whose bytes are new has a URL no cache has seen, so a page from a new
release does not run the previous release's script or stylesheet out of one. Images, and the files a
stylesheet names through `url()`, carry no version. Three things follow for a deployment:

- **A cache in front keys on the query string.**
- **These URLs must not be given the long-lived header.** The web server answers any `v` with the
  file it has now, so a URL an earlier release linked may hold a later release's file. A rollback,
  or a release that returns a file to bytes it had before, links that URL again and gets what the
  cache holds for as long as the cache keeps it.
- **A new page is served only once every origin has the new files**: the version is computed from
  the files beside the code that rendered the page.

The shipped rules leave responses from `index.php` alone. Compressing a page that carries a CSRF
token next to reflected input is the BREACH side channel, so whether to compress dynamic responses
is the operator's decision.

## Apache .htaccess files

The release has two, and they use only directives that `AllowOverride FileInfo` permits, so a host
that forbids `Options` or `Require` in `.htaccess` still runs the site. The one at the top of the
tree answers every request with 403, for a document root that is the tree, or holds it, instead of
being `public/`. `public/.htaccess` has rewrite rules of its own, which Apache applies under
`public/` in place of the top file's; it sends a request for an existing directory to `index.php`,
so Apache lists none. Two server settings change that. With `DirectorySlash Off` and `Indexes`,
mod_rewrite skips a request for the directory of either file that lacks the trailing slash, and
Apache lists the names in it; by default it leaves out the entries it refuses, so the top one shows
only `public/`. With `RewriteOptions InheritDown` where the top file is read, `public/` takes its
rule as well and the whole site answers 403. Neither file sets `RewriteOptions` to get round that,
because one set in a `.htaccess` replaces the server's, and the server's own rules would then stop
reaching `public/` unnoticed. A `.htaccess` with rewrite directives anywhere else in the tree would
lift the 403 for its directory, and the release has none. A server that hands `.php` requests to
PHP-FPM by `ProxyPassMatch` does so before reading any `.htaccess`, so there the 403 covers the
other files only.

## Cache reads

Site settings, terms, navigation rows and gadget rows are cached under one key each, and a request
asks for them many times over: every feature-unit check is a settings read. Those services read
through Laravel's memoized store (`Cache::memo()`), so **a key is fetched from the cache store once
per request, queued job or console command** and answered from memory after that
(`CacheReadsPerRequestTest` pins it for page requests). With `CACHE_STORE=database`, the default,
each fetch is a query.

1. **A forget goes through the same memoized store.** `Cache::forget()` would empty the store and
   leave the rest of the request answering from memory. Each service's `clearCache()` forgets
   through it, and so does a migration that rewrites a setting without going through the service.
2. **What another process writes and clears is seen from the next request on.** A request that has
   read a key keeps that answer until it ends, which is the consistency a single page wants. A
   console command keeps it until it exits, however long it runs.

Counters that must be read fresh, the login throttle among them, stay on the plain store.

## Scheduled tasks

A deployment should run Laravel's scheduler — `php artisan schedule:run` from cron (or a systemd
timer). Without it the weekly prune of unreferenced link cards and the image each holds
([`routes/console.php`](../../routes/console.php)) never runs, and those rows accumulate. The daily
prune of expired pending tokens and the sweep of spent OAuth codes, tokens and never-used clients
are registered there too but do not depend on it: the first signed-in request of each site day runs
the same work after its response (`TickHousekeeping`, one cache lock per day). Nor does the daily
home issue: the Modern front page publishes the issue that is due when it is first read after 06:00
([home-issues.md](home-issues.md#publish-on-read)), so the scheduled run only moves publication from
that first visit to the scheduled time. `php artisan schedule:list` shows what is registered.

Every task is due at a minute that is a multiple of five (`ScheduleTimesTest`), so cron every five
minutes, the line `openpne:setup` prints, reaches each one.

Each runs at a fixed time read in the site's own clock (`APP_TIMEZONE`), moved later by
`OPENPNE_SCHEDULE_OFFSET_MINUTES` ([`ScheduleOffset`](../../app/Console/ScheduleOffset.php)), the
same for every task, so a host running many sites on one machine can give each site its own. The
home issue's day still turns over at 06:00; only the run moves, and a run at any time before the
next 06:00 publishes the same issue ([home-issues.md](home-issues.md#a-day-runs-0600--0600)). An
invalid value stops the `schedule:*` commands with a message naming the variable, and
`openpne:check` reports it; every other command, the queue worker included, runs as before. In a
zone with daylight saving time, a task the offset lands in the hour the clocks skip runs an hour
late that day, and one in the hour they repeat runs twice.

A host may run the tasks itself rather than through `schedule:run`, each command at a time of its
own choosing: `schedule:list` is the list to run, and none of them depends on running at its
scheduled minute.

## Initial data

`php artisan openpne:install` runs the migrations and then `Database\Seeders\InstallSeeder`, which
writes the rows a new site starts with. The seeder runs once: when `navigations`, `gadgets` or
`profiles` already has a row it writes nothing, because rows there are an administrator's work (or
an upgrade's) and reseeding would restore what they removed. `banners` does not count — opening the
admin Banner page creates its rows. A deployment runs `openpne:install` and `openpne:admin:invite`,
not the seeders by name. A site being upgraded from OpenPNE 3 is not installed this way: the upgrade
brings those rows from the source and refuses a schema that already holds them
([upgrade.md](upgrade.md#source-preflight)).

## Row ids

A deleted row's id is never handed to a new row: whatever still names that id (a file's owner, a URL
in a body) would attach to the stranger. Both engines keep a high-water mark per table, SQLite's
`sqlite_sequence` (tables are `AUTOINCREMENT`) and MySQL's `AUTO_INCREMENT`, and two places keep it
where the engine would not:

- `openpne:copy-database` carries each table's mark to the target
  ([changing-database-engine.md](../changing-database-engine.md#copying-the-database)).
- On SQLite, Laravel rebuilds a table to apply `change()`, an added or dropped foreign key, a
  primary key change, or (before SQLite 3.35) `dropColumn()`, and the rebuild resets the mark to
  the highest id left. `App\Database\SQLiteConnection` restores it after each schema Blueprint,
  failed ones included, so an insert later in the same migration does not reuse an id. Only a
  rebuild inside one Blueprint is covered: a migration that rebuilds a table across several
  (creating a copy, copying the rows, dropping the original, renaming the copy) or in raw SQL
  restores the mark itself. The rebuild also drops the table's triggers and nothing puts them back,
  so a migration that may rebuild a table holding triggers drops them if they exist and creates them
  again: a `dropColumn()` rebuilds below SQLite 3.35 and keeps them from 3.35. Doing that in one
  transaction with the rebuild means turning foreign keys off before the transaction opens: SQLite
  ignores the pragma inside one, and the rebuild's `DROP TABLE` would cascade.

Nothing restores a mark lowered another way: `TRUNCATE`, an `ALTER TABLE … AUTO_INCREMENT` that
lowers it, a dump restored without it, an upgrade from OpenPNE 3 (it carries rows, not marks), a
rebuild run before this existed, or a row another process inserts between a rebuild and the
restore, which is one reason an update runs in maintenance mode ([updating.md](../updating.md)).

## Release marker

A deployment may place a `RELEASE` file at the app root, `key=value` lines; a release archive
([updating.md](../updating.md), "From a release archive") carries one with `version` and `sha`. The
app reads only `sha` (`App\Support\ReleaseMarker`): the upgrade stores it as the build that started
the run, and its run report, `openpne:upgrade-status` and `openpne:verify-upgrade` report it, so a
fleet operator can tell which build migrated a site. No file, or no `sha` line, reports `null`;
nothing else in the app depends on it.

## Failure replies

A reply that is not an Inertia page — the maintenance page, an uncaught 500, an expired session's
419 — would otherwise appear in Inertia's raw overlay, which is not gated by environment. The Modern
app cancels that overlay and shows its own dialog instead, in development too
(`resources/js/lib/http-exception.ts`; the trace is in the log). A full navigation that meets a 5xx
gets `errors/plain.blade.php` in every realm, the admin panel included: it reads no settings and
carries no `%term%` placeholder, because the database is what tends to be broken when one is shown.
403, 404 and 419 on a full Classic navigation keep their OpenPNE 3 rendering
([classic-compatibility.md](classic-compatibility.md)).

## Queue

Notifications, mail, web push, the link-card fetch and the drawing of a posted picture's
variants ([images.md](images.md), "Drawn when posted") are queued, on the `database`
connection by default, which needs a worker (`php artisan queue:work`; job timeouts
need `ext-pcntl`, and a worker is restarted by `queue:restart` after a deploy). A
host that cannot keep one running sets `QUEUE_CONNECTION=deferred`: each job then
runs in the same process **after the response has been sent**, so a post answers
once its rows are written and pays for its notifications, its push sends and its
link-card fetch afterwards, out of the member's wait (a posted picture's variants are
not drawn there at all). Each deferred job runs on its
own and a failure is logged, not retried and not kept in `failed_jobs`; the jobs of a
request that failed (a 4xx or 5xx, even after its writes committed) are dropped
with it, and a job queued by a console command runs only when the command exits
with 0. The client sees the end of the response only because a response with a
string body declares its `Content-Length` (`DeclareContentLength`; a streamed or file
reply is not covered): under mod_php a response without one is held open until the
script ends. A proxy that strips the header, or a compressing module that recomputes
it, puts that wait back. A web request that runs an artisan command in-process drops
the jobs queued before it, and `max_execution_time` counts the deferred work with the
request: a timeout there is fatal and takes the remaining jobs with it.

A delayed job runs at once on `deferred` as on `sync`: the grace a talk message
waits before notifying, so that a member reading the room is not notified of what
they have just read ([group-talk.md](group-talk.md)), is waited only by a worker.
`sync` itself — every job inside the request, a failing job failing the request —
is kept for tests. A host with cron but no worker keeps the grace by running
`php artisan queue:work --stop-when-empty` from cron instead.

## Site check

`php artisan openpne:check` names what a site lacks, a line each with the fix, and exits 1 when
anything does; a warning or a line it could not check does not count. It has three parts. What can
be known before installing runs without `.env` (`--only=before`, which the release archive's check
runs). The installed site reads `.env`, the database and the files beside the release. The web part
([`WebCheck`](../../app/SiteCheck/WebCheck.php)) fetches the site from `APP_URL`, through
[`SiteFetcher`](../../app/SiteCheck/SiteFetcher.php), the outbound seam's second exception
([outbound-http.md](outbound-http.md)): no redirect is followed, and only a bounded prefix of a
response is read.

The web part writes files into the site's own directories for the length of the check, named
`openpne-check-` and a random suffix, and removes them in a `finally` and on SIGINT, SIGTERM or
SIGHUP where pcntl's signal functions can be called:

- a text file of one name, each holding its own token, in `public/`, in the release's top directory
  and in `storage/` when that is the release's own. Fetched at `APP_URL/<name>`, the right document
  root answers with the `public/` file's token; any other token is a file of the release being
  served. With `--parent-url`, the address that shows the directory holding the release, a file in
  that directory proves the address, and the release's and `openpne-data/`'s files must not answer
  through it.
- a PHP file in `public/` that does not boot the app, so that it answers when `.env` cannot be read,
  and that parses on old PHP, since naming an old web PHP is what it is for. It answers only a
  request carrying its token, with the web PHP's version, extensions and settings, the proxy headers
  present and the peer address, and writes an empty file into `storage/framework/` whose owner the
  command compares with its own: a web PHP running as another user, or unable to write there, fails.
  Proxy headers with `TRUSTED_PROXIES` empty, or a peer outside a set `TRUSTED_PROXIES`, are
  warnings; nothing seen becomes configuration, and the request is the server's own, whose path can
  differ from a member's.

One web check runs at a time (a lock in `storage/framework/`, not waited for). Under that lock the
files of a killed run, or the owner file of a probe that outlived its fetch's timeout, are removed
only once older than `WebCheck::LEFTOVER_SECONDS`: the web PHP's probe can outlive the check that
started it.

Where `openpne-data/` exists beside the release
([`SiteLayout`](../../app/SiteCheck/SiteLayout.php)), the check takes it for a directory that must
stay unserved even where a host serves the release's parent, and requires in it an `.htaccess` that
is the release's top one byte for byte, mode 0700, and for MySQL the option file its dump reads,
`mysql-backup.cnf`, at 0600, with a schema-only dump through it that still succeeds.

## Site setup

`php artisan openpne:setup` is the questions-and-answers way in for a shared host: it writes a new
site's `.env`, then runs `openpne:install` and, once `openpne:check`'s web part passes, asks for an
address and runs `openpne:admin:invite` with it unchanged. It runs only on a terminal. Run again, it
goes on from the first step not yet done. A database **holds a site** when `members`, or
`admin_users` while that table remains, has a row; the link is asked for only where none does.
`openpne:install` runs every time, being a no-op on an installed site, except where the database
holds a site and a migration has not run, which is a new version unpacked over a live site and stops
the command.

1. **One run at a time for a site** ([`SetupLock`](../../app/Setup/SetupLock.php)), taken before
   anything is read, and handed by the run that wrote `.env` to the run it starts. Once it is held,
   what a killed run left beside `.env` and in `openpne-data/` is removed.
2. **`.env` is written only where none exists**, from `.env.example` with the answers and a new
   `APP_KEY`, through a 0600 file beside it that is renamed into place once `Dotenv::parse` reads
   every answer back. An answer `Env` or Dotenv would read otherwise is refused before it is written
   ([`EnvValue`](../../app/Setup/EnvValue.php)), and so is an `APP_URL` other than `https://` and a
   host with nothing after it, as the Modern pages link from the root of the host. The later writes
   are `APP_KEY` and `TRUSTED_PROXIES`, each only while `.env` holds it empty, the first never over
   a database that holds a site and the second typed by the operator, never taken from what the web
   check saw; every other key must read back unchanged. A database that holds a site already, a
   `database-<n>.sqlite` in `openpne-data/` included, is not given a new `.env`.
3. **The process that wrote `.env` does not go on with it**: it runs the command again through
   `proc_open`, its environment stripped of the keys `.env` holds, and where `proc_open` is disabled
   asks to be run again. Where the environment gives `APP_KEY`, `DB_URL` or a `DB_` connection key
   otherwise than `.env`, which the web reads alone, it stops before the database is touched.
4. **`openpne-data/`** is made beside the release, and on every run set to 0700 and given the
   release's top `.htaccess` as the code holds it, before anything goes in, whether or not the top
   one is still in the release; the SQLite database, the MySQL option file (`mysql-backup.cnf`,
   0600) and the backups go there. The backup line it prints writes `backup.sqlite` through
   `openpne:backup-sqlite` ([SQLite backup](#sqlite-backup)) or `backup.sql` beside a `.new` copy
   moved over the last, and refuses a path holding a character a shell or cron reads as its own. The
   MySQL line runs in a subshell under umask 077, so `backup.sql` is 0600 as `backup.sqlite` is
   while the shell keeps its umask. The same copy is written once into a 0600 file there, judged by
   a table read back from it, and removed; for MySQL only where `proc_open` allows. The SQLite line
   and the cron line name PHP by `PHP_BINARY`, except where that path holds the patch release, which
   a host's update can take away: there by the `php<major>.<minor>` or `php` on PATH that is the
   same file ([`PhpCommand`](../../app/SiteCheck/PhpCommand.php)). A `mysqldump` that is MariaDB's
   is named by the `mariadb-dump` on PATH that is the same file, as MariaDB's tool called
   `mysqldump` warns at every run ([`BackupTools`](../../app/SiteCheck/BackupTools.php)).
   `openpne:check` names both the same way.
5. **A failed `openpne:install` ends the run**, a migration killed midway included, as what it made
   is in the way of the next. Only where the database holds no site does it say how to start over:
   in a new, empty database, the one given left as it is. It never says to remove one, as one given
   may hold another application's tables, and empties none itself.
6. **`storage/` and `bootstrap/cache` are closed to other users only after** the web check has shown
   the web's PHP running as this account.
7. **SQLite is offered only where the check passes it**: `pdo_sqlite` at
   `SqliteSupport::LIBRARY_MINIMUM` and the `sqlite3` extension, which takes the backup, both judged
   by [`SqliteSupport`](../../app/SiteCheck/SqliteSupport.php); a version that cannot be read is not
   taken for too old.

## SQLite backup

`php artisan openpne:backup-sqlite <path>` copies the site's SQLite database while the site reads
and writes it, through SQLite's online backup in PHP's `sqlite3` extension
([`SqliteBackup`](../../app/Database/SqliteBackup.php)). Every page is copied in one step, inside
one read transaction: under WAL no writer waits for it, and in a rollback journal a commit waits for
the copy to end, failing where that passes the site connection's busy timeout (PDO's 60-second
default for SQLite). The command itself waits up to `SqliteBackup::WAIT_MS` for a lock the site
holds. The installed check fails an SQLite site without the extension or below
`SqliteSupport::LIBRARY_MINIMUM`, and does not try the copy, which takes as long and as much disk as
the database.

1. **Nothing is written where it would reach the database or another run's files**: `<path>`,
   `<path>.new`, `<path>.lock` and the `-journal`, `-wal` and `-shm` beside the first two are
   compared with the database and the files beside it, by name, with links followed, and by device
   and inode, before anything is opened. A `<path>` ending as those files do is refused, and so is a
   `<path>.lock` that is a link or not a file.
2. **One run at a time for a path**: an exclusive lock on `<path>.lock`, not waited for and never
   removed, held until the copy is renamed into place and what was beside it removed. A second run
   fails without touching anything.
3. **The copy is written whole beside the last**: into `<path>.new` (0600) and renamed over `<path>`
   only once the backup finished, the copy's journal mode is `delete` and the file is flushed to
   disk. A run that fails, or a power cut, leaves `<path>` holding the last copy or this one, never
   part of one. That this one is still there after a power cut right after the run needs the
   directory flushed too, which is done where the file system can.
4. **No flush inside the read transaction**: SQLite would flush the copy before it ends the backup's
   read transaction, holding commits up for as long as the disk takes, so the copy is written with
   `synchronous` off and flushed after.
5. **The copy is out of WAL**: the backup takes the database's header, WAL mark included, and a
   `-wal` file found beside a copy is read into it.
6. **A last copy with a `-journal`, `-wal` or `-shm` beside it is not replaced**: something has it
   open, or stopped while writing to it.

## Database server

`openpne:setup`, `openpne:check`, `openpne:install` and `openpne:copy-database` read the server
behind a MySQL or MariaDB connection from its `VERSION()`, through
[`DatabaseServerProbe`](../../app/Database/DatabaseServerProbe.php), and
[`DatabaseServer`](../../app/Database/DatabaseServer.php) decides which servers they take
(`supported()`, MariaDB from `MARIADB_MINIMUM`) and which driver each takes (`driver()`: `mariadb`
for MariaDB, `mysql` for MySQL). A server without `utf8mb4_0900_bin`, MariaDB 10 among them, refuses
the `mysql` connection's session with error 1273, so on that error the probe asks again through a
session that names no collation.

Setup and check refuse a server below the floor or a driver other than the server's; install does
too before it migrates, and also refuses a `DB_URL` whose scheme sets a driver other than the
server's, which overrides `DB_CONNECTION`'s and which setup and check do not weigh. Install reads
the server through a session that names no database, as `migrate` creates a database that is
missing; where it cannot read the server, it leaves the failure to `migrate` to report.
Copy-database refuses the `mariadb` driver and a MariaDB server on either side before writing
anything.

Elsewhere in these internals, MySQL also means MariaDB 10.11 or later unless a passage says
otherwise.

### Table definition cache

A MySQL server that holds many sites' databases needs `table_definition_cache` larger than
`table_open_cache`, with room to spare; MySQL's defaults (`table_open_cache` 4000,
`table_definition_cache` at most 2000) do not. Otherwise, once the open tables hold more table
definitions than `table_definition_cache` allows (`Open_table_definitions` above it), a server-side
prepared `DELETE` on a table whose children are `ON DELETE CASCADE` or `SET NULL` fails with error
1615 (`Prepared statement needs to be re-prepared`) whenever no open table holds a child's
definition: leaving the site, or deleting a post or an image, answers with a server error. An
`UPDATE` on a parent of an `ON UPDATE CASCADE` child fails the same way. Retrying does not help;
`FLUSH TABLES` clears it only until the tables fill the cache again. This was measured on MySQL 8.0
and 8.4; MariaDB 11.4 did not fail.

A migration sends such a `DELETE` or `UPDATE` only after `exists()` finds a row for it, so a new
site's empty database never receives one.

## Bound parameters

SQLite before 3.32 takes at most 999 bound parameters in one statement by default, and the limit
cannot be raised at run time. An id list that grows with the site's data (a member's friends, the
replies to a post, a fan-out chunk) goes into SQL through `whereIntegerInRaw()` /
`whereIntegerNotInRaw()`, which write the integers into the statement and bind none. A list that
has to bind, such as uuid keys or the rows of a multi-row insert, is split under the limit.

Two admin paths still bind per row they change, and fail past the limit on such SQLite: attaching
banner images (`sync()` in `BannerSettings`, a multi-row insert), and Filament's table reorder on
every reorderable admin table (one key per row).
