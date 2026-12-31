# Updating without stopping the site

Members can go on reading and writing while a release from its archive takes the place of the last one. It needs
the site's directories arranged another way, once. [updating.md](updating.md) is the usual update: it stops the site
for some minutes, or [lets it be read only](updating.md#keeping-the-site-open-for-reading), and needs none of this.

It works for some updates and not for others: a release can carry a change of the database that no site stays open
through. A command says which it is, before anything is changed.

What it costs: the backup is of the moment it was taken, so going back to it later loses what members
wrote since. A database change also makes the site slower while it runs, the more so the more it holds.

## What it needs

- 4.0.0-alpha.6 or newer in place. The update from an older one always needs a stop.
- A release from its archive, on a server you administer, as in [installing.md](installing.md). A git checkout
  changes the code the site is running.
- The database on MySQL or MariaDB, or an SQLite file outside the release's directory, as in the guide.
- With PHP-FPM, a reload that lets the requests under way end. By default it cuts them off, and those members get an error.
  In `/etc/php/8.5/fpm/php-fpm.conf`, under `[global]`, then `sudo systemctl restart php8.5-fpm`:

  ```ini
  process_control_timeout = 30s
  ```

  Apache with `mod_php` waits for them by itself.

The names are those of [updating.md](updating.md#from-a-release-archive): the site is `/srv/openpne/site`, runs `OLD` and moves
to `NEW`. The commands without `sudo` are the site user's.

## Arranging the directories, once

Each release keeps a directory of its own, and `site` becomes a link to the one in use. What belongs to the site
rather than to the release lies beside them:

```
/srv/openpne/site                a link to openpne-OLD
/srv/openpne/openpne-OLD/        the release
/srv/openpne/storage/            the site's, linked from each release
/srv/openpne/.env                the site's, linked from each release
/srv/openpne/database.sqlite     the database, when it is SQLite
```

Swapping whole directories under an open site, as the usual steps do under a stopped one, does not do: a request
under way then meets files of both releases.

This stops the site for a moment, so that no request runs while the site's directory, its `storage/` and its `.env` are
being moved. Stop the worker and cron's lines as in [step 1](updating.md#steps) of the usual update, then:

```bash
cd /srv/openpne/site
php artisan down --render="errors::503"
sleep 30      # for the requests already under way
php artisan config:clear
php artisan route:clear
php artisan view:clear
php artisan event:clear
cd /srv/openpne
mv site openpne-OLD
mv openpne-OLD/storage openpne-OLD/.env .
ln -s ../storage openpne-OLD/storage
ln -s ../.env openpne-OLD/.env
ln -s openpne-OLD site
cd site
php artisan optimize
```

Reload PHP and start the worker, as in step 8 there, and then:

```bash
cd /srv/openpne/site
php artisan up
php artisan openpne:check
```

From here on, update by this page. The usual steps move `site` as a directory, which it no longer is.

## Each update

1. **Get the release ready**, as [updating.md](updating.md#get-the-release-ready) says. There, copying `.env` brings the
   link along, so a setting written in `openpne-NEW/.env` is the running site's too. Give it the site's `storage/`:

   ```bash
   cd /srv/openpne
   rm -rf openpne-NEW/storage
   ln -s ../storage openpne-NEW/storage
   ```

2. **Ask whether the site can stay open.** This changes nothing:

   ```bash
   cd /srv/openpne/openpne-NEW
   php artisan openpne:migrate-before-switch --check
   ```

   If it says that the update needs the site down, go on with
   [the same steps with a stop](#when-the-update-needs-the-site-down).

3. **Back up** the database, by the commands of [step 2](updating.md#steps) there. For SQLite, run
   `openpne:backup-sqlite` in `/srv/openpne/site`. Both take a whole copy of an open site.

4. **Make the database ready for both releases**, and build the new one's caches. The old release goes on serving
   the site:

   ```bash
   cd /srv/openpne/openpne-NEW
   php artisan openpne:migrate-before-switch
   php artisan optimize
   ```

5. **Switch**, and load the new code. With `mod_php`, reload `apache2` instead. The last line is for a worker that
   systemd keeps:

   ```bash
   cd /srv/openpne
   ln -s openpne-NEW site.new
   mv -T site.new site
   sudo systemctl reload php8.5-fpm
   sudo systemctl restart openpne-worker
   ```

6. **Finish**, once nothing of the old release runs: its last requests, and a queue run that cron had started.

   ```bash
   sleep 30
   cd /srv/openpne/site
   php artisan migrate --force
   php artisan view:clear
   php artisan optimize
   php artisan openpne:check
   ```

   `Nothing to migrate` is a usual answer: few releases leave something for this step.

Keep `openpne-OLD` and the backup until you are sure of the new release.

### When the update needs the site down

Stop the site and the worker as in [step 1](updating.md#steps) of the usual update, and back up as in step 3 above. Leave out step 4, do steps
5 and 6 with the worker still stopped, then start it and run `php artisan up`.

### Going back

- **Before `migrate` in step 6**, or when it said `Nothing to migrate`: the old release still runs on the database, and nothing members
  wrote is lost. What only the new release has, such as a kind of post, is not shown.

  ```bash
  cd /srv/openpne
  ln -s openpne-OLD site.new
  mv -T site.new site
  sudo systemctl reload php8.5-fpm
  sudo systemctl restart openpne-worker
  ```

- **After it ran something**: stop the site, put the backup back as [step 3](updating.md#if-a-step-fails) of "If a step fails" says, and
  then the link as above.
