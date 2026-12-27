# Group boards

A group's **board** is `group_topics` and `group_events`: a titled thread with a body and a comment
list, ordered by `bumped_at` rather than by post date. The two are a deliberate parallel hierarchy,
OpenPNE 3's `communityTopic` and `communityEvent` modules of `opCommunityTopicPlugin` ported as two
feature modules whose shared shapes are pinned by tests rather than by a common base class.

Talk has its own document ([group-talk.md](group-talk.md)), and so has the calendar, which
shows events among its entries ([group-calendar.md](group-calendar.md)). All of these share the group's
`topic_read_access`; `topic_post_authority` gates topics, events and the calendar, and not talk.

## Site-wide recent lists

`/topics` and `/events` (OpenPNE 3 `recentlyTopicList` / `recentlyEventList`) list the viewer's
joined groups' threads
([`ListJoinedGroupTopics`](../../app/Features/GroupTopic/Queries/ListJoinedGroupTopics.php)).

## Roles

A member of a group is a Member, a Sub-admin or its Admin
([`GroupRole`](../../app/Features/Group/GroupRole.php)); to manage a group is to be Admin or
Sub-admin (`GroupRole::canManage()`).

Anyone who manages the group may delete any post inside it (a talk message, a topic, an event or a
board comment), but only the admin edits another member's topic or event. OpenPNE 3 gave a sub-admin
no reach over the board at all; talk, which OpenPNE 3 did not have, let anyone who manages the group
delete, and the boards follow it so that one rule covers every post inside a group.
The owner of an AI account deletes what it wrote wherever they can see it, without having to be in the group
([mcp.md](mcp.md#running-a-bot-member)).

What else each may do. Where a row says "admin", a sub-admin is refused:

| Act | Who |
| --- | --- |
| Open the group's page and its top image | every signed-in member, whatever `topic_read_access` says |
| Post a topic, an event or a calendar entry | a member; with `topic_post_authority` `AdminsOnly`, the admin |
| Comment, react, vote, take part in an event | a member, whatever `topic_post_authority` says |
| Edit a topic or an event | its author while still a member of the group, `AdminsOnly` or not; the admin |
| Delete a topic or an event | its author while still a member of the group; whoever manages the group |
| Delete a comment on one | its author, also after leaving the group; the author of the topic or event while still a member; whoever manages the group |
| Change the group's name, description and settings | whoever manages the group |
| Let an applicant in or turn them down | the admin |
| Remove somebody from the group | whoever manages the group, and only a plain member: a sub-admin is demoted first |
| Appoint or demote a sub-admin, hand the group over, delete it | the admin |

## The group row is the lock

An action that changes a member's role or the pending-admin nominee opens a `DB::transaction`,
re-reads the group row with `->lockForUpdate()`, and runs **all** of its role guards against that
locked re-read, never against a role snapshot taken before the lock. The group row is the
serialization point, so concurrent appoint / demote / drop / transfer / quit and admin withdrawal
cannot interleave, and each sees the others' committed effects. That is what keeps "exactly one
admin per group" true when two members accept a transfer at once, or a transfer is accepted while
the old admin withdraws ([`AcceptAdminTransfer`](../../app/Features/Group/Actions/AcceptAdminTransfer.php)).
Approving, declining, withdrawing a transfer, deleting the group and editing its settings re-run
their role check under this lock too.

[`AddAllMembers`](../../app/Features/Group/Actions/AddAllMembers.php) and
[`JoinDefaultGroups`](../../app/Features/Group/Actions/JoinDefaultGroups.php) write to a live group
outside the protocol on purpose: they only insert plain Member rows and touch neither a role nor
`pending_admin_member_id`. [`JoinGroup`](../../app/Features/Group/Actions/JoinGroup.php) takes the
lock to read membership, a pending request and the join policy as an approval would leave them. [`RejectAdminTransfer`](../../app/Features/Group/Actions/RejectAdminTransfer.php)
clears the nominee without the lock, as its own compare-and-set.

When the last admin withdraws and [`WithdrawMember`](../../app/Features/Member/Actions/WithdrawMember.php)
promotes the longest-tenured member, a person before an AI account, it clears the pending transfer under the same lock: the
successor did not ask for it, and accepting it would demote them. OpenPNE 3 kept the nominee. The
old admin's note (`pending_admin_note`) is cleared whenever an admin leaves, so a note is only ever
shown under the admin who wrote it.

These edges are accepted rather than closed:

- An admin who withdraws while another admin remains leaves the pending transfer in place, and an
  accept then demotes every remaining admin. A second admin comes from OpenPNE 3 data that held two
  `admin` positions.
- A post's delete (a talk message, a topic, an event or a board comment) checks the deleter's role
  once, before it takes any lock, so a demotion or transfer that commits in between counts as coming
  after the delete; the harm equals a delete done a moment before it.

Being the nominee is state, not a role, so accept and reject carry no policy ability and the
action's `NoTransferPending` check is authoritative. `AppointSubAdmin` refuses a nominee target, as
OpenPNE 3 refused an `admin_confirm` holder; demoting a nominee who is already a sub-admin is still
allowed, and a new request silently replaces a different pending nominee.

## AI accounts leave with their owner

Who leaves a group that only its members read, or is dropped from it, would go on reading it through an
AI account that stayed. [`SeatRemoval`](../../app/Features/Group/SeatRemoval.php) therefore ends the
seats of their AI accounts under the same lock, sub-admins included, and the confirmation names them.

- In a group that every member may read, the accounts stay: there is nothing to keep from the owner.
- An AI account that is the group's admin stays, as an admin leaves no group before handing it over.
- Nothing stops the owner from having an account join again where joining is open, as they could themselves.
  Where it needs approval, the group's admin decides, on an application that was already waiting too.
- An account that is in a group its owner is not in was let in as itself, and stays when the group is closed later.

## Tearing a group down

[`DeleteGroup::purge()`](../../app/Features/Group/Actions/DeleteGroup.php) reclaims what no cascade
touches, File bytes and reactions (`reactable_id` is polymorphic and carries no foreign key), across
the header image, the talk, the topics, the events and their comments: the reactions go in one
transaction and the bytes after it commits. The group row is locked first, then every topic and event row under it
([`BoardSweep`](../../app/Features/Group/BoardSweep.php)); teardowns of one group are already
serialised by its row, so no order among the board rows is needed. Only then does
`DeleteGroup::__invoke` check that the actor is still the admin: that read takes the transaction's
snapshot, and taken before the boards are held it would miss a board write committed in between.

The group row alone does not stabilise the boards: a new topic or event waits on it through its
foreign key, but a comment or reaction writer takes the topic or event row and never the group's.
Without the board locks, a reaction arriving between the sweep and the cascade would take a free
topic and outlive its comment, or the topic itself. A single topic or event goes the same way on its
own (`DeleteTopic::purge`, `DeleteEvent::purge`): its row locked, its own and its comments' reactions
swept under it, its Files purged after the commit.

The teardown's reactions are found a page at a time, so no statement grows with the group, and deleted by
primary key, so the sweep locks only the rows it deletes.

## Comment threads page by id

[`GroupTopicCommentThread`](../../app/Features/GroupTopic/GroupTopicCommentThread.php) and
[`GroupEventCommentThread`](../../app/Features/GroupEvent/GroupEventCommentThread.php) port
OpenPNE 3's `sfReversibleDoctrinePager`, ordered by `id` (OpenPNE 3 `setSqlOrderColumn('id')`),
never by `number`. `number` was OpenPNE 3's racy max+1 label, so migrated data may carry it out of
order or duplicated, and paging by it would drift the page boundaries away from OpenPNE 3's; `id` is
the monotonic insertion order. Modern reuses the same pager rather than shaping its own: the two
surfaces must list a thread identically, and neither may serialize an unbounded thread in one
response. A notification opens at `addressOf()` a comment: the page it is on now, with the row's `#comment-ID`. The group's
photos build the same address from a count they read for all of them at once.

## The board key is bumped_at

A thread's `bumped_at` follows its comments
([`BoardBumpedAt`](../../app/Features/Group/BoardBumpedAt.php)). Deleting a comment settles it back
to the last surviving one, a departure from OpenPNE 3, which left the stamp where the deleted
comment put it. OpenPNE 3 ordered its board by `updated_at`, which its cascade-save moved on every
comment and every edit; its `topic_updated_at` / `event_updated_at` moved on the same two events and
are not carried. The column has no default, so a write path that forgets it fails rather than
storing the engine's clock.

A Modern list row shows `bumped_at` ([`BoardStamp`](../../resources/js/pages/community/board-stamp.tsx))
and the detail shows `created_at`: the two screens name different instants on purpose, and their
labels are what keep them from reading as one.

The migration that introduced the column backfills it from the comments and must run with no old
code writing: the old comment path bumped `updated_at` only, and the new one needs the column.

## When an event starts

`open_date` is a day, and `open_time` is the optional time of day beside it, on the site's clock
([runtime.md](runtime.md#site-timezone)), kept as written and never as an instant in UTC: "19:00 on the 5th"
is what the members agreed on, and it stays that if the site's timezone or its daylight-saving rule
changes. They are two columns because the day decides more than the
display: the join window and the deadline each run to the end of a day
([`GroupEvent`](../../app/Models/GroupEvent.php)), and a time inside `open_date` would move them. The
time is stored as `H:i` text and not as a TIME, which MySQL answers with seconds and SQLite as written.

OpenPNE 3 had no field for the time, so its members wrote it in the free text beside the date
(`open_date_comment`). An upgraded event keeps that text as written and no `open_time`: nothing reads a
time out of the text. A form that sends no `open_time` leaves the stored one alone, an empty one clears
it.

## Adding an event to a calendar

`/events/{event}/calendar` answers with the event as an iCalendar file
([`EventCalendarFile`](../../app/Features/GroupEvent/EventCalendarFile.php)) to whoever may read the
event. Modern has a button for it until the event is over; it is a file and not a link to one
company's calendar, so it serves whichever calendar the member uses. Classic, which had none, has no
button.

- An event without a start time is a whole-day entry. One with a start time runs an hour, as events
  hold no end.
- The file is a copy. The button says that a later change does not reach the calendar, and adding the
  changed event makes a second entry: some calendars drop an update of an entry they hold in silence,
  which would leave the member with the old time.
- The file is sent `inline`, so that Safari on an iPhone can show the entry with its button to add it.
  A browser that cannot show it saves it.
- An Inertia visit is sent on to the event's page: the Modern login makes one to where a guest was
  heading, and cannot take a file.

## Making an event from an earlier one

An event's menu on Modern opens the form for a new event filled from it, for whoever may post an event
in that group, whoever wrote the earlier one. The open date and the application deadline are left
empty, since a day of the earlier event is never the day of the new one; the start time and the note
beside the date are kept. Participants, comments, reactions and the poll stay with the earlier event.

The attachments are shown in the form and copied when it is sent
([`CopiedUpload`](../../app/Files/CopiedUpload.php)): each meets the checks of an upload and gets a row
and bytes of its own, so deleting either event leaves the other's. The form names the ones it showed, so
an attachment added to the earlier event meanwhile is not copied unseen. When the earlier event is
deleted before the form is sent, the new one is posted without them. An `op3` body stays `op3` in the
copy, as it does in an edit.

Nothing links the two events afterwards. Classic has no such entry, as OpenPNE 3 had none.

## Taking part in an event

OpenPNE 3 took an RSVP only through the comment form, with a comment required, and Classic keeps
that: its button posts to the comment endpoint, which flips the member's participation. Modern has
one button beside the event's facts and no comment to write
([`GroupEventParticipationController`](../../app/Features/GroupEvent/GroupEventParticipationController.php)).
It asks for a state, joined or not, rather than a flip, so a page left open or a second press cannot
undo what the member meant. Both ways end in
[`SetParticipation`](../../app/Features/GroupEvent/Actions/SetParticipation.php), under the same
limits.

Without a comment the event does not rise on the board, which follows comments, and only its author is
notified ([notifications.md](notifications.md#event-participation-rows)). A reader outside the group is told that only members can join or comment, with a
link to the group's page.

### The waiting list of a full event

Where an event with a capacity is full, a member goes on its waiting list (`group_event_waits`, in the order of the
ids) instead of being turned away. An event without a capacity never has one, and nobody is on it without a press. The
organizer can do without one (`accepts_waiting`, on by default): a place that comes free then goes to whoever presses first,
or to someone the organizer asks. Turned off later, it takes nobody new, and those already in turn keep their place in it,
which was promised to them. A row there is not participation, so everything that reads the roster stays as it was.

[`EventWaitingList::fill()`](../../app/Features/GroupEvent/EventWaitingList.php) gives a place that comes free to the
first in turn, who takes part from then on and is told so
([`EventPlaceGivenNotification`](../../app/Notifications/GroupEvent/EventPlaceGivenNotification.php), on every channel by
default). To ask each one first would need a time limit, and a site without cron has nothing to end it with. Whoever cannot
come cancels, and the place goes on.

- It runs once what made the place free is committed: a cancellation, an administrator's removal, a withdrawal, an edit (a higher
  capacity or none, a later deadline). It has a transaction of its own under the event's row lock. In one with the
  cancellation, InnoDB's gap locks on the roster's index made two events canceled at the same moment deadlock.
- A process that ends between the two leaves the place free with nobody coming to give it. The event's page looks for that
  and gives it (`fillLeftFree()`), so whoever opens the event next puts it right. It waits a minute after an edit, which gives
  the places itself.
- Between the two a place is free and spoken for: joining counts those in turn as if they were in (`isFullFor()`).
- After the deadline, or once the event is over, no place is given: the roster takes no change either way then, so whoever got one could not
  cancel.
- Who has left the group or may not log in is passed over and keeps the row. Back again while a place is still free, they get it as
  soon as anybody opens the event or presses there. A press to wait where a place is free joins.
- With events switched off no place is given, as nobody could be told.
- The author is told of the one who joins as of any other. That members wait is on the event's page and not a notice.
- An edit that moves the date is not told to those who wait. The notice of the place says when and where.

### Slots of an event

An event can be split into slots (`group_event_slots`): jobs such as the desk and the kitchen, or times, each with a name and
a capacity of its own. A member takes part in one of them, which `group_event_members.group_event_slot_id` names. An event
without slots is as before.

- An event with slots has no capacity of its own (`capacity` is null): what counts is each slot's. Everything that asks how many places
  are left asks it for a slot, null being the whole event (`EventWaitingList::isFullFor()`).
- Joining needs a slot, and one of this event. Joining another one moves the member there, or is refused where it is full, and then
  the member keeps the place they had. The author is told of who joins, not of a move.
- Each slot has a waiting list. A member waits for one slot at a time, and only while they take part in none.
- Saving the form sends the whole list ([`EventSlots::save()`](../../app/Features/GroupEvent/EventSlots.php)). A slot somebody takes part in cannot
  be removed; who waited for a removed one is off the list. A form without the field, which is Classic's or one opened before the update, leaves
  the slots as they are.
- Who joined before the event was split stays without a slot, counts in none, and chooses one on the page. Who waited then is off the list,
  as there is no whole event to wait for.
- Classic shows the slots with a button for each, and does not edit them. Its button that joins with a comment is not drawn there, as it names
  no slot.

### People without an account

Whoever may edit an event can sign up somebody who has no account, by name (`group_event_non_members`): a neighbour who
telephoned, a member's child. They are counted like a member, against the capacity and in every number of participants
(`GroupEvent::participantCount()`, and `headcount()` from the counts of `GroupEvent::HEADS` in a list).

- **The name is somebody else's personal data, and they are not here to see it.** So it is the only thing asked for, and only those who may edit the
  event read it ([`EventNonMembers::shownTo()`](../../app/Features/GroupEvent/EventNonMembers.php)). Everybody else is told how many. It goes when
  it is taken off or the event is deleted, a copy of the event leaves it behind, and there is no list of such people beyond an event.
  The admin panel shows none of them, and its number of participants, which
  opens the list of members, is of members alone. A home issue shows them in the number and does not rank an event by them.
- A full event or slot refuses them as it refuses a member, and who waits comes first. Taking one off gives the place to the waiting list.
- They can be added and taken off after the deadline and the event too, by who could move the deadline anyway. No waiting member is given a
  place then, so none is kept for them.
- The same name is not taken twice, so that a press repeated changes nothing. With another slot it moves there, which is also how one who was
  there before the event was split gets a slot.
- Nobody is told of them.
- Classic shows them on the list of participants, and the form is Modern's.

## Photos

`/groups/{group}/photos` lists the pictures of a group's talk, its topics and events and the comments
on them, newest post first ([`GroupPhotos`](../../app/Features/Group/Queries/GroupPhotos.php)). The
strip on the group's page has a read of its own, without the comments' pictures, as every visit pays
for it. Modern only: OpenPNE 3 had no such page, and Classic is sent to the group's page.

- A source is read only when its section is open to the viewer, and every file is asked again through
  the policy that guards its bytes. A deleted post takes its pictures along. Blocks hide nothing here,
  as they hide nothing in the talk and on the boards.
- The order is by when the post was made, not `bumped_at`: a comment on an old topic does not make the
  topic's pictures new. The cursor carries the source beside the time and the id, as posts of two
  tables can share both.
- Pages count posts, not pictures. A page whose files are all refused can therefore be short or empty
  with older ones behind it.
- Talk, topics and events walk the group's own time axis ([ordering.md](ordering.md)) and stop at the
  page. The picture is asked for as a value, not an `EXISTS`: MySQL turns the latter into a join and
  sorts every picture of the group. No index orders a group's comments by time, so theirs are found
  from the pictures: at worst all comment pictures of the site, about 300 ms for 100,000 of them on
  MySQL, also in a group without one. Ids come first and the full rows after the cut.

The name of the first month opens the grid of months, as on the month page of the home issues. They are counted
([`GroupPhotoMonths`](../../app/Features/Group/Queries/GroupPhotoMonths.php)) only when it is pressed (and by Back to a page that had them), since that
reads every picture of the group. `?month=2029-05` begins the list at the end of that month on the site's clock and goes on
to older ones; the newer are reached through the grid.

A page, measured on a site of a million messages, 20,000 topics and half a million comments
(MySQL 8.4 / MariaDB 10.11 / SQLite):

| Group | MySQL | MariaDB | SQLite |
| --- | --- | --- | --- |
| Ordinary, 3,000 messages | 25–30 ms | 22–25 ms | 55–60 ms |
| 200,000 messages, 8 pictures | 390 ms | 270 ms | 150 ms |
| 400,000 messages, 160,000 topic comments | 225–440 ms | 320–450 ms | 75–95 ms |

A comment's link names the page of its thread, for which the newer comments are counted: 30 pictures
in one topic of 100,000 comments add about 300 ms on MySQL.

## Reactions

A topic, an event and each of their comments take the emoji reactions of [reactions.md](reactions.md)
([`GroupTopicReactionController`](../../app/Features/GroupTopic/GroupTopicReactionController.php),
[`GroupEventReactionController`](../../app/Features/GroupEvent/GroupEventReactionController.php)).
Reacting is the group's write permission (`canComment`: membership), as commenting is; the reactor
list is the board's read permission on the route, though the page offers it to members only. A
withdrawing member's topics, events and comments stay with a null author, and so do the reactions on
them; the group teardown is what sweeps a board.
