# Upgrade from OpenPNE 3

Internals of `openpne:upgrade-from-3` / `openpne:verify-upgrade` (`app/Upgrade`). The operator
guide is [upgrading-from-openpne3.md](../upgrading-from-openpne3.md).

## Steps

A step (`App\Upgrade\UpgradeStep`) maps one OpenPNE 3 table onto one OpenPNE 4 table and compiles
to a single `INSERT ... SELECT` (`InsertSelectCompiler`). The mapping is typed PHP so a CASE reads
the runtime enum it must agree with. A table other than the step's FROM is read by correlated
subquery, its name wrapped in `SourceRef::table()` so `--source-prefix` / `--source-database` reach
it. Where both sides have them, ids and timestamps copy verbatim, so the FK graph resolves without a
remap and post dates survive. `StepRegistry::classes()` is the run order (FK order, `files` first).

`tests/Feature/Upgrade/UpgradeMatrixAuditTest.php` pins every source table, source column, target
column and `file` / `member` FK to a disposition, and every nullable FROM-table column a mapping
reads into a NOT NULL target column to a guard, since the INSERT would otherwise fail mid-run on the
first NULL row. A value a correlated subquery yields is outside that audit.
`FileUpgrade::ownedFileReferences()` drives both the owner CASE and the audit, so an owning table
cannot be wired into one without the other.

## Activity threads

OpenPNE 3 `activity_data` is the timeline: hand-written posts, their replies, community-scoped posts
(`foreign_table = 'community'`) and the template lines a plugin wrote when a diary, topic or event
was created. Every SQL that routes a row lives in
[`ActivityThread`](../../app/Upgrade/Steps/ActivityThread.php) and reads the row's **thread root**
(a row with no parent, or whose parent the source no longer has):

- The root's `foreign_table` decides where the whole thread lands: `NULL` on the timeline,
  `'community'` in that group's talk. A reply's own scope is ignored.
- A reply attaches to the root, never to another reply, and takes the root's `public_flag`: the
  OpenPNE 4 thread is flat and gated as one audience, and OpenPNE 3 listed a reply under its root's
  flag as well. The root is walked up in fixed SQL to `ActivityThread::MAX_DEPTH` hops.
- A community thread lands only when the community still exists and its root was for members
  (`public_flag = 1`): talk has no per-message audience, so a post with any other audience has
  nowhere to land.
- `public_flag` is the activity scale, `0` open / `1` members / `2` friends / `3` private (the
  identity onto `Visibility`, `visibilityCase()`), not the diary scale
  `Visibility::fromOpenPne3PublicFlag()` reads, where Open is `4`.
- Images, likes (`nice`, `foreign_table = 'A'`) and file ownership follow their activity through the
  same routing, read at run time, since nothing records where an activity went.
- `activity_data.member_id` is `REFUSE`d over the union of what both landings copy (its ledger
  `scope`), since several steps select FROM the table under different filters.

What the routing drops, re-parents or refuses is counted by `ActivityPreflight`, and the likes left
behind with an activity by `NicePreflight`, so no disposition is silent.

## Members who never activated

OpenPNE 3 `member.is_active = 0` is a registration that never completed: `MemberTable::createPre()`
writes the row when a signup link or admin invite is issued, and `opAuthAdapter::activate()` flips
it on the final step. `opActivateBehavior` appends `is_active = 1 OR is_active IS NULL` to every
Member DQL SELECT, so the row is invisible and unusable in OpenPNE 3. But the register form saves
nickname, password and address one request before activation, so an abandoned signup holds working
credentials, and OpenPNE 4 gates login on the password and `is_login_rejected` alone. The upgrade
carries only rows matching `ActiveMember::predicate()` (the listener's condition verbatim, NULL
included for a pre-3.6 schema), and no target row may point at a skipped member.

Every OpenPNE 3 FK onto `member` has one of three treatments:

- **drop**: the step lists the column in `memberRefs()` and the guard filters the row out. Only for
  registration artifacts, where stock OpenPNE 3 produces such a row.
- **refuse** (`ActiveMember::references()`): `SourcePreflight` counts the rows before the first write and aborts on a non-zero
  count. For content tables: an inactive account cannot post in stock OpenPNE 3, and dropping a post
  would silently drop its comments and attachments.
