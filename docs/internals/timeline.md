# Timeline

The short-post feed ported from OpenPNE 3's `opTimelinePlugin`: a 140-code-point plain body, at most
one image, and a **flat** thread — a reply is a row in the same table with `in_reply_to_id` set, a
reply always attaches to the thread root (a permalink to a reply re-centers there), and it inherits
its parent's `visibility` so a thread is gated as one audience. The feeds
([`app/Features/Timeline/Queries`](../../app/Features/Timeline/Queries)) list top-level rows only.

## Who may read one

A post is for all members, the author's friends or the author alone. Unlike OpenPNE 3 with
`op_activity_is_open`, no post is open to the web: every timeline page asks for a login. A row that
OpenPNE 3 or an earlier release stored as `Visibility::Open` keeps that value and reads as one for all
members ([`TimelinePost::audience()`](../../app/Models/TimelinePost.php)); a guest gets neither the
post nor its picture.

## A mention is a range, not text

A member chosen in the compose form's mention picker becomes a `timeline_post_mentions` row: the
half-open range `[offset, offset + length)` over the body, plus the member's id. The body itself is
stored exactly as it was typed — the handle in it is text, and nothing in it identifies anyone.

Offsets are counted in **Unicode code points**, the unit PHP's `mb_substr` and JavaScript's
`Array.from` agree on. UTF-16 code units would be the natural JavaScript count and the wrong one:
a range would sit one position further along for each astral emoji before it. The two renderers are
pinned against each other case by case
([`EntityTextTest`](../../tests/Unit/Support/EntityTextTest.php) /
[`entity-split.test.ts`](../../resources/js/lib/entity-split.test.ts)).

Linking by id rather than by the name in the body is what makes a rename harmless: the display text
stays as it was written, and the link still reaches the person who was meant.

### Composing one

Modern's picker is [`MentionTextarea`](../../resources/js/components/compose/mention-textarea.tsx)
over the pure draft in [`mention-draft.ts`](../../resources/js/lib/mention-draft.ts). The draft
positions a mention by UTF-16 offset — the unit the DOM reports a caret in — and converts to code
points once, at submit, over the value being sent. Edits carry a mention along, and an edit that
reaches into a handle drops it: only text the member picked stays a mention, which is the same
judgment the server makes again on arrival.

### Two layers of failure

The payload is only ever produced by the picker, so the two kinds of wrong input are answered
differently ([`MentionRules`](../../app/Http/Requests/Concerns/MentionRules.php) /
[`ResolveMentions`](../../app/Features/Timeline/Actions/ResolveMentions.php)):

| what happened | answer |
|---|---|
| structurally impossible payload — missing key, negative offset, more rows than the cap | **422**, the whole post is rejected |
| a row that stopped describing reality — the member was renamed, blocked, banned, deleted | **that row is dropped**, the post is stored |

The second is the one worth stating: a member wrote a message, not a mention list, and losing the
message over a decoration nobody re-checked would be the wrong trade. Resolution re-reads the body
and accepts a range only if it still reads as `@` + the member's current name, which is also where
mentionability is enforced — a member who may not be mentioned has no name to match against.

### Why a stored range keeps describing its body

Two properties, and everything downstream leans on them:

