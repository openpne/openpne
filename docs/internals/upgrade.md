# What the upgrade from OpenPNE 3 left

The upgrade itself was last in OpenPNE 2027.01.01
([its internals](https://github.com/openpne/openpne/blob/v2027.01.01/docs/internals/upgrade.md),
[its code](https://github.com/openpne/openpne/tree/v2027.01.01/app/Upgrade)); the operator's way through that
release is [upgrading-from-openpne3.md](../upgrading-from-openpne3.md). This page is what a site that came that way
holds, and the code here still has to honour.

Running, resuming and verifying an upgrade are all commands of 2027.01.01, so its `openpne:verify-upgrade` has to pass
before the site is updated. Whoever rehearsed the update as well puts 2027.01.01 back before the cutover.

## What must stay

A site moved from OpenPNE 3 reaches a new release by an ordinary update, so its rows are ordinary rows to every
migration. Removing one of these needs a migration that takes care of such a site first:

- ids and post dates, copied verbatim: OpenPNE 3's addresses name them
  ([classic-compatibility.md](classic-compatibility.md));
- wrapped MD5 passwords (`App\Auth\PasswordScheme`), until each member signs in once;
- bodies in the `op3` format ([body-text.md](body-text.md)), and OpenPNE 3's Classic look, gadgets and navigation;
- the `file_bin` table as OpenPNE 3 made it (below), and files with no recorded owner;
- `openpne4_upgrade_state` (below).

In the same-database layout OpenPNE 3's own tables may still stand beside OpenPNE's, under their own names. A new
table must not take one of those names (`member`, `diary`, `community`, …; the list is
[the source schema](https://github.com/openpne/openpne/blob/v2027.01.01/database/upgrade/openpne3-schema.sql)).

## The state table

`openpne4_upgrade_state` (`App\Models\UpgradeState`) holds a row for each step of the run; nothing writes it now. Two
things read it:

- `LegacyActivityController` reads when the communities' activities were copied into talk, to tell a migrated message
  from a later one with the same id;
- `openpne:prune-ownerless-files` refuses while an upgrade is recorded as begun and not as finished. A site updated
  in that state starts again on 2027.01.01. One case is different: a development checkout from before 2026-10-27
  recorded no completion, so a site it upgraded reads as unfinished though it is in service. There, run
  `openpne:upgrade-from-3` of 2027.01.01 once with the site's `.env`; it finds every step done and only records it.

## Activity threads

OpenPNE 3 `activity_data` is the timeline: hand-written posts, their replies, community-scoped posts
(`foreign_table = 'community'`) and the template lines a plugin wrote when a diary, topic or event
was created. The upgrade routed a row by its thread root.

- A reply takes the root's `public_flag`: the OpenPNE thread is flat and gated as one audience,
  and OpenPNE 3 listed a reply under its root's flag as well.
- Images, likes (`nice`, `foreign_table = 'A'`) and file ownership followed their activity; nothing
  records where an activity went.

## Terms

The upgrade copied a value equal to the OpenPNE 3 seed too, even where OpenPNE ships a
different default (`community` stays コミュニティ on a migrated site where a new site gets グループ).
OpenPNE 3 cannot tell a seeded value from one an administrator chose, and members read the site's
wording either way, so the row is the site's term; an operator who wants the new defaults clears the
rows on `/admin/term-settings`. That holds because each name fills the same slot on both sides.

## OpenPNE 3 upload files

opUploadFilePlugin let a member upload any file and paste its `/f/show/{id}.{ext}` link into a body,
and wrote no owning row; an upload the upgrade could not place stays ownerless. The visibility
follows OpenPNE 3, where the download required a login and nothing else: an upload is readable by
any signed-in member the owner does not block, as is an OpenPNE 3 `member_image` row that was not
the primary. Deleting the member deletes such files, where OpenPNE 3 kept serving an upload after
its owner withdrew. The ownerless uploads, and the remains of deleted diaries, activities and
banners that arrive the same way, are what `openpne:prune-ownerless-files` collects
([file-storage.md](file-storage.md#ownerless-files)), admin images aside.

## file_bin

OpenPNE 3 stores upload bytes in `file_bin`, one row per `file` row. The upgrade never copied them: it kept `file.id`
and re-pointed the `file_bin.file_id` foreign key from `file` onto `files`.

The table's four columns are frozen because a migrated site has the table OpenPNE 3 made, not the one the app's
`CREATE TABLE` makes: a column added to that migration would exist on fresh installs only. Every column is
charset-neutral (INT / LONGBLOB / DATETIME), so the app's utf8mb4 default against OpenPNE 3's utf8mb3 makes no
difference between the two.

## Operator HTML

OpenPNE 3 printed the page inserts, the footers, a banner's HTML and the body of an `informationBox`
/ `freeArea` gadget as stored, with no `nl2br()`. The upgrade copied them verbatim, and
wrote a Markdown version of each beside it through
[`OperatorContentConversion`](../../app/Support/OperatorContentConversion.php); the conversion and
the losses it does not report are in [body-text.md](body-text.md#operator-text). `pc_html_head` has
no Markdown version.

Stored Markdown does not record whether the conversion or an administrator wrote it, so HTML edited
after the Markdown was written reaches it only through `openpne:convert-operator-html --force`,
which also replaces Markdown edited by hand.
