# Group talk

A group's **talk** is one linear conversation of `group_messages` rows, without threading. A
message carries **no audience of its own** — unlike a timeline post's `visibility` — because the group
already answers who may read it. Start at
[`GroupTalkController`](../../app/Features/GroupTalk/GroupTalkController.php) and
[`CreateGroupMessage`](../../app/Features/GroupTalk/Actions/CreateGroupMessage.php).

The [MCP endpoint](mcp.md) reads and writes talk through the same Actions and Queries as the screen.
What the two wires must agree on is [`TalkBody`](../../app/Features/GroupTalk/TalkBody.php) (the LF
newline rule and the code-point cap); the rest of what the form applies is middleware a browser
request meets on its way in, so each wire states it where it applies.

The Modern room places its own scroll when it opens — at the foot, or on the message a `?m=` link
named — and [`opening-scroll.ts`](../../resources/js/lib/chat/opening-scroll.ts) stops Inertia placing
it again. The move is declined per *destination* rather than per link, because the ways into a
conversation are many and the ones that go wrong are the ones nobody remembered to mark
(`ConversationScrollRegistryTest`). It declines with `preserveScroll` rather than undoing the move on
the next frame, which would show a frame at the top of the history first: under `preserveScroll`
Inertia restores `[scroll-region]` elements rather than the document. A conversation's own box is one
([modern-frame.md](modern-frame.md)), so that going back finds its place, and it lets itself be placed then
only: Inertia would otherwise set it to where the conversation before it stood.

## The Classic screen