- **A body and its ranges are written together.** An [edit](#editing) replaces the body, the mentions
  and the tags in one transaction, so a stored range always describes the stored body. Nothing has to
  re-anchor or re-validate at render time.
- **Deleting a member cascades their mention rows away.** The range is then simply not passed to the
  renderer, and it renders as the plain text it always was. No renderer needs a case for a dangling
  mention, and there is nothing to clean up.

## Rendering

[`EntityText`](../../app/Support/EntityText.php) walks the ranges with a cursor and alternates: text
between entities goes through [`BodyText`](../../app/Support/BodyText.php) (escape, autolink,
`nl2br`), and an entity's range becomes an anchor around its escaped text. Its architecture is
`Op3Text`'s — cut the entities out first, send only what is between them through the shared plain
renderer, so no escaping or autolink rule is restated ([body-text.md](body-text.md)). **An entity's
own text is never autolinked**: a member named `https://example.com` would otherwise nest an anchor
inside the mention's own. With no entities the output is `BodyText`'s exactly, pinned by test.

Classic renders it through `<x-timeline-body>`; Modern receives the ranges as
`mentions: [{memberId, offset, length}]` and splits them client-side
([`entity-split.ts`](../../resources/js/lib/entity-split.ts) +
[`entity-text.tsx`](../../resources/js/components/entity-text.tsx)), handing each text segment to the
existing `UserText` so the URL and line-break behavior has one implementation per surface. The
timeline deliberately introduces **no `bodyHtml`** and no `dangerouslySetInnerHTML` of its own.

The ranges are eager-loaded by every feed query and by the thread load, because the Classic row
partial is shared by the feeds, the profile and three gadgets — a read per row would multiply across
all of them.

Mentions link wherever the full body renders. The Modern dashboard's activity digest is not such a
place: its rows are one link each to the thread and render the body as a plain clamped preview —
URLs are not linkified there either, and an inline anchor inside a row-wide link would be nested
interactive content. The mention reads as text in the preview and links in the thread the row opens.

## OpenPNE 3 mentions are not migrated

The upgrade carries a hand-written timeline body over verbatim (a template line is re-rendered, see
[below](#openpne-3-activity-rows)) and writes no mention rows. The feature was
removed from OpenPNE 3 itself: the structured storage lost its callers in 2012, the
screen-name settings UI and the mentions gadget went in 2013, and what remains renders `@text` as
plain text — the list templates never linkify it, and the one index that would have fed a mentions
view is no longer written. So a verbatim body *is* the faithful port; recognising `@name` in old
bodies would invent links OpenPNE 3 never drew, against display names that were never unique.

Mentions are therefore prospective only, and by design: a mention exists because someone picked a
member, never because a body was scanned for text that looks like one.

## Notifications

Five catalog kinds, under their OpenPNE 3 names here, all decided from the two posting events
([`TimelinePostPosted`](../../app/Features/Timeline/Events/TimelinePostPosted.php) /
[`TimelineReplyPosted`](../../app/Features/Timeline/Events/TimelineReplyPosted.php)):

| what happened | who hears | kind |
|---|---|---|
| a top-level post | everyone who can see it | `timelineNewPost`, or `timelineNewPostOnlyFriends` for the author's friends |
| a reply | the thread root's author | `timelineReplyPost` |
| a reply | the root's other repliers | `timelineRelatedPost` |
| either, naming a member | that member | `timeline_mention` (new, so it has no OpenPNE 3 name) |

The new-post audience follows the post's visibility, exactly as OpenPNE 3's `notifyNewActivity` did:
Open/Members → every active member, Friends → the author's friends, Private → nobody. The two
new-post kinds compose as a union, the same `dependOnNot` shape as the diary broadcast
([notifications.md](notifications.md#broadcast-fan-out)) — OpenPNE 3 wrote it as an `elseif`, which
is the same set. A reply never broadcasts; it only notifies the root's author and its other
repliers, deduplicated so the root's author gets Reply and not also Related.

**Precedence is Mention > Reply > Related > NewPost, with one notification per member.** Its only
input is the mention snapshot the events carry, taken inside the writing transaction: the mention
notification sends to that set, and the two other paths subtract that same set rather than
re-deriving one — including the broadcast, which runs later in a queued job, where a re-derived set
could no longer be the one that was actually notified.

Every recipient is judged by one predicate
([`TimelineNotificationEligibility`](../../app/Features/Timeline/TimelineNotificationEligibility.php)):
not the author, not banned, able to view the **thread root**, and no block in either direction with
the author. It is evaluated twice — when the listener or fan-out enqueues, and again in each
notification's `shouldSend()` immediately before a channel delivers — because these notifications
queue, and a mail carries the post body to whoever is eligible at *delivery* time, not at post time.

## Posting switch

`SnsSettingKey::TimelinePostingEnabled` (OpenPNE 3 `is_allow_post_activity`, on by default) is the
site-wide "may members write" switch. Off, [`EnsureTimelinePostingEnabled`](../../app/Http/Middleware/EnsureTimelinePostingEnabled.php)
answers the compose page, the post route, the reply route and the mention picker with 404. In
OpenPNE 3 the core activity screens and the core API's activity POST read the switch, the POST for
replies as well, so replies are gated with posts; opTimelinePlugin's feature-phone screens read it
too, but its PC and smartphone screens and its API, which takes the core one's place while the
plugin is enabled, never did. The upgrade therefore leaves the switch out where the source's
`plugin` table shows the plugin enabled (`SnsSettingUpgrade::unreadUnderPlugin()`). The middleware
sits after the auth gate and before the throttle in the middleware priority list, so a refused POST
consumes no limiter. Every compose and reply affordance on both surfaces reads
[`TimelinePosting`](../../app/Features/Timeline/TimelinePosting.php) and disappears; what is
already posted stays readable, and deleting is untouched. This is a policy on top of the timeline
unit, not the unit's own toggle ([feature-toggles](feature-toggles.md)).

## Who may delete

The author, the owner of the AI account that wrote it and an administrator, the last two only where they can read the thread, a reply being
judged at its root (`TimelineAccess::canDelete`). The role widens no audience: a friends-only or private post, or one
whose author blocks the administrator, answers 404 to them as to any member. It asks for no
[panel entry](administrators.md#the-panels-entry), since what it reaches is what the member pages
already show, and the author is not told. What those do not show an administrator is read and deleted on the panel's
posts screen, behind its entry, where only the body of a private post is kept back ([administrators](administrators.md#the-admin-panel)). The confirmation names the author when it is not the viewer.
A list asks `TimelineAccess::offersDelete`, the same rule without the audience, which a row already
drawn has passed.

## Editing

The author may change the words of a post or a reply at any time
([`UpdateTimelinePost`](../../app/Features/Timeline/Actions/UpdateTimelinePost.php)). The image, the
visibility and the thread stay as they are.

- **Who:** the author alone, while the [posting switch](#posting-switch) is on and they can still read
  the thread (`TimelineAccess::canEdit`). An administrator may delete a post, not reword it. A refusal is a 404, decided before validation.
- **The mark:** `edited_at` is set when the words differ from what was stored, and both surfaces then say
  "Edited". The earlier words are not kept. An imported body may hold CRLF or outer spaces that no form
  sends back, so losing those alone is not an edit
  ([`EditedBody`](../../app/Support/EditedBody.php), which group talk shares).
- **A reply sent as a sticker** follows the rule of a talk message
  ([stickers.md](stickers.md#sending-never-fails-for-the-look)): it stays one while the new words fit, and a
  picture is not edited.
- **Nobody is notified**, a member the edit newly mentions included: an edit that could notify would let
  one post call people again and again. A notification still queued for a mention the edit took out is
  not delivered.
- **Mentions:** one that was stored stays while the picker still sends it and its text is unchanged, even
  if the member has since been renamed: it was checked when it was written. A new one meets
  [the usual rules](#two-layers-of-failure)
  ([`ResolveEditedMentions`](../../app/Features/Timeline/Actions/ResolveEditedMentions.php)). Tags are
  parsed again and the link card is detached and fetched again.
- **Locks:** the mentioned members first, then the thread, the order [reactions](#reactions) explain.

Modern edits in a dialog over the row, and `timeline.edit` leads there to the thread; Classic edits on that
page. A screen already open keeps the old words until it is loaded again, and an edit made from it starts from
those and replaces a newer one.

## Automatic posts

OpenPNE 3's `update_activity` switches posted a line to the timeline whenever a diary, topic or
event was created. Two settings carry that over — `SnsSettingKey::DiaryAutoTimelinePost`
(`op_diary_plugin_update_activity`) and `SnsSettingKey::GroupAutoTimelinePost`
(`op_community_topic_plugin_update_activity`), both off by default as OpenPNE 3 shipped them and
copied by the upgrade. [`AnnounceOnTimeline`](../../app/Listeners/Timeline/AnnounceOnTimeline.php)
listens to `DiaryPosted` / `TopicPosted` / `EventPosted` and writes one post through
[`CreateTimelinePost`](../../app/Features/Timeline/Actions/CreateTimelinePost.php) as the author,
with `TimelinePostOrigin::Auto`. It is independent of the posting switch above: the site is the
writer, not a member, as OpenPNE 3's hooks were.

The body is [`Announcement`](../../app/Features/Timeline/Announcement.php): a line such as
`[日記] title` (a diary without one is announced as untitled,
[diary.md](diary.md#a-title-is-optional)) and, on the next line, the record's URL, fitted into the 140 code points a post
holds — the line gives way, the URL never does, and a URL that does not fit alone means no post
(logged as a warning). The URL is an internal link, so the post carries the record's link card and
opens in place; a URL inside the title takes the card instead, because a card follows the body's
first URL. The line is rendered in the site's own language (`SiteLocale`, the `APP_LOCALE` the app
starts from — `app.locale` itself is whatever `SetLocale` resolved for the current request), never
the author's, because it is stored once and read by everyone; the template is translated, terms
included, before the title goes in, so `%Diary%` in a title stays text. OpenPNE 3 emoji codes in a
title render through the upgrade's `EmojiMap`, the one table for them, which is why runtime code
reaches into `App\Upgrade` here. Hashtags in the line are parsed like any other body.

Audience: a diary's line copies the diary's visibility, except that Open falls to Members. A topic or
event in a group anyone may read is announced to Members; a members-only group gets no line at
all, where OpenPNE 3 wrote one only its author could read. `NotifyTimelinePosted` skips an
announcement: a diary's own notification already reaches the same audience, and a topic's or
event's reaches its group, so the line would add a site-wide notification nobody asked for.
Deleting the record does not remove its line, as in OpenPNE 3 — the post carries no reference back.

## Reactions

A post or a reply takes the emoji reactions of [reactions.md](reactions.md), on its own three routes
(`timeline.reactions.*`, [`TimelineReactionController`](../../app/Features/Timeline/TimelineReactionController.php)).
Two things are the timeline's own:

- **Reacting takes the thread's clearance and nothing else.** A reply is judged at its root
  (`TimelineAccess::canViewThread`), as replying is. The posting switch is not consulted: it stops
  authoring, and a site with it off still receives the [automatic lines](#automatic-posts) a
  reaction is the one answer to.
- **The lock is the thread root.** A thread is deleted from its root, and the replies go by FK
  cascade while their reactions go by nothing — so a reaction onto a reply that took only the reply's
  lock could commit after the root's sweep and outlive the reply. Every reaction write, the post's
  delete and the withdrawal sweep therefore take
  [`TimelineThreadLock`](../../app/Features/Timeline/TimelineThreadLock.php): the root row
  exclusively, then the reply re-read under it. A withdrawing member's posts and replies go with
  the member row's cascade, so every row they wrote is re-enumerated under the member row's lock
  and swept inside that same transaction, root first: a root takes its replies with it, a reply
  under someone else's root is swept alone. A post committed from another device after the earlier
  drain is caught there. The member's own roots are held exclusively, in root order, as
  the cascade will take them; another member's root is held **shared** — enough to exclude a
  reaction writer, and compatible with the shared lock another member's in-flight reply holds on
  it through its foreign key. The thread is re-read under that hold with a locking read: a
  consistent read would show the transaction's snapshot, taken before the thread was held, and miss
  a reply committed since. While it runs, a reaction onto any thread the member wrote in waits for
  the commit; reads do not, and a reply waits only where it would be the first under the root just
  after a swept one — the locking read's next-key lock covers that gap, as InnoDB's do. A reply
  that mentions someone takes those members' share locks **before** it holds its root: the
  withdrawal holds the member row first and only then its roots, so a reply that held the root
  first and then waited on the member row would complete a cycle, and InnoDB fails one side — the
  withdrawal retries, the reply had no retry. A root swept
  while the reply waited is caught by the hold, as a not-found. The author's own member row is
  still taken after the root, by the insert's foreign key: a member replying to their own root on
  one device while withdrawing on another can lose that reply the same way, which is accepted.

## A window of the replies

A thread grows without limit, so its page never draws all of it.
[`ReplyWindow`](../../app/Features/Timeline/ReplyWindow.php) is what one answer draws: 40 replies, oldest first, and the
place of the window before and after it.

| address | what it opens |
|---|---|
| `/timeline/{root}` | the newest replies |
| `/timeline/{root}?reply=ID` | that reply with ten before it; near the end of the thread, the newest window |
| `/timeline/{root}?replies=before-ID`, `after-ID` | the window beside a place |
| `/timeline/{reply}` | a redirect to the reply in its thread, `#timeline-ID` included |

Whatever sends a reader to one reply takes the address from `ReplyWindow::address()`. An ID is a place and not a live
reply, so an address outlives the reply it names. A login on the way keeps the address and drops the fragment; both looks
then go to the reply by the parameter.

Modern reads on both ways in place (`LoadBothWays`). Classic's links go to the
window's own page and its script inserts the rows instead. Posting a reply shows the newest window; deleting one takes the
row off the page.

Back and a reload draw one window again, not all that was read in, and the browser's scroll offset belongs to the longer
page. So once more has been read in, the address names the reply being read, written after each scroll (`useReadingPlace` on
Modern), and where it stood in the view is kept beside it: in `sessionStorage` on Modern, in the history entry on Classic.
It is used once. Back at the top the address loses the reply again. A Classic form that returns to its page (a poll's vote)
needs that address too.

A notification about a reply is spent by the window that draws the reply, the Classic script's fragment included, and not by
the thread's page at large: a mention further up would otherwise be marked read unseen.

Measured with 10,000 replies: 0.3 s in the browser and 40 rows, where the whole thread took 9.5 s and 41 MB of HTML.

## Classic inline replies

A Classic feed row carries the **last ten replies by id** and a box to add one, as OpenPNE 3's
`timelineTemplate` did. Ten is [`RecentReplies::LIMIT`](../../app/Features/Timeline/Queries/RecentReplies.php),
which also decides whether the row offers to fetch the rest — one number, or a row draws a control
over a list that is already complete. The tail is one query for the page (`limit()` on an
eager-loaded `HasMany` compiles to a window-function partition), attached by the Classic responders
and the three gadget components: Modern's feed carries a reply count, not the replies. A reply row's
avatar is the 48px thumbnail drawn at 36, as OpenPNE 3 did — 36 is not an [allowed size](images.md).

Three contracts, because they fail differently:

| what | how | why |
|---|---|---|
| the replies before or after a place | `GET timeline.replies?replies=before-ID` or `after-ID`, HTML fragment, `private, no-store`, the windows beside it in `Link: <…>; rel="prev"` and `rel="next"` | the rows the page would have drawn, so the script inserts server markup rather than assembling any |
| posting a reply | `POST timeline.reply.store`, `wantsJson()` → `201 {html}` | 422 / 419 / 429 then arrive as Laravel's own JSON, and the answer is the row to insert |
| the next page of rows | `GET timeline.{index,friend,member,tag}.rows?before=`, HTML fragment, `private, no-store`, next page in `Link: <…>; rel="next"`; a `?page=` from the OFFSET days is 400 | the もっと読む button appends what the pager's next page would have drawn; the script follows a `Link` only on its own origin |

Without the script the Classic pager stands in for もっと読む, and it comes back when a fetch fails.

Classic posts from the home gadget's box (its standalone page without the script); a site whose
home draws no timeline gadget links to no Classic way to post, as OpenPNE 3 linked none — the standalone page stays routable.

Deleting a row happens in place, and its control is a working link without the script: the row
carries OpenPNE 3's confirm block in a `<dialog>`; confirmed, it posts as JSON (`POST timeline.delete`, `wantsJson()` → `{ok: true}`) and every element drawn with that
`data-timeline-id` leaves the page — two home gadgets can both hold it. The thread root on its own
page posts as the page, since the page is what goes.

Every script is resident from `timeline/_scripts.blade.php` on the screens and the gadget wrappers;
a fragment never carries one, and what a fragment inserts announces itself with the
`classic-timeline:inserted` event the resident handlers listen for.

The layer is an enhancement over markup that already works: every control ships as a real link and
the form as a real POST, so a browser that never runs
[`classic-timeline-replies.js`](../../public/js/classic-timeline-replies.js) reaches the thread page
by ordinary navigation. Two things it deliberately does not do:

- **No @mention picker in the row's box** — a plain body input, as OpenPNE 3 had it. The picker is
  on the thread page's form.
- **A row's last ten replies do not mark their notifications read.** They come with a feed nobody opened
  for them; the thread page spends those, and so does asking for the earlier ones.

## The friend feed

`/timeline/friend` lists the viewer's own posts and their friends', the audience of OpenPNE 3's friend
activity list and friend timeline gadget. It is a lens the `friend` unit owns and goes with it. Modern
offers it as a tab beside All, and with the unit off the feed has no tabs. Classic draws no switch,
OpenPNE 3 having had none: the page is what the home's friend activity box leads to under More, and
where OpenPNE 3's `friend/showActivity` lands.

### It is read by author

The page and the Classic home's friend gadgets show the newest posts of the viewer and their friends
([`FriendFeed`](../../app/Features/Timeline/Queries/FriendFeed.php)). Read along the site's time axis,
a member whose friends are quiet, or posted only long ago, walks every post on the site: 0.6 to 1.5 s
at 1M posts, on every home view. So the posts are named first. The friends whose newest post is
among the N newest are the only ones who can hold one of the N (one index read a friend), and each of
those gives its own N newest. The cost follows the number of friends and not the size of the site:
under 6 ms for 50 friends, 10 to 35 ms for 3,000 depending on the engine. A member with many friends is
first looked for among the site's newest posts, which nearly always fill the page
([ordering.md](ordering.md#a-window-of-the-axis)).

A page further back asks the same of the posts before its cursor. MySQL does not start that read at the
cursor but walks each friend's posts down to it, so a page far back takes 0.7 s for 3,000 friends with
some 70 posts each, and 15 ms for 50; the window above spares it unless those friends hardly posted. Modern's count of new posts names its authors without the cursor,
for the same reason: asked with it, every friend with nothing new would be walked to the end.

The statement that returns the bodies asks the whole audience again, friendship and block included, so
what changed since the ids were read drops out rather than showing. The poll below still reads the time
axis, over a window of minutes.

## New posts while the page is open

The head of each timeline feed page (all, friends, profile, tag) and of the Classic timeline gadgets
(`TimelineBox`) is polled for what was posted above it, every 60 seconds and only while the tab is
in view, plus once on coming back to it; a cursor page is not polled.
The page hands out the URL to poll: its rows route with `after=` the cursor of its first row,
or `StreamCursor::origin()` when it rendered empty. Both surfaces ask the same route, which reads
the feed's own query, so the poll's audience is the page's.

The Classic friend gadget and page are the exception. The friends' posts are spread across the site and
`FriendFeed` reads every post after its cursor to find them, so `timeline.friend.rows` starts a poll from `FriendFeed::pollFloor()`, a minute behind the clock, or from the
later of that and the oldest row it was first drawn with when it rendered as many as its count
allows: a full list gains only posts newer than that row, so neither the posts the count left out
nor a late commit below that row arrive, which matches a reload while that row stays in the feed
(once it is deleted, unfriended or hidden, a reload moves older posts up and the poll does not). A
post carries the time it was created, which comes before its mentions, image and commit; the minute
is the window within which a late commit still reaches the gadget, and one later than that shows on
a reload. An answer that is not full names the start of its own window, or its cursor if that is
later, as the next cursor, so each poll reads from a minute before the previous one and the client
drops the rows it already shows. A full answer goes on from its newest row and names in `floor=`
where its first page's window began, which the first answer that is not full reads again from. A
poll that comes back from a hidden tab reads from where it stopped. Since each poll reads about two
minutes, a friend feed of half a page a minute or more fills its answers, and once a burst of full
answers is caught up the next poll reads the whole burst again, so such a feed's new posts arrive
minutes late, later with each burst, and one of more than a page a minute advances a page per poll.

- Classic asks for HTML (`classic-timeline-more.js`) and puts the answer at the list's top, as
  OpenPNE 3's `timelineDifferenceLoad` did; the Link header names the next poll. A burst larger than
  a page arrives a page at a time, the posts nearest the head first, so a burst leaves no gap; a
  list polled from the origin gets the newest page, as a reload would. A
  post whose transaction commits after a newer one was already polled sorts below the cursor and
  is not inserted; the next page load shows it. The friend gadget still reads such a post if it
  sorts above where its polls start, and it goes to the list's top.
- Modern asks for JSON, a count capped at `TimelineController::NEWER_COUNT_CAP`, and offers it as a
  line that reloads the feed from its new head with `posts` in `reset`
  ([ordering](ordering.md#keyset-and-offset)); the reload also names `streamGeneration` and
  `pollUrl`, since `reset` alone narrows it to `posts`.

An `after` that `StreamCursor::tryParse` rejects, an empty one included, is a 400, not the head: a
poll that got the head back would insert the page twice. A date that parses but overflows (Feb 31)
is read as the instant it rolls over to, which is still a point in the stream. The Classic group
talk page polls the same way through `group.talk.rows` ([group talk](group-talk.md#the-classic-screen)),
whose `after` is refused when `GroupTalkCursor::tryParse` rejects it; that parser takes any date
Carbon reads, relative ones included, as the instant it names.

## OpenPNE 3 activity rows

The upgrade lands `activity_data` here by thread root: an unscoped thread becomes posts and
replies (ids verbatim, a reply attached to the root with the root's visibility), a community
thread becomes that group's talk, and the rest is counted and left behind
([upgrade](upgrade.md#activity-threads)). A template line — the row OpenPNE 3's diary and
community-topic plugins wrote on creation — is rewritten after the copy into the same body
`Announcement` writes today, in the site's base locale with the record's link, so an old line and a
new one read alike; a row whose template, parameters or `uri` cannot be read keeps its stored body.
`openpne:timeline-backfill-hashtags` runs afterwards over the timeline rows only.

## The community timeline was replaced by group talk

OpenPNE's Laravel version first kept a community's posts in this table, apart from the site-wide ones by an exclusion
in every feed. They are talk messages now ([group-talk.md](group-talk.md)), so **the table holds one
audience again** and no feed carries an exclusion.

What survives is the URL lineage, because members and OpenPNE 3 mail hold these links:
`/community/{id}/timeline` (the OpenPNE 3 `community_timeline` route), its global-fallback spelling
`/timeline/community/id/{id}`, and this version's own former `/groups/{id}/timeline` all **redirect to
`group.talk.show`**, query preserved, path id winning over a stray `?group=`. They are gated on
`groupTalk`, not on `timeline`: the destination is a talk screen, so a site running talk with the
timeline unit switched off must still honour them. OpenPNE 3's single-post address,
`/timeline/show/id/{id}`, named a community's activity too: the upgrade kept its id on the talk
message, so `LegacyActivityController` opens the talk there for a viewer who may read it. The compose and POST routes are simply gone — a
redirect that dropped a member's draft would be worse than a 404.

`timeline_new_post_community` stays registered as a **dormant** kind (`isWired: false`). Talk's own
per-message kind, [`group_talk_new_message`](group-talk.md#what-talk-notifies), is not read as its
successor — it is an administrator-defaulted kind about a room, and an OpenPNE 3 choice about
community timeline posts is not migrated into it — and the imported rows are kept because a member's
stored choice is a record rather than a value to discard. OpenPNE 3 registered the kind and never sent
it, and OpenPNE wired it for the community timeline only, so nothing that ever reached a member is
withdrawn by leaving it dormant.

### Why `linkableTags()` still exists

A community post carried hashtags like any other, but the tag page is SNS-wide and excluded those
posts, so linking one handed the reader a page that did not contain the post they clicked from.
`TimelinePost::linkableTags()` was the seam that answered it, and both surfaces read it rather than
`tags()`.

Every post is SNS-wide now, so it returns them all — and talk parses no hashtags at all, so the
question cannot come back through that door. It is kept as a method anyway: it is the one place a
future scoped surface would answer, instead of each renderer deciding again and one of them
forgetting.

## A hashtag is a range too, but nobody picks it

`#tag` in a body becomes a `timeline_post_tags` row: the same half-open code-point range a mention
records, plus the tag itself. The shape is shared; the source is not. A mention exists because a
member chose someone from the picker, so the client sends the range. Nothing picks a hashtag — there
is no entity to pick — so [`HashtagParser`](../../app/Features/Timeline/HashtagParser.php) reads the
body at save time, and that is the only place a row comes from.

Where a
candidate would overlap a stored mention **the mention wins**: a marker inside a display name is part
of that name.

### The stored tag is normalized; the range is not

`tag` is the matched text put through NFKC and then lowercased, so `#Tag`, `#ＴＡＧ` and `#tag` are
one topic and a lookup is an equality test. `offset`/`length` still describe the *raw* body, so a
reader sees the text that was typed and the tag page finds it anyway.

That normalization is a stored format, not a display choice: every row was written by the rule in
force when it was written, so changing the rule means re-normalizing all of them rather than parsing
differently from then on.

### Bodies the parser never saw

`openpne:timeline-backfill-hashtags` re-derives each post's rows from its body, dropping and
rewriting one post's set per transaction. A post with neither a marker in its body nor a stored tag is not opened. It covers posts written before the feature and posts the
OpenPNE 3 upgrade brings in — run it after an upgrade — and re-running it is how a site adopts a
parser change.

Mentions are deliberately not backfilled, for the reason above: a mention exists because someone
picked a member, never because a body was scanned.

### The page a tag opens

`/timeline/tag/{tag}` ([`TagFeed`](../../app/Features/Timeline/Queries/TagFeed.php)) is the home feed
narrowed to the top-level posts carrying the tag — **`TimelineFeedScope` unchanged**: collecting posts
under a tag must not widen who may read them, so a friends-only post reaches the same friends there
as anywhere else.

The URL carries the tag as it was typed, so the action puts it through `HashtagParser::normalize`
before looking it up. That is not a convenience: the column is byte-equal on every engine
([stored text](text-comparison.md#stored-text)), so an un-normalized `#Tag` or `#ＴＡＧ` would find nothing rather than the topic it names.
A tag nobody used renders an empty feed, not a 404 — zero results is an answer, and a tag is not an
entity that can be missing.

### Linking the ranges

A tag range is an `EntityText` entity like a mention, with `hashtag` as its kind (and so its anchor
class) and the tag page as its href. Classic merges the two sets by offset in `<x-timeline-body>` and
Modern in `splitEntities`; nothing has to resolve an overlap, because the parser never stored one.
The anchor's text is the raw range, so a body written with `＃ＴＡＧ` shows `＃ＴＡＧ` and links to
`/timeline/tag/tag`.

Where mentions link, tags link — with the same exception, and for the same reason: the Modern
dashboard's activity digest stays a plain clamped preview whose row is itself one link.
