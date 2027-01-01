# Runtime

Some deployments keep an application's secrets and writable runtime state outside its code checkout
— for example when the checkout is a read-only, immutable release. Two process environment
variables, read with `getenv()` before the app boots
([`bootstrap/app.php`](../../bootstrap/app.php)), let a deployer relocate them: `OPENPNE_ENV_PATH`,
the directory the `.env` file is loaded from (`useEnvironmentPath()`), and `LARAVEL_STORAGE_PATH`,
the `storage/` directory (`useStoragePath()`). Set them in the process manager, web server, or
container environment. `OPENPNE_ENV_PATH` must not be set inside `.env` — it is resolved before the
`.env` file is loaded and is what tells the framework where that file lives.

Stored bytes are never served from a bare disk URL: every file, thumbnail and the custom stylesheet
streams through the app, so an install never needs `storage:link` and the storage path can live
anywhere `LARAVEL_STORAGE_PATH` points, and the image fast path, which `public/index.php` answers
before the autoloader, finds its files under the same `LARAVEL_STORAGE_PATH`.

**A `storage/` that outlives a release keeps the views that release compiled**, in `framework/views`. The name of
most of them comes from the path of their source, so a release at another path makes its own. That of a
dynamic component comes from its content alone, and the next release then runs what the last one compiled: where
that names a class of a package that is gone, the page answers 500. So the update empties the directory with
`view:clear` and reloads PHP-FPM, since OPcache goes on running the old file until it looks at its time again
(`opcache.revalidate_freq`). Or `VIEW_COMPILED_PATH` names another directory for each release, within the site's own
storage, in the environment of the web server and of `artisan` alike. The views then need no reload, and the old
directory is removed with the old release.

## Migrations and maintenance mode

A migration that drops a column the old code still writes, or adds a NOT NULL column the new code
needs, runs with the site in maintenance mode (`php artisan down`): neither version of the code can
run against the other's table ([group-boards.md](group-boards.md#the-board-key-is-bumped_at) is
one).

A migration can be run again after it was cut off at any point, by a shared host's time limit for one: until it is
through, every request answers 503. MySQL and MariaDB commit each statement by itself, and finish a long
`ALTER TABLE` after the client is gone, so a run started again at once can fail until that is over. So
each step looks first whether it is done: `Schema::hasColumn()` before a column, `Schema::hasIndex()` before an
index, each in a `Schema::table()` of its own, and `Schema::dropIfExists()` before a new table.
`InterruptedMigrationTest` cuts each migration that is not released yet after each of its statements, the last
included, and runs it again. What a migration does to rows needs a test of its own.

On SQLite a Blueprint outside a transaction is one transaction (`App\Database\SQLiteSchemaBuilder`), so a
rebuild that is cut off leaves the table as it was.

### Updating an open site

`docs/updating.md` takes the site down for every update, and [updating-without-a-stop.md](../updating-without-a-stop.md) does not. `php artisan
openpne:migrate-before-switch`, run from the new release's directory while the last release still serves the site, is
the first half of the second way:

1. `openpne:migrate-before-switch` runs every migration without a mark: most add a table, a column or an index.
   `--check` only says whether the update can be made this way. Where the SQLite database is inside the site's
   directory, the new release's has none, so `DB_DATABASE` names the live file for the command.
2. The new release takes the old one's place, and the last requests and queue workers of the old one end.
3. `migrate --force` runs the rest.

A site that runs only `migrate` gets every migration at once, in the order of their names. Two marks on the
migration's class say what cannot run in step 1:

- `App\Database\RunsAfterTheSwitch`: for step 3. The new release has to run while it is still to come.
  - It takes away what the last release uses. A migration that moves values and then drops their column becomes two:
    one that adds and copies, and a marked one that copies again what the old code wrote meanwhile, then drops. What
    the old code took back in between cannot be told from what the new code chose. Where that matters, use the
    other mark.
  - It has the code do stored work again, as one that clears `link_card_synced_at` does
    ([link-cards.md](link-cards.md)). Before the switch the old code would do that work its own way and record it as done.
- `App\Database\NeedsTheSiteDown`: neither release can run across it, as with the move to UTC. The command then
  names it and changes nothing.

A missing mark of the first kind shows in the last release's own tests, run with the new migrations but the marked ones,
and a new release that cannot wait for step 3 shows in its own, run without the marked ones. The second kind shows in no
test. A site that skips releases runs the unmarked migrations of all of them first, so a marked one can come after a
later one without a mark: `MigrationOrderTest` holds that both orders end in the same schema.

## While nothing can be written

A page view needs no write: what it writes is only beside the page. So the site goes on being read when its database takes
no write, whether declared or found out ([`ReadOnlySite`](../../app/Support/ReadOnlySite.php)).

