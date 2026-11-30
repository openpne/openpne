# Group talk

A group's **talk** is one linear conversation of `group_messages` rows: no editing, no threading. A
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
Inertia restores `[scroll-region]` elements rather than the document, and this app has none.

## The Classic screen

Classic draws the OpenPNE 3 community timeline box server-side, **newest first**, in the shape of the
Classic timeline screens ([timeline.md](timeline.md#classic-inline-replies)). A `?m=` anchor opens
with that message at the **top** of its page, since a newest-first page has nowhere else to put it
that a reader would see without scrolling.

Classic has no scroll signal, so the head page stands in for "seen": it marks the room read through
its newest row via `MarkTalkRead`, the same id the Modern client reports from the foot of the live
window. An anchor with nothing newer than it is the head page too. The compose box is never hidden,
because talk has no standalone compose page to fall back to.

## Ordering is the `(created_at, id)` tuple

Never `id` alone: upgraded rows are inserted in transfer order, so their ids are not monotonic in
time. Never `created_at` alone either: the column is second-precise, so a page boundary inside one
second would drop or repeat a message ([ordering.md](ordering.md)).

[`GroupTalkMessages`](../../app/Features/GroupTalk/Queries/GroupTalkMessages.php) pages by keyset, not
offset, because a conversation is written to while it is read. The comparison is spelled out as
`created_at > ? OR (created_at = ? AND id > ?)` because SQLite has no row constructor.

A page hands out each row's cursor as an opaque string, and the client hands one back for the page
before or after it, so the tuple encoding never leaves the server and a boundary outlives the message
it was taken from. A cursor is a **position, not a permission**: the group's read gate has already
decided the audience, so an unparseable cursor is read as none, and one taken from another group names
an instant in this group's conversation, never a foreign row.

Live updates are a **poll**, not SSE or WebSockets, which would need a resident process the
single-site hosting contract does not have.

### Two windows, never mixed

[`stream-state.ts`](../../resources/js/lib/chat/stream-state.ts) holds one of two stretches: `latest`,
which ends at the newest message and is polled, or `history`, a slice behind it that is not. The
window is read off the page's `hasNewer`, because a `?m=` link to an older message lands inside
history. A poll in history
would append rows that do not follow the last one on screen, so history is stepped forward with "load
newer" until nothing follows, which puts the list back in `latest`.

The list is re-sorted by the tuple on every merge, because a send and a poll are in flight together
and land in any order; appending as they land would leave the list out of order and the next poll's
watermark read off a row that is not the newest. A locally deleted id is a session-lifetime tombstone,
because a poll already in flight answers from a snapshot that still holds the row.

A page is merged only when it is contiguous with what is held. Jumping into or out of history replaces the list,
because a list assembled from both stretches would draw the hole between them as conversation; sending
from history therefore re-reads the newest page. The tombstones and the reactions version are carried
across a replacement.

Reads are in flight while the window changes, so the state carries a **generation**: each read is
issued against the one the list stood at, a window change moves it on, and `applied()` drops a response
whose generation has passed — otherwise a live row could be spliced across the gap. A deletion and a
reaction write's answer are facts about the conversation and bypass it; the composer's own message is
held to the live window instead, since it belongs at the foot of any list that ends at the newest.

The generation moves only when a read is applied, so it cannot order the reads that *ask* for a move.
A second count does: the last intent wins, and a send retires an outstanding jump, because writing puts
the reader at the live end, which a page fetched for an abandoned jump must not undo.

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
reach. The OpenPNE 3 upgrade copies memberships before messages, so the `TalkReadCursorBackfill` pass
writes the same tuple once the history is in ([upgrade](upgrade.md#post-walk-passes)).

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

`talkUnreadSnapshot` is the read position at render time, held on the client, and the reload after a
history restore is what rewrites it: mark-read moves the stored cursor to the foot seconds after the page
opens, so a divider or jump recomputed from it would vanish or land at the end. Its count is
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
outside the line, because the day is true for every reader.

The heading and the unread line share one shape and are told apart by their **labels**; colour only
reinforces it. A change that drops either label breaks the distinction, a theme that brings the colours
together does not. Rows are separated by space rather than rules, since space also says how far apart
two turns are.

The floating day indicator ([`use-scroll-day.ts`](../../resources/js/lib/chat/use-scroll-day.ts))
writes whether it is drawn straight to the DOM in the frame it decides, because the indicator is sticky
and a decision routed through React state arrives a render late — one frame is enough to paint a date
over a heading. It stands aside inside a band of the distance moved since the last frame plus its own
strip, so a fling widens the band as fast as it closes the gap. The row under the line is found by
binary search ([`scroll-day.ts`](../../resources/js/lib/chat/scroll-day.ts)) because the list is never
trimmed. It is withheld while the unread banner holds the same slot, and at the foot of the live window,
where the page's own scrolls happen and cannot be told from the reader's.

### The absence digest

Past [`TalkAbsenceDigest::THRESHOLD`](../../app/Features/GroupTalk/Queries/TalkAbsenceDigest.php) the
page ships `unreadDigest`; below it the key is absent and no digest query runs. The count is the
snapshot's own, so the card and the divider name one backlog. The rest comes from a bounded sample from
the boundary read through `UnreadTalkScope`, so the faces are who was talking **at the boundary**, not a
ranking of the whole backlog. A sampled picture passes the parent-ownership check and `FilePolicy`, as
the group page's picture strip does. Mute does not hide the card: mute quiets the badge and the
notifications, not what the room says when opened. One card is drawn, at the separator or in the
banner's place ([`digestPlacement()`](../../resources/js/lib/chat/unread.ts)), and spending its
catch-up withdraws it without re-reading the snapshot.

### Two different numbers

A room's row and the group page's talk card count unread **messages**;
the nav badge ([`CountGroupsWithUnreadTalk`](../../app/Features/GroupTalk/Queries/CountGroupsWithUnreadTalk.php))
counts **groups** with anything unread, muted ones excluded, because a message count is dominated by
the busiest group and says nothing about where to go next.

All of them read [`UnreadTalkScope`](../../app/Features/GroupTalk/UnreadTalkScope.php): newer than the
cursor by the tuple, and `member_id IS NULL OR member_id != viewer`. The NULL arm is load-bearing:
`member_id != ?` is UNKNOWN for a withdrawn author's row, so without it the count would skip messages
the page still shows. The counted set is the rendered set, per
[History carries no per-row filter](#history-carries-no-per-row-filter).

### Mute

`is_talk_muted` is set by posting the state to move to, not a flip, so a double tap settles. A muted
room leaves the nav badge but keeps its own count, de-emphasized: the member asked for quiet, not to
lose track. Mute stops the per-message broadcast and never a mention
([What talk notifies](#what-talk-notifies)). The member's mutes are listed together on the notification
settings page ([notifications.md](notifications.md#the-per-member-catalog)).

## The joined-group list is a room list

The viewer's own `/groups/mine` under Modern with talk on is
[`JoinedTalkRooms`](../../app/Features/GroupTalk/Queries/JoinedTalkRooms.php), rooms in the order they
were last spoken in; the order and the pills are the viewer's own conversations and unread. Another
member's list, Classic and talk switched off keep the membership grid (`ListMemberGroups`). What a row opens is
[`ModernGroupList`](../../app/Support/ModernGroupList.php); under `group` a row with an empty talk drops
its "nothing said yet" line, which on a site whose groups live in their boards would read as the group
being empty.

The order is **decided in SQL before the page is cut**: paging the memberships first and then looking up
their newest messages sorts the page, not the membership. The newest `(created_at, id)` rides along as
two correlated subselects because SQLite has neither a row constructor nor a lateral join, and a window
function would rank every message of every joined room. Whether a room has any message is a `CASE`,
since where an engine collates NULL in a descending sort is not portable.

The sidebar ([`NavTalkRooms`](../../app/Features/GroupTalk/Queries/NavTalkRooms.php)) reads the head of
the same ordered query without previews, on a prop every Inertia page evaluates. It rides
`GET /unread-counts` beside the badge counts, so every path that refreshes the shell
([notifications.md](notifications.md#liveness)) moves the badge and the rooms it counts from one answer.

## Mentions

Talk has `@mentions` and no hashtags: a chat has no tag culture. The range storage, the resolver and
the composer state machine are the timeline's
([timeline.md](timeline.md#a-mention-is-a-range-not-text)).

**A body is not read for `@`.** `CreateGroupMessage` stores the ranges its caller hands it: the
composer's picker, or the MCP reply, where the server writes the handle and its range
([mcp.md](mcp.md#answering-someone)) and passes `mentionsRequired` so a dropped row rolls the message
back rather than leaving a handle nobody can edit out.

**The room is the mentionable set.**
[`GroupTalkMentionCandidates`](../../app/Features/GroupTalk/Queries/GroupTalkMentionCandidates.php)
offers the group's members, since a name from outside could not read the message, and has no friend
tier: the set is already the room, and ranking a friend above the person you are talking to orders by
the wrong relationship. [`ResolveMentions`](../../app/Features/Timeline/Actions/ResolveMentions.php)
narrows to the same members, and a test resolves every offered name. As on the timeline, a payload the
picker could not have produced refuses the whole message, while a row that stopped describing reality
(a rename, a block, a member who left) is dropped alone.

**A link names a place in the conversation.** Talk has one screen, so a mention notification links to
`/groups/{group}/talk?m={message}`. `?m=` is honoured only for a live message of this group; anything
else opens the newest page, because a link that outlived its message still leads somewhere worth
arriving. `show` validates it itself because mail and a pasted URL never pass through the feed's
click-time re-check. On Modern, landing on an anchor marks nothing read by itself: the report still
comes from the foot of the live window.

### What talk notifies

`group_talk_mention` is sent by every site.
`group_talk_new_message` — one per message to the room — only where asked for:
`group_talk_notify_default` ([`GroupTalkNotifyDefault`](../../app/Features/GroupTalk/GroupTalkNotifyDefault.php))
is its web default and its mail default is off ([notifications.md](notifications.md#the-per-member-catalog)).
The broadcast audience is
[`GroupTalkBroadcastRecipients`](../../app/Features/GroupTalk/Queries/GroupTalkBroadcastRecipients.php);
the members the message mentioned are left out because they get the mention instead.

[`GroupTalkNotificationEligibility`](../../app/Features/GroupTalk/GroupTalkNotificationEligibility.php)
is asked when the sender enqueues and again in `shouldSend()`, because a talk mail carries the body and
a queued job can outlive the facts it was enqueued under
([notifications.md](notifications.md#delivery-time-re-checks)). Three asymmetries are deliberate:

- **Mute gates the broadcast and never a mention.** Being named is addressed to one person and outranks
  the room's quiet; a member who wants no mention mail turns the catalog kind off.
- **A block gates both**, though history does not filter by block: history is the record, a
  notification puts two people in front of each other.
- **An already-read message is not broadcast.** The broadcast is dispatched after
  `BroadcastGroupMessagePosted::GRACE_SECONDS`, and the notification's `shouldSend()` drops a member
  whose cursor has passed the message (`TalkReadCursor::isBehind`). It is a race, not a guarantee, and
  only a worker waits the delay ([runtime.md](runtime.md#queue)).

**One feed row per room.** After a broadcast row is written,
[`KeepOneGroupTalkRoomRow`](../../app/Listeners/GroupTalk/KeepOneGroupTalkRoomRow.php) keeps the row of
the room's newest message and deletes that member's other rows of the kind, read ones included; push is
still sent per message. Deleting after the insert makes a lost listener or a vetoed send harmless, and a
failed cleanup leaves an extra row for the next delivery to settle. The rank is read off the rows alone
(the message id, then the row id), never off which delivery is running, so two workers delivering to
one member at once spare the same row. The message id stands in for posting time because only messages
posted on this install are broadcast. `MarkTalkRead`, and posting into the room, mark that row read, so the bell and the rooms badge clear together.

## Withdrawn authors

`group_messages.member_id` is `nullOnDelete`: a withdrawn author's message stays and reads as the
`withdrawn_member` term. The split is by axis, not table — personal content (diaries, timeline posts)
goes with its author, content that belongs to a place stays in the place, as group topics and events
do. A `group_message_mentions` row is `cascadeOnDelete` on the mentioned member, so deleting that member
takes the mention away and the range renders as the plain text it already is.

## Replies

A reply is a reference, not a thread: it is an ordinary message for ordering, unread, the room list and
the poll, and it adds no notification — the room's badge says something happened, and anyone who must
reach a person @mentions them. MCP's `unreadMentions` counts replies to the caller as well, because an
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

[`PostImages::attach()`](../../app/Files/PostImages.php) **owns the outermost transaction.** A byte
write is not transactional: `compensating()` deletes the bytes it stored only when its own transaction
throws, so under an outer `DB::transaction` a later rollback would remove the rows and leave the bytes
on disk, with the compensation never run. So
`CreateGroupMessage` puts the insert, mention resolution, the cursor advance and the posted event inside
`attach`'s persist callback, not around it.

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

[`FilePolicy`](../../app/Policies/FilePolicy.php)'s `groupMessage` arm makes an attachment viewable
exactly when its group is ([`GroupTalkAccess::canView`](../../app/Features/GroupTalk/GroupTalkAccess.php)),
and the file's owning unit is `groupTalk`, so switching talk off takes the bytes with the screen. Like
the conversation, it applies no per-row filter.

## Deleting a message or a group

Neither a cascade nor the polymorphic `reactable_id` takes File bytes or reactions with a message, so
[`DeleteGroupMessage::purge()`](../../app/Features/GroupTalk/Actions/DeleteGroupMessage.php) and
[`DeleteGroup::purge()`](../../app/Features/Group/Actions/DeleteGroup.php) collect both. The reaction
sweep and the row deletes are one transaction under the [lock](#one-lock-order), so a reaction arriving
mid-purge cannot outlive its message; the bytes go after the commit. Deleting a message never touches
the messages answering it.

## Link cards

The first URL is previewed as on every other body ([link-cards.md](link-cards.md)). A message cannot be
edited, so nothing invalidates its card, and the conversation page is the read trigger because talk has
no detail page ([link-cards.md](link-cards.md#the-conversation-page-is-talks-detail-page)). Direct
messages carry no card: a private message's URL is not one this site announces to the far end.

## Reactions

The table, vocabulary and write path are [reactions.md](reactions.md). Writing is `canPost` (reacting
is speaking in the room), reading the reactor list is `canView`, and a refusal is the usual 404. Nothing
notifies, and reactions are invisible to unread: they create no message row and no unread read looks at
a version.

### The version is the second watermark

The poll reads forward from a `(created_at, id)` position, which a reaction does not move. So
`groups.talk_reaction_seq` issues a number per change and the touched
`group_messages.reactions_version` records it
([`TalkReactionVersion`](../../app/Features/GroupTalk/TalkReactionVersion.php)); the `UPDATE` on the
group row makes it unique and monotonic within the group. A timestamp would not do: at one-second
resolution a strict `>` drops everything sharing its second.

`GET .../talk/messages` takes an optional `reactionsAfter`:

- A no-op (re-adding what is held, removing what is not) does not bump, since a bump wakes every open
  tab to re-read the row.
- The watermark is read **before** the page query, so a reaction landing between them is not left below
  the client's next starting point.
- A capped page reports the last row it returned, not the snapshot, so it never steps over rows.

A request without the parameter is answered without `touched` and `reactionsVersion`, because the direct-message
conversation shares the poll and has no reactions. The history window does not poll, so it catches up
on return. A withdrawing member's rows go by FK cascade, and a message delete or group teardown removes
what a client would re-read; none of them bumps.

### One lock order

Talk's [`ReactionSurface`](reactions.md#one-write-path-one-lock-per-surface) is
[`TalkReactionSurface`](../../app/Features/GroupTalk/TalkReactionSurface.php), which holds
[`TalkWriteLock`](../../app/Features/GroupTalk/TalkWriteLock.php): the group row exclusively, then the
message re-read under it. The add, the remove, a message's purge and the group teardown all take the
group row first, which keeps them from deadlocking and makes the version's increment the group's
serialization point. A single-connection test cannot show the order; the tests pin the refusal and the
rollback.

## The row's action bar

The bar ([reactions.md](reactions.md#the-row)) is taller than a one-line follow-up row and overhangs it,
so the row's `z-10` states match the bar's revealing ones, `data-ack` included: without the lift the next
row paints over the overhang and takes its hits. Nothing may reintroduce a row-height floor; the spacing
between turns is the list's. On the first row with no older history the card's clip shaves 4px off the
bar's top at every width, accepted over giving the first row a different geometry.

## Access

[`GroupTalkAccess`](../../app/Features/GroupTalk/GroupTalkAccess.php):

- **Read = the group's `topic_read_access`**, the column the board and events read, so a group answers
  "who may read this" the same way everywhere.
- **Post = membership**; `topic_post_authority` is deliberately not consulted, so an admins-only board
  does not silence the group's chat.
- **Delete = the author, or a manager** of the group ([group-boards.md](group-boards.md#roles)).

A refusal is 404, so whether a group has a conversation is not observable.

### History carries no per-row filter

The OpenPNE 3 community feed hid a row whose author had left or blocked the viewer. **Talk hides
neither.** Topic and event comments, the precedent for content that belongs to a place, never filtered
on either count, and removing one side of an exchange leaves the other answering nobody. Blocking still
applies where it is about people: mention delivery, mention candidates, member pages.