- **unused** (`ActiveMember::references()`): no member id reaches a target column through it.

A `REFUSE` entry's `scope` replaces (not extends) the FROM step's filter and must describe the whole
set of rows whose member id reaches a target column; where a step's subquery picks one row out of
several, the scope calls the step's own selector so the two cannot disagree. The preflight also
counts guarded rows whose member is missing from the source altogether, because the drop guard would
otherwise swallow a broken dump.

## KV config tables

`member_config` and `community_config` have no `(owner, name)` unique, so every read takes the
latest row per name. A name is a row rather than a column, so the per-step column audit cannot show
which names migrate; the `StepRegistry` dispositions are that per-name coverage, and the known-name
sets are what the preflight's unknown-name scan subtracts from (a warning, not an abort). A package
that handles further names itself registers them on the `SourceNameRegistry` singleton; the scan
then skips them and `openpne:upgrade-matrix` lists them with the package's disposition.

## Terms

`TermOverrideUpgrade` copies the PC application's `sns_term` rows into `term_overrides` name for
name, a value equal to the OpenPNE 3 seed included, even where OpenPNE 4 ships a different default
(`community` stays コミュニティ on a migrated site where a new site gets グループ). OpenPNE 3 cannot
tell a seeded value from one an administrator chose, and members read the site's wording either way,
so the row is the site's term; an operator who wants the new defaults clears the rows on
`/admin/term-settings`. That holds because each name fills the same slot on both sides;
`post_activity` is the posting button's label (a verb on a fresh OpenPNE 3 install), so OpenPNE 4
must not spend it in a noun slot (`I18nTermLiteralTest` pins `lang/ja.json` to that).

A value is carried as `/admin/term-settings` would save it but for a NUL at either end, which it keeps
(`TermValue`, by regular expression so the source collation has no say), and one with nothing left, or NULL, is not carried: OpenPNE 3
rendered it as nothing, but the admin page cannot hold it (a blank field means the default).
`WithdrawnMemberTermUpgrade` copies the name OpenPNE 3 printed for a member who no longer exists into
the `withdrawn_member` term for every locale, since OpenPNE 3 showed one value to every reader; the
OpenPNE 3 default `-` is not copied, compared as bytes on the trimmed value.

## Source preflight

Runs before any write, on the dry run too, so a run that would fail mid-walk fails before it starts
(`SourcePreflight` and the `*Preflight` classes under `app/Upgrade/Runner`).

- **The target first.** A fresh run refuses when any of `UpgradeRunner::INSTALL_TABLES` among its own
  targets already holds rows, since the walk inserts OpenPNE 3's rows under their own ids, or when
  `admin_role_invites` holds an invite, expired or not: no step writes one, and a live one's
  registration would make an administrator of the upgraded site. `--force-restart` skips this, since
  its `reset()` empties them once the source has passed.
- **Introspection goes through `information_schema`** qualified by the source database and prefix,
  because `Schema::hasTable()` sees only the connection's own database. A missing core table or
  consumed column, or a partially present optional plugin group, aborts; a fully absent optional
  group is created empty from the DDL fixture so its steps no-op, and dropped after the run. A table
  or column only a post-walk pass reads is required too, so the pass cannot fail after the walk
  committed.
- **The scans that read data run only on a clean structural verdict**, since they read columns the
  structural check guards.
- **An ERROR is a row the INSERT would refuse mid-run** (a value wider than its column, a key two
  rows fold onto, a date strict mode refuses, a thread starter outside the activity scale) or a row
  that would be wrong once carried (a file two owning rows point at: OpenPNE 3 never made the file
  columns unique, and the file would be read under one owner's audience from the other's page), and
  a refused member reference ("Members who never activated") aborts the same way. **A
  WARN is a row carried differently, left behind or carried as it is but worth review** (a mail
  template that will not render), counted with the first ids so no disposition is silent.

