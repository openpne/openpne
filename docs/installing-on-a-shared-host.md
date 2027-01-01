# Installing on a shared host

Sets up a site on a shared host, whose system and web server the host runs, over SSH, and keeps it
up to date. A server you administer yourself is [installing.md](installing.md).

What this guide asks of you: to sign in over SSH and paste the commands it shows, and to choose a
domain's document root and its PHP version in the host's control panel. Installing needs no editor.
An AI agent can do it: [installing-with-an-agent.md](installing-with-an-agent.md).

## What the host needs

Compare these with the host's own pages, or ask the host. On a host with a trial period,
`php artisan openpne:setup` (step 3) checks the command line's side of them before it writes
anything, and the web's once the document root is set.

- SSH, to run commands.
- PHP 8.5 or later, for the web and on the command line, with the extensions
  [installing.md](installing.md#what-the-server-needs) lists.
- A database: SQLite, or a MySQL or MariaDB database the host makes for you, each from the version
  [installing.md](installing.md#what-the-server-needs) names. MySQL and MariaDB need `mysqldump` or
  `mariadb-dump` on the command line, and a database for the site alone: its backup and going
  back take the whole database.
- A web server that honours `.htaccess`, such as Apache, and a domain whose document root you choose
  yourself, or whose folder can be [replaced by a link](#where-the-host-fixes-the-document-root).
- That domain for the site alone, with the site at its root: setup refuses an address with a path
  after the host name, such as `https://example.com/sns/`, as the Modern pages do not work under a
  path. Where the domain already serves something else, add a subdomain for the site in the
  control panel (`sns.example.com`), with a document root of its own. A site that was under a path
  redirects the old address, as
  [installing.md](installing.md#moving-from-an-address-under-a-path) says.
- PHP for the web running as your own account, as it does over SSH.

Cron, a process kept running and `sudo` are not required.

## 1. Check the PHP of the command line

```
php -v
```

At 8.5 or later, go on. Where it is an older version, or not found, look in the host's guide for PHP
8.5 or later, by a name such as `php8.5` or by its full path: write that wherever this guide says `php`.

## 2. Put the release in place

Make a folder for the site, outside the folders the host already serves where it lets you choose
(`~/openpne` here). Where a document root has to be inside a served folder, make it there, and read
its path for `~/openpne` throughout. Where the host serves the domain from a folder it names and
offers no other, make it beside that folder, as [the section after this
step](#where-the-host-fixes-the-document-root) says. `YYYY.MM.DD` is the release: write its
version, with the `.1` of one such as `2027.01.01.1`, from the top of [Releases](https://github.com/openpne/openpne/releases), in each line. For the `.zip`,
write `.zip` for `.tar.gz` and unpack it with `unzip`.

```
mkdir ~/openpne
cd ~/openpne
curl -LO https://github.com/openpne/openpne/releases/download/vYYYY.MM.DD/openpne-YYYY.MM.DD.tar.gz
curl -LO https://github.com/openpne/openpne/releases/download/vYYYY.MM.DD/SHA256SUMS
sha256sum --check --ignore-missing SHA256SUMS
```

The last line has to say `OK`, or that word in the shell's language, for the archive. A host
without `sha256sum` checks it with this line instead:

```
grep openpne-YYYY.MM.DD.tar.gz SHA256SUMS | shasum -a 256 --check
```

Then unpack it as `site`, and remove what was downloaded, which a served folder would hand to
anyone who asks:

```
tar -xzf openpne-YYYY.MM.DD.tar.gz
mv openpne-YYYY.MM.DD site
rm openpne-YYYY.MM.DD.tar.gz SHA256SUMS
```

On a host that fixes the document root, the next section comes before step 3.

## Where the host fixes the document root

The folder the host serves the domain from can give way to a link to `site/public`. `~/openpne`
then has to be outside that folder: beside it, as `~/example.com/openpne` for a host serving
`~/example.com/public_html`, the names used here; read `~/example.com/openpne` for `~/openpne` in
the rest of this guide. A folder made elsewhere in step 2 moves there first, with
`mv ~/openpne ~/example.com/openpne`. Keep the host's folder under another name, and put the link in
its place:

```
cd ~/example.com
mv public_html public_html.orig
ln -s openpne/site/public public_html
readlink -f public_html
```

A relative target is read from the folder the link is in, not from where the command ran:
`readlink -f` has to print the full path of `site/public`. Where it prints nothing or another
path, `openpne` is not beside the link: remove the link with `rm public_html`, put `openpne` there,
and make the link again.

- The web server has to follow the link. Where every page answers 403 once the change has shown,
  the host's does not, and the site cannot be served this way there.
- Files the host had put in its folder, such as an `.htaccess` or a `.user.ini` with PHP or cache
  settings, stay in `public_html.orig` and may no longer apply to the site.
- Anything written into the document root from then on, by you or by the control panel, lands in
  `site/public`, and an update leaves it behind unless it is carried along (step 3 of
  [Updating](#updating)).
- Where the host serves no address from `~/example.com` itself, `--parent-url` (step 4) is not
  needed. Once the site answers, check from any machine that its files cannot be read: `curl -sI
  https://example.com/.env` has to answer 404.

## 3. Run setup

For MySQL or MariaDB, make the database in the host's control panel first, and keep its server,
port, name, user name and password at hand. SQLite needs nothing made beforehand.

```
cd ~/openpne/site
php artisan openpne:setup
```

It asks for the language of its questions, then says what the host lacks, if anything, and stops
there until it is put right. Then it asks for the site's address (`https://` and the domain), the
site's name, the time zone, the database, mail (later, the host's SMTP server, or never:
[a site that sends no mail](installing.md#a-site-that-sends-no-mail)) and the background
work: on a shared host, keep the answer it offers, that nothing can be kept running. It writes
`.env`, with keys for [push notifications](installing.md#8-push-notifications-optional) in it, and
makes `~/openpne/openpne-data/` beside the site, for the SQLite database and the backups.

Then it shows what to set in the control panel, and waits:

1. the domain's document root: the full path of `~/openpne/site/public`, as setup prints it, which a
   [link in the host's folder](#where-the-host-fixes-the-document-root) has already seen to;
2. PHP 8.5 or later for the web;
3. HTTPS for the domain.

A change there can take tens of minutes to show. Setup can be stopped while you wait: the same two
commands, run again, go on from where it stopped. Where it says that a proxy in front adds headers,
[installing.md](installing.md#5-https-and-a-proxy-in-front) says how to tell whether the site needs
`TRUSTED_PROXIES`; answering "Later" leaves the site working. Setup then prints a line that backs
up the database and a line for cron: keep both. Last, it asks how many
people will use the site, since talks on a large one start by notifying of mentions and replies only,
and for your email address (a login ID where the site sends no mail). It prints a
registration link for it. Open the link in a browser and register with it: you are the
site's first member and its administrator, and land on the admin panel. Where the site sends no mail, your password reset code
comes first, shown only this once: write it down, then open `/admin`.

## 4. After setup

- **Back up** with the line setup printed, as it printed it. It writes `openpne-data/backup.sqlite`,
  or `backup.sql` for MySQL, in place of the last copy. Where the host has cron, run it from there
  once a day as well: `0 4 * * *` in front of the line is 04:00 by the host's clock. A copy on the
  host goes with the host: from time to time, download it and `site/.env`, which holds the key the
  site encrypts with, to a machine of your own. [Restoring a backup](#restoring-a-backup) says how to put
  them back.
- **Cron** is optional: setup's line, registered as it printed it, runs the scheduler every five
  minutes, and [installing.md](installing.md#the-scheduler) says what a site without it does
  differently. Where the control panel takes a cron job's time and its command in separate fields,
  with no field for the whole line, the first five fields, `*/5 * * * *` in setup's line and
  `0 4 * * *` for the backup, are the time (minute, hour, day of the month, month, day of the
  week), and the rest is the command.
- **Mail**, answered "later", is set in `.env` as [installing.md](installing.md#7-mail) says, with
  the control panel's file manager or an editor over SSH. Until then the site sends none, and what
  needs it, a forgotten password and an invitation by mail among them, does not work.
- **Keep the site safe**: go through [the list in installing.md](installing.md#keep-the-site-safe) before
  the first members come. If an AI helped you over SSH, we recommend [taking its access away](ai-help-steps.md#installing) before
  that: afterwards it could read what members write. Requiring two-factor authentication of administrators, a line in `.env`, is
  there too.
- **Make every page cheaper** with `php artisan optimize`, in `~/openpne/site`. Run it again after each edit of
  `.env` and each update: the site notices such a change and goes on without it, a little slower
  ([installing.md](installing.md#when-many-people-use-the-site-at-once)).
- **`php artisan openpne:check`**, in `~/openpne/site`, says what the site lacks and how to put it
  right. Where `~/openpne` lies inside a folder the host serves at another address, give the address
  that shows `~/openpne`, so that it checks nothing can be read through it:
  `php artisan openpne:check --parent-url=https://www.example.net/openpne`.

Lost the two lines? `php artisan openpne:setup` on an installed site prints them again once its
check from the web passes. Until someone has registered, it also asks for the address again and
prints a new link.

## Restoring a backup

For a host that is gone, or a move to another one; going back from a failed update is
[If a step fails](#if-a-step-fails). It takes the last copy and the site's own `.env`: without the
`APP_KEY` in it, what the site encrypted cannot be read again.

1. Do steps [1](#1-check-the-php-of-the-command-line) and [2](#2-put-the-release-in-place), with the
   release the site ran or a later one, not an earlier one.
2. Upload `.env` into `~/openpne/site`, and the copy into `~/openpne`. In `.env`, change what is
   different on this host: `DB_DATABASE`, a full path for SQLite, the other `DB_` lines for MySQL or
   MariaDB, and `APP_URL` if the site gets another address.
3. Put the copy in place. For SQLite, with the file name at the end of `DB_DATABASE`, which is
   `database.sqlite` unless setup gave it another:

   ```
   mkdir -p ~/openpne/openpne-data
   chmod 700 ~/openpne/openpne-data
   rm -f ~/openpne/openpne-data/database.sqlite-wal ~/openpne/openpne-data/database.sqlite-shm
   mv ~/openpne/backup.sqlite ~/openpne/openpne-data/database.sqlite
   chmod 600 ~/openpne/openpne-data/database.sqlite
   ```

   For MySQL or MariaDB, into an empty database made in the control panel, with the values of the `DB_`
   lines (`mariadb` for `mysql` on MariaDB):

   ```
   mysql -h SERVER -u USER -p DATABASE < ~/openpne/backup.sql
   rm ~/openpne/backup.sql
   ```

4. Bring it up to the release, which changes nothing when it is the one the site ran, and run setup. It
   finds the site there, keeps its settings and goes on to the check from the web:

   ```
   cd ~/openpne/site
   chmod 600 .env
   php artisan migrate --force
   php artisan openpne:setup
   ```

   Where `migrate` says `Creating migration table`, the site does not read the copy but an empty database:
   look at the `DB_` lines before you run setup.

## Updating

To hand the update to an AI agent, give it the text at the top of
[updating-with-an-agent.md](updating-with-an-agent.md).

- **Read the notes of the release** you are moving to, and of each release in between: one may ask
  for a step of its own, done at the point it names. `cat ~/openpne/site/RELEASE` names the release the
  site runs. Several releases are crossed in one update, straight to the last.
- **Check the PHP**: the release you move to names the PHP it runs on in
  [What the host needs](#what-the-host-needs). From v4.0.0-alpha.2 that is 8.5 or later: a site on
  8.3 or 8.4 moves to 8.5 first, for the web, on the command line and in the cron jobs, whose lines
  name the PHP by its path. v4.0.0-alpha.1 also runs on 8.5.
- **Make room**: the update needs space for a second release (about 130 MB and 19,000 files), a copy of `site/storage` and
  a copy of the database. Many hosts limit the number of files as well as the space, and the control panel shows both. With
  none left the site takes no posts, and may not open at all, until something is deleted.
- **Stop the cron jobs** in the control panel before step 2, the scheduler's and the backup's, so
  that nothing opens the database, and start them again once the site is open. A queue worker of
  your own stops and starts with them.

- **Members can go on reading during the update** where the release the site runs has `php artisan openpne:read-only`:
  the steps are in [updating.md](updating.md#keeping-the-site-open-for-reading), with the paths of this guide.

`YYYY.MM.DD` below is the release you are moving to, with the `.1` of one such as `2027.01.01.1`.

### 1. Download the release

The site keeps running.

```
cd ~/openpne
curl -LO https://github.com/openpne/openpne/releases/download/vYYYY.MM.DD/openpne-YYYY.MM.DD.tar.gz
curl -LO https://github.com/openpne/openpne/releases/download/vYYYY.MM.DD/SHA256SUMS
sha256sum --check --ignore-missing SHA256SUMS
```

As in [step 2](#2-put-the-release-in-place), it has to say `OK`, a host without `sha256sum` checks
the archive with `shasum`, and a `.zip` is unpacked with `unzip`. Then unpack it beside the site:

```
tar -xzf openpne-YYYY.MM.DD.tar.gz
```

Where it prints an error, delete what it unpacked at once, with `rm -rf openpne-YYYY.MM.DD`: with no room left, the
site stops too, and works again as soon as there is.

### 2. Stop the site and back it up

```
cd ~/openpne/site
php artisan down --render="errors::503"
```

For SQLite:

```
php artisan openpne:backup-sqlite ../openpne-data/before-YYYY.MM.DD.sqlite
```

For MySQL or MariaDB, write the database's name, `DB_DATABASE` in `.env`, for `DATABASE`, and
`mariadb-dump` for `mysqldump` where setup's backup line runs `mariadb-dump`:

```
(umask 077 && mysqldump --defaults-extra-file=../openpne-data/mysql-backup.cnf --single-transaction --no-tablespaces DATABASE > ../openpne-data/before-YYYY.MM.DD.sql)
tail -n 1 ../openpne-data/before-YYYY.MM.DD.sql
```

The SQLite line prints nothing when it has worked. For MySQL, `tail` prints a line that begins with
`-- Dump completed`: without it the copy is cut short. Where either prints an error, or that line is
missing, stop: [If a step fails](#if-a-step-fails) says how to open the site again. In parentheses
with `umask 077`, the MySQL copy is readable by your account alone, as the SQLite one is.

### 3. Carry the site's own files into the release

```
cd ~/openpne/site
php artisan view:clear
cd ~/openpne
cp -a site/.env openpne-YYYY.MM.DD/.env
rm -rf openpne-YYYY.MM.DD/storage
cp -a site/storage openpne-YYYY.MM.DD/storage
rm -rf openpne-YYYY.MM.DD/storage/app/private/livewire-tmp
chmod o-rwx openpne-YYYY.MM.DD/bootstrap/cache
```

`livewire-tmp` can hold pictures picked in the admin panel of 4.0.0-alpha.5 and older. Later releases have none.

Where a line prints an error, a full disk for one, stop: [If a step fails](#if-a-step-fails) says
how to open the site again. A theme or any other file you or the host added to the release comes
along as [updating.md](updating.md#get-the-release-ready) says. A change you made to the release's own
code does not come along: [updating-with-an-agent.md](updating-with-an-agent.md) says how to build an
archive that has it, before step 1.

### 4. Put it in place and open the site

`site-before-YYYY.MM.DD` must not exist beforehand: `mv` would put the site inside it.

```
cd ~/openpne
mv site site-before-YYYY.MM.DD
mv openpne-YYYY.MM.DD site
cd site
php artisan migrate --force
```

Where a line prints an error, leave the site down and go to [If a step fails](#if-a-step-fails).
Otherwise make every page cheaper, and open it:

```
php artisan optimize
php artisan up
```

Where every page answers 500 at first, wait a few minutes before anything else. Some hosts keep PHP code in memory that
long (`opcache.revalidate_freq`), so parts of the old release still run; it ends by itself.

The web server and cron go on pointing at `site`, which is now the new release. Open the site, and
run `php artisan openpne:check`, whose first line names the release now in place. Once the site works,
`~/openpne/site-before-YYYY.MM.DD`, the archive, `SHA256SUMS` and the copy of the database can be
removed.

### If a step fails

Leave the site down.

#### Before step 4

Nothing has changed but that. Delete the release that was made ready, for the room it takes and to start afresh the next time, and
open the site again.

```
rm -rf ~/openpne/openpne-YYYY.MM.DD
cd ~/openpne/site
php artisan up
```

#### From step 4 on

Where there is no `~/openpne/site-before-YYYY.MM.DD`, the site was not moved: open it as
[before step 4](#before-step-4), and move nothing.

Otherwise put the release you came from back in place, and the database as it was. `site-failed-YYYY.MM.DD`
must not exist yet: rename one an earlier attempt left. Where the second `mv` of step 4 was what failed,
there is no `site` to move: the first `mv` here says so, and the rest goes on. For SQLite, the database is
`openpne-data/database.sqlite` unless setup gave it another name:

```
cd ~/openpne
mv site site-failed-YYYY.MM.DD
mv site-before-YYYY.MM.DD site
rm -f openpne-data/database.sqlite-wal openpne-data/database.sqlite-shm
cp openpne-data/before-YYYY.MM.DD.sqlite openpne-data/database.sqlite
cd site
```

For MySQL or MariaDB, `db:wipe` removes every table from the site's database first, as the copy puts
back only the tables it holds, and one the failed update made would stop the next attempt. Run it only
with a copy that step 2 showed to be whole. With `mariadb` for `mysql` where the
backup line runs `mariadb-dump`:

```
cd ~/openpne
mv site site-failed-YYYY.MM.DD
mv site-before-YYYY.MM.DD site
cd site
php artisan db:wipe --force
mysql --defaults-extra-file=../openpne-data/mysql-backup.cnf DATABASE < ../openpne-data/before-YYYY.MM.DD.sql
```

For either database, where no line printed an error, open the site:

```
php artisan up
```

## When something goes wrong

To ask an AI, or anyone else, give them the output of `php artisan openpne:report`, which leaves out what members wrote
([ai-help-without-members-data.md](ai-help-without-members-data.md)). The log and `openpne:check` do not.

What can happen on any server, such as a full disk or mail that does not arrive, is in
[installing.md](installing.md#when-something-goes-wrong).

- **`Composer detected issues in your platform`**: the command ran on a PHP older than 8.5. Use 8.5 or
  later, as [step 1](#1-check-the-php-of-the-command-line) says.
- **Every page answers 403**: the document root is `site`, not `site/public`, or the web server does
  not follow a [link in its place](#where-the-host-fixes-the-document-root).
- **Only the front page opens, and the others answer 404**: `site/public/.htaccess` is missing. Some FTP programs leave out files whose
  name starts with a dot. Copy it from the release archive.
- **Every page answers 500**: `php artisan openpne:check` says why where it can, and
  `site/storage/logs/` holds the error. A web PHP older than 8.5 is one cause: choose 8.5 or later in
  the control panel.
- **Every page answers 404, while `/robots.txt` comes**: the web server does not apply `site/public/.htaccess`.
  Some servers read it only when they start, and a new site waits for that restart: restart the web server where the
  control panel can, or ask the host.
- **Every picture sent is refused**: `openpne:check` says so where PHP has no directory to put an upload in. Set
  `upload_tmp_dir` in the host's PHP settings.
- **A command stops with `Killed`**: the host limits how long one may run. Run it again with `nice`
  in front (`nice php artisan openpne:setup`); setup goes on from where it stopped.
- **Setup says setting up the database failed**: put right the cause it shows first and run it
  again. Only where it stops at the same place again, do as it says to start over.
- **Memory or upload sizes too small**: set them in the host's PHP settings (the `php.ini` settings
  of its control panel, where it has them). Where `memory_limit` cannot go above 128M, keep
  `OPENPNE_IMAGE_MAX_SOURCE_PIXELS` at most what `openpne:check` states. Setup runs itself again after writing `.env`, which a
  `php -d` option given to it does not reach.
- **The backup fails later with error 1045, through `mariadb-dump`**: on a MySQL 8 server without
  TLS, that tool can sign in as a `caching_sha2_password` user only once another client has signed
  in since the server started, so on that host the backup works at some times and fails at others,
  and cannot be relied on. A site on SQLite does not meet it.
- **Deleting a post, an image or a member fails with error 1615**: the MySQL server's
  `table_definition_cache` is too small for the databases it holds
  ([runtime.md](internals/runtime.md#table-definition-cache)). Retrying does not help, and the
  setting is the server's, which an account on a shared host cannot change. A site on SQLite does
  not meet it.
- **An archive or a file uploaded by FTP** goes in binary mode: in text mode, `.htaccess` gains line
  endings that `openpne:check` refuses. Running setup again puts `openpne-data/.htaccess` right.
