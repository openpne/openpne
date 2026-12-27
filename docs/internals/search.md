# Search

Modern's search screen, `/search/{kind}`: one keyword box, and a tab per kind that searches that kind
alone. The kinds are the cases of [`SearchKind`](../../app/Features/Search/SearchKind.php): diaries,
timeline posts, topics, events, calendar entries, groups, talk and direct messages. Members are the last tab, on their own page
(`/member/search`), whose form has fields no other kind has. No list mixes kinds and no tab carries a
count, since either would read every kind for each search.

A kind goes with its unit ([feature-toggles.md](feature-toggles.md)), and diaries also with the diary
search settings ([diary.md](diary.md#search)): switched off, it has no tab and its URL answers 404.

Bare `/search` leads to the first kind offered. With a query of OpenPNE 3's it is still OpenPNE 3's
`global_search`, which Classic's search box gadget submits to. Classic keeps the searches OpenPNE 3
had, one per screen, so a Classic reader who opens `/search/{kind}` is sent to that kind's, and for a
kind that had none to its own list: the timeline, the joined groups (for the calendar and the talk) or the mailbox.

## What is found

[`SearchEntries`](../../app/Features/Search/Queries/SearchEntries.php) looks among the rows the kind's
own site-wide list would show the reader, through the same scopes. Every term must match, each in the
title or the body where the kind has both; a group is found by its name. Comments and replies are not
searched, which a search that found nothing says, with the way to the other tabs. How text compares, and which keywords are refused, is
[text-comparison.md](text-comparison.md#search-and-name-order).

**Talk** is that of the groups the reader has joined, the rooms their own list shows: the talk of an open
group is readable without joining, and is searched [inside that group](group-talk.md#search). **Messages**
are what the reader's conversations show, so neither their own trash nor a draft is found. Like the two
screens they lead to, neither hides an author who has blocked the reader. A result of either is quoted
from just before the term and is a `?m=` link, which opens the conversation on that message.

**Calendar entries** are those of the groups the reader has joined and the reader's own, as on the [calendar of every group](group-calendar.md),
by title, place or note. They come by the day, the latest first: what is planned, then what goes on repeating, which stands at today, then what is over. A result
opens the calendar on its day, of one that repeats on its next, or its last once it has ended. A reader still paging at midnight may miss some of
those that repeat, as they move on with today. A day is compared as written, which is why
[`SearchCalendarEntries`](../../app/Features/GroupCalendar/Queries/SearchCalendarEntries.php) does not share the window's code.

### Found elsewhere

A search that found nothing, of members too, names the other tabs that do hold the keyword
([`FoundElsewhere`](../../app/Features/Search/Queries/FoundElsewhere.php)), talk first: the search opens on diaries, and on a small site most of what is looked
for was said in talk. Each kind is asked for one row out of one window, and none is begun after half a second, so on a
large site some may go unnamed; the page therefore says where something is and never that a kind has nothing. Members, one short query, are always asked.
The MCP tool answers the same in `foundIn`, without the members, and says in `tryNext` what to do: read on, look in those kinds, or for one word alone.
Where a first search came to its end and nothing was found that has all of several words, it names up to three of the words with the kinds that hold each alone,
within another half second shared among them: an AI looks for the whole question at once,
and a small one gives up after that.

## One window per request

A `LIKE` that starts with `%` uses no index, so a term nobody wrote reads every row there is. A request
therefore reads at most `SearchKind::window()` rows from its cursor back: 100,000 timeline posts, which
hold 140 characters at most, or 20,000 of a kind with a longer body. The search inside a talk shares
[`SearchWindow`](../../app/Features/Search/Queries/SearchWindow.php) and counts 50,000 of the group's
own messages; the talk tab counts as many, of all the joined groups together. A request stops earlier at a full page.
The window counts rows before visibility is asked, so what it costs does not depend on the reader.

When a request stops at its window with a page not full, the answer says how far back it read
(`searchedTo`, a day) and the button under the list [reads on](#reading-on). A site with fewer rows than a window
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

The talk tab for the same missing term, where 1M messages lie in 200 groups. The first window's cost is
mostly in finding its edge, which reads the index entries of every joined group:

| | one window, in groups holding 9k | holding 420k | holding all 1M | whole, all 1M |
|---|---|---|---|---|
| MySQL 8.4 | 0.06 s | 0.28 s | 0.57 s | 2.3 s |
| MariaDB 10.11 | 0.06 s | 0.27 s | 0.50 s | 2.6 s |
| SQLite 3.54 | 0.03 s | 0.09 s | 0.20 s | 1.2 s |

### Reading on

An old entry can lie dozens of windows back, so one press reads on until something is found or nothing is
left. Both ends do a part of it:

- A request that carries a cursor reads window after window until its page is full, the end is reached, or a
  second has passed ([`ReadOn`](../../app/Features/Search/Queries/ReadOn.php)). The first request of a search
  still reads one window alone. A page Back restores reads on until it has the rows it held.
- The page asks again by itself while a request brings no row (`found` of
  [`LoadOlder`](../../resources/js/components/load-older.tsx)), and shows how far back it has come. Stop ends it
  after the request under way. An answer that leaves the cursor where it was brought no page: the site was
  updated since the page was opened, and the page reloads.

The second is there for the budget: a member has 30 search requests a minute, and one window a request
would spend them on a single old entry. The MCP tool reads on within a call in the same way, and leaves the
next call to its client.

Over 1M diaries and 3M top-level posts, a missing term takes this many requests to the end:

| | diaries, one window each | diaries, reading on | timeline, reading on |
|---|---|---|---|
| MySQL 8.4 | 50 | 6 (5 s in all) | 6 (6 s) |
| MariaDB 10.11 | 50 | 8 (7 s) | 8 (8 s) |
| SQLite 3.45 | 50 | 3 (2 s) | 3 (2 s) |

### Messages are read from two sides

What a member sent is found by the index on `direct_messages.sender_id` and what they received by the one
on `direct_message_recipients.recipient_id`. The second carries no time, so a window cut by time would read
every row the member received.
[`SearchDirectMessages`](../../app/Features/DirectMessage/Queries/SearchDirectMessages.php) orders by the
message's id instead, which grows with its posting time: the upgrade keeps OpenPNE 3's ids, and a draft
sent later keeps the time it was begun. It counts 20,000 messages on each side and stops at the newer of
the two edges, so no message between them is passed over.

For a missing term, of 600k messages of 150 characters on average: a member with 20k sent and 20k
received takes 0.31 s on MySQL, 0.33 s on MariaDB and 0.12 s on SQLite; one who sent 290k takes 0.09 s,
0.10 s and 0.02 s, against 1.1 s, 1.0 s and 0.2 s for reading them all. The receipts' index is not in
the order of the messages, so finding the received side's edge sorts all the member's receipts: one who
*received* 290k waits about 0.5 s a request on MySQL, and as much on SQLite.

### The indexes are named

Both reads name their index. Left to choose, MySQL found a timeline window's edge by a skip scan of the
author index and a sort of every post (0.4 s for the edge alone), and MariaDB read a window that was a
fifth of the table by walking past its lower bound to the end (1.1 s against 0.4 s). Both did the
latter with a quarter of a talk (0.53 s against 0.19 s). An index hint fails
the query when the index is gone, so a migration that replaces one of these indexes changes the name
here too; the screen's tests run every kind.

## The screens with a total

The searches OpenPNE 3 had, of diaries and of topics and events, show how many entries matched and a page
number, so they read every row they search. `paginate()` counts first and reads the page after, and a term with fewer matches
than a page has makes the second read the whole table again.
[`PageAndTotal`](../../app/Support/Database/PageAndTotal.php) takes both out of one read: `COUNT(*) OVER ()` in a
derived table, ordered outside it. Ordered inside, MySQL walks the index on the time and looks every row up.

Seconds for five matches among 1M diaries, with a 128 MB buffer pool:

| | counting first | one read |
|---|---|---|
| MySQL 8.4 | 11 to 13 | 5 to 6 |
| MariaDB 10.11 | 19 | 7 |
| SQLite 3.45 | 3 to 4 | 1.5 |

A term with no match, or found in up to a fifth of the diaries, takes as long as before. One found in
nearly all of them takes longer, since the derived table then holds every row: 7.0 s against 4.4 s on
MySQL 8.4 for a million matches, 1.0 s against 0.4 s on SQLite. A page past the last is counted a second time.