`ZeroDatePreflight` evaluates each step's own SELECT (`InsertSelectCompiler::compileSelect()`)
rather than modelling it, which makes the scope exact: the step's filter, its CASE arms and its
subqueries. The test is `MONTH() = 0 OR DAY() = 0` (strict mode accepts a year 0000 with a real month
and day), never a zero-date literal (strict mode refuses one in a comparison, 1525). A zero date a
CASE or COALESCE meets through a subquery comes out of the SELECT as NULL with a 1292 warning that
the INSERT turns into an error, so the scan's warning list is read too; the warning names the value,
not the column, so every date column of the tables the step reads is searched for it. Not covered: a
date invalid another way (`2010-02-31`), which passes the parts test and still fails the INSERT. An
absent optional table is stood in by an empty CTE, which a SELECT may name any number of times where
a TEMPORARY table may not (1137). `FileBinMigration::preflight()` applies the same test to
`file_bin`'s timestamps, an error the run itself would survive: the rows become the app's table, and
any later rebuild of it under strict mode fails on them.

`MailTemplatePreflight` render-tests every ja / en template the translation step carries, because
the step copies bodies without parsing them: a lenient render reports what production would throw,
then a strict one a referenced but absent variable. Names and locales are resolved through the steps'
own SQL, since the source collation is case-insensitive and PAD SPACE and a PHP comparison would
cover a different row set than the INSERT. An empty template is not carried: OpenPNE 3 never sends
such a body, and falls back to the sample an absent OpenPNE 4 row sends. A blanked signature is the
visible case: OpenPNE 3 appended its sample signature regardless, so after the cutover the stock one is
appended; the wording changes, not whether there is one.

`LoginPreflight` warns of OpenPNE 3's `admin_user` rows: none is copied, since an administrator here
is a member holding the role ([administrators.md](administrators.md)).

## Checkpoints and resume

Each step runs in one transaction wrapping its `INSERT ... SELECT` and its `openpne4_upgrade_state`
checkpoint, so completed ⟺ committed and a re-run resumes from the first incomplete step.
`UpgradeRunner::NAMING_EPOCH` is bumped when step classes or target tables are renamed and stamped on
the first run, so a resume under another epoch aborts instead of re-copying under new keys.

`reset()` (`--force-restart`) DELETEs the upgrade-owned targets (TRUNCATE fails on an FK-referenced
table, 1701) after dropping the `file_bin` FK so the BLOBs cannot cascade. The walk restores OpenPNE
3's ids, so a row outside the targets that names a target row would bind to whoever holds that id
afterwards: with MySQL's checks off no delete rule runs, so `reset()` applies the rule of each
foreign key from outside the targets onto one, and refuses before changing anything for a rule it
cannot apply. It also empties what names a target row by an id no key carries: the sessions, which
is why a session driver other than `database` (or `array`) refuses before anything changes,
`UpgradeRunner::MEMBER_OWNED_TABLES` and the front page's issues
([home-issues.md](home-issues.md)).

**Sites sharing one MySQL server may be upgraded at the same time.** Every piece of a run's state is
in the site's own database (its state table, its targets, the empty stand-ins for absent optional
source tables) or in its own session (`FOREIGN_KEY_CHECKS`, the transaction); the tool takes no named
lock, sets no global variable, creates no `TEMPORARY` table and qualifies every `information_schema`
read by schema (`UpgradeServerStateTest`). The caches it clears at the end live in the cache store,
so sites pointed at one shared store must keep their `CACHE_PREFIX` apart. What two runs still share
is the server's capacity ([runtime.md](runtime.md#table-definition-cache)), which is the operator's
sizing.

**The run manifest** (`RunManifest`) is what a resume is compared against: the run's phases in
execution order, each with a version. A step's is `UpgradeStep::definition()`, a hash over its target
table and the SQL compiled at an empty prefix and no database, so the source options do not change it
and any textual change to the SQL does. A `Phase` (a post-walk pass, `FileBinMigration`) carries a
class `VERSION`, bumped whenever its behaviour changes. The runner's first write stores the manifest
on the `naming_epoch` row.

`UpgradeRunner::resumeVerdict()` reads no source table, so a completed site whose OpenPNE 3 tables
are gone still answers, and it is acted on once, before any write; `--force-restart` is never gated.
A completed site walks nothing, so a step added by a later build never runs against it. A manifest
that differs blocks, naming the first phase added, removed, changed or reordered. State written
before manifests existed has an unknown set of steps: it is adopted as complete when nothing failed or
is running and the `surface_mode` row is present (only a full success writes it), otherwise resumed as it is,
the one blind spot, since a step this build added has no checkpoint and runs.

