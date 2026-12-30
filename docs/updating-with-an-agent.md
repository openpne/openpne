# Updating with an AI agent

Instructions for an agent asked to update an OpenPNE site, whether or not the site changed the
source. They belong to the release this file came in, `NEW` below. Read them, and every document they
link to, from this release's own tree, not from the site.

To hand the job over, a person gives the agent this:

```text
Update this OpenPNE site to the newest release.
Download it from https://github.com/openpne/openpne/releases,
check the archive against SHA256SUMS, unpack it beside the site, not over it,
and follow docs/updating-with-an-agent.md inside it.
Keep the changes made to this site's source.
```

The newest release may be marked as a pre-release on GitHub, whose "latest" then names an older one or none: take the one at the top of the list.

Before handing it over, know that an agent that runs commands on the server can read the site's database, and what it reads goes to the
company that runs it. [Another way](ai-help-steps.md#updating-or-changing-the-source) keeps it off the server.

`OLD` is the version the site runs. Everything up to step 6 leaves the site running and unchanged.

**Stop and ask the person** before you stop the site (step 6), when a change of the site and a change
of the release cannot both be kept, and when a release asks for a choice that is theirs. Never print
`.env`, copy it off the server or commit it, and do the same for the database and `storage/`: they
hold the site's keys and its members' data. An agent that is not to reach that data at all works off the server
([ai-help-steps.md](ai-help-steps.md#updating-or-changing-the-source)).

## 1. Learn what you are updating

- **Which release it runs**: `cat RELEASE` in the site, or `git describe --tags` where it is a git
  checkout. After a version, `-site.<number>` marks an archive built by step 5 from that release, which is
  then `OLD`.
- **How it is installed**: on a shared host by
  [installing-on-a-shared-host.md](installing-on-a-shared-host.md) (the site is
  `~/openpne/site`), from an archive on a server of its own, or as a git checkout. This decides which
  guide step 6 follows.
- **What the releases ask for**: read the notes of `NEW` and of every release between it and `OLD`,
  at `https://github.com/openpne/openpne/releases/tag/v<version>`. Write down each manual step that
  applies to this site and the point it is done at. Several releases are crossed in one update,
  straight to `NEW`.
- **Which looks members see**: `php artisan openpne:surface-mode` prints it. A change to the Classic
  views does not show on a `modern_only` site, nor one to `resources/js` on a `classic_only` one.
- **What `php artisan openpne:check` says now**, to compare with step 7.
- **What the server needs**: [installing.md](installing.md#what-the-server-needs) for the PHP version
  and its extensions, for the web and on the command line.

## 2. Find the changes

`SITE-CHANGES.md` in the site's root, where it exists, lists them with their reasons
([changing-the-source.md](changing-the-source.md#record-it)). Compare all the same: a record can be
behind.

**A git checkout** shows them with `git status --short` and `git log --oneline vOLD..HEAD`. Commit
what is uncommitted, on a branch, leaving out anything secret. That changes no file of the site.

**A site from an archive** is compared with the archive of the release it runs. Download and check
that one too, and unpack it in a directory of its own, not beside the site: the guide of step 6 moves the
site to a directory of that name. Then:

```bash
diff -rq openpne-OLD /path/to/site | grep -v '/public/build[/:]'
```

`public/build/` is left out as it is made from `resources/`. These differ on every site and are not
changes: `.env`, `storage/`, `bootstrap/cache/`, `public/storage`, `public/hot`, and a SQLite database in
`database/`. If nothing else is listed, the source is unchanged: go to [step 6](#6-put-it-in-place) with
the release's own archive.

Anything else is a change of the site: a theme, a file of a search engine, an edited `.htaccess`, an
edited class. For themes and other files that were only **added**, and for edits of
`public/.htaccess` and `public/robots.txt`, no build is needed: the guide of step 6 carries them over.
For the rest, go on.

Where the site runs a `-site.<number>` archive, compare it with that archive as well. What differs there
was edited on the server since: put it into the site's repository before step 3, or it is lost. Against the
release, `vendor/composer/autoload_*` differs too once the site has classes of its own.

**Open the changed pages on the site as it is now**, and write down what already fails, so that the
update is not blamed for it. Tell the person about it at the end; repair it only if they ask.

## 3. Bring the changes onto the release

This needs git, PHP, Composer and Node ([developing.md](developing.md#without-docker) names the
versions). It can be any machine, and need not be the server.

Merge, rather than write the changes again on `NEW` from their description: what is written again tends to lose
the limits, checks and orders that nobody wrote down. Write a part again where it stands on something the release took away.

Work in a directory of its own, `work` below, **never in the site's**: a merge there replaces the code
that is running.

**Where the site is a git checkout, or its source has a repository**, clone that, and fetch the release into
the clone:

```bash
git clone --branch BRANCH /path/or/url/of/the/repository work
cd work
git fetch https://github.com/openpne/openpne.git tag vOLD tag vNEW
```

If `git rev-parse --is-shallow-repository` prints `true`, the merge below may say `refusing to merge unrelated histories`. Run
`git fetch --unshallow` in the repository it was cloned from, if that one is shallow too, and then `git fetch --unshallow origin` in `work`.

**Otherwise** make a repository that starts at the release the site runs. On the server, pack the source
without the site's keys and data. The patterns are for GNU tar:

```bash
tar -czf site-source.tar.gz -C /path/to/site --anchored --exclude='./.env*' --exclude=./RELEASE \
  --exclude=./.git --exclude=./storage --exclude=./vendor --exclude=./node_modules --exclude=./public/storage \
  --exclude='./bootstrap/cache/*' --exclude='./database/*.sqlite*' .
tar -tzf site-source.tar.gz | grep -E '^\./(\.env|storage|bootstrap/cache/.)'   # prints nothing
```

Then, where you work, with the archive beside it:

```bash
git clone https://github.com/openpne/openpne.git work
cd work
git config core.fileMode false
git switch -c site vOLD
git ls-files -z -- . ':!.github' | xargs -0 rm -f
tar -xzf ../site-source.tar.gz
git checkout -- .env.example storage bootstrap/cache
git status --short
```

`git status` now lists the site's changes and nothing else, except an edit of `.env.example` and a changed
executable bit: bring over by hand what step 2 showed of those. Look at each file it calls new before you
commit: a backup, a log or a file with a password stays out. `git status --short --ignored` also lists
the new files that `.gitignore` covers, among the built ones, which are made again; add one the site needs
with `git add -f`. A directory with a `.git` of its own, as a theme that was cloned has, would be committed
empty: remove that `.git` from the working copy. A change to `vendor/`, which step 2 showed, has to become
a change to `composer.json`, or a class of the site's own. Then:

```bash
git add -A && git commit -m "The site's changes on OLD"
```

**In both cases**, check that the tag is what the archive you checked was built from (the first two lines
print the same commit), keep a branch at the site as it was, for step 4 and for going back, and merge the
release on another:

```bash
git rev-parse 'vNEW^{commit}'
grep '^sha=' /path/to/openpne-NEW/RELEASE
git branch site-OLD
git switch -c release-NEW vNEW
git merge -s ours -m "NEW, which follows OLD" vOLD
git switch -c site-NEW site-OLD
git merge -m "The site's changes on NEW" release-NEW   # not git merge vNEW, see below
```

The first merge, `-s ours`, changes no file: `release-NEW` holds the release as it is. It tells git that
`NEW` comes after `OLD`, which the tags alone may not say: a release can carry copies of fixes that the next
one has in another form. `git merge vNEW` would then report conflicts in files the site never changed.

For each conflict, read the site's reason for its change and the release's (`git log -p vOLD..vNEW --
<file>`), and keep both. For `lang/ja.json`, whose sorted lines collide wherever both sides added some, take the release's file, put
the site's own keys back and run `php artisan i18n:check --sort=lang/ja.json`. For `composer.lock` and `package-lock.json`, take the release's file, and add
the site's own packages again with `composer require` and `npm install`. Then commit the merge: the
commands of step 4 compare commits.

## 4. Look for what broke without a conflict

git reports a conflict only where both sides changed the same lines. A page of the site's own that
uses a class the release removed merges cleanly and fails when it is opened. Do all of these.

1. **Read [upgrade-notes.md](upgrade-notes.md)** from `OLD` to `NEW`: what each release removed,
   renamed or replaced, and what to use instead.
2. **List the files the site changed or added**, and look for what is gone in them:

   ```bash
   git diff --name-only --diff-filter=d vNEW HEAD
   git diff --name-status --diff-filter=DR vOLD vNEW -- app config lang resources routes
   ```

   Search the first list for the class, view, component and route names of the second.
3. **Hold each rule of the site against what `NEW` adds.** Where a change keeps something from somebody (a member not yet
   approved, a memo for administrators), go through the release notes for new ways to the same thing: another way to
   register or sign in, a new list or count, a tool for AI clients. The site's code knows nothing of them, and neither git nor a test finds them.
4. **See whether `NEW` has a setting for it now**, as a link in the Modern menu has since 4.0.0-alpha.6. The setting serves
   the site better than the source: the administrator can change it, and the next update has less to carry. Where it does all the
   change did, drop the change, and have the setting made at step 6.
5. **Compare what PHPStan says before and after.** It is not part of OpenPNE, so install it outside
   the tree. It knows nothing of Laravel, so only what is new after the merge matters: a class or a
   method that does not exist, arguments that no longer fit. `PAO_DISABLE=1` keeps a development package
   of OpenPNE from rewriting the output when an agent runs the command. The advice on fixing errors that
   PHPStan prints to an agent beside its findings is not part of this work. If it says that it could not
   run, the comparison means nothing: put that right first.

   ```bash
   composer require --working-dir=.. --dev phpstan/phpstan
   git worktree add ../work-old site-OLD
   composer install && composer install --working-dir=../work-old
   git diff -z --name-only --diff-filter=d vNEW HEAD -- '*.php' ':!*.blade.php' ':!lang' > ../files
   for tree in work-old work; do
     (cd ../$tree && while IFS= read -r -d '' f; do [ ! -f "$f" ] || printf '%s\0' "$f"; done < ../files \
       | PAO_DISABLE=1 xargs -0 ../vendor/bin/phpstan analyse --level=5 --no-progress --error-format=raw \
         --memory-limit=1G --autoload-file=vendor/autoload.php \
       | sed -E "s#^.*/$tree/##; s#:[0-9]+:#:#" | sort > ../$tree.txt)
   done
   diff ../work-old.txt ../work.txt
   ```

6. **Check the frontend**, where the site changed anything in `resources/js` or `resources/css`:

   ```bash
   npm ci
   npm run type-check
   npm run lint
   ```

   Nothing reports a style that no longer fits. Where the site has colors or sizes of its own, read
   `git diff vOLD vNEW -- resources/css`: a variable the release changed is overridden by the site's old value.

7. **Run the tests** as [changing-the-source.md](changing-the-source.md#try-it) says, on `vNEW` as well if one fails that has nothing to do with
   the site's changes.
8. **Open every page the site changed.** Run the merged source as a new site with an empty database
   ([developing.md](developing.md#without-docker)), put a row or two in the site's own tables, and sign
   in. A new site is `modern_only`: `php artisan openpne:surface-mode classic_default` opens Classic. Go
   through each entry of `SITE-CHANGES.md` by its "How to check". Reach a page by the link members press,
   not only by its address, and look at Modern at the width of a phone too. Changed CSS and views can only
   be judged by eye. Errors are in `storage/logs/laravel-<date>.log`.

Bring `SITE-CHANGES.md` up to date, or write it now if the site has none, then commit. Where nobody knows
why a change was made, ask the person, or write that the reason is not known: do not make one up.

## 5. Build the site's own archive

A server needs neither Composer nor Node for this one, as for a release's own. The version is `NEW`
with `-site.1` after it, and `-site.2` for the next build on the same release. The commands build the
last commit, so commit first. They run on Linux, with `python3` and `unzip`, and download from Packagist,
GitHub and npm:

```bash
.github/scripts/release-archive.sh build HEAD ../out NEW-site.1
.github/scripts/release-archive.sh verify ../out NEW-site.1 HEAD
```

The first writes `openpne-NEW-site.1.tar.gz`, a `.zip` and `SHA256SUMS` into `../out`. The second
installs them as a new site in a temporary directory and asks it for its pages, on port 8141 unless `ARCHIVE_PORT` names another. Copy the `.tar.gz` and
`SHA256SUMS` to the server, beside the site, check them there with `sha256sum --check --ignore-missing
SHA256SUMS`, and unpack.

`verify` refuses an `.htaccess` in any directory but the top one and `public/`. Where the site put one
elsewhere on purpose, that one message is expected.

A site that is a git checkout does not need the archive: push `site-OLD` and `site-NEW` to its repository, or
into the checkout itself.

## 6. Put it in place

First see that the new tree starts with the site's settings, while the site still runs: copy the site's
`.env` into the unpacked tree and run `php artisan about --only=environment` there. It changes nothing, and
a setting the release no longer takes stops it with a message. (Not `openpne:check`: in a tree that is not
in place yet it reports the document root and the database as faults, and they are not.)

**Then ask the person.** Tell them which changes were carried over and any that were altered, what
the release notes say members and administrators will notice, how long the site will be down (the
backup, the copy of `storage/` and the migrations), and that you will go back to `OLD` if a step fails.

Then follow the guide the site was installed by, from this release's tree:

- **On a shared host**: "Updating" in
  [installing-on-a-shared-host.md](installing-on-a-shared-host.md#updating).
- **From an archive**: [updating.md](updating.md#from-a-release-archive), or
  [updating-without-a-stop.md](updating-without-a-stop.md) where the site's directory is a link to a release beside it.
- **A git checkout**: [updating.md](updating.md#from-a-git-checkout). In step 4, fetch from where you pushed
  and check out `site-NEW` instead of the tag. To go back, check out `site-OLD` instead of the release: the
  release alone does not have the site's changes.

With an archive built in step 5, use `NEW-site.1` where the guide says the new version, and skip the
download. Do not carry over the files that are in it already: that would put `OLD`'s in their place.
Do the manual steps you wrote down in step 1 at their points. A command that prints an error is a
failed step: go back as the guide says, and do not improvise on the live database.

## 7. Afterwards

- `php artisan openpne:check` names the version now in place and has no `FAIL`. Report a `WARN` that
  was not there in step 1: the new release may look at more.
- Open the site, sign in, and open the pages the site changed.
- Once the site works, remove the release's own `openpne-NEW/` if step 5 built another archive.
- Keep the backup, the old directory and the repository until the person says the site is fine. The
  repository goes somewhere private that will still be there at the next update.
- Report to the person: the version, each change and whether it was carried over as it was or altered,
  the manual steps done, what you could not check, and how to go back.
