# Upgrade from OpenPNE 3

Internals of `openpne:upgrade-from-3` / `openpne:verify-upgrade` (`app/Upgrade`). The operator
guide is [upgrading-from-openpne3.md](../upgrading-from-openpne3.md).

## Steps

Steps are `App\Upgrade\UpgradeStep`s, run in `StepRegistry` order. Where both sides have them,
ids and timestamps copy verbatim, so the FK graph resolves without a remap and post dates survive.

`tests/Feature/Upgrade/UpgradeMatrixAuditTest.php` pins every source table, source column, target
column and `file` / `member` FK to a disposition, and every nullable FROM-table column a mapping
reads into a NOT NULL target column to a guard. A value a correlated subquery yields is outside that
audit.

## Activity threads

OpenPNE 3 `activity_data` is the timeline: hand-written posts, their replies, community-scoped posts
(`foreign_table = 'community'`) and the template lines a plugin wrote when a diary, topic or event
was created. [`ActivityThread`](../../app/Upgrade/Steps/ActivityThread.php) routes a row by its
thread root.

- A reply takes the root's `public_flag`: the OpenPNE 4 thread is flat and gated as one audience,
  and OpenPNE 3 listed a reply under its root's flag as well.
- Images, likes (`nice`, `foreign_table = 'A'`) and file ownership follow their activity through the
  same routing, read at run time, since nothing records where an activity went.

## Members who never activated

OpenPNE 3 `member.is_active = 0` is a registration that never completed: `MemberTable::createPre()`
writes the row when a signup link or admin invite is issued, and `opAuthAdapter::activate()` flips
it on the final step. `opActivateBehavior` appends `is_active = 1 OR is_active IS NULL` to every
Member DQL SELECT, so the row is invisible and unusable in OpenPNE 3. But the register form saves
nickname, password and address one request before activation, so an abandoned signup holds working
credentials, and OpenPNE 4 gates login on the password and `is_login_rejected` alone. The upgrade
carries only rows matching `ActiveMember::predicate()` (the listener's condition verbatim, NULL
included for a pre-3.6 schema).

A member invited by a skipped or missing member is carried with no inviter (`members.inviter_id`), as
OpenPNE 3 named none for them.

A post, comment or message whose member row is not in the source at all is carried with no author
(`ActiveMember::knownMember()`, `W-AUTHOR-MISSING`). OpenPNE 3 sets the column NULL when its author
withdraws, but OpenPNE 2 left the id in place and its converter copied it. The columns are the ones
nullable on both sides; a missing member anywhere else is still an ERROR.

A content table's reference to a skipped member is refused, not dropped: an inactive account cannot
post in stock OpenPNE 3, and dropping a post would silently drop its comments and attachments. Where
a step's subquery picks one row out of several, the `REFUSE` scope calls the step's own selector so
the two cannot disagree.

## Terms

`TermOverrideUpgrade` copies a value equal to the OpenPNE 3 seed too, even where OpenPNE 4 ships a
different default (`community` stays コミュニティ on a migrated site where a new site gets グループ).
OpenPNE 3 cannot tell a seeded value from one an administrator chose, and members read the site's
wording either way, so the row is the site's term; an operator who wants the new defaults clears the
rows on `/admin/term-settings`. That holds because each name fills the same slot on both sides.

A value with nothing left once `TermValue` trims it, or NULL, is not carried: OpenPNE 3 rendered it
as nothing, but the admin page cannot hold it (a blank field means the default).

## Admin hand-over requests

OpenPNE 3 does not record who made an `admin_confirm` request. Only the sitting admin can make one,
and an admin row is written fresh whenever someone takes office (`CommunityForm`,
`CommunityMemberTable::changeAdmin`, `Member::delete`), so `GroupUpgrade` drops a request older
than every `admin` row of its community: an admin who has since left made it, and accepting it would
demote the successor. A community with no `admin` row keeps its request. The 3.3.1 data migration
(`Revision35_RemovePositionColumn`) wrote both rows in one pass, in the order an unordered SELECT
over `community_member` returned them (in practice by id), so a request pending since then is
judged by who joined first, in either direction. Rows written by an OpenPNE 2 conversion are not
known. `AdminRequestPreflight` counts the dropped requests.

