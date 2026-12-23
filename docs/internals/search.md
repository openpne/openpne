# Search

Modern's search screen, `/search/{kind}`: one keyword box, and a tab per kind that searches that kind
alone. The kinds are the cases of [`SearchKind`](../../app/Features/Search/SearchKind.php): diaries,
timeline posts, topics, events and groups. Members are the last tab, on their own page
(`/member/search`), whose form has fields no other kind has. No list mixes kinds and no tab carries a
count, since either would read every kind for each search.

A kind goes with its unit ([feature-toggles.md](feature-toggles.md)), and diaries also with the diary
search settings ([diary.md](diary.md#search)): switched off, it has no tab and its URL answers 404.

Bare `/search` leads to the first kind offered. With a query of OpenPNE 3's it is still OpenPNE 3's
`global_search`, which Classic's search box gadget submits to. Classic keeps the searches OpenPNE 3
had, one per screen, so a Classic reader who opens `/search/{kind}` is sent to that kind's, and to the
timeline for the kind that had none.

## What is found

[`SearchEntries`](../../app/Features/Search/Queries/SearchEntries.php) looks among the rows the kind's
own site-wide list would show the reader, through the same scopes. Every term must match, each in the
title or the body where the kind has both; a group is found by its name. Comments and replies are not
searched. Talk has no tab: it is searched [inside one group](group-talk.md#search). How text compares, and which keywords are refused, is
[text-comparison.md](text-comparison.md#search-and-name-order).

## One window per request

A `LIKE` that starts with `%` uses no index, so a term nobody wrote reads every row there is. A request
therefore reads at most `SearchKind::window()` rows from its cursor back: 100,000 timeline posts, which
hold 140 characters at most, or 20,000 of a kind with a longer body. The search inside a talk shares
[`SearchWindow`](../../app/Features/Search/Queries/SearchWindow.php) and counts 50,000 of the group's
own messages. A request stops earlier at a full page.
The window counts rows before visibility is asked, so what it costs does not depend on the reader.

When a request stops at its window with a page not full, the answer says how far back it read
(`searchedTo`, a day) and the button under the list reads the next window. A site with fewer rows than a window
never sees this: its first answer is complete.

`searchedTo` travels inside the `entries` scroll prop, next to the rows, because a "load more" asks for
that prop alone; Inertia appends the rows and replaces the rest of it. A row read twice, such as a topic
that moved back when its newest comment was deleted, replaces the one already listed.

The row a window ends at may be one the reader may not see, so this screen encrypts its cursors and
`searchedTo` names a day rather than a time. Other streams take their cursors from rows the reader was
shown and leave them readable.

Measured with 1M top-level posts among 1.3M timeline rows and 200k diaries of 500 characters on
average, everything in memory, one request for a term that is not there:

| | whole table | one window |
|---|---|---|
| timeline, MySQL 8.4 | 2.06 s | 0.24 s |
| timeline, MariaDB 10.11 | 1.80 s | 0.21 s |
| timeline, SQLite 3.54 | 0.63 s | 0.09 s |
| diaries, MySQL 8.4 | 1.04 s | 0.14 s |
| diaries, MariaDB 10.11 | 1.39 s | 0.16 s |
| diaries, SQLite 3.54 | 0.43 s | 0.05 s |

A term found often fills its page in 25 ms or less on each engine.

A talk of 400k messages among 1M, 40 characters on average, for a term that is not there:

| | whole talk | one window |
|---|---|---|
| MySQL 8.4 | 0.68 s | 0.10 s |
| MariaDB 10.11 | 0.70 s | 0.10 s |
| SQLite 3.54 | 0.24 s | 0.04 s |

Both reads name their index. Left to choose, MySQL found a timeline window's edge by a skip scan of the
author index and a sort of every post (0.4 s for the edge alone), and MariaDB read a window that was a
fifth of the table by walking past its lower bound to the end (1.1 s against 0.4 s). Both did the
latter with a quarter of a talk (0.53 s against 0.19 s). An index hint fails
the query when the index is gone, so a migration that replaces one of these indexes changes the name
here too; the screen's tests run every kind.
