# Updating between releases

Moves a site from one tagged release to a later one. (Coming from OpenPNE 3 is a different
operation: [upgrading-from-openpne3.md](upgrading-from-openpne3.md).)

**Do one of these**, whichever way the site was installed:

- **From a release's archive**, the way [installing.md](installing.md) takes: read
  [Before you start](#before-you-start), then do [From a release archive](#from-a-release-archive).
  There is a file `RELEASE` in the site's directory.
- **As a git checkout**: read [Before you start](#before-you-start), then do
  [From a git checkout](#from-a-git-checkout). There is a `.git` in the site's directory.
- **On a shared host**, by [installing-on-a-shared-host.md](installing-on-a-shared-host.md): do what
  [that guide says](installing-on-a-shared-host.md#updating), and nothing here.
- **Arranged for [updating without a stop](updating-without-a-stop.md)**, where `ls -ld /srv/openpne/site` shows a link
  (`->`) to a release beside it: do what that page says. The steps here would move the link.

An AI agent doing the update starts from [updating-with-an-agent.md](updating-with-an-agent.md), and so
does anyone whose site changed the source: it says how to bring the changes onto the release first.

The site is down from the first of the numbered steps to the last. A release can carry a migration that
neither version of the code can run across
([runtime.md](internals/runtime.md#migrations-and-maintenance-mode)), and these steps do not ask
whether this one does: every update is done in maintenance mode. From an archive,
[another way](#keeping-the-site-open-for-reading) leaves the site open for reading meanwhile, and
[a third](updating-without-a-stop.md) open altogether where the release allows it, once the directories are arranged for it.

## Before you start

- **Read the notes of the release you are moving to**, and of each release in between if you are
  crossing several. `cat RELEASE` in the site's directory names the release an archive is of, and
  `git describe --tags` the one a checkout is on. Several releases are crossed in one update, straight
  to the last: the steps below are done once, and a manual step of a release in between is done at the
  point its notes name. While the version carries `-alpha`, a release may ask for a manual step.
- **A migration is not undone by going back.** The way back from a failed update is the backup you
  take in step 2, restored under the release you came from. The older release on a database the newer
  one has migrated is old code running on a schema it does not know.
- **Check the PHP**: the release you move to names the PHP it runs on in
  [What the server needs](installing.md#what-the-server-needs). From v4.0.0-alpha.2 that is 8.5 or
  later: a site on 8.3 or 8.4 moves to 8.5 first, for the web server, on the command line and for the
  queue worker, which v4.0.0-alpha.1 also runs on. Below, `8.3` stands for the version the site
  is on. First check that the new version has the extensions that section lists (`php8.5 -m`).
  Ubuntu's packages keep PHP's settings under the version, in `/etc/php/<version>/`: the new version
  reads neither the site's PHP-FPM pool nor a setting changed in the old one's `php.ini`.

  With PHP-FPM ([nginx](installing.md#either-nginx-with-php-fpm), or
  [Apache](installing.md#or-apache-with-php-fpm)), move the pool across, reload the old version's
  PHP-FPM if it is still installed, so it lets go of the pool's socket (the new one does not start
  while the old one holds it), then restart the new one:

  ```bash
  sudo mv /etc/php/8.3/fpm/pool.d/openpne.conf /etc/php/8.5/fpm/pool.d/
  sudo systemctl reload php8.3-fpm
  sudo systemctl restart php8.5-fpm
  ```

  The pool's socket, `/run/php/openpne.sock`, carries no version, so the web server's configuration
  stays as it is. The same lines with the versions swapped go back. A site served by a version's own
  pool (`www.conf`, on `/run/php/php8.3-fpm.sock`) has no pool to move: its changes go into the new
  version's `www.conf`, and the web server is pointed at `/run/php/php8.5-fpm.sock`.

  With [Apache's `mod_php`](installing.md#or-apache-with-mod_php), Apache loads one version's
  module. Once 8.5's (`libapache2-mod-php8.5`) is installed, turn the old one off before turning the
  new one on:

  ```bash
  sudo a2dismod php8.3
  sudo a2enmod php8.5
  sudo systemctl restart apache2
  ```

  Either way, check that `php -v` on the command line names 8.5: the queue worker and Composer run
  that `php`.
- **A SQLite site needs the `sqlite3` extension on the command line**, for the copy step 2 takes.

## From a release archive

A release that has `openpne-<version>.tar.gz` and `openpne-<version>.zip` among its assets can be
updated to from either: the release's tree with `vendor/` and the built frontend in it, so the server
needs neither Composer nor Node. A release without them cannot be reached this way: wait for the next
one that has them, or build this one from source on another machine. The archive of an earlier release is
not this release.

An archive replaces the site's whole directory. The new release is made ready beside it, then takes its
place, and the old directory stays until you remove it.

Below, the site is at `/srv/openpne/site`, as [installing.md](installing.md) sets one up, runs `OLD` and
moves to `NEW`: write your own path, and versions such as `4.0.0-alpha.N`. Run the commands without
`sudo` as the user the site runs as (`sudo -iu openpne`; with `mod_php`, `sudo -u www-data bash`), and the
ones with `sudo` as yourself. The site's user has to be able to write to the directory above the site
(`/srv/openpne`), and the disk needs room there for a second release and a copy of `storage/` and of the
database.

### Get the release ready

The site keeps running, and nothing in its directory changes.

**Download the release**, check it, and unpack it beside the site, not over it: a file the new release
no longer has would stay behind and still be loaded. The second line removes what an earlier try left.

```bash
cd /srv/openpne
rm -rf openpne-NEW pristine
curl -LO https://github.com/openpne/openpne/releases/download/vNEW/openpne-NEW.tar.gz
curl -LO https://github.com/openpne/openpne/releases/download/vNEW/SHA256SUMS
sha256sum --check --ignore-missing SHA256SUMS     # has to say OK
tar -xzf openpne-NEW.tar.gz                       # makes /srv/openpne/openpne-NEW
```

**Give it the site's settings**, and see what the release added to them:

```bash
cp -a site/.env openpne-NEW/.env
chmod o-rwx openpne-NEW/bootstrap/cache           # cached settings: the site user's alone
diff site/.env.example openpne-NEW/.env.example
```

Lines that begin with `>` are new. Give `openpne-NEW/.env` what they and the release's notes show it
needs, then let the new release read it:

```bash
(cd openpne-NEW && php artisan about --only=environment)
```

It changes nothing, and stops with a message at a setting the release no longer takes.

A site that keeps `.env` or `storage/` outside its directory ([runtime.md](internals/runtime.md)) does not
copy that one, here or in step 4, but closes `bootstrap/cache` all the same. An `.env` kept outside is the
one the running site reads: only note here what it needs. Copy it and change it in step 2, when the site is
down.

**Bring along what was changed in the site's directory.** To see what was, compare it with the archive of
the release the site runs, downloaded again if it is gone:

```bash
mkdir pristine
tar -xzf openpne-OLD.tar.gz -C pristine
diff -rq pristine/openpne-OLD site
```

`Only in site` is what was added, and `differ` what was edited. These are not changes: `.env`, `storage/`,
`bootstrap/cache/`, `public/storage`, and a SQLite database in `database/`. If nothing else is listed, go
on to the [steps](#steps).

- **A file or a directory that was added** is copied as it is, a theme of your own for one. Copy what is
  yours, not the directory around it: the themes a release ships are the new release's.

  ```bash
  cp -a site/public/opSkinThemePlugin/NAME openpne-NEW/public/opSkinThemePlugin/NAME
  ```

- **A file of the release that was edited** (`public/.htaccess`, `public/robots.txt`) takes your edit,
  not your file, or the new release's own changes to it are lost. With `patch` (`sudo apt install patch`),
  once for each such file:

  ```bash
  diff -u pristine/openpne-OLD/public/.htaccess site/public/.htaccess > htaccess.patch
  patch openpne-NEW/public/.htaccess < htaccess.patch
  ```

  If `patch` rejects a part, stop and bring that part over by hand.
- **Any other change to the source**, a class, a view or a screen: build an archive that has it, as
  [updating-with-an-agent.md](updating-with-an-agent.md) says, and use that one for the release's.

### Steps

1. **Stop the site, and the queue worker.**

   ```bash
   cd /srv/openpne/site
   php artisan down --render="errors::503"
   ```

   `--render` draws the maintenance page now and serves it to a page request without starting the
   application, so a page request that arrives while the code is being replaced still gets it. (A
   request that asks for JSON is still handed to the application.)

   Then stop the worker in whatever supervises it, or take its line out of cron and wait for a run
   under way to end. One left running keeps the old directory's code. With
   `QUEUE_CONNECTION=deferred` there is no worker.

   ```bash
   sudo systemctl stop openpne-worker
   ```

2. **Back up**, now that nothing is writing. The stored files are in the database, and `.env` stays in
   the old directory; one kept outside it is copied now (`cp -a /path/to/.env before-NEW.env`, in
   `/srv/openpne`), then given what the release needs. For SQLite, this writes a consistent copy of the
   database the site's settings name:

   ```bash
   php artisan openpne:backup-sqlite /srv/openpne/before-NEW.sqlite
   ```

   An earlier copy at that path is replaced only once the new one is whole, and
   `before-NEW.sqlite.lock` is left beside it for the next run. The command refuses a path that would
   write over the database or a file beside it. For MySQL, with the user and the database of `.env`
   (`mariadb-dump` for MariaDB):

   ```bash
   (umask 077 && mysqldump --single-transaction --no-tablespaces -h 127.0.0.1 -u openpne -p openpne > /srv/openpne/before-NEW.sql)
   ```

   If it prints an error, stop there: without a whole copy there is no way back.

3. **Remove the caches the running release built**, while its code is still the one in place:

   ```bash
   php artisan config:clear
   php artisan route:clear
   php artisan view:clear
   php artisan event:clear
   ```

   When the running release is 4.0.0-alpha.5 or older, also run `php artisan filament:optimize-clear`.

   Not `optimize:clear`: that also runs `cache:clear`, which empties the application cache — the
   login throttle's counters among what it holds.

4. **Copy `storage/`** into the new release. It takes the time of everything in it.

   ```bash
   cd /srv/openpne
   rm -rf openpne-NEW/storage
   cp -a site/storage openpne-NEW/storage
   ```

   From 4.0.0-alpha.5 or older, also `rm -rf openpne-NEW/storage/app/private/livewire-tmp`: it can hold pictures
   picked in the old admin panel, and nothing clears it any more.

5. **Only where the database is SQLite inside the site's directory**: put step 2's copy at the same place
   in the new release. At the default place:

   ```bash
   cp before-NEW.sqlite openpne-NEW/database/database.sqlite
   ```

   Do not copy `database.sqlite` itself: under WAL the last rows committed can still be in the `-wal`
   file beside it ([changing-database-engine.md](changing-database-engine.md)). A MySQL database, or a
   file that `DB_DATABASE` names outside the site's directory, stays where it is.

6. **Put the release at the site's path**, so the web server, cron and the worker go on pointing where
   they did. `openpne-OLD` must not exist beforehand: `mv` would put the site inside it.

   ```bash
   mv site openpne-OLD
   mv openpne-NEW site
   cd site
   ```

7. **Migrate.**

   ```bash
   php artisan migrate --force
   ```

8. **Load the new code.** Reload PHP-FPM (or whatever serves PHP) so OPcache drops the old files, with
   `mod_php` by `sudo systemctl reload apache2`. A server started inside the site's directory (`php -S`, `php artisan serve`) goes on
   serving the old one after step 6: stop it and start it again. Then start the worker again, or put its line back into
   cron. `php artisan optimize`, before the reload, makes every page cheaper
   ([installing.md](installing.md#when-many-people-use-the-site-at-once)); a site that ran it before the update
   needs it again.

   ```bash
   php artisan optimize
   sudo systemctl reload php8.5-fpm
   sudo systemctl start openpne-worker
   ```

9. **Open the site.**

   ```bash
   php artisan up
   php artisan openpne:check
   ```

   The check exits with 0 when nothing is missing: every migration has run, and the web serves this
   site on a PHP it runs on. Its first line names the release now in place. Then open the site in a
   browser and sign in.

Keep `/srv/openpne/openpne-OLD` and the copy of the database until you are sure of the new release:
they are the way back, and they hold the site's keys and its members' data. Then remove them, with
`pristine`, the archive and the other files the update left in `/srv/openpne`.

### Keeping the site open for reading

Members can go on reading during the update, and nobody can write or sign in, from step 1 to step 6 below. The old
release goes on serving the old database, and the new one migrates a copy of it. So a failure costs nothing: the
site was never changed. It needs all of these; otherwise take the site down, as above:

- `php artisan list openpne`, in the site's directory, names `openpne:read-only`. 4.0.0-alpha.5 and older do
  not have it.
- `storage/` is inside the site's directory.
- On MySQL or MariaDB, a second, empty database with the same user and the same rights. On any database, disk
  space for a whole second one.

[Get the release ready](#get-the-release-ready) first. Then:

1. **Stop writing**, then stop the queue worker and take the site's lines out of cron as in step 1 above. From here
   on, a page that would send something says that nothing can be written just now, and keeps what was typed. Scheduled
   tasks wait. Other commands still write, so run none but these.

   ```bash
   cd /srv/openpne/site
   php artisan openpne:read-only on
   sleep 30      # for the requests already under way
   ```

2. **Back up**, as in [step 2 above](#steps).
3. **Copy `storage/`**, as in step 4 above, and remove the old release's compiled pages from the copy. The mark that
   the site can only be read comes along with it.

   ```bash
   cd /srv/openpne
   rm -rf openpne-NEW/storage
   cp -a site/storage openpne-NEW/storage
   (cd openpne-NEW && php artisan view:clear)
   ```

4. **Give the new release the copy of the database**, never the one the site is reading.
   - SQLite at the default place, with no `DB_DATABASE` in `.env`: step 5 above, as it is.
   - SQLite at a path that `DB_DATABASE` names: `mv before-NEW.sqlite database-NEW.sqlite`, and that path as `DB_DATABASE` in
     `openpne-NEW/.env`. The old file stays as the way back.
   - MySQL: load the copy into the second database, here `openpne_new`, and write its name as `DB_DATABASE` in
     `openpne-NEW/.env`. After an earlier try that failed, empty that database first, as
     [step 3 below](#if-a-step-fails) does, but with its name.

     ```bash
     mysql -h 127.0.0.1 -u openpne -p openpne_new < /srv/openpne/before-NEW.sql
     ```

   See that the new release names the copy, then migrate it:

   ```bash
   cd /srv/openpne/openpne-NEW
   php artisan db:show | grep Database
   php artisan migrate --force
   ```

5. **Put the release at the site's path** and load the new code, as in steps 6 and 8 above, but leave the worker and
   cron stopped. Then `php artisan openpne:check`, and look at the site in a browser: it can still only be read.
6. **Let members write**, then start the worker and put cron's lines back:

   ```bash
   php artisan openpne:read-only off
   ```

If anything fails before step 6, move the directories back if step 5 had moved them, reload as in step 8 above, and
run `php artisan openpne:read-only off` in the old one. Its database is as it was. After step 6 the way back is
[the one below](#if-a-step-fails), and loses what was written since.

The checkout's way cannot do this, as it changes the code the site is running.

### If a step fails

Leave the site down (`php artisan down` again, if step 9 had opened it) and go back to the directory you
came from. What members write after step 9 is not in the copy of step 2, so going back later loses it.

1. **Stop the queue worker** as in step 1, if step 8 had started it.
2. **Move the directories back.** If the failure came before step 6, the site is where it was: move
   nothing.

   ```bash
   cd /srv/openpne
   mv site openpne-failed
   mv openpne-OLD site
   ```

   `openpne-failed` must not exist beforehand either.
3. **Put the database back**, if step 7 had begun. A dump replaces only the tables it contains, and a
   migration that ran before the failure may have created one it does not; left behind, that table stops
   the next attempt at `migrate`. So it goes **into an emptied database**. For MySQL (`mariadb` and
   `utf8mb4_nopad_bin` for MariaDB), writing the database `.env` names in `DB_DATABASE` for each
   `openpne`: on a server that also held OpenPNE 3, `openpne` may be the old site's:

   ```bash
   mysql -h 127.0.0.1 -u openpne -p -e 'DROP DATABASE openpne; CREATE DATABASE openpne CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin'
   mysql -h 127.0.0.1 -u openpne -p openpne < /srv/openpne/before-NEW.sql
   ```

   For SQLite, put the copy in place of the database file, and remove the `-wal` and `-shm` files
   beside it, which belong to the file it replaces. A database inside the site's directory came back
   with it: there is nothing to do.

   ```bash
   cd /srv/openpne
   rm -f database.sqlite-wal database.sqlite-shm
   cp before-NEW.sqlite database.sqlite
   ```

4. **Put back `.env`** from its copy, only if it is kept outside the site's directory and you changed it.
5. **Open the site again**: `view:clear`, since a `storage/` outside the site's directory holds the new
   release's compiled views, then the reload and the worker of step 8 (and `php artisan optimize`, if
   you ran it), then `up`.

   ```bash
   cd /srv/openpne/site
   php artisan view:clear
   sudo systemctl reload php8.5-fpm
   sudo systemctl start openpne-worker
   php artisan up
   ```

`openpne-failed`, or an `openpne-NEW` that was not used, holds the site's keys too: remove it once you know
what went wrong, and before the next try.

## From a git checkout

A checkout is changed in place, and built on the server with Composer and Node. The steps are the ones
[above](#steps), except that there is nothing to get ready beforehand and steps 4 to 6 are the ones below.
Run them in the app root (it stands for `/srv/openpne/site`) as the user the site runs as, and the ones with
`sudo` as yourself. Put the backup in a directory that user can write to and the web does not serve. In
step 1 the worker may go on running: it takes no new job while the site is down. Wait for the job it is
running, if any, to finish.

**A site that has been following `main`** checks one more thing before step 1: it moves to a release only
if that release contains the commit the site is on. With the tag you are about to check out:

```bash
git fetch --tags origin
git merge-base --is-ancestor "$(git merge-base HEAD origin/main)" v4.0.0-alpha.N && echo ok
```

No `ok` means the release does not contain your commit (or `origin/main` is not the branch the
site was cloned from). The site's database may then hold migrations the release's code does not
have, which `migrate` does not report. Wait for a release that contains your commit.

In place of steps 4 to 6:

4. **Check out the release.**

   ```bash
   git fetch --tags origin
   git checkout v4.0.0-alpha.N
   ```

   The checkout leaves any commit of your own behind. A site that changed the source has them
   merged with the release beforehand, as [updating-with-an-agent.md](updating-with-an-agent.md#3-bring-the-changes-onto-the-release)
   says, and checks out that branch here instead.

5. **Look at what the release added to `.env.example`** and give your `.env` what it needs before
   anything runs under the new code (`vX` is the release you came from). Keep a copy of `.env` first.

   ```bash
   git diff vX v4.0.0-alpha.N -- .env.example
   ```

6. **Install what it needs and build the frontend.**

   ```bash
   composer install --no-dev --optimize-autoloader
   npm ci
   npm run build
   ```

   From 4.0.0-alpha.5 or older, also remove what only the old admin panel used, pictures picked in it among them:

   ```bash
   rm -rf public/js/filament public/css/filament public/fonts/filament storage/app/private/livewire-tmp
   ```

Steps 7 to 9 are as above. In step 8, a worker that kept running is told to load the new code instead:

```bash
php artisan queue:restart
```

That makes each worker exit once its current job is done; whatever supervises the worker starts it
again, and one started by hand has to be started again by hand.

**If a step fails**, leave the site down:

1. Put back `.env` if you changed it.
2. Check out the release you came from, or the branch the site was on if it changed the source, and run
   step 6 for it.
3. Put the database back, if step 7 had begun, as [step 3 above](#if-a-step-fails) says. For SQLite,
   stop the queue worker first, so that nothing holds the database open, and put the copy back
   wherever the file is: one inside the checkout is the migrated one.
4. Do step 8, start the queue worker again if you stopped it, then `php artisan up`.
