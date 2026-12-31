# Home issues

Once a day the site publishes an **issue**: a front page of what has happened since the last one.
It is built by the publisher — run by the schedule at 06:00 (later by the host's offset, if it sets one),
or by the first read of the front page after 06:00 ([below](#publish-on-read)) — stored as a numbered row plus a ledger of what it featured, and
re-resolved from its sources every time it is read.

Its purpose is that **every member meets the same page**, as with the front page of a newspaper: what everybody has
seen is something to talk about. A block that differs from reader to reader belongs on the "What's new" digest, which is
each member's own, and not here. What a reader may not see is still left out for them, and a very long list of
birthdays leads with their friends.

## An issue is a ledger, never a copy

[`home_issue_items`](../../database/migrations/2026_08_27_000002_create_home_issue_items_table.php)
holds a section, a rank inside it, and a reference to the source — a morph alias and an id, no title,
no body, no excerpt. **Derived text is never shown without its source.** The page resolves every row
back through that source's own gate at render time, so an issue shows what the reader may see now
rather than what was true the night it was built: a diary made private after publication renders as
nothing, and so does a deleted one.

That is also why `source_id` carries no foreign key and why these rows are **not** swept when their
source goes. A dangling reference renders as nothing, and it is exactly what the never-again rule has
to remember — sweeping it would let a deleted-and-reposted item lead the page a second time.

## Eligibility: every member may read it

An issue has no viewer. It is one page, the same for everybody, so the only content it may carry is
content **every signed-in member may read**. Each source answers that with the rule its own feature
already uses, minus the per-viewer half (a block is a relation between two members, and the publisher
is neither of them — the page applies the reader's blocks when it resolves the row). Each source's
rule and score are its `*Candidates` query in
[`app/Features/Home/Queries`](../../app/Features/Home/Queries).

**An event scores its RSVPs as well as its comments**, because a gathering draws interest in two ways
and one of them is silent: fifty people signing up without saying a word is the bigger news.

**`is_default` is not the predicate.** It marks a group every member who registers is enrolled into,
as in OpenPNE 3. It says who is *in* a group, never who may *read* one: a default group can be
members-only and an ordinary one can be open to the whole site. Using it here would answer a question nobody asked.

Newcomers include AI accounts and members an administrator has banned from logging in, matching the
member lists an issue sits beside — `is_login_rejected` gates logging in and receiving, not being
seen ([`SearchMembers`](../../app/Features/Member/Queries/SearchMembers.php)). `members.created_at`
is nullable, and a null instant is in no window, so a row from before the column was stamped stays
out on the range alone.

## A day runs 06:00 → 06:00

**A day of happenings is not a calendar day.** It starts when the issue goes out and runs to the
next one, so what a reader is handed at 06:00 is everything since 06:00 the morning before.
[`HomeIssueDay::of()`](../../app/Features/Home/Data/HomeIssueDay.php) is that rule as arithmetic —
the instant, less the publishing hour, to its own midnight — and a window `(start, end]` covers the
days `of(start)` … `of(end − 1s)`.

**`issue_date` is the last day the window covers**, which is what the page is addressed by. The scheduled 06:00 run on the 28th covers `(27th 06:00, 28th 06:00]` and is therefore **the
27th's issue**; the first issue ever spans seven days and takes the last of them. Dating either by
the day the run happened would address yesterday evening's posts by today's date, which is the
one thing a dateline may not do.

**A window closes on a boundary, never on the clock.** The scheduled run lands a second or two past
06:00, and an issue closed at 06:00:01 would be dated the day it went out and leave the next window a
second short of a day; so the scheduled window closes on the last 06:00 at or before the run
([`PublishHomeIssue::window`](../../app/Features/Home/Actions/PublishHomeIssue.php)), and
`published_at` is always a boundary. A run by hand at 18:00 therefore publishes the same issue the
schedule would have — the day that closed at 06:00 — and finds it already published if the schedule
ran; what has happened since waits for the next issue.

The page reads the same rule twice more. Its band names the days **what this reader is shown was
born on** — one day usually, a range when the stories, talk, newcomers and groups it shows span
more. Days in the window that nothing came from do not widen it, nor does a row the gate withheld
from this reader, so two readers of one issue can see different ranges; a row born exactly on 06:00
belongs to the day it closes, as the window's own last day does, and no day outside the window is
ever named. With nothing left to show, the band names the window's days. The colophon states the two
instants the window ran between, because a reader seeing last evening under yesterday's date needs
to see where the day was cut. `isCurrent` means the issue is the last one that could have come out
(`HomeIssueDay::latest`), not that it is dated today; the page does not read it, and names a day
"yesterday" by the site's calendar instead ("Rendering").

## The window, and quiet days

An issue covers **`(previous issue's published_at, the last 06:00 boundary]`** — open at the start,
closed at the end. Consecutive issues share their boundary instant, and a row written exactly on it
belongs to the issue that closed on it, not to both. The lower bound is read from the stored row
rather than assumed from the schedule, so an issue that ran late still covers exactly what the one
before it did not, and the first issue ever reaches back seven days because there is no row to read.

What is eligible is what was **born** in the window: the source's own `created_at`. An old post that
drew comments this week is not news again — the comments are, and they are not what the ledger
features. The score is then the cumulative count at publish time, so an old-but-still-busy thread
cannot win a place it is not eligible for.

**A quiet day gets no issue.** If stories, talk, newcomers and new groups are all empty, the
publisher writes nothing and the next run's window simply spans the gap. Upcoming events do not
count: the calendar is not news, and the same gathering is worth listing every day until it happens,
so an issue it could trigger would come out every day of a quiet month saying nothing new.

## Never again — per section

A non-recurring section never features a source twice, across every issue there has ever been. The
memory is the ledger itself, read by
[`HomeIssueLedger::excludeFeatured`](../../app/Features/Home/HomeIssueLedger.php), and every
candidate query of such a section applies it.

**The rule is scoped to the section, always**, because the bands ask different questions about the
same row. A group featured for being new is still news for what was said in it; an event that led a
story is still worth listing on the calendar. [`HomeIssueSection::recurs()`](../../app/Features/Home/HomeIssueSection.php)
says which sections keep no memory at all — talk and the calendar — and asking the ledger about one
of those is an error rather than a question with an answer.

## Ranking, caps and the tiebreak

Each section has a cap (`HomeIssueSection::cap()`). It is a cap, not a target — a slow day publishes
fewer and the page never pads.

Stories are four separate queries merged into one band. The merged order is **score descending, then
the newer one, then the higher id**, and rank 1 is the lead. Newcomers and new groups are newest-first
and carry no score.

The calendar is soonest-first, an event without a start time ahead of the others of its day, and runs
from the **publish day's own midnight** to seven days out. Which events it holds is settled at
publishing; their order is taken again at each reading, since a row shows the event's day and time as
they are now.
`open_date` is a date, not an instant, so bounding it at the 06:00 publishing time would drop the
day's own events — and an event today is still ahead of the reader, whose join window runs to the day
after it ([`GroupEvent::isClosed`](../../app/Models/GroupEvent.php)).

[`PublishHomeIssue`](../../app/Features/Home/Actions/PublishHomeIssue.php) takes one story to **pin** to the lead.
A pin ignores the window and the ledger — that is what pinning is for — but
not eligibility: it must exist, its unit must be on, and every member must be able to read it, or it is dropped and the plan reports it. The algorithmic stories shift down under
it, the cap still holds, and a pin the algorithm also chose is not featured twice.

## Frozen stats are provenance

`score` and `stats` record why a row outranked another on the night it was chosen. They are **never
displayed and never re-read as current truth** — the page reads live counts from the source, like
every other screen.

## Schedule and idempotency

[`openpne:publish-home-issue`](../../app/Console/Commands/PublishHomeIssueCommand.php) runs daily at
06:00 on the site's clock, later by the host's offset if it sets one ([`routes/console.php`](../../routes/console.php),
[runtime.md](runtime.md#scheduled-tasks)): the run moves, the boundary does not. It runs inline and in the foreground: a handful of capped
reads and one insert, seconds rather than minutes.

Nothing guards a double run but the database. `home_issues.issue_date` is unique, and that uniqueness
**is** the guarantee: a second run the same day finds the issue and writes nothing, and two runs that
overlap resolve by one of them reporting what the other wrote. There is no job
to deduplicate and nothing to unwind.

A run takes the lock on the highest number first and only then reads the archive — the last issue its
window chains from, whether the day is published, what earlier issues carried — so a run that waited
on another writer plans over what that writer committed. SQLite compiles `lockForUpdate` away, but a
transaction there begins holding the write lock, so the loser waits for the winner's commit and finds
its issue. On MySQL the two runs can deadlock on the locking read — on an empty table, which has no
row to lock, on their inserts — and the retry finds it too.
The loser answers with the issue the winner published; a failed write with no issue for the day, and a
run that cannot begin within the busy timeout, stay loud.

`--date=YYYY-MM-DD` publishes a past day from **its own** window — `(D 06:00, D+1 06:00]`, with
`published_at` at the end of it — rather than chaining from the last issue. It refuses a day
already inside a published issue's window, checked before the lock, so a backfill run at the moment
of the scheduled one can still overlap the issue it publishes: a backfill names every day it wants, so it cannot re-report
a stretch an issue already covers — and a chained window is as long as the gap it closed, the first
one a week. `--dry-run` reports what an issue would hold without writing it, with or without a date.

Backfilling an archive therefore runs **oldest day first, on an empty ledger**: the never-again rule
is not date-aware, so a day filled in after a later one can only feature what that later one left.

[`openpne:rebuild-home-issues`](../../app/Console/Commands/RebuildHomeIssuesCommand.php) is that
backfill applied to days already published, for when what qualifies has changed: an issue is a ledger
of what the rules admitted on the day it was written, and it does not re-read them. From `--from`
(by default the day the earliest issue's window opens in) to the last day that has closed, it drops
every issue and republishes each day over its own window, oldest first, so the ledger is rebuilt in
the order it would have been written and the numbers count on from the issues left standing — a day
that was blank and now is not takes the number its date falls on, and every later issue moves up
one. A chained issue inside the stretch becomes one issue per day; an issue reaching back past
`--from` is refused with the day to name instead — which, for an archive whose issues closed off the
boundary (published before windows snapped to it), is every day back to the first: rebuild such an
archive whole. The whole rebuild is one transaction, which is what makes `--dry-run` exact: it runs
the rebuild, numbers included, and rolls it back. It takes the same lock before its checks and the
drop read the archive, so a publish that lands during a rebuild, a dry run included, waits for it and
then plans over the rebuilt archive. On MySQL a publish retries a lock wait that times out, so it
fails, as any failed publication does ([Publish on read](#publish-on-read)), only once a rebuild
outlasts three of them; on SQLite, once it outlasts the busy timeout. Run it away from the scheduled
run all the same.

### Publish on read

The schedule is not what the front page depends on. Before the front page ([Routes](#routes)) renders,
[`PublishDueHomeIssue`](../../app/Features/Home/Actions/PublishDueHomeIssue.php) compares the latest
issue's `published_at` with the last 06:00 boundary, and when that boundary has passed unpublished it
runs the publisher as of the boundary — the same window, the same date, the same `published_at` the
scheduled run would have written. A host with no cron therefore has the same front page as one with it;
a day's issue appears on the first visit after 06:00 rather than at the scheduled run, and the first reader of
the day pays the publication, seconds — longer if a rebuild holds the lock. A reader who arrives before anyone else in a week publishes
one issue spanning the week, which is the chained window above.

The attempt is made **once per boundary**, through `Cache::add` on a key named for the boundary's
date, because a blank day leaves no row to find and would otherwise be planned again on every
request. The scheduled run takes no such key — it has no need to, the row it writes is what stops
the next visit — and a run by hand after a spent attempt still publishes, as it always did. A
publication that fails is reported and the page renders the previous issue, and the attempt holds the
boundary for a short while (`PublishDueHomeIssue::RETRY_SECONDS`) rather than the day, so a transient
failure costs a late issue and a lasting one costs a plan per hold rather than per request. A failure that never reaches the
handler — the request's time limit, which the CLI does not have — spends the whole day, so a site
whose publication takes longer than a request may keep the schedule. After a spent attempt every read
of the front page that day still costs one cache read, until the next boundary moves the key.

Only the Modern front page publishes. The archive and month pages render the issues there are, so a
reader who opens one of them directly on a host without the schedule sees the day as not yet
published until someone reads the front page. Where `/` serves the digest instead, reading `/`
publishes nothing either.

This is not OpenPNE 3's `daily_news_day`, which was a digest **mailed** to members on administrator-
chosen weekdays; that is [not ported](../../app/Support/SnsSettingKey.php). An issue is a page on the
site, published every day there is something to say.

## Rendering

Reading an issue is the ledger asked again. [`ShowHomeIssue`](../../app/Features/Home/Queries/ShowHomeIssue.php)
loads the rows, resolves the sources one read per table, and puts every row through
[`HomeItemGate`](../../app/Features/Home/HomeItemGate.php) — the source's own rule, for the member in
front of it, with the "every member may read it" half asked again — so, for one, a board whose group
is no longer `Everyone` drops for a member of that group too. A row that does not answer is **dropped
in silence**: no placeholder, no gap, and no count of what was withheld, because any of those would
report the existence of something the reader may not know exists.

**A withdrawn author is not a refusal.** The record stands and every shape here draws the byline as a
withdrawn member, a message in a talk excerpt included.

**A story is a headline, a dek and a picture — never a body.** A front page is where a reader
chooses; the place to read a story is its own page. So nothing a body would need travels with a
story: no rendered HTML, no entity ranges, and no [link card](link-cards.md), which previews a link
the reader has not been shown and has no body here to be shown in.

What ranks a story is the **room it gets**, not how much of it is printed: rank 1 leads across the
width over a 16:9 picture, ranks 2 and 3 are a pair of cards at 4:3, and the rest are rows with the
picture as a square beside the words. A story with no picture keeps its rank and reads a line
further. The payload is still one ranked list in one shape — the placement is the page's decision.
Every story and talk card opens on its kind's mark ([modern-frame.md](modern-frame.md), "Content
kinds"), which carries a board entry's group as well, so the byline does not repeat it.

**An issue opens on a band**: the days' name, the neighbouring days either side of it, and, on the
newest issue, when the next one comes (06:00) where the step forward would be. On the front page the
name is a phrase and the `h1`, and calls a day "yesterday" by the site's calendar, not by the 06:00
day: before 06:00 the latest issue is two calendar days back. A past day's page is a page of the
section, as its month is: the section's name is the `h1`, and the band names the days alone under it.
That name opens the month below the band, each day with an issue a link to it, the day being read
marked and the month page at its foot. The mark is on the issue's date, which the band's days can stop
short of, as on the month page; the month is one read of its issues' dates.

**Each block is one link**, stretched over the whole block ([`stretchedLink`](../../resources/js/components/ui/surface.tsx))
and named by its headline, so nothing inside it may be a link of its own: a byline names rather than
navigates, and a talk card is named by its room and prints its mentions as text.

**A burst is resolved live, and only its window is remembered.** The count is the stretch's current
count. What is printed is the **last six messages of the window**, oldest first, each drawn as the
room draws it — author, time, body and the pictures the reader may have, gated per file the same way
a glimpse is ([`TalkSampleDigest`](../../app/Features/GroupTalk/Queries/TalkSampleDigest.php)). There
is no separate row of faces and no picture grid — an excerpt carries both.

Every optional section key is absent rather than empty, so nothing on the page has to decide what
`[]` means, and an issue whose stories all dropped but one is simply an issue of one.

## Before the first issue

A new site has no issue until the first 06:00 after someone writes something, a quiet week being no
issue at all. Until then the front page lists **the newest posts, live**
([`RecentPosts`](../../app/Features/Home/Queries/RecentPosts.php)), and the first issue ends the list
for good. Nothing about it is stored: it is no issue, features nothing the ledger would have to
remember, and is on no archive page.

What it may hold is what an issue may: the same candidates, the same per-reader gate, so a member's
own friends-only diary is not on it either. It differs in three ways. The order is newest first,
because a member who has just posted looks for it at the top. A story has no age limit, because a site
moved from OpenPNE 3 may hold nothing from this week. And the authors who block the reader are left out by the
query as well as by the gate, so that their posts cannot fill the list and then drop out of it. Rooms
talked in are read over the days the first issue reaches back, up to now.

The posts are rows with no lead, above the welcome. The band leaves out the 06:00 update, which would
be untrue of a list that changes with every post.

## Waiting for your answer

The "What's new" digest opens with what waits for the member alone: a group's administration offered to them, requests to
join their groups, friend requests, and the unanswered polls of their groups. A poll is there only when it has a deadline,
as one without would stay at the top for good for a member who leaves it, and never to who asked it. A member who will not
answer puts it away (`poll_passes`), as a request is declined; it goes from here alone, and the poll still takes their vote. The first five to end
are listed and the rest counted; a diary's or the timeline's are addressed to nobody in particular and are left out. The
frame is absent when nothing waits. Unread messages stand below in a frame of their own, since they ask for no answer.

None of this is on the front page, which is the same for every member. Classic keeps OpenPNE 3's cautions and has no line for polls.

## First steps

For 30 days after joining, the "What's new" digest opens with what a member has yet to do: a profile
image, a self-introduction, a group to join
([`FirstSteps`](../../app/Features/Home/Queries/FirstSteps.php)). A line goes once it is done, whichever
way it was done, and the × puts the whole card away for good. A line is left out where there is nothing to do it
with: no such field to write in, groups switched off, or none on the site. A request to join that waits
for an answer counts as done.

While the card is there the welcome panel, which greets the members of a new site, is not, so that a page has
one greeting.

## Today's birthdays

The front page names the members whose birthday is today, above the band, as the band names a day that is
over. **They are read live and are no part of the issue.** The ledger would lose most of them on a small
site, where a quiet day publishes nothing, and an archive would keep a list of birthdays under each past day. So a past day's
page has none, a front page with no issue yet still has them, and the day is the calendar's, from
midnight, not the 06:00 day.

[`BirthdaysOn`](../../app/Features/Profile/Queries/BirthdaysOn.php) lists a member whose birthday
field every member may read, the viewer included. One kept to friends is left out for a friend too,
who finds it on the profile: a member who chose a narrower audience did not ask to be announced. A
member who blocks the viewer is left out, and so is one whose login an administrator has stopped: a
newcomer is news of one day, but a birthday would be announced every year for someone who cannot come
to read the wishes. The year is never sent, and February 29 is kept on March 1 in a common year, as in
the Classic birthday box. The list is capped with friends of the viewer
first, and says how many more there are.

It reads `value_datetime` alone, as the Classic birthday box and the member search do, so a birthday
imported with its year withheld ([member-profile.md](member-profile.md#storage-model)) shows on the
profile and is not listed. Every member's birthday is looked at on each visit, in an index that holds
all the date and the visibility need; the member's own row is read only for those born that day.

## The year in review

`/home/{y}` tells a whole year on one page, January first: up to three posts of each month
([`YearReview`](../../app/Features/Home/Queries/YearReview.php)), a diary, a topic, an event on the day it was held, or a
timeline post with a picture or an answer. The page of a year opens on December 26 and stays. The front page leads there
from that day to January 7, above the band and without a card around it, as it is no standing part of the page. With fewer than
four pictures it is one row with one of them, since a strip of one would fill half a phone's screen. A year with
fewer than three posts is not led to. Leaving its block out in the look editor turns the whole of it off: the page is not
found, its links are drawn as no card, nothing is chosen, and the members' setting is not there.

**The same for everybody.** Which posts they are is chosen once a day, and once a month for a year that is over, and
kept in the cache. A post with a picture goes first, then the most answered: answers alone would favour the saddest news a
community has had. Every member's first goes before anybody's second. Any page but the review itself leaves the choice to
after its answer and does without until then, since a large site takes seconds to go through a year.

**What may be there is less than what may be read.** It is open to every member, as a story of an issue is, and its
author is still a member, is no AI account, may sign in, and has not turned it off in the settings. A topic kept from talk is not
there, since it holds what others said and only its author could be asked; the talk itself is. With one of the messages it was kept from deleted, it counts as taken off. It is left out for a
reader when either of the two blocks the other, on a board too, where a block otherwise hides nothing. All of this is
asked at every reading, and the next post of the month takes the place: a dozen of each month are kept, picked by the same
turns, so that they are of as many members as there are.

**Talk is there too, for a community that lives in it.** The rooms are those whose board and talk every member may read, which
is what the front page asks, so that who has joined one makes no difference; direct messages are never there. A message is
worth coming back to when it has a picture or at least two others have answered it, by a reply or a reaction
([`TalkMoments`](../../app/Features/Home/Queries/TalkMoments.php)); a sticker is not. All the rules above hold for it as for
a post. Within a month, days take turns as members do, since one outing brings many pictures, and one
conversation gives one entry. Talk fills what the posts of a
month leave of the three. Where a year has ten times as many messages as posts, two messages have room beside however many posts.

A message without a picture is read with the one it answers and up to two answers, or, where nothing names it, with what was
said in the half hour after it. Each of those is held to the same as the message, one by one, and goes from around it when its
author has opted out, is blocked, or has it deleted.

The author and an administrator can take a post off for everyone on the page itself (`look_back_omissions`); the post is
untouched. It stays in the choice, and the page is sent it for those two alone, to be put back. The counts at the top are of
what every member may read.

**Thoughts on it are ordinary posts that quote it.** The page and each month lead to writing a diary, a timeline post or a
talk message that starts with the link, `/home/{y}` or `/home/{y}?month={m}`, passed as `quote` and accepted in that shape
alone. The link is drawn as an [internal card](link-cards.md#links-to-this-site-are-never-fetched), which has no
record: `internal_record_id` is `year * 100 + month`, and what it says is the reader's own view of the review. The cards of a
page read a year once, however many of its months they name.

## The month page

`/home/{y}/{m}` draws one month of issues, newest first: each day as its date and the first few
things that happened on it, every one a link to the thing itself. A day is headed by the days the rows it reads
were born on, those behind "more" included, as an issue's band is ("A day runs 06:00 → 06:00"); a
room is read by its last message alone and the names by their first three rows, so a stretch can be
named narrower than on the day's own page.

**A day has an issue when an issue is dated that day, and only then.** An issue belongs to the month
of its `issue_date`, whatever its window reaches back over — the rule `/home/{y}/{m}/{d}` already
answers by. A window grows for two reasons, and only the first leaves the days it covers empty: a day
on which nothing happened published no issue, while the first issue ever, and one that follows a
stopped scheduler, carry what happened on the days before under the last day's date.

**What a day says about its sources is read live and through their gates.** Headlines, faces, a
room's picture, what was last said in it and every count come from
[`SummarizeHomeIssues`](../../app/Features/Home/Queries/SummarizeHomeIssues.php), which asks
[`HomeItemGate::admits()`](../../app/Features/Home/HomeItemGate.php) — the rule the issue page
asks — so a month never shows what the day's own page would drop. Frozen `score` and `stats` are
not read, a burst's window excepted.

**That an issue exists is not gated.** A day whose rows have all been dropped is still listed, as its
date alone, and the grid of months counts issues, not what is left of them
([`ListHomeIssueMonths`](../../app/Features/Home/Queries/ListHomeIssueMonths.php)). A month that
holds none is drawn there and is not a link.

**The page opens on a band, as a day's page does.** Its sides step to the months either side, the
nearest that hold an issue; its middle, the month's name, opens the grid of months, closed until
asked for, each month there counting the days it holds. The grid opens in one panel with the
calendar of the month's days under it, and the foot repeats the band's steps under the last day.

**A day shows three items and says how many more there are.** The lead story, the busiest room, the
second story; a kind that has run out gives its place to the other, so a day with talk in it always
shows some. A story is its headline and how much was said under it, with no picture. Every item
opens on its kind's mark ([modern-frame.md](modern-frame.md), "Content kinds"), a board entry's
naming its group as on the issue page. "More" counts the stories and rooms that survive and are not
shown, and nothing else.

| Read from the ledger | How deep | Shown as |
|---|---|---|
| stories, talk | every rank | up to three items, and the count of the rest |
| newcomers, new groups | the first three rows | the faces and names of those that pass the gate, which may be fewer than three |
| upcoming events | not read | — |

**A room is drawn by what was last said in it**: who spoke and their face, the line, how many
messages the stretch holds ([`TalkSampleDigest::stretchesOf`](../../app/Features/GroupTalk/Queries/TalkSampleDigest.php)),
and the first picture of that message. One picture is read and one is asked of the per-file gate,
however many the message carries: a refused first picture shows none, where the issue page would
show the next. Whether the message has a picture is what that gate answered, never that a row for
one exists, so a message of pictures only whose first is refused is drawn as the room's name and its
count and nothing more.

**The calendar is an index of the page under it.** A day with an issue is a link to its block
further down, and a day without one is its date alone. A cell prints what the block lists, a line
each and at most three — a story by its headline, a room by its group's name, then names while
there is room — with the count of what the block does not list beside the date. A line is cut where
the cell ends and never wrapped. The link's name holds every word the cell prints and says the rest:
the days from the first its block names to the cell's own, which is the block's naming unless
everything it reads was born before the issue's date, a room's name with what was last said in it,
what a name is a name of, and that the day is today. A cell draws no picture, so the calendar costs no read and no request of its own.

**The cost does not grow with the ledger.** One read per source table, one per relation the gate
asks about, and the units asked once per gate rather than per row. One read does grow, with the
month and not with its rows: one per issue that holds talk, since each issue has a window of its
own. The gate of each room's picture, asked once for a room shown and so at most three times a day,
reads nothing the page does not already hold: the message and its room are noted for it
([`FileOwners`](../../app/Files/FileOwners.php)) before it is asked. A room's picture, its speaker and every
face are read after the gate, for the items shown and no others; a story's pictures are never read.
A face or a group's image is signed from the row in hand, its owner noted for the gate as a room's
picture is. The grid of months is one read of every issue's
date, a row per published day.

## Routes

The front page is the latest issue — the newest one, whatever day it covers — and its pager only
goes back. It is always at `/home/latest`. Under a Modern surface `/` serves one of two pages, named
by the site setting `modern_home` ([`ModernHome`](../../app/Support/ModernHome.php)): `issue`, the
default, serves the front page there too, and `whats_new` serves the "What's new" digest that
otherwise lives at `/dashboard`. The Modern nav leads with whichever page `/` does not serve, and the
Home tab covers the one it does. The page `/` serves, and only that one, opens with the site notice
the administrator writes in the look editor ([look-editor.md](look-editor.md); `home_notice`, Markdown, or HTML where the host allows it), above the
band or the digest; the other page leaves it out so it is not shown twice. The notice and the
digest's needs-action rows draw no heading on screen, the notice's text heading itself as OpenPNE 3's
`informationBox` did; when `/` serves the digest, its h1 is visually hidden too, the header already
naming the site. `/home/issues` is the month of the latest issue,
`/home/{y}/{m}` any month's and `/home/{y}/{m}/{d}` one day's, all Modern-only: OpenPNE 3 had no such
page, so they render Inertia whatever surface the reader is on, and answer 404 under
`surface_mode=classic_only` ([feature-modules.md](feature-modules.md#classic-only)). The day is validated before it is
looked for — a route pattern admits `2026/02/30`, and a day that never happened must read as nothing
rather than as a query.

A month's pager moves to the nearest month that has an issue. A month with none still renders when it
lies between two that do; before the first issue's month and after the last there is no page.
