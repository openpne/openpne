# Upgrading from OpenPNE 3

Migrates one OpenPNE 3 site's data into a fresh install: members and their profiles,
diaries, groups, messages, files, and the site's own settings. In this guide OpenPNE 3 is always
called that: OpenPNE alone, or the new site, is the one you are moving to.

You will do this twice. First as a **rehearsal** against a dump, while OpenPNE 3 keeps serving — that
is where you find out what your source needs fixed, and you can repeat it as often as you need. Then as the
**cutover** (stage 6), against a source no one is writing to any more. The rehearsal is not the
migration: anything members write to OpenPNE 3 after you take its dump is not in that dump.

Two words this document uses in a specific way:

- **the source** — the restored copy of your OpenPNE 3 database that the upgrade reads. Never the
  database your live OpenPNE 3 site is serving from.
- **a step** — the upgrade copies the data table by table, and each of those units is a step. The
  commands name them in their output (`FileUpgrade`, `MemberUpgrade`, …). The numbered *stages*
  below are this document's own; they are not the same thing.

Read [Requirements](#requirements) before dumping anything — some of them decide whether the upgrade
can run at all, and one decides how to take the dump.

## Requirements

- **MySQL 8.0.17 or later**, for both the source and the target. The upgrade is a set-based `INSERT...SELECT` over
  the OpenPNE 3 DDL; it does not run on SQLite. (An upgraded site is not obliged to stay on MySQL,
  but [changing engine](changing-database-engine.md), to MariaDB for one, is a separate operation, done once
  the upgrade is [verified](#5-verify-before-switching-over): verifying reads the OpenPNE 3 tables, which are not copied.)
- **OpenPNE 3 core 3.6.x or newer.** An older source is missing tables and columns the upgrade
  reads. It refuses to start and names each one rather than failing partway through.
- **Plugins no older than** opDiaryPlugin 1.1.1, opMessagePlugin 0.8.2, opCommunityTopicPlugin 1.0.0
  and opLikePlugin 0.9.0, where installed. An older one lacks a table the upgrade reads; it refuses to
  start and names it. A plugin the site never had is no problem.
- **Database file storage** (OpenPNE 3's default), where every uploaded file has its bytes in a
  `file_bin` row. A site converted to filesystem storage is not supported: the upgrade refuses to
  run while a `file` row has no `file_bin` row or vice versa, instead of migrating file metadata
  without the bytes, and names the ids on either side so you can restore a complete dump or delete
  them in the source.
- **A schema-and-data dump** — `mysqldump` of the OpenPNE 3 database as it writes one by default,
  `DROP TABLE` statements included. A data-only dump (`--no-create-info`) carries nothing to create
  the source tables from, and the target has no OpenPNE 3 tables of its own to receive the rows.
- The OpenPNE 3 tables must be readable from the new site's own database connection — restored into the
  same database, or into another database on the same MySQL instance.
- For the prefixed and separate-database layouts in stage 2, the database user additionally needs to
  drop a foreign key on the source's `file_bin` and rename that table. Check this during the
  rehearsal; a privilege error is a bad thing to meet mid-cutover.

## 1. Install OpenPNE on a fresh database

Install it the ordinary way — on a server by [installing.md](installing.md), or on your own machine
[with Docker](developing.md) or [without](developing.md#without-docker) — with one thing
set before you start it: `.env` must point at a **fresh, empty MySQL database**, not the SQLite
default. These are the settings the rest of this
document refers to as `DB_*`:

```dotenv
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=openpne_new
DB_USERNAME=openpne
DB_PASSWORD=your-password
```

Set two more lines in the same pass:

```dotenv
APP_URL=https://sns.example.com
APP_TIMEZONE=Asia/Tokyo
```

- `APP_URL` is the address the site will have after the cutover, in the rehearsal too: the upgrade
  stores links that start with it.
- `APP_TIMEZONE` is the time zone OpenPNE 3 ran in. OpenPNE 3 stored its times in that zone and the
  upgrade reads them in this one to store them in UTC, so under another value (`.env.example` has `UTC`)
  the migrated posts are hours off, and a later change does not correct them. The dry run shows the value as `Site timezone`.

Set the `MAIL_*` lines too. With `MAIL_FROM_ADDRESS` set, OpenPNE sends every mail
from that address and puts the administrator's address in Reply-To; left at the placeholder, it sends
from the administrator's address as OpenPNE 3 did.

Check what the server is before creating anything on it:

```console
$ mysql -h 127.0.0.1 -u openpne -p -e 'SELECT VERSION()'
```

The answer has to be 8.0.17 or later without `MariaDB` in it. The upgrade does not run on MariaDB, and
there `php artisan migrate` can stop partway with `DB_CONNECTION=mysql`, leaving tables behind.

Create the file first (`cp .env.example .env`) and edit it, then install — but create the schema
with `php artisan migrate` alone, **not `openpne:install`**: the install command also seeds the
navigation, gadgets, profile fields and banner slots of a new site, and the upgrade brings those from
OpenPNE 3 and refuses a schema that already holds them (`--force-restart` empties it if it happens).
The first container start with the Docker setup runs the migrations itself, after installing
dependencies and generating `APP_KEY`; on the host, run `php artisan migrate`. Invite no
administrator either: OpenPNE 3's administrators do not come with the data, and the role is given to
a migrated member after the run ([stage 4](#4-run-the-upgrade)).

On a server set up by [installing.md](installing.md), that makes its step 3
`php artisan key:generate`, `php artisan migrate --force` and `php artisan passport:keys`, and
leaves out its step 9: the members arrive with the data as well, and the role comes after the run. Its steps 4 to 7 (the web server, HTTPS, background work,
mail) are as written there, and have to be in place before the site is opened to members; so is its
optional step 8, push notifications, if you take it.

Compose ships no database of its own, so with Docker `DB_HOST` has to name a MySQL server the
*container* can reach: `127.0.0.1` there means the container itself, not your machine.

**Where to run the commands.** Every `php artisan …` below runs from the application root, on the
machine holding that `.env`, as the user the site runs as (a command run as another leaves files
the site cannot write to). With the Docker setup, prefix them:
`docker compose exec app php artisan …`.

## 2. Restore the OpenPNE 3 dump

```console
$ mysql -u openpne -p openpne_new < openpne3-dump.sql
```

`file_bin` is the one table OpenPNE 3 and the new site both have, and restoring over the new site's empty
one is exactly what should happen. That table holds the uploaded files' bytes — commonly gigabytes —
and the upgrade never copies them: it re-points them at the new `files` table, which is a bookkeeping
change no matter how large the table is. What arrives with the dump stays where it lands.

That works because `mysqldump` drops each table before recreating it. Restoring into the same
database from a dump taken with `--skip-add-drop-table` will collide on `file_bin` instead: drop
the new site's empty one first, or restore before creating the schema in stage 1 — `migrate` leaves a
`file_bin` alone when it is already there. The layouts below sidestep this by keeping the source's
tables under their own names.

Where you restore it decides an option you will pass to `openpne:upgrade-from-3` and
`openpne:verify-upgrade`:

| Source layout | Option | |
|---|---|---|
| Same database as the new site | *(none needed)* | The default. Nothing else collides — `file_bin` is the only shared name. |
| Same database, prefixed tables | `--source-prefix=op3_` | Use the prefix your dump actually has. |
| Another database, same MySQL server | `--source-database=openpne3` | For a customised source whose table names would clash. |

Both take it the same way, and both need it — each has to find the source the same way the other
did:

```console
$ php artisan openpne:upgrade-from-3 --dry-run --source-database=openpne3
```

The two non-default layouts also **consume the source's `file_bin`**: that table is moved onto
the new site's rather than copied, so the bytes leave the source entirely.

## 3. Dry-run, and read the report

```console
$ php artisan openpne:upgrade-from-3 --dry-run
```

Writes nothing to your data; it only asks MySQL to count the larger source tables again
(`ANALYZE TABLE`), without which the check can take hours after a restore. It prints the SQL each step would run, and — the part worth reading — what its
**preflight** found: a read-only inspection of your source that runs before anything is written.

The lines to act on start with one of these words, apart from the unprefixed instructions a
first completion ends with (warming the pictures: §5; the surface switch, the tab icon, the Modern
home, what a joined community opens and the home notice: "What the upgrade changed"); the rest is the
`Site timezone` line to check, a line saying that the checks have begun (nothing follows it until they are
done, minutes later on a large site), the dry run's `PLAN` lines and their SQL, progress, `Reset:` under
`--force-restart`, and the closing `Finished in …`:

| Line | Meaning |
|---|---|
| `ERROR …` | The source cannot be migrated as it is, or the upgrade records are ones this version cannot resume; nothing is written. Exit code 1. |
| `WARN …` | Never stops the run; the code says what happened to the row (the table below). Exit code 0 on its own. |
| `ENV_HINT KEY=value` | A line to put in `.env` to keep an OpenPNE 3 setting the database does not carry. |
| `Aborted: …` | Why nothing ran: a failed preflight, or upgrade records this version cannot resume. Exit code 1. |
| `RUN <step>` / `DONE <step>: … (1.2s)` / `SKIP <step>: …` | One step, with how long it took, or why it was skipped (already completed on a re-run). |
| `FAIL <step>: …` | The step that stopped the run, on one line; the run exits 1 and a re-run resumes here. The whole exception follows under `-v`, and is in the log either way. |
| `NOTE …` | Something to look at once the upgrade is done. |

`--json` prints the same report as one JSON document instead — on failure too, with the exit
code unchanged, even under `-q` — for a script that migrates many sites. `-v` prints the exception
after the document, on the same stream, so a script parsing stdout must not pass `-v`.

**`ERROR` aborts the run**, before anything is written. These are states the upgrade cannot survive,
among them:
a required table or column missing (an older or customised OpenPNE 3), a plugin whose tables are
only partly present, files whose bytes are missing, two mail translations that would land on the same
template and locale, content tied to a member who never finished registering (see
[Members who never finished registering](#members-who-never-finished-registering)),
a timeline post whose audience flag is not one OpenPNE 3 could write, an activity with more than 255
attached files, a file that two records point at (OpenPNE gives a file one owner, so one
record's readers would see it from the other's page), a member who liked one post, talk message,
diary or comment twice (OpenPNE keeps one 👍 per member), or a date column holding `0000-00-00`
(or a zero month or day) on a row the upgrade copies — MySQL's strict mode, which OpenPNE runs
under, refuses the value, so the line names the table, the column, the count and the first ids;
set a real time there (or NULL where the column allows it). Fix the source and dry-run again.
Some are about the new site instead. A `navigations`, `gadgets`, `profiles`, `banners` or
`members` table that already holds rows, from `openpne:install`, a registration or a visit to the
admin Banner page, or an administrator invite from `openpne:admin:invite` that nobody has used:
restore the empty schema, or rerun with `--force-restart`, which also signs everyone out and
removes what belonged to the members it replaces: passkeys, MCP connections and API tokens,
notifications and browser push subscriptions, and pending email changes and password
resets. It also removes the front page's past issues, and what was set on the new site since
([Running it again](#running-it-again-loses-what-was-set-after-the-upgrade)). That run, not the dry run, refuses
before it removes anything with a `SESSION_DRIVER` other than `database` (the default), whose
sessions it cannot remove: empty that store yourself, then rerun with `SESSION_DRIVER=database`. Under
`--source-prefix` or `--source-database`, a `file_bin` of the new site that already holds rows:
`--force-restart` leaves `file_bin` alone, so start again from a fresh database (stages 1 and 2).
One is about an earlier run: upgrade records this version cannot resume, which
[§4](#4-run-the-upgrade) explains.

**`WARN` never stops the run**; its code says what happened to the row. Each line is
`WARN <code>: …`, and the JSON entry carries the `code`, its `category` and a `count` in the
code's own unit (rows, threads, files, likes — never add counts across codes). The categories:
`dropped` — the source value (or a whole absent table) is not copied; `rewritten` — carried, changed on the way;
`review` — carried, but you may need to act; `env` — a `.env` line keeps it; `unknown` — source
data the upgrade does not recognise, not carried.

| Code | What it means |
|---|---|
| `W-UNKNOWN-NAME` | A `name` the upgrade does not recognise, with a row count; names in `member_config` / `community_config` that differ only in a trailing number are reported once as a family. A third-party plugin or a local customisation put it there. OpenPNE has no home for it, so those rows are not migrated. |
| `W-ABSENT-PLUGIN` | A plugin's tables are not in the source at all: its step migrates nothing. |
| `W-NAVIGATION-HIDDEN` | Menu items that lead to a page OpenPNE does not have, such as one of a plugin with no counterpart, with their ids and addresses. They migrate, and are not shown. Point them at another page, or remove them, on the admin panel after the upgrade. |
| `W-PROFILE-ANSWER-UNFIT` | Profile answers given before an administrator changed the input type of the field, with the field names. OpenPNE 3 went on showing them as they were; here a text that is none of the options is not shown, and of several choices in a field that takes one only the first is kept. An answer that fits the new type, or that becomes a text, migrates and is not counted. To keep them all, set the input type back in OpenPNE 3 before the upgrade. |
| `W-PLUGIN-NOT-COPIED` | What a published plugin with no OpenPNE counterpart kept (albums, favorites, friend introductions, footprints, OpenSocial applications), with the tables and their rows. Not migrated. An album's photo files do arrive, with no owner and shown to nobody, and `openpne:prune-ownerless-files` deletes them: let members save their albums while OpenPNE 3 is still up. |
| `W-AUTHOR-MISSING` | Diary comments, topics, events, their comments, or messages naming a member the source does not hold, counted per column. A site converted from OpenPNE 2 keeps what a withdrawn member wrote this way. Each is migrated without a name, as OpenPNE 3 shows it. If nobody withdrew, the dump is incomplete: restore the whole one first. |
| `W-ORPHAN-ROW` | Rows whose diary, topic, event, community, message or file is gone, counted per table with some ids: tables an old plugin created without foreign keys, or a site converted from OpenPNE 2, hold them. OpenPNE 3 has nowhere to show them and they are not migrated; a post whose picture file is missing is migrated without that picture. If the site showed what they belong to, the dump is incomplete: restore the whole one first. |
| `W-EMOJI-NO-ROOM` | After the copy, long posts that keep their carrier-emoji codes such as `[i:1]`, because with emoji in their place the text would no longer fit. Nothing is lost. |
| `W-SETTING-IN-ENV` / `W-SETTING-UNREADABLE` | `image_max_filesize` lives in `.env` here; the `ENV_HINT` line gives the value, or the size could not be read and you set it yourself. |
| `W-SETTING-NULL` | An `sns_config` row with a NULL value: OpenPNE 3 read its default there, and OpenPNE keeps its own (or OpenPNE 3's, where the two differ — the message says which). |
| `W-SETTING-IGNORED-BY-PLUGIN` | `is_allow_post_activity` is off, but the `plugin` table shows `opTimelinePlugin` enabled. That plugin's own timeline screens and API did not read the setting (only its feature-phone screens did), so the row is not copied and posting starts on. The table keeps the row after the plugin is removed from disk, and a removed plugin left the setting in force: if it had been removed, or members should not post, switch posting off on *Settings → Timeline settings*. |
| `W-SETTING-PLUGIN-UNRECORDED` | `is_allow_post_activity` is off and is copied, but the `plugin` table has no row for `opTimelinePlugin`, so whether the plugin ran is not known (OpenPNE 3 enabled a plugin without a row only if it was installed and its config file did not switch it off). If it ran, members could post on its timeline: switch posting back on in *Settings → Timeline settings*. |
| `W-REGISTRATION-UNREADABLE` | `enable_registration` holds something other than `0`–`3` or NULL, or the invite mode something other than `0`–`2`, NULL or empty, or the mail-address login (`opAuthMailAddressPlugin`) was switched off so its invite mode is not the one the site used. The invite mode is not read once `enable_registration` or the mail-address login has decided. Registration starts at the narrower reading (*Registration closed* or *Admin invite only*); check it on *Settings → Registration settings*. |
| `W-MAIL-BROKEN` / `W-MAIL-DEGRADED` | A mail template that does not render: broken means the mail cannot be sent until the template is fixed; degraded means it sends with the failing reference as empty text. An admin customised it into something OpenPNE cannot render, or it links through an OpenPNE 3 address that no longer exists. |
| `W-MAIL-INERT-LOCALE` | A mail translation in a locale OpenPNE never reads. It migrates but is never sent: OpenPNE sends each recipient `ja` or `en`. |
| `W-ACTIVITY-DEEP-REPLY` / `W-ACTIVITY-UNRESOLVABLE-REPLY` | Timeline replies answering another reply, or nested deeper than 4. OpenPNE threads are one level deep. A reply to a reply is attached to the thread's first post (where OpenPNE 3 showed it too); one nested deeper than 4 is not migrated — point its `in_reply_to_activity_id` at the first post in the source to carry it. |
| `W-ACTIVITY-DANGLING-REPLY` | Timeline replies whose parent row is missing: an incomplete dump (OpenPNE 3 deletes a reply with its parent). Each is migrated as a post of its own. |
| `W-ACTIVITY-ORPHAN-GROUP-THREAD` / `W-ACTIVITY-NON-MEMBERS-GROUP-THREAD` | Community timeline threads whose community is gone, or that were not posted to every member. Not migrated: a group's talk belongs to a group, and holds no per-message audience. The friends-only and private community posts OpenPNE 3 allowed have nowhere to land. |
| `W-ACTIVITY-OTHER-SCOPE` / `W-ACTIVITY-CROSS-SCOPE-REPLY` | Timeline threads scoped to something other than a community (not migrated), or replies scoped differently from their thread (a thread lands where its first post does). |
| `W-ACTIVITY-URI-ONLY-IMAGE` | Activity images held only as a URL. OpenPNE keeps an image as a file, so these are not migrated. |
| `W-LIKE-UNMIGRATED-ACTIVITY` | Likes (`opLikePlugin`) on activities that are not migrated. A like lands where its activity does; one on an activity left behind is left behind with it. |
| `W-LIKE-GONE-TARGET` | Likes on a diary, diary comment, topic comment or event comment that no longer exists, counted per kind. Nothing to land on. |
| `W-LIKE-UNINSTALLED-TARGET` | Likes on a kind of record whose plugin this source does not have, counted per kind. Nothing to land on. |
| `W-LIKE-UNKNOWN-TABLE` | Likes under a `foreign_table` letter opLikePlugin never writes. A third-party plugin or a local customisation put them there; not migrated. |
| `W-ACTIVITY-TEMPLATE-RENDERED` / `W-ACTIVITY-TEMPLATE-DROPPED` / `W-ACTIVITY-TEMPLATE-UNKNOWN` | Template activities (`diary` / `community_topic` / `community_event`), with where they land. The lines OpenPNE 3 wrote when a diary, topic or event was created. They are rewritten into the OpenPNE wording, in the site's locale, with a link to the record; one in a thread that is not migrated goes with it; a template OpenPNE does not know keeps its stored text. |
| `W-ACTIVITY-TEMPLATE-KEPT-UNKNOWN` / `W-ACTIVITY-TEMPLATE-KEPT-BAD-PARAMS` / `W-ACTIVITY-TEMPLATE-KEPT-NO-LINK` / `W-ACTIVITY-TEMPLATE-KEPT-UNFIT` | After the copy, template rows whose line could not be rendered keep their stored text, counted by reason: a template OpenPNE does not know, parameters that are not what OpenPNE 3 wrote, a link that names no OpenPNE page, or a link alone longer than the body allows. |
| `W-ADMIN-REQUEST-EARLIER-ADMIN` | Communities whose pending admin hand-over row is older than every `admin` row, which suggests an admin who has since left made it (the line gives some community ids). OpenPNE 3 does not record who made a request, so this goes by row order, which does not hold for a request pending since before OpenPNE 3.3.1. It is not carried, so accepting it cannot demote the admin who took over; the current admin can make the request again. See [Admin hand-over](#what-the-upgrade-changed). |
| `W-FRIEND-ONE-WAY` | Friendships OpenPNE 3 holds from one side only (the line gives some pairs of member ids), left by a request cut short while it saved or ended a friendship. Which of the two it was is not recorded, so they are not carried; the two can become friends again on the new site. To carry one, make `is_friend` 1 on both of their `member_relationship` rows before the upgrade. |
| `W-UPLOAD-OWNERLESS` | Upload-plugin files whose member or community the upgrade does not carry. They arrive with no owner, so their `/f/show` links answer 404; delete them in the source, or afterwards with `php artisan openpne:prune-ownerless-files` (`--dry-run` first) or in the admin file list. |
| `W-TIMELINE-OFF-WITH-POSTS` | `opTimelinePlugin` is disabled and the site placed neither an activity box nor a link to an activity page, so the timeline comes up switched off, with this many posts behind it. Nothing is lost: if members still read or wrote activities, switch it on under *Settings → Feature settings*. |
| `W-TIMELINE-PLUGIN-GADGET` | Timeline gadgets of a disabled `opTimelinePlugin`, on a site whose timeline stays on for OpenPNE 3's own activity. OpenPNE 3 did not show them, so they are not copied; place one again on the gadget settings page if you want it. |
| `W-SMARTPHONE-FREE-AREA` | Free areas with content on the smartphone layout's footer, login, profile or community screens (the line gives how many on each, and their ids). They are not copied, and phones get the Modern screens. Copy the HTML out of OpenPNE 3 while it is still up, and see [stage 6](#6-cutover) for where it can go. |
| `W-MEMBER-EMAIL-WHITESPACE` | Members whose email has whitespace at either end. OpenPNE trims what is typed, so they cannot sign in nor reset the password. The value migrates as it is: trim it in the source, or afterwards give the trimmed address with `openpne:member:change-email <id> <address>`. |
| `W-ADMIN-USER-NOT-COPIED` | OpenPNE 3's administrator accounts (`admin_user`). None is copied: an administrator in OpenPNE is a member holding the role, which [stage 4](#4-run-the-upgrade) gives after the run. |
| `W-MEMBER-EMAIL-NON-ASCII` | Members whose email has a character outside printable ASCII: a non-ASCII letter, a control character or a space inside it. A browser's email field refuses such a character before the `@`, so that member may not sign in or reset the password from a browser; a domain in Japanese or accented letters does not stop them; OpenPNE takes only ASCII addresses when one is entered, and on MySQL the stored address may hold an ASCII one it compares equal to ([identifiers](internals/text-comparison.md#identifiers)). The value migrates as it is: replace it with an ASCII address the member reads, with `openpne:member:change-email <id> <address>`. |
| `W-MEMBER-EMAIL-UNDELIVERABLE` | Members whose email is printable ASCII but not an address mail can be sent to, such as one with no `@` or with a comma. The password reset form refuses them all, the mailer nearly all, and a browser's email field most of them, so such a member may not sign in from a browser. The value migrates as it is: replace it with an address the member reads, with `openpne:member:change-email <id> <address>`. An old mobile address with two dots in a row, or a dot at either end of the part before the `@`, is not counted: its member signs in and resets the password as others do, and mail goes to it with that part in quotes, which the receiving server has to take ([recipient addresses](internals/notifications.md#recipient-addresses)). |
| `W-MEMBER-NO-EMAIL` | Members the upgrade carries whose PC and mobile addresses are both missing or blank (one who signed up through OpenID, say). They migrate with no email, so they can neither sign in nor reset the password: set an address the member reads with `openpne:member:change-email <id> <address>`. |
| `W-MEMBER-MOBILE-ADDRESS` | Members with a PC address and a different mobile address. OpenPNE 3 took either at the login; only the PC address is copied, so one who typed the mobile address is told that the address or password is wrong. Tell them before the cutover ([stage 6](#6-cutover)), and to correct a PC address they no longer read while OpenPNE 3 is still up. |
| `W-HOME-NOTICE-NOT-COPIED` | Information boxes on the home that the Modern home notice does not carry: one in the side, center or bottom area, or in an area the home layout does not show (the line says which). Classic shows them as it did. Write what Modern members should see on the Site look settings page. |
| `W-HOME-NOTICE-TOO-LARGE` | The boxes the Modern home notice is copied from (the line says which) are longer than it holds, so nothing was copied; write a shorter notice on the Site look settings page. |
| `W-HOME-NOTICE-FROM-SMARTPHONE` | The Modern home notice was copied from the smartphone home's free areas and information boxes, what phones showed in OpenPNE 3, not from the information boxes at the top of the PC home (the line names both). Classic still shows the PC ones; add to the notice on the Site look settings page anything from them that Modern members should read. |
| `W-HOME-NOTICE-MARKUP-DROPPED` | Reported while the Modern home notice is blank, whether or not one is copied: smartphone home boxes holding markup Markdown cannot express (the line lists it for each box): a copied box loses it, and it goes with the whole box where the box converts to nothing (a script alone, say) or is not copied (none of the boxes showing text or an image, or all of them together being too large, which `W-HOME-NOTICE-TOO-LARGE` also reports). OpenPNE keeps no copy of their HTML, so check the notice on the Site look settings page. |
| `W-THEME-UNKNOWN-PACKAGE` / `W-THEME-MISSING-PACKAGE` | The skin OpenPNE 3 showed cannot be reproduced yet: the site wore the first package on its disk (which the run cannot see), or `Theme_used` names a package not under `public/opSkinThemePlugin`. The default skin shows until the package is copied in and chosen (see [Bringing an OpenPNE 3 theme](#bringing-an-openpne-3-theme)). |

The mail-template warnings say which kind each one is, because it changes what happens after the
cutover. A template OpenPNE cannot parse, one using something it does not allow, or one linking to
an address that cannot be mapped means the mail **fails instead of sending** until someone fixes it.
A missing variable is milder: the mail sends with that piece of text empty.

**Where you fix them decides whether the fix survives.** Editing the template in **OpenPNE 3**, in
its own notification mail editor, puts the fix in the final dump — so it arrives already working at
the cutover. Editing it in the **new site's** admin panel (*Settings → Mail template settings*) only changes
the database in front of you, and a rehearsal database is thrown away: the cutover restores a fresh
dump into a fresh one. So either port the fix back to OpenPNE 3, or write down the exact edit and
reapply it to the real target once its upgrade finishes and **before traffic is switched** — that is
the point where the site starts sending registration and email-change mails for real.

Each template is reported by its first fault, because that is where rendering stopped, and fixing one
can reveal the next. After editing in OpenPNE 3, re-run the dry run to see what is left. The
new site's editor answers that itself: it renders what you typed when you save and refuses the change
if it still fails — the dry run would not show it, since that reads your OpenPNE 3 source.

**One kind of source data is not reported.** A custom date profile item whose identification name is
not a preset's but matches `LIKE 'op_preset_%'` — `op_presets_day` or `Op_Preset_day`, say — has
its answers copied the way a preset's are: each keeps its stored value instead of being composed from the
year, month and day, so an answer last saved by OpenPNE 3.0 arrives empty. This query on the source
(with the prefix on the table name, under `--source-prefix`) lists such items:

```sql
SELECT id, name FROM profile
WHERE form_type = 'date' AND name LIKE 'op_preset_%' AND CAST(LEFT(name, 10) AS BINARY) <> 'op_preset_';
```

Rename each one in OpenPNE 3's admin to a name that does not begin that way; on the next dump,
the query lists none.

## 4. Run the upgrade

```console
$ php artisan openpne:upgrade-from-3
```

Nobody can open the admin panel until a member holds the administrator role. Give it to each migrated
member who should, by their email address, and to someone who is not a member yet through an
invite they register with:

```console
$ php artisan openpne:admin:grant you@example.com
$ php artisan openpne:admin:invite someone@example.com
```

The panel is at `/admin`, and that member signs in to it with their own address and password. OpenPNE 3's
`/pc_backend.php` is gone, so bookmarks of it have to be replaced.

Each step is committed as it finishes, so an interrupted run picks up from the first step that did
not complete; re-running is safe. A step that fails says so on one line (`FAIL <step>: …`) and
the command exits 1; run it again with `-v` to see the whole exception.

Passwords take most of the time on a site with many members, and can be shared out among CPU cores:
see [How long it takes](#how-long-it-takes).

The run also records the set of steps it was started under. If you update OpenPNE partway
through a migration and the update changed that set — a step added, removed or reordered, the
SQL of a step changed, or one of the later passes revised — the run refuses to resume rather
than mix two versions, names what changed, and says what you can do: finish on the version that started it, or
`--force-restart`, which empties the tables the upgrade owns along with its records of what ran. The same refusal covers an update
that renames the steps or the tables they write. So run the upgrade and `openpne:verify-upgrade` on
one version: finish a stopped run on the version that started it, or, on a site nobody uses yet,
start over on the new one from a fresh database (stages 1 and 2).

Once a site has completed, a re-run changes nothing: it answers `Completed: … nothing to do`,
whatever has changed in OpenPNE since, and never suggests `--force-restart`. A site that
completed before this version recorded the set of steps is adopted by its first re-run —
nothing runs and the completion is recorded as unverified. `openpne:upgrade-status` then names
any step this version expects that has no record; a site in that state cannot be resumed and
must start again from a fresh database (stages 1 and 2). Only a site whose older run left a
failed step behind, or never reached the end, resumes, and then a step this version added does
run — unless an older version completed `MemberNotificationSettingUpgrade` in it, as that copied
the direct-message mail settings this version copies in steps of its own: that one is refused.
That makes `--force-restart` a rehearsal tool. Once the new site is taking traffic, those
tables are the live site.

### How long it takes

Measured on made-up sites, on a server with four CPU cores running PHP and MySQL 8.4 with its default
settings. For every 10,000 members there were 100,000 diaries, 300,000 diary comments, 300,000
timeline posts and talk messages, 200,000 messages and 1,000 communities:

| Members | Pictures | Dry run | Run, without the passwords | Passwords, one process | Passwords, `--processes=4` | Verify |
|---|---|---|---|---|---|---|
| 10,000 | 30,000 | 40 seconds | 2 minutes | 9 minutes | 2.5 minutes | 30 seconds |
| 30,000 | 90,000 | 2 minutes | 6.5 minutes | 26 minutes* | 9.5 minutes | 2 minutes |
| 100,000 | 120,000 | 7 minutes | 22 minutes | 90 minutes* | 30 minutes* | 5 minutes |

\* Worked out from the time a member took, not run.

The time grows with the number of rows. Pictures cost the run almost nothing, since their table is moved and not copied, but
verifying reads every one. PHP takes about 120 MB whatever the size of the site. A run stopped partway takes the time
of the dry run, for its checks, and then of what was left. A real server is often slower than this one:
note how long the rehearsal takes, as the final run (stage 6) keeps the site closed for about as long.

On a site with many members, most of the time goes to `password_wrap_members`, which hashes each
member's password, one after another: 0.05 to 0.1 seconds a member. Where the server has several CPU
cores, let it hash as many at once:

```console
$ nproc
$ php artisan openpne:upgrade-from-3 --processes=4
```

Each process takes about 100 MB of memory while it works. The option changes nothing else, so a run
stopped partway can go on with another number, or without it. If one of the processes fails, for want of
memory say, the run stops, and goes on when you run it again without the option.

If the check at the start or one step runs for minutes where the others take seconds, MySQL may be
reading far more of a source table than it needs for each row. This has been seen right after the table
was filled, before InnoDB had recalculated its statistics. The command asks for that itself where the
database account may `ANALYZE` the source, which takes the `INSERT` privilege beside `SELECT`. Otherwise
stop the command; if `SHOW PROCESSLIST` still shows its query, `KILL` it and wait until the row is gone.
Then run `ANALYZE TABLE` on the tables the query names, such as `member_profile` or `member_config`
(with the prefix, or in the source database), and run the upgrade again: the step starts over, and the
rows it copies are the same either way.

### Running it again loses what was set after the upgrade

Every run builds the site from OpenPNE 3's data alone. Whether you run it again with `--force-restart`
or into a fresh database, as the cutover does, what was done on the new site since the last run is gone:

- **What was set in the admin panel**, or by a command such as `openpne:surface-mode`: everything under
  *Settings*. That is the site's name and terms, who may register, the mail
  templates, the home notice, the colors and logos, the profile items, the custom CSS, the navigation,
  the gadgets and the banners. What OpenPNE 3 has a counterpart for comes back as it is there, the rest at
  its default. Only the reactions are left as you set them by `--force-restart`; a fresh database starts
  without them.
- **The administrators.** Nobody holds the role after the run: give it again with
  `openpne:admin:grant`.
- **What was written or uploaded on the new site**, and the members who registered there.

`.env` stays, and so do the files you put under `public/`, a theme among them.

So keep a list of what you set while you rehearse, with the texts and the logo's files, and set it again
once the last run is [verified](#5-verify-before-switching-over). What OpenPNE 3 has a setting for is
better changed there: then every run brings it.

`--force-restart` starts only while the new site holds the files the upgrade brought. Once a picture was
uploaded or deleted there, a logo for one, it stops at `file` and `file_bin` before it has removed
anything, and the way on is a fresh database (stages 1 and 2).

### Where does a site stand?

```console
$ php artisan openpne:upgrade-status
```

Read-only. `Status:` is one of `not_started`, `in_progress` (with the next phase and any
failed one), `blocked` (a resume this version refuses, and why), `completed` (with
`upgrade_completed_at` and `upgrade_release`, the build that started the run), or
`completed_unverified` — the site finished, but under a set of steps this version cannot vouch
for: it was migrated before this version recorded the set, or OpenPNE has changed a step
since. Then one line per phase. `--json` gives the same with the site, the current build
(`release`) and manifest, and every phase's checkpoint; it exits 0 whatever the status.

## 5. Verify before switching over

```console
$ php artisan openpne:verify-upgrade
```

Read-only, and takes the same option you upgraded with. It does not trust what the upgrade reported:
it re-counts the source and the target independently, and fails if any check fails. It checks that
each step's source rows, the number it recorded, and the rows it owns in the target all agree; that
every file has its bytes at the right length and pointing at the right place, and no stored bytes
belong to a file that is not there; that every migrated
template activity holds the line the upgrade renders for it; that every group membership is read up to
its group's migrated talk (a message read since counts, the untouched default does not); that the
audience of each diary, timeline post, profile item and its field, member's own profile page choice,
diary default and age, group's topics and file holds as many rows as the upgrade's rule gives the
source; that each friendship, friend request, block, member's audience and notification choice, and
copied site setting (feature switches and registration mode included) holds what the upgrade gives
the OpenPNE 3 row, compared one by one; that every friendship is there from both sides; and that no
OpenPNE 3 password hash is left behind. The template lines are compared against a fresh render, so leave the site's terms as they were until verification
passes (the language and address it was upgraded under are remembered); a term renamed later makes
this check report the lines it touched.

**An audience value the upgrade was not written for fails, even when it was copied.** The `audience:`
lines name the OpenPNE 3 values found, how many rows hold each, and where they landed (`→` the value
the new site stored; for a diary, post or profile item 0 is anyone, 1 members, 2 friends, 3 the author
alone; for a group's topics 1 is every signed-in member, 2 the group's members). A value outside the
expected ones either stopped its step or landed where the rule's fallback put it, which nobody chose:
set those rows to the audience you mean in OpenPNE 3, then upgrade again with `--force-restart`, which
[loses what was set after the upgrade](#running-it-again-loses-what-was-set-after-the-upgrade).

**A `rows:` or `registration_mode` line also fails on a change made since the upgrade ran**, on
the new site or in the source. It names every setting that differs, and the first few rows of a member's
data. If you made each of the named changes yourself on the new site (a setting a warning told you to look
at, say), the line needs nothing more. Changing a setting can also fail
`SnsSettingUpgrade` or a feature step (`PluginFeatureUpgrade`, `FriendFeatureUpgrade` and the like) with
`target mismatch`, where the source had no row for it or its row goes. That line counts rows and names no
setting, so verify before you change any. The text of the terms of
service and privacy policy is not compared, since the run rewrites it as Markdown and asks you to
review it.

**Row counts agree trivially when both sides are empty.** A step that migrated nothing — because a
source table was not what you assumed, or because it matched no rows — reports the same pass as one
that migrated correctly. List those steps and account for each:

```console
$ php artisan openpne:verify-upgrade | grep ': 0 rows'
```

(`--json` emits the same report as JSON if you would rather consume it from a script, led by the
site, the build, and what the completion marker recorded.) Verify is the gate for the build you
are about to serve: the `manifest` check fails when the upgrade never finished, and when the
site was migrated by a different set of steps than this version has — then verify with the
version that ran the upgrade, or, on a site nobody uses yet, run the upgrade again on this version
from a fresh database (stages 1 and 2). A site migrated before this version recorded the set
passes that check with a note once a re-run has recorded its completion.

Some are expected: a step carries an OpenPNE 3 plugin your site never installed, or a setting whose
absence already means what you want. The rest are the ones to look into. That judgement is yours —
the command cannot know which features your site had.

Then index the hashtags of the migrated timeline posts, which the copy carries as plain text:

```console
$ php artisan openpne:timeline-backfill-hashtags
```

It is safe to run again, and only the timeline is indexed — a group's talk never parses hashtags. It takes
a few minutes for every 50,000 posts with a `#` in them, and may run while the site is in use, so at the cutover it can
wait until the site is open again.

Pictures need nothing before the cutover: each migrated one is made on its first view, and its size
and whether it animates (for a GIF or WebP, only under the `imgproxy` processor) are recorded then.
Optionally, after the cutover and in the background, make the newest ones ahead of time so their
first viewer does not wait:

```console
$ php artisan openpne:image-cache warm --limit 2000
```

It goes newest first, stops after that many, and the next run goes on from there — a nightly run
with a limit works through the archive at whatever pace the disk allows. Without `--limit` it
makes every picture, which takes about as much disk again as the pictures themselves. Where that is too much, let the
pictures be made as they are viewed, and see `prune` in [installing.md](installing.md). Safe to run again, and safe to interrupt. Pictures OpenPNE 3 accepted but this version's limits refuse are listed by
`php artisan openpne:image-cache status`; the site shows nothing for those until the limits are
raised and `warm --retry-failed` is run. It also lists rows stored under an image type this version
does not show as a picture; the upgrade folds the two OpenPNE 3 aliases into shown types (below), so
what remains came in through OpenPNE 3's unvalidated API upload with whatever type the client sent.

## What the upgrade changed

Nothing to perform here — this is what the migrated site looks like, so you can tell an intended
change from a problem when you go through it.

- **Passwords** — OpenPNE 3 passwords keep working, and each one is quietly re-secured on its owner's
  first sign-in. Nobody has to reset anything.
- **File types** — every file's type is lower-cased, and the two aliases OpenPNE 3's validator
  admitted, `image/pjpeg` and `image/x-png`, become `image/jpeg` and `image/png`, so those pictures
  are shown as pictures.
- **Upload-plugin files** — a file shared through opUploadFilePlugin keeps answering at the
  `/f/show/{id}.{ext}` link pasted into bodies, for any signed-in member as before (the owner's
  blocks apply), until its owner withdraws: withdrawal now deletes it. The upload box becomes the
  Files page (in the Classic header, a folder icon or a "Files" tab depending on the skin; "Files" in the Modern menu), where a member lists and deletes
  their files, the old ones included, and uploads new ones. The upgrade switches it on where the
  side banner held the `fMenu` gadget and the plugin was not switched off; elsewhere it starts off,
  and *Settings → Feature settings → File upload* switches it either way. A new upload's address is
  `/f/` and a random name rather than its id. A link to a previous host name is not rewritten.
- **Profile photos** — OpenPNE 3 let a member show up to three; here a member has one, and the
  upgrade carries the main photo. The others leave the profile but are kept: where the Files page is
  on, their owner finds them there and can delete them. Withdrawal deletes them too.
- **Surface** — the site looks like OpenPNE 3 (the "Classic" surface), matching what its members
  knew. Moving to the new one is a separate decision you can take whenever you like, long after the
  cutover if you want: *Settings → Basic SNS settings → Change surface mode* in the admin panel (or
  `php artisan openpne:surface-mode modern_only`). The dialog says what the switch changes before
  you confirm, and the switch itself deletes nothing: switching back restores what each member chose
  and the Classic settings. A phone browser gets the Modern
  surface regardless, as OpenPNE 3's phone layout was its own, which is why the cutover below starts
  with the Modern branding. There, the home is the "What's new" lists, the page nearest the OpenPNE
  3 home (the Site look settings page offers the daily issue instead), with a notice above the
  lists copied once from OpenPNE 3: the free areas and information boxes of its smartphone home, or
  where none there still shows text or an image once converted, the information boxes at the top of
  its PC home
  — from then on the notice is edited on that same settings page, and the smartphone layout's other
  free areas (login page, footer, profile, community) are not carried. The joined communities' topics
  and events are the two tabs after *Joined* and *All* under the communities
  entry, as the recent-list gadgets' "More" was on the PC layout, and a community on the *Joined*
  list opens its page, as it did in OpenPNE 3, rather than its talk (the group settings offer
  the talk). If your OpenPNE 3 site had its smartphone layout switched off (a free-area script
  setting `disable_smt`, say) and phones should keep seeing the PC layout, choose *Classic only* there
  instead (`php artisan openpne:surface-mode classic_only`): nothing Modern is shown and members cannot switch; the
  community timeline posts the upgrade brought over are read and written on the group's talk screen,
  drawn in the OpenPNE 3 timeline box.
- **Browser-tab icon** — none, as in OpenPNE 3. This version otherwise shows a generated icon
  (the brand color with the site name's initial); choose it, or upload your own, on the Logo &
  color settings page.
- **Site settings** — an `sns_config` value is copied only where this version has a matching
  setting. Who may register (*Settings → Registration settings*) follows `enable_registration` and
  the mail-address login's invite mode (`op_auth_MailAddress_plugin_invite_mode`). A site with
  registration suspended or mobile-only is *Registration closed*. Otherwise, where the database
  shows the mail-address login was off (its `plugin` row, or
  `op_auth_MailAddress_plugin_enable_pc`), the site starts at *Admin invite only* with a warning; if
  you switched it off only in `data/config/plugin.yml`, check the mode the dry run reports against
  the registration you had. Otherwise "invitations not allowed" (or an empty or NULL invite mode) is
  *Admin invite only*, "members may invite" (or no row) *Invite only*, and "registration without an
  invitation" *Anyone can register*. CAPTCHA starts on whatever the OpenPNE 3 site had. A site whose
  upgrade completed under an earlier release keeps the registration setting it had then: check it on
  *Settings → Registration settings*. The dry-run report lists what the settings step copies. Values
  with no counterpart are dropped; for example the PC / mobile split (`enable_pc`, `enable_mobile`),
  the feature-phone options (`is_check_mobile_ip`, `retrieve_uid`), the OpenID / external-connection
  /
  JSON API options (including the diary API limits `op_diary_plugin_diary_api_limit` and
  `op_diary_plugin_diary_comment_api_limit`), the Google Maps options, `daily_news_day`, the
  feature-phone mail-posting option (`op_diary_plugin_use_email_post`) and colour slots
  (`mobile_frontend_core_color_*`), `richtextarea_*` (the rich-text editor is frozen),
  `op_timeline_plugin_view_photo` (see *Timeline* below), `pc_home_information` (OpenPNE 3 itself
  rendered the information box from the gadget's own config, never from this row, which the
  gadget upgrade carries), the other feature-phone settings (`font_size`, `mobile_image_max_size`,
  `mobile_html_head`, `mobile_header`, `mobile_footer`), the external login page
  (`external_pc_login_url`, `external_mobile_login_url`; signing out or a failed sign-in stays on this
  site's login page), `ignored_sns_config` (the member settings members could not change: here no site
  setting hides a section from members, so a member can change their address and password),
  `op_timeline_plugin_timeline_comment_reply` (a reply names someone with an @mention instead) and
  `enable_language` (every member can pick the language; a member's time zone is not carried).
  `enable_cmd` carries over as *Play YouTube videos on the page* (*Settings → Link preview
  settings*; on when OpenPNE 3 never saved it): a YouTube URL gets a frame that opens the player
  when pressed, in every body including direct messages, community descriptions and event venues.
  The frame shows the video's picture, which the reader's browser loads from YouTube with the page.
  A niconico or Google Maps URL is a link, with no player or map. Only an upgrade that runs the
  settings step on this release copies it; a site whose settings were upgraded earlier has it on.
  `image_max_filesize` is not a site setting here but an environment
  variable, `OPENPNE_IMAGE_MAX_UPLOAD_KB`; the report (dry run and real run alike) prints the value
  to set, or tells you the OpenPNE 3 value could not be read as a size. A copied setting whose
  OpenPNE 3 row holds NULL (the admin screens wrote an empty string, so only a hand-edited row does)
  is left out where OpenPNE 3 itself read its default, and the report names it. Where OpenPNE 3's
  default differs, or may come to differ, from this version's, a setting the site never saved lands on
  the OpenPNE 3 one, so the site reads as it did: a site with no `sns_name` row is named "MySNS" here
  too, and one with no `enable_cmd` row plays YouTube videos on the page. The Classic theme is
  not a copied row either: a pass after the walk reads which skin plugins OpenPNE 3 had enabled (from
  its `plugin` table; an activation written in `data/config/plugin.yml` is not seen), and only when the
  theme plugin was the one enabled skin does `Theme_used` become `classic_theme`; change it afterwards
  on *Settings → Theme*. A site that never saved that page has no `Theme_used`, and
  OpenPNE 3 wore the first theme package on its disk, which the upgrade cannot see: the default skin is
  set and the report says to copy that package in and choose it. A theme of your own, one
  not among the vendored packages, is kept by name with a warning and shows the default skin until you
  copy its directory into `public/opSkinThemePlugin/` (`openpne:verify-upgrade` fails until then);
  see "Bringing an OpenPNE 3 theme" below. The dry run and the run name any other `sns_config` row (a
  third-party plugin's, say) as `W-UNKNOWN-NAME`; `php artisan openpne:upgrade-matrix` lists what
  happens to each name it knows.
- **Friends** — a site that had `enable_friend_link = 0` has the friend feature off here too: no friend
  requests, no friend list, and the friends-only audience is gone from every picker (existing
  friendships still decide who may read what was already published). Switch it on under *Settings →
  Feature settings* if you want it back.
- **Custom CSS** — carried over as written, but an `@import`, image or font from another host is not
  loaded, a web font service's included; *Custom CSS & HTML* lists what is left out. Copy such files
  to this site and point the CSS at them. A site that keeps its administrators' HTML as it was with
  `OPENPNE_OPERATOR_RAW_HTML=true` (next item) has no such limit; do not set it for the CSS alone, as
  it also lets administrators run script on members' pages.
- **Inserted HTML, footer, banner HTML and gadget bodies** — OpenPNE shows these as Markdown, and the
  upgrade writes a Markdown version of each. Text, links, images, lists, headings and tables carry over;
  scripts, frames, forms, `<style>`, colours and `id` / `class` attributes do not, and `pc_html_head` is
  not shown at all. A picture or file they link on the old site's own disk, such as `/images/….gif`, is
  not in the database: copy it from OpenPNE 3's `web/` to the same path under `public/`, or the page
  shows a broken picture. `php artisan openpne:convert-operator-html --dry-run` lists what each value loses,
  and the admin pages keep the original HTML to read; for the smartphone home's boxes, copied only
  into the home notice, the run's `W-HOME-NOTICE-MARKUP-DROPPED` lists what they lose. A host that
  accepts administrators running script on members' pages can set `OPENPNE_OPERATOR_RAW_HTML=true`
  to print the HTML as stored. If that HTML calls `$`, also set `OPENPNE_OPERATOR_JQUERY=true`:
  Classic then loads jQuery 3 ahead of `pc_html_head`, where OpenPNE 3 loaded 1.7.1. Code that used
  APIs jQuery 1.9 or 3.0 removed (`.live()`, `$.browser`, `.size()`), or OpenPNE 3's other scripts
  and jQuery plugins, still needs changing. To find what a stopped script uses, load the development
  build of jQuery Migrate 3.x (`jquery-migrate.js`, not `.min.js`) in `pc_html_head` for a while: it
  logs each removed or changed API it meets as a `JQMIGRATE` warning in the browser console, though
  not those removed in 1.9.
- **Profile page audience** — OpenPNE 3's two layers both carry over: the site setting
  (`is_allow_config_public_flag_profile_page`) becomes *Settings → Member privacy settings*, and each
  member's own choice stays on their account, applying whenever the site setting lets members choose.
  A site that never had the setting starts members-only.
- **Likes** — an `opLikePlugin` like becomes a 👍 reaction by the same member at the same time, on
  the post or group talk message an activity became, or on the diary, diary comment, topic comment
  or event comment it was on. A like on something that is gone is left behind; the dry run counts
  each kind. A site that had `opLikePlugin` switched off in its plugin settings has reactions off
  here too, on both surfaces (the likes are still carried over, and show again if you switch
  reactions on under *Settings → Feature settings*); one that only removed the plugin's files keeps
  them on. A site whose upgrade completed on an earlier version than the one that carries this
  switch over keeps reactions on; switch them off on the same page if you want them off.
- **Emoji** — old carrier emoji codes become real emoji. Sixteen carrier logos have no modern
  equivalent and stay as literal text like `[i:108]`.
- **Site policy** — the imported terms and privacy pages are reformatted as Markdown, which is how
  OpenPNE renders them. Worth reading once to see how they came out.
- **Mail templates** — any warning you have not resolved yet is still unresolved here; stage 3 covers
  where to fix it so the fix is still there after the cutover.
- **Timeline** — OpenPNE 3's activities arrive as timeline posts and replies with their dates and
  audiences, a reply attached to its thread's first post with that post's audience. The lines the
  diary and community-topic plugins wrote on creation are rewritten into the OpenPNE wording with
  a link to the record — so run the upgrade with `APP_URL` already set to the address the site will
  live at, since those links are stored. Whether new diaries, topics and events keep announcing
  themselves follows the OpenPNE 3 settings (*Settings → Timeline settings → Automatic posts*).
  Whether members may post does not follow `is_allow_post_activity` where the `plugin` table shows
  `opTimelinePlugin` enabled, since the plugin's PC and smartphone screens and API did not read it
  (see `W-SETTING-IGNORED-BY-PLUGIN` and `W-SETTING-PLUGIN-UNRECORDED`). A site whose upgrade
  completed under an earlier release copied the switch as it was: if members could post on OpenPNE 3
  and cannot here, switch posting on under *Settings → Timeline settings*.
  With `opTimelinePlugin` disabled, the timeline still comes up on where the site showed OpenPNE 3's
  own activity (an activity box in any layout, or a menu link to an activity page), and off where it
  showed neither. A site whose upgrade completed under an earlier release has it off either way:
  switch it on under *Settings → Feature settings*.
  An HTML entity such as `&amp;` in a timeline post or talk message is carried as stored and shown
  as written, not decoded. A URL in a timeline post or talk message shows as a link, as in every
  body. OpenPNE 3's timeline plugin showed a URL containing `.jpg`, `.jpeg`, `.png` or `.gif` as
  the image itself (from plugin version 1.2.8 on, whatever `op_timeline_plugin_view_photo` said),
  and could show a YouTube, niconico or Google Maps URL as an embedded player or map (see
  `enable_cmd` above); the image is not drawn here, and only a YouTube URL gets a player. Turning on *Settings → Link preview settings* does
  not bring the image back: a preview is drawn only for a URL that leads to a web page.
- **Group talk** — a community's timeline becomes that group's talk. Talk shows every message in
  the group to everyone who may open the group today, including messages by people who have since
  left it and by people who have blocked the reader (OpenPNE 3 hid both); each member starts with the
  talk read up to its latest message, so nothing arrives marked unread. Messages the old
  community timeline showed to friends only, to their author alone or to everyone on the web, and
  the timelines of communities already deleted, are not carried (the dry run counts them).
- **Sub-admins** — a community's sub-admins can delete anyone's topic, event or comment in their
  group, which OpenPNE 3 left to the admin alone. Editing another member's topic or event is still
  the admin's.
- **Event start time** — events have a start time field of their own, which OpenPNE 3 had not. An
  upgraded event has it empty, and a time written in the note beside the date stays there as written.
- **Admin hand-over** — when a community's only admin leaves the site, the longest-standing member
  takes over (OpenPNE 3 preferred a sub-admin), and any pending hand-over is cancelled rather than
  left to replace that member. A hand-over request still pending in OpenPNE 3 is carried until it is
  answered, withdrawn, or the community's only admin leaves, unless an earlier admin made it: such
  a request is not carried (`W-ADMIN-REQUEST-EARLIER-ADMIN` counts them), and the current admin can
  make it again. OpenPNE 3 does not record who made a request, so the upgrade goes by the order the
  rows were written; a request pending since before OpenPNE 3.3.1 is judged by who joined the
  community first, so it may be dropped even if the current admin made it, or carried even if an
  earlier admin made it. The order of rows converted from OpenPNE 2 has not been checked.
- **Messages** — every OpenPNE 3 message arrives in the inbox with its subject and body, each
  recipient keeping their own read and trash state: personal messages, community messages (a letter
  to a community's members), and the letters a member wrote with a friend request, a join request,
  an admin hand-over or sub-admin nomination, or a community or event invitation. The request and
  invitation letters arrive as their stored subject and the note the member typed: the accept button
  and the frame OpenPNE 3 drew around them naming the community or event are not carried, what they
  asked for was settled in OpenPNE 3, and a sub-admin nomination or community invitation still open
  there has to be made again. A letter of a type some other plugin defined arrives the same way, as
  its stored text. A letter sent to many
  stays one letter with many recipients: in the Modern surface the sender sees it once per recipient
  (as OpenPNE 3's phone view did), deleting it from one of those conversations removes it from all
  of them, and the "<community> 参加者" line OpenPNE 3 showed in place of the names is not carried.
  A new request to join a community that needs approval sends no letter: its admins get a
  notification instead, and its mail is the `group-join-request` template rather than the
  new-message mail. Without opMessagePlugin, OpenPNE 3 sent the admins nothing for a request, so
  on such a site this mail is new; it is on by default.
- **Notifications and mail** — the notification list starts empty. OpenPNE tells members of more
  than a standard OpenPNE 3 did, which mailed nobody about a new diary or timeline post and mailed a
  community's topics and events only to the members who had asked for it there. Here all of these are
  mailed until they are switched off: on a site of 70 members, one diary for all members is about 70
  mails. The choice each member made per community is not carried; one made in the settings of a
  notification add-on is. To send less, turn off *Mail members about new timeline posts by default*
  (*Settings → Timeline settings*) and *Mail members about new diaries by default* (*Settings → Diary
  settings*), and for topics and events switch the *Notification of Community Posting* template off
  (*Settings → Mail template settings*), which stops that mail for everyone. Each member can choose
  for themselves in their notification settings, which the notification mails link to. The daily news and the friends' birthday
  mails have no counterpart. Check that the mail service takes the number of mails a day this makes.
- **Old addresses** — the addresses OpenPNE 3 gave its pages keep working or redirect, also behind
  `/pc_frontend.php` or `/mobile_frontend.php` where the web server passes those to the new site, and so do
  the OpenPNE 2 ones (`/?m=pc&a=page_…`) that it redirected. A member's photo page leads to the profile. A few
  screens with no counterpart, such as the footprints, answer 404.
- **Last login** — each member's OpenPNE 3 `lastLogin` (its last-access time) is carried as the
  member's last login, and moves on as they use the site; a member OpenPNE 3 never recorded
  starts empty.
- **Who invited a member** — carried, and shown to administrators in the member list's *Invited by*
  column, which is hidden until you turn it on. It is empty where the inviter had already left.
- **Sign-in address** — a member signs in with one address: the OpenPNE 3 PC address, or the mobile
  address when there was no PC address. A member who had both can no longer sign in with the mobile
  one (`W-MEMBER-MOBILE-ADDRESS` counts them); a password reset goes to the PC address. The secret
  question is not carried, so whoever has lost both the password and the mailbox needs a new address
  from `openpne:member:change-email`. A member with neither (one who signed up through
  OpenID, say) arrives with no address and can neither sign in nor reset a password until one is set with
  `openpne:member:change-email <id> <address>`; the run counts them (`W-MEMBER-NO-EMAIL`).
- **Member CSV** — *Members → Member list → Export as CSV* writes OpenPNE's own file, not
  opCsvExportPlugin's: UTF-8 with a byte order mark (no Shift_JIS), its own column names and order,
  one address per member, and no inviter or photo columns. Adjust anything that read the old file.
  On a large site that hits the host's time limit, export by ID range.
- **Member count** — expect it to be lower than the number of rows in OpenPNE 3's `member` table, and
  to match what OpenPNE 3's own member list showed. The difference is the registrations below.

### Members who never finished registering

OpenPNE 3 creates a member row the moment someone requests a signup link or an admin sends an
invite, and marks it active only when registration completes. Until then the row is hidden from
every page and search in OpenPNE 3, and the account cannot use the site. Sites accumulate these for
years — abandoned signups, invitations never accepted — and nothing cleans them up.

OpenPNE has no equivalent state: a member row *is* a member. So the upgrade does not carry those
rows, or anything hanging off them (their profile, their default-group memberships, the
friendship an invitation created). This is not optional, and it is the safe reading rather than the
conservative one: OpenPNE 3's registration form saves the nickname, password and address one request
*before* it activates the account, so an abandoned signup that reached that point would otherwise
arrive on the new site as a member who can sign in.

What the upgrade will not decide for you is content tied to one of those members — their diaries,
topics, events, messages, timeline posts and likes, their comments and event sign-ups, messages
addressed to them, and an admin handover offered to one of them that the upgrade carries. Stock OpenPNE 3 cannot produce it, so its presence means something wrote to
your database outside OpenPNE 3, and dropping it would take its comments and attachments too. The
preflight names the table and the row count and stops. Delete or reassign those rows in the source
and run again.

### Bringing an OpenPNE 3 theme

Only `bootstrap`, `cerulean` and `cerulean-light` ship here. To keep any other `opSkinThemePlugin`
theme your site wore, copy its whole directory from OpenPNE 3's `web/opSkinThemePlugin/<name>/` to
`public/opSkinThemePlugin/<name>/` on the new site, then run `openpne:verify-upgrade` again (or
pick it on *Settings → Theme*). A directory counts as a theme when its `css/main.css`
opens with the `Theme Name:` / `Author:` comment header, and its `css/*.css` are linked in name
order; its `js/` is not loaded. What the package carries is yours to check before you publish it.

## 6. Cutover

Rehearse until the dry run holds no surprises and verification passes, apart from what [your own changes on
the new site](#5-verify-before-switching-over) explain. Decide what phone visitors will
see, and keep a note of it: step 6 below sets it again, since the cutover starts from an empty database
([what is lost](#running-it-again-loses-what-was-set-after-the-upgrade)). They get the Modern surface and none
of the Classic-only customisations (custom CSS and
HTML, gadgets, navigation, banners, the theme and its logo), so set the color, the logo, the login
message and the home notice, all under *Site look settings*. The upgrade copied the notice
once, from the OpenPNE 3 smartphone home's boxes or
else the information boxes at the top of its PC home (not needed on a `classic_only` site, where
phones get the PC layout).
While a site serves both surfaces, the login message is separate from the login page's Free Area
gadget under *Settings → Gadgets*, as the home notice is from the home's gadgets: edit
the other each time you change one. Links added to the Classic navigation have no Modern
counterpart; put one that signed-in phone visitors need in the home notice, and one guests need in
the login message. A script or other HTML the OpenPNE 3 smartphone layout carried in a free area can
go in *Settings → HTML insertion settings*, which prints it at the end of `<head>` or of `<body>` on
every Modern screen; the page is there only while the site prints administrators' HTML as written
(`OPENPNE_OPERATOR_RAW_HTML`). On such a site the home notice, the login message, the terms of service and
the privacy policy can be written as HTML too: choose *HTML* above the text.

Tell the members, on OpenPNE 3 while they still read it, what they will meet on the first day:

- When the site stops and when it is back.
- Everyone signs in again, with the same password and the PC address. The members
  `W-MEMBER-MOBILE-ADDRESS` counts can no longer use the mobile one, and a member whose registered
  address is one they no longer read should correct it now, since a password reset goes there.
- The first sign-in is followed by a mail saying so. It is expected, and needs nothing done.
- Phones show a new design; a computer shows the one they know (under *Classic only*, phones do too).
- More mails arrive than before, and the notification settings are where to stop them.

Then migrate the data people will actually keep using:

1. Stop writes to OpenPNE 3 — maintenance mode, or however that site takes traffic. From here on,
   nothing new is being written that the dump could miss.
2. Take the final dump.
3. Create another fresh, empty MySQL database, point `DB_*` at it, and create the schema there
   (`php artisan migrate --force`). Do not reuse the rehearsal's database: it still holds the
   rehearsal's rows and the upgrade's record of what already ran.
4. Restore the final dump in the same layout you rehearsed with (stage 2). With `--source-database`,
   that means a fresh database for the source too — the rehearsal moved the last one's `file_bin`
   away.
5. Repeat stages 3 through 5 against it, giving `openpne:upgrade-from-3` and
   `openpne:verify-upgrade` the same option you rehearsed with. To keep the site closed for less time, leave out the
   dry run: the run itself makes the same checks first, and stops before writing anything if one fails.
6. Give the administrators their role ([stage 4](#4-run-the-upgrade)), and set again everything you had
   set or fixed on the new site during the rehearsal
   ([the list](#running-it-again-loses-what-was-set-after-the-upgrade)). This site is built from
   a different dump into a different database, so none of it is here. Mail templates are the usual
   case — the editor re-renders each one as you save it, so a fix that no longer works is refused
   rather than carried into a live site. The login message and an edited home notice are two more:
   the upgrade leaves the first empty and copies the second again from the OpenPNE 3 boxes.
   A `W-SETTING-IGNORED-BY-PLUGIN` line in this run's report is settled here too: check that
   `opTimelinePlugin` was still installed and enabled in OpenPNE 3 at the final dump. If it had
   been removed, members could not post there, so switch posting off under
   *Settings → Timeline settings*.
7. Point traffic at the new site. A site that was under a path moves to a host name of its own and
   redirects the old address ([installing.md](installing.md#moving-from-an-address-under-a-path)).

Step 6 is before step 7 on purpose: once traffic is on the new site, a mail template that still fails is
a registration or password reset that does not arrive. Stage 3 covers how to avoid the redo entirely
by fixing such templates in OpenPNE 3 instead.

### Removing what is left of OpenPNE 3

In the default layout OpenPNE 3's tables stay in the live database. The site does not read them, but
they hold every member's old password hash (MD5, weak against guessing), old addresses, and the
`admin_user` accounts, and each backup carries them. Once you are satisfied with the new site and will not run
`openpne:verify-upgrade` again, which reads them, take a [backup](updating.md), then drop them. The
final dump names exactly those tables, and `file_bin` has to be left out, because it now holds the new site's
files:

```console
$ grep '^DROP TABLE IF EXISTS' openpne3-dump.sql | grep -v '`file_bin`' > drop-openpne3.sql
$ less drop-openpne3.sql
$ (echo 'SET foreign_key_checks=0;'; cat drop-openpne3.sql) | mysql -u openpne -p openpne_new
```

Read the list before the last command, which cannot be undone. With the prefixed layout the names in
the list have to carry the prefix; with a separate database, drop that database instead. Keep the
final dump itself somewhere only you can read, or delete it: it holds the same data.

Keep the rehearsal databases until you are satisfied with the new site. They cost nothing and answer
"was it already like that before?" without touching production.

## Rolling back

Before the cutover there is nothing to undo: OpenPNE 3 never stopped serving, and the new site lives in
its own database. Drop it and start again.

After the cutover, rolling back means going back to a site frozen at the moment you stopped its
writes — so the decision point is stage 6's traffic switch, not the migration. Anything written to
the new site after that is only there.