- **Declared**: `php artisan openpne:read-only on` leaves a file in `storage/framework`, and `off` removes it. Every
  request but a page view answers 503 with the header `X-OpenPNE-Read-Only`, before anything reads the database; the
  pages show a notice. New connections are made read-only in the database itself (`query_only`, or
  `SET SESSION TRANSACTION READ ONLY`), so a write that was forgotten is refused and cannot slip into a copy already
  taken. The scheduler, the queue worker and housekeeping wait. Commands still write.
  Where a site has added persistent MySQL connections, reload PHP after `off`: they stay read-only.
- **Found out**: a full disk, a file or a server made read-only. The write's own error is what tells
  (`ReadOnlySite::caused()` has the codes), and it is logged as critical. A lock that was waited for in vain is not one
  of them.

1. **A write that a page can do without goes through `ReadOnlySite::skip()`**: the session row, a cache entry, a read
   mark, the start of a link card. A new one on a `GET` does too, or that page answers 503.
2. **`skip()` skips on a page view only.** The limits on guesses are counted in the cache, and one that cannot be
   counted must refuse. So nobody can sign in meanwhile. A limit on
   opening pages, as on search, is not counted while the database refuses.
3. **SQLite in WAL cannot even be read where the `-shm` file cannot be made.** With no `-wal` or `-journal` file
   left, or an empty one, [`SQLiteConnector`](../../app/Database/SQLiteConnector.php) opens the database as a file that does not change.
4. Pages on a full disk need their views compiled before (`php artisan optimize`).