## Source preflight

Runs before any write, on the dry run too, so a run that would fail mid-walk fails before it starts
(the `*Preflight` classes under `app/Upgrade/Runner`).

**An ERROR is a row the INSERT would refuse mid-run** (a value wider than its column, a key two rows
fold onto, a date strict mode refuses, a thread starter outside the activity scale) or a row that
would be wrong once carried (a file two owning rows point at), and a refused member reference
("Members who never activated") aborts the same way. **A WARN is a row carried differently, left
behind or carried as it is but worth review** (a mail template that will not render), counted with
the first ids so no disposition is silent.

**A row whose parent is gone is left behind, not refused** ([`SourceParents`](../../app/Upgrade/SourceParents.php)).
Its foreign keys are the guard every step's filter gets, and `OrphanRowPreflight` counts what they leave.
A new step whose target has a NOT NULL key onto another step's table needs its source column there
(`UpgradeMatrixAuditTest`).

Two members who would carry one email are an ERROR. OpenPNE 3 looked an address up by a hash of
its name and value, so `Taro@` and `taro@`, or one member's PC address and another's mobile one, were
two accounts there; `members.email` is one unique column that ignores case.

A zero date that only means "none" in OpenPNE 3 data converted from OpenPNE 2 (`Column::zeroDateAsNull()`)
is carried as NULL: a member who never signed in, an event with no deadline, a category's timestamps.
`ZeroDatePreflight` does not cover a date invalid another way (`2010-02-31`), which passes its
zero-month-or-day test and still fails the INSERT.

`LoginPreflight` warns of OpenPNE 3's `admin_user` rows: none is copied, since an administrator here
is a member holding the role ([administrators.md](administrators.md)).

## Checkpoints and resume

**Sites sharing one MySQL server may be upgraded at the same time.** A run's state is in the site's
own database or its own session (`UpgradeServerStateTest`). The caches it clears at the end live in
the cache store, so sites pointed at one shared store must keep their `CACHE_PREFIX` apart. What two
runs still share is the server's capacity ([runtime.md](runtime.md#table-definition-cache)), which
is the operator's sizing.

State written before manifests existed, and not adopted as complete, is resumed as it is. That is a
blind spot: a step this build added has no checkpoint and runs.

## Status

`openpne:upgrade-status` (`UpgradeStatus`) exits 1 only when the state table is missing, and a
post-release sweep over live sites reads it rather than verify.

## Run report

