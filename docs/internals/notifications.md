# Notifications

The member-facing notification system: what fires them, how a member opts in or out (the
"notification catalog"), and how the pieces layer. The catalog mirrors an **OpenPNE 3
notification extension** — an add-on carried by some OpenPNE 3 sites, not vanilla OpenPNE 3 —
whose per-member `member_config` opt-in keys are what the upgrade imports, along with the key stock
OpenPNE 3 kept for the new-message mail. Mail wording is the
admin-editable template system (see [`app/Mail/Template/`](../../app/Mail/Template)); this
document covers the delivery model around it.

## The three layers

1. **Live counts** — "needs action" numbers derived from each domain's own truth (pending
   `friend_requests` rows, unread `direct_message_recipients`, pending `group_join_requests`,
   talk rooms with a message past the member's read cursor).
   No notification table, no seen state: acting on the item (accept / reject / read) is what
   makes the count drop. [`App\Features\Home\UnreadCounts`](../../app/Features/Home/UnreadCounts.php).
2. **Display surfaces over layer 1** — Modern's nav badges, its dashboard notice panel, and the
   Classic home cautions. The notice panel reads layer 1 alone, and the polls that wait for the member (home-issues.md): "needs action" items only, so the
   layer-3 unread-row count stays with the bell — a panel row would restate that badge without
   adding anything. The Classic header's notification center reads
   layer 3 alone (below).
