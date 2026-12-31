# Direct messages

A direct message is stored as OpenPNE 3 stored it: the authored row in `direct_messages`, one receipt
per recipient in `direct_message_recipients`, and each side's read and trash state on its own side's
columns. The mailbox screens (`/message/*`) read it as four boxes, and are what Classic renders.

Chat is a **second reading of the same rows** — no new table, no new column. A conversation is the
pair *viewer ⟷ counterpart*, and both directions of it are composed back out of the storage on every
read. Under Modern this reading replaces the boxes outright —
[Modern reads the store as chat](#modern-reads-the-store-as-chat) — while the draft form stays the
mailbox's and the trash is Classic's alone, and a message written on either surface appears on the
other because there is only one store.

## A conversation is two arms over one table

The two arms — what the viewer sent, what the counterpart sent — are
[`ConversationScope`](../../app/Features/DirectMessage/ConversationScope.php)'s.

Both arms select from `direct_messages` and test the receipts with `EXISTS`. A question about one message asks
for either arm at once (`apply()`). A page of the conversation takes the newest of each arm and puts
the two together (`arms()`): asked for either with an `OR`, MySQL went through every message the counterpart ever
sent, to anyone. A poll starts from the index of a sender's messages by time and reads what is new.

**Per-side visibility is the only filter.** The sent arm reads none of the recipient's columns and the
received arm none of the sender's, so trashing your copy takes it out of your conversation and leaves
theirs whole. Nothing else narrows a row — in particular **a block does not**, for the reason talk's
history does not filter either ([group-talk.md](group-talk.md#history-carries-no-per-row-filter)): a
conversation with holes in it is not the conversation that happened. What a block stops is putting two
people in front of each other, which is `DirectMessageAccess::canSend`'s job.

**A null counterpart is the withdrawn bucket.** Both member FKs are `nullOnDelete`, so a departed
member leaves no id to key a conversation by; every one of them collapses into the single conversation
at `/messages/withdrawn`.

## Ordering and paging

`(created_at, id)`, keyset, opaque `{iso8601}|{id}` cursors, capped pages, a poll for what has
arrived: exactly the design [group-talk.md](group-talk.md#ordering-is-the-created_at-id-tuple)
describes, down to the `latest` / `history` windows the client keeps.

The code is **not** shared, and that is deliberate — see [Separate from group talk](#separate-from-group-talk).
[`ConversationMessages`](../../app/Features/DirectMessage/Queries/ConversationMessages.php) and
[`ConversationCursor`](../../app/Features/DirectMessage/ConversationCursor.php) are the direct-message
side of it.

## The conversation list

[`ConversationList`](../../app/Features/DirectMessage/Queries/ConversationList.php) and
`ConversationScope` are held together by test rather than by shared code: `ConversationListBeltTest`
seeds one matrix and asserts that every row says what opening that conversation says, and that the
rows are exactly the conversations with anything in them.

The total comes back with the page's rows (`count(*) over ()`): every message of the viewer's is ranked
to find the newest of each conversation, and a count of its own would rank them all twice.

**Drafts ride under the list.** A draft has no receipt, so it is in neither arm of any conversation
and has nowhere else to be found; the mailbox's drafts box is a section of this screen.

## What the mailbox holds and a conversation has to place

Nothing about the storage is dropped or rewritten to make it read as chat.

| what | how the conversation reads it |
|---|---|
| several recipients (upgraded OpenPNE 3 multi-recipient sends and community messages) | the row appears in each recipient's conversation. |
| no recipient (an upgraded letter whose receipts were all quarantined, or a community message every other member had opted out of or was inactive for) | the sender's Classic sent box lists it as sent to the `withdrawn_member` term; it sits in no conversation, and its `/message/read/<id>` lands the sender in the withdrawn-member chat. |

A receipt's `read_at` is its recipient's own state — the unread line, the badges, the inbox mark — and
**the sender is never told** whether the counterpart has opened a message: nothing the screens or the
MCP tools give the sender varies with it.

## Search

Modern's search screen has a tab for the reader's own messages, over the same set as their conversations
([search.md](search.md#messages-are-read-from-two-sides)); `ConversationListBeltTest` holds the two
together. A sent message opens in its recipient's conversation, and one sent to several in the first's.

## Writing

`POST /messages/{member}` writes through
[`SendDirectMessage`](../../app/Features/DirectMessage/Actions/SendDirectMessage.php) — the mailbox's
own send, not a second write path. A saved draft is sent through `UpdateDraft`, with the same check
and notification and the same rate-limit figure. A chat message may carry the look of a sticker
([stickers.md](stickers.md)); the mailbox's forms send none.

Where a message with no words is listed — the conversation list, and the received-message mail, whose
stock wording quotes the body — a stand-in ([`ChatPreview`](../../app/Support/ChatPreview.php)) says a
picture arrived.

`DirectMessageAccess::canSend` refuses a block in either direction, a message to oneself, and a recipient whose login
an administrator has stopped. An AI account is held to fewer people still ([mcp.md](mcp.md#direct-messages)).

A message sent again after a lost answer is written once ([feature-modules.md](feature-modules.md#sent-once)).

### Who a new one may be with

[`RecipientCandidates`](../../app/Features/DirectMessage/Queries/RecipientCandidates.php): friends
lead and a term reaches the rest of the site, the two tiers the timeline's mention picker takes. A
blank term stops at the friends: it is what the screen opens on, and the site's roster in name order
is no answer to "who do I write to". Nothing bounds the name, unlike the mention picker — a
recipient is an id, and carries no text into the message.

## Unread

There is no read cursor. A conversation is composed at read time out of rows the mailbox owns, and
the only read state in the store is `read_at` on each receipt — which the mailbox sets one message at
a time, from the inbox, in any order. So the boundary is **the first unread message**, not a
read-through position: an older message left unread under newer read ones is an ordinary state here,
and a "you have read up to here" line would be a lie the moment it met one of those holes.

Unread means the **received** arm and nothing else: a message written by the counterpart, visible in
this conversation, whose receipt the viewer has not opened. The viewer's own messages carry no unread
state, and a receipt the viewer has trashed is not on the screen to be read either.

[`ConversationUnreadSnapshot`](../../app/Features/DirectMessage/Queries/ConversationUnreadSnapshot.php)
answers the count and that first message. It is **fixed for the visit**, for the reason
[group-talk.md](group-talk.md#the-divider-is-a-snapshot-and-the-banner-is-what-it-cannot-draw)
sets out.

The snapshot's `firstUnread.at` goes out through `ConversationMessageSerializer::instant()`, the
same conversion a message's `createdAt` takes, because the client compares them directly.

### Mark-read

`POST /messages/{member}/read` (and `/messages/withdrawn/read`) takes the id of the last message the
client **rendered**, and the client reports only while it is visible and at the foot of the live
window. On the server:

- what moves is a set: every **live** receipt of the viewer's, on a received row of this
  conversation, at or before that position. One statement, so a page's worth of backlog is one write.
- monotonic by construction rather than by a guard, since `read_at` only ever goes from null to a
  time: replaying an older report marks nothing, and two tabs reporting out of order cannot walk the
  boundary backwards.

### Two counts, two questions

The Modern badge is
[`CountUnreadConversations`](../../app/Features/DirectMessage/Queries/CountUnreadConversations.php):
**how many conversations have something new**, not how many messages — a message count is dominated
by whoever wrote most, which says nothing about where to go next, and it is the reading the group
badge already takes ([group-talk.md](group-talk.md#two-different-numbers)).

The Classic home caution keeps
[`CountUnreadDirectMessages`](../../app/Features/DirectMessage/Queries/CountUnreadDirectMessages.php),
the inbox's own message count: it links into the mailbox, where the number it announces is the rows
waiting there. Same receipts, different question — which is why the two are separate queries reaching
the screen as separate props rather than one number two screens disagree about.

Both ask for the unread rows of one member, on every page, so `direct_message_recipients` has an index
of exactly that question. Without it the header reads every message the member ever received.

## Deleting a conversation

[`DeleteConversation`](../../app/Features/DirectMessage/Actions/DeleteConversation.php) sets
`*_deleted_at` and `*_purged_at` together on the viewer's side of the rows the conversation shows.

- **Trash and purge move together.** The trash is somewhere to change your mind about one message;
  answering "delete this conversation" by moving all of it there would be answering something else.
- **The next message brings it back, holding only itself.** Nothing records that a conversation was
  deleted — the list is composed out of the rows the viewer still holds — so this is the chat
  semantics falling out of the reading model rather than being implemented.

- **Only up to what the screen held.** The request names the newest message that was on the screen
  when the button was pressed (`messageId`, null for an empty screen), and the rows at or before that
  position move, as mark-read's do. A message that arrived while the question was open, or one the
  member never loaded below an older slice, has not been seen: it stays, unread, the conversation is
  still in the list with it, and the answer says so. A request without the field is refused (422)
  rather than read as "everything", which is the reading that purged unseen messages. The id is a
  position and is not looked up inside the conversation, since its row may have left the member's
  side from another tab in the meantime.

Attachment bytes stay: purge revokes the purging side's *view* (`DirectMessageAccess::canViewMessage`),
and the message is still the other side's.

## Modern reads the store as chat

The mailbox URLs are OpenPNE 3's, durable, and already in members' mail and bookmarks, so **none of
them moves**. What changes under Modern is what they answer; Classic renders every one of them
unchanged.

## Separate from group talk

The two conversation surfaces share their **frontend stream** ([`lib/chat/`](../../resources/js/lib/chat/):
the window state machine, the merge rules, the poll, the divider and mark-read reporting drawn
over them, the rule that folds a run, and where the reader stands and is moved to). Tables, queries and serializers
are each feature's own, and that separation is a contract rather than an accident: a private message
between two people and a message in a room are the same shape on screen and different things in the
system. Concretely, a direct message parses no `@mentions` and no `#hashtags`, so it creates no rows
in any other feature's tables.