Classic draws the OpenPNE 3 community timeline box server-side, **newest first**, in the shape of the
Classic timeline screens ([timeline.md](timeline.md#classic-inline-replies)). A `?m=` anchor opens
with that message at the **top** of its page, since a newest-first page has nowhere else to put it
that a reader would see without scrolling.

Classic draws newest first, so loading the head page stands in for "seen": it marks the room read
through its newest row via `MarkTalkRead`, the same id the Modern client reports from the foot of the
live window. An anchor with nothing newer than it is the head page too. The head page is polled once a
minute for the messages after it ([timeline](timeline.md#new-posts-while-the-page-is-open)); the newest
row a poll puts at the top is reported only once the tab is visible and the top of the list is in
view, so it waits for a reader who scrolled down to come back up. The compose box is never hidden,
because talk has no standalone compose page to fall back to.

## Ordering is the `(created_at, id)` tuple

Never `id` alone: upgraded rows are inserted in transfer order, so their ids are not monotonic in
time. Never `created_at` alone either: the column is second-precise, so a page boundary inside one
second would drop or repeat a message ([ordering.md](ordering.md)).

[`GroupTalkMessages`](../../app/Features/GroupTalk/Queries/GroupTalkMessages.php) pages by keyset. A
page hands out each row's cursor as an opaque string, and the client hands one back for the page
before or after it, so the tuple encoding never leaves the server and a boundary outlives the message
it was taken from. A cursor is a **position, not a permission**: the group's read gate has already
decided the audience, so an unparseable cursor is read as none, and one taken from another group names
an instant in this group's conversation, never a foreign row.

What arrives is found by a **poll**. A site that can keep a process running has the open pages told when to
ask ([live-updates.md](live-updates.md)); nothing else about the poll changes with it.

### Two windows, never mixed

[`stream-state.ts`](../../resources/js/lib/chat/stream-state.ts) holds one of two stretches: `latest`,
which ends at the newest message and is polled, or `history`, a slice behind it that is not. The
window is read off the page's `hasNewer`, because a `?m=` link to an older message lands inside
history. A poll in history
would append rows that do not follow the last one on screen, so history is stepped forward with "load
newer" until nothing follows, which puts the list back in `latest`.

The list is re-sorted by the tuple on every merge, because a send and a poll are in flight together
and land in any order. The next poll asks after the newest row a read has brought, never after the
reader's own send: what someone else wrote just before it has not been read yet, and asking past it would
leave that message off the screen while the report from the foot marks it read. A send therefore polls
at once. A locally deleted id is a session-lifetime tombstone,
because a poll already in flight answers from a snapshot that still holds the row.

A page is merged only when it is contiguous with what is held. Jumping into or out of history replaces
the list, and sending from history therefore re-reads the newest page. The tombstones and the reactions
version are carried across a replacement.

Reads are in flight while the window changes, so the state carries a **generation**, moved on by a
window change, and `applied()` drops a response whose generation has passed — otherwise a live row
could be spliced across the gap. A deletion and a reaction write's answer bypass it, and the
composer's own message is held to the live window instead.

The generation moves only when a read is applied, so it cannot order the reads that *ask* for a move.
A second count does: the last intent wins, and a send retires an outstanding jump, because writing puts
the reader at the live end, which a page fetched for an abandoned jump must not undo.

### A long way back

Every message loaded stays in the document, so that a search in the page, a screen reader and a selection reach it.
What a thousand of them cost is kept down in two ways:

- The list is cut into stretches of about 20 ([`stretches.ts`](../../resources/js/lib/chat/stretches.ts)), and only
  the ones in which something changed are rendered again. So a stretch takes from the page what is its own, and
  nothing built anew in each render.
- A stretch further than one screen from what is seen rests
  ([`chat-list.tsx`](../../resources/js/components/chat-list.tsx)): the browser does not draw it
  (`content-visibility`), and its rows go without their action bar, which is most of their elements. It is given
  the height it had when it was last drawn, so a stretch is drawn once before it rests, once more when its content
  changes, and all of them when the width does. The last one never rests, since Shift+Tab from the composer
  goes to the buttons of its rows.

Asking for the place of anything inside a stretch at rest makes the browser lay that stretch out. Code that runs as the
page scrolls or as the reader writes asks after the stretches (`data-chat-part`) first, then after the rows of one.

### Sent once

An answer can be lost after the message was written, and the page then cannot tell. The composer keeps
the text, and the reader presses send again. So the page sends a `send_key` it made, and keeps the key for
as long as the same thing is tried again: the same text, reply and pictures, with the field not written in
since, or the same sticker with its panel still open. Without that second half, words the member says
again later would be taken for the lost ones and never written. Text brought back by a reload has its key again, which the
tab's `sessionStorage` holds with a fingerprint of the content. `group_message_sends` holds it, unique
for each member and written in the message's own transaction. The same key again answers with the message
already written, or 204 when it was deleted meanwhile or its group is closed to the author by now. Of two at
once, the second waits on the unique index for the first. The rows are pruned after a week.

The Classic form goes the way of every other form ([feature-modules.md](feature-modules.md#sent-once)). The MCP tools have a guard of their own ([mcp.md](mcp.md#written-once)).

## Keeping what was said

Messages chosen in the talk become the first draft of a topic or a diary
([`talk/keep`](../../resources/js/pages/group/talk/keep)). When the draft is made the
page asks for them once more by their ids (`only`), as an open talk is not told of a deletion and what its author has
taken back must not be published from a stale screen. The draft goes to the ordinary form in memory, and out of it
again where the form does not open. The pictures are read with the member's own session and sent like any other attachment. What is posted is the member's own post: a later
edit or deletion of a message does not reach it.

**What others said goes to a topic of the same group and nowhere else.** Topics and talk share the group's one
reading setting, so a topic is read by the talk's own readers, also after the setting changes. A diary has readers of its
own, so it takes only its author's messages and pictures.

A topic keeps the first and the last message it was made from (`talk_from_id`, `talk_to_id`): it links to the talk, and the
last message names the topic. The links are written in the topic's own transaction, group before messages ("One lock order"),
and a renamed or deleted topic bumps that message for the open screens. A message of another group is passed over. A diary leaves no trace in the talk, since its title
may be private.

## Read later

A reader puts a message aside from its sheet or its bar, and finds it again under "Read later" beside the lists of groups
([`SavedMessages`](../../app/Features/GroupTalk/SavedMessages.php)). It is the reader's own: nobody is notified and no
answer to anyone else tells of it. Whoever may read a talk may put its messages aside, a member of the group or not.

- The list asks for read access again (`PostScope::boards`), so what a group closed to the reader said goes out of
  the list, and comes back with the access.
- `saved` goes with each message, read once for a page. Putting one aside bumps no version, being nobody else's
  news, so another tab of the same reader learns of it when it loads.
- The list pages by the place of the last row and not by number: taking messages out while reading moves none past the reader.
- What was pressed is kept outside the page ([`saved-messages.ts`](../../resources/js/lib/saved-messages.ts)): Back restores
  a talk with the messages it was first sent, from before the press. The site stamps both a page (`savedAsOf`) and a press (`at`), and a
  page read after a press goes by what the site says.
- Classic has neither the action nor the list, as OpenPNE 3 had none, and its address leads to the member's groups.

## Unread

The read cursor is the `(talk_read_at, talk_read_message_id)` pair on the **membership row**, so a
non-member reader of an Everyone group accumulates no unread state, leaving takes the cursor with it,
and rejoining starts from a fresh row. The message id is a copied value, not a foreign key: deleting
the message it names changes nothing.

### The cursor is snapshotted, not defaulted

A membership-creating path writes
[`TalkReadCursor::snapshot()`](../../app/Features/GroupTalk/TalkReadCursor.php) — the group's newest
live tuple — rather than leaving the column defaults. `(now(), 0)` is not the same boundary: a message
written in the same second as the join has `(t, id > 0)`, which compares greater than `(t, 0)` and would
read as unread the instant someone joined. The defaults are a backstop for paths the helper cannot
reach. The OpenPNE 3 upgrade wrote the same tuple for the members it brought.

### Mark-read is client-named, server-resolved, and monotonic

[`MarkTalkRead`](../../app/Features/GroupTalk/Actions/MarkTalkRead.php) takes the id of the last
message the client **rendered**, for three reasons:

- If the server took the group's newest at POST time, messages that arrived after the page loaded would
  be marked read unseen.
- If the client sent a timestamp or tuple, a bad one could erase future unread; the server resolves the
  tuple from a live row of this group instead.
- Two tabs or a retry report out of order, so the update carries `stored < resolved` in its `WHERE` and
  can only move forward.

No id means "read through the latest", resolved inside the operation rather than taken from the client,
which would leave a window for a message to land and be marked read unseen. An id that is present but
unusable is still refused, not read as "everything".

The client reports while visible and at the foot of the **live** window, because the foot of a
history window is not the foot of the conversation. Sending advances the sender's cursor inside the insert's
transaction, so your own words never arrive as unread. An accepted report rings
[`unread-refresh.ts`](../../resources/js/lib/unread-refresh.ts) rather than patching the badge counts,
so the shared `unread` prop keeps one writer.

### The divider is a snapshot, and the banner is what it cannot draw

`talkUnreadSnapshot` is the read position at render time
([`TalkUnreadSnapshot`](../../app/Features/GroupTalk/Queries/TalkUnreadSnapshot.php)), held on the
client while mark-read moves the stored cursor under it, and the reload after a history restore is
what rewrites it. Its count is
`UnreadTalkScope`, the same predicate as the badge. Its `readThrough.at` is serialized through
`GroupMessageSerializer::instant()`, like each message's `createdAt`, because the client compares the
two directly; the jump is handed back as the opaque cursor.

When the first loaded row is itself unread and older rows remain, the true boundary is further back
than the page reaches, and a line drawn at the top would mark where pagination stopped. The "N unread"
banner stands in for it.

### Date headings, and what stands above a row

A date heading is drawn above the first loaded row too, unlike the unread line: a heading claims only
that the rows below were said that day, which stays true however far back history reaches, while the
unread line claims where *this* reader stopped and `dividerBeforeId` withdraws it where that cannot be
shown honestly. Where the two meet, `separatorsAbove` (`lib/chat/separators.ts`) puts the heading
outside the line.

The heading and the unread line share one shape and are told apart by their **labels**; colour only
reinforces it. A change that drops either label breaks the distinction, a theme that brings the colours
together does not. Rows are separated by space rather than rules, since space also says how far apart
two turns are.

The floating day indicator ([`use-scroll-day.ts`](../../resources/js/lib/chat/use-scroll-day.ts)) is
withheld while the unread banner holds the same slot, and at the foot of the live window, where the
page's own scrolls happen and cannot be told from the reader's.

### The absence digest

Past [`TalkAbsenceDigest::THRESHOLD`](../../app/Features/GroupTalk/Queries/TalkAbsenceDigest.php) the
page ships `unreadDigest`, whose count is the snapshot's and whose faces and pictures are a bounded
sample from the boundary read through `UnreadTalkScope`. A quieted room keeps the card: the choice quiets the
badge and the notifications, not what the room says when opened. One card is drawn, at the separator or
in the banner's place ([`digestPlacement()`](../../resources/js/lib/chat/unread.ts)), and spending its
catch-up withdraws it without re-reading the snapshot.

### Two different numbers

A room's row and the group page's talk card count unread **messages**, up to 100
(`UnreadTalkCounts::FOR_A_PILL`: the pill says 99+); the talk itself and `list-talk-rooms` count them all;
the nav badge ([`CountGroupsWithUnreadTalk`](../../app/Features/GroupTalk/Queries/CountGroupsWithUnreadTalk.php))
counts **groups** with anything unread, quieted ones excluded, because a message count is dominated by
the busiest group and says nothing about where to go next.

All of them hold to [`UnreadTalkScope`](../../app/Features/GroupTalk/UnreadTalkScope.php), the badge by
comparing one row a group with the cursor and the others by counting: newer than the cursor by the
tuple, and `member_id IS NULL OR member_id != viewer`. The NULL arm is load-bearing:
`member_id != ?` is UNKNOWN for a withdrawn author's row, so without it the count would skip messages
the page still shows. Every page asks this, so the index by group carries the author behind the order: the badge and the counts are
answered without reading a message. The counted set is the rendered set, per
[History carries no per-row filter](#history-carries-no-per-row-filter).

### One room's notifications

`group_members.talk_notify_level` is the member's choice for one room
([`TalkNotifyLevel`](../../app/Features/GroupTalk/TalkNotifyLevel.php)); null is no choice. It is made in the bar over the talk, beside the search, since a
talk opens at its foot and a control above the messages would be out of sight.

| | A message | A mention or a reply | A reaction | Nav badge |
|---|---|---|---|---|
| null | as the settings say | as the settings say | as the settings say | counted |
| `all` | in the feed and pushed, mail as the settings say | the same | as the settings say | counted |
| `mentions` | nothing | as the settings say | nothing | not counted |
| `none` | nothing | nothing | nothing | not counted |

`mentions` and `none` quiet the room (`isQuiet()`): it leaves the badge but keeps its own count,
de-emphasized, since the member asked for quiet, not to lose track. `mentions` is what the mute of
earlier releases did, and a muted room became it. Null and `mentions` therefore differ also on a site
that notifies only mentions: the badge still counts the first. The level to move to is posted, so a
double tap settles. The rooms with a choice are listed together on the notification settings page
([notifications.md](notifications.md#the-per-member-catalog)).

## The joined-group list is a room list

The viewer's own `/groups/mine` under Modern with talk on is
[`JoinedTalkRooms`](../../app/Features/GroupTalk/Queries/JoinedTalkRooms.php), rooms in the order they
were last spoken in; the order and the pills are the viewer's own conversations and unread. Another
member's list, Classic and talk switched off keep the membership grid (`ListMemberGroups`). What a row opens is
[`ModernGroupList`](../../app/Support/ModernGroupList.php); under `group` a row with an empty talk drops
its "nothing said yet" line, which on a site whose groups live in their boards would read as the group
being empty.

The order is **decided in SQL before the page is cut**, with the newest `(created_at, id)` as
correlated subselects; a window function in their place would rank every message of every joined room.
The unread counts are read afterwards, for the rooms on the page whose newest message lies after the
cursor ([ordering.md](ordering.md#correlated-reads)).

The sidebar ([`NavTalkRooms`](../../app/Features/GroupTalk/Queries/NavTalkRooms.php)) reads the head of
the same ordered query. It rides
`GET /unread-counts` beside the badge counts, so every path that refreshes the shell
([notifications.md](notifications.md#liveness)) moves the badge and the rooms it counts from one answer.

## Search

`/groups/{group}/talk/search` ([`GroupTalkSearchController`](../../app/Features/GroupTalk/GroupTalkSearchController.php))
finds the messages of one group that hold every term, newest first, for whoever may read the talk. It
finds what the conversation shows, so it hides no author either
([History carries no per-row filter](#history-carries-no-per-row-filter)). A request reads a window of
the group's newest messages on the index the conversation pages by
([search.md](search.md#one-window-per-request)).

A message says little on its own, so a result is a `?m=` link: the talk opens on that message with
what was said around it. A long message is quoted from just before the term
([`SearchExcerpt`](../../app/Support/SearchExcerpt.php)).

The talks of all the joined groups are searched together on the [search screen](search.md#what-is-found),
which the list of rooms leads to.

The control that opens this one stands in the bar that names the group (`find` in the chrome registry),
because a talk opens at its foot and the top of its page may be far away. It is Modern's alone: OpenPNE 3's
community timeline had no search, and a Classic reader who opens the URL is sent to the talk.

## Opening at a day

`?day=2027-06-12` opens the Modern talk as a `?m=` link does, on the first message of that day on the site's clock, or on the next
one after it, or on the newest where nothing was said since; the page then says that the day itself was silent. A talk already open asks
for it by the same name at `messages` and is told the message in `opensOn`, so that what is being written stays. The control stands above the oldest
message loaded, where whoever goes back page by page meets it, and on the search. An AI client has `day` of `read-talk-messages`.
Classic, which shows the newest first and had no such thing in OpenPNE 3, passes it over.

## Mentions

Talk has `@mentions` and no hashtags: a chat has no tag culture. The range storage, the resolver and
the composer state machine are the timeline's
([timeline.md](timeline.md#a-mention-is-a-range-not-text)).

**A body is not read for `@`.** `CreateGroupMessage` stores the ranges its caller hands it: the
composer's picker, or the MCP reply, where the server writes the handle and its range
([mcp.md](mcp.md#answering-someone)) and passes `mentionsRequired` so a dropped row rolls the message
back rather than leaving a handle that names nobody.

**The room is the mentionable set.**
[`GroupTalkMentionCandidates`](../../app/Features/GroupTalk/Queries/GroupTalkMentionCandidates.php)
offers the group's members, since a name from outside could not read the message, and has no friend
tier: the set is already the room, and ranking a friend above the person you are talking to orders by
the wrong relationship. As on the timeline, a payload the
picker could not have produced refuses the whole message, while a row that stopped describing reality
(a rename, a block, a member who left) is dropped alone.

**A link names a place in the conversation.** Talk has one screen, so a mention notification links to
`/groups/{group}/talk?m={message}`. `?m=` is honoured only for a live message of this group; anything
else opens the newest page, because a link that outlived its message still leads somewhere worth
arriving. `show` validates it itself because mail and a pasted URL never pass through the feed's
click-time re-check. On Modern, landing on an anchor marks nothing read by itself: the report still
comes from the foot of the live window.

### What talk notifies

`group_talk_mention` is sent by every site, for a message addressed to one member: it names them, or it
replies to theirs (`reason: reply` in the row). A reply has a setting of its own, `group_talk_reply`, whose
mail is off by default, since people reply far more often than they mention, and a mail template of its own. A
message that does both is one mention. Whoever answers often has the other in front of them, so a reply waits
`BroadcastGroupMessagePosted::GRACE_SECONDS` and is dropped on every channel once it is read; a mention
is sent at once, and mails even so.
`group_talk_new_message` — one per message to the room — only where asked for:
`group_talk_notify_default` ([`GroupTalkNotifyDefault`](../../app/Features/GroupTalk/GroupTalkNotifyDefault.php))
is its web default, `all` on a new site and mentions only where no row is stored, and its mail default
is off ([notifications.md](notifications.md#the-per-member-catalog)). Each message costs a job per
member of the room, about 3 s for 1,000 members without a push, which a site with no worker spends in
the request's process after the response. The administrator can put the setting back.
The broadcast audience is
[`GroupTalkBroadcastRecipients`](../../app/Features/GroupTalk/Queries/GroupTalkBroadcastRecipients.php);
the members the message names or replies to are left out because they get the notification above instead,
which therefore also goes out on the channels their choice for every message gives it.

[`GroupTalkNotificationEligibility`](../../app/Features/GroupTalk/GroupTalkNotificationEligibility.php)
is asked when the sender enqueues and again in `shouldSend()`, because a talk mail carries the body and
a queued job can outlive the facts it was enqueued under
([notifications.md](notifications.md#delivery-time-re-checks)). Three asymmetries are deliberate:

- **`mentions` gates the broadcast, `none` a mention and a reply too.** Both are addressed to one person, so
  the quiet that lets it through is a choice of its own
  ([One room's notifications](#one-rooms-notifications)).
- **A block gates both**, though history does not filter by block: history is the record, a
  notification puts two people in front of each other.
- **An already-read message is not broadcast.** The broadcast is dispatched after
  `BroadcastGroupMessagePosted::GRACE_SECONDS`; its audience leaves out a member whose cursor has passed
  the message (`TalkReadCursor::behind`), and `shouldSend()` asks again before each mail (`isBehind`). Whoever reads the room while the rows are being written has the row marked read right after. It is a race, not a guarantee, and
  only a worker waits the delay ([runtime.md](runtime.md#queue)).

**One feed row per room.** After the broadcast rows of a chunk of members are written,
[`GroupTalkRoomNotificationRows::keepNewest()`](../../app/Features/GroupTalk/GroupTalkRoomNotificationRows.php) keeps the row of
the room's newest message and deletes those members' other rows of the kind, read ones included; push is
sent per message, except for one whose row a newer message has replaced by then. A failed cleanup leaves an extra row for the next delivery to settle. The rank
is read off the rows alone (the message id, then the row id), so two workers delivering to one member at
once spare the same row; the message id stands in for posting time because only messages posted on this
install are broadcast. Posting into the room marks that row read, and `MarkTalkRead` does once the
cursor has reached its message, so a report from mid-way down a page leaves a newer message's row
unread. Unlike a mention row, a row whose message is gone is marked read by a member's report, one refused
because the message it names is gone included, since nothing is left to count it in the rooms badge.

## Withdrawn authors

`group_messages.member_id` is `nullOnDelete`: a withdrawn author's message stays and reads as the
`withdrawn_member` term. The split is by axis, not table — personal content (diaries, timeline posts)
goes with its author, content that belongs to a place stays in the place, as group topics and events
do. A `group_message_mentions` row is `cascadeOnDelete` on the mentioned member, so deleting that member
takes the mention away and the range renders as the plain text it already is.

## Replies

A reply is a reference, not a thread: it is an ordinary message for ordering, unread, the room list and
the poll. It notifies the member it replies to ([What talk notifies](#what-talk-notifies)). MCP's `unreadMentions` counts replies to the caller as well, because an
agent has no screen to look at ([mcp.md](mcp.md#tools)).

Nothing about the parent is stored on the reply; the header is read off the parent row each time, so it
cannot describe a message that is gone. **`in_reply_to_id` has no foreign key**: `nullOnDelete` would
make an answer indistinguishable from a message that answered nothing, so the id dangles and the wire
says `{deleted: true}`. A writer therefore checks what the engine does not — a live message of the
same group — and the same-group half is re-asserted in `CreateGroupMessage`. Nothing is locked between
the check and the insert; a parent deleted in that window leaves the state deleting it produces anyway.

[`ReplyReferences`](../../app/Features/GroupTalk/Queries/ReplyReferences.php) reads a page's parents in
one query bound to the group, so a foreign id reads as deleted; an unscoped `belongsTo` eager load must
not stand in for it. A reply describes one level only.

## Images

Talk takes the shared `images[]` shape and cap
([`PostImageRules`](../../app/Http/Requests/Concerns/PostImageRules.php), [attachments](attachments.md));
the schema's slots go further because the upgrade may carry content with more.

[`PostImages::attach()`](../../app/Files/PostImages.php) owns the transaction, whose rollback deletes
the bytes it stored. So `CreateGroupMessage` puts the insert, mention resolution, the cursor advance and
the posted event inside `attach`'s persist callback, not around it.

`attach` processes the pictures before that transaction opens. Processing takes long enough for others to
post, and a poll that has read a later id never asks for an earlier one that commits after it. Storing the
pictures still follows the insert, so a message committed out of id order in that time can be stepped over.

A refused file is a 422 that takes the whole message down, and the composer keeps the whole draft (body,
mention rows, every picked file) until a message is actually written.

### A picture is a message

[`StoreGroupMessageRequest`](../../app/Http/Requests/GroupTalk/StoreGroupMessageRequest.php) requires
words or an attachment. That is the endpoint's authoring contract, not a constraint on `group_messages`:
the upgrade writes rows the form never sees.

A picture-only message stores `''`. A blank field reaches the request as null (`TrimStrings` then
`ConvertEmptyStringsToNull`), and `prepareForValidation` maps only that null back to a string; a
non-string is left for the `string` rule to refuse rather than coerced into something the member never
wrote. An empty body carries no mentions, so a forged `mentions` payload on it notifies nobody.

### Who may see one

[`FilePolicy`](../../app/Policies/FilePolicy.php) makes an attachment viewable
exactly when its group is ([`PostAccess::canView`](../../app/Features/Post/PostAccess.php)),
and the file's owning unit is `groupTalk`, so switching talk off takes the bytes with the screen. Like
the conversation, it applies no per-row filter.

## Editing a message

The author may change the words of a message at any time, on the timeline's terms
([timeline.md](timeline.md#editing)): the author alone, a mark and no earlier words, no notification,
attachments and the reply reference untouched. What is talk's own
([`UpdateGroupMessage`](../../app/Features/GroupTalk/Actions/UpdateGroupMessage.php)):

- **The author must still be a member**, as for posting. One who left may still delete what they wrote.
- **The words may be emptied only beside an attachment**, as [when posting](#a-picture-is-a-message).
- **A sticker stays one while the new words fit it**, and one sent as a picture cannot be edited: its body
  is the picture's name ([stickers.md](stickers.md)).
- **Its poll stays as it is** ([polls.md](polls.md)), and an edit adds none.
- **An open Modern screen is told.** The edit bumps [the version](#the-version-is-the-second-watermark)
  of the message and of the answers quoting it, since an answer draws the words it quotes. Only answers
  among the room's newest `QUOTES_REACH` messages are looked for: no index leads from a message to its
  answers. An older one shows the new words on the next load, and so do a Classic screen and the history
  window, which does not poll.
- **The editor's own screen** folds the answer in unless a poll has already passed its version, so an
  answer that arrives late cannot put earlier words back.

## Deleting a message or a group

Neither a cascade nor the polymorphic `reactable_id` takes File bytes or reactions with a message, so
[`DeleteGroupMessage::purge()`](../../app/Features/GroupTalk/Actions/DeleteGroupMessage.php) and
[`DeleteGroup::purge()`](../../app/Features/Group/Actions/DeleteGroup.php) collect both. The reaction
sweep and the row deletes are one transaction under the [lock](#one-lock-order), so a reaction arriving
mid-purge cannot outlive its message; the bytes go after the commit. Deleting a message never touches
the messages answering it.

## Link cards

The first URL is previewed ([link-cards.md](link-cards.md)), and an [edit](#editing-a-message) detaches
the card and has it read again. The conversation page is the read trigger
([link-cards.md](link-cards.md#the-conversation-page-is-talks-detail-page)).

## Reactions

The table, vocabulary and write path are [reactions.md](reactions.md). Writing is `canPost` (reacting
is speaking in the room), reading the reactor list is `canView`, and a refusal is the usual 404. The
author's notification row is not spent by reading the room ([notifications.md](notifications.md#reaction-rows)),
and reactions are invisible to unread: they create no message row and no unread read looks at a version.

### The version is the second watermark

The poll reads forward from a `(created_at, id)` position, which neither a reaction, an edit nor a link
card arriving late moves ([link-cards.md](link-cards.md#the-conversation-page-is-talks-detail-page)). So
`groups.talk_reaction_seq` issues a number per change and the touched
`group_messages.reactions_version` records it
([`TalkReactionVersion`](../../app/Features/GroupTalk/TalkReactionVersion.php)), not a timestamp; the
`UPDATE` on the group row makes it unique and monotonic within the group. The names say reactions, which
came first; they stay because a tab opened before an update goes on asking with them. The `reactions` unit does not govern
the version, since an edit, a card, [an entry in the calendar](group-calendar.md#from-a-talk-message) and [a to-do](group-todo.md#from-a-talk-message) need it with
reactions off.

`GET .../talk/messages` takes an optional `reactionsAfter`. A request without the parameter is
answered without `touched` and `reactionsVersion`, because the direct-message conversation shares the
poll and has no reactions. The history window does not poll, so it catches up on return. A
withdrawing member's rows go by FK cascade, and a message delete or group teardown removes what a
client would re-read; none of them bumps.

### One lock order

Talk's [`ReactionSurface`](reactions.md#one-write-path-one-lock-per-surface) is
[`TalkReactionSurface`](../../app/Features/GroupTalk/TalkReactionSurface.php), which holds
[`TalkWriteLock`](../../app/Features/GroupTalk/TalkWriteLock.php): the group row exclusively, then the
message re-read under it. The add, the remove, a message's purge and the group teardown all take the
group row first, which keeps them from deadlocking and makes the version's increment the group's
serialization point. A single-connection test cannot show the order;
[`TalkReactionLockOrderTest`](../../tests/Feature/GroupTalk/TalkReactionLockOrderTest.php) shows it on
MySQL and MariaDB.

## The composer's buttons

What goes with a message (a file, a poll) is in the ＋ menu before the field, by name, and a new thing of that kind is
an item there, not a button beside it. Where a file is all there is, as in a direct message, the file button stands in its
place. Stickers are sent on their own and often, so their button stands in the field. Send is drawn only while
there is something to send or what was written is on its way, and the field has its room meanwhile
([`chat-composer.tsx`](../../resources/js/components/compose/chat-composer.tsx)).

## The row's actions

What a message can be made into (read later, a calendar entry, a to-do, a topic or a diary) stands together in the
sheet, under "Keep this message", and a new one goes there. On the bar it goes into the kebab.

The bar ([reactions.md](reactions.md#the-row)) is taller than a one-line follow-up row and overhangs it,
so the row's `z-10` states match the bar's revealing ones: without the lift the next
row paints over the overhang and takes its hits. Nothing may reintroduce a row-height floor; the spacing
between turns is the list's. On the first row with no older history the card's clip shaves 4px off the
bar's top at every width, accepted over giving the first row a different geometry.

## Access

[`PostAccess`](../../app/Features/Post/PostAccess.php) for reading, [`GroupTalkPermissions`](../../app/Features/GroupTalk/GroupTalkPermissions.php) for the rest:

- **Read = the group's `topic_read_access`**, the column the board and events read, so a group answers
  "who may read this" the same way everywhere.
- **Post = membership**; `topic_post_authority` is deliberately not consulted, so an admins-only board
  does not silence the group's chat.
- **Edit = the author**, while they may post ([above](#editing-a-message)).
- **Delete = the author, the owner of the AI account that wrote it, or a manager** of the group ([group-boards.md](group-boards.md#roles)).

A refusal is 404, so whether a group has a conversation is not observable.

### History carries no per-row filter

The OpenPNE 3 community feed hid a row whose author had left or blocked the viewer. **Talk hides
neither.** Topic and event comments, the precedent for content that belongs to a place, never filtered
on either count, and removing one side of an exchange leaves the other answering nobody. Blocking still
applies where it is about people: mention delivery, mention candidates, member pages.
