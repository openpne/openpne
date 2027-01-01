# Developing

`bin/dev-up`, which [the README](../README.md#try-it-on-your-own-machine)
starts a site with, is the development stack. It is one container, `app`, a stage of the image a site runs in
([`docker/image/Dockerfile`](../docker/image/Dockerfile)). On first start it runs `composer install` and `npm ci`, creates `.env`
with `APP_URL` set to its address, generates `APP_KEY` and runs migrations; then the web server, Vite on `:5173` and Mailpit run.
Source is bind-mounted, and the application starts anew for each request, so a change of the code shows at once.

Day-to-day commands run inside the container:

```bash
docker compose exec app php artisan test --parallel
docker compose exec app vendor/bin/pint --test    # drop --test to auto-format
docker compose exec app npm run type-check
```

A change under `resources/js` is checked by the frontend lane, by `i18n:check`
and by PHP tests that read those files, so run them at once before pushing (host
toolchain, as it needs npm and php together; the production build is not part of
it):

```bash
composer test-frontend
```

Most rules of the project that a change breaks without its author knowing are held by a few quick tests.
They take about half a minute, so run them before handing over any change:

```bash
docker compose exec app vendor/bin/phpunit tests/Unit tests/Feature/Architecture tests/Feature/I18nCoverageTest.php tests/Feature/Mcp/AiReachTest.php
```

A pull request runs the PHP tests on MySQL alone. SQLite, MariaDB, PHP 8.6, ARM64, imgproxy and the update from an
earlier release run once a day on `main`, before a release, and on a pull request that changes what only they test (`full_re` in
`.github/workflows/ci.yml`); to run them on a branch, start the CI workflow on it by hand. `php artisan test --parallel`
runs the tests on SQLite.

`ReleasedNamesTest` fails when something the last release had is gone: a page's address, an AI tool or one of its
arguments, an id or class of Classic, a command or option, a setting read from `.env`. Members' links, sites' CSS and
other programs may hold those names. The message says how to remove one on purpose.

## Browser tests

`tests/e2e` drives the main screens in a real Chromium: registering, writing, joining, talking, searching,
events, polls, stickers, reactions, the settings, the Classic look and the admin panel. Two more tests open each main screen with long
names on it, at six widths and with the text at twice its size on a phone, and fail where a text is
cut to nothing, overlaps another or leaves the screen.

The same two ask [axe-core](https://github.com/dequelabs/axe-core) what each screen does against WCAG 2.2 A and AA, in
light colours and on a phone in dark ones too, and another asks it of every React screen in the admin panel's menu. Others walk through the
fullest screens with the Tab key and fail where a bar hides what it stands on, and send forms that are refused, to see
the focus go to the field to put right. All this is only what a program can judge. Whether a name says the right thing is
for a reader to find out.

Every test also fails on a script error or a request that failed.

They need PHP and Node on the host ([Without Docker](#without-docker)), and a site already running
is neither needed nor touched: each run installs a new one under `tests/e2e/.site` and serves
it on port 8123 (`OPENPNE_E2E_PORT` changes it). Only the Vite dev server has to be stopped, as the
built files are what is tested.

```bash
npx playwright install chromium   # once; or name one you have in OPENPNE_E2E_CHROMIUM
npm run build                     # again after each change to resources/js, css or views
npm run e2e
```

`OPENPNE_E2E_IMAGE` names an image built from `docker/image/Dockerfile`: its web server then answers in place of `php -S`, in
[worker mode](internals/worker-mode.md), with the code of the checkout. It needs Docker beside PHP and Node.
`tests/image/start.sh <image>` tries such an image itself: a first start, one cut off, a backup, an update that fails, MySQL.

A failed test leaves a screenshot and a trace in `tests/e2e/.results/8123`, and the site's own log is
under `tests/e2e/.site/8123/storage/logs`. A new main screen goes in the list in `layout.spec.ts`.

## Mistakes a check finds

A mistake made twice gets a check, at the first of these that can hold it: a design in which it cannot be made, a
type, the linter, a test. Break the rule once on purpose, or put back an old mistake, to see the check fail. An exception
stands in the check with its reason. A rule only a reader can keep is the last resort.

| Rule | What holds it |
| --- | --- |
| A log line about a change never undoes or stops it | `SecurityLog::event()` does not throw |
| A migration cut off midway can be run again | `SQLiteSchemaBuilder` runs a Blueprint whole or not at all; `InterruptedMigrationTest` |
| An AI account's name is marked | the `isAi` prop of `Avatar` on Modern; `ClassicAiMarkTest` |
| What people wrote is trimmed with `Str::trim()` | `MembersTextTrimTest` |
| Rows in order of a time, or of a place someone gave them, have a second key | `TimeOrderTiebreakTest` |
| A notice of something deleted meanwhile is dropped, not left as a failed job | `GatedByFeature`; `FeatureNotificationCoverageTest` |
| A new way to write is given a limit, or is said to need none | `WriteThrottleRoutesTest` |
| A new form that makes a post writes it once when it is sent again, or is said to need no such care | `FormSentAgainTest` |
| A posted picture on Classic has a text | `ClassicPictureAltTest` |
| A unique row is written in one statement, not with `updateOrInsert()` | `UpdateOrInsertTest` |
| No redirect to an unchecked `Referer` | `RefererRedirectTest` |
| A time is stored as `DATETIME`, never `TIMESTAMP` | `DateTimeColumnTypeTest` |
| Nothing the last release had is gone unannounced | `ReleasedNamesTest` |
| A test of events neither waits nor reads the machine's clock | `WaitlessTestsTest` |
| On a phone nothing scrolls at the top edge of the screen under a header that stays, where iOS blurs it in an installed app | `scrollersAtTheTop()` in `tests/e2e/layout.ts`; `app-on-iphone.spec.ts` |
| What a member can do on a screen is decided for an AI client too | `AiReachTest` ([mcp.md](internals/mcp.md#when-a-feature-is-added)) |
| Nothing of one request is still there for the next | `StaticPropertiesTest` ([worker-mode.md](internals/worker-mode.md)) |

The other tests in `tests/Feature/Architecture` hold a rule each, and say why at the top.

## Notes

- The container runs as `OPENPNE_UID:OPENPNE_GID`
  (`bin/dev-up` defaults both to your uid/gid; plain `docker compose` falls
  back to `1000:1000`), so everything it creates — `vendor/`,
  `node_modules/`, `storage/`, the SQLite file — stays owned by the host
  user.
- `node_modules/` contains platform-specific binaries, so on macOS avoid
  mixing host `npm` and the Docker path in one checkout: the
  container reinstalls automatically when the platform changed, but a
  host-side install after that needs a manual `npm ci` too.
- To rebuild frontend assets through Docker, run
  `docker compose exec app npm run build`.
- To process pictures through [imgproxy](https://imgproxy.net) instead of GD
  (`docs/internals/images.md`, "Processing"), as a site in the image does, set
  `OPENPNE_IMAGE_PROCESSOR=imgproxy` in `.env`.
- If port `8080` is taken, set `OPENPNE_HTTP_PORT=18080` before
  `bin/dev-up`, and give `APP_URL` in `.env` the same port if an earlier
  start has already created that file. Port `5173` is fixed (Vite always binds it
  inside the container and `public/hot` references that port, so a
  host-side remap would not actually redirect the browser).

## Without Docker

Requires PHP 8.5 or later, Composer 2.x, and Node.js 26+ on the host:

```bash
composer install
npm install
cp .env.example .env                     # then set APP_URL=http://localhost:8000
php artisan key:generate
touch database/database.sqlite
php artisan openpne:install              # schema + the initial data of a new site
php artisan openpne:admin:invite you@example.com   # prints the registration link of the first member, an administrator

php artisan serve         # http://localhost:8000
npm run dev               # Vite dev server on :5173 (HMR)
```

`APP_URL` is what a printed link starts with, so it has to carry the port. Mail goes to the
application log here, and only once `php artisan queue:work` has run.