**The completion marker** (`upgrade_completed`, no step bears the name) is written after the walk and
the cleanup succeeded, never on a dry run, and the first completion wins until `reset()`. It is
verified only when this state's first write stamped a manifest that is still the current one: a site
completed under legacy state is not vouched for with the current build.

## Status

`openpne:upgrade-status` (`UpgradeStatus`) is a report, not a gate: it exits 1 only when the state
table is missing, and a post-release sweep over live sites reads it rather than verify. `completed`
is claimed only when the marker is verified, its hash is the current manifest's and every phase has
its checkpoints completed; otherwise a finished site is `completed_unverified` with the reason.

## Run report

Every line the runner, the passes and `FileBinMigration` print goes through one `RunReport`. Its typed
recording methods add the event the `--json` report serializes as they print the human line; a line
printed any other way, or through a print-only call such as `line()`, adds none. The line vocabulary
is the operator guide's ([upgrading-from-openpne3.md](../upgrading-from-openpne3.md#3-dry-run-and-read-the-report)).

- `failed()` is one line, and the message is `RunReport::failureMessage()`: a `QueryException`'s PDO
  message, never the SQL and bindings the wrapper appends (bindings are member text). The whole
  exception goes to the log, and under `-v` is rethrown by `failed()` itself, after the line and the
  checkpoint are written.
- `UpgradeRunner::run()` turns whatever its body throws into the report, so a failure no step owns is
  `FAIL run:`. The command prints the JSON on every exit, the option and driver guards included, and
  the exit code is 1 for every outcome but `ok`.
- `next_steps` carries a line only when it applied to this run: each is recorded by the run whose
  stamp first wrote the setting it rides on, so a re-run has an empty list.