[updating.md](../updating.md#keeping-the-site-open-for-reading) uses the declared state for an update.

## OAuth signing keys

An AI client that signs in rather than pasting a token ([mcp.md](mcp.md), "Signing in from a
client") needs the site to hold an RSA pair. `openpne:install`, and `openpne:setup` through it, makes one where there is none,
and goes on without where it cannot; `openpne:check` warns of a site without. `php artisan passport:keys` writes
`storage/oauth-private.key` and `storage/oauth-public.key` (so `LARAVEL_STORAGE_PATH` relocates
them with the rest); `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY` carry the same pair in the
environment instead. The command is OpenPNE's own (`App\Console\Commands\PassportKeysCommand`): Passport's
uses phpseclib for this alone, so `composer.json` leaves phpseclib out and OpenSSL makes the pair, with
`resources/data/openssl.cnf` because the host's own may be missing or broken. Whether the OAuth routes exist (`PassportKeys::present()`) is decided when the
routes load, so a cached route table is rebuilt after the keys change. Replacing the pair ends every
access token at once; clients recover by refreshing.

## Site timezone

`APP_TIMEZONE` is the site's single clock: every time is shown and typed in it, on both surfaces, and it
decides whose midnight "today" ends at. There is no per-member timezone. The value must be a canonical
IANA name and is validated at boot (`App\Support\SiteTimezone`), because `date_default_timezone_set`
only warns on a name it cannot use, leaving the previous zone silently in effect.

**The database holds instants in UTC.** A wall clock is no place to keep one: at the end of daylight
saving an hour comes twice, and the zone would have to be known to read a row at all. PHP's default zone
stays the site's, so the code reads and prints site time with plain Carbon, and the turn to UTC and back
happens at the two edges:

- **To the database**: the connection turns every `DateTimeInterface` bound to a query into UTC
  (`App\Database\BindsTimesInUtc`), and so does a model's `fromDateTime()`. Bind the object, never a string
  formatted from it.
- **From it**: a model's date attributes come out on the site's clock (`App\Models\Concerns\StoresTimesInUtc`,
  which every model uses, the packages' ones through `App\Models\Vendor`). A query that reads the column
  without a model gets a string, which `App\Database\StoredTime::parse()` reads. `php artisan queue:failed`
  is Laravel's own and prints that string: its times are UTC.
- **In SQL**, a day or a month of an instant is the site's only after `App\Database\ZoneShift` has moved it
  (`MemberDiaryMonthlyCounts`). It writes the offsets into the statement, since a MySQL server need not
  have its timezone tables loaded.

Not instants, and so kept as written: birthdays, an event's day, start time and deadline, an issue's day
(`App\Casts\CivilDate`). An event at 19:00 stays at 19:00 if the site's timezone is changed, while a post shows
the moment it was written on the new clock. A poll's deadline is an instant: it has to pass at one moment.
`App\Database\InstantColumns` lists the columns that hold an instant, and a test asks that each `DATETIME` is
in it or named as something else.

**A site that came from before the move waits for it.** One migration moves every stored instant from the
site's clock to UTC (`App\Database\TimesToUtc`), with the site in maintenance mode. Files of this version
over a database that has not been migrated yet would write UTC beside the old times, and the migration
would then move those rows too, a second time. So every request answers 503 until that migration is
recorded (`App\Http\Middleware\WaitForTimesInUtc`), whether or not the operator took the site down: `/up`
too, which maintenance mode alone leaves open. It costs one small query a request. A command run from the
console in that state is not held, so run none but `migrate` there.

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
3. **Instants and civil dates are different types on the client too.** An event's open date is a `Y-m-d` calendar day
   with no instant attached; reading one as an instant shifts it a day for viewers west of UTC. The
   client has separate formatters and will render a misrouted value verbatim rather than shift it.
4. **Times are stored as `DATETIME`, never `TIMESTAMP`.** MySQL converts a `TIMESTAMP` through the
   connection's `time_zone` on every read and write and refuses a value outside 1970 to 2038-01-19
   UTC; a `DATETIME` keeps the value as written. A schema test on the MySQL lane
   (`DateTimeColumnTypeTest`) fails on any `TIMESTAMP` column.
   A Unix time goes into a 64-bit column for the same reason: the session store swallows a refused insert, so a
   narrower `sessions.last_activity` would leave everybody unable to sign in, without an error (`TimesPast2038Test`).

### The move to UTC

Up to 4.0.0-alpha.5 the database held the site's wall clock. One migration
(`2026_12_27_000001_store_times_in_utc`) moved it, and its parts are kept for sites that come from there:

- **It can be cut off and run again.** `App\Database\StoredTimeConversion` moves 20,000 rows to a transaction
  and writes how far each column got into `stored_time_conversions` in the same one, so nothing moves twice.
  The site is in maintenance mode meanwhile, and stays there after a run that was cut off.
- **The zone the times are read in** is `APP_TIMEZONE`, or `OPENPNE_STORED_TIMEZONE` where the two differ.
  It is written down when the move begins, and one begun goes on in that zone whatever `.env` says by then. A
  database whose newest time lies ahead of now is refused before anything changes. Times that read as too
  old cannot be told from a quiet site, so `openpne:stored-times` shows the newest one beforehand.
- **The migrations before it** wrote the site's clock, and still have to on a site that runs them now:
  `StoredTime` reads and writes the old way during `migrate` until this one has run.
- **An hour that came twice** is read as its first pass, since nothing says which it was: those rows can be an
  hour off in a zone with daylight saving. One that the clocks skipped is read as PHP reads it.
- **`file_bin` is not moved.** Nothing reads its times, and rewriting its rows would write every uploaded
  file into the binary log.
- **Back**: `migrate:rollback` moves every column that was moved back to the zone it was read in, and says so
  when that is not `APP_TIMEZONE` any more. A move and a way back that were cut off have to be finished before
  the other begins; `openpne:stored-times` names the command.

A table that a later release adds holds UTC from the start. It is added to `InstantColumns` with its columns,
and nothing is taken out of there: a site that updates across the move needs the whole list.

### Upgrading from OpenPNE 3

OpenPNE 3 stores `DATETIME` as its server's wall clock. The upgrade reads those values in `APP_TIMEZONE` and
stores them in UTC, so `APP_TIMEZONE` must already name the zone that
OpenPNE 3 ran in **before** the upgrade runs: otherwise every migrated timestamp is off by the difference. A
wrong one is corrected by running the upgrade again from the source, not by changing the value.

## Reverse proxy & HTTPS

The app almost always runs behind a reverse proxy. `TRUSTED_PROXIES` (a proxy IP/CIDR list or `*`,
empty = trust none; `*` trusts whatever connects, but only that one hop, so a chain of proxies must
be listed) makes `$request->ip()` and the HTTPS check read the `X-Forwarded-*` headers
[`bootstrap/app.php`](../../bootstrap/app.php) trusts ([`config/trustedproxy.php`](../../config/trustedproxy.php)).

Why this matters, not just hardening:

1. **Rate limits bind to the real client.** The `login` and `register-email` limiters key on
   `$request->ip()`. With no trusted proxy that is the proxy's address, so every client shares one
   bucket and the per-IP limit silently stops working.
2. **Generated links stay HTTPS and on the right host.** `OPENPNE_FORCE_HTTPS` keeps
   password-reset/registration links `https://` even when TLS terminates upstream; `trustHosts()`
   (pinned to `APP_URL`; Laravel enforces it outside `local` and testing) rejects a forged `Host` so
   it cannot poison those links.

## Static asset delivery

The JavaScript and CSS under `public/build/assets/` are most of what a first visit downloads, and
how the web server sends them decides how long that visit takes. Three things are expected of it:

- **Compress static text files** (`.js`, `.css`, `.svg`).
- **Send `X-Content-Type-Options: nosniff`**, as the application does on its own answers.
- **Mark `public/build/assets/*` as `Cache-Control: public, max-age=31536000, immutable`.** Every
  file there has a content hash in its name, so a new build is a new URL. Only a file that exists
  may carry the header: a 404 for an asset that a deploy has not placed yet must stay uncached.

[`public/.htaccess`](../../public/.htaccess) does them on Apache where `mod_deflate`, `mod_headers`
and `mod_setenvif` are loaded, and nothing where they are not. Any other server (nginx, Caddy) needs
the same three rules in its own configuration.

A build also puts a brotli copy beside each script and stylesheet there
([`brotliCopies()`](../../resources/js/build/brotli-copies.ts)), `app-….js.br` beside `app-….js`, about 14%
smaller than what gzip makes of it at level 6. The `.htaccess` answers with the copy where the browser takes brotli,
which browsers do over HTTPS alone, and `mod_rewrite`, `mod_mime` and `mod_headers` are loaded. LiteSpeed reads the same file and is left
out by its name, as it may pass over the rule that labels the copy, and the scripts would then not run. nginx sends the copies
with `brotli_static on;`, from a module of its own ([installing.md](../installing.md)). A server that knows nothing of
them goes on with the plain files.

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

The Classic custom CSS (`/cache/css/customizing.css`) is answered by the application and carries a `v`
as well, a digest of the CSS as served, so an administrator's edit reaches members on their next page
even where a cache in front or the browser keeps the old one. `classic_custom_css_url()` reads the
digest from the settings cache. Saving the CSS, `OPENPNE_OPERATOR_RAW_HTML` and `APP_URL` change it at
once; a release that changes how the CSS is filtered does within the hour that cache lives.

The shipped rules leave responses from `index.php` alone. Compressing a page that carries a CSRF
token, or anything else private, next to reflected input is the BREACH side channel, so whether to
compress dynamic responses is the operator's decision. Two things to know when making it:

- **Compress only what the site's own pages or the member asked for**: a request whose `Sec-Fetch-Site`
  is `same-origin` or `none`. The side channel needs another site to make the browser send the request,
  and such a request says `cross-site` or `same-site`. Leave one without the header uncompressed too.
- **A CDN or proxy in front may compress what the server did not.** `no-transform` in `Cache-Control`
  asks it not to; add it to the answers left uncompressed, keeping the directives the application sent.
  Not every proxy heeds it, so look at the `Content-Encoding` a browser receives.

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

Site settings, terms, navigation rows, gadget rows and mail templates are cached under one key each, and a request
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
3. **An entry is checked against the rows once it is written**
   ([`StoredRows`](../../app/Support/StoredRows.php)). A save that commits and clears between a request's read and its
   write would otherwise leave the old rows in the cache for an hour. A save always clears after its commit,
   whatever it also cleared inside the transaction. Inside a MySQL transaction the second read sees what the first saw, so there the gap
   stays.

Counters that must be read fresh, the login throttle among them, stay on the plain store.

## Cached settings and routes

`php artisan optimize` writes the settings, the routes and the event listeners each into one file under
`bootstrap/cache`, which saves about 10 ms of CPU a request, a quarter of the smallest. The framework then reads neither
`.env` nor the source of the three, so an edit would have no effect until someone thought of the cache.
[`BootCaches`](../../app/Support/BootCaches.php) removes the files instead, at the first request or command that finds
the content of `.env`, the time or size of a file in `config/`, `routes/`, `bootstrap/`, `app/Providers/` or
`app/Listeners/`, the list of admin screens in `AdminApp`, the packages, the OAuth keys, the release or the site's path changed since. The site then runs without them, a little
slower, until `optimize` is run again.

- What to compare with is in `openpne-stamp` beside the settings, in `bootstrap/cache` unless moved, written by `optimize`, `config:cache`, `route:cache` and
  `event:cache`. Caches without one are left alone, as they are where there is no `.env` to read.
- One that does not end as PHP, cut short by a full disk or a copy that broke off, goes with the other two whatever the stamp says, ten seconds
  after it was written, and so does a list of packages or providers: each would stop every page and every command.
- **Several sites that share one checkout** need files of their own: give every site its own `APP_CONFIG_CACHE`,
  `APP_ROUTES_CACHE` and `APP_EVENTS_CACHE` in the environment of the process, for the web server and for `artisan` alike. In
  `.env` they come too late to be watched. The stamp is written beside the settings and covers the three, so a change to one
  site drops that site's files and no other's.
- **OPcache is one memory for every pool under one PHP-FPM master**, and it keeps a settings file, `APP_KEY` and the
  database password in it, like any other. It answers from there without asking who may read the file, so the file's mode
  and `open_basedir` do not keep one site's settings from another's PHP. Where sites must not reach each other, keep no
  settings file, or name the files in `opcache.blacklist_filename`, which costs reading them at each request.
  `opcache.validate_permission=1` alone leaves the values in the shared memory.
- **Such sites may read one file of routes and one of listeners** instead, which hold no secret, give most of what
  `optimize` saves and spare OPcache about 1 MB a site, where these come with a release that is replaced whole. Nothing
  then watches them: make them with the release, by `route:cache` and `event:cache` under the same `APP_ENV`, in a folder no
  site's account can write to. Point `APP_CONFIG_CACHE` outside the release for those two commands, so that no stamp stays
  where the sites look for theirs. A site with OAuth keys has more routes and needs a file made with keys. No site then
  runs `optimize`, which would try to write all three.
- **Compiled views stay in each site's own storage**, where they are by default. In a folder that several sites write to, the
  PHP of one could put code into the pages of all. A folder made by `view:cache` and closed to writing is not enough
  either: Classic's gadgets, among others, compile views of their own when first shown, and the page answers 500.
- A setting that comes from the environment of the web server and not from `.env` is not noticed, and a command line with
  another environment caches its own.
- Where PHP runs as an account that cannot write to `bootstrap/cache`, or OPcache never looks at the files again
  (`opcache.validate_timestamps=0`), `optimize` and a reload of PHP-FPM are still for whoever changes the site.

## Scheduled tasks

A deployment should run Laravel's scheduler — `php artisan schedule:run` from cron (or a systemd
timer). Without it the weekly prune of unreferenced link cards and the image each holds
([`routes/console.php`](../../routes/console.php)) never runs, and those rows accumulate. The daily
prune of expired pending tokens and password reset links, the sweep of spent OAuth codes, tokens and never-used clients, and
the removal of [old notifications](notifications.md#how-long-a-row-is-kept) are registered there too
but do not depend on it: the first signed-in request of each site day runs the same work after its
response (`TickHousekeeping`, one cache lock per day), and the first of each hour removes old
notifications for at most five seconds, until it has reached the end of the table that day. Nor does
the daily home issue ([home-issues.md](home-issues.md#publish-on-read)).

Two sweeps have no scheduled task and run on that first request of the day alone, with cron or without. One takes what is left of an
identity provider that is asked no more (`AccountWatch::forgetUnasked()`). The other takes the rows
of the database cache store, where it is the site's default store, that expired more than a day ago ([`PruneExpiredCache`](../../app/Support/PruneExpiredCache.php)).
The store itself drops one only when its key is asked for again, which never happens to a rate limit counted
for an address that does not return.

Every task is due at a minute that is a multiple of five (`ScheduleTimesTest`), so cron every five
minutes, the line `openpne:setup` prints, reaches each one.

Each runs at a fixed time read in the site's own clock (`APP_TIMEZONE`), moved later by
`OPENPNE_SCHEDULE_OFFSET_MINUTES` ([`ScheduleOffset`](../../app/Console/ScheduleOffset.php)), the
same for every task, so a host running many sites on one machine can give each site its own. In a
zone with daylight saving time, a task the offset lands in the hour the clocks skip runs an hour
late that day, and one in the hour they repeat runs twice.

A host may run the tasks itself rather than through `schedule:run`, each command at a time of its
own choosing: `php artisan schedule:list` is the list to run, and none of them depends on running
at its scheduled minute.

## Initial data

`php artisan openpne:install` runs the migrations and then `Database\Seeders\InstallSeeder`, which
writes the rows a new site starts with. `banners` is not one of `InstallSeeder::GUARD_TABLES`:
opening the admin Banner page creates its rows.

## Row ids

A deleted row's id is never handed to a new row: whatever still names that id (a file's owner, a URL
in a body) would attach to the stranger. Both engines keep a high-water mark per table, SQLite's
`sqlite_sequence` (tables are `AUTOINCREMENT`) and MySQL's `AUTO_INCREMENT`, and two places keep it
where the engine would not:

- `openpne:copy-database` carries each table's mark to the target
  ([changing-database-engine.md](../changing-database-engine.md#copying-the-database)).
- On SQLite, Laravel rebuilds a table to apply `change()`, an added or dropped foreign key, a
  primary key change, or (before SQLite 3.35) `dropColumn()`, and the rebuild resets the mark to
  the highest id left. `App\Database\SQLiteSchemaBuilder` restores it after each schema Blueprint, so an insert later in the same migration does not reuse an id. Only a
  rebuild inside one Blueprint is covered: a migration that rebuilds a table across several
  (creating a copy, copying the rows, dropping the original, renaming the copy) or in raw SQL
  restores the mark itself.

Nothing restores a mark lowered another way: `TRUNCATE`, an `ALTER TABLE … AUTO_INCREMENT` that
lowers it, a dump restored without it, an upgrade from OpenPNE 3 (it carries rows, not marks), a
rebuild run before this existed, or a row another process inserts between a rebuild and the
restore, which is one reason an update runs in maintenance mode ([updating.md](../updating.md)).

## Triggers

On SQLite some rules that MySQL holds as a `CHECK` are triggers, and the rebuild above drops the
table's triggers. `App\Database\SQLiteSchemaBuilder` puts them back after the Blueprint, as long as the table is there. Before the first statement it refuses two kinds of rebuild:

- **Inside a transaction with foreign keys on**, of a table that another one, or the table itself, refers to. SQLite ignores the
  pragma that turns them off there, so the rebuild's `DROP TABLE` would delete or clear the referring
  rows. Turn them off before the transaction opens.
- **With a rename of the table or a column in the same Blueprint**, of a table with triggers: their text
  has the old name.

The rebuild's own rename runs with `legacy_alter_table` on. Without it SQLite checks every trigger
there, and one on another table that names the rebuilt one stops it with the table gone.

A migration that drops a column a trigger names drops that trigger first and creates it
again as it should be. From SQLite 3.35 a column drop fails while a trigger names the column; below
it, the rebuild would put back a trigger that fails at every write. A migration that rebuilds a table
across several Blueprints or in raw SQL puts the triggers back itself.

## Release marker

A deployment may place a `RELEASE` file at the app root, `key=value` lines; a release archive
([updating.md](../updating.md), "From a release archive") carries one with `version` and `sha`. The
upgrade stores `sha` as the build that started the run (`App\Support\ReleaseMarker`), so a fleet
operator can tell which build migrated a site.

## Failure replies

A reply that is not an Inertia page — the maintenance page, an uncaught 500, an expired session's
419 — would otherwise appear in Inertia's raw overlay, which is not gated by environment. The Modern
app cancels that overlay and shows its own dialog instead, in development too
(`resources/js/lib/http-exception.ts`; the trace is in the log).

## Queue

Notifications, mail, web push and the link-card fetch are queued, on the `database` connection by
default, which needs a worker (`php artisan queue:work`; job timeouts need `ext-pcntl`, and a worker
is restarted by `queue:restart` after a deploy). A host that cannot keep one running sets
`QUEUE_CONNECTION=deferred`: each job then runs in the same process **after the response has been
sent**, out of the member's wait. Each deferred job runs on its own and a failure is logged, not
retried and not kept in `failed_jobs`; the jobs of a request that failed (a 4xx or 5xx, even after
its writes committed) are dropped with it, and a job queued by a console command runs only when the
command exits with 0. Under mod_php the client waits for that work unless the response declares its
length, which `DeclareContentLength` adds to a response with a string body (a streamed or file reply
is not covered); a proxy that strips the header, or a compressing module that recomputes it, puts
that wait back. A web request that
runs an artisan command in-process drops the jobs queued before it, and `max_execution_time` counts
the deferred work with the request: a timeout there is fatal and takes the remaining jobs with it.

**What waits for another server is stored and done by one PHP process at a time**
([`StoredDeliveries`](../../app/Queue/StoredDeliveries.php)): mails and pushes by one, link cards and [calls of AI accounts](ai-calls.md) each by one of their own.
Done by each request itself, it held a process for as long as the other server took. On a host with five of them a mail
server that did not answer stopped the whole site for a minute at the fifth comment, and 2,000 mails at 0.15 s about a
post held one for five minutes. Now a request puts them into the `jobs` table, and the process that gets a lock sends what is
there until nothing is left, while whoever finds the lock taken leaves its own to that one. A mail or push to one member goes first,
then the pushes of broadcasts, then their mails.
A process with several kinds stored sends the mails and pushes to one member first, then the calls of AI accounts, the link cards, and what
broadcasts stored.

A job that announces to an audience ([`Broadcast`](../../app/Queue/Broadcast.php)) runs behind the request's other jobs and
writes the rows of the notification page before it stores anything, in about a second for 2,000 members. A thousand
mails still take as long as they take: they arrive one after the other.

- A delivery that fails is reported and tried again after a minute, three times in all. What a notification does when
  it `failed()` comes after the last.
- `max_execution_time` is renewed for each. Where the host disables `set_time_limit()`, fixes the limit
  (`php_admin_value`), or stops a long process itself, the rest is taken up after a later request
  ([`TickHousekeeping`](../../app/Http/Middleware/TickHousekeeping.php)), within five minutes. The delivery it was at
  goes out again, so that one may arrive twice. A link card left behind goes with the next one.
- **Under Apache's mod_fcgid the member waits for the process.** That server keeps a short answer back until PHP is done, whether
  or not it declares its length, and PHP can end it early only under PHP-FPM or LiteSpeed. By default it gives a process 40 seconds, and
  many hosts fewer: with 30 mails of a second each, a post was made and answered with an error. So a request there goes on sending
  for 15 seconds, and for 3 with what others left. After that it sends at most one more, one to a single member, as a password reset asked for meanwhile.
  The rest goes with the next requests.
- The queues have names of their own, `deferred-1-single`, `deferred-2-push`, `deferred-3-mail` and
  `deferred-link-card`: what an earlier `database` setting left in `default` is not sent months later. A site that moves
  to a worker with deliveries still waiting has it take them with
  `queue:work --queue=default,deferred-ai-call,deferred-1-single,deferred-2-push,deferred-3-mail,deferred-link-card`.

A delayed job runs at once on `deferred`, a notification's too, as on `sync`, so only a worker waits a delay. `sync` itself
— every job inside the request, a failing job failing the request — is kept for tests. A host with
cron but no worker keeps the delays by running `php artisan queue:work --stop-when-empty` from cron
instead.

## Site check

`php artisan openpne:check` names what a site lacks, a line each with the fix, and exits 1 when
anything does; a warning or a line it could not check does not count. `--only=before` needs no
`.env`, and the release archive's build runs it. The web part
([`WebCheck`](../../app/SiteCheck/WebCheck.php)) fetches the site from `APP_URL` through
[`SiteFetcher`](../../app/SiteCheck/SiteFetcher.php) ([outbound-http.md](outbound-http.md)).

A migration recorded in the database that the release does not have fails the check: the database
is a later release's, as after going back without restoring its copy, or an update left the site's
own changes behind. A release therefore keeps every
migration an earlier one shipped (`release-compat.sh migrations` holds it to that); squashing them
means changing the check too.

The lines came out of breaking a site in 57 ways, one at a time, and asking of each whether the check noticed. What it does beyond
reading settings:

- It **writes**: a file in `storage/framework` and beside an SQLite database, as free space tells neither of inodes nor of a quota, and a
  row in `cache` that is rolled back, which finds a database user without rights, a read-only file and a lock another program keeps, waiting five seconds for it
  ([`DatabaseHealth`](../../app/SiteCheck/DatabaseHealth.php)).
- It **signs in to the SMTP server** and names the sender, without a mail. A mailer that is not SMTP is not asked.
- It **fetches the login page** where `/up` answers, as `/up` needs neither `public/build` nor a template, and posts a body larger than one
  picture to the probe file, as a web server's own limit shows nowhere else.
- It reads an SQLite file through (`integrity_check`), up to 1 GB in WAL mode and 100 MB without it, as the site's writes wait meanwhile, and looks for every table of
  [`InstantColumns`](../../app/Database/InstantColumns.php) once no migration is pending.
- It says that the scheduler has stopped only where it once ran: `schedule:run` touches `storage/framework/schedule-ran`
  ([`SchedulerMark`](../../app/Support/SchedulerMark.php)), and a host without cron has no such file.
- Where this account cannot read `.env`, it says that alone: every setting is then a default, and advice drawn from them, such as making a
  new `APP_KEY`, would do harm.

What it cannot tell: a queue worker that still runs on old settings (its failed jobs show instead), pictures' smaller copies that are empty,
and inserted CSS that hides a page.

The admin dashboard lists what is not yet done of the settings an operator can put right
([`FirstSteps`](../../app/Admin/Dashboard/FirstSteps.php)), in the check's own lines:
[`SettingsCheck`](../../app/SiteCheck/SettingsCheck.php) judges both. The dashboard leaves out what
needs a program, a file or the web. While the administrator is the only member it adds the invitation
of the first ones and, ahead of it, a group that everyone joins on registering
([home-issues.md](home-issues.md) on `is_default`), which it creates on the spot: a site that wants
none is no longer asked once a second member is there. It keeps quiet about
the production settings on a `local` copy opened at `localhost`, and about `http://` in `APP_URL`
on a production site whose `OPENPNE_FORCE_HTTPS` is off.

Where `openpne-data/` exists beside the release
([`SiteLayout`](../../app/SiteCheck/SiteLayout.php)), the check takes it for a directory that must
stay unserved even where a host serves the release's parent, and requires it closed to other users
with the release's top `.htaccess` in it.

### Report for an AI

`php artisan openpne:report` prints what someone who helps with the site needs, to be pasted to an AI by an operator who does not
want it to see the members' data: versions, drivers, the settings that differ from the standard, the lines of the check, and the
errors of the last week. *Site administration → Report for an AI* in the admin panel shows the same without what needs a program, a file's mode or the web.
[`SiteReport`](../../app/SiteReport/SiteReport.php) builds it. Everything is left out unless something decided to show it:

- **A line of the check** keeps its words, and each of its values is shown as [`Shown::PLACEHOLDERS`](../../app/SiteReport/Shown.php) says:
  an address and a host name never, a path by its place in the site, the words of a server or library by their error number
  alone. A placeholder without an entry is left out, and `SiteReportTest` fails for it. `openpne:check` itself prints all of these.
- **A setting** shows the value of a switch, a number or a choice, and of a text only that there is one.
- **An error** ([`LoggedErrors`](../../app/SiteReport/LoggedErrors.php)) is its class, its number, and the lines of the site's own code it
  passed. Its message is not read into the report: a failed query quotes what a member wrote. As such a text can also imitate a line of the log, a class is shown
  only if the code has it, looked up without loading it, and a file only if it is there. The log of security events is not opened.
- **A word of `.env`** is shown only if the software knows it: a host or a password can stand on the wrong line.
- **A site that does not start**: Laravel would print the value that is wrong. `artisan` asks [`FailedStart`](../../app/SiteReport/FailedStart.php)
  first, which starts the application itself and answers with the name set by the broken line of `.env`, or the error's class and place.

### Test mail

"Send a test mail" on the mail template settings sends one to the administrator who presses it, through
[`MailTest`](../../app/SiteCheck/MailTest.php). It takes no other address, and is sent in the request
rather than queued, so that the answer is the mail server's; a queue that has stopped is reported beside
it from `SettingsCheck`. The mailers behind a `failover` or `roundrobin` are tried one by one, leaving
out `log` and `array`: a failover ending in the log succeeds whatever happens. A failure is shown with the
server's reply, where every value of the mailer's settings is replaced with its name, since the reply and
the library's message quote the user name, and a server may quote anything it was sent. Each answer is waited
for 20 seconds at most, so a server that hangs twice takes 40; a sendmail command has no limit. The application
log gets the message as it came.

## Site setup

`php artisan openpne:setup` is the questions-and-answers way in for a shared host: it writes a new
site's `.env`, then runs `openpne:install` and, once `openpne:check`'s web part passes, asks how
many people the site is for ([notifications.md](notifications.md#the-per-member-catalog)) and for an
address, and runs `openpne:admin:invite` with the address unchanged. It runs only on a terminal. Run again, it
goes on from the first step not yet done. A database **holds a site** when `members`, or
`admin_users` while that table remains, has a row, or when `sns_settings` holds
`admin_users_rows_dropped_at`, which the migration dropping `admin_users` writes where it deleted
administrators. The size and the link are asked for only where neither table has a row.

Setup refuses a MySQL or MariaDB database with tables in it, unless its `migrations` holds OpenPNE's
first one, as a stopped install leaves: a backup and its restore take the whole database.

1. **A new `.env` is written only where none exists**, and not for a database that holds a site. An
   `APP_URL` other than `https://` and a host with nothing after it is refused, as the Modern pages
   link from the root of the host. A pair of push keys goes in with the answers, or nothing where this
   PHP cannot make one. The later writes are `APP_KEY` and `TRUSTED_PROXIES`, each only
   while `.env` holds it empty, the second as the operator types it, never taken from what the web
   check saw.
2. **The cron line and the SQLite backup line it prints name PHP by `PHP_BINARY`**, except where
   that path holds the patch release, which a host's update can take away
   ([`PhpCommand`](../../app/SiteCheck/PhpCommand.php)). A `mysqldump` that is MariaDB's is named by
   the `mariadb-dump` on PATH that is the same file, as MariaDB's tool called `mysqldump` warns at
   every run ([`BackupTools`](../../app/SiteCheck/BackupTools.php)). `openpne:check` names both the
   same way.

## SQLite backup

`php artisan openpne:backup-sqlite <path>` copies the site's SQLite database while the site reads
and writes it, through SQLite's online backup in PHP's `sqlite3` extension
([`SqliteBackup`](../../app/Database/SqliteBackup.php)). Every page is copied in one step, inside
one read transaction: under WAL no writer waits for it, and in a rollback journal a commit waits for
the copy to end, failing where that passes the site connection's busy timeout.

## Database server

[`DatabaseServerProbe`](../../app/Database/DatabaseServerProbe.php) reads the server behind a MySQL
or MariaDB connection, and [`DatabaseServer`](../../app/Database/DatabaseServer.php) decides which
servers are supported and which driver each takes. A server without `utf8mb4_0900_bin`, MariaDB 10
among them, refuses the `mysql` connection's session with error 1273, so on that error the probe asks
again through a session that names no collation.

Elsewhere in these internals, MySQL also means MariaDB 10.11 or later unless a passage says
otherwise.

### Connection limits

Each request holds one connection from its first query to its end. A server that allows the account fewer than
the site has PHP processes (`max_user_connections`, or `max_connections` for everyone) refuses the rest, so
[`PatientConnector`](../../app/Database/PatientConnector.php) asks again for up to 3 seconds before the request
fails.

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

One admin path still binds per row it changes, and fails past the limit on such SQLite: attaching
banner images (`sync()` in `BannerSettings`, a multi-row insert).
