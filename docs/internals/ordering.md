# Ordering and paging

Every list a member scrolls is ordered by one **axis** — posting time, last activity, a place inside its
parent, an event's date, or a score followed by `id` — and cut into pages one way. This page is the
rule; the feature documents record how each list applies it.

## Axes

A list on the posting-time axis never orders by `id` alone: migrated rows carry OpenPNE 3 ids that
are not monotonic in time, and an id stands in for time only until the first backdated row. The MCP
comment feeds, and `list-diaries` / `list-topics` given a position, walk by id on purpose, as a
position rather than a time ([mcp.md](mcp.md#new-comments)).

An attachment's `number` is not unique within its parent, so every read that orders attachments by
it orders by `(number, id)`.

## The tuple

A time column is second-precise, so it is not a total order on its own: two rows written in one
second sit on a page edge in whichever order the engine's scan happens to return them, and an
OFFSET page then repeats one row and loses another. The
order is therefore always the time column **and a unique key**, in the same direction.

The key only has to be unique; it need not be monotonic (a notification's id is a random UUID). On a
pivot table it is the other half of the composite primary key. Across a UNION it is a pair no two
arms share — the mailbox's trash orders by `(sort_at, role, row_id)`, where `role` names the arm.

[`AdminList`](../../app/Admin/Lists/AdminList.php) adds the primary key, newest first, to whatever order the reader chose, so a list of
the admin panel names only its columns.

## Prev / next derive from the list

A "previous" or "next" link belongs to a list, so it is the next row **in that list's order**, found
by a keyset comparison on the same tuple: [`AdjacentDiaries`](../../app/Features/Diary/Queries/AdjacentDiaries.php)
walks the author's archive on `(created_at, id)`;
[`ShowDirectMessage`](../../app/Features/DirectMessage/Queries/ShowDirectMessage.php) walks the
mailbox on the box's own time column and row id. A link that walked `id` while the list walked
`created_at` would skip or repeat rows wherever the two disagree — which, on migrated data, they do.

## Keyset and offset

A **stream** — newest first, growing while it is read, consumed by scrolling — pages by keyset: the
client names the row it has and asks for what lies beyond it, so a row posted meanwhile shifts nothing.
An **archive** — a list a reader jumps into by page number — pages by OFFSET.

The keyset comparison is written out because MySQL 8.4 plans a row constructor behind an equality
prefix (a list scoped to one parent) as a filter over that prefix rather than a range from the cursor,
and a stream writes it
as `t <= ? AND (t < ? OR id < ?)`: SQLite cannot see that the two bound times are equal, so the
familiar `t < ? OR (t = ? AND id < ?)` becomes an index scan whose cost grows with the depth of the
page (16 ms for a page 190k rows into the list), while the leading range keeps every page at a few
index reads on both engines. A cursor is `{iso8601}|{id}`, opaque to the client, and names a
position rather than a permission; the id is the row's primary key, an integer or a UUID, the time
is the ATOM form the server emitted, to the second as the time columns are, normalized to the site
timezone on parse, and a URL carries the whole cursor percent-encoded as a query value.

Time-ordered feeds share one implementation, `App\Support\Stream`. The query handed to `StreamQuery::older` carries
the list's own scope, visibility and ownership included. The Modern component keeps the URL at the head
(`preserveUrl`), so a reload or a shared link starts there; a stream that wrote its cursor into the URL
would also collide with a second one on the page, so a page holds one stream. The Classic pager of a
stream offers "next" as the older page and "previous" as the head, never the page before: a stream is
read from its head, and a position in it is the cursor, not a page number. Every cursor page, rows or
none, offers the way back to the head on both surfaces, and one whose rows are gone since says there is
nothing older rather than calling the stream empty. Group talk and direct-message conversations keep
their own cursors: they page in both directions and around an anchor, which a feed never does.

Three client contracts follow from Inertia's data manager keeping the next cursor in its own state,
which it drops only for a prop the request named in `reset`, a header only the client can send. The
restore revalidation in `resources/js/lib/revalidate-on-restore.ts` names every scroll prop of the
current page there, and every other prop in `only`, since a `reset` alone narrows a reload to the reset
props; the timeline's "new posts" line names the props it depends on the same way. A reset gives the first page, which
would end above where the reader was after "Load more", so the restore also says how many rows it held
(`X-Stream-Held-Rows`) and `StreamRequest::rows()` answers with as many, up to 200: a new stream controller asks it for
its page size. Every other visit that lands on the same
page with its rows replaced rather than merged, a delete or a post redirecting back, carries no such
header, so every full render hands out a `streamGeneration` (`StreamProps::generation()`) that the
stream component is keyed on: a new value remounts it and its stored cursor with it, and a partial
"load more", which asks only for the rows, leaves it unchanged. Without either, the next "Older"
would skip the rows the reload replaced. A Classic tab from before a list became a stream still
holds a `?page=2` load-more URL; its rows route answers 400 rather than serve the head twice, and
the no-JS pager takes over.

A partial reload that names another prop of a stream's page moves no cursor: the answer carries
neither the rows, their scroll metadata nor a generation, and the client keeps the metadata it
holds.

A time column from `datetimes()` is nullable, and a row with no time has no place in the order:
the prev / next queries answer "no neighbours" for it rather than compare against NULL, a stream
leaves it out, and no cursor reaches it. The lists here rely on every write path filling the column,
which the upgrade tool does as well.

## One index per axis

An index follows a paging axis, not a WHERE clause: `(scope…, time column, id)`, one per axis a table is
paged along. Visibility ranges, block anti-joins and LIKE filters are applied while the axis index is
scanned and never earn an index of their own. The one WHERE clause that does is a site-wide window over
a time column, which the home issue's candidates cut once a day before ranking by score: it has the
shape of a posting-time axis and the alternative is a walk over every row of the table (measured on
MySQL 8.4 at 50k topics: 64 ms → 2.5 ms). That is a trade: a feed page's row query falls from a sort
over every visible row to a few index reads (its OFFSET count still scans the table), while a keyword
search whose hits are sparse or absent walks the whole axis index looking for them and runs slower than
the table scan it replaced (measured on MySQL 8.4 at 200k diaries: the feed 134 ms → 1.5 ms, a six-hit
search 0.23 s → 0.35 s). The feed is every member's page; the sparse search is the price, which
Modern's [search screen](search.md) bounds by reading one window of the axis per request.

The boards also carry a per-group posting-time axis, `(group_id, created_at, id)`, which no list pages
along: a group's [photos](group-boards.md#photos) walk it, and it keeps MySQL off the site-wide index for that LIMIT
(measured: 2.6 ms → 45 ms without it at 50k topics). `group_events` carries `(open_date, id)` for the
upcoming calendar, a window over the event date; the start time that orders one day's events is sorted
within that week and has no index.

A window query that groups its rows joins any other count per room rather than correlating it per
row: when MySQL sorts the range scan's rows for GROUP BY it evaluates a correlated projection once
for every row the scan returns, so the talk candidates' week-long window took 850 ms on its index
with the reaction count correlated per message and 47 ms with it joined per room. The story
candidates rank single rows and keep their correlated counts.

The `id` suffix is implied on both engines — InnoDB stores the primary key at the end of every
secondary index and SQLite stores the rowid — but writing it keeps the axis legible in the schema. A
UUID-keyed table is the exception: `notifications` orders by its UUID after `created_at`, which
SQLite's rowid suffix cannot serve, so a tie there is settled in a temp B-tree the size of that one
second (0.3 ms with seconds spread out, 8 ms with 20k rows in one second; MySQL scans the index
backwards either way). A site-wide index leads with the time column so that InnoDB does not adopt it
to back a foreign key; a scoped `(parent_id, time column)` index is adopted by design and is
replaced by creating the new one before dropping the old (errno 1553 on a drop that leaves the key
unbacked). `timeline_posts` is the exception on the site-wide side: its axis leads with the reply
flag, a foreign-key column, and is treated as adopted.

Lists bounded to one viewer's or one group's rows are left to the engine's sort: the mailbox boxes, and
the friend, block, friend-request and group-applicant pages, whose pivots carry no time-axis index. The
talk room list sorts on a correlated latest-message subquery that reads the `(group_id, created_at, id, member_id)`
index of `group_messages`; the conversation list ranks the viewer's mailbox rows with a window function;
in both the outer sort over the computed column is the engine's.

### The index of a deep page

MySQL 8.4 and MariaDB 10.11 plan a scoped page behind a cursor (`group_id = ? AND created_at <= ? ...
LIMIT 51`) by the equality alone, since the index then also gives the order: they start at the newest row
of the group and read down to the cursor. Neither fresh statistics nor the scope in the `ORDER BY` changes
that; naming the index does. The middle of a talk of 45,000 messages: 22,552 rows and 40 ms, 51 rows
and 0.5 ms with it named. A talk's reads name `GroupMessage::TIME_AXIS_INDEX`.

[`RowsReadPastACursorTest`](../../tests/Feature/Database/RowsReadPastACursorTest.php) counts the rows such
reads touch: a page and a clock look the same either way until there is a lot of data.

## A window of the axis

A condition that may match nothing, read along the axis, reads the whole site. The remedy is to cut the
axis by a number of rows before asking anything of them
([`StreamWindow`](../../app/Support/Stream/StreamWindow.php)): the last of the N newest rows is found on
the index alone, and the read stops there or at a full page. The search screen shows what one window
holds and offers the next ([search.md](search.md#one-window-per-request)).

The lists of friends' posts, `FriendFeed` and `ListFriendDiaries`, use it for a member with
`Member::MANY_FRIENDS` friends or more. Such a member's page is nearly always among the 5,000 newest
rows; asked by author, it costs an index read or more a friend. The window's answer stands when the
page is full or the window reached the end of the table, and otherwise the read by author runs. So the
rows are the same either way. Measured at 1M posts and 200k diaries, 3,000 friends:

| | MySQL 8.4 | MariaDB 10.11 |
|---|---|---|
| friend feed, first page | 68 ms → 8 ms | 50 ms → 8 ms |
| friend feed, near the oldest posts | 640 ms → 10 ms | 760 ms → 9 ms |
| friends' diaries, first page | 23 ms → 12 ms | 285 ms → 13 ms |
| friend feed when almost none of them post | 21 ms → 39 ms | 18 ms → 23 ms |

`TagFeed` does the same for a tag on 1,000 posts or more, which asked by tag has them all read and
sorted for each page: at 50k posts, 250 ms → 7 ms on MySQL and 210 ms → 7 ms on MariaDB.

Every read along the timeline's axis names the index, `TimelinePost::TIME_AXIS_INDEX`. Behind the reply
flag MariaDB does not start at a cursor but walks to it from the newest post, 0.7 s for a cursor
halfway through 1M posts.

## Counts after the cut

A count that rides in the projection (`withCount`, `withExists`) can be evaluated for every
candidate row rather than for the page: measured on MySQL 8.4, that is what happened when the plan
materialised a join before it sorted — the joined groups' recent topics and events, whose membership
`IN` is flattened to a join and streamed into the sort, paid for 3,265 counts to return 5 rows
(129 ms → 10 ms at 50k topics once the ids are named first and only the kept rows counted). A list
read along its axis index stops at the LIMIT, and a single-table filesort evaluated its counts after
the cut as well (the friend diary feed, `loops=5` under `EXPLAIN ANALYZE` with a 40k-row sort), so
those keep the count in the one query. The id-first read is for the joined shape, not for every sort.
SQLite evaluates them for every row it sorts, so a list with no index for its order, such as a member's
friends, counts after the cut on its account (`ListFriends`: 56 ms → 13 ms for 3,000 friends).
[`CountAfterCut`](../../app/Support/Database/CountAfterCut.php) is that second read: unlike `loadCount()`, it
survives a row deleted between the two.

## Correlated reads

A subselect that takes its parent's id from the outer query is planned once for every parent, without
the parent's values, and each engine misses something it would use for a bound one. Measured on MySQL
8.4, MariaDB 10.11 and SQLite 3.54, with 300 joined groups of 1,000 messages and 1M timeline posts:

- **The newest row per parent** orders by the parent column as well (`group_id DESC, created_at DESC,
  id DESC`), which changes no row. Without it MySQL sorts all of the parent's rows, or walks the
  site-wide time index until it meets one of them: 60 ms against 5 ms for 300 groups, 900 ms against
  30 ms for 3,000 friends. The reply flag, tested `IS NULL`, stays out of the order: with it both
  MySQL and MariaDB sort.
- **A range from a per-parent boundary** (a read cursor) is not correlated. MySQL and MariaDB read the
  whole parent and filter; with the boundary bound as a value they read from it. `UnreadTalkCounts`
  counts the rooms already chosen that way, one statement holding a subselect a room.
- **"Is there anything after the boundary"** asks for the newest matching row and compares it, rather
  than `EXISTS`, which reads a parent whole to answer no: `CountGroupsWithUnreadTalk` went from 405 ms
  to 1 ms on SQLite, 297 ms to 1 ms on MariaDB and 35 ms to 5 ms on MySQL.
- **A set reached from one member's rows** is joined from those rows. SQLite keeps an `EXISTS` where
  it is written and walks the outer table, so the unread conversation count read every message on the
  site (378 ms at 200k messages, 0.4 ms joined).

A count that depends on the row still waits until the page is cut (above): the room list's unread
counts were evaluated for every joined room, 167 ms of the sidebar on MySQL against 14 ms.

A count shown as a pill stops at 100, since the pill says 99+ from there. A member long away from a busy talk had
every message since counted on every page: 22,000 rows and 50 ms on MySQL.

## SQLite foreign-key indexes

Laravel's `constrained()` creates an index on MySQL, where InnoDB requires one for the constraint,
and none on SQLite, where a join on the column or a cascade from its parent scans the table. One
migration adds the missing index to every foreign-key column no index already leads, by
introspection rather than a driver gate, so MySQL gains no duplicate; an architecture test reads the
live schema and fails on any foreign key that no index leads. A new table declares `->index()` on its
foreign-key columns itself, or the test names the omission.

SQLite plans without statistics, so a single-column index is not always harmless: on
`group_message_mentions` a `member_id`-only index wins the correlated `EXISTS` of the room list over
the `(group_message_id, offset)` unique key and scans every mention of the viewer. On SQLite that
table, and `timeline_post_mentions` with it for the same shape, carry `member_id` followed by the post
column instead; on MySQL the foreign key's own single-column index stays, since with current
statistics InnoDB plans the unique key, though a freshly filled table may be planned before its
background statistics exist. `IS NULL` counts as an equality for the same purpose: a
`timeline_posts.in_reply_to_id` index alone made SQLite pick it for every feed's top-level filter and
sort the whole table per page (100k rows: 0.02 ms → 20 ms, with or without `ANALYZE`), so the feed
axis there is `(in_reply_to_id, created_at, id)` and the member axis `(member_id, in_reply_to_id,
created_at)`, each an equality on every filter the readers apply, so neither engine has an index
that looks cheaper; on MySQL the composite replaces InnoDB's own index for the key.

## Guards

A same-second fixture alone stays green wherever the engine's natural order already matches the key
(an index scan, a pivot's primary key, MySQL's handling of a tie), and which engine that is differs
per query. Such a list also pins its `order by` clause through the query log
([`PinsOrderBy`](../../tests/Support/PinsOrderBy.php)); the pin is the assertion that bites on both
engines.

[`TimeOrderTiebreakTest`](../../tests/Feature/Architecture/TimeOrderTiebreakTest.php) requires a
unique-key tiebreak after every literal order in `app/` by a time column, `sort_order`, `number` or
`position`, except one on a column unique in its own query, which it lists per file with its reason. The
guard sees the width of the code base and no deeper than one chain: an order built from a variable, spread
across statements, made after the rows were read, or written inside a raw select's window clause, is invisible to it, and every stream and paged list also pins its SQL as above.