3. **Per-event records** — one row per event (per post for reactions, [below](#reaction-rows)) in the
   standard Laravel `notifications` table, written by the `database` channel of each notification
   class or, for reactions, a channel of its own, carrying a `kind` discriminator plus entity ids.
   Read state is the row's own `read_at`. Read by the feed
   ([`app/Features/Notifications/`](../../app/Features/Notifications), `/notifications`): opening a
   row marks it read and redirects to its target — a row no longer there (the talk broadcast keeps only
   a room's newest, and a reaction row is replaced by the next) returns to the feed instead, and one belonging to a switched-off unit is refused — and viewing the feed marks nothing. Reading what a
   row points at marks it read too: the feed is an inbox, so a row is spent by the thing it
   announces ([`NotificationTarget`](../../app/Features/Notifications/NotificationTarget.php) names
   that per kind, [`ConsumeNotificationRows`](../../app/Features/Notifications/ConsumeNotificationRows.php)
   applies it). On a chat surface the read is the read cursor rather than the page view, since
   opening a conversation is not reading what sits above where the reader stopped.

   A landing page is a GET, so **a GET writes `read_at`** here — unlike the row-open and the auth
   screens, which are POSTs so that no prefetch can spend them. What a prefetch spends here is a bell
   number: the domain state the row is about is untouched. The Modern chrome sends a link's request
   on the press ([`press-prefetch.ts`](../../resources/js/lib/press-prefetch.ts)) for section tops; a
   link to a page that spends rows on GET must not carry it, or a press that turns into a scroll
   would mark a landing page read that was never opened.

   **Returning to the feed re-reads it**: a restore hands back the page from before the row the
   member just opened was marked read. Modern re-reads every restored page
   ([`revalidate-on-restore.ts`](../../resources/js/lib/revalidate-on-restore.ts)); Classic reloads
   only this screen ([`classic-refresh-on-restore.js`](../../public/js/classic-refresh-on-restore.js))
   and has its header ask `GET /notifications/center/counts` for the badges again on every other
   page ([`classic-notification-center.js`](../../public/js/classic-notification-center.js)). Modern
   reports the unread-row count (via `UnreadCounts`, alongside the layer-1 numbers) in the nav badge
   and the phone bottom bar's notifications tab, both from the shared `unread` prop.

   Classic lists each row as a POST to the open route, which keeps target resolution on that request
   rather than on every listed row. Classic also reaches these rows
   from the header notification center, whose panel lists one capped window
   ([`NotificationCenterWindow`](../../app/Features/Notifications/NotificationCenterWindow.php))
   while its badges count every unread row, as the Modern bell does. See
   [classic-compatibility.md](classic-compatibility.md).

### How long a row is kept

A post open to all members writes a row for each of them, so rows do not stay for good:
[`PruneNotifications`](../../app/Support/PruneNotifications.php) deletes one read more than 90 days
ago, and one still unread 180 days after it was written. What the row announced stays: a pending
friend request is still on its own page, and in the layer-1 counts. It runs daily
([runtime.md](runtime.md#scheduled-tasks)). A site without cron deletes for five seconds an hour, so
after the update that brought this a large one takes a few days to catch up.

### What a row quotes

A row's sentence names the group it is about, and the feed shows an excerpt of the content under it.
[`NotificationPreview`](../../app/Features/Notifications/NotificationPreview.php) reads both from the
row's ids when the feed renders or the push is sent, never from the stored `data`, so an edit shows as
it reads now. The excerpt passes the access check opening the row applies: once the content is deleted
or the recipient may no longer read it, the row keeps its sentence and quotes nothing. The group's name
needs no such check, because any member may open any group's page; the sentence falls back to one
without a name when the group is gone, or when the row reaches it only through a topic or an event that
is.

A page's rows are read together, and what they quote must cost the same number of queries however many
there are. In a push the body is cut to the room the title leaves under the push library's size limit; names that
alone would pass it are shortened. The
Classic header's panel takes the sentence alone, keeping the shape OpenPNE 3's had; the Classic feed,
which has no OpenPNE 3 screen behind it, shows the excerpt as Modern does.

### Liveness

The shared `unread` counts would otherwise only move on a navigation. An open Modern tab refreshes
them every 60s while it is visible — and immediately on returning to it — from
[`GET /unread-counts`](../../app/Features/Home/UnreadCountsController.php), which runs the count
queries and the sidebar's room list ([group-talk.md](group-talk.md#the-joined-group-list-is-a-room-list))
and nothing else, then pushes both into the shared props client-side
([`unread-sync.tsx`](../../resources/js/components/unread-sync.tsx)). The document title mirrors the
layer-3 unread-row count as a `(N) ` prefix, applied through Inertia's title callback because the
head manager owns that DOM write. A failed refresh keeps what it has, and one
answered while another page is landing is read again once it has: a client-side prop write in that
gap cancels the visit ([`page-landing.ts`](../../resources/js/lib/page-landing.ts)). The
process that tells an open conversation of something new ([live-updates.md](live-updates.md)) does not
reach this layer; a closed tab is reached by web push instead (below).

**Read-state separation is the invariant**: layer-1 counts never consume `read_at`, and reading
the feed never mutates domain state. The other direction is the rule, not a violation of it —
reading, or answering, what a row is about marks the row read. OpenPNE 3 kept only the per-event
side — a `member_config` array capped at 20, which both its badges and its panel read — so a count
there could never disagree with the list under it. These layers answer more questions than that
store could, which is why each display surface has to say which layer it is reading.

## The per-member catalog

[`NotificationKind`](../../app/Notifications/Settings/NotificationKind.php) is the closed
registry of member-configurable notification kinds (the extension's `notification_config.yml`
catalog). Each kind is toggleable per
[`NotificationChannel`](../../app/Notifications/Settings/NotificationChannel.php) it offers
(`NotificationKindDefinition::$channels`): **mail** gates the notification email, **web** gates the
layer-3 record. Rows live in
[`member_notification_settings`](../../database/migrations/2026_07_08_000001_create_member_notification_settings_table.php);
an **absent row means the kind's per-channel default**. An explicit choice is stored even when it
equals the default (the UI saves what the member picked; the upgrade writes one wherever the source
has the kind's own key), so a default flip later applies only to members with no stored row.

Some defaults are the administrator's. `group_talk_new_message`'s **web** default is the
`group_talk_notify_default` setting ([group-talk.md](group-talk.md#what-talk-notifies)), and its mail
default is off whatever the site says. The **mail** default of the four "new post" kinds of the
timeline and the diary, whose audience can be the whole site, is `timeline_new_post_mail_default` and
`diary_new_post_mail_default`. Those two are on where no row is stored, so a running site and one
upgraded from OpenPNE 3 mail as before; `openpne:install` stores them off for a new site, and
`group_talk_notify_default` as `all`, where no row means mentions only
([`NewSiteSettingsSeeder`](../../database/seeders/NewSiteSettingsSeeder.php)). A site said to be for more
than about 100 people, by `openpne:install --large` or the answer to `openpne:setup`, starts with
`mentions` ([`SiteSize`](../../app/Setup/SiteSize.php)): every message of every room is hundreds of
pushes a day for a member of a busy large site. It is asked and not counted, because a new site has no
members yet, and a default that moved by itself as they join would stop notices nobody turned off. On such a channel
(`NotificationKind::hasSiteDefault()`) a settings save stores no row for a value the member left as
the site has it — the exception to the rule above. Without it, a save (the Classic form posts every
kind on every save) would freeze the site default into a row per member and the next administrator
flip would silently pass them by. What happens to a row that is there differs:

- **New posts, mail**: a row stays, even equal to the default, so a later flip never undoes a choice.
  "Everyone" and "friends only" are written together, because "friends only" is the first off and the
  second on: with one of them still following the site, a flip would turn it into another choice.
- **Talk, web**: a row equal to the default is deleted, which
  [`BroadcastGroupMessagePosted`](../../app/Jobs/BroadcastGroupMessagePosted.php) relies on
  ([Broadcast fan-out](#broadcast-fan-out)).

A Classic page opened before a flip and saved after it still posts the old default, which is then
stored as the member's choice. Both surfaces label such a value **"(default)"** while no row backs
it, so an unticked box reads as the site's answer rather than one the member gave, and the talk
category lists the rooms the member chose for one at a time
([`TalkNotifyExceptions`](../../app/Features/GroupTalk/Queries/TalkNotifyExceptions.php)): such a choice is an
exception to what these toggles say ([group-talk.md](group-talk.md#one-rooms-notifications)).

## Mail headers

Every outbound mail is **From** the configured `mail.from.address`, so the sending identity stays
the one the mailer is authenticated for; a notification shows it under the site name (`sns_name`),
other mail under `mail.from.name`. The administrator's `admin_mail_address` setting is where replies
go: when it differs from the From address,
[`ApplyAdminMailAddress`](../../app/Listeners/Mail/ApplyAdminMailAddress.php) adds it as
**Reply-To** at `MessageSending`, for every mail whatever built it. A mail that sets its own Reply-To
keeps it. When the two addresses are the same (the setting's default), or the administrator's
address is itself a placeholder, no Reply-To is added.

While `MAIL_FROM_ADDRESS` is **not configured** — empty, or under one of the RFC 2606 documentation
domains the shipped placeholder lives in (`MailFromAddress::PLACEHOLDER_DOMAINS`,
[`MailFromAddress`](../../app/Support/MailFromAddress.php)) — the same listener sends From the
administrator's address instead, as OpenPNE 3 did, and adds no Reply-To.

## Recipient addresses

Some mobile carriers once gave out addresses whose local part has two dots in a row or a dot at either
end (`a..b@example.com`). OpenPNE 3 accepted them, so an upgraded member may hold one, but RFC 5322
allows such a local part only in quotes, and Symfony throws `RfcComplianceException` for it as it is.
[`App\Mail\Message`](../../app/Mail/Message.php), which every mail is built on, quotes the local part
(`"a..b"@example.com`), so the headers and the SMTP envelope carry the quoted form; the quotes are
not part of the mailbox's name. [`MisplacedDots`](../../app/Support/MisplacedDots.php) decides which
addresses that is, and leaves every other one as it is. Whether the receiving server takes the
quoted form is up to that server.

Only the outgoing mail is changed. `members.email` keeps the address as the member types it, sign-in
and the password reset look it up in that form, and the reset forms check it with
[`MailableEmailAddress`](../../app/Rules/MailableEmailAddress.php). A new address is still refused in
this form ([identifiers](text-comparison.md#identifiers)).

## Gating flow

A notification's `via($notifiable)` decides channels through
[`RendersMailTemplate::templateChannelsFor()`](../../app/Notifications/Concerns/RendersMailTemplate.php):

- `mail` requires the template to be enabled (admin's `mail_templates.is_enabled`, always true
  for non-configurable templates) **and** the recipient's mail toggle for the kind.
- `database` requires the recipient's web toggle for the kind.

Account-security and transactional mails (password reset, email change, registration-complete,
the withdrawal receipt + admin notice, and the takeover-detection alerts — password changed,
two-factor enabled/disabled, a sign-in from a new browser, …) are not catalog kinds and are never member-gated — they are
`['mail']` only. An AI account's withdrawal mails nobody — it has no address for a
receipt, and the operator notice is about the membership, which it was never part of. The
two-factor-disabled alert fires only for the removal of a *live* factor, so cancelling a pending
set-up sends nothing.

The group-join notice to admins is no catalog kind either, and is `['mail', 'database']`: its opt-out
is the **per-group** `groups.is_join_notification_enabled`, applied by the recipient query, plus the
`group-join` template toggle for the mail part. A request to join an approval group notifies the same
admins the same way, but only the `group-join-request` template toggle stops its mail: the per-group
switch is for joins, and an admin who chose approval has to hear about requests to answer them. The
admin who approves one gets no join notice for it, and the applicant is told: a feed row, and a mail
only the `group-join-approved` template toggle stops. It names no approver, as it is sent across a
block too. A declined applicant is told nothing.

One row has no notification class: `ai_owner_shown`, which a migration writes to every member who owns
an AI account ([member-profile.md](member-profile.md#the-owner-of-an-ai-account)). It is no catalog
kind and belongs to no feature unit, so nothing turns it off, and it is never mailed or pushed.

`profile_edited_by_administrator` is no catalog kind either and is `['database']` alone: a member cannot turn off being told that
an administrator changed their profile ([member-profile.md](member-profile.md#edits-by-an-administrator)).

A mail about the security of an account (a login from a new browser, a changed password, an added or
removed second factor) becomes a feed row of the kind `account_security` for a member no mail reaches, and besides the mail for one with a login ID
([`TellsOnSiteWithoutMail`](../../app/Notifications/Concerns/TellsOnSiteWithoutMail.php)). It carries no
link that takes the change back, since whoever is signed in reads it. A new password reset code, what happens around a [helper](security.md#a-helper) and a first email address are told
by such a row whether or not mail reaches the member. An AI that marks every notification as read leaves these rows unread.

On a site that sends no mail, what the administrator's address would have been told (a withdrawal, a request for more member
seats) is a row of the kind `administrator_notice` for each administrator.

A notification belonging to a feature unit an administrator switched off is dropped by its
`shouldSend()`, not here — `via()` runs too early for a queued notification to see the change. That
gate is orthogonal to everything above: template and opt-out channel dropping is unchanged, and the
feed rows already written stay put. See [feature-toggles.md](feature-toggles.md#notifications).

An **AI account** (a member with an owner, see [mcp.md](mcp.md)) receives no outbound channel:
[`SuppressAiAccountNotifications`](../../app/Listeners/Notifications/SuppressAiAccountNotifications.php)
drops `mail` and web push for it, whatever the catalog decided. The `database` row is kept — it is
the account's own record of what happened to it, and what an MCP client reads.

The mails a catalog kind gates, and no others, end with a link to the notification settings
(`{{ notification_settings_url }}`, `MailTemplate::linksNotificationSettings()`): a link in a mail that
cannot be turned off there, a group-join notice included, would send the member to a page without it. It
is part of the default wording, so a body an administrator edited or OpenPNE 3 brought has it only once
the variable is added there. Its URL is Classic's (`member.config` with `category=notification`), which
sends a member on Modern to Modern's page.

## Broadcast fan-out

A new-diary broadcast reaches its whole audience (visibility-scoped: everyone / the author's friends /
nobody), so it does not gate through `via()`. A queued [`BroadcastDiaryPosted`](../../app/Jobs/BroadcastDiaryPosted.php)
job walks the audience ([`DiaryPostedRecipients`](../../app/Features/Diary/Queries/DiaryPostedRecipients.php))
in id-ordered chunks; each chunk resolves every recipient's channels from **one** query over
the `member_notification_settings` fan-out index (absent means the kind's default), never a per-recipient cold read.

Two kinds decide a new diary, as a union: a channel is used if `diaryNewPost` is on for it, **or** the
recipient is a friend and `diaryNewPostOnlyFriends` is on for it. The second half counts only while
the friend unit is on
([feature-toggles.md](feature-toggles.md#what-a-disabled-unit-does-not-change)). This is what
`dependOnNot` in
[`NotificationKindDefinition`](../../app/Notifications/Settings/NotificationKindDefinition.php) stands
for. Each recipient gets at most one feed row and one mail.

**The feed rows are written first, many at a time**, by
[`BroadcastFanout`](../../app/Notifications/BroadcastFanout.php), which every broadcast below goes through. It walks
the audience once for the rows; then nudges the members who have a device, reading their rows again so that one
already read is left alone; then, only where somebody wants a mail, walks the audience a second time, as it is
by then, and notifies each on the `mail` channel alone. Written one by one through the `database` channel, the rows of 2,000 members held a PHP
process for 20 seconds or more, and a shared host has a handful of them: a few posts at the same time and no page opened. Now it is under a
second. What this gives up: a broadcast's row fires neither `NotificationSending` nor `NotificationSent`, and
`shouldSend()` is not asked about it, so whatever keeps a member out has to be in the audience query. That
query is asked once for a thousand members, so a block or a withdrawal within the second it takes to write
their rows comes too late for the row, as one made just after the row was written always did.

`BroadcastDiaryPosted`, [`BroadcastTimelinePosted`](../../app/Jobs/BroadcastTimelinePosted.php) and
[`GroupNewPostFanout`](../../app/Features/Group/GroupNewPostFanout.php) load only the choices that differ from the defaults
([`BroadcastChoices`](../../app/Notifications/Settings/BroadcastChoices.php)).

On the `database` queue the jobs of one chunk are committed together
([`JobTable`](../../app/Queue/JobTable.php)). Committed one by one, each waits for the disk: 20,199
recipients took 16.8 s on MySQL 8.4 with its default settings and take 8.2 s now, and on a slower disk
the broadcast would pass the worker's 60 s limit, after which it is retried from its first recipient
and never reaches its last (measured when the rows were queued as well). A chunk whose connection is lost before its commit is queued once more, since
nothing of it was stored. `sync` sends inside the loop, so there no transaction is open; `deferred` stores the
deliveries by the hundred and sends them afterwards ([runtime.md](runtime.md#queue)).

The members already in a comment thread are told by a broadcast as well
([`BroadcastCommentToCoCommenters`](../../app/Jobs/BroadcastCommentToCoCommenters.php), for diaries, topics, events
and the timeline). Told one by one while the comment was posted, 10,000 of them kept the commenter waiting for
23 s on MySQL. Only the one whose content it is, told of a reply, is notified in the request. Who has commented is
read then too and passed to the job; bans, blocks and access are judged when it runs
([`CoCommenters`](../../app/Notifications/CoCommenters.php)).

New community topic/event postings broadcast the same way ([`GroupNewPostFanout`](../../app/Features/Group/GroupNewPostFanout.php)),
but to the community's confirmed members (minus the author / banned / blocked) and gated by a single
new-post kind — no friends-only variant. Their mail leg also needs the shared (configurable)
`group-posting` template to be enabled, resolved once per broadcast rather than per recipient.

A community comment fans out the same way, but its audience additionally **excludes the author and
every co-commenter** — they get the Reply / Related notification instead. That makes the
per-comment precedence Reply > Related > Group, with one notification per member; the broadcast and
those notifications share the `group_*_commented` feed kind, distinguished by the reason. The
excluded ids are snapshotted when the comment is posted and passed to the async job, not re-derived
when it runs: a comment deleted in between would otherwise drop its author from the exclusion and
notify them twice.

An event whose date or place changed is announced to its participants
([`EventArrangementRecipients`](../../app/Features/GroupEvent/Queries/EventArrangementRecipients.php)),
minus the member who made the change and anyone who can no longer open the event. The start time and the
free text beside the date count as part of it, since OpenPNE 3's form takes the time in that text; the title, body, deadline
and capacity announce nothing, nor does a change to an event that was over and still is.
[`UpdateEvent`](../../app/Features/GroupEvent/Actions/UpdateEvent.php) compares with the row it locked,
and the broadcast and each mail compare again, so one whose change has been put back by then is not
sent (the save that put it back sends its own). Whoever joined after the change is not told. The mail
shows the values before the change beside the ones at delivery; the feed row and the push quote what
changed, as it is now, instead of the event's text. **A block does not narrow this one**: whoever
blocked the organiser still has to know where to go. The sentence therefore names nobody, and a row
written across a block carries no editor, so it has no face either. It shares
[`GroupNewPostFanout`](../../app/Features/Group/GroupNewPostFanout.php) with the board postings, with a
kind and a mail template of its own.

A talk message broadcasts to its room where the site asked for it. The audience
([`GroupTalkBroadcastRecipients`](../../app/Features/GroupTalk/Queries/GroupTalkBroadcastRecipients.php))
is the group's members minus the author / banned / blocked / named or replied to by the message, and minus anyone who
quieted the room. Because the kind's default can be false, the queued
[`BroadcastGroupMessagePosted`](../../app/Jobs/BroadcastGroupMessagePosted.php) reads each chunk's
rows in both polarities (`explicit ?? default`) rather than an opted-out set; with both defaults off
and nobody opted in, nor chose every message for the room, it exits on three indexed probes without
walking the membership, and with someone opted in the audience is narrowed to them. That bound depends on
`Member::setNotificationSetting` deleting a talk row equal to the site-set default rather than storing it,
so the rows are genuine opt-ins and not every member who ever saved the settings form. The
broadcast's feed row is the room's — one per (member, group), read or unread
([group-talk.md](group-talk.md#what-talk-notifies)) — one of the three kinds whose rows are deleted outside
the display filter (the others are below), and the one whose bell badge moves with the rooms badge by design.

A new timeline post broadcasts like a diary — visibility-scoped audience
([`TimelinePostedRecipients`](../../app/Features/Timeline/Queries/TimelinePostedRecipients.php)), the
same two-kind union, a queued [`BroadcastTimelinePosted`](../../app/Jobs/BroadcastTimelinePosted.php)
— with the community broadcast's exclusion shape on top: the members the post `@mentions` are
subtracted, and its mail leg needs the shared (configurable) `timeline-posting` template. Its reply
notifications subtract the same set. Who hears what, and why, is
[timeline.md](timeline.md#notifications).

## Reaction rows

A reaction notifies the content's author with one row per (recipient, content), keyed by
`notifications.aggregate_key` under a unique index. A newer reaction replaces the row with a fresh
unread one (new id), so a feed that still shows the old row opens nothing of the new one. The row
stores only the newest reaction it was written for; the name, avatar and count are read from the
content's current reactions when the feed renders
([`ReactionRowActors`](../../app/Features/Notifications/ReactionRowActors.php)), which is why
withdrawing a reaction touches no row, as in OpenPNE 3's like plugin. A recipient who can no longer
see the content gets only the stored reactor's name.

[`ReactionNotificationChannel`](../../app/Features/Reactions/Notifications/ReactionNotificationChannel.php)
writes it in one transaction whose first statement locks the recipient's `members` row, so deliveries
to one recipient run one at a time and a late one for an older reaction does nothing. The current row
is read without a lock: whether it was read decides nothing, and a locking read that finds no row holds
the gap that other recipients' rows go into, so deliveries to several members at once would deadlock.
Every condition (units, opt-in, login rejection, the reaction still held, not the author's own, block,
access, a quieted talk room) is checked before queueing and decided again inside that transaction, so a
reaction withdrawn before it runs sends nothing. Of a talk message its author is told only while a
member of the group, even where the room is open to others to read. Read-all can deadlock with the replacement's insert; whichever side InnoDB rolls back
retries. The channel is not `database`, so a reaction is never pushed ([Web push](#web-push)) and
has no mail.

## Event participation rows

Someone who joins an event or cancels without a comment
([group-boards.md](group-boards.md#taking-part-in-an-event)) is told to the event's author; an RSVP
that comes with a comment is told by the comment's own notice, and by nothing else. A cancellation is
told as a joining is: OpenPNE 3's required comment told of both, and an organizer who has booked a
place needs the one as much as the other.

[`EventParticipationRow`](../../app/Features/GroupEvent/Notifications/EventParticipationRow.php)
keeps one row per (author, event), so a run of joins does not fill the feed. The row holds who joined
and who canceled since the author last read it
([`EventParticipationNews`](../../app/Features/GroupEvent/Notifications/EventParticipationNews.php)):
a member new to it replaces it with a fresh unread one, a member who takes their change back drops out
of it, and a row left with nobody goes. Once read, the next change starts it anew.

The row is written with the change of the roster, in the same transaction and under the event's row
lock, not by a queued channel: a queued notice can only compare itself with the roster of its delivery,
so a joining canceled before the worker came was told as a cancellation nobody had heard the start of.
For the same reason a change told in another way (the RSVP with a comment) or not at all (an
administrator's removal) still takes the member out of the row.

Only the change that starts a row is pushed to a device, and not if the member has left the row by the
time it is sent. The mail is sent one per change, so its default is off, and the members who want it
turn it on. It is sent even when the change has been taken back since, because the cancellation is
mailed too.

## Delivery-time re-checks

A queued notification decides its channels when it is *enqueued* and delivers them later. For most
kinds that gap is harmless: the recipient already holds the thing being announced. It is not harmless
where the mail carries content the recipient's access to can lapse — a ban, a new block, a revoked
friendship on a Friends thread, a member who has left the group, a message the recipient has purged —
so every timeline notification, every topic, event and board-comment notice, the event date-or-place
notice, the event participation notice, the notice of a place from a waiting list, both group talk notifications (the mention or reply, and the per-message
broadcast, which additionally re-checks whether the room was quieted and whether the message has since been read), the direct
message, the new-diary broadcast and the diary comment (the author may since have narrowed the diary)
re-run their eligibility in `shouldSend()`, the one hook `NotificationSender` consults
immediately before each channel send
([`TimelineNotificationEligibility`](../../app/Features/Timeline/TimelineNotificationEligibility.php),
[`GroupTalkNotificationEligibility`](../../app/Features/GroupTalk/GroupTalkNotificationEligibility.php),
[`GroupBoardNotificationEligibility`](../../app/Features/Group/GroupBoardNotificationEligibility.php),
[`DiaryNotificationEligibility`](../../app/Features/Diary/DiaryNotificationEligibility.php),
and [`DirectMessageReceivedNotification`](../../app/Notifications/DirectMessage/DirectMessageReceivedNotification.php)'s
own, which re-reads the recipient's opt-out for that channel too). `via()` cannot serve this: it runs
at enqueue time, and `SendQueuedNotifications` replays the channels decided back then. The push is a
second job and asks again for itself ([below](#web-push)).

Two of those re-checks are **`database`-only**, and are the delivery-time half of the rule that a read
target spends its rows: a direct message whose receipt is already read, and a talk mention the
recipient's cursor has passed, write no feed row — the row would otherwise arrive already spent. Mail
still goes in both cases (a talk reply is the exception: once read it is dropped whole), so the branch is on the channel rather than folded into the shared gate.

The three request notices (friend request, join request, admin-transfer request) also send only while
their request is still pending when the queued job runs — and a join notice only to a member the
recipient query would still pick. A request withdrawn, answered or replaced in the meantime sends
nothing unless the same pair has a request pending again by then (requests carry no id); a row or
mail already sent stays, and withdrawing touches no row. A request's optional note stays on the
pending request and is read only where the request is answered, never copied into a notice's data,
mail or push, so it goes with the request.

## Web push

A layer-3 row only reaches a member who is looking. Web push delivers the same event a second time,
to a device, so a closed tab is still reachable.

It is **not a channel of its own**. The dispatch is a listener on the framework's `NotificationSent`
event filtered to `channel === 'database'`
([`SendWebPushNudge`](../../app/Listeners/Notifications/SendWebPushNudge.php)): a feed row having been
written is the eligibility, which means every catalog opt-in, fan-out rule and feature gate above has
already decided, and a notification added later is pushed without being told about push — unless it
writes its row in a way of its own: reaction rows are never pushed, and event participation rows and
[broadcasts](#broadcast-fan-out) call the listener's `push()` themselves. A row written in a transaction is pushed once that
commits.
[`NotificationChannel`](../../app/Notifications/Settings/NotificationChannel.php) stays closed at
web + mail, and the **web** opt-in gates both the row and the push. The nudge sends on
`WebPushChannel`, so it cannot re-enter the filter. The listener's guards are ordered
config → subscription probe → member toggle, since most members have no device; a broadcast asks the first two for a
whole chunk at once.

The nudge is a job of its own and may wait behind others, so its `shouldSend()` asks again what may have
changed since the row: the keys, the member's pause, a ban, and a block between the member and whoever the
row is about. Four kinds pass over the block, because their rows are written across one as well: the
changed date or place, the request to take over a group, the appointment as a sub-administrator and being put in charge of a to-do. What
the member can no longer open leaves the body out instead.

The payload ([`WebPushNudge`](../../app/Notifications/Push/WebPushNudge.php)) carries as its title
the same sentence the feed row renders (`NotificationKindLabel`), as its body a preview of what the
row is about ([`NotificationPreview`](../../app/Features/Notifications/NotificationPreview.php),
the excerpt the feed shows, [What a row quotes](#what-a-row-quotes)), a fixed tag so a new nudge collapses the previous one on the device, and the unread count
read at send time for the app badge. The site's name is not in the title: the device prints its own
attribution line — the manifest name on an installed web app, the origin in a plain browser. It is
built from scalars, not models: an actor who withdraws between the row and the send degrades to the
withdrawn-member label instead of failing to restore. Whether
the body shows on a locked screen is the device's preview setting (iOS "Show Previews", Android's
lock-screen notification content); there is no member switch beside it, and no kind withholds
content it has. Subscribing a device was consent to a payload that named the event; it now quotes the
event, and the shared-browser window that reconciliation leaves open (below) carries that quote until the next authenticated navigation closes it. That is accepted as is: the window is the
same one, only its content grew.

A tap is answered by the worker ([`public/sw.js`](../../public/sw.js)) with messages to the open
windows, which route themselves; only when none answers is the front window shown and, on all but
WebKit, `navigate()`d there. A window is opened only at the scope root, because on an iOS home-screen web
app `openWindow()` with a deeper URL opens an embedded browser sheet over a blank app window
(reported since iOS 16.4).

Three switches, at three scopes:

- **The site**: a VAPID keypair (`OPENPNE_VAPID_*`, `config/webpush.php`). Absent, the feature does
  not exist — no shared prop, the subscribe endpoints 404, nothing is sent
  ([`WebPushConfig`](../../app/Notifications/Push/WebPushConfig.php) is the single predicate all three
  read). There is no administrator setting beside it: the keys *are* the switch. `openpne:setup`
  writes a pair into a new `.env` and leaves one that exists alone; a host whose OpenSSL cannot make
  them is set up without.
- **The member**: `PreferenceKey::PushDelivery`, one global pause switch.
- **The device**: a row in `push_subscriptions`, written by `POST /push/subscriptions`. The endpoint
  is the subscription's identity and is unique globally, so re-registering it under another member
  moves the row. The store is capped per member (`RegisterPushDevice::MAX_DEVICES`), oldest
  pruned. An endpoint the push service reports as 404/410 is deleted by the package's report
  handler, so expiry needs no wiring. Any other failed send is not retried;
  [`LogWebPushFailure`](../../app/Listeners/Notifications/LogWebPushFailure.php) logs it with the
  endpoint's host — never the endpoint, which is the device's capability, nor a response body.

A device is offered push in three places. The settings page always has the button. The notifications page has a
panel over the feed until it is dismissed. The installed app asks in a dialog
([`push-ask.tsx`](../../resources/js/components/push-ask.tsx)) on the first page after sign-in that is not a form or a
conversation, once per device; an ordinary tab does not, since many who open one never want its notifications.
The browser's own permission dialog comes only after a press on ours. Once refused there it can be undone only in the
device's settings, and WebKit shows it only in answer to a press, so `subscribeThisDevice` has to be called inside the click.
The dialog stands until the device is subscribed, so a failure is said in it.
Whoever answers "Not now" still has the panel, and so does a device whose subscribing failed after the permission was given. Nobody who paused push is offered it.

The subscribe UI is Modern-only (so under `surface_mode=classic_only` no one subscribes), but
**ownership reconciliation runs on every authenticated surface**: the Modern shell (`UnreadSync`,
[`push.ts`](../../resources/js/lib/push.ts)) and the Classic header
([`push-reconcile.js`](../../public/js/push-reconcile.js)) both re-POST the browser's existing
subscription to reclaim the row for whoever is signed in now (this also heals a cap-pruned row), so
a shared browser cannot keep delivering the previous member's pushes whichever surface the next
member signs in on, once a re-POST succeeds. They re-POST only on an ownership transition: a
per-browser marker skips a binding already confirmed for the same member and sign-in, since a POST on every load
would trip the store route's `throttle:30,1`. A re-POST that fails sheds a subscription the marker
shows is another member's on any non-2xx but 409 (another member signed in since the page was drawn; theirs rebinds it) or a dropped request; our own or an ownership-unknown one is shed only on a
definitive refusal, so a 408/425/429/5xx or a dropped request keeps it until the next navigation
retries (not a timer), which extends the window the payload paragraph accepts.

The row names the sign-in it was registered from (`login_key`), and goes when that sign-in is ended
from the device list or by a revocation ([sessions.md](sessions.md#revocation)); a logout on the
device itself leaves it. The marker names the sign-in too, so a browser that signs in again
registers again under the new one. A row no sign-in is known for, from before the column, goes with
the next revocation, or when a sign-in that has no row of its own is ended from the list, since it may
be that device's; a browser still signed in registers again on its next page, and gets no push until then.
[`RegisterPushDevice`](../../app/Features/Notifications/Actions/RegisterPushDevice.php) asks under the
member lock whether the sign-in still stands, so a request that crosses the sign-out adds nothing.

The same reconcile replaces a subscription made with a public key other than the site's current one,
which a push service no longer accepts sends for: it unsubscribes, subscribes under the current key
and POSTs the new endpoint. The old row goes when its endpoint next answers 404/410. Where the
browser refuses the new subscription, the device is left unsubscribed, so the settings page offers to
turn it on rather than claiming it receives. A page redrawn from the tab's history carries an earlier
key, so only the newest key the tab has met counts.

That endpoint is a URL the site later POSTs to, on a client that neither resolves the destination nor
pins the connection — see [outbound-http.md](outbound-http.md#the-push-endpoint-seam) for what holds
its shape.
