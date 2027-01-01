# Releasing

A release is a tag `v<version>` (`v2027.01.01`) with a GitHub release. Sites run releases,
not `main`, and move from one to the next ([updating.md](updating.md)), so a release has
to be an update of the one before it. The checks below hold it to that.

The version is the day the release is planned for, `YYYY.MM.DD` with both zeros, in Japan's time. It is
fixed when the branch is cut, and stays when publishing slips by a few days. Another release of a day
that has one adds `.1`, then `.2`. Every version is one of a single line: none is called alpha, beta or
stable, and none is marked as a prerelease on GitHub.

The tag name matters: the checks count a tag as a release only when it starts with `v` and a
digit. A release tagged any other way is invisible to them.

## The release branch

1. **Look for documents the release left behind**, on `main`. A pull request brings the documents of
   its own feature along; what it misses is a sentence about that feature somewhere else.
   - Go through the pull requests since the last tag (`git log --oneline <last tag>..main`; for a branch cut
     earlier, what it holds). For each, ask what changes for whoever runs a site, has changed its source,
     connects an AI or develops OpenPNE, and whether the document they read says so.
   - For each behavior that changed, search for what was said of it before: in `docs/`, the README in both
     languages, `AGENTS.md`, the descriptions of the AI tools (`app/Mcp`), and the installation guide on
     www.openpne.jp.
   - See that the commands, options and `.env` names in the guides exist in the release.

   Put right what is found on `main` before the cut. For what comes onto the branch later, do the same for that change alone.
2. **Bring [upgrade-notes.md](upgrade-notes.md) up to the release** on `main`: a section for
   the version, with what a site's own code may use and this release removed, renamed or replaced.
   `git diff -M --name-status --diff-filter=DR <last tag> main -- app config lang resources routes`
   lists the files; a public method that went or changed its arguments counts too. The paths of
   `.agents/skills/updating-openpne/SKILL.md`, `docs/updating-with-an-agent.md` and the names of the
   release's files stay as they are: the copy of the skill in every installed site leads there.
   In the same commit, `RELEASED_NAMES_OF=<version> php artisan test --filter=ReleasedNamesTest` adds the
   addresses, AI tools, Classic ids and classes, commands and settings the release has to
   `tests/Fixtures/released-names`. From then on, a change that removes one has to say why in its `removed.txt`.
3. **Cut `release/<version>` from `main`** at the commit the release should contain. `main` moves
   on; the branch is what gets reviewed and released. One release is in progress at a time. The
   branch takes changes only through pull requests: cutting it again means deleting it first.
4. **A fix found during review goes to `main` first**, then onto the branch as a copy:
   `git cherry-pick -x <commit on main>`, opened as a pull request against the branch. The
   `(cherry picked from commit …)` line has to survive into the commit that lands. A copy does not
   touch `database/migrations`: a migration added on the branch would run on updated sites in
   another order than on a fresh install. A fix that needs one means cutting the branch again.
5. **While the branch is open, leave `.github/workflows` on `main` alone**, or copy the change to
   the branch as well: a release cannot be drafted across a difference there.

An urgent fix to the last release is the same thing with another starting point: cut
`release/<next version>` from the last release's tag and copy the fix onto it. If a release is
already being reviewed under that version or an earlier one, a release that slipped, rename its branch to
a version after the fix's before you cut the fix's branch: once the fix is out, a lower version cannot be
released, and until then `main` is held to the higher branch alone. Release the fix,
then copy the fix from `main` onto the renamed branch as well (the checks ask for it).

## Draft, then publish