The line vocabulary is the operator guide's
([upgrading-from-openpne3.md](../upgrading-from-openpne3.md#3-dry-run-and-read-the-report)), and
`WarningTest` holds every `W_*` constant registered, unique and listed in the guide's table.

- `RunReport::failureMessage()` drops the SQL and bindings a `QueryException` appends, since
  bindings are member text.
- The command exits 1 for every outcome but `ok`.
- A warning's `count` is never summed across codes, since template rows overlap the threads other
  codes count.

## Post-walk passes

Work an `INSERT ... SELECT` cannot express runs after the walk, in the order `UpgradeRunner`
calls the passes. `ActivityTemplateTransform` runs before `EmojiTransform`, because
the parameters carry carrier codes `Announcement` converts.

[`IdSequenceCarryover`](../../app/Upgrade/Runner/IdSequenceCarryover.php) starts the tables whose ids
are in OpenPNE 3 URLs at the source's `AUTO_INCREMENT`. Without it the first new diary takes the id of
a diary deleted last in OpenPNE 3, and an old link, such as the timeline line that announced the
deleted one, opens the new one.

## OpenPNE 3 upload files

opUploadFilePlugin let a member upload any file and paste its `/f/show/{id}.{ext}` link into a body,
and wrote no owning row; an upload `FileUpgrade` cannot place stays ownerless. The visibility
follows OpenPNE 3, where the download required a login and nothing else: an upload is readable by
any signed-in member the owner does not block, as is an OpenPNE 3 `member_image` row that was not
the primary. Deleting the member deletes such files, where OpenPNE 3 kept serving an upload after
its owner withdrew. The ownerless uploads, and the remains of deleted diaries, activities and
banners that arrive the same way, are what `openpne:prune-ownerless-files` collects
([file-storage.md](file-storage.md#ownerless-files)), admin images aside.

## file_bin

OpenPNE 3 stores upload bytes in `file_bin`, one row per `file` row; a count mismatch is rejected by
`FileBinMigration::preflight()`. The bytes are never copied: `FileUpgrade` keeps `file.id`, so the
migration re-points the `file_bin.file_id` FK from `file` onto `files`. A `--source-prefix` /
`--source-database` run first RENAMEs the source `file_bin` onto the app's (an `.ibd` move).
`snapshot()` records `MAX(file.id)` as the bound for a post-switchover rollback. The move and the
rewire are DDL, which MySQL commits on its own, so they resume from `information_schema` state rather
than from a checkpoint committed with them.

The FK is added with `foreign_key_checks` off and `ALGORITHM=INPLACE`: MySQL then changes metadata
only, where with checks on it rebuilds the whole table (COPY: every BLOB rewritten once, and a zero
date in a row fails it under strict mode). The price is that the ALTER validates no existing row: the
pairing preflight guarantees every `file_bin` row has its `files` row, and verify re-checks it. The
explicit algorithm makes a server that cannot do it fail the step instead of rebuilding silently.

The table's four columns are frozen because the fresh-install schema must equal the upgrade target:
neither upgrade path keeps the table the app's `CREATE TABLE` makes (a same-database dump keeps its
own `file_bin`, a source-database run drops the empty app table and RENAMEs the source in), so a
column added to the migration would exist on fresh installs only. Every column is charset-neutral
(INT / LONGBLOB / DATETIME), so the app's utf8mb4 default against OpenPNE 3's utf8mb3 forces no
rewrite.

## Verify

`openpne:verify-upgrade` (`UpgradeVerifier`) runs Check A (per step: source rows under
`effectiveFilter()` equal the recorded `rows_affected`, and that plus `stampedTargetRows()` equals
the target rows under `targetFilter()`), Check B (the `file_bin` bytes and FK, and every `admin_*`
file public) and Check C (password schemes).

`RowMatchCheck` compares the rows of each step that declares a `rowMatch()` with what its mapping gives
the live source. It sees what a row count cannot: a setting edited, or one row replaced by another,
on either side since the run. Like `AudienceCheck` it takes the mapping as given. `FriendPairCheck`
fails on a friendship held from one side: `FriendshipUpgrade` leaves such a half behind, and
`FriendPairPreflight` counts it before the run.

`TalkReadCursorCheck` tells a migrated message by the routing's own predicate, not an id match,
since a native message can reuse the id of an activity that landed elsewhere.

## Audience distribution

`AudienceCheck` checks the data against the rule, not the rule against OpenPNE 3: a wrong mapping
writes and verifies the same, so each step's own tests pin its mapping. `group_messages` declares no
audience: the flag decides whether a community thread lands at all, which Check A counts and the
activity preflight reports.

## Operator HTML

OpenPNE 3 printed the page inserts, the footers, a banner's HTML and the body of an `informationBox`
/ `freeArea` gadget as stored, with no `nl2br()`. The walk copies them verbatim, and
`OperatorMarkdownTransform` then writes a Markdown version of each beside it through
[`OperatorContentConversion`](../../app/Support/OperatorContentConversion.php); the conversion and
the losses it does not report are in [body-text.md](body-text.md#operator-text). `pc_html_head` has
no Markdown version.

Stored Markdown does not record whether the conversion or an administrator wrote it, so HTML edited
after the Markdown was written reaches it only through `openpne:convert-operator-html --force`,
which also replaces Markdown edited by hand.
