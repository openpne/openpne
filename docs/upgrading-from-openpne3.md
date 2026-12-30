# Upgrading from OpenPNE 3

OpenPNE 2027.01.01 is the last release that reads an OpenPNE 3 database. A site moves in two steps:
from OpenPNE 3 to 2027.01.01, then from 2027.01.01 to the newest release by an ordinary update. Both
can be done on the same day, before anyone uses the new site.

Members and their profiles, diaries, groups (OpenPNE 3's communities), messages, files and the site's own
settings are carried. The guide in step 1 says what is not.

## Before you start

- **The server needs what both releases need.** For 2027.01.01 that is PHP 8.5 or 8.6 and MySQL 8.0.17 or
  later; it does not read OpenPNE 3 into MariaDB or SQLite. For the newest release, see
  [What the server needs](installing.md#what-the-server-needs). A site can
  [change its database engine](changing-database-engine.md) after it is on the newest release.
- **OpenPNE 3 has to be core 3.6 or later**, with its files kept in the database, which is its default.
- **Stay on 2027.01.01 until its `openpne:verify-upgrade` passes.** The newest release has none of the
  commands that run, resume or verify an upgrade, so one left halfway is finished only on 2027.01.01. If
  a site that nobody uses yet has been updated too early, start again from a fresh database and the same dump.
- **Changes to the source** that the site will carry are made on the newest release, not on 2027.01.01.

## 1. Move the data to 2027.01.01

Download and check the archive, as the site user:

```bash
curl -LO https://github.com/openpne/openpne/releases/download/v2027.01.01/openpne-2027.01.01.tar.gz
curl -LO https://github.com/openpne/openpne/releases/download/v2027.01.01/SHA256SUMS
sha256sum --check --ignore-missing SHA256SUMS
```

Then follow the guide of that release, not this page:
[Upgrading from OpenPNE 3, in 2027.01.01](https://github.com/openpne/openpne/blob/v2027.01.01/docs/upgrading-from-openpne3.md).
The archive holds the same file under `docs/`, beside the installation guide it refers to. It has you rehearse
against a dump while OpenPNE 3 keeps serving, and then repeat the run as the cutover.

In the rehearsal, go to the end of its stage 5 (*Verify before switching over*) and then do step 2 below, so
that the update is rehearsed too.

The cutover (its stage 6) runs on 2027.01.01 again, so put that release back first. From an archive, the update
has left it beside the site, as the `openpne-OLD` of [updating.md](updating.md):

```bash
cd /srv/openpne
mv site openpne-rehearsed
mv openpne-2027.01.01 site
cat site/RELEASE                 # has to name 2027.01.01
```

However the site is installed, `php artisan list openpne` has to show `openpne:upgrade-from-3` before OpenPNE 3 stops
taking writes. `openpne-rehearsed` holds the site's keys: remove it once the site is open.

Stop before *Point traffic at the new site*. By then the final dump is in,
`openpne:verify-upgrade` has passed, and the administrators and the settings are in place.

## 2. Update to the newest release

Do an ordinary update, straight to the newest release, by [updating.md](updating.md), or by
[the shared host's guide](installing-on-a-shared-host.md#updating) on a shared host. Its backup is worth
taking here too: it is the way back to a verified 2027.01.01. OpenPNE 3's tables in the same
database do not get in the way.

Read the notes of the releases in between for a manual step, as for any update.

## 3. Open the site

Sign in as a member with the password from OpenPNE 3, and look at a diary with pictures, a group and the
messages. Then point traffic at the new site, which is the last step of the cutover in the guide of 2027.01.01.

What that guide says for afterwards holds on the newest release: indexing the hashtags
(`openpne:timeline-backfill-hashtags`), making the pictures ahead of time (`openpne:image-cache warm`), and
removing OpenPNE 3's tables, which hold old password hashes. Those tables are what `openpne:verify-upgrade` reads, so
drop them only once you are satisfied with the result. A screen it names may have moved since; the search box
of the admin panel finds it.

## If something goes wrong

Until traffic is on the new site, OpenPNE 3 is untouched: drop the new database and start again.

2027.01.01 gets no routine fixes. If a grave fault is found in the upgrade, this page will say what to do about
it, so read it on [`main`](https://github.com/openpne/openpne/blob/main/docs/upgrading-from-openpne3.md)
before the cutover. Please [report](https://github.com/openpne/openpne/issues) one you find, without members' data in it.