- Every warning is a `Warning`: its code is a `W_*` constant on the origin that emits it, and
  `Warning::CATEGORY_OF` is the one place a category is decided (an architecture-style test holds
  every constant registered, unique and listed in the guide's table). `count` is in that code's own
  unit and never summed across codes, since template rows overlap the threads other codes count.
- `release` and `site` are `null` rather than thrown when the lookup fails, since the report prints
  after the failure it describes.

## Post-walk passes

Work an `INSERT ... SELECT` cannot express runs after the walk, in this order, each under its own
checkpoint except the settings stamps:

- `PasswordWrap`: bcrypt is not computable in SQL. It writes `bcrypt(md5hex)` with `password_scheme =
  md5_bcrypt`, so no bare MD5 rests in the target; login verifies the MD5 of the attempt and rehashes
  on the first success. Rescanning is idempotent, since the bare-MD5 predicate never matches a
  wrapped row.
- `ActivityTemplateTransform`: OpenPNE 3 template lines carry PHP-serialized parameters, and the body
  is re-derived from them by `ActivityTemplateRenderer` (the same `Announcement` a new record gets).
  It runs before the emoji pass because the parameters carry carrier codes `Announcement` converts.
- `EmojiTransform`: a per-row PHP mapping, resumed by an id cursor because a "contains a code"
  predicate never drains. It aborts on a non-utf8mb4 connection, which would mangle non-BMP emoji to
  `?`.
- `SitePolicyMarkdownTransform` and `OperatorMarkdownTransform`: Markdown rewrites ("Site policy
  bodies", "Operator HTML").
- `TalkReadCursorBackfill` and `BoardBumpBackfill`: the walk writes memberships before the messages
  and threads before their comments, so it leaves the read cursor at the schema default (a
  wall-clock stamp) and `bumped_at` at the placeholder; each pass settles them from the migrated rows
  with one UPDATE per table ([group-boards.md](group-boards.md#the-board-key-is-bumped_at)).
- `ClassicThemeSelection`: the skin OpenPNE 3 showed is a function of two source tables at once (the
  `opSkin*` rows of `plugin` and `sns_config.Theme_used`), which no `INSERT ... SELECT` over one of
  them expresses ([classic-compatibility.md](classic-compatibility.md#themes)).
- `FileBinMigration` move and rewire: `files` must exist for the FK ("file_bin").
- The settings stamps (`surface_mode`, `brand_favicon_fallback` ([site-icon.md](site-icon.md)),
  `modern_home`, `modern_group_list`, `home_notice` ("Home notice"), and the OpenPNE 3 form defaults
  `SnsSettingKey::op3FormDefault()` names): no OpenPNE 3 source row says them. They are written only
  after full success, so a post-walk failure never leaves a mode stamped without the data behind
  it, and a row an operator saved in between stands (for `home_notice`, a non-blank one).

The chunked passes are safe to rescan: a wrapped password no longer matches the bare-MD5 predicate, a
template body is re-derived from its source row, and the emoji mapping is idempotent and resumed from
its id cursor. The single-write passes commit their writes with their COMPLETED checkpoint, which
`SitePolicyMarkdownTransform` must, since it is not idempotent (escapes double). The `file_bin` move
and rewire are DDL, which MySQL commits on its own, so they resume from `information_schema` state
instead.

## OpenPNE 3 upload files

opUploadFilePlugin let a member upload any file and paste its `/f/show/{id}.{ext}` link into a body;
the plugin wrote no owning row, only a name of the form `/m{member_id}/{time}{filename}` (or
`/c{community_id}/…` through its API). `FileUpgrade::namePrefixOwners()` reads the owner out of that
name after every referencing-table arm has had its turn; anything it cannot place stays ownerless
(`UploadFileOwnerPreflight` warns which old links will answer 404). The visibility follows OpenPNE 3,
where the download required a login and nothing else: an upload is readable by any signed-in member
the owner does not block, as is an OpenPNE 3 `member_image` row that was not the primary. Deleting
the member deletes such files, where OpenPNE 3 kept serving an upload after its owner withdrew. The
ownerless ones, and the remains of deleted diaries, activities and banners that arrive the same way,
are what `openpne:prune-ownerless-files` collects
([file-storage.md](file-storage.md#ownerless-files)), admin images aside.

## OpenPNE 3 admin images

OpenPNE 3's admin image manager stored an upload as `admin_{imageName}_{time}` with no owning row, and
operators reference it by URL from custom HTML and CSS, which OpenPNE 3 served to guests.
`FileUpgrade` writes `explicit_visibility = 'public'` on every file whose name starts with `admin_`
(case-sensitive, as OpenPNE 3 wrote it), whatever owner arm claims it, so the reference keeps
resolving for guests.

## file_bin

OpenPNE 3 stores upload bytes in `file_bin`, one row per `file` row; a count mismatch is rejected by
`FileBinMigration::preflight()`. The bytes are never copied: `FileUpgrade` keeps `file.id`, so the
migration re-points the `file_bin.file_id` FK from `file` onto `files`. A `--source-prefix` /
`--source-database` run first RENAMEs the source `file_bin` onto the app's (an `.ibd` move).
`snapshot()` records `MAX(file.id)` as the bound for a post-switchover rollback.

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

`openpne:verify-upgrade` (`UpgradeVerifier`) re-counts source and target without trusting the
runner's report. It is the pre-cutover gate on the build being deployed.

- **`manifest`** is the only check that reads the completion marker: it fails without one, or when
  the marker's hash differs from this build's manifest (the site was migrated by another set of
  steps), and passes an unverified marker with the fact in the detail, so sites rehearsed before
  manifests are not red for ever once re-run.
- **Check A**, per step: source rows under `effectiveFilter()` equal the recorded `rows_affected`,
  and that plus the step's `stampedTargetRows()` equals the target rows under `targetFilter()`.
- **Check B**: every `files` row has its `file_bin` row with the right length, no `file_bin` row is
  without its `files` row (the rewire validates none), the FK is rewired, and every `admin_*` file is
  public.
- **Check C**: no bare MD5 remains and no unknown password scheme exists.
- `ActivityTemplateCheck`, `TalkReadCursorCheck` and `BoardBumpCheck` re-derive what a post-walk
  pass wrote from the rows rather than trust its checkpoint, so a read cursor left at the schema
  default fails whatever its stamp. "Migrated" is the routing's own predicate, not an id match, since
  a native message can reuse the id of an activity that landed elsewhere. The template and
  read-cursor checks also require the pass's completed checkpoint; the board check consults none, so
  a site migrated before that pass existed verifies on its rows alone.
- `ClassicThemeCheck` only requires the stored `classic_theme` to be empty or to name a package on
  disk; it consults no checkpoint.
- **`AudienceCheck`** ("Audience distribution" below).

## Audience distribution

`AudienceCheck` covers every target column a step declares in `UpgradeStep::audiences()`, with the
source values that column's mapping reads.

- The mapped value is read through the step's own `columns()` expression and the FROM and WHERE
  `compile()` uses (`InsertSelectCompiler::compileQuery()`), so a row the step leaves behind is not
  counted; the source values through the SQL each `Audience` declares. A value whose source and
  target counts differ fails.
- Each declared source value lists the values its mapping was written for. Any other value fails, an
  `ELSE` arm's catch included: nobody decided that row's audience.
- Values are compared as bytes, so a variant a `_ci` collation would match (`Public`, `'4 '`) is
  reported rather than folded into the value it resembles.
- It checks the data against the rule, not the rule against OpenPNE 3: a wrong mapping writes and
  verifies the same, so each step's own tests pin its mapping.
- `group_messages` declares none: the flag decides whether a community thread lands at all, which
  Check A counts and the activity preflight reports.

## Site policy bodies

OpenPNE 3 printed `user_agreement` / `privacy_policy` as `nl2br()` of raw HTML with output escaping
off. `Op3PolicyMarkdown` rewrites them so `App\Support\MarkdownText` renders the same: a body without
tags has its Markdown constructs escaped, and a body with tags is `nl2br()`'d and converted with
`league/html-to-markdown`, stripping markup with no Markdown form. Deliberate difference: bare URLs,
`www.` hosts and email addresses are autolinked where OpenPNE 3 left them as text.

## Home notice

The Modern home shows `home_notice` ([home-issues.md](home-issues.md#routes)). `HomeNoticeStamp`
converts the `informationBox` gadgets in the home's `top` zone in the order Classic draws them, and
only when the home layout renders `top`, so a box the layout hid stays off the Modern home too; the
boxes it leaves are warned of by name. A row that already holds a notice stands. The Landing page
settings page saves `''` for an untouched notice, so a blank row is stamped over, and a completed
site never reaches the stamp. Once copied, the notice and the gadgets are separate values.

## Operator HTML

OpenPNE 3 printed the page inserts, the footers, a banner's HTML and the body of an `informationBox`
/ `freeArea` gadget as stored, with no `nl2br()`. The walk copies them verbatim, and
`OperatorMarkdownTransform` then writes a Markdown version of each beside it through
[`OperatorContentConversion`](../../app/Support/OperatorContentConversion.php); the conversion and
the losses it does not report are in [body-text.md](body-text.md#operator-text). `pc_html_head` has no
Markdown version.

Whether a Markdown value exists is read from the stored row, never from the setting's default: a
source row writes its conversion even when that is empty (an operator who emptied the footer, or a
value that was only a script, must not get the default footer back), and a missing source row writes
nothing. `GadgetConfigUpgrade` leaves `value_markdown` out of its copy and its verify count, since
the name belongs to this pass. A site already on OpenPNE 4 gets the same conversion from a data migration, kept apart from
the schema migration that adds `banners.markdown` because MySQL commits on `ALTER TABLE`.

A conversion that is not forced keeps Markdown another writer stores while it runs: a setting is an
insert the primary key refuses, a banner an `UPDATE … WHERE markdown IS NULL`, and a gadget's
`value_markdown` row is checked and written under the gadget's row lock, which the admin gadget form
takes too (`gadget_configs` has no unique key on the name).

`openpne:convert-operator-html` runs the same conversion outside an upgrade. Stored Markdown does not
record whether the conversion or an administrator wrote it, so HTML edited after the Markdown was
written reaches it only through `--force`, which also replaces Markdown edited by hand. An admin save
writes a Markdown value only once someone has written it, so a field left as it was stays
unconverted and a later conversion still fills it from the HTML.