1. **Run the Release workflow** (Actions, "Release", from `main`) with the version and the commit at
   the tip of the branch. It refuses anything but that tip, runs every CI lane on it and the
   whole suite again on MySQL 8.0.17 and 9.7 and MariaDB 10.11.2 and 11.8, which CI otherwise leaves
   out, rehearses the update from the last release on SQLite, MySQL and MariaDB, and audits the dependencies the release ships.
   It also builds the release's archives (`openpne-<version>.tar.gz`, `.zip` and `SHA256SUMS`:
   the tree with its dependencies and the built frontend), installs each where Composer and Node
   fail when called, and updates a site to them from the archives of the last five releases, of 2027.01.01 and of
   the first, as downloaded ([updating.md](updating.md), "From a release archive").
   The draft carries the three files.
   If a copy differs from its original — the fix did not apply as it was — name it in `differs`;
   the run fails until the list matches. `allow_advisories` accepts advisories for one release,
   each named by an id the audit reports for it (`PKSA-…` or `GHSA-…`; `CVE-…` too where Composer's
   report carries one). A package on Composer's malware list cannot be accepted this way, because
   Composer does not install it: a list that is wrong about a package is overruled for that package
   in `composer.json` (`config.policy.malware.ignore`).
2. **Publish the draft** it leaves under Releases, as the latest release, without changing its tag or
   its files, and keeping the `<!-- release: … -->` line when you edit the notes. Publishing creates the tag. A
   check then compares the tag and the attached files with what was drafted. If it fails, the
   last error it reports says what to do: delete the release and the tag and draft again, or, when
   GitHub did not answer, run the check again. A failure that reports no such error is not about
   the release: run the check again. The ruleset on `v*` tags refuses their deletion: set its
   enforcement status to Disabled to delete the tag, then back to Active.
3. Delete the branch.
4. On `main`, move `RELEASED` in `tests/Feature/Migrations/InterruptedMigrationTest.php` up to the last migration the
   release has. Without it every pull request goes on cutting off migrations that can no longer change.

## The container image

Publishing a release also starts the workflow "Docker publish". It checks the release as above, builds the image of
`docker/image` from its commit on amd64 and ARM64, tries each (`tests/image/start.sh`), and then pushes both as
`ghcr.io/openpne/openpne:<version>`, and as `latest` when GitHub shows the release as the latest. When a step fails, nothing is
tagged: run it again. A release from before there was an image gets none.

Every week it does the same for the latest release, since the system inside has security updates in most weeks. The code stays the
release's. The images that Debian and PHP come from are taken by their tag, not by the digest beside it, so both get their patches. The
tags `<version>` and `latest` then name the new image; whoever needs one that never changes names it by its digest. For an update that
should not wait, start the workflow by hand from `main`.

The first image makes the package, which is private until an owner of the organization makes it public in the package's settings on
GitHub, which the organization's settings have to allow. That cannot be taken back. Until then nobody else can pull it.

Deleting a release leaves its image. Once the release before it is the latest again, starting the workflow by hand from `main` moves
`latest` back. The image itself is deleted as a version of the package, which GitHub refuses after 5,000 downloads; only its support
can do it then.

## After publishing

A published release keeps its `<!-- release: … -->` line and the files attached to it as they
are, with none added. The runs for the releases after it read both, and so does the daily CI run:
they download the files, check them against the line, and update a site from them, so a line or a file
that changed stops those runs until it is put right.

Put back what changed. If a file is gone and cannot be put back (the archives are not built the
same twice), remove every file from that release and change `sums=<hash>` in its line to
`sums=none`. It is then read as a release without archives: the runs skip the update from
them, so the update that a site which took that release from its archive makes goes unrehearsed,
and that site can no longer download the archive it runs, which
[updating.md](updating.md) uses to carry its edits to the release's files.

## By hand

When the workflow cannot draft the release, a maintainer can. Nothing is checked on this path
except what is run by hand: `DIFFERS=<commits> .github/scripts/release-validate.sh check <version>
<sha>` checks the branch (after `git fetch --prune --prune-tags origin`), and CI, the update
rehearsal and the audit are not run at all. The body has to carry the line the workflow would
write, or the check after publishing fails:

```bash
gh release create v<version> --target <sha> --draft --title v<version> \
  --notes '<!-- release: tag=v<version> commit=<sha> baseline=<last tag, or none> baseline_commit=<its commit, or none> sums=none -->'
```

A release made by hand has no archives: only the workflow builds and checks them, and `sums=none`
says so (the check after publishing refuses any file attached to it). A site installed from an
archive cannot move to such a release; it waits for the next one the workflow drafts.
